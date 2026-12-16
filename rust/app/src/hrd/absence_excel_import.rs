use std::collections::{BTreeMap, HashMap, HashSet};
use std::io::Cursor;
use std::path::Path;

use calamine::{Data, Dimensions, Range, Reader, Sheets, open_workbook_auto_from_rs};
use chrono::{Duration, NaiveDate};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::holiday;
use crate::hrd::{
    AttendanceStatus, FRIDAY_BREAK_MINUTES, FRIDAY_END, LeaveType, REGULAR_BREAK_MINUTES, REGULAR_END,
    REGULAR_NET_MINUTES, REGULAR_START, is_friday, is_weekend,
};

pub const SOURCE_NAME: &str = "hrd_absence_excel";
pub const AUTO_LEAVE_TAG: &str = "[IMPOR-REKAP-ABSEN]";
const AUDITABLE_ATTENDANCE: &str = r"App\Modules\Hrd\Models\AttendanceRecord";

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub enum AbsenceBlock {
    #[serde(rename = "ALPA")]
    Alpa,
    #[serde(rename = "SAKIT")]
    Sakit,
    #[serde(rename = "CUTI_IZIN")]
    CutiIzin,
}

impl AbsenceBlock {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Alpa => "ALPA",
            Self::Sakit => "SAKIT",
            Self::CutiIzin => "CUTI_IZIN",
        }
    }
}

#[derive(Clone, Debug)]
struct EmployeeMeta {
    id: i64,
    employee_code: String,
    full_name: String,
    dept_code: String,
    dept_name: String,
}

#[derive(Clone, Debug)]
struct ParsedEntry {
    date: NaiveDate,
    sheet: String,
    block: AbsenceBlock,
    original_excel_block: AbsenceBlock,
    employee_code: String,
    employee: Option<EmployeeMeta>,
    excel_name: String,
    excel_department: String,
    diagnosis: String,
    leave_label: String,
    normalized_sub_label: String,
    target_status: AttendanceStatus,
    leave_type: Option<LeaveType>,
    retroactive_from_date: Option<NaiveDate>,
    retroactive_from_sheet: Option<String>,
    retroactive_streak_count: Option<usize>,
}

#[derive(Debug, Serialize)]
pub struct ProcessedSheetSummary {
    pub sheet: String,
    pub date: String,
    pub alpa: usize,
    pub sakit: usize,
    pub cuti_izin: usize,
    pub total: usize,
}

#[derive(Debug, Serialize)]
pub struct OutOfPeriodSheet {
    pub sheet: String,
    pub date: String,
    pub rows: usize,
}

#[derive(Debug, Serialize)]
pub struct ConflictEntry {
    pub date: String,
    pub sheet: String,
    pub employee_id: i64,
    pub employee_code: String,
    pub employee_name: String,
    pub department: String,
    pub excel_block: &'static str,
    pub excel_detail: String,
    pub db_status: String,
    pub db_status_label: String,
    pub clock_in: Option<String>,
    pub clock_out: Option<String>,
    pub db_source: String,
}

#[derive(Debug, Serialize)]
pub struct RetroactiveReclassification {
    pub employee_id: i64,
    pub employee_code: String,
    pub employee_name: String,
    pub department: String,
    pub date: String,
    pub source_date: String,
    pub source_sheet: String,
    pub streak_label: String,
    pub diagnosis: String,
    pub via_db_fallback: bool,
}

#[derive(Debug, Default, Serialize)]
pub struct LeaveSyncStats {
    pub created: usize,
    pub updated: usize,
    pub unchanged: usize,
    pub skipped_manual: usize,
    pub cleaned_stale: usize,
}

#[derive(Debug, Serialize)]
pub struct AbsenceExcelImportReport {
    pub dry_run: bool,
    pub filename: String,
    pub filter_month: Option<String>,
    pub total_sheets_in_workbook: usize,
    pub total_date_sheets_found: usize,
    pub processed_sheets: Vec<ProcessedSheetSummary>,
    pub out_of_period_sheets: Vec<OutOfPeriodSheet>,
    pub ignored_sheets: Vec<String>,
    pub date_from: Option<String>,
    pub date_to: Option<String>,
    pub total_rows_parsed: usize,
    pub matched_rows: usize,
    pub matched_employees: usize,
    pub merged_multiline_diagnoses: usize,
    pub counts_by_block: BTreeMap<String, usize>,
    pub counts_by_leave_label: BTreeMap<String, usize>,
    pub records_to_write: usize,
    pub reconciled_from_absent: usize,
    pub confirmed_absent: usize,
    pub updated_existing: usize,
    pub created_new: usize,
    pub schedules_to_create: usize,
    pub leave_spans_count: usize,
    pub leave_sync: LeaveSyncStats,
    pub retroactive_reclassifications_count: usize,
    pub retroactive_reclassifications: Vec<RetroactiveReclassification>,
    pub conflicts_count: usize,
    pub conflicts: Vec<ConflictEntry>,
    pub skipped_locked: usize,
    pub unmatched_niks: Vec<String>,
    pub warnings: Vec<String>,
}

pub async fn preview_from_path(
    path: impl AsRef<Path>,
    original_filename: &str,
    filter_month: Option<&str>,
) -> laravel::Result<AbsenceExcelImportReport> {
    let bytes = tokio::fs::read(path.as_ref()).await?;
    process_bytes(&bytes, original_filename, filter_month, true, None, None).await
}

