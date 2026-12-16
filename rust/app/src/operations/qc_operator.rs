use std::collections::{BTreeMap, HashMap, HashSet};
use std::io::Cursor;

use calamine::{Data, Reader, open_workbook_auto_from_rs};
use chrono::{Datelike, NaiveDate, Weekday};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::holiday;
use crate::hrd::scoring::format_e2;
use crate::kpi::runtime::resolve_profile_for_employee;
use crate::operations::{ModuleEvaluation, ModuleIndicatorScore};

pub const CHECKS_PER_DAY: i64 = 30;
pub const MAX_DEFECT_PER_DAY: i64 = 5;
pub const NEW_HIRE_MAX_TENURE_DAYS: i64 = 30;
pub const MIN_SAMPLE_DAYS: i64 = 5;

pub const FLAG_NEW_HIRE: &str = "Toleransi Karyawan Baru (<=30 hari)";
pub const FLAG_CHECK_ATTENDANCE: &str = "Perlu Cek Absen";
pub const FLAG_LOW_SAMPLE: &str = "Sampel Belum Cukup";

pub fn is_qc_operator_profile_code(code: &str) -> bool {
    code.trim().eq_ignore_ascii_case("KPI-QC-OPERATOR")
}

/// Returns true only for Operator positions (`POS-QC-OPERATOR` or exact title `Operator`).
/// Explicitly excludes supervisors, managers, chiefs, QC Inhouse, PSO, FDQA, and admin/staff roles.
pub fn is_qc_operator_position(pos_code: Option<&str>, pos_name: Option<&str>) -> bool {
    if let Some(code) = pos_code
        && code.trim().eq_ignore_ascii_case("POS-QC-OPERATOR")
    {
        return true;
    }
    if let Some(name) = pos_name {
        let lower = name.trim().to_ascii_lowercase();
        if lower == "operator" || lower == "operator qc" || lower == "qc operator" {
            return true;
        }
    }
    false
}

#[derive(Debug, Clone, Serialize)]
pub struct QcOperatorCalc {
    pub total_defect: i64,
    pub effective_days: i64,
    pub total_checks: i64,
    pub max_defect_limit: i64,
    pub avg_defect_per_day: Option<String>,
    pub score_tenths: Option<i32>,
    pub score_1dp: Option<String>,
    pub score_e2: Option<i128>,
    pub grade: Option<&'static str>,
    pub grade_label: Option<&'static str>,
    pub grade_color: Option<&'static str>,
    pub needs_attendance_check: bool,
    pub low_sample: bool,
    pub is_new_hire: bool,
    pub flags: Vec<String>,
}

