use std::collections::{BTreeMap, HashMap, HashSet};
use std::path::Path;

use chrono::{Duration, NaiveDate, NaiveDateTime, NaiveTime, Timelike};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::holiday;
use crate::hrd::{
    AttendanceStatus, DEDUP_WINDOW_SECONDS, FRIDAY_BREAK_MINUTES, FRIDAY_END, GRACE_MINUTES, MORNING_OVERTIME_CUTOFF,
    REGULAR_BREAK_MINUTES, REGULAR_END, REGULAR_NET_MINUTES, REGULAR_START, indonesian_weekday_name, is_friday,
    is_weekend,
};

const AUDITABLE_ATTENDANCE: &str = r"App\Modules\Hrd\Models\AttendanceRecord";

#[derive(Clone, Copy)]
struct SecurityShift {
    code: &'static str,
    start: &'static str,
    end: &'static str,
    overnight: bool,
}

const SEC_S1: SecurityShift = SecurityShift {
    code: "SEC-SHIFT-1",
    start: "07:00:00",
    end: "15:00:00",
    overnight: false,
};
const SEC_S2: SecurityShift = SecurityShift {
    code: "SEC-SHIFT-2",
    start: "15:00:00",
    end: "23:00:00",
    overnight: false,
};
const SEC_S3: SecurityShift = SecurityShift {
    code: "SEC-SHIFT-3",
    start: "23:00:00",
    end: "07:00:00",
    overnight: true,
};

#[derive(Clone, Debug)]
struct EmployeeMeta {
    id: i64,
    dept_code: String,
    join_date: Option<NaiveDate>,
    exit_date: Option<NaiveDate>,
}

#[derive(Clone, Debug)]
struct ScanEvent {
    ts: NaiveDateTime,
    status: &'static str, // "MASUK" | "PULANG" | "UNKNOWN"
    raw_status: String,
}

#[derive(Serialize)]
struct ScheduleUpsertRow {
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
    clock_in: Option<String>,
    clock_out: Option<String>,
    late_minutes: i16,
    early_leave_minutes: i16,
    actual_work_minutes: i16,
    status: &'static str,
    fingerprint_device_id: &'static str,
    source: &'static str,
    raw_payload: serde_json::Value,
    is_locked: bool,
    notes: String,
    recorded_by: Option<i64>,
}

#[derive(Debug, Serialize)]
pub struct FingerprintImportReport {
    pub format: &'static str,
    pub total_raw_lines: usize,
    pub valid_scans: usize,
    pub ignored_noise_lines: usize,
    pub matched_employees: usize,
    pub security_employees: usize,
    pub imported: usize,
    pub schedules_written: usize,
    pub present_days: usize,
    pub late_days: usize,
    pub absent_days: usize,
    pub morning_overtime_days: usize,
    pub holiday_overtime_days: usize,
    pub security_shifts_imported: usize,
    pub skipped: usize,
    pub unmatched_pins: Vec<String>,
    pub date_from: Option<String>,
    pub date_to: Option<String>,
    pub errors: Vec<String>,
}

/// Detect PT YoungHyun Star's 3-column headerless raw fingerprint machine CSV export:
/// `YYYY-MM-DD HH:MM:SS,MASUK|PULANG|??,PIN`.
pub fn is_raw_machine_csv(bytes: &[u8]) -> bool {
    let mut rdr = csv::ReaderBuilder::new()
        .has_headers(false)
        .flexible(true)
        .from_reader(bytes);

    let mut checked = 0usize;
    let mut matched = 0usize;

    for record in rdr.records() {
        let Ok(row) = record else { break };
        if row.iter().all(|v| v.trim().is_empty()) {
            continue;
        }
        checked += 1;
        let col0 = row.get(0).unwrap_or("").trim().trim_start_matches('\u{feff}');
        if row.len() >= 3 && NaiveDateTime::parse_from_str(col0, "%Y-%m-%d %H:%M:%S").is_ok() {
            matched += 1;
        }
        if checked >= 10 {
            break;
        }
    }

    checked > 0 && matched == checked
}