pub async fn import_from_path(
    path: impl AsRef<Path>,
    original_filename: &str,
    filter_month: Option<&str>,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<AbsenceExcelImportReport> {
    let bytes = tokio::fs::read(path.as_ref()).await?;
    process_bytes(&bytes, original_filename, filter_month, false, actor_id, request).await
}

pub async fn preview_from_bytes(
    bytes: &[u8],
    original_filename: &str,
    filter_month: Option<&str>,
) -> laravel::Result<AbsenceExcelImportReport> {
    process_bytes(bytes, original_filename, filter_month, true, None, None).await
}

pub async fn import_from_bytes(
    bytes: &[u8],
    original_filename: &str,
    filter_month: Option<&str>,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<AbsenceExcelImportReport> {
    process_bytes(bytes, original_filename, filter_month, false, actor_id, request).await
}

pub async fn import_from_bytes_confirmed(
    bytes: &[u8],
    original_filename: &str,
    filter_month: Option<&str>,
    actor_id: Option<i64>,
    request: Option<&Request>,
    confirm_overwrite: bool,
) -> laravel::Result<AbsenceExcelImportReport> {
    if !confirm_overwrite {
        let report = process_bytes(bytes, original_filename, filter_month, true, None, None).await?;
        let overwrite_count = report.updated_existing + report.confirmed_absent;
        if overwrite_count > 0 {
            invalid!(confirm_overwrite => format!(
                "Impor Excel absensi akan menimpa {} data absensi yang sudah ada. Konfirmasi timpaan diperlukan.",
                overwrite_count
            ));
        }
    }
    process_bytes(bytes, original_filename, filter_month, false, actor_id, request).await
}

#[derive(Serialize)]
struct ScheduleInsertRow {
    employee_id: i64,
    work_date: String,
    shift_code: String,
    scheduled_start: String,
    scheduled_end: String,
    scheduled_minutes: i16,
    break_minutes: i16,
    is_working_day: bool,
    source: &'static str,
    created_by: Option<i64>,
}

#[derive(Serialize)]
struct AttendanceUpsertRow {
    employee_id: i64,
    attendance_date: String,
    status: &'static str,
    source: &'static str,
    raw_payload: serde_json::Value,
    notes: String,
    recorded_by: Option<i64>,
}

#[derive(Clone, Debug)]
struct ExistingAttendance {
    status: AttendanceStatus,
    clock_in: Option<String>,
    clock_out: Option<String>,
    source: String,
    is_locked: bool,
}

#[derive(Clone, Debug)]
struct LeaveSpan {
    employee_id: i64,
    leave_type: LeaveType,
    start_date: NaiveDate,
    end_date: NaiveDate,
    working_days_count: i16,
    total_days: i16,
    reason: String,
}

async fn process_bytes(
    bytes: &[u8],
    original_filename: &str,
    filter_month: Option<&str>,
    dry_run: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<AbsenceExcelImportReport> {
    let filter_month_norm = filter_month
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    if let Some(ref fm) = filter_month_norm
        && !is_valid_year_month(fm)
    {
        invalid!(filterMonth => "Format filter bulan harus YYYY-MM.");
    }

    let cursor = Cursor::new(bytes);
    let Ok(mut workbook) = open_workbook_auto_from_rs(cursor) else {
        invalid!(absence_excel_file => "Gagal membaca berkas Excel. Pastikan file berformat .xlsx/.xls valid dan tidak rusak.");
    };

    let total_sheets_in_workbook = workbook.sheet_names().len();
    let parsed = parse_workbook(&mut workbook, filter_month_norm.as_deref());

    if parsed.total_date_sheets_found == 0 {
        invalid!(absence_excel_file => "Tidak ditemukan sheet tanggal berformat dd-mm-yyyy (mis. 30-11-2026) pada berkas Excel ini.");
    }

    let mut warnings = parsed.warnings;

    // Load all employees indexed by uppercase employee_code (NIK Karyawan, NEVER KTP)
    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, COALESCE(d.code, '') AS dept_code, COALESCE(d.name, '') AS dept_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.deleted_at IS NULL"
    )
    .select()
    .await?;

    let mut employees_by_code: HashMap<String, EmployeeMeta> = HashMap::with_capacity(emp_rows.len());
    for row in emp_rows {
        let code = row.try_get::<String>("employee_code")?.trim().to_uppercase();
        employees_by_code.insert(
            code.clone(),
            EmployeeMeta {
                id: row.try_get("id")?,
                employee_code: code,
                full_name: row.try_get("full_name")?,
                dept_code: row.try_get::<String>("dept_code")?.trim().to_uppercase(),
                dept_name: row.try_get("dept_name")?,
            },
        );
    }

    let mut matched_entries: Vec<ParsedEntry> = Vec::with_capacity(parsed.entries.len());
    let mut unmatched_niks: BTreeMap<String, usize> = BTreeMap::new();
    let mut matched_emp_ids_set: HashSet<i64> = HashSet::new();

    // Deduplicate entries by (employee_code, date) keeping latest sheet row so duplicate-date sheets never crash ON CONFLICT
    let mut dedup_idx: HashMap<(String, NaiveDate), usize> = HashMap::with_capacity(parsed.entries.len());
    for mut entry in parsed.entries {
        let Some(emp) = employees_by_code.get(&entry.employee_code) else {
            *unmatched_niks.entry(entry.employee_code).or_insert(0) += 1;
            continue;
        };
        matched_emp_ids_set.insert(emp.id);
        entry.employee = Some(emp.clone());
        let key = (entry.employee_code.clone(), entry.date);
        if let Some(&pos) = dedup_idx.get(&key) {
            matched_entries[pos] = entry;
        } else {
            dedup_idx.insert(key, matched_entries.len());
            matched_entries.push(entry);
        }
    }

    let total_rows_parsed = matched_entries.len() + unmatched_niks.values().sum::<usize>();
    let locked_ranges = governance::locked_date_ranges().await?;

    let mut min_entry_date = matched_entries.iter().map(|e| e.date).min();
    let mut max_entry_date = matched_entries.iter().map(|e| e.date).max();
    if let Some(d) = min_entry_date {
        min_entry_date = Some(d - Duration::days(60));
    }
    if let Some(d) = max_entry_date {
        max_entry_date = Some(d + Duration::days(1));
    }
    let holidays: HashSet<NaiveDate> = match (min_entry_date, max_entry_date) {
        (Some(s), Some(e)) => holiday::holiday_dates_in_range(s, e).await?,
        _ => HashSet::new(),
    };

    // Apply retroactive SAKIT Nx reclassification (e.g. YHS15348 Fri 27-11 ALPA -> Mon 30-11 SAKIT 2x)
    let (matched_entries, retroactive_reclassifications) =
        apply_retroactive_sick_streaks(matched_entries, filter_month_norm.as_deref(), &holidays).await?;

    let mut active_dates_set: HashSet<NaiveDate> = HashSet::new();
    for e in &matched_entries {
        active_dates_set.insert(e.date);
    }
    let mut dates_list: Vec<NaiveDate> = active_dates_set.into_iter().collect();
    dates_list.sort();

    let employee_ids: Vec<i64> = matched_emp_ids_set.into_iter().collect();
    let mut existing_records: HashMap<(i64, NaiveDate), ExistingAttendance> = HashMap::new();
    let mut existing_schedules: HashSet<(i64, NaiveDate)> = HashSet::new();

    if !employee_ids.is_empty() && !dates_list.is_empty() {
        let emp_ids_json = serde_json::to_string(&employee_ids)?;
        let dates_str: Vec<String> = dates_list.iter().map(|d| d.format("%Y-%m-%d").to_string()).collect();
        let dates_json = serde_json::to_string(&dates_str)?;

        let rec_rows = db::query!(
            "SELECT employee_id,
                    TO_CHAR(attendance_date, 'YYYY-MM-DD') AS att_date,
                    status,
                    TO_CHAR(clock_in, 'HH24:MI') AS clock_in,
                    TO_CHAR(clock_out, 'HH24:MI') AS clock_out,
                    source,
                    is_locked
             FROM attendance_records
             WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({emp_ids_json} AS jsonb)))
               AND attendance_date IN (SELECT value::date FROM jsonb_array_elements_text(CAST({dates_json} AS jsonb)))"
        )
        .select()
        .await?;

        for row in rec_rows {
            let emp_id: i64 = row.try_get("employee_id")?;
            let d_str: String = row.try_get("att_date")?;
            let status_str: String = row.try_get("status")?;
            if let (Ok(d), Some(st)) = (
                NaiveDate::parse_from_str(&d_str, "%Y-%m-%d"),
                AttendanceStatus::from_db(&status_str),
            ) {
                existing_records.insert(
                    (emp_id, d),
                    ExistingAttendance {
                        status: st,
                        clock_in: row.try_get("clock_in")?,
                        clock_out: row.try_get("clock_out")?,
                        source: row.try_get("source")?,
                        is_locked: row.try_get("is_locked")?,
                    },
                );
            }
        }

        let sched_rows = db::query!(
            "SELECT employee_id, TO_CHAR(work_date, 'YYYY-MM-DD') AS w_date
             FROM attendance_schedules
             WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({emp_ids_json} AS jsonb)))
               AND work_date IN (SELECT value::date FROM jsonb_array_elements_text(CAST({dates_json} AS jsonb)))"
        )
        .select()
        .await?;

        for row in sched_rows {
            let emp_id: i64 = row.try_get("employee_id")?;
            let d_str: String = row.try_get("w_date")?;
            if let Ok(d) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
                existing_schedules.insert((emp_id, d));
            }
        }
    }

    let mut counts_by_block: BTreeMap<String, usize> = BTreeMap::from([
        ("ALPA".to_string(), 0),
        ("SAKIT".to_string(), 0),
        ("CUTI_IZIN".to_string(), 0),
    ]);
    let mut counts_by_leave_label: BTreeMap<String, usize> = BTreeMap::new();

    let mut reconciled_from_absent = 0usize;
    let mut confirmed_absent = 0usize;
    let mut updated_existing = 0usize;
    let mut created_new = 0usize;
    let mut schedules_to_create = 0usize;
    let mut skipped_locked = 0usize;
    let mut conflicts: Vec<ConflictEntry> = Vec::new();
    let mut locked_warnings: Vec<String> = Vec::new();

    let mut schedule_rows: Vec<ScheduleInsertRow> = Vec::new();
    let mut attendance_rows: Vec<AttendanceUpsertRow> = Vec::new();
    let mut leave_entries_to_sync: Vec<&ParsedEntry> = Vec::new();

    for entry in &matched_entries {
        let emp = entry.employee.as_ref().expect("matched employee");
        let date_str = entry.date.format("%Y-%m-%d").to_string();
        let existing = existing_records.get(&(emp.id, entry.date));

        *counts_by_block.entry(entry.block.as_str().to_string()).or_insert(0) += 1;

        if entry.block == AbsenceBlock::CutiIzin {
            let lbl = if entry.leave_label.is_empty() {
                "Cuti / Izin".to_string()
            } else {
                entry.leave_label.clone()
            };
            *counts_by_leave_label.entry(lbl).or_insert(0) += 1;
        }

        // Guard 1: Locked periods are immutable (both existing locked rows AND any date inside a locked period)
        let in_locked_period = locked_ranges.iter().any(|(s, e, _)| entry.date >= *s && entry.date <= *e);
        if in_locked_period || existing.is_some_and(|ex| ex.is_locked) {
            skipped_locked += 1;
            locked_warnings.push(format!(
                "{date_str} · {} ({}) dilewati karena periode sudah terkunci.",
                emp.employee_code, emp.full_name
            ));
            continue;
        }

        // Guard 2 (Rule A1): Preserve real fingerprint/manual PRESENT or LATE scan & surface conflict!
        if let Some(ex) = existing
            && matches!(ex.status, AttendanceStatus::Present | AttendanceStatus::Late)
        {
            conflicts.push(ConflictEntry {
                date: date_str,
                sheet: entry.sheet.clone(),
                employee_id: emp.id,
                employee_code: emp.employee_code.clone(),
                employee_name: emp.full_name.clone(),
                department: if emp.dept_name.is_empty() {
                    entry.excel_department.clone()
                } else {
                    emp.dept_name.clone()
                },
                excel_block: entry.block.as_str(),
                excel_detail: format_excel_detail(entry),
                db_status: ex.status.as_str().to_string(),
                db_status_label: ex.status.label().to_string(),
                clock_in: ex.clock_in.clone(),
                clock_out: ex.clock_out.clone(),
                db_source: ex.source.clone(),
            });
            continue;
        }

        // Insert missing schedule so full-month sick/maternity employees are scorable
        if !existing_schedules.contains(&(emp.id, entry.date)) {
            schedules_to_create += 1;
            schedule_rows.push(build_schedule_row(emp, entry.date, &holidays, actor_id));
            existing_schedules.insert((emp.id, entry.date));
        }

        match existing {
            None => created_new += 1,
            Some(ex)
                if ex.status == AttendanceStatus::UnexcusedAbsent
                    && entry.target_status != AttendanceStatus::UnexcusedAbsent =>
            {
                reconciled_from_absent += 1;
            }
            Some(ex)
                if ex.status == AttendanceStatus::UnexcusedAbsent
                    && entry.target_status == AttendanceStatus::UnexcusedAbsent =>
            {
                confirmed_absent += 1;
            }
            Some(_) => updated_existing += 1,
        }

        attendance_rows.push(AttendanceUpsertRow {
            employee_id: emp.id,
            attendance_date: date_str,
            status: entry.target_status.as_str(),
            source: SOURCE_NAME,
            raw_payload: json!({
                "format": "hrd_daily_absence_xlsx",
                "filename": original_filename,
                "sheet": entry.sheet,
                "block": entry.block.as_str(),
                "original_excel_block": entry.original_excel_block.as_str(),
                "retroactive_reclassified": entry.retroactive_from_date.is_some(),
                "retroactive_from_date": entry.retroactive_from_date.map(|d| d.format("%Y-%m-%d").to_string()),
                "retroactive_streak": entry.retroactive_streak_count.map(|n| format!("{n}x")),
                "leave_label": entry.leave_label,
                "diagnosis": entry.diagnosis,
                "excel_department": entry.excel_department,
                "previous_status": existing.map(|e| e.status.as_str()),
                "previous_source": existing.map(|e| e.source.as_str()),
            }),
            notes: build_attendance_note(entry),
            recorded_by: actor_id,
        });

        if entry.leave_type.is_some() {
            leave_entries_to_sync.push(entry);
        }
    }

    let grouped_leave_spans = group_consecutive_leave_spans(&leave_entries_to_sync, &holidays);

    // Only include unlocked uploaded sheet dates in processed_dates_set (never locked dates or synthesized DB fallbacks!)
    let mut processed_dates_set: HashSet<NaiveDate> = HashSet::new();
    for ps in &parsed.processed_sheets {
        if let Ok(d) = NaiveDate::parse_from_str(&ps.date, "%Y-%m-%d")
            && !locked_ranges.iter().any(|(s, e, _)| d >= *s && d <= *e)
        {
            processed_dates_set.insert(d);
        }
    }
    let mut processed_dates_list: Vec<NaiveDate> = processed_dates_set.into_iter().collect();
    processed_dates_list.sort();

    let mut leave_sync = LeaveSyncStats::default();

    if !dry_run {
        leave_sync = db::transaction(async |tx| {
            // 1. Insert ONLY missing schedules (never overwrite existing)
            for chunk in schedule_rows.chunks(500) {
                let payload = serde_json::to_string(chunk)?;
                db::query!(
                    tx,
                    "INSERT INTO attendance_schedules
                        (employee_id, work_date, shift_code, scheduled_start, scheduled_end, scheduled_minutes, break_minutes, is_working_day, source, created_by, created_at, updated_at)
                     SELECT
                        r.employee_id, r.work_date, r.shift_code, r.scheduled_start, r.scheduled_end, r.scheduled_minutes, r.break_minutes, r.is_working_day, r.source, r.created_by, NOW(), NOW()
                     FROM jsonb_to_recordset(CAST({payload} AS jsonb)) AS r(
                        employee_id bigint,
                        work_date date,
                        shift_code varchar(30),
                        scheduled_start time,
                        scheduled_end time,
                        scheduled_minutes smallint,
                        break_minutes smallint,
                        is_working_day boolean,
                        source varchar(40),
                        created_by bigint
                     )
                     ON CONFLICT (employee_id, work_date) DO NOTHING"
                )
                .insert()
                .await?;
            }

            // 2. Upsert non-conflicting, unlocked attendance records
            for chunk in attendance_rows.chunks(500) {
                let payload = serde_json::to_string(chunk)?;
                db::query!(
                    tx,
                    "INSERT INTO attendance_records
                        (employee_id, attendance_date, clock_in, clock_out, late_minutes, early_leave_minutes, actual_work_minutes, status, fingerprint_device_id, source, raw_payload, is_locked, notes, recorded_by, created_at, updated_at)
                     SELECT
                        r.employee_id, r.attendance_date, NULL, NULL, 0, 0, 0, r.status, NULL, r.source, r.raw_payload, false, r.notes, r.recorded_by, NOW(), NOW()
                     FROM jsonb_to_recordset(CAST({payload} AS jsonb)) AS r(
                        employee_id bigint,
                        attendance_date date,
                        status varchar(30),
                        source varchar(40),
                        raw_payload jsonb,
                        notes text,
                        recorded_by bigint
                     )
                     ON CONFLICT (employee_id, attendance_date) DO UPDATE SET
                        clock_in = NULL,
                        clock_out = NULL,
                        late_minutes = 0,
                        early_leave_minutes = 0,
                        actual_work_minutes = 0,
                        status = EXCLUDED.status,
                        fingerprint_device_id = NULL,
                        source = EXCLUDED.source,
                        raw_payload = EXCLUDED.raw_payload,
                        notes = EXCLUDED.notes,
                        recorded_by = EXCLUDED.recorded_by,
                        updated_at = NOW()
                     WHERE attendance_records.is_locked = false"
                )
                .insert()
                .await?;
            }

            // 3. Synchronize grouped approved LeaveRecords idempotently (excluding weekends in total_days!)
            sync_grouped_leave_records(
                tx,
                &grouped_leave_spans,
                &employee_ids,
                &processed_dates_list,
                &holidays,
                &locked_ranges,
                original_filename,
                actor_id,
            )
            .await
        })
        .await?;

        let date_from_s = dates_list.first().map(|d| d.format("%Y-%m-%d").to_string());
        let date_to_s = dates_list.last().map(|d| d.format("%Y-%m-%d").to_string());
        let audit_payload = json!({
            "filename": original_filename,
            "filter_month": filter_month_norm,
            "sheets_processed": parsed.processed_sheets.len(),
            "date_from": date_from_s,
            "date_to": date_to_s,
            "total_rows_parsed": total_rows_parsed,
            "matched_rows": matched_entries.len(),
            "records_written": attendance_rows.len(),
            "reconciled_from_absent": reconciled_from_absent,
            "confirmed_absent": confirmed_absent,
            "updated_existing": updated_existing,
            "created_new": created_new,
            "schedules_created": schedules_to_create,
            "leave_spans_grouped": grouped_leave_spans.len(),
            "leave_sync": leave_sync,
            "retroactive_sick_reclassifications": retroactive_reclassifications.len(),
            "conflicts_preserved": conflicts.len(),
            "skipped_locked": skipped_locked,
            "unmatched_niks": unmatched_niks.keys().collect::<Vec<_>>(),
        });

        audit::record(
            actor_id,
            "hrd_daily_absence_excel_imported",
            AUDITABLE_ATTENDANCE,
            None,
            None,
            Some(&audit_payload),
            Some(&format!(
                "Impor rekonsiliasi rekap absensi harian Excel ({original_filename})"
            )),
            None,
            request,
        )
        .await?;
    }

    for (nik, cnt) in &unmatched_niks {
        warnings.push(format!(
            "NIK Karyawan '{nik}' ({cnt} baris) tidak ditemukan di Master Karyawan (dilewati)."
        ));
    }
    for lw in locked_warnings.into_iter().take(10) {
        warnings.push(lw);
    }

    let date_from = dates_list.first().map(|d| d.format("%Y-%m-%d").to_string());
    let date_to = dates_list.last().map(|d| d.format("%Y-%m-%d").to_string());

    Ok(AbsenceExcelImportReport {
        dry_run,
        filename: original_filename.to_string(),
        filter_month: filter_month_norm,
        total_sheets_in_workbook,
        total_date_sheets_found: parsed.total_date_sheets_found,
        processed_sheets: parsed.processed_sheets,
        out_of_period_sheets: parsed.out_of_period_sheets,
        ignored_sheets: parsed.ignored_sheets,
        date_from,
        date_to,
        total_rows_parsed,
        matched_rows: matched_entries.len(),
        matched_employees: employee_ids.len(),
        merged_multiline_diagnoses: parsed.merged_multiline_diagnoses,
        counts_by_block,
        counts_by_leave_label,
        records_to_write: attendance_rows.len(),
        reconciled_from_absent,
        confirmed_absent,
        updated_existing,
        created_new,
        schedules_to_create,
        leave_spans_count: grouped_leave_spans.len(),
        leave_sync,
        retroactive_reclassifications_count: retroactive_reclassifications.len(),
        retroactive_reclassifications,
        conflicts_count: conflicts.len(),
        conflicts,
        skipped_locked,
        unmatched_niks: unmatched_niks.into_keys().collect(),
        warnings,
    })
}