/// Core 100%-quality QC Operator formula:
///   Total Cek = H × 30 pcs
///   Nilai QC  = MAX(0, ROUND((1 - D / (H × 5)) × 100, 1))
/// Grade bands (on 1-decimal rounded score):
///   A (Hijau):  >= 85.0
///   B (Hijau):  75.0 – 84.9
///   C (Kuning): 60.1 – 74.9
///   D (Merah):  <= 60.0 (>= 2 pcs/hari)
pub fn compute_qc_operator_score(total_defect: i64, effective_days: i64, is_new_hire: bool) -> QcOperatorCalc {
    let d = total_defect.max(0);
    let h = effective_days.max(0);
    let total_checks = h * CHECKS_PER_DAY;
    let max_defect_limit = h * MAX_DEFECT_PER_DAY;

    let mut flags = Vec::new();
    if is_new_hire {
        flags.push(FLAG_NEW_HIRE.to_string());
    }

    if h == 0 {
        let needs_attendance_check = !is_new_hire && d > 0;
        if needs_attendance_check {
            flags.push(FLAG_CHECK_ATTENDANCE.to_string());
        }
        return QcOperatorCalc {
            total_defect: d,
            effective_days: 0,
            total_checks: 0,
            max_defect_limit: 0,
            avg_defect_per_day: None,
            score_tenths: None,
            score_1dp: None,
            score_e2: None,
            grade: None,
            grade_label: None,
            grade_color: None,
            needs_attendance_check,
            low_sample: false,
            is_new_hire,
            flags,
        };
    }

    let low_sample = h < MIN_SAMPLE_DAYS;
    if low_sample {
        flags.push(FLAG_LOW_SAMPLE.to_string());
    }

    let den = (h as i128) * (MAX_DEFECT_PER_DAY as i128);
    let tenths: i32 = if (d as i128) >= den {
        0
    } else {
        let num = (den - (d as i128)) * 1000;
        // Exact mathematical round half-up: (2*num + den) / (2*den)
        (((num * 2) + den) / (den * 2)).clamp(0, 1000) as i32
    };

    let score_1dp = format!("{}.{}", tenths / 10, tenths % 10);
    let score_e2 = i128::from(tenths) * 10;

    let (grade, grade_label, grade_color) = if tenths >= 850 {
        ("A", "Hijau (A)", "emerald")
    } else if tenths >= 750 {
        ("B", "Hijau (B)", "green")
    } else if tenths >= 601 {
        ("C", "Kuning (C)", "amber")
    } else {
        ("D", "Merah (D)", "red")
    };

    let avg_e2 = (((d as i128) * 100 * 2) + (h as i128)) / ((h as i128) * 2);
    let avg_defect_per_day = Some(format_e2(avg_e2));

    QcOperatorCalc {
        total_defect: d,
        effective_days: h,
        total_checks,
        max_defect_limit,
        avg_defect_per_day,
        score_tenths: Some(tenths),
        score_1dp: Some(score_1dp),
        score_e2: Some(score_e2),
        grade: Some(grade),
        grade_label: Some(grade_label),
        grade_color: Some(grade_color),
        needs_attendance_check: false,
        low_sample,
        is_new_hire,
        flags,
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct EffectiveAttendanceInfo {
    pub employee_id: i64,
    pub join_date: Option<String>,
    pub tenure_days: Option<i64>,
    pub is_new_hire: bool,
    pub fingerprint_days: i64,
    pub fallback_working_days: i64,
    pub manual_absence_days: i64,
    pub effective_days: i64,
}

pub fn month_bounds(review_month: &str) -> Option<(NaiveDate, NaiveDate)> {
    let trimmed = review_month.trim();
    if trimmed.len() != 7 {
        return None;
    }
    let start = NaiveDate::parse_from_str(&format!("{trimmed}-01"), "%Y-%m-%d").ok()?;
    let (ny, nm) = if start.month() == 12 {
        (start.year() + 1, 1)
    } else {
        (start.year(), start.month() + 1)
    };
    let next_start = NaiveDate::from_ymd_opt(ny, nm, 1)?;
    let end = next_start.pred_opt()?;
    Some((start, end))
}

fn is_weekend(d: NaiveDate) -> bool {
    matches!(d.weekday(), Weekday::Sat | Weekday::Sun)
}

/// Resolves effective attendance days `H` for all requested employees in `review_month`:
/// - Tenure > 30 days: `H = fingerprint_days` (active present/late days).
/// - New hire (tenure <= 30 days since `join_date`, as of month end):
///   `H = MAX(fingerprint_days, working_days_since_join - manual_sakit_izin_alfa)`.
pub async fn resolve_effective_attendance_map(
    employee_ids: &[i64],
    review_month: &str,
) -> laravel::Result<HashMap<i64, EffectiveAttendanceInfo>> {
    let mut out = HashMap::new();
    if employee_ids.is_empty() {
        return Ok(out);
    }
    let Some((month_start, month_end)) = month_bounds(review_month) else {
        return Ok(out);
    };
    let start_str = month_start.format("%Y-%m-%d").to_string();
    let end_str = month_end.format("%Y-%m-%d").to_string();
    let ids_json = serde_json::to_string(employee_ids).unwrap_or_else(|_| "[]".to_string());

    let emp_rows = db::query!(
        "SELECT id,
                TO_CHAR(join_date, 'YYYY-MM-DD') AS jd
         FROM employees
         WHERE id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))"
    )
    .select()
    .await?;

    let mut emp_dates: HashMap<i64, Option<NaiveDate>> = HashMap::new();
    for r in emp_rows {
        let eid: i64 = r.try_get("id")?;
        let jd = r
            .try_get::<Option<String>>("jd")?
            .and_then(|s| NaiveDate::parse_from_str(&s, "%Y-%m-%d").ok());
        emp_dates.insert(eid, jd);
    }

    let att_rows = db::query!(
        "SELECT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS ad, status
         FROM attendance_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND attendance_date >= CAST({start_str} AS date)
           AND attendance_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut fp_dates_by_emp: HashMap<i64, HashSet<NaiveDate>> = HashMap::new();
    let mut abs_dates_by_emp: HashMap<i64, HashSet<NaiveDate>> = HashMap::new();
    for r in att_rows {
        let eid: i64 = r.try_get("employee_id")?;
        let ad_str: String = r.try_get("ad")?;
        let status: String = r.try_get("status")?;
        let Ok(ad) = NaiveDate::parse_from_str(&ad_str, "%Y-%m-%d") else {
            continue;
        };
        match status.as_str() {
            "present" | "late" => {
                fp_dates_by_emp.entry(eid).or_default().insert(ad);
            }
            "excused_leave" | "sick_verified" | "unexcused_absent" => {
                abs_dates_by_emp.entry(eid).or_default().insert(ad);
            }
            _ => {}
        }
    }

    let sched_rows = db::query!(
        "SELECT employee_id, TO_CHAR(work_date, 'YYYY-MM-DD') AS wd
         FROM attendance_schedules
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND is_working_day = true
           AND work_date >= CAST({start_str} AS date)
           AND work_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut sched_dates_by_emp: HashMap<i64, HashSet<NaiveDate>> = HashMap::new();
    for r in sched_rows {
        let eid: i64 = r.try_get("employee_id")?;
        let wd_str: String = r.try_get("wd")?;
        if let Ok(wd) = NaiveDate::parse_from_str(&wd_str, "%Y-%m-%d") {
            sched_dates_by_emp.entry(eid).or_default().insert(wd);
        }
    }

    let leave_rows = db::query!(
        "SELECT employee_id,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS sd,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS ed
         FROM leave_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND approval_status = 'approved'
           AND start_date <= CAST({end_str} AS date)
           AND end_date >= CAST({start_str} AS date)"
    )
    .select()
    .await?;

    for r in leave_rows {
        let eid: i64 = r.try_get("employee_id")?;
        let sd_str: String = r.try_get("sd")?;
        let ed_str: String = r.try_get("ed")?;
        let (Ok(sd), Ok(ed)) = (
            NaiveDate::parse_from_str(&sd_str, "%Y-%m-%d"),
            NaiveDate::parse_from_str(&ed_str, "%Y-%m-%d"),
        ) else {
            continue;
        };
        let mut cur = sd.max(month_start);
        let limit = ed.min(month_end);
        let entry = abs_dates_by_emp.entry(eid).or_default();
        while cur <= limit {
            entry.insert(cur);
            let Some(next) = cur.succ_opt() else {
                break;
            };
            cur = next;
        }
    }

    let holidays = holiday::holiday_dates_in_range(month_start, month_end).await?;

    for &eid in employee_ids {
        let join_date = emp_dates.get(&eid).copied().flatten();
        let fingerprint_days = fp_dates_by_emp.get(&eid).map_or(0, |s| s.len() as i64);

        let tenure_days = join_date.and_then(|jd| {
            if jd <= month_end {
                Some((month_end - jd).num_days())
            } else {
                None
            }
        });
        let is_new_hire = tenure_days.is_some_and(|t| t <= NEW_HIRE_MAX_TENURE_DAYS);

        let mut fallback_working_days = 0i64;
        let mut manual_absence_days = 0i64;

        let effective_days = if is_new_hire
            && let Some(jd) = join_date
        {
            let eff_start = jd.max(month_start);
            let eff_end = month_end;
            if eff_start <= eff_end {
                let mut working_dates: HashSet<NaiveDate> = sched_dates_by_emp
                    .get(&eid)
                    .map(|set| {
                        set.iter()
                            .copied()
                            .filter(|&d| d >= eff_start && d <= eff_end)
                            .collect()
                    })
                    .unwrap_or_default();

                if working_dates.is_empty() {
                    let mut cur = eff_start;
                    while cur <= eff_end {
                        if !is_weekend(cur) && !holidays.contains(&cur) {
                            working_dates.insert(cur);
                        }
                        let Some(next) = cur.succ_opt() else {
                            break;
                        };
                        cur = next;
                    }
                }

                let absences = abs_dates_by_emp.get(&eid).map_or(0i64, |abs| {
                    working_dates.iter().filter(|d| abs.contains(d)).count() as i64
                });
                manual_absence_days = absences;
                fallback_working_days = (working_dates.len() as i64 - absences).max(0);
                fingerprint_days.max(fallback_working_days)
            } else {
                fingerprint_days
            }
        } else {
            fingerprint_days
        };

        out.insert(
            eid,
            EffectiveAttendanceInfo {
                employee_id: eid,
                join_date: join_date.map(|d| d.format("%Y-%m-%d").to_string()),
                tenure_days,
                is_new_hire,
                fingerprint_days,
                fallback_working_days,
                manual_absence_days,
                effective_days,
            },
        );
    }

    Ok(out)
}

#[derive(Debug, Clone)]
pub struct SaveQcOperatorRecordPayload {
    pub employee_id: i64,
    pub review_month: String,
    pub endline_defect: i32,
    pub finishing_defect: i32,
    pub ukur_defect: i32,
    pub notes: Option<String>,
}

pub async fn save_record(
    payload: SaveQcOperatorRecordPayload,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let month = payload.review_month.trim().to_string();
    let Some((month_start, _month_end)) = month_bounds(&month) else {
        invalid!(review_month => "Format bulan penilaian harus YYYY-MM.");
    };
    governance::assert_date_not_locked(month_start, "review_month").await?;

    if payload.endline_defect < 0 {
        invalid!(endline_defect => "Jumlah temuan Endline tidak boleh negatif.");
    }
    if payload.finishing_defect < 0 {
        invalid!(finishing_defect => "Jumlah temuan Finishing tidak boleh negatif.");
    }
    if payload.ukur_defect < 0 {
        invalid!(ukur_defect => "Jumlah temuan Ukur tidak boleh negatif.");
    }

    let emp_id = payload.employee_id;
    let emp_row = db::query!(
        "SELECT UPPER(d.code) AS dept_code, p.code AS pos_code, p.name AS pos_name
         FROM employees e
         INNER JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.id = {emp_id} AND e.deleted_at IS NULL
         LIMIT 1"
    )
    .select_one()
    .await?;
    let Some(emp_row) = emp_row else {
        invalid!(employee_id => "Karyawan tidak ditemukan atau sudah tidak aktif.");
    };
    let dept_code: String = emp_row.try_get("dept_code")?;
    let pos_code: Option<String> = emp_row.try_get("pos_code")?;
    let pos_name: Option<String> = emp_row.try_get("pos_name")?;
    if dept_code != "QC" || !is_qc_operator_position(pos_code.as_deref(), pos_name.as_deref()) {
        invalid!(employee_id => "Penilaian Operator QC (DHU) hanya berlaku untuk jabatan Operator di departemen Quality Control (bukan SPV/Manager/Inhouse/Staf QC).");
    }

    let endline = payload.endline_defect;
    let finishing = payload.finishing_defect;
    let ukur = payload.ukur_defect;
    let total = endline.saturating_add(finishing).saturating_add(ukur);
    let notes = payload
        .notes
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());

    let mut tx = db::begin().await?;
    let prev = db::query!(
        tx,
        "SELECT id, endline_defect, finishing_defect, ukur_defect, total_defect
         FROM qc_operator_monthly_records
         WHERE employee_id = {emp_id} AND review_month = {month}
         FOR UPDATE"
    )
    .select_one()
    .await?;

    let prev_json = match prev {
        Some(r) => Some(json!({
            "endline_defect": r.try_get::<i32>("endline_defect")?,
            "finishing_defect": r.try_get::<i32>("finishing_defect")?,
            "ukur_defect": r.try_get::<i32>("ukur_defect")?,
            "total_defect": r.try_get::<i32>("total_defect")?,
        })),
        None => None,
    };

    let source_label = "Input Manual".to_string();
    let id: i64 = db::query!(
        tx,
        "INSERT INTO qc_operator_monthly_records
            (employee_id, review_month, endline_defect, finishing_defect, ukur_defect, total_defect,
             source_label, notes, recorded_by, created_at, updated_at)
         VALUES
            ({emp_id}, {month}, {endline}, {finishing}, {ukur}, {total},
             {source_label}, {notes}, {actor_id}, NOW(), NOW())
         ON CONFLICT (employee_id, review_month) DO UPDATE SET
            endline_defect = EXCLUDED.endline_defect,
            finishing_defect = EXCLUDED.finishing_defect,
            ukur_defect = EXCLUDED.ukur_defect,
            total_defect = EXCLUDED.total_defect,
            source_label = EXCLUDED.source_label,
            notes = EXCLUDED.notes,
            recorded_by = EXCLUDED.recorded_by,
            updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("qc operator monthly record id");

    tx.commit().await?;

    let action = if prev_json.is_some() {
        "qc_operator_monthly_updated"
    } else {
        "qc_operator_monthly_created"
    };
    let new_json = json!({
        "employee_id": emp_id,
        "review_month": month,
        "endline_defect": endline,
        "finishing_defect": finishing,
        "ukur_defect": ukur,
        "total_defect": total,
    });
    let _ = audit::record(
        actor_id,
        action,
        "qc_operator_monthly_records",
        Some(id),
        prev_json.as_ref(),
        Some(&new_json),
        notes.as_deref(),
        None,
        request,
    )
    .await;

    Ok(id)
}

pub async fn delete_record(
    record_id: i64,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT id, employee_id, review_month, endline_defect, finishing_defect, ukur_defect, total_defect
         FROM qc_operator_monthly_records
         WHERE id = {record_id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let review_month: String = row.try_get("review_month")?;
    if let Some((start, _)) = month_bounds(&review_month) {
        governance::assert_date_not_locked(start, "review_month").await?;
    }

    let old_json = json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "review_month": review_month,
        "endline_defect": row.try_get::<i32>("endline_defect")?,
        "finishing_defect": row.try_get::<i32>("finishing_defect")?,
        "ukur_defect": row.try_get::<i32>("ukur_defect")?,
        "total_defect": row.try_get::<i32>("total_defect")?,
    });

    db::query!("DELETE FROM qc_operator_monthly_records WHERE id = {record_id}")
        .delete()
        .await?;

    let _ = audit::record(
        actor_id,
        "qc_operator_monthly_deleted",
        "qc_operator_monthly_records",
        Some(record_id),
        Some(&old_json),
        None,
        Some("Penghapusan data penilaian bulanan Operator QC"),
        None,
        request,
    )
    .await;

    Ok(())
}

#[derive(Debug, Clone, Serialize)]
pub struct QcOperatorBoardRow {
    pub record_id: Option<i64>,
    pub employee_id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub department_name: String,
    pub position_name: Option<String>,
    pub employment_status: String,
    pub join_date: Option<String>,
    pub tenure_days: Option<i64>,
    pub is_new_hire: bool,
    pub has_record: bool,
    pub endline_defect: i32,
    pub finishing_defect: i32,
    pub ukur_defect: i32,
    pub total_defect: i32,
    pub fingerprint_days: i64,
    pub fallback_working_days: i64,
    pub manual_absence_days: i64,
    pub effective_days: i64,
    pub total_checks: i64,
    pub max_defect_limit: i64,
    pub avg_defect_per_day: Option<String>,
    pub score: Option<String>,
    pub grade: Option<&'static str>,
    pub grade_label: Option<&'static str>,
    pub grade_color: Option<&'static str>,
    pub needs_attendance_check: bool,
    pub low_sample: bool,
    pub flags: Vec<String>,
    pub weekly_breakdown_json: Option<Value>,
    pub source_label: Option<String>,
    pub notes: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct QcOperatorBoardSummary {
    pub total_operators: usize,
    pub recorded_count: usize,
    pub scored_count: usize,
    pub avg_score: Option<String>,
    pub grade_a_count: usize,
    pub grade_b_count: usize,
    pub grade_c_count: usize,
    pub grade_d_count: usize,
    pub needs_attendance_check_count: usize,
    pub low_sample_count: usize,
    pub new_hire_tolerance_count: usize,
    pub total_endline_defect: i64,
    pub total_finishing_defect: i64,
    pub total_ukur_defect: i64,
    pub total_defect: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct QcOperatorEmployeeOption {
    pub id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub department_name: String,
    pub position_name: Option<String>,
    pub join_date: Option<String>,
    pub is_new_hire: bool,
    pub fingerprint_days: i64,
    pub effective_days: i64,
}

#[derive(Debug, Clone, Serialize)]
pub struct QcOperatorBoardData {
    pub review_month: String,
    pub summary: QcOperatorBoardSummary,
    pub rows: Vec<QcOperatorBoardRow>,
    pub qc_employees: Vec<QcOperatorEmployeeOption>,
}

pub async fn build_monthly_board(
    review_month: &str,
    search: &str,
    grade_or_flag_filter: Option<&str>,
) -> laravel::Result<QcOperatorBoardData> {
    let ym = review_month.trim().to_string();

    // Load ONLY active QC Operators (`POS-QC-OPERATOR` / jabatan `Operator` di dept QC)
    // plus any employee who already has a monthly QC operator record in `ym` (for historical audit).
    let emp_rows = db::query!(
        "SELECT DISTINCT e.id, e.employee_code, e.full_name, e.employment_status,
                d.name AS dept_name, p.name AS pos_name,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS jd
         FROM employees e
         INNER JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN qc_operator_monthly_records r
                ON r.employee_id = e.id AND r.review_month = {ym}
         WHERE e.deleted_at IS NULL
           AND (
               (
                   e.employment_status = 'active'
                   AND UPPER(d.code) = 'QC'
                   AND (
                       UPPER(COALESCE(p.code, '')) = 'POS-QC-OPERATOR'
                       OR LOWER(TRIM(COALESCE(p.name, ''))) IN ('operator', 'operator qc', 'qc operator')
                   )
               )
               OR r.id IS NOT NULL
           )
         ORDER BY e.full_name ASC"
    )
    .select()
    .await?;

    let rec_rows = db::query!(
        "SELECT id, employee_id, endline_defect, finishing_defect, ukur_defect, total_defect,
                weekly_breakdown_json, source_label, notes
         FROM qc_operator_monthly_records
         WHERE review_month = {ym}"
    )
    .select()
    .await?;

    struct RecInfo {
        id: i64,
        endline: i32,
        finishing: i32,
        ukur: i32,
        total: i32,
        weekly_json: Option<Value>,
        source_label: Option<String>,
        notes: Option<String>,
    }

    let mut rec_by_emp: HashMap<i64, RecInfo> = HashMap::new();
    for r in rec_rows {
        let eid: i64 = r.try_get("employee_id")?;
        rec_by_emp.insert(
            eid,
            RecInfo {
                id: r.try_get("id")?,
                endline: r.try_get("endline_defect")?,
                finishing: r.try_get("finishing_defect")?,
                ukur: r.try_get("ukur_defect")?,
                total: r.try_get("total_defect")?,
                weekly_json: r.try_get("weekly_breakdown_json")?,
                source_label: r.try_get("source_label")?,
                notes: r.try_get("notes")?,
            },
        );
    }

    let emp_ids: Vec<i64> = emp_rows
        .iter()
        .filter_map(|r| r.try_get::<i64>("id").ok())
        .collect();
    let att_map = resolve_effective_attendance_map(&emp_ids, &ym).await?;

    let mut all_rows = Vec::with_capacity(emp_rows.len());
    let mut qc_employees = Vec::with_capacity(emp_rows.len());

    let mut recorded_count = 0usize;
    let mut scored_count = 0usize;
    let mut sum_tenths: i64 = 0;
    let mut grade_a = 0usize;
    let mut grade_b = 0usize;
    let mut grade_c = 0usize;
    let mut grade_d = 0usize;
    let mut needs_att_cnt = 0usize;
    let mut low_sample_cnt = 0usize;
    let mut new_hire_cnt = 0usize;
    let mut tot_endline: i64 = 0;
    let mut tot_finishing: i64 = 0;
    let mut tot_ukur: i64 = 0;
    let mut tot_defect: i64 = 0;

    for r in emp_rows {
        let eid: i64 = r.try_get("id")?;
        let employee_code: String = r.try_get("employee_code")?;
        let full_name: String = r.try_get("full_name")?;
        let employment_status: String = r.try_get("employment_status")?;
        let department_name: String = r.try_get("dept_name")?;
        let position_name: Option<String> = r.try_get("pos_name")?;
        let jd_opt: Option<String> = r.try_get("jd")?;

        let att = att_map.get(&eid);
        let is_new_hire = att.is_some_and(|a| a.is_new_hire);
        let tenure_days = att.and_then(|a| a.tenure_days);
        let fp_days = att.map_or(0, |a| a.fingerprint_days);
        let fb_days = att.map_or(0, |a| a.fallback_working_days);
        let abs_days = att.map_or(0, |a| a.manual_absence_days);
        let eff_days = att.map_or(0, |a| a.effective_days);

        qc_employees.push(QcOperatorEmployeeOption {
            id: eid,
            employee_code: employee_code.clone(),
            full_name: full_name.clone(),
            department_name: department_name.clone(),
            position_name: position_name.clone(),
            join_date: jd_opt.clone(),
            is_new_hire,
            fingerprint_days: fp_days,
            effective_days: eff_days,
        });

        let rec = rec_by_emp.get(&eid);
        let has_record = rec.is_some();
        let (record_id, endline, finishing, ukur, total, weekly_json, source_label, notes) = match rec {
            Some(rc) => (
                Some(rc.id),
                rc.endline,
                rc.finishing,
                rc.ukur,
                rc.total,
                rc.weekly_json.clone(),
                rc.source_label.clone(),
                rc.notes.clone(),
            ),
            None => (None, 0, 0, 0, 0, None, None, None),
        };

        let calc = if has_record {
            compute_qc_operator_score(i64::from(total), eff_days, is_new_hire)
        } else {
            let mut flags = Vec::new();
            if is_new_hire {
                flags.push(FLAG_NEW_HIRE.to_string());
            }
            if eff_days > 0 && eff_days < MIN_SAMPLE_DAYS {
                flags.push(FLAG_LOW_SAMPLE.to_string());
            }
            QcOperatorCalc {
                total_defect: 0,
                effective_days: eff_days,
                total_checks: eff_days * CHECKS_PER_DAY,
                max_defect_limit: eff_days * MAX_DEFECT_PER_DAY,
                avg_defect_per_day: None,
                score_tenths: None,
                score_1dp: None,
                score_e2: None,
                grade: None,
                grade_label: None,
                grade_color: None,
                needs_attendance_check: false,
                low_sample: eff_days > 0 && eff_days < MIN_SAMPLE_DAYS,
                is_new_hire,
                flags,
            }
        };

        if has_record {
            recorded_count += 1;
            tot_endline += i64::from(endline);
            tot_finishing += i64::from(finishing);
            tot_ukur += i64::from(ukur);
            tot_defect += i64::from(total);
            if let Some(t) = calc.score_tenths {
                scored_count += 1;
                sum_tenths += i64::from(t);
            }
            match calc.grade {
                Some("A") => grade_a += 1,
                Some("B") => grade_b += 1,
                Some("C") => grade_c += 1,
                Some("D") => grade_d += 1,
                _ => {}
            }
            if calc.needs_attendance_check {
                needs_att_cnt += 1;
            }
            if calc.low_sample {
                low_sample_cnt += 1;
            }
            if calc.is_new_hire {
                new_hire_cnt += 1;
            }
        }

        all_rows.push(QcOperatorBoardRow {
            record_id,
            employee_id: eid,
            employee_code,
            full_name,
            department_name,
            position_name,
            employment_status,
            join_date: jd_opt,
            tenure_days,
            is_new_hire,
            has_record,
            endline_defect: endline,
            finishing_defect: finishing,
            ukur_defect: ukur,
            total_defect: total,
            fingerprint_days: fp_days,
            fallback_working_days: fb_days,
            manual_absence_days: abs_days,
            effective_days: eff_days,
            total_checks: calc.total_checks,
            max_defect_limit: calc.max_defect_limit,
            avg_defect_per_day: calc.avg_defect_per_day,
            score: calc.score_1dp,
            grade: calc.grade,
            grade_label: calc.grade_label,
            grade_color: calc.grade_color,
            needs_attendance_check: calc.needs_attendance_check,
            low_sample: calc.low_sample,
            flags: calc.flags,
            weekly_breakdown_json: weekly_json,
            source_label,
            notes,
        });
    }

    let avg_score = if scored_count > 0 {
        let sc = scored_count as i64;
        let avg_t = ((sum_tenths * 2) + sc) / (sc * 2);
        Some(format!("{}.{}", avg_t / 10, avg_t % 10))
    } else {
        None
    };

    let summary = QcOperatorBoardSummary {
        total_operators: all_rows.len(),
        recorded_count,
        scored_count,
        avg_score,
        grade_a_count: grade_a,
        grade_b_count: grade_b,
        grade_c_count: grade_c,
        grade_d_count: grade_d,
        needs_attendance_check_count: needs_att_cnt,
        low_sample_count: low_sample_cnt,
        new_hire_tolerance_count: new_hire_cnt,
        total_endline_defect: tot_endline,
        total_finishing_defect: tot_finishing,
        total_ukur_defect: tot_ukur,
        total_defect: tot_defect,
    };

    // Apply search & grade/flag filters for display rows
    let q = search.trim().to_ascii_lowercase();
    let f = grade_or_flag_filter.map(str::trim).filter(|s| !s.is_empty());

    let mut rows: Vec<QcOperatorBoardRow> = all_rows
        .into_iter()
        .filter(|row| {
            if !q.is_empty() {
                let hay = format!(
                    "{} {} {}",
                    row.employee_code.to_ascii_lowercase(),
                    row.full_name.to_ascii_lowercase(),
                    row.position_name.as_deref().unwrap_or("").to_ascii_lowercase()
                );
                if !hay.contains(&q) {
                    return false;
                }
            }
            match f {
                Some("A") => row.grade == Some("A"),
                Some("B") => row.grade == Some("B"),
                Some("C") => row.grade == Some("C"),
                Some("D") => row.grade == Some("D"),
                Some("check_att") => row.needs_attendance_check,
                Some("low_sample") => row.has_record && row.low_sample,
                Some("new_hire") => row.is_new_hire,
                Some("recorded") => row.has_record,
                Some("unrecorded") => !row.has_record,
                _ => true,
            }
        })
        .collect();

    // Sort: recorded first -> Perlu Cek Absen at top for visibility -> lowest score/highest defect first -> name
    rows.sort_by(|a, b| {
        (
            !a.has_record,
            !a.needs_attendance_check,
            b.total_defect,
            &a.full_name,
        )
            .cmp(&(
                !b.has_record,
                !b.needs_attendance_check,
                a.total_defect,
                &b.full_name,
            ))
    });

    Ok(QcOperatorBoardData {
        review_month: ym,
        summary,
        rows,
        qc_employees,
    })
}

/// Evaluates a QC Operator for EPMS scoring (`KPI-QC`, 100% quality, NO attendance weight inside QC).
pub async fn evaluate(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<ModuleEvaluation> {
    let profile = resolve_profile_for_employee(employee_id, period_end).await?;
    let start_ym = format!("{:04}-{:02}", period_start.year(), period_start.month());
    let end_ym = format!("{:04}-{:02}", period_end.year(), period_end.month());

    let mut executed = BTreeMap::new();
    executed.insert(
        "QC-OPR".to_string(),
        json!({
            "indicator_name": "Kualitas Operator QC (100% Kualitas — Endline + Finishing + Ukur)",
            "weight_pct": "100.00",
            "formula_type": "qc_operator_dhu",
            "formula_expression": "MAX(0, ROUND((1 - D / (H * 5)) * 100, 1))",
            "checks_per_day": CHECKS_PER_DAY,
            "max_defect_per_day": MAX_DEFECT_PER_DAY,
        }),
    );

    let rows = db::query!(
        "SELECT review_month, endline_defect, finishing_defect, ukur_defect, total_defect
         FROM qc_operator_monthly_records
         WHERE employee_id = {employee_id}
           AND review_month >= {start_ym}
           AND review_month <= {end_ym}
         ORDER BY review_month ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        let reason = "Belum ada rekap temuan DHU Operator QC (Endline + Finishing + Ukur) pada periode ini.".to_string();
        return Ok(ModuleEvaluation {
            is_complete: false,
            status: "PENDING ASSESSMENT",
            total_score: None,
            missing_reasons: vec![reason.clone()],
            indicators: vec![ModuleIndicatorScore {
                code: "QC-OPR".into(),
                name: "Kualitas Operator QC (Endline + Finishing + Ukur)".into(),
                weight_pct: "100.00".into(),
                score: None,
                weighted_score: None,
                detail: reason,
            }],
            metrics: json!({
                "scoring_mode": "qc_operator_monthly",
                "months_recorded": 0,
            }),
            profile_code: profile.as_ref().map(|p| p.code.clone()),
            profile_version: profile.as_ref().map(|p| p.version),
            executed_formulas: executed,
        });
    }

    let mut total_endline: i64 = 0;
    let mut total_finishing: i64 = 0;
    let mut total_ukur: i64 = 0;
    let mut total_d: i64 = 0;
    let mut total_h: i64 = 0;
    let mut total_fp: i64 = 0;
    let mut sum_tenths: i64 = 0;
    let mut scored_months: i64 = 0;
    let mut check_att_months: Vec<String> = Vec::new();
    let mut all_flags: Vec<String> = Vec::new();
    let mut months_detail = Vec::new();

    for r in &rows {
        let ym: String = r.try_get("review_month")?;
        let endline: i32 = r.try_get("endline_defect")?;
        let finishing: i32 = r.try_get("finishing_defect")?;
        let ukur: i32 = r.try_get("ukur_defect")?;
        let d: i32 = r.try_get("total_defect")?;

        let att_map = resolve_effective_attendance_map(&[employee_id], &ym).await?;
        let att = att_map.get(&employee_id);
        let h = att.map_or(0, |a| a.effective_days);
        let fp = att.map_or(0, |a| a.fingerprint_days);
        let is_new = att.is_some_and(|a| a.is_new_hire);
        let calc = compute_qc_operator_score(i64::from(d), h, is_new);

        total_endline += i64::from(endline);
        total_finishing += i64::from(finishing);
        total_ukur += i64::from(ukur);
        total_d += i64::from(d);
        total_h += h;
        total_fp += fp;

        if calc.needs_attendance_check {
            check_att_months.push(ym.clone());
        }
        if let Some(t) = calc.score_tenths {
            sum_tenths += i64::from(t);
            scored_months += 1;
        }
        for fl in &calc.flags {
            if !all_flags.contains(fl) {
                all_flags.push(fl.clone());
            }
        }
        months_detail.push(json!({
            "month": ym,
            "endline_defect": endline,
            "finishing_defect": finishing,
            "ukur_defect": ukur,
            "total_defect": d,
            "fingerprint_days": fp,
            "effective_days": h,
            "total_checks": calc.total_checks,
            "score": calc.score_1dp,
            "grade": calc.grade,
            "flags": calc.flags,
        }));
    }

    if scored_months == 0 {
        let reason = if !check_att_months.is_empty() {
            format!(
                "Perlu Cek Absen: Terdapat {} temuan defect (Endline {}, Finishing {}, Ukur {}) pada bulan {} namun hari hadir aktif (H) = 0.",
                total_d,
                total_endline,
                total_finishing,
                total_ukur,
                check_att_months.join(", ")
            )
        } else {
            "Hari hadir efektif (H) = 0 pada periode ini sehingga nilai Operator QC belum dapat dihitung.".to_string()
        };
        return Ok(ModuleEvaluation {
            is_complete: false,
            status: "PENDING ASSESSMENT",
            total_score: None,
            missing_reasons: vec![reason.clone()],
            indicators: vec![ModuleIndicatorScore {
                code: "QC-OPR".into(),
                name: "Kualitas Operator QC (Endline + Finishing + Ukur)".into(),
                weight_pct: "100.00".into(),
                score: None,
                weighted_score: None,
                detail: reason,
            }],
            metrics: json!({
                "scoring_mode": "qc_operator_monthly",
                "endline_defect": total_endline,
                "finishing_defect": total_finishing,
                "ukur_defect": total_ukur,
                "total_defect": total_d,
                "fingerprint_days": total_fp,
                "effective_days": total_h,
                "total_checks": total_h * CHECKS_PER_DAY,
                "needs_attendance_check": !check_att_months.is_empty(),
                "flags": all_flags,
                "months": months_detail,
            }),
            profile_code: profile.as_ref().map(|p| p.code.clone()),
            profile_version: profile.as_ref().map(|p| p.version),
            executed_formulas: executed,
        });
    }

    let avg_tenths = (((sum_tenths * 2) + scored_months) / (scored_months * 2)).clamp(0, 1000) as i32;
    let score_1dp = format!("{}.{}", avg_tenths / 10, avg_tenths % 10);
    let score_e2 = i128::from(avg_tenths) * 10;
    let score_e2_str = format_e2(score_e2);

    let (grade, grade_label, grade_color) = if avg_tenths >= 850 {
        ("A", "Hijau (A)", "emerald")
    } else if avg_tenths >= 750 {
        ("B", "Hijau (B)", "green")
    } else if avg_tenths >= 601 {
        ("C", "Kuning (C)", "amber")
    } else {
        ("D", "Merah (D)", "red")
    };

    let total_checks = total_h * CHECKS_PER_DAY;
    let max_limit = total_h * MAX_DEFECT_PER_DAY;
    let flag_suffix = if all_flags.is_empty() {
        String::new()
    } else {
        format!(" · [{}]", all_flags.join(" · "))
    };
    let detail = format!(
        "Temuan D = {total_d} pcs (Endline {total_endline} + Finishing {total_finishing} + Ukur {total_ukur}) · Hadir H = {total_h} hr ({total_checks} cek, batas {max_limit} pcs) · Nilai {score_1dp} · {grade_label}{flag_suffix}"
    );

    Ok(ModuleEvaluation {
        is_complete: true,
        status: "COMPLETE",
        total_score: Some(score_e2_str.clone()),
        missing_reasons: Vec::new(),
        indicators: vec![ModuleIndicatorScore {
            code: "QC-OPR".into(),
            name: "Kualitas Operator QC (100% Kualitas — Endline + Finishing + Ukur)".into(),
            weight_pct: "100.00".into(),
            score: Some(score_e2_str.clone()),
            weighted_score: Some(score_e2_str),
            detail,
        }],
        metrics: json!({
            "scoring_mode": "qc_operator_monthly",
            "endline_defect": total_endline,
            "finishing_defect": total_finishing,
            "ukur_defect": total_ukur,
            "total_defect": total_d,
            "fingerprint_days": total_fp,
            "effective_days": total_h,
            "total_checks": total_checks,
            "max_defect_limit": max_limit,
            "score_1dp": score_1dp,
            "grade": grade,
            "grade_label": grade_label,
            "grade_color": grade_color,
            "flags": all_flags,
            "months": months_detail,
        }),
        profile_code: profile.as_ref().map(|p| p.code.clone()),
        profile_version: profile.as_ref().map(|p| p.version),
        executed_formulas: executed,
    })
}

// ============================================================================
// EXCEL DHU WORKBOOK IMPORTER (DEFECT HUNDRED UNIT — SPV QC)
// ============================================================================

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum QcSectionKind {
    Endline,
    Finishing,
    Ukur,
}

impl QcSectionKind {
    pub fn as_key(self) -> &'static str {
        match self {
            Self::Endline => "endline",
            Self::Finishing => "finishing",
            Self::Ukur => "ukur",
        }
    }
}

#[derive(Debug, Clone)]
pub struct ParsedDhuRow {
    pub review_month: String,
    pub sheet_name: String,
    pub section: QcSectionKind,
    pub raw_name: String,
    pub raw_nik: Option<String>,
    pub weekly_values: Vec<i32>,
    pub weekly_sum: i32,
    pub excel_total_raw: Option<i32>,
}

#[derive(Debug, Clone)]
pub struct ParsedDhuWorkbook {
    pub sheets_scanned: usize,
    pub monthly_sheets_found: Vec<String>,
    pub rows: Vec<ParsedDhuRow>,
    pub broken_totals_corrected: usize,
    pub broken_total_samples: Vec<String>,
    pub warnings: Vec<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct DhuImportReport {
    pub filename: String,
    pub sheets_scanned: usize,
    pub months_imported: Vec<String>,
    pub rows_parsed: usize,
    pub operators_saved: usize,
    pub duplicate_merges: usize,
    pub broken_totals_corrected: usize,
    pub broken_total_samples: Vec<String>,
    pub skipped_locked_months: usize,
    pub unmatched_names: Vec<String>,
    pub warnings: Vec<String>,
}

fn cell_to_text(cell: &Data) -> String {
    match cell {
        Data::Empty => String::new(),
        Data::String(s) => s.trim().to_string(),
        Data::Int(i) => i.to_string(),
        Data::Float(f) => {
            if (f.fract()).abs() < 1e-9 {
                format!("{}", *f as i64)
            } else {
                format!("{f:.2}")
            }
        }
        Data::Bool(b) => b.to_string(),
        Data::DateTime(dt) => format!("{}", dt.as_f64().trunc() as i64),
        Data::DateTimeIso(s) | Data::DurationIso(s) => s.trim().to_string(),
        Data::Error(_) => String::new(),
    }
}

fn cell_to_nonneg_int(cell: &Data) -> Option<i32> {
    match cell {
        Data::Int(i) if *i >= 0 => Some(*i as i32),
        Data::Float(f) if f.is_finite() && *f >= 0.0 => Some(f.round() as i32),
        Data::String(s) => {
            let t = s.trim();
            if t.is_empty() || t == "-" {
                return None;
            }
            if let Ok(v) = t.parse::<i32>()
                && v >= 0
            {
                return Some(v);
            }
            if let Ok(f) = t.replace(',', ".").parse::<f64>()
                && f.is_finite()
                && f >= 0.0
                && !t.contains('-')
            {
                return Some(f.round() as i32);
            }
            None
        }
        _ => None,
    }
}

pub fn parse_month_sheet_name(sheet_name: &str) -> Option<u32> {
    let cleaned: String = sheet_name
        .trim()
        .to_ascii_lowercase()
        .chars()
        .filter(|c| c.is_ascii_alphabetic())
        .collect();
    match cleaned.as_str() {
        "jan" | "januari" | "january" => Some(1),
        "feb" | "februari" | "february" => Some(2),
        "mar" | "maret" | "march" => Some(3),
        "apr" | "april" => Some(4),
        "mei" | "may" => Some(5),
        "jun" | "juni" | "june" => Some(6),
        "jul" | "juli" | "july" => Some(7),
        "agu" | "agus" | "agust" | "agustus" | "aug" | "august" => Some(8),
        "sep" | "sept" | "september" => Some(9),
        "okt" | "oktober" | "oct" | "october" => Some(10),
        "nov" | "nop" | "november" | "nopember" => Some(11),
        "des" | "desember" | "dec" | "december" => Some(12),
        _ => None,
    }
}

fn detect_year_in_rows(grid: &[Vec<Data>]) -> Option<i32> {
    for row in grid.iter().take(6) {
        for cell in row {
            let txt = cell_to_text(cell);
            for token in txt.split(|c: char| !c.is_ascii_digit()) {
                if token.len() == 4
                    && let Ok(y) = token.parse::<i32>()
                    && (2020..=2099).contains(&y)
                {
                    return Some(y);
                }
            }
        }
    }
    None
}

fn is_date_range_or_header_text(s: &str) -> bool {
    let u = s.trim().to_ascii_uppercase();
    if u.is_empty() {
        return true;
    }
    if matches!(
        u.as_str(),
        "NAME" | "NAMA" | "OPERATOR" | "NO" | "NIK" | "ID" | "QC ENDLINE" | "QC FINISHING" | "QC UKUR"
    ) {
        return true;
    }
    if u.starts_with("WEEKLY") || u.starts_with("MONTH") || u.starts_with("DEFECT") {
        return true;
    }
    // Purely digits/spaces/hyphens like "3 - 7", "10 - 14", "17-21"
    if u.chars()
        .all(|c| c.is_ascii_digit() || c == '-' || c == '/' || c.is_whitespace())
    {
        return true;
    }
    false
}

/// Pure workbook parser (no DB access) so it can be unit-tested directly against real `.xls`/`.xlsx` files.
/// Always sums `WEEKLY 1..5` columns directly and NEVER trusts the raw Excel `TOTAL` column.
pub fn parse_dhu_workbook_bytes(
    bytes: &[u8],
    filter_month: Option<&str>,
    fallback_year: i32,
) -> laravel::Result<ParsedDhuWorkbook> {
    let cursor = Cursor::new(bytes);
    let mut wb = open_workbook_auto_from_rs(cursor).map_err(|e| {
        laravel::Error::msg(format!(
            "Gagal membaca file Excel DHU (.xls/.xlsx): {e}"
        ))
    })?;

    let filter_norm = filter_month
        .map(str::trim)
        .filter(|s| s.len() == 7 && month_bounds(s).is_some())
        .map(str::to_string);

    let sheet_names = wb.sheet_names().to_vec();
    let mut sheets_scanned = 0usize;
    let mut monthly_sheets_found = Vec::new();
    let mut parsed_rows = Vec::new();
    let mut broken_totals_corrected = 0usize;
    let mut broken_total_samples = Vec::new();
    let mut warnings = Vec::new();

    for sheet_name in sheet_names {
        let Some(month_num) = parse_month_sheet_name(&sheet_name) else {
            continue;
        };
        sheets_scanned += 1;

        let Ok(range) = wb.worksheet_range(&sheet_name) else {
            warnings.push(format!("Sheet '{sheet_name}' tidak dapat dibaca."));
            continue;
        };

        let grid: Vec<Vec<Data>> = range.rows().map(|r| r.to_vec()).collect();
        if grid.is_empty() {
            continue;
        }

        let year = detect_year_in_rows(&grid).unwrap_or(fallback_year);
        let review_month = format!("{year:04}-{month_num:02}");
        if let Some(ref fm) = filter_norm
            && &review_month != fm
        {
            continue;
        }

        // Detect horizontal section blocks in top 10 rows: QC ENDLINE, QC FINISHING, QC UKUR
        struct SectionBlock {
            kind: QcSectionKind,
            header_row: usize,
            name_col: usize,
            nik_col: Option<usize>,
            weekly_cols: Vec<usize>,
            total_col: Option<usize>,
        }

        let mut raw_anchors: Vec<(QcSectionKind, usize, usize)> = Vec::new();
        for (r_idx, row) in grid.iter().enumerate().take(10) {
            for (c_idx, cell) in row.iter().enumerate() {
                let up = cell_to_text(cell).to_ascii_uppercase();
                let compact: String = up.split_whitespace().collect::<Vec<_>>().join(" ");
                let kind = if compact == "QC ENDLINE" || compact == "ENDLINE" {
                    Some(QcSectionKind::Endline)
                } else if compact == "QC FINISHING" || compact == "FINISHING" {
                    Some(QcSectionKind::Finishing)
                } else if compact == "QC UKUR" || compact == "UKUR" {
                    Some(QcSectionKind::Ukur)
                } else {
                    None
                };
                if let Some(k) = kind
                    && !raw_anchors.iter().any(|(ek, _, _)| *ek == k)
                {
                    raw_anchors.push((k, r_idx, c_idx));
                }
            }
        }

        if raw_anchors.is_empty() {
            warnings.push(format!(
                "Sheet '{sheet_name}' ({review_month}) tidak memiliki header QC ENDLINE / QC FINISHING / QC UKUR."
            ));
            continue;
        }

        raw_anchors.sort_by_key(|(_, _, c)| *c);

        let mut blocks = Vec::new();
        for (idx, &(kind, h_row, name_col)) in raw_anchors.iter().enumerate() {
            let next_block_col = raw_anchors
                .get(idx + 1)
                .map(|(_, _, c)| *c)
                .unwrap_or_else(|| name_col + 10);
            let search_end_col = next_block_col.min(name_col + 10);

            // Check optional NIK column right before or after name_col
            let mut nik_col = None;
            let nik_scan_end = (h_row + 2).min(grid.len());
            for row_slice in &grid[h_row..nik_scan_end] {
                if name_col > 0 {
                    let prev_u = row_slice
                        .get(name_col - 1)
                        .map(cell_to_text)
                        .unwrap_or_default()
                        .to_ascii_uppercase();
                    if prev_u == "NIK" || prev_u == "ID" || prev_u == "NIP" {
                        nik_col = Some(name_col - 1);
                    }
                }
                if let Some(cell) = row_slice.get(name_col + 1) {
                    let next_u = cell_to_text(cell).to_ascii_uppercase();
                    if next_u == "NIK" || next_u == "ID" || next_u == "NIP" {
                        nik_col = Some(name_col + 1);
                    }
                }
            }

            // Detect WEEKLY 1..5 columns and optional TOTAL column (for broken-SUM auditing ONLY)
            let mut weekly_cols = Vec::new();
            let mut total_col = None;
            let scan_rows = [h_row, h_row + 1];
            for col in (name_col + 1)..search_end_col {
                if Some(col) == nik_col {
                    continue;
                }
                let mut is_weekly = false;
                let mut is_total = false;
                for &sr in &scan_rows {
                    if let Some(cell) = grid.get(sr).and_then(|r| r.get(col)) {
                        let up = cell_to_text(cell).to_ascii_uppercase();
                        if up.starts_with("WEEKLY")
                            || up.starts_with("WEEK ")
                            || matches!(up.as_str(), "W1" | "W2" | "W3" | "W4" | "W5" | "W6")
                        {
                            is_weekly = true;
                        } else if up == "TOTAL" || up.starts_with("TOTAL ") {
                            is_total = true;
                        }
                    }
                }
                if is_weekly {
                    weekly_cols.push(col);
                } else if is_total && total_col.is_none() {
                    total_col = Some(col);
                }
            }

            if weekly_cols.is_empty() {
                warnings.push(format!(
                    "Blok {} pada sheet '{sheet_name}' tidak memiliki kolom WEEKLY 1–5.",
                    kind.as_key()
                ));
                continue;
            }

            blocks.push(SectionBlock {
                kind,
                header_row: h_row,
                name_col,
                nik_col,
                weekly_cols,
                total_col,
            });
        }

        if blocks.is_empty() {
            continue;
        }

        let mut sheet_row_count = 0usize;
        for blk in &blocks {
            let start_row = blk.header_row + 2;
            for (r_idx, row) in grid.iter().enumerate().skip(start_row) {
                let raw_name = row.get(blk.name_col).map(cell_to_text).unwrap_or_default();
                let trimmed_name = raw_name.trim();
                if trimmed_name.is_empty() {
                    continue;
                }
                let upper_name = trimmed_name.to_ascii_uppercase();
                if upper_name == "TOTAL"
                    || upper_name.starts_with("TOTAL ")
                    || upper_name.starts_with("GRAND TOTAL")
                    || upper_name.starts_with("SUBTOTAL")
                {
                    break;
                }
                if is_date_range_or_header_text(trimmed_name) {
                    continue;
                }

                // Skip date-range subheader row (e.g., if weekly cells contain "3 - 7", "10 - 14")
                let weekly_texts: Vec<String> = blk
                    .weekly_cols
                    .iter()
                    .map(|&c| row.get(c).map(cell_to_text).unwrap_or_default())
                    .collect();
                if weekly_texts
                    .iter()
                    .any(|t| t.contains('-') && t.chars().any(|ch| ch.is_ascii_digit()))
                {
                    continue;
                }

                let raw_nik = blk
                    .nik_col
                    .and_then(|c| row.get(c))
                    .map(cell_to_text)
                    .map(|s| s.trim().to_string())
                    .filter(|s| !s.is_empty());

                // Sum WEEKLY 1..5 directly — NEVER trust raw Excel TOTAL column!
                let mut weekly_values = Vec::with_capacity(blk.weekly_cols.len());
                let mut weekly_sum: i32 = 0;
                for &wc in &blk.weekly_cols {
                    let v = row.get(wc).and_then(cell_to_nonneg_int).unwrap_or(0);
                    weekly_values.push(v);
                    weekly_sum = weekly_sum.saturating_add(v);
                }

                let excel_total_raw = blk.total_col.and_then(|tc| row.get(tc)).and_then(cell_to_nonneg_int);
                if let Some(raw_tot) = excel_total_raw
                    && raw_tot != weekly_sum
                {
                    broken_totals_corrected += 1;
                    if broken_total_samples.len() < 15 {
                        broken_total_samples.push(format!(
                            "{sheet_name} baris {} ({} · {}): TOTAL Excel={} -> Dikoreksi dari WEEKLY={}",
                            r_idx + 1,
                            trimmed_name,
                            blk.kind.as_key(),
                            raw_tot,
                            weekly_sum
                        ));
                    }
                }

                parsed_rows.push(ParsedDhuRow {
                    review_month: review_month.clone(),
                    sheet_name: sheet_name.clone(),
                    section: blk.kind,
                    raw_name: trimmed_name.to_string(),
                    raw_nik,
                    weekly_values,
                    weekly_sum,
                    excel_total_raw,
                });
                sheet_row_count += 1;
            }
        }

        if sheet_row_count > 0 && !monthly_sheets_found.contains(&review_month) {
            monthly_sheets_found.push(review_month);
        }
    }

    Ok(ParsedDhuWorkbook {
        sheets_scanned,
        monthly_sheets_found,
        rows: parsed_rows,
        broken_totals_corrected,
        broken_total_samples,
        warnings,
    })
}

#[derive(Debug, Clone)]
pub struct EmployeeMatchCandidate {
    pub id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub norm_name: String,
    pub tokens: Vec<String>,
    pub is_qc_operator: bool,
    pub is_operator_position: bool,
    pub is_active: bool,
    pub join_date: Option<NaiveDate>,
}

pub fn normalize_operator_name(raw: &str) -> String {
    // Strip parenthetical tags such as "(inline)", "(endline)", "(QC)"
    let mut stripped = String::with_capacity(raw.len());
    let mut depth = 0usize;
    for ch in raw.chars() {
        match ch {
            '(' => depth += 1,
            ')' => depth = depth.saturating_sub(1),
            _ if depth == 0 => stripped.push(ch),
            _ => {}
        }
    }
    let cleaned: String = stripped
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() {
                c.to_ascii_lowercase()
            } else if c == '\'' || c == '’' || c == '`' {
                // Drop apostrophes inside names ("Nusya'adah" -> "nusyaadah")
                '\0'
            } else {
                ' '
            }
        })
        .filter(|&c| c != '\0')
        .collect();
    cleaned.split_whitespace().collect::<Vec<_>>().join(" ")
}

fn levenshtein(a: &str, b: &str) -> usize {
    let a_bytes: Vec<char> = a.chars().collect();
    let b_bytes: Vec<char> = b.chars().collect();
    let m = a_bytes.len();
    let n = b_bytes.len();
    if m == 0 {
        return n;
    }
    if n == 0 {
        return m;
    }
    let mut prev: Vec<usize> = (0..=n).collect();
    let mut curr = vec![0usize; n + 1];
    for i in 1..=m {
        curr[0] = i;
        for j in 1..=n {
            let cost = usize::from(a_bytes[i - 1] != b_bytes[j - 1]);
            curr[j] = (prev[j] + 1).min(curr[j - 1] + 1).min(prev[j - 1] + cost);
        }
        std::mem::swap(&mut prev, &mut curr);
    }
    prev[n]
}

fn tokens_prefix_match(raw_tokens: &[String], cand_tokens: &[String]) -> bool {
    if raw_tokens.is_empty() || raw_tokens.len() > cand_tokens.len() {
        return false;
    }
    for (idx, rt) in raw_tokens.iter().enumerate() {
        let ct = &cand_tokens[idx];
        if idx + 1 == raw_tokens.len() {
            // Final raw token may be a prefix/initial of candidate token (e.g., "r" -> "rahmawati", "a" -> "anggraeni")
            if !ct.starts_with(rt.as_str()) {
                return false;
            }
        } else if rt.len() == 1 {
            if !ct.starts_with(rt.as_str()) {
                return false;
            }
        } else if ct != rt && !ct.starts_with(rt.as_str()) {
            return false;
        }
    }
    true
}

fn match_in_pool<'a>(
    norm_raw: &str,
    raw_tokens: &[String],
    pool: &[&'a EmployeeMatchCandidate],
    allow_fuzzy: bool,
) -> Option<&'a EmployeeMatchCandidate> {
    if pool.is_empty() || norm_raw.is_empty() {
        return None;
    }

    // 1. Exact normalized full name
    let exact: Vec<&EmployeeMatchCandidate> = pool
        .iter()
        .copied()
        .filter(|c| c.norm_name == norm_raw)
        .collect();
    if exact.len() == 1 {
        return Some(exact[0]);
    }
    if exact.len() > 1 {
        // Prefer latest join_date (most recent active/rehired contract)
        return exact.into_iter().max_by_key(|c| (c.is_active, c.join_date, c.id));
    }

    // 2. Prefix / initial token match (e.g., "Vindi" -> "Vindi ...", "Dea Fitriani A" -> "Dea Fitriani Anggraeni", "Elas R" -> "Elas Rahmawati")
    let prefix: Vec<&EmployeeMatchCandidate> = pool
        .iter()
        .copied()
        .filter(|c| tokens_prefix_match(raw_tokens, &c.tokens))
        .collect();
    if !prefix.is_empty() {
        let first_norm = &prefix[0].norm_name;
        if prefix.iter().all(|c| &c.norm_name == first_norm) {
            return prefix.into_iter().max_by_key(|c| (c.is_active, c.join_date, c.id));
        }
    }

    // 2b. Single-word first/last name unique match in QC pool (e.g., "Ikah" -> "Ikah ...")
    if raw_tokens.len() == 1 && allow_fuzzy {
        let tok = &raw_tokens[0];
        if tok.len() >= 4 {
            let contains_tok: Vec<&EmployeeMatchCandidate> = pool
                .iter()
                .copied()
                .filter(|c| c.tokens.iter().any(|ct| ct == tok))
                .collect();
            if !contains_tok.is_empty() {
                let first_norm = &contains_tok[0].norm_name;
                if contains_tok.iter().all(|c| &c.norm_name == first_norm) {
                    return contains_tok
                        .into_iter()
                        .max_by_key(|c| (c.is_active, c.join_date, c.id));
                }
            }
        }
    }

    // 3. Unique Levenshtein fuzzy match (for typos like "Dennnis", "Muhamamd", "Tiini", "Yuningsijh", "Nuorhman")
    if allow_fuzzy && norm_raw.len() >= 5 {
        let max_dist = if norm_raw.len() >= 14 {
            3
        } else if norm_raw.len() >= 9 {
            2
        } else {
            1
        };
        let mut scored: Vec<(usize, &EmployeeMatchCandidate)> = Vec::new();
        for &cand in pool {
            let d_full = levenshtein(norm_raw, &cand.norm_name);
            let mut best_d = d_full;
            // Also compare against same-length prefix of candidate tokens (e.g., "Fauzan Fathur" typo vs "Fauzan Fathur Rahman")
            if raw_tokens.len() >= 2 && cand.tokens.len() > raw_tokens.len() {
                let cand_prefix = cand.tokens[..raw_tokens.len()].join(" ");
                best_d = best_d.min(levenshtein(norm_raw, &cand_prefix));
            }
            if best_d <= max_dist {
                scored.push((best_d, cand));
            }
        }
        scored.sort_by_key(|(d, _)| *d);
        if let Some(&(best_d, best_cand)) = scored.first() {
            let best_ties: Vec<&EmployeeMatchCandidate> = scored
                .iter()
                .filter(|(d, _)| *d == best_d)
                .map(|(_, c)| *c)
                .collect();
            if best_ties.iter().all(|c| c.norm_name == best_cand.norm_name) {
                return best_ties
                    .into_iter()
                    .max_by_key(|c| (c.is_active, c.join_date, c.id));
            }
        }
    }

    None
}

pub fn match_operator_candidate<'a>(
    raw_nik: Option<&str>,
    raw_name: &str,
    candidates: &'a [EmployeeMatchCandidate],
) -> Option<&'a EmployeeMatchCandidate> {
    // 0. Exact NIK / employee_code match (highest priority)
    if let Some(nik) = raw_nik {
        let clean_nik = nik.trim().to_ascii_uppercase();
        if !clean_nik.is_empty()
            && let Some(found) = candidates
                .iter()
                .find(|c| c.employee_code.eq_ignore_ascii_case(&clean_nik))
        {
            return Some(found);
        }
    }

    let norm_raw = normalize_operator_name(raw_name);
    if norm_raw.is_empty() {
        return None;
    }
    let raw_tokens: Vec<String> = norm_raw.split_whitespace().map(str::to_string).collect();

    // Tier 1: Active QC Operators ONLY (`POS-QC-OPERATOR` / `Operator` in dept QC)
    let pool_qc_op_active: Vec<&EmployeeMatchCandidate> = candidates
        .iter()
        .filter(|c| c.is_active && c.is_qc_operator)
        .collect();
    if let Some(m) = match_in_pool(&norm_raw, &raw_tokens, &pool_qc_op_active, true) {
        return Some(m);
    }

    // Tier 2: Historical (resigned/terminated) QC Operators (for earlier months in the workbook)
    let pool_qc_op_historical: Vec<&EmployeeMatchCandidate> = candidates
        .iter()
        .filter(|c| !c.is_active && c.is_qc_operator)
        .collect();
    if let Some(m) = match_in_pool(&norm_raw, &raw_tokens, &pool_qc_op_historical, true) {
        return Some(m);
    }

    // Tier 3: Active operators in other departments who may have transferred from QC (exact/unique prefix ONLY; NEVER matches SPV/Manager/Staff)
    let pool_other_op_active: Vec<&EmployeeMatchCandidate> = candidates
        .iter()
        .filter(|c| c.is_active && c.is_operator_position && !c.is_qc_operator)
        .collect();
    if let Some(m) = match_in_pool(&norm_raw, &raw_tokens, &pool_other_op_active, false) {
        return Some(m);
    }

    None
}