pub async fn import_from_path(
    path: impl AsRef<Path>,
    original_filename: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<FingerprintImportReport> {
    let bytes = tokio::fs::read(path.as_ref()).await?;
    import_from_bytes(&bytes, original_filename, actor_id, request).await
}

pub async fn import_from_bytes(
    bytes: &[u8],
    original_filename: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<FingerprintImportReport> {
    import_from_bytes_inner(bytes, original_filename, actor_id, request, true).await
}

pub async fn import_from_bytes_confirmed(
    bytes: &[u8],
    original_filename: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
    confirm_overwrite: bool,
) -> laravel::Result<FingerprintImportReport> {
    import_from_bytes_inner(bytes, original_filename, actor_id, request, confirm_overwrite).await
}

async fn import_from_bytes_inner(
    bytes: &[u8],
    original_filename: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
    confirm_overwrite: bool,
) -> laravel::Result<FingerprintImportReport> {
    // Load employees indexed by exact uppercase code & numeric PIN suffix (+ exit dates for exited workers)
    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, COALESCE(d.code, '') AS dept_code,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS join_date,
                (SELECT TO_CHAR(MIN(m.effective_date), 'YYYY-MM-DD')
                 FROM employee_movements m
                 WHERE m.employee_id = e.id
                   AND m.to_employment_status IN ('resigned', 'terminated', 'retired')) AS exit_date
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.deleted_at IS NULL"
    )
    .select()
    .await?;

    let mut by_exact: HashMap<String, EmployeeMeta> = HashMap::with_capacity(emp_rows.len());
    let mut by_numeric: HashMap<String, EmployeeMeta> = HashMap::with_capacity(emp_rows.len());
    let mut ambiguous_numeric: HashSet<String> = HashSet::new();

    for row in emp_rows {
        let code = row.try_get::<String>("employee_code")?.trim().to_uppercase();
        let join_date_str: Option<String> = row.try_get("join_date")?;
        let join_date = join_date_str
            .as_deref()
            .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok());
        let exit_date_str: Option<String> = row.try_get("exit_date")?;
        let exit_date = exit_date_str
            .as_deref()
            .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok());

        let meta = EmployeeMeta {
            id: row.try_get("id")?,
            dept_code: row.try_get::<String>("dept_code")?.trim().to_uppercase(),
            join_date,
            exit_date,
        };

        if let Some(digits) = extract_trailing_digits(&code)
            && !ambiguous_numeric.contains(&digits)
        {
            match by_numeric.entry(digits.clone()) {
                std::collections::hash_map::Entry::Occupied(entry) => {
                    entry.remove();
                    ambiguous_numeric.insert(digits);
                }
                std::collections::hash_map::Entry::Vacant(entry) => {
                    entry.insert(meta.clone());
                }
            }
        }
        by_exact.insert(code, meta);
    }

    let mut rdr = csv::ReaderBuilder::new()
        .has_headers(false)
        .flexible(true)
        .from_reader(bytes);

    let mut total_raw_lines = 0usize;
    let mut valid_scans = 0usize;
    let mut ignored_noise_lines = 0usize;
    let mut events_by_emp: HashMap<i64, Vec<ScanEvent>> = HashMap::new();
    let mut matched_emp_map: HashMap<i64, EmployeeMeta> = HashMap::new();
    let mut unmatched_pin_counts: BTreeMap<String, usize> = BTreeMap::new();
    let mut all_count_per_date: BTreeMap<NaiveDate, usize> = BTreeMap::new();
    let mut pulang_count_per_date: BTreeMap<NaiveDate, usize> = BTreeMap::new();

    for rec in rdr.records() {
        let Ok(row) = rec else {
            ignored_noise_lines += 1;
            continue;
        };
        if row.iter().all(|v| v.trim().is_empty()) {
            continue;
        }
        total_raw_lines += 1;

        let ts_str = row.get(0).unwrap_or("").trim().trim_start_matches('\u{feff}');
        let raw_status = row.get(1).unwrap_or("").trim().to_uppercase();
        let pin_raw = row.get(2).unwrap_or("").trim();

        if pin_raw.is_empty() || pin_raw == "0" {
            ignored_noise_lines += 1;
            continue;
        }

        let Ok(ts) = NaiveDateTime::parse_from_str(ts_str, "%Y-%m-%d %H:%M:%S") else {
            ignored_noise_lines += 1;
            continue;
        };

        let Some(emp) = resolve_employee_by_pin(pin_raw, &by_exact, &by_numeric) else {
            *unmatched_pin_counts.entry(pin_raw.to_string()).or_insert(0) += 1;
            continue;
        };

        valid_scans += 1;
        let d = ts.date();
        *all_count_per_date.entry(d).or_insert(0) += 1;
        if raw_status == "PULANG" {
            *pulang_count_per_date.entry(d).or_insert(0) += 1;
        }

        let norm_status = match raw_status.as_str() {
            "MASUK" => "MASUK",
            "PULANG" => "PULANG",
            _ => "UNKNOWN",
        };

        matched_emp_map.entry(emp.id).or_insert_with(|| emp.clone());
        events_by_emp.entry(emp.id).or_default().push(ScanEvent {
            ts,
            status: norm_status,
            raw_status,
        });
    }

    if matched_emp_map.is_empty() {
        let unmatched_pins: Vec<String> = unmatched_pin_counts.keys().cloned().collect();
        let errors = unmatched_pins
            .iter()
            .take(10)
            .map(|p| format!("PIN '{p}' tidak cocok dengan karyawan mana pun di Master Karyawan."))
            .collect();

        return Ok(FingerprintImportReport {
            format: "raw_machine_csv",
            total_raw_lines,
            valid_scans: 0,
            ignored_noise_lines,
            matched_employees: 0,
            security_employees: 0,
            imported: 0,
            schedules_written: 0,
            present_days: 0,
            late_days: 0,
            absent_days: 0,
            morning_overtime_days: 0,
            holiday_overtime_days: 0,
            security_shifts_imported: 0,
            skipped: unmatched_pins.len(),
            unmatched_pins,
            date_from: None,
            date_to: None,
            errors,
        });
    }

    let dates_sorted: Vec<NaiveDate> = all_count_per_date.keys().copied().collect();
    let min_date = *dates_sorted.first().expect("non-empty dates");
    let max_date = *dates_sorted.last().expect("non-empty dates");

    let pulang_threshold = (matched_emp_map.len() / 4).clamp(1, 20);
    let last_completed_date = dates_sorted
        .iter()
        .rev()
        .copied()
        .find(|d| pulang_count_per_date.get(d).copied().unwrap_or(0) >= pulang_threshold)
        .unwrap_or_else(|| {
            if dates_sorted.len() > 1 {
                dates_sorted[dates_sorted.len() - 2]
            } else {
                max_date
            }
        });

    let locked_ranges = governance::locked_date_ranges().await?;
    let holidays = holiday::holiday_dates_in_range(min_date, max_date).await?;
    let min_str = min_date.format("%Y-%m-%d").to_string();
    let max_str = max_date.format("%Y-%m-%d").to_string();
    let matched_emp_ids: Vec<i64> = matched_emp_map.keys().copied().collect();
    let matched_ids_json = serde_json::to_string(&matched_emp_ids)?;

    // Pre-load protected attendance records (locked, manual_verified, leave_sync) so we NEVER overwrite them
    let protected_rows = db::query!(
        "SELECT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS att_date
         FROM attendance_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({matched_ids_json} AS jsonb)))
           AND attendance_date >= CAST({min_str} AS date)
           AND attendance_date <= CAST({max_str} AS date)
           AND (is_locked = true OR source IN ('manual_verified', 'leave_sync', 'hrd_absence_excel'))"
    )
    .select()
    .await?;

    let mut protected_records: HashSet<(i64, NaiveDate)> = HashSet::with_capacity(protected_rows.len());
    for row in protected_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let d_str: String = row.try_get("att_date")?;
        if let Ok(d) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
            protected_records.insert((emp_id, d));
        }
    }

    // Pre-load approved excused leaves in date range
    let leave_rows = db::query!(
        "SELECT employee_id, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date, TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
         FROM leave_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({matched_ids_json} AS jsonb)))
           AND approval_status = 'approved'
           AND is_excused = true
           AND start_date <= CAST({max_str} AS date)
           AND end_date >= CAST({min_str} AS date)"
    )
    .select()
    .await?;

    let mut excused_leave_dates: HashSet<(i64, NaiveDate)> = HashSet::new();
    for row in leave_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let s_str: String = row.try_get("s_date")?;
        let e_str: String = row.try_get("e_date")?;
        if let (Ok(s), Ok(e)) = (
            NaiveDate::parse_from_str(&s_str, "%Y-%m-%d"),
            NaiveDate::parse_from_str(&e_str, "%Y-%m-%d"),
        ) {
            let mut cur = s.max(min_date);
            let lim = e.min(max_date);
            while cur <= lim {
                excused_leave_dates.insert((emp_id, cur));
                cur += Duration::days(1);
            }
        }
    }

    let mut schedule_rows: Vec<ScheduleUpsertRow> = Vec::new();
    let mut attendance_rows: Vec<AttendanceUpsertRow> = Vec::new();

    let mut security_employees = 0usize;
    let mut present_days = 0usize;
    let mut late_days = 0usize;
    let mut absent_days = 0usize;
    let mut morning_overtime_days = 0usize;
    let mut holiday_overtime_days = 0usize;
    let mut security_shifts_imported = 0usize;
    let mut skipped_protected = 0usize;

    let mut emp_ids_sorted: Vec<i64> = events_by_emp.keys().copied().collect();
    emp_ids_sorted.sort_unstable();

    for emp_id in emp_ids_sorted {
        let emp = &matched_emp_map[&emp_id];
        let mut raw_events = events_by_emp.remove(&emp_id).unwrap_or_default();
        raw_events.sort_by_key(|ev| ev.ts);
        let events = deduplicate_events(raw_events);

        if emp.dept_code == "SEC" {
            security_employees += 1;
            let res = process_security_employee(
                emp,
                &events,
                min_date,
                max_date,
                &protected_records,
                &locked_ranges,
                actor_id,
            );
            schedule_rows.extend(res.schedules);
            for rec in res.records {
                security_shifts_imported += 1;
                if rec.status == AttendanceStatus::Late.as_str() {
                    late_days += 1;
                } else {
                    present_days += 1;
                }
                attendance_rows.push(rec);
            }
            skipped_protected += res.skipped_protected;
        } else {
            let res = process_regular_employee(
                emp,
                &events,
                min_date,
                max_date,
                last_completed_date,
                &protected_records,
                &excused_leave_dates,
                &holidays,
                &locked_ranges,
                actor_id,
            );
            schedule_rows.extend(res.schedules);
            for rec in res.records {
                if rec.status == AttendanceStatus::Late.as_str() {
                    late_days += 1;
                } else if rec.status == AttendanceStatus::UnexcusedAbsent.as_str() {
                    absent_days += 1;
                } else {
                    present_days += 1;
                }
                attendance_rows.push(rec);
            }
            morning_overtime_days += res.morning_overtime_days;
            holiday_overtime_days += res.holiday_overtime_days;
            skipped_protected += res.skipped_protected;
        }
    }

    if !confirm_overwrite && (!attendance_rows.is_empty() || !schedule_rows.is_empty()) {
        #[derive(Serialize)]
        struct AttendanceKey<'a> {
            employee_id: i64,
            attendance_date: &'a str,
        }
        #[derive(Serialize)]
        struct ScheduleKey<'a> {
            employee_id: i64,
            work_date: &'a str,
        }

        let mut existing_attendance: i64 = 0;
        for chunk in attendance_rows.chunks(5000) {
            let keys: Vec<AttendanceKey<'_>> = chunk
                .iter()
                .map(|r| AttendanceKey {
                    employee_id: r.employee_id,
                    attendance_date: &r.attendance_date,
                })
                .collect();
            let attendance_payload = serde_json::to_string(&keys)?;
            let count: i64 = db::query!(
                "SELECT COUNT(*)::bigint AS count
                 FROM attendance_records
                 WHERE (employee_id, attendance_date) IN (
                    SELECT r.employee_id, r.attendance_date
                    FROM jsonb_to_recordset(CAST({attendance_payload} AS jsonb)) AS r(employee_id bigint, attendance_date date)
                 )
                   AND is_locked = false
                   AND source NOT IN ('manual_verified', 'leave_sync', 'hrd_absence_excel')"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            existing_attendance += count;
        }

        let mut existing_schedules: i64 = 0;
        for chunk in schedule_rows.chunks(5000) {
            let keys: Vec<ScheduleKey<'_>> = chunk
                .iter()
                .map(|r| ScheduleKey {
                    employee_id: r.employee_id,
                    work_date: &r.work_date,
                })
                .collect();
            let schedule_payload = serde_json::to_string(&keys)?;
            let count: i64 = db::query!(
                "SELECT COUNT(*)::bigint AS count
                 FROM attendance_schedules
                 WHERE (employee_id, work_date) IN (
                    SELECT r.employee_id, r.work_date
                    FROM jsonb_to_recordset(CAST({schedule_payload} AS jsonb)) AS r(employee_id bigint, work_date date)
                 )"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            existing_schedules += count;
        }

        if existing_attendance > 0 || existing_schedules > 0 {
            invalid!(confirm_overwrite => format!(
                "Impor fingerprint akan menimpa {} absensi dan {} jadwal yang sudah ada. Konfirmasi timpaan diperlukan.",
                existing_attendance, existing_schedules
            ));
        }
    }

    // Batch atomic PostgreSQL upserts using jsonb_to_recordset (1 round-trip per 1,000 rows!)
    db::transaction(async |tx| {
        for chunk in schedule_rows.chunks(1000) {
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
                 ON CONFLICT (employee_id, work_date) DO UPDATE SET
                    shift_code = EXCLUDED.shift_code,
                    scheduled_start = EXCLUDED.scheduled_start,
                    scheduled_end = EXCLUDED.scheduled_end,
                    scheduled_minutes = EXCLUDED.scheduled_minutes,
                    break_minutes = EXCLUDED.break_minutes,
                    is_working_day = EXCLUDED.is_working_day,
                    source = EXCLUDED.source,
                    created_by = EXCLUDED.created_by,
                    updated_at = NOW()"
            )
            .insert()
            .await?;
        }

        for chunk in attendance_rows.chunks(1000) {
            let payload = serde_json::to_string(chunk)?;
            db::query!(
                tx,
                "INSERT INTO attendance_records
                    (employee_id, attendance_date, clock_in, clock_out, late_minutes, early_leave_minutes, actual_work_minutes, status, fingerprint_device_id, source, raw_payload, is_locked, notes, recorded_by, created_at, updated_at)
                 SELECT
                    r.employee_id, r.attendance_date, r.clock_in, r.clock_out, r.late_minutes, r.early_leave_minutes, r.actual_work_minutes, r.status, r.fingerprint_device_id, r.source, r.raw_payload, r.is_locked, r.notes, r.recorded_by, NOW(), NOW()
                 FROM jsonb_to_recordset(CAST({payload} AS jsonb)) AS r(
                    employee_id bigint,
                    attendance_date date,
                    clock_in time,
                    clock_out time,
                    late_minutes smallint,
                    early_leave_minutes smallint,
                    actual_work_minutes smallint,
                    status varchar(30),
                    fingerprint_device_id varchar(60),
                    source varchar(40),
                    raw_payload jsonb,
                    is_locked boolean,
                    notes text,
                    recorded_by bigint
                 )
                 ON CONFLICT (employee_id, attendance_date) DO UPDATE SET
                    clock_in = EXCLUDED.clock_in,
                    clock_out = EXCLUDED.clock_out,
                    late_minutes = EXCLUDED.late_minutes,
                    early_leave_minutes = EXCLUDED.early_leave_minutes,
                    actual_work_minutes = EXCLUDED.actual_work_minutes,
                    status = EXCLUDED.status,
                    fingerprint_device_id = EXCLUDED.fingerprint_device_id,
                    source = EXCLUDED.source,
                    raw_payload = EXCLUDED.raw_payload,
                    notes = EXCLUDED.notes,
                    recorded_by = EXCLUDED.recorded_by,
                    updated_at = NOW()
                 WHERE attendance_records.is_locked = false
                   AND attendance_records.source NOT IN ('manual_verified', 'leave_sync', 'hrd_absence_excel')"
            )
            .insert()
            .await?;
        }

        Ok(())
    })
    .await?;

    let unmatched_pins: Vec<String> = unmatched_pin_counts.keys().cloned().collect();
    let errors: Vec<String> = unmatched_pin_counts
        .iter()
        .take(10)
        .map(|(pin, cnt)| format!("PIN '{pin}' ({cnt} scan) tidak terdaftar di Master Karyawan (dilewati)."))
        .collect();

    let imported = attendance_rows.len();
    let schedules_written = schedule_rows.len();
    let matched_employees = matched_emp_map.len();

    let audit_values = json!({
        "filename": original_filename,
        "date_from": min_str,
        "date_to": max_str,
        "total_raw_lines": total_raw_lines,
        "valid_scans": valid_scans,
        "matched_employees": matched_employees,
        "security_employees": security_employees,
        "records_upserted": imported,
        "schedules_upserted": schedules_written,
        "present_days": present_days,
        "late_days": late_days,
        "absent_days": absent_days,
        "morning_overtime_days": morning_overtime_days,
        "holiday_overtime_days": holiday_overtime_days,
        "unmatched_pins": unmatched_pins,
    });

    audit::record(
        actor_id,
        "hrd_fingerprint_raw_csv_imported",
        AUDITABLE_ATTENDANCE,
        None,
        None,
        Some(&audit_values),
        Some(&format!(
            "Impor log mesin fingerprint mentah ({original_filename}) periode {min_str} s/d {max_str}"
        )),
        None,
        request,
    )
    .await?;

    Ok(FingerprintImportReport {
        format: "raw_machine_csv",
        total_raw_lines,
        valid_scans,
        ignored_noise_lines,
        matched_employees,
        security_employees,
        imported,
        schedules_written,
        present_days,
        late_days,
        absent_days,
        morning_overtime_days,
        holiday_overtime_days,
        security_shifts_imported,
        skipped: unmatched_pins.len() + skipped_protected,
        unmatched_pins,
        date_from: Some(min_str),
        date_to: Some(max_str),
        errors,
    })
}