struct ParsedWorkbook {
    total_date_sheets_found: usize,
    processed_sheets: Vec<ProcessedSheetSummary>,
    out_of_period_sheets: Vec<OutOfPeriodSheet>,
    ignored_sheets: Vec<String>,
    merged_multiline_diagnoses: usize,
    entries: Vec<ParsedEntry>,
    warnings: Vec<String>,
}

fn parse_workbook(workbook: &mut Sheets<Cursor<&[u8]>>, filter_month: Option<&str>) -> ParsedWorkbook {
    let sheet_names: Vec<String> = workbook.sheet_names().to_vec();
    let mut date_sheets: Vec<(NaiveDate, String, String)> = Vec::new();
    let mut ignored_sheets: Vec<String> = Vec::new();

    for raw_title in sheet_names {
        if let Some(d) = parse_sheet_date(&raw_title) {
            let trimmed = raw_title.trim().to_string();
            date_sheets.push((d, raw_title, trimmed));
        } else {
            let trimmed = raw_title.trim();
            ignored_sheets.push(if trimmed.is_empty() {
                raw_title
            } else {
                trimmed.to_string()
            });
        }
    }

    // Sort chronologically ASC for deterministic retroactive SAKIT Nx & leave grouping
    date_sheets.sort_by_key(|(d, _, _)| *d);

    let total_date_sheets_found = date_sheets.len();
    let mut processed_sheets = Vec::new();
    let mut out_of_period_sheets = Vec::new();
    let mut entries = Vec::new();
    let mut warnings = Vec::new();
    let mut merged_multiline_diagnoses = 0usize;

    for (date, raw_title, sheet_label) in date_sheets {
        let merges = extract_sheet_merges(workbook, &raw_title);
        let Ok(range) = workbook.worksheet_range(&raw_title) else {
            continue;
        };

        let (sheet_entries, sheet_multiline, sheet_warnings) =
            parse_single_date_sheet(&range, &merges, date, &sheet_label);

        let date_str = date.format("%Y-%m-%d").to_string();
        if let Some(fm) = filter_month
            && !date_str.starts_with(fm)
        {
            out_of_period_sheets.push(OutOfPeriodSheet {
                sheet: sheet_label,
                date: date_str,
                rows: sheet_entries.len(),
            });
            continue;
        }

        merged_multiline_diagnoses += sheet_multiline;
        warnings.extend(sheet_warnings);

        let mut alpa_cnt = 0usize;
        let mut sakit_cnt = 0usize;
        let mut cuti_cnt = 0usize;
        for e in sheet_entries {
            match e.block {
                AbsenceBlock::Alpa => alpa_cnt += 1,
                AbsenceBlock::Sakit => sakit_cnt += 1,
                AbsenceBlock::CutiIzin => cuti_cnt += 1,
            }
            entries.push(e);
        }

        processed_sheets.push(ProcessedSheetSummary {
            sheet: sheet_label,
            date: date_str,
            alpa: alpa_cnt,
            sakit: sakit_cnt,
            cuti_izin: cuti_cnt,
            total: alpa_cnt + sakit_cnt + cuti_cnt,
        });
    }

    ParsedWorkbook {
        total_date_sheets_found,
        processed_sheets,
        out_of_period_sheets,
        ignored_sheets,
        merged_multiline_diagnoses,
        entries,
        warnings,
    }
}