pub async fn import_dhu_excel_bytes(
    bytes: &[u8],
    filename: &str,
    filter_month: Option<&str>,
    year_override: Option<i32>,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<DhuImportReport> {
    let fallback_year = year_override
        .or_else(|| {
            filter_month
                .and_then(|fm| fm.get(0..4))
                .and_then(|y| y.parse::<i32>().ok())
        })
        .unwrap_or_else(|| chrono::Local::now().year());

    let parsed = parse_dhu_workbook_bytes(bytes, filter_month, fallback_year)?;

    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, e.employment_status,
                UPPER(d.code) AS dept_code,
                p.code AS pos_code,
                p.name AS pos_name,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS jd
         FROM employees e
         INNER JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL
         ORDER BY e.id ASC"
    )
    .select()
    .await?;

    let mut candidates = Vec::with_capacity(emp_rows.len());
    for r in emp_rows {
        let full_name: String = r.try_get("full_name")?;
        let norm_name = normalize_operator_name(&full_name);
        let tokens: Vec<String> = norm_name.split_whitespace().map(str::to_string).collect();
        let dept_code: String = r.try_get("dept_code")?;
        let pos_code: Option<String> = r.try_get("pos_code")?;
        let pos_name: Option<String> = r.try_get("pos_name")?;
        let status: String = r.try_get("employment_status")?;
        let is_op_pos = is_qc_operator_position(pos_code.as_deref(), pos_name.as_deref());
        candidates.push(EmployeeMatchCandidate {
            id: r.try_get("id")?,
            employee_code: r.try_get("employee_code")?,
            full_name,
            norm_name,
            tokens,
            is_qc_operator: dept_code == "QC" && is_op_pos,
            is_operator_position: is_op_pos,
            is_active: status == "active",
            join_date: r
                .try_get::<Option<String>>("jd")?
                .and_then(|s| NaiveDate::parse_from_str(&s, "%Y-%m-%d").ok()),
        });
    }

    #[derive(Default)]
    struct AggBucket {
        endline_defect: i32,
        finishing_defect: i32,
        ukur_defect: i32,
        endline_rows: usize,
        finishing_rows: usize,
        ukur_rows: usize,
        endline_weekly: Vec<i32>,
        finishing_weekly: Vec<i32>,
        ukur_weekly: Vec<i32>,
        matched_names: Vec<String>,
        sheets: Vec<String>,
    }

    let mut buckets: BTreeMap<(String, i64), AggBucket> = BTreeMap::new();
    let mut unmatched_set: BTreeMap<String, Vec<String>> = BTreeMap::new();
    let mut duplicate_merges = 0usize;

    for row in &parsed.rows {
        let Some(cand) = match_operator_candidate(row.raw_nik.as_deref(), &row.raw_name, &candidates) else {
            unmatched_set
                .entry(format!("{} ({})", row.raw_name, row.review_month))
                .or_default()
                .push(row.section.as_key().to_string());
            continue;
        };

        let bucket = buckets.entry((row.review_month.clone(), cand.id)).or_default();
        let merge_weekly = |dst: &mut Vec<i32>, src: &[i32]| {
            if dst.len() < src.len() {
                dst.resize(src.len(), 0);
            }
            for (i, &v) in src.iter().enumerate() {
                dst[i] = dst[i].saturating_add(v);
            }
        };

        match row.section {
            QcSectionKind::Endline => {
                if bucket.endline_rows > 0 {
                    duplicate_merges += 1;
                }
                bucket.endline_rows += 1;
                bucket.endline_defect = bucket.endline_defect.saturating_add(row.weekly_sum);
                merge_weekly(&mut bucket.endline_weekly, &row.weekly_values);
            }
            QcSectionKind::Finishing => {
                if bucket.finishing_rows > 0 {
                    duplicate_merges += 1;
                }
                bucket.finishing_rows += 1;
                bucket.finishing_defect = bucket.finishing_defect.saturating_add(row.weekly_sum);
                merge_weekly(&mut bucket.finishing_weekly, &row.weekly_values);
            }
            QcSectionKind::Ukur => {
                if bucket.ukur_rows > 0 {
                    duplicate_merges += 1;
                }
                bucket.ukur_rows += 1;
                bucket.ukur_defect = bucket.ukur_defect.saturating_add(row.weekly_sum);
                merge_weekly(&mut bucket.ukur_weekly, &row.weekly_values);
            }
        }
        if !bucket.matched_names.contains(&row.raw_name) {
            bucket.matched_names.push(row.raw_name.clone());
        }
        if !bucket.sheets.contains(&row.sheet_name) {
            bucket.sheets.push(row.sheet_name.clone());
        }
    }

    // Check locked months before upserting
    let mut locked_months = HashSet::new();
    let distinct_months: HashSet<String> = buckets.keys().map(|(m, _)| m.clone()).collect();
    for m in &distinct_months {
        if let Some((start, _)) = month_bounds(m)
            && governance::assert_date_not_locked(start, "review_month").await.is_err()
        {
            locked_months.insert(m.clone());
        }
    }

    let source_label = format!("Impor Excel DHU ({filename})");
    let mut operators_saved = 0usize;
    let mut months_imported_set: BTreeMap<String, ()> = BTreeMap::new();

    let mut tx = db::begin().await?;
    for ((review_month, emp_id), b) in &buckets {
        if locked_months.contains(review_month) {
            continue;
        }
        let total = b
            .endline_defect
            .saturating_add(b.finishing_defect)
            .saturating_add(b.ukur_defect);
        let breakdown = json!({
            "endline": b.endline_weekly,
            "finishing": b.finishing_weekly,
            "ukur": b.ukur_weekly,
            "matched_excel_names": b.matched_names,
            "sheets": b.sheets,
        });
        let breakdown_str = breakdown.to_string();
        let endline = b.endline_defect;
        let finishing = b.finishing_defect;
        let ukur = b.ukur_defect;

        db::query!(
            tx,
            "INSERT INTO qc_operator_monthly_records
                (employee_id, review_month, endline_defect, finishing_defect, ukur_defect, total_defect,
                 weekly_breakdown_json, source_label, recorded_by, created_at, updated_at)
             VALUES
                ({emp_id}, {review_month}, {endline}, {finishing}, {ukur}, {total},
                 CAST({breakdown_str} AS jsonb), {source_label}, {actor_id}, NOW(), NOW())
             ON CONFLICT (employee_id, review_month) DO UPDATE SET
                endline_defect = EXCLUDED.endline_defect,
                finishing_defect = EXCLUDED.finishing_defect,
                ukur_defect = EXCLUDED.ukur_defect,
                total_defect = EXCLUDED.total_defect,
                weekly_breakdown_json = EXCLUDED.weekly_breakdown_json,
                source_label = EXCLUDED.source_label,
                recorded_by = EXCLUDED.recorded_by,
                updated_at = NOW()"
        )
        .statement()
        .await?;

        operators_saved += 1;
        months_imported_set.insert(review_month.clone(), ());
    }
    tx.commit().await?;

    let months_imported: Vec<String> = months_imported_set.into_keys().collect();
    let unmatched_names: Vec<String> = unmatched_set
        .into_iter()
        .map(|(k, secs)| format!("{k} [{}]", secs.join(", ")))
        .collect();

    let report = DhuImportReport {
        filename: filename.to_string(),
        sheets_scanned: parsed.sheets_scanned,
        months_imported,
        rows_parsed: parsed.rows.len(),
        operators_saved,
        duplicate_merges,
        broken_totals_corrected: parsed.broken_totals_corrected,
        broken_total_samples: parsed.broken_total_samples,
        skipped_locked_months: locked_months.len(),
        unmatched_names,
        warnings: parsed.warnings,
    };

    let audit_val = serde_json::to_value(&report).unwrap_or_else(|_| json!({}));
    let _ = audit::record(
        actor_id,
        "qc_operator_dhu_imported",
        "qc_operator_monthly_records",
        None,
        None,
        Some(&audit_val),
        Some(&format!("Impor rekap DHU Operator QC dari {filename}")),
        None,
        request,
    )
    .await;

    Ok(report)
}