fn extract_trailing_digits(code: &str) -> Option<String> {
    let mut seen_alpha = false;
    let mut digits = String::new();
    for ch in code.chars() {
        if ch.is_ascii_alphabetic() && digits.is_empty() {
            seen_alpha = true;
        } else if ch.is_ascii_digit() && seen_alpha {
            digits.push(ch);
        } else {
            return None;
        }
    }
    if !seen_alpha || digits.is_empty() {
        return None;
    }
    let trimmed = digits.trim_start_matches('0');
    if trimmed.is_empty() {
        None
    } else {
        Some(trimmed.to_string())
    }
}

fn resolve_employee_by_pin<'a>(
    pin_raw: &str,
    by_exact: &'a HashMap<String, EmployeeMeta>,
    by_numeric: &'a HashMap<String, EmployeeMeta>,
) -> Option<&'a EmployeeMeta> {
    let upper = pin_raw.trim().to_uppercase();
    if let Some(emp) = by_exact.get(&upper) {
        return Some(emp);
    }

    let digits: String = upper.chars().filter(|c| c.is_ascii_digit()).collect();
    let trimmed = digits.trim_start_matches('0');
    if trimmed.is_empty() {
        return None;
    }

    by_numeric
        .get(trimmed)
        .or_else(|| by_exact.get(&format!("YHS{trimmed}")))
}