fn extract_sheet_merges(workbook: &mut Sheets<Cursor<&[u8]>>, sheet_name: &str) -> Vec<Dimensions> {
    match workbook {
        Sheets::Xlsx(xlsx) => xlsx.merge_cells_by_sheet_name(sheet_name).unwrap_or_default(),
        Sheets::Xlsb(xlsb) => xlsb.merge_cells_by_sheet_name(sheet_name).unwrap_or_default(),
        _ => Vec::new(),
    }
}

fn detect_block_end_rows(range: &Range<Data>, merges: &[Dimensions]) -> (u32, u32, u32) {
    // 0-based coordinates: B2 = (1, 1), F2 = (1, 5), K2 = (1, 10)
    let mut alpa_end: Option<u32> = None;
    let mut sakit_end: Option<u32> = None;
    let mut cuti_end: Option<u32> = None;

    for dim in merges {
        if dim.start == (1, 1) && dim.end.1 == 1 {
            alpa_end = Some(dim.end.0);
        } else if dim.start == (1, 5) && dim.end.1 == 5 {
            sakit_end = Some(dim.end.0);
        } else if dim.start == (1, 10) && dim.end.1 == 10 {
            cuti_end = Some(dim.end.0);
        }
    }

    let known: Vec<u32> = [alpa_end, sakit_end, cuti_end].into_iter().flatten().collect();
    if let Some(&fallback) = known.iter().max() {
        return (
            alpa_end.unwrap_or(fallback),
            sakit_end.unwrap_or(fallback),
            cuti_end.unwrap_or(fallback),
        );
    }

    // Fallback for unmerged sheets: scan downward from row 1 (Excel row 2) until scratchpad/3 blank rows
    let max_row = range.end().map(|(r, _)| r.min(499)).unwrap_or(1);
    let mut last_valid = 1u32;
    let mut consecutive_blank = 0u32;

    for r in 1..=max_row {
        let c_val = cell_text(range, r, 2);
        let g_val = cell_text(range, r, 6);
        let l_val = cell_text(range, r, 11);
        let j_val = cell_text(range, r, 9);

        let has_nik =
            normalize_nik(&c_val).is_some() || normalize_nik(&g_val).is_some() || normalize_nik(&l_val).is_some();
        let has_diag_cont = g_val.is_empty() && !j_val.is_empty();

        if has_nik || has_diag_cont {
            last_valid = r;
            consecutive_blank = 0;
        } else if c_val.is_empty() && g_val.is_empty() && l_val.is_empty() && j_val.is_empty() {
            consecutive_blank += 1;
            if consecutive_blank >= 3 {
                break;
            }
        } else {
            break;
        }
    }

    (last_valid, last_valid, last_valid)
}

fn parse_single_date_sheet(
    range: &Range<Data>,
    merges: &[Dimensions],
    date: NaiveDate,
    sheet_label: &str,
) -> (Vec<ParsedEntry>, usize, Vec<String>) {
    let (alpa_end, sakit_end, cuti_end) = detect_block_end_rows(range, merges);
    let mut raw_entries: Vec<ParsedEntry> = Vec::new();
    let mut merged_multiline = 0usize;
    let mut warnings: Vec<String> = Vec::new();

    // Block 1: ALPA (Col C=2 NIK, D=3 Nama, E=4 Dept)
    for r in 1..=alpa_end {
        let Some(nik) = normalize_nik(&cell_text(range, r, 2)) else {
            continue;
        };
        raw_entries.push(ParsedEntry {
            date,
            sheet: sheet_label.to_string(),
            block: AbsenceBlock::Alpa,
            original_excel_block: AbsenceBlock::Alpa,
            employee_code: nik,
            employee: None,
            excel_name: cell_text(range, r, 3),
            excel_department: cell_text(range, r, 4),
            diagnosis: String::new(),
            leave_label: String::new(),
            normalized_sub_label: "alpa".to_string(),
            target_status: AttendanceStatus::UnexcusedAbsent,
            leave_type: None,
            retroactive_from_date: None,
            retroactive_from_sheet: None,
            retroactive_streak_count: None,
        });
    }

    // Block 2: SAKIT (Col G=6 NIK, H=7 Nama, I=8 Dept, J=9 Diagnosa + multi-line continuations)
    let mut last_sick_idx: Option<usize> = None;
    for r in 1..=sakit_end {
        let raw_nik = cell_text(range, r, 6);
        let diag = cell_text(range, r, 9);
        if let Some(nik) = normalize_nik(&raw_nik) {
            raw_entries.push(ParsedEntry {
                date,
                sheet: sheet_label.to_string(),
                block: AbsenceBlock::Sakit,
                original_excel_block: AbsenceBlock::Sakit,
                employee_code: nik,
                employee: None,
                excel_name: cell_text(range, r, 7),
                excel_department: cell_text(range, r, 8),
                diagnosis: diag,
                leave_label: "Sakit".to_string(),
                normalized_sub_label: "sakit".to_string(),
                target_status: AttendanceStatus::SickVerified,
                leave_type: Some(LeaveType::SickDoctor),
                retroactive_from_date: None,
                retroactive_from_sheet: None,
                retroactive_streak_count: None,
            });
            last_sick_idx = Some(raw_entries.len() - 1);
        } else if raw_nik.is_empty()
            && !diag.is_empty()
            && let Some(idx) = last_sick_idx
        {
            let prev = &mut raw_entries[idx].diagnosis;
            if prev.is_empty() {
                *prev = diag;
            } else {
                prev.push(' ');
                prev.push_str(&diag);
            }
            merged_multiline += 1;
        }
    }

    // Block 3: CUTI & IZIN (Col L=11 NIK, M=12 Nama, N=13 Jenis, O=14 Dept)
    for r in 1..=cuti_end {
        let Some(nik) = normalize_nik(&cell_text(range, r, 11)) else {
            continue;
        };
        let raw_label = cell_text(range, r, 13);
        let (label, sub_key, leave_type, status) = map_leave_label(&raw_label);
        raw_entries.push(ParsedEntry {
            date,
            sheet: sheet_label.to_string(),
            block: AbsenceBlock::CutiIzin,
            original_excel_block: AbsenceBlock::CutiIzin,
            employee_code: nik,
            employee: None,
            excel_name: cell_text(range, r, 12),
            excel_department: cell_text(range, r, 14),
            diagnosis: String::new(),
            leave_label: label,
            normalized_sub_label: sub_key,
            target_status: status,
            leave_type: Some(leave_type),
            retroactive_from_date: None,
            retroactive_from_sheet: None,
            retroactive_streak_count: None,
        });
    }

    // Deduplicate same-day employee entries (prefer SAKIT / CUTI_IZIN over ALPA)
    let mut deduped: HashMap<String, usize> = HashMap::new();
    let mut final_entries: Vec<ParsedEntry> = Vec::with_capacity(raw_entries.len());

    for entry in raw_entries {
        if let Some(&prev_idx) = deduped.get(&entry.employee_code) {
            let prev_block = final_entries[prev_idx].block;
            if prev_block == AbsenceBlock::Alpa && entry.block != AbsenceBlock::Alpa {
                warnings.push(format!(
                    "Sheet {sheet_label}: {} muncul ganda (ALPA & {}); memakai {}.",
                    entry.employee_code,
                    entry.block.as_str(),
                    entry.block.as_str()
                ));
                final_entries[prev_idx] = entry;
            } else {
                warnings.push(format!(
                    "Sheet {sheet_label}: {} muncul ganda ({} & {}); entri kedua dilewati.",
                    entry.employee_code,
                    prev_block.as_str(),
                    entry.block.as_str()
                ));
            }
        } else {
            deduped.insert(entry.employee_code.clone(), final_entries.len());
            final_entries.push(entry);
        }
    }

    (final_entries, merged_multiline, warnings)
}

/// Retroactively promote preceding working-day ALPA entries to SAKIT when HRD later marks
/// the employee as SAKIT with a consecutive streak count suffix (`2x`, `3x`, `5x`, etc.).
/// Supports both in-workbook promotion and incremental single-sheet DB fallback.
async fn apply_retroactive_sick_streaks(
    mut entries: Vec<ParsedEntry>,
    filter_month: Option<&str>,
    holidays: &HashSet<NaiveDate>,
) -> laravel::Result<(Vec<ParsedEntry>, Vec<RetroactiveReclassification>)> {
    if entries.is_empty() {
        return Ok((entries, Vec::new()));
    }

    let mut idx_by_emp_date: HashMap<(String, NaiveDate), usize> = HashMap::with_capacity(entries.len());
    for (idx, e) in entries.iter().enumerate() {
        idx_by_emp_date.insert((e.employee_code.clone(), e.date), idx);
    }

    // Collect candidate DB fallback lookups for incremental uploads
    let mut fallback_emp_ids: HashSet<i64> = HashSet::new();
    let mut fallback_dates: HashSet<String> = HashSet::new();

    for e in &entries {
        if e.block != AbsenceBlock::Sakit {
            continue;
        }
        let Some(streak) = extract_streak_count(&e.excel_name) else {
            continue;
        };
        let Some(ref emp) = e.employee else { continue };
        let max_steps = (streak - 1).min(31);
        let mut cur = e.date;
        for _ in 0..max_steps {
            cur = previous_working_date(cur, holidays);
            let cur_str = cur.format("%Y-%m-%d").to_string();
            if let Some(fm) = filter_month
                && !cur_str.starts_with(fm)
            {
                break;
            }
            if !idx_by_emp_date.contains_key(&(e.employee_code.clone(), cur)) {
                fallback_emp_ids.insert(emp.id);
                fallback_dates.insert(cur_str);
            }
        }
    }

    let mut prior_excel_alpa_in_db: HashSet<(i64, NaiveDate)> = HashSet::new();
    if !fallback_emp_ids.is_empty() && !fallback_dates.is_empty() {
        let emp_vec: Vec<i64> = fallback_emp_ids.into_iter().collect();
        let date_vec: Vec<String> = fallback_dates.into_iter().collect();
        let emp_json = serde_json::to_string(&emp_vec)?;
        let date_json = serde_json::to_string(&date_vec)?;
        let src = SOURCE_NAME;

        let rows = db::query!(
            "SELECT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS att_date
             FROM attendance_records
             WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({emp_json} AS jsonb)))
               AND attendance_date IN (SELECT value::date FROM jsonb_array_elements_text(CAST({date_json} AS jsonb)))
               AND source IN ({src}, 'fingerprint_import')
               AND status = 'unexcused_absent'
               AND is_locked = false"
        )
        .select()
        .await?;

        for row in rows {
            let emp_id: i64 = row.try_get("employee_id")?;
            let d_str: String = row.try_get("att_date")?;
            if let Ok(d) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
                prior_excel_alpa_in_db.insert((emp_id, d));
            }
        }
    }

    let mut reclassifications: Vec<RetroactiveReclassification> = Vec::new();
    let mut synthesized: Vec<ParsedEntry> = Vec::new();
    let mut promoted_in_db: HashSet<(i64, NaiveDate)> = HashSet::new();

    struct SickStreakTrigger {
        emp_code: String,
        emp: EmployeeMeta,
        src_date: NaiveDate,
        src_sheet: String,
        excel_name: String,
        excel_dept: String,
        diagnosis: String,
        streak: usize,
    }

    // Clone source SAKIT Nx triggers so we can mutate `entries` in-place chronologically
    let triggers: Vec<SickStreakTrigger> = entries
        .iter()
        .filter_map(|e| {
            if e.block != AbsenceBlock::Sakit {
                return None;
            }
            let streak = extract_streak_count(&e.excel_name)?;
            let emp = e.employee.clone()?;
            Some(SickStreakTrigger {
                emp_code: e.employee_code.clone(),
                emp,
                src_date: e.date,
                src_sheet: e.sheet.clone(),
                excel_name: e.excel_name.clone(),
                excel_dept: e.excel_department.clone(),
                diagnosis: e.diagnosis.clone(),
                streak,
            })
        })
        .collect();

    for SickStreakTrigger {
        emp_code,
        emp,
        src_date,
        src_sheet,
        excel_name,
        excel_dept,
        diagnosis,
        streak,
    } in triggers
    {
        let max_steps = (streak - 1).min(31);
        let mut cur = src_date;

        for _ in 0..max_steps {
            cur = previous_working_date(cur, holidays);
            let cur_str = cur.format("%Y-%m-%d").to_string();
            if let Some(fm) = filter_month
                && !cur_str.starts_with(fm)
            {
                break;
            }

            if let Some(&prev_idx) = idx_by_emp_date.get(&(emp_code.clone(), cur)) {
                match entries[prev_idx].block {
                    AbsenceBlock::Alpa => {
                        let prev = &mut entries[prev_idx];
                        prev.original_excel_block = AbsenceBlock::Alpa;
                        prev.block = AbsenceBlock::Sakit;
                        prev.target_status = AttendanceStatus::SickVerified;
                        prev.leave_type = Some(LeaveType::SickDoctor);
                        prev.leave_label = "Sakit".to_string();
                        prev.normalized_sub_label = "sakit".to_string();
                        prev.diagnosis = diagnosis.clone();
                        prev.retroactive_from_date = Some(src_date);
                        prev.retroactive_from_sheet = Some(src_sheet.clone());
                        prev.retroactive_streak_count = Some(streak);

                        reclassifications.push(RetroactiveReclassification {
                            employee_id: emp.id,
                            employee_code: emp.employee_code.clone(),
                            employee_name: emp.full_name.clone(),
                            department: if emp.dept_name.is_empty() {
                                excel_dept.clone()
                            } else {
                                emp.dept_name.clone()
                            },
                            date: cur_str,
                            source_date: src_date.format("%Y-%m-%d").to_string(),
                            source_sheet: src_sheet.clone(),
                            streak_label: format!("{streak}x"),
                            diagnosis: diagnosis.clone(),
                            via_db_fallback: false,
                        });
                        continue;
                    }
                    AbsenceBlock::Sakit => continue,
                    AbsenceBlock::CutiIzin => break,
                }
            }

            if promoted_in_db.contains(&(emp.id, cur)) {
                continue;
            }

            if prior_excel_alpa_in_db.remove(&(emp.id, cur)) {
                promoted_in_db.insert((emp.id, cur));
                synthesized.push(ParsedEntry {
                    date: cur,
                    sheet: cur.format("%d-%m-%Y").to_string(),
                    block: AbsenceBlock::Sakit,
                    original_excel_block: AbsenceBlock::Alpa,
                    employee_code: emp_code.clone(),
                    employee: Some(emp.clone()),
                    excel_name: excel_name.clone(),
                    excel_department: excel_dept.clone(),
                    diagnosis: diagnosis.clone(),
                    leave_label: "Sakit".to_string(),
                    normalized_sub_label: "sakit".to_string(),
                    target_status: AttendanceStatus::SickVerified,
                    leave_type: Some(LeaveType::SickDoctor),
                    retroactive_from_date: Some(src_date),
                    retroactive_from_sheet: Some(src_sheet.clone()),
                    retroactive_streak_count: Some(streak),
                });

                reclassifications.push(RetroactiveReclassification {
                    employee_id: emp.id,
                    employee_code: emp.employee_code.clone(),
                    employee_name: emp.full_name.clone(),
                    department: if emp.dept_name.is_empty() {
                        excel_dept.clone()
                    } else {
                        emp.dept_name.clone()
                    },
                    date: cur_str,
                    source_date: src_date.format("%Y-%m-%d").to_string(),
                    source_sheet: src_sheet.clone(),
                    streak_label: format!("{streak}x"),
                    diagnosis: diagnosis.clone(),
                    via_db_fallback: true,
                });
                continue;
            }

            break;
        }
    }

    if !synthesized.is_empty() {
        entries.extend(synthesized);
        entries.sort_by(|a, b| (a.date, &a.employee_code).cmp(&(b.date, &b.employee_code)));
    }

    reclassifications.sort_by(|a, b| (&a.date, &a.employee_code).cmp(&(&b.date, &b.employee_code)));

    Ok((entries, reclassifications))
}