fn deduplicate_events(sorted: Vec<ScanEvent>) -> Vec<ScanEvent> {
    let mut result: Vec<ScanEvent> = Vec::with_capacity(sorted.len());
    for ev in sorted {
        if let Some(last) = result.last_mut() {
            let diff_sec = (ev.ts - last.ts).num_seconds();
            if ev.status == last.status && diff_sec <= DEDUP_WINDOW_SECONDS {
                if ev.status == "PULANG" {
                    *last = ev;
                }
                continue;
            }
        }
        result.push(ev);
    }
    result
}

struct RegularProcessResult {
    schedules: Vec<ScheduleUpsertRow>,
    records: Vec<AttendanceUpsertRow>,
    morning_overtime_days: usize,
    holiday_overtime_days: usize,
    skipped_protected: usize,
}

#[derive(Default)]
struct DailyPunch {
    clock_in: Option<NaiveDateTime>,
    clock_out: Option<NaiveDateTime>,
    punches: Vec<String>,
}

fn is_date_in_locked_ranges(date: NaiveDate, locked_ranges: &[(NaiveDate, NaiveDate, String)]) -> bool {
    locked_ranges.iter().any(|(s, e, _)| date >= *s && date <= *e)
}

#[allow(clippy::too_many_arguments)]
fn process_regular_employee(
    emp: &EmployeeMeta,
    events: &[ScanEvent],
    min_date: NaiveDate,
    max_date: NaiveDate,
    last_completed_date: NaiveDate,
    protected: &HashSet<(i64, NaiveDate)>,
    excused_leaves: &HashSet<(i64, NaiveDate)>,
    holidays: &HashSet<NaiveDate>,
    locked_ranges: &[(NaiveDate, NaiveDate, String)],
    actor_id: Option<i64>,
) -> RegularProcessResult {
    let mut by_date: HashMap<NaiveDate, DailyPunch> = HashMap::new();
    for ev in events {
        let entry = by_date.entry(ev.ts.date()).or_default();
        entry
            .punches
            .push(format!("{} {}", ev.ts.format("%H:%M:%S"), ev.raw_status));

        let eff_type = if ev.status == "UNKNOWN" {
            if ev.ts.hour() < 12 { "MASUK" } else { "PULANG" }
        } else {
            ev.status
        };

        if eff_type == "MASUK" {
            if entry.clock_in.is_none_or(|prev| ev.ts < prev) {
                entry.clock_in = Some(ev.ts);
            }
        } else if entry.clock_out.is_none_or(|prev| ev.ts > prev) {
            entry.clock_out = Some(ev.ts);
        }
    }

    // Sanitize morning double-tap / accidental PULANG button before or within 30m of MASUK
    for p in by_date.values_mut() {
        match (p.clock_in, p.clock_out) {
            (Some(in_ts), Some(out_ts)) if (out_ts - in_ts) <= Duration::minutes(30) => {
                p.clock_out = None;
            }
            (None, Some(out_ts)) if out_ts.hour() < 11 => {
                p.clock_in = Some(out_ts);
                p.clock_out = None;
            }
            _ => {}
        }
    }

    let mut schedules = Vec::new();
    let mut records = Vec::new();
    let mut morning_overtime_days = 0usize;
    let mut holiday_overtime_days = 0usize;
    let mut skipped_protected = 0usize;

    let sched_start_t = NaiveTime::parse_from_str(REGULAR_START, "%H:%M:%S").unwrap();
    let reg_end_t = NaiveTime::parse_from_str(REGULAR_END, "%H:%M:%S").unwrap();
    let fri_end_t = NaiveTime::parse_from_str(FRIDAY_END, "%H:%M:%S").unwrap();
    let morning_cutoff_t = NaiveTime::parse_from_str(MORNING_OVERTIME_CUTOFF, "%H:%M:%S").unwrap();

    let mut day = min_date;
    while day <= max_date {
        if emp.join_date.is_some_and(|jd| day < jd) || emp.exit_date.is_some_and(|ed| day >= ed) {
            day += Duration::days(1);
            continue;
        }
        if is_date_in_locked_ranges(day, locked_ranges) || protected.contains(&(emp.id, day)) {
            if by_date.contains_key(&day) {
                skipped_protected += 1;
            }
            day += Duration::days(1);
            continue;
        }

        let date_str = day.format("%Y-%m-%d").to_string();
        let weekend = is_weekend(day);
        let is_holiday = holidays.contains(&day);
        let off_day = weekend || is_holiday;
        let friday = is_friday(day);
        let completed = day <= last_completed_date;
        let punch = by_date.get(&day);

        let day_end_str = if friday { FRIDAY_END } else { REGULAR_END };
        let day_break_min = if friday {
            FRIDAY_BREAK_MINUTES
        } else {
            REGULAR_BREAK_MINUTES
        };
        let day_shift_code = if is_holiday {
            "OFF-HOLIDAY"
        } else if weekend {
            "OFF-WEEKEND"
        } else if friday {
            "SHIFT-JUMAT"
        } else {
            "SHIFT-REG"
        };

        if completed || punch.is_some() {
            schedules.push(ScheduleUpsertRow {
                employee_id: emp.id,
                work_date: date_str.clone(),
                shift_code: day_shift_code.to_string(),
                scheduled_start: REGULAR_START.to_string(),
                scheduled_end: day_end_str.to_string(),
                scheduled_minutes: if off_day { 0 } else { REGULAR_NET_MINUTES },
                break_minutes: if off_day { 0 } else { day_break_min },
                is_working_day: !off_day,
                source: "fingerprint_import",
                created_by: actor_id,
            });
        }

        if let Some(p) = punch {
            let clock_in = p.clock_in.map(|t| t.format("%H:%M:%S").to_string());
            let clock_out = p.clock_out.map(|t| t.format("%H:%M:%S").to_string());

            if off_day {
                holiday_overtime_days += 1;
                let actual_work = compute_regular_worked_minutes(p.clock_in, p.clock_out, REGULAR_BREAK_MINUTES);
                records.push(AttendanceUpsertRow {
                    employee_id: emp.id,
                    attendance_date: date_str,
                    clock_in,
                    clock_out,
                    late_minutes: 0,
                    early_leave_minutes: 0,
                    actual_work_minutes: actual_work,
                    status: AttendanceStatus::Present.as_str(),
                    fingerprint_device_id: "FP-YHS-CSV",
                    source: "fingerprint_import",
                    raw_payload: json!({
                        "format": "raw_machine_csv",
                        "shift_code": day_shift_code,
                        "is_holiday_overtime": true,
                        "punches": p.punches,
                    }),
                    is_locked: false,
                    notes: format!("Lembur Hari Libur ({})", indonesian_weekday_name(day)),
                    recorded_by: actor_id,
                });
                day += Duration::days(1);
                continue;
            }

            let sched_start = day.and_time(sched_start_t);
            let sched_end = day.and_time(if friday { fri_end_t } else { reg_end_t });
            let morning_cutoff = day.and_time(morning_cutoff_t);

            let mut late_minutes = 0i16;
            // Policy: early-leave penalty removed — only late check-in is penalized.
            let early_leave_minutes = 0i16;
            let mut is_morning_ot = false;
            let mut morning_ot_min = 0i64;
            let mut notes_parts: Vec<String> = Vec::new();

            if let Some(in_ts) = p.clock_in {
                if in_ts < morning_cutoff {
                    is_morning_ot = true;
                    morning_overtime_days += 1;
                    morning_ot_min = (sched_start - in_ts).num_minutes();
                    notes_parts.push(format!("Lembur Pagi (masuk {})", in_ts.format("%H:%M")));
                } else {
                    let diff_late = (in_ts - sched_start).num_minutes();
                    if diff_late > GRACE_MINUTES {
                        late_minutes = diff_late.clamp(0, i16::MAX as i64) as i16;
                    }
                }
            }

            if let Some(out_ts) = p.clock_out {
                let after_ot = (out_ts - sched_end).num_minutes();
                if after_ot >= 30 {
                    notes_parts.push(format!("Lembur Sore (+{after_ot} mnt)"));
                }
            } else if !completed {
                notes_parts.push("Scan masuk hari berjalan (belum pulang)".to_string());
            } else {
                notes_parts.push("Hanya scan masuk (tanpa scan pulang)".to_string());
            }

            let actual_work = if p.clock_in.is_some() && p.clock_out.is_some() {
                compute_regular_worked_minutes(p.clock_in, p.clock_out, day_break_min)
            } else {
                (REGULAR_NET_MINUTES - late_minutes).max(0)
            };
            let status = if late_minutes > 0 {
                AttendanceStatus::Late.as_str()
            } else {
                AttendanceStatus::Present.as_str()
            };
            let default_note = if friday {
                "Impor fingerprint mesin (Jumat 07:30–17:00, istirahat 90m)"
            } else {
                "Impor fingerprint mesin (07:30–16:30, istirahat 60m)"
            };

            records.push(AttendanceUpsertRow {
                employee_id: emp.id,
                attendance_date: date_str,
                clock_in,
                clock_out,
                late_minutes,
                early_leave_minutes,
                actual_work_minutes: actual_work,
                status,
                fingerprint_device_id: "FP-YHS-CSV",
                source: "fingerprint_import",
                raw_payload: json!({
                    "format": "raw_machine_csv",
                    "shift_code": day_shift_code,
                    "break_minutes": day_break_min,
                    "is_morning_overtime": is_morning_ot,
                    "morning_overtime_minutes": morning_ot_min,
                    "is_holiday_overtime": false,
                    "punches": p.punches,
                }),
                is_locked: false,
                notes: if notes_parts.is_empty() {
                    default_note.to_string()
                } else {
                    notes_parts.join(" · ")
                },
                recorded_by: actor_id,
            });
        } else if !off_day && completed && !excused_leaves.contains(&(emp.id, day)) {
            records.push(AttendanceUpsertRow {
                employee_id: emp.id,
                attendance_date: date_str,
                clock_in: None,
                clock_out: None,
                late_minutes: 0,
                early_leave_minutes: 0,
                actual_work_minutes: 0,
                status: AttendanceStatus::UnexcusedAbsent.as_str(),
                fingerprint_device_id: "FP-YHS-CSV",
                source: "fingerprint_import",
                raw_payload: json!({
                    "format": "raw_machine_csv",
                    "shift_code": day_shift_code,
                    "auto_absent_no_punch": true,
                }),
                is_locked: false,
                notes: "Tidak ada log fingerprint pada hari kerja (dapat diganti cuti/sakit HRD)".to_string(),
                recorded_by: actor_id,
            });
        }

        day += Duration::days(1);
    }

    RegularProcessResult {
        schedules,
        records,
        morning_overtime_days,
        holiday_overtime_days,
        skipped_protected,
    }
}