fn group_consecutive_leave_spans(entries: &[&ParsedEntry], holidays: &HashSet<NaiveDate>) -> Vec<LeaveSpan> {
    let mut buckets: HashMap<(i64, LeaveType, String), Vec<&ParsedEntry>> = HashMap::new();
    for &entry in entries {
        let Some(ref emp) = entry.employee else { continue };
        let Some(lt) = entry.leave_type else { continue };
        buckets
            .entry((emp.id, lt, entry.normalized_sub_label.clone()))
            .or_default()
            .push(entry);
    }

    let mut spans: Vec<LeaveSpan> = Vec::new();

    for ((emp_id, leave_type, _), mut list) in buckets {
        list.sort_by_key(|e| e.date);

        let mut start = list[0].date;
        let mut end = list[0].date;
        let mut work_days: i16 = 1;
        let mut label = if list[0].leave_label.is_empty() {
            leave_type.label().to_string()
        } else {
            list[0].leave_label.clone()
        };
        let mut diagnoses: Vec<String> = Vec::new();
        if !list[0].diagnosis.trim().is_empty() {
            diagnoses.push(list[0].diagnosis.trim().to_string());
        }

        for entry in list.into_iter().skip(1) {
            let diff = (entry.date - end).num_days();
            let weekend_only_bridge = diff > 1
                && (1..diff).all(|offset| {
                    let bridge = end + Duration::days(offset);
                    is_weekend(bridge) || holidays.contains(&bridge)
                });
            let consecutive = diff == 1 || weekend_only_bridge;

            if consecutive {
                end = entry.date;
                work_days += 1;
                let diag = entry.diagnosis.trim();
                if !diag.is_empty() && !diagnoses.iter().any(|d| d == diag) {
                    diagnoses.push(diag.to_string());
                }
            } else {
                spans.push(finalize_span(
                    emp_id, leave_type, &label, start, end, work_days, &diagnoses,
                ));
                start = entry.date;
                end = entry.date;
                work_days = 1;
                label = if entry.leave_label.is_empty() {
                    leave_type.label().to_string()
                } else {
                    entry.leave_label.clone()
                };
                diagnoses.clear();
                let diag = entry.diagnosis.trim();
                if !diag.is_empty() {
                    diagnoses.push(diag.to_string());
                }
            }
        }

        spans.push(finalize_span(
            emp_id, leave_type, &label, start, end, work_days, &diagnoses,
        ));
    }

    spans.sort_by_key(|s| (s.start_date, s.employee_id));
    spans
}

fn finalize_span(
    employee_id: i64,
    leave_type: LeaveType,
    label: &str,
    start_date: NaiveDate,
    end_date: NaiveDate,
    working_days_count: i16,
    diagnoses: &[String],
) -> LeaveSpan {
    let reason = if leave_type == LeaveType::SickDoctor {
        if diagnoses.is_empty() {
            "Sakit (Rekap Absen Harian HRD)".to_string()
        } else {
            format!("Sakit: {}", diagnoses.join("; "))
        }
    } else {
        format!("{label} (Rekap Absen Harian HRD)")
    };

    LeaveSpan {
        employee_id,
        leave_type,
        start_date,
        end_date,
        working_days_count,
        // Weekends are never counted in leave duration
        total_days: working_days_count,
        reason: reason.chars().take(500).collect(),
    }
}

#[derive(Clone)]
struct ExistingLeave {
    id: i64,
    employee_id: i64,
    leave_type: LeaveType,
    start_date: NaiveDate,
    end_date: NaiveDate,
    total_days: i16,
    approval_status: String,
    is_excused: bool,
    reason: String,
    is_auto: bool,
}