struct SecurityProcessResult {
    schedules: Vec<ScheduleUpsertRow>,
    records: Vec<AttendanceUpsertRow>,
    skipped_protected: usize,
}

struct SecuritySession {
    shift: SecurityShift,
    clock_in: Option<NaiveDateTime>,
    clock_out: Option<NaiveDateTime>,
    punches: Vec<String>,
}

fn process_security_employee(
    emp: &EmployeeMeta,
    events: &[ScanEvent],
    min_date: NaiveDate,
    max_date: NaiveDate,
    protected: &HashSet<(i64, NaiveDate)>,
    locked_ranges: &[(NaiveDate, NaiveDate, String)],
    actor_id: Option<i64>,
) -> SecurityProcessResult {
    let mut sessions_by_date: HashMap<NaiveDate, SecuritySession> = HashMap::new();
    let count = events.len();
    let mut consumed = vec![false; count];

    for i in 0..count {
        if consumed[i] {
            continue;
        }
        let ev = &events[i];
        let is_start = ev.status == "MASUK" || (ev.status == "UNKNOWN" && !(6..=9).contains(&ev.ts.hour()));

        if is_start {
            if i > 0 && consumed[i - 1] && (ev.ts - events[i - 1].ts).num_seconds() <= DEDUP_WINDOW_SECONDS {
                continue;
            }

            let in_ts = ev.ts;
            let mut out_ts: Option<NaiveDateTime> = None;
            let mut punches = vec![format!("{} {}", in_ts.format("%Y-%m-%d %H:%M:%S"), ev.raw_status)];

            for j in (i + 1)..count {
                if consumed[j] {
                    continue;
                }
                let next = &events[j];
                let hours_diff = (next.ts - in_ts).num_seconds() as f64 / 3600.0;
                if hours_diff > 16.0 {
                    break;
                }
                if next.status == "MASUK" && hours_diff >= 4.0 {
                    break;
                }
                let is_checkout_scan = next.status == "PULANG"
                    || (next.status == "UNKNOWN" && (5..=11).contains(&next.ts.hour()));
                if is_checkout_scan && hours_diff >= 1.5 {
                    out_ts = Some(next.ts);
                    consumed[j] = true;
                    punches.push(format!("{} {}", next.ts.format("%Y-%m-%d %H:%M:%S"), next.raw_status));
                    break;
                }
            }

            let shift = detect_security_shift_from_in(in_ts, out_ts);
            let anchor_date = if shift.overnight && in_ts.hour() < 4 {
                in_ts.date() - Duration::days(1)
            } else {
                in_ts.date()
            };

            sessions_by_date.insert(
                anchor_date,
                SecuritySession {
                    shift,
                    clock_in: Some(in_ts),
                    clock_out: out_ts,
                    punches,
                },
            );
        } else if ev.status == "PULANG" || ev.status == "UNKNOWN" {
            let out_ts = ev.ts;
            if out_ts.date() == min_date && out_ts.hour() <= 10 {
                continue;
            }
            let shift = detect_security_shift_from_out(out_ts);
            let d = if (shift.overnight && out_ts.hour() < 12) || (shift.code == SEC_S2.code && out_ts.hour() < 3) {
                out_ts.date() - Duration::days(1)
            } else {
                out_ts.date()
            };
            if d < min_date {
                continue;
            }
            sessions_by_date.entry(d).or_insert_with(|| SecuritySession {
                shift,
                clock_in: None,
                clock_out: Some(out_ts),
                punches: vec![format!("{} {}", out_ts.format("%Y-%m-%d %H:%M:%S"), ev.raw_status)],
            });
        }
    }

    let mut schedules = Vec::new();
    let mut records = Vec::new();
    let mut skipped_protected = 0usize;

    let mut day = min_date;
    while day <= max_date {
        if emp.join_date.is_some_and(|jd| day < jd) || emp.exit_date.is_some_and(|ed| day >= ed) {
            day += Duration::days(1);
            continue;
        }
        if is_date_in_locked_ranges(day, locked_ranges) || protected.contains(&(emp.id, day)) {
            if sessions_by_date.contains_key(&day) {
                skipped_protected += 1;
            }
            day += Duration::days(1);
            continue;
        }
        let date_str = day.format("%Y-%m-%d").to_string();

        let Some(sess) = sessions_by_date.get(&day) else {
            schedules.push(ScheduleUpsertRow {
                employee_id: emp.id,
                work_date: date_str,
                shift_code: "SEC-OFF".to_string(),
                scheduled_start: "07:00:00".to_string(),
                scheduled_end: "15:00:00".to_string(),
                scheduled_minutes: 0,
                break_minutes: 0,
                is_working_day: false,
                source: "fingerprint_import",
                created_by: actor_id,
            });
            day += Duration::days(1);
            continue;
        };

        let shift = sess.shift;
        schedules.push(ScheduleUpsertRow {
            employee_id: emp.id,
            work_date: date_str.clone(),
            shift_code: shift.code.to_string(),
            scheduled_start: shift.start.to_string(),
            scheduled_end: shift.end.to_string(),
            scheduled_minutes: REGULAR_NET_MINUTES,
            break_minutes: 0,
            is_working_day: true,
            source: "fingerprint_import",
            created_by: actor_id,
        });

        let start_t = NaiveTime::parse_from_str(shift.start, "%H:%M:%S").unwrap();
        let sched_start = day.and_time(start_t);

        let mut late_minutes = 0i16;
        // Policy: early-leave penalty removed — only late check-in is penalized.
        let early_leave_minutes = 0i16;
        let mut notes_parts = vec![format!("{} ({}–{})", shift.code, &shift.start[..5], &shift.end[..5])];

        if let Some(in_ts) = sess.clock_in {
            let diff_late = (in_ts - sched_start).num_minutes();
            if diff_late > GRACE_MINUTES {
                late_minutes = diff_late.clamp(0, i16::MAX as i64) as i16;
            }
        } else {
            notes_parts.push("hanya scan pulang".to_string());
        }

        if sess.clock_out.is_none() {
            notes_parts.push("belum/tanpa scan pulang".to_string());
        }

        let actual_work = if let (Some(in_ts), Some(out_ts)) = (sess.clock_in, sess.clock_out) {
            (out_ts - in_ts).num_minutes().clamp(0, i16::MAX as i64) as i16
        } else {
            (REGULAR_NET_MINUTES - late_minutes).max(0)
        };

        let status = if late_minutes > 0 {
            AttendanceStatus::Late.as_str()
        } else {
            AttendanceStatus::Present.as_str()
        };

        records.push(AttendanceUpsertRow {
            employee_id: emp.id,
            attendance_date: date_str,
            clock_in: sess.clock_in.map(|t| t.format("%H:%M:%S").to_string()),
            clock_out: sess.clock_out.map(|t| t.format("%H:%M:%S").to_string()),
            late_minutes,
            early_leave_minutes,
            actual_work_minutes: actual_work,
            status,
            fingerprint_device_id: "FP-YHS-CSV",
            source: "fingerprint_import",
            raw_payload: json!({
                "format": "raw_machine_csv",
                "shift_code": shift.code,
                "overnight": shift.overnight,
                "punches": sess.punches,
            }),
            is_locked: false,
            notes: notes_parts.join(" · "),
            recorded_by: actor_id,
        });

        day += Duration::days(1);
    }

    SecurityProcessResult {
        schedules,
        records,
        skipped_protected,
    }
}

fn detect_security_shift_from_in(in_ts: NaiveDateTime, out_ts: Option<NaiveDateTime>) -> SecurityShift {
    if let Some(out) = out_ts
        && out.date() > in_ts.date()
        && (4..=11).contains(&out.hour())
    {
        return SEC_S3;
    }

    let h = in_ts.hour();
    if (4..11).contains(&h) {
        SEC_S1
    } else if (11..18).contains(&h) || (h == 18 && in_ts.minute() < 30) {
        SEC_S2
    } else {
        SEC_S3
    }
}

fn detect_security_shift_from_out(out_ts: NaiveDateTime) -> SecurityShift {
    let h = out_ts.hour();
    if (12..20).contains(&h) {
        SEC_S1
    } else if !(3..20).contains(&h) {
        SEC_S2
    } else {
        SEC_S3
    }
}

fn compute_regular_worked_minutes(
    in_ts: Option<NaiveDateTime>,
    out_ts: Option<NaiveDateTime>,
    break_minutes: i16,
) -> i16 {
    let (Some(i), Some(o)) = (in_ts, out_ts) else {
        return 0;
    };
    let gross = (o - i).num_minutes().max(0);
    let net = if gross > 240 {
        (gross - break_minutes as i64).max(0)
    } else {
        gross
    };
    net.clamp(0, i16::MAX as i64) as i16
}