#[allow(clippy::too_many_arguments)]
async fn sync_grouped_leave_records(
    tx: &mut laravel::db::AnyTransaction<'_>,
    spans: &[LeaveSpan],
    imported_emp_ids: &[i64],
    processed_dates: &[NaiveDate],
    holidays: &HashSet<NaiveDate>,
    locked_ranges: &[(NaiveDate, NaiveDate, String)],
    original_filename: &str,
    actor_id: Option<i64>,
) -> laravel::Result<LeaveSyncStats> {
    let mut stats = LeaveSyncStats::default();
    if imported_emp_ids.is_empty() || (processed_dates.is_empty() && spans.is_empty()) {
        return Ok(stats);
    }

    let query_min = processed_dates
        .first()
        .copied()
        .into_iter()
        .chain(spans.iter().map(|s| s.start_date))
        .min()
        .expect("non-empty dates");
    let query_max = processed_dates
        .last()
        .copied()
        .into_iter()
        .chain(spans.iter().map(|s| s.end_date))
        .max()
        .expect("non-empty dates");

    let min_str = query_min.format("%Y-%m-%d").to_string();
    let max_str = query_max.format("%Y-%m-%d").to_string();
    let processed_set: HashSet<NaiveDate> = processed_dates.iter().copied().collect();
    let emp_json = serde_json::to_string(imported_emp_ids)?;

    let existing_rows = db::query!(
        tx,
        "SELECT id, employee_id, leave_type,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date,
                total_days, approval_status, is_excused, reason,
                COALESCE(approval_notes, '') AS approval_notes
         FROM leave_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({emp_json} AS jsonb)))
           AND start_date <= CAST({max_str} AS date)
           AND end_date >= CAST({min_str} AS date)
         ORDER BY id ASC"
    )
    .select()
    .await?;

    let mut manual_by_emp: HashMap<i64, Vec<ExistingLeave>> = HashMap::new();
    let mut auto_by_emp: HashMap<i64, Vec<ExistingLeave>> = HashMap::new();

    for row in existing_rows {
        let lt_str: String = row.try_get("leave_type")?;
        let s_str: String = row.try_get("s_date")?;
        let e_str: String = row.try_get("e_date")?;
        let notes: String = row.try_get("approval_notes")?;
        let Some(lt) = LeaveType::from_db(&lt_str) else {
            continue;
        };
        let (Ok(sd), Ok(ed)) = (
            NaiveDate::parse_from_str(&s_str, "%Y-%m-%d"),
            NaiveDate::parse_from_str(&e_str, "%Y-%m-%d"),
        ) else {
            continue;
        };

        let is_auto = notes.starts_with(AUTO_LEAVE_TAG);
        let rec = ExistingLeave {
            id: row.try_get("id")?,
            employee_id: row.try_get("employee_id")?,
            leave_type: lt,
            start_date: sd,
            end_date: ed,
            total_days: row.try_get("total_days")?,
            approval_status: row.try_get("approval_status")?,
            is_excused: row.try_get("is_excused")?,
            reason: row.try_get("reason")?,
            is_auto,
        };

        if rec.is_auto {
            auto_by_emp.entry(rec.employee_id).or_default().push(rec);
        } else if rec.approval_status == "approved" {
            manual_by_emp.entry(rec.employee_id).or_default().push(rec);
        }
    }

    let mut consumed_auto_ids: HashSet<i64> = HashSet::new();

    for span in spans {
        let covered_by_manual = manual_by_emp.get(&span.employee_id).is_some_and(|list| {
            list.iter().any(|m| {
                m.leave_type == span.leave_type && m.start_date <= span.start_date && m.end_date >= span.end_date
            })
        });

        if covered_by_manual {
            stats.skipped_manual += 1;
            continue;
        }

        let approval_note = format!(
            "{AUTO_LEAVE_TAG} {original_filename} ({} hari kerja)",
            span.working_days_count
        );
        let start_s = span.start_date.format("%Y-%m-%d").to_string();
        let end_s = span.end_date.format("%Y-%m-%d").to_string();
        let lt_str = span.leave_type.as_str();
        let emp_id = span.employee_id;
        let total_days = span.total_days;
        let reason = &span.reason;

        let matching_auto: Vec<ExistingLeave> = auto_by_emp
            .get(&span.employee_id)
            .map(|list| {
                list.iter()
                    .filter(|a| {
                        !consumed_auto_ids.contains(&a.id)
                            && a.leave_type == span.leave_type
                            && a.start_date <= span.end_date
                            && a.end_date >= span.start_date
                    })
                    .cloned()
                    .collect()
            })
            .unwrap_or_default();

        if let Some((primary, extras)) = matching_auto.split_first() {
            consumed_auto_ids.insert(primary.id);

            let primary_overlaps_locked = locked_ranges
                .iter()
                .any(|(ls, le, _)| primary.start_date <= *le && primary.end_date >= *ls);
            if primary_overlaps_locked {
                stats.unchanged += 1;
                continue;
            }

            for extra in extras {
                consumed_auto_ids.insert(extra.id);
                let extra_locked = locked_ranges
                    .iter()
                    .any(|(ls, le, _)| extra.start_date <= *le && extra.end_date >= *ls);
                if extra_locked {
                    continue;
                }
                let extra_id = extra.id;
                db::query!(tx, "DELETE FROM leave_records WHERE id = {extra_id}")
                    .delete()
                    .await?;
                stats.cleaned_stale += 1;
            }

            // Preserve days of existing auto-leave outside uploaded sheets (prevents single-day upload shrinking 5-day leave!)
            let (eff_start, eff_end, eff_total_days) =
                if is_span_covered_by_dates(primary.start_date, primary.end_date, &processed_set, holidays) {
                    (span.start_date, span.end_date, span.total_days)
                } else {
                    let merged_start = primary.start_date.min(span.start_date);
                    let merged_end = primary.end_date.max(span.end_date);
                    let mut wd: i16 = 0;
                    let mut d = merged_start;
                    while d <= merged_end {
                        if !is_weekend(d) && !holidays.contains(&d) {
                            wd = wd.saturating_add(1);
                        }
                        d += Duration::days(1);
                    }
                    (merged_start, merged_end, wd.max(1))
                };

            let eff_start_s = eff_start.format("%Y-%m-%d").to_string();
            let eff_end_s = eff_end.format("%Y-%m-%d").to_string();

            let unchanged = primary.start_date == eff_start
                && primary.end_date == eff_end
                && primary.total_days == eff_total_days
                && primary.reason == span.reason
                && primary.approval_status == "approved"
                && primary.is_excused;

            if unchanged {
                stats.unchanged += 1;
            } else {
                let primary_id = primary.id;
                let eff_note = format!("{AUTO_LEAVE_TAG} {original_filename} ({eff_total_days} hari kerja)");
                db::query!(
                    tx,
                    "UPDATE leave_records
                     SET start_date = CAST({eff_start_s} AS date),
                         end_date = CAST({eff_end_s} AS date),
                         total_days = {eff_total_days},
                         approval_status = 'approved',
                         is_excused = true,
                         reason = {reason},
                         approved_by = {actor_id},
                         approved_at = NOW(),
                         approval_notes = {eff_note},
                         updated_at = NOW()
                     WHERE id = {primary_id}"
                )
                .update()
                .await?;
                stats.updated += 1;
            }
            continue;
        }

        db::query!(
            tx,
            "INSERT INTO leave_records
                (employee_id, leave_type, start_date, end_date, total_days, approval_status, is_excused, reason, approved_by, approved_at, approval_notes, created_by, created_at, updated_at)
             VALUES
                ({emp_id}, {lt_str}, CAST({start_s} AS date), CAST({end_s} AS date), {total_days}, 'approved', true, {reason}, {actor_id}, NOW(), {approval_note}, {actor_id}, NOW(), NOW())"
        )
        .insert()
        .await?;
        stats.created += 1;
    }

    // Clean up stale auto-imported LeaveRecords whose working days are all within unlocked uploaded sheets
    for list in auto_by_emp.values() {
        for auto in list {
            if consumed_auto_ids.contains(&auto.id) {
                continue;
            }
            let overlaps_locked = locked_ranges
                .iter()
                .any(|(ls, le, _)| auto.start_date <= *le && auto.end_date >= *ls);
            if overlaps_locked {
                continue;
            }
            if is_span_covered_by_dates(auto.start_date, auto.end_date, &processed_set, holidays) {
                let stale_id = auto.id;
                db::query!(tx, "DELETE FROM leave_records WHERE id = {stale_id}")
                    .delete()
                    .await?;
                stats.cleaned_stale += 1;
            }
        }
    }

    Ok(stats)
}

fn is_span_covered_by_dates(
    start: NaiveDate,
    end: NaiveDate,
    processed_set: &HashSet<NaiveDate>,
    holidays: &HashSet<NaiveDate>,
) -> bool {
    let mut cur = start;
    let mut has_weekday = false;
    while cur <= end {
        if !is_weekend(cur) && !holidays.contains(&cur) {
            has_weekday = true;
            if !processed_set.contains(&cur) {
                return false;
            }
        }
        cur += Duration::days(1);
    }
    has_weekday || processed_set.contains(&start)
}

fn build_schedule_row(
    emp: &EmployeeMeta,
    date: NaiveDate,
    holidays: &HashSet<NaiveDate>,
    actor_id: Option<i64>,
) -> ScheduleInsertRow {
    let date_str = date.format("%Y-%m-%d").to_string();
    if emp.dept_code == "SEC" {
        return ScheduleInsertRow {
            employee_id: emp.id,
            work_date: date_str,
            shift_code: "SEC-SHIFT-1".to_string(),
            scheduled_start: "07:00:00".to_string(),
            scheduled_end: "15:00:00".to_string(),
            scheduled_minutes: REGULAR_NET_MINUTES,
            break_minutes: 0,
            is_working_day: true,
            source: SOURCE_NAME,
            created_by: actor_id,
        };
    }

    let weekend = is_weekend(date);
    let is_holiday = holidays.contains(&date);
    let off_day = weekend || is_holiday;
    let friday = is_friday(date);
    ScheduleInsertRow {
        employee_id: emp.id,
        work_date: date_str,
        shift_code: if is_holiday {
            "OFF-HOLIDAY".to_string()
        } else if weekend {
            "OFF-WEEKEND".to_string()
        } else if friday {
            "SHIFT-JUMAT".to_string()
        } else {
            "SHIFT-REG".to_string()
        },
        scheduled_start: REGULAR_START.to_string(),
        scheduled_end: if friday { FRIDAY_END } else { REGULAR_END }.to_string(),
        scheduled_minutes: if off_day { 0 } else { REGULAR_NET_MINUTES },
        break_minutes: if off_day {
            0
        } else if friday {
            FRIDAY_BREAK_MINUTES
        } else {
            REGULAR_BREAK_MINUTES
        },
        is_working_day: !off_day,
        source: SOURCE_NAME,
        created_by: actor_id,
    }
}

fn build_attendance_note(entry: &ParsedEntry) -> String {
    match entry.block {
        AbsenceBlock::Alpa => format!("Alpa — Rekap Absen Harian HRD ({})", entry.sheet),
        AbsenceBlock::Sakit => {
            let diag = entry.diagnosis.trim();
            if let Some(src_date) = entry.retroactive_from_date {
                let src_sheet = entry
                    .retroactive_from_sheet
                    .clone()
                    .unwrap_or_else(|| src_date.format("%Y-%m-%d").to_string());
                let streak = entry
                    .retroactive_streak_count
                    .map(|n| format!("{n}x"))
                    .unwrap_or_default();
                let prefix = if diag.is_empty() {
                    "Sakit".to_string()
                } else {
                    format!("Sakit: {diag}")
                };
                format!("{prefix} — Diubah otomatis dari Alpa (rujukan Sakit {streak} pada {src_sheet})")
            } else if !diag.is_empty() {
                format!("Sakit: {diag} — Rekap Absen Harian HRD")
            } else {
                format!("Sakit — Rekap Absen Harian HRD ({})", entry.sheet)
            }
        }
        AbsenceBlock::CutiIzin => {
            let lbl = if entry.leave_label.is_empty() {
                "Cuti / Izin"
            } else {
                &entry.leave_label
            };
            format!("{lbl} — Rekap Absen Harian HRD ({})", entry.sheet)
        }
    }
}

fn format_excel_detail(entry: &ParsedEntry) -> String {
    match entry.block {
        AbsenceBlock::Alpa => "Alpa".to_string(),
        AbsenceBlock::Sakit => {
            let diag = entry.diagnosis.trim();
            if diag.is_empty() {
                "Sakit".to_string()
            } else {
                format!("Sakit ({diag})")
            }
        }
        AbsenceBlock::CutiIzin => {
            if entry.leave_label.is_empty() {
                "Cuti / Izin".to_string()
            } else {
                entry.leave_label.clone()
            }
        }
    }
}

fn parse_sheet_date(raw_title: &str) -> Option<NaiveDate> {
    let trimmed = raw_title.trim();
    let sep = if trimmed.contains('-') {
        '-'
    } else if trimmed.contains('/') {
        '/'
    } else if trimmed.contains('.') {
        '.'
    } else {
        return None;
    };

    let parts: Vec<&str> = trimmed.split(sep).collect();
    if parts.len() != 3 {
        return None;
    }

    let day: u32 = parts[0].parse().ok()?;
    let month: u32 = parts[1].parse().ok()?;
    let year: i32 = parts[2].parse().ok()?;
    if !(1900..=2100).contains(&year) {
        return None;
    }

    NaiveDate::from_ymd_opt(year, month, day)
}

fn is_valid_year_month(s: &str) -> bool {
    let bytes = s.as_bytes();
    bytes.len() == 7
        && bytes[4] == b'-'
        && s[..4].chars().all(|c| c.is_ascii_digit())
        && s[5..].parse::<u32>().is_ok_and(|m| (1..=12).contains(&m))
}

fn normalize_nik(raw: &str) -> Option<String> {
    let cleaned = raw.trim().to_uppercase();
    if cleaned.is_empty() {
        return None;
    }
    let mut alpha_len = 0usize;
    let mut digit_len = 0usize;
    for ch in cleaned.chars() {
        if ch.is_ascii_uppercase() && digit_len == 0 {
            alpha_len += 1;
        } else if ch.is_ascii_digit() && alpha_len >= 2 {
            digit_len += 1;
        } else {
            return None;
        }
    }
    if (2..=6).contains(&alpha_len) && digit_len >= 1 {
        Some(cleaned)
    } else {
        None
    }
}

fn cell_text(range: &Range<Data>, row: u32, col: u32) -> String {
    let Some(val) = range.get_value((row, col)) else {
        return String::new();
    };
    let raw = match val {
        Data::Empty => return String::new(),
        Data::String(s) => s.clone(),
        Data::Float(f) => {
            if f.fract() == 0.0 {
                format!("{}", *f as i64)
            } else {
                f.to_string()
            }
        }
        Data::Int(i) => i.to_string(),
        Data::Bool(b) => b.to_string(),
        other => other.to_string(),
    };
    raw.split_whitespace().collect::<Vec<_>>().join(" ")
}

fn extract_streak_count(excel_name: &str) -> Option<usize> {
    for token in excel_name.split_whitespace() {
        let lower = token.to_ascii_lowercase();
        if let Some(num_part) = lower.strip_suffix('x')
            && !num_part.is_empty()
            && num_part.chars().all(|c| c.is_ascii_digit())
            && let Ok(n) = num_part.parse::<usize>()
            && n >= 2
        {
            return Some(n);
        }
    }
    None
}

fn previous_working_date(date: NaiveDate, holidays: &HashSet<NaiveDate>) -> NaiveDate {
    let mut cur = date - Duration::days(1);
    while is_weekend(cur) || holidays.contains(&cur) {
        cur -= Duration::days(1);
    }
    cur
}

fn map_leave_label(raw_label: &str) -> (String, String, LeaveType, AttendanceStatus) {
    let label = if raw_label.trim().is_empty() {
        "Cuti / Izin".to_string()
    } else {
        raw_label.trim().to_string()
    };
    let lower = label.to_lowercase();

    if lower.contains("tahunan") {
        (
            label,
            "cuti_tahunan".to_string(),
            LeaveType::Annual,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("keguguran") {
        (
            label,
            "cuti_keguguran".to_string(),
            LeaveType::Maternity,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("melahirkan") && lower.contains("istri") {
        (
            label,
            "izin_istri_melahirkan".to_string(),
            LeaveType::Paternity,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("melahirkan") {
        (
            label,
            "cuti_melahirkan".to_string(),
            LeaveType::Maternity,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("sakit") {
        (
            label,
            "sakit".to_string(),
            LeaveType::SickDoctor,
            AttendanceStatus::SickVerified,
        )
    } else if lower.contains("duka") || lower.contains("meninggal") {
        (
            label,
            "izin_duka".to_string(),
            LeaveType::Bereavement,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("dinas") || lower.contains("tugas") {
        (
            label,
            "dinas_resmi".to_string(),
            LeaveType::OfficialDuty,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("unpaid") || lower.contains("tanpa upah") {
        (
            label,
            "izin_unpaid".to_string(),
            LeaveType::Unpaid,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower.contains("khusus") {
        (
            label,
            "cuti_khusus".to_string(),
            LeaveType::Other,
            AttendanceStatus::ExcusedLeave,
        )
    } else if lower == "ijin" || lower == "izin" {
        (
            label,
            "ijin".to_string(),
            LeaveType::Other,
            AttendanceStatus::ExcusedLeave,
        )
    } else {
        (
            label,
            format!("lainnya_{}", lower.replace(' ', "_")),
            LeaveType::Other,
            AttendanceStatus::ExcusedLeave,
        )
    }
}
