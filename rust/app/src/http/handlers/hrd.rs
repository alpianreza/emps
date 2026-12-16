
use chrono::{Datelike, Duration, NaiveDate, NaiveTime};
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::{Response, UploadedFile};
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{self, HrdEvaluation, format_e2, parse_e2};
use crate::hrd::{
    AttendanceStatus, DisciplinaryLetterType, GRACE_MINUTES, LeaveType, TrainingCategory, TrainingCompletionStatus,
    TrainingTier, absence_excel_import, fingerprint_import, holiday, is_friday, is_weekend,
};
use crate::models::User;
use crate::storage_compat;

const PER_PAGE: i64 = 15;

#[laravel::query]
pub struct HrdIndexQuery {
    month: Option<String>,
    tab: Option<String>,
    search: Option<String>,
    department_id: Option<i64>,
    status: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    page: i64,
    detail: Option<i64>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct FingerprintImportInput {
    #[validate(required, extensions("csv", "txt"), max_kilobytes(20480))]
    csv_file: UploadedFile,
    progress_key: Option<String>,
    #[serde(default)]
    confirm_overwrite: bool,
}

#[laravel::input]
#[validate(authenticated)]
pub struct AbsenceExcelInput {
    #[validate(required, extensions("xlsx", "xls"), max_kilobytes(15360))]
    absence_excel_file: UploadedFile,
    filter_month: Option<String>,
    progress_key: Option<String>,
    #[serde(default)]
    confirm_overwrite: bool,
}

#[laravel::input]
#[validate(authenticated)]
pub struct GenerateSchedulesInput {
    #[validate(required)]
    month: String,
    #[validate(required, max_length(30))]
    shift_code: String,
    #[validate(required)]
    scheduled_start: String,
    #[validate(required)]
    scheduled_end: String,
    #[validate(required, min_value(0), max_value(180))]
    break_minutes: i16,
    #[serde(default)]
    include_saturday: bool,
    department_id: Option<i64>,
    #[serde(default)]
    confirm_overwrite: bool,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreAttendanceInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    attendance_date: String,
    status: Option<String>,
    clock_in: Option<String>,
    clock_out: Option<String>,
    notes: Option<String>,
    #[serde(default)]
    confirm_overwrite: bool,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreLeaveInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    leave_type: String,
    #[validate(required)]
    start_date: String,
    #[validate(required)]
    end_date: String,
    #[validate(required, min_length(5), max_length(500))]
    reason: String,
    #[serde(default = "default_true_hrd")]
    auto_approve: bool,
    #[validate(extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    document: Option<UploadedFile>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct DecideLeaveInput {
    #[validate(required)]
    decision: String,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreDisciplinaryInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    letter_type: String,
    #[validate(required, max_length(80))]
    letter_number: String,
    #[validate(required)]
    issued_date: String,
    valid_until: Option<String>,
    #[validate(required, max_length(100))]
    violation_category: String,
    #[validate(required, min_length(5), max_length(1000))]
    description: String,
    #[validate(extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    document: Option<UploadedFile>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct RevokeDisciplinaryInput {
    #[validate(required, min_length(5), max_length(500))]
    reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreTrainingInput {
    id: Option<i64>,
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required, max_length(50))]
    training_code: String,
    #[validate(required, max_length(160))]
    training_name: String,
    #[validate(required)]
    category: String,
    custom_category: Option<String>,
    #[validate(required)]
    training_tier: String,
    #[validate(required)]
    scheduled_date: String,
    completed_date: Option<String>,
    is_mandatory: Option<bool>,
    #[validate(required)]
    completion_status: String,
    score: Option<String>,
    notes: Option<String>,
}

#[derive(Serialize)]
struct TrainingCategoryOption {
    value: String,
    label: String,
}

fn default_true_hrd() -> bool {
    true
}

#[derive(Serialize)]
struct DepartmentOption {
    id: i64,
    code: String,
    name: String,
}

#[derive(Serialize)]
struct EmployeeSummary {
    id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    section_name: Option<String>,
    position_name: Option<String>,
    employment_status: String,
}

#[derive(Serialize)]
struct ScoreRow {
    employee: EmployeeSummary,
    evaluation: HrdEvaluation,
}

#[derive(Serialize)]
struct EmployeeDetailLogs {
    attendance: Vec<AttendanceLogRow>,
    leaves: Vec<LeaveRow>,
    disciplinary: Vec<DisciplinaryRow>,
    training: Vec<TrainingRow>,
}

#[derive(Serialize)]
struct AttendanceLogRow {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    section_name: Option<String>,
    attendance_date: String,
    clock_in: Option<String>,
    clock_out: Option<String>,
    late_minutes: i16,
    early_leave_minutes: i16,
    actual_work_minutes: i16,
    status: String,
    status_label: String,
    source: String,
    is_locked: bool,
    notes: Option<String>,
}

#[derive(Serialize)]
struct LeaveRow {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    leave_type: String,
    leave_type_label: String,
    start_date: String,
    end_date: String,
    total_days: i16,
    approval_status: String,
    reason: String,
    approved_by_name: Option<String>,
    has_document: bool,
}

#[derive(Serialize)]
struct DisciplinaryRow {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    letter_type: String,
    letter_type_label: String,
    letter_number: String,
    issued_date: String,
    valid_until: Option<String>,
    violation_category: String,
    description: String,
    status: String,
    issued_by_name: Option<String>,
    has_document: bool,
    emp_sp_summary: String,
}

#[derive(Serialize)]
struct TrainingRow {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    training_code: String,
    training_name: String,
    category: String,
    category_label: String,
    training_tier: String,
    training_tier_label: String,
    scheduled_date: String,
    completed_date: Option<String>,
    is_mandatory: bool,
    completion_status: String,
    completion_status_label: String,
    score: Option<String>,
    notes: Option<String>,
}

#[derive(Serialize)]
struct Paginated<T: Serialize> {
    rows: Vec<T>,
    page: i64,
    last_page: i64,
    total: i64,
}

#[derive(Serialize)]
struct HrdSummaryStats {
    total_employees: i64,
    complete_count: i64,
    pending_count: i64,
    avg_hrd_score: Option<String>,
    pending_leave_count: i64,
    active_sp_count: i64,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<HrdIndexQuery>,
) -> laravel::Result<Page> {
    user.require_permission("hrd.view").await?;
    let can_manage = user.can("hrd.manage").await?;

    let (selected_month, period_start, period_end, period_label) = resolve_month(query.month.as_deref());
    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    let active_tab = match query.tab.as_deref().unwrap_or("scores") {
        t @ ("scores" | "attendance" | "leaves" | "disciplinary" | "training") => t.to_string(),
        _ => "scores".to_string(),
    };
    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let dept_id = query.department_id;
    let status_filter = query.status.filter(|s| AttendanceStatus::from_db(s).is_some());
    let page = query.page.max(1);
    let offset = (page - 1) * PER_PAGE;

    // Active departments with active/probation employees for filter dropdown
    let dept_rows = db::query!(
        "SELECT d.id, d.code, d.name
         FROM departments d
         WHERE d.is_active = true
           AND EXISTS (
               SELECT 1 FROM employees e
               WHERE e.department_id = d.id
                 AND e.deleted_at IS NULL
                 AND e.employment_status IN ('active', 'probation')
           )
         ORDER BY d.name ASC"
    )
    .select()
    .await?;
    let mut departments = Vec::with_capacity(dept_rows.len());
    for row in dept_rows {
        departments.push(DepartmentOption {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
        });
    }

    // Summary counts matching PHP HrdAssessmentCenter
    let total_employees: i64 = db::query!(
        "SELECT COUNT(*)
         FROM employees e
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
           AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let complete_count: i64 = db::query!(
        "SELECT COUNT(*)
         FROM employees e
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
           AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
           AND EXISTS (
               SELECT 1 FROM attendance_records ar
               WHERE ar.employee_id = e.id
                 AND ar.attendance_date >= CAST({start_str} AS date)
                 AND ar.attendance_date <= CAST({end_str} AS date)
           )
           AND EXISTS (
               SELECT 1 FROM attendance_schedules s
               WHERE s.employee_id = e.id
                 AND s.is_working_day = true
                 AND s.work_date >= CAST({start_str} AS date)
                 AND s.work_date <= CAST({end_str} AS date)
           )"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let pending_count = (total_employees - complete_count).max(0);

    let pending_leave_count: i64 = db::query!("SELECT COUNT(*) FROM leave_records WHERE approval_status = 'pending'")
        .scalar()
        .await?
        .unwrap_or(0);

    let active_sp_count: i64 = db::query!(
        "SELECT COUNT(*)
         FROM disciplinary_records
         WHERE status IN ('active', 'expired')
           AND issued_date <= CAST({end_str} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    // Load active tab paginated data
    let mut scores_page: Option<Paginated<ScoreRow>> = None;
    let mut attendance_page: Option<Paginated<AttendanceLogRow>> = None;
    let mut leaves_page: Option<Paginated<LeaveRow>> = None;
    let mut disciplinary_page: Option<Paginated<DisciplinaryRow>> = None;
    let mut training_page: Option<Paginated<TrainingRow>> = None;
    let mut avg_hrd_score: Option<String> = None;

    match active_tab.as_str() {
        "scores" => {
            let emp_rows = db::query!(
                "SELECT e.id, e.employee_code, e.full_name, e.employment_status,
                        COALESCE(d.name, '-') AS department_name,
                        s.name AS section_name,
                        p.name AS position_name
                 FROM employees e
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN sections s ON s.id = e.section_id
                 LEFT JOIN positions p ON p.id = e.position_id
                 WHERE e.deleted_at IS NULL
                   AND e.employment_status IN ('active', 'probation')
                   AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
                 ORDER BY
                   CASE WHEN EXISTS (
                       SELECT 1 FROM attendance_records ar
                       WHERE ar.employee_id = e.id
                         AND ar.attendance_date >= CAST({start_str} AS date)
                         AND ar.attendance_date <= CAST({end_str} AS date)
                   ) THEN 0 ELSE 1 END,
                   e.employee_code ASC
                 LIMIT {PER_PAGE} OFFSET {offset}"
            )
            .select()
            .await?;

            let mut emps: Vec<EmployeeSummary> = Vec::with_capacity(emp_rows.len());
            let mut emp_ids: Vec<i64> = Vec::with_capacity(emp_rows.len());
            for row in emp_rows {
                let id: i64 = row.try_get("id")?;
                emp_ids.push(id);
                emps.push(EmployeeSummary {
                    id,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    section_name: row.try_get("section_name")?,
                    position_name: row.try_get("position_name")?,
                    employment_status: row.try_get("employment_status")?,
                });
            }

            let mut eval_map = scoring::evaluate_employees_batch(&emp_ids, period_start, period_end).await?;
            let mut rows: Vec<ScoreRow> = Vec::with_capacity(emps.len());
            let mut score_sum_e2: i128 = 0;
            let mut score_cnt: i128 = 0;

            for emp in emps {
                if let Some(ev) = eval_map.remove(&emp.id) {
                    if ev.is_complete
                        && let Some(ref ts) = ev.total_score
                    {
                        score_sum_e2 += parse_e2(ts);
                        score_cnt += 1;
                    }
                    rows.push(ScoreRow {
                        employee: emp,
                        evaluation: ev,
                    });
                }
            }

            if score_cnt > 0 {
                // Match PHP bcdiv($sum, $cnt, 2) truncation at 2 decimal places
                avg_hrd_score = Some(format_e2(score_sum_e2 / score_cnt));
            }

            let last_page = ((total_employees + PER_PAGE - 1) / PER_PAGE).max(1);
            scores_page = Some(Paginated {
                rows,
                page,
                last_page,
                total: total_employees,
            });
        }
        "attendance" => {
            let total: i64 = db::query!(
                "SELECT COUNT(*)
                 FROM attendance_records ar
                 INNER JOIN employees e ON e.id = ar.employee_id AND e.deleted_at IS NULL
                 WHERE ar.attendance_date >= CAST({start_str} AS date)
                   AND ar.attendance_date <= CAST({end_str} AS date)
                   AND (CAST({status_filter} AS text) IS NULL OR ar.status = CAST({status_filter} AS text))
                   AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})"
            )
            .scalar()
            .await?
            .unwrap_or(0);

            let log_rows = db::query!(
                "SELECT ar.id, ar.employee_id, e.employee_code, e.full_name,
                        COALESCE(d.name, '-') AS department_name,
                        s.name AS section_name,
                        TO_CHAR(ar.attendance_date, 'YYYY-MM-DD') AS att_date,
                        TO_CHAR(ar.clock_in, 'HH24:MI') AS cin,
                        TO_CHAR(ar.clock_out, 'HH24:MI') AS cout,
                        ar.late_minutes, ar.early_leave_minutes, ar.actual_work_minutes,
                        ar.status, ar.source, ar.is_locked, ar.notes
                 FROM attendance_records ar
                 INNER JOIN employees e ON e.id = ar.employee_id AND e.deleted_at IS NULL
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN sections s ON s.id = e.section_id
                 WHERE ar.attendance_date >= CAST({start_str} AS date)
                   AND ar.attendance_date <= CAST({end_str} AS date)
                   AND (CAST({status_filter} AS text) IS NULL OR ar.status = CAST({status_filter} AS text))
                   AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
                 ORDER BY ar.attendance_date DESC, ar.employee_id ASC
                 LIMIT {PER_PAGE} OFFSET {offset}"
            )
            .select()
            .await?;

            let mut rows = Vec::with_capacity(log_rows.len());
            for row in log_rows {
                let status: String = row.try_get("status")?;
                let status_label = AttendanceStatus::from_db(&status)
                    .map(|s| s.label().to_string())
                    .unwrap_or_else(|| status.clone());
                rows.push(AttendanceLogRow {
                    id: row.try_get("id")?,
                    employee_id: row.try_get("employee_id")?,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    section_name: row.try_get("section_name")?,
                    attendance_date: row.try_get("att_date")?,
                    clock_in: row.try_get("cin")?,
                    clock_out: row.try_get("cout")?,
                    late_minutes: row.try_get("late_minutes")?,
                    early_leave_minutes: row.try_get("early_leave_minutes")?,
                    actual_work_minutes: row.try_get("actual_work_minutes")?,
                    status,
                    status_label,
                    source: row.try_get("source")?,
                    is_locked: row.try_get("is_locked")?,
                    notes: row.try_get("notes")?,
                });
            }

            let last_page = ((total + PER_PAGE - 1) / PER_PAGE).max(1);
            attendance_page = Some(Paginated {
                rows,
                page,
                last_page,
                total,
            });
        }
        "leaves" => {
            let total: i64 = db::query!(
                "SELECT COUNT(*)
                 FROM leave_records lr
                 INNER JOIN employees e ON e.id = lr.employee_id AND e.deleted_at IS NULL
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})"
            )
            .scalar()
            .await?
            .unwrap_or(0);

            let l_rows = db::query!(
                "SELECT lr.id, lr.employee_id, e.employee_code, e.full_name,
                        COALESCE(d.name, '-') AS department_name,
                        lr.leave_type,
                        TO_CHAR(lr.start_date, 'YYYY-MM-DD') AS s_date,
                        TO_CHAR(lr.end_date, 'YYYY-MM-DD') AS e_date,
                        lr.total_days, lr.approval_status, lr.reason,
                        u.name AS approved_by_name,
                        (lr.document_path IS NOT NULL) AS has_doc
                 FROM leave_records lr
                 INNER JOIN employees e ON e.id = lr.employee_id AND e.deleted_at IS NULL
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN users u ON u.id = lr.approved_by
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
                 ORDER BY lr.start_date DESC, lr.id DESC
                 LIMIT {PER_PAGE} OFFSET {offset}"
            )
            .select()
            .await?;

            let mut rows = Vec::with_capacity(l_rows.len());
            for row in l_rows {
                let leave_type: String = row.try_get("leave_type")?;
                let leave_type_label = LeaveType::from_db(&leave_type)
                    .map(|t| t.label().to_string())
                    .unwrap_or_else(|| leave_type.clone());
                rows.push(LeaveRow {
                    id: row.try_get("id")?,
                    employee_id: row.try_get("employee_id")?,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    leave_type,
                    leave_type_label,
                    start_date: row.try_get("s_date")?,
                    end_date: row.try_get("e_date")?,
                    total_days: row.try_get("total_days")?,
                    approval_status: row.try_get("approval_status")?,
                    reason: row.try_get("reason")?,
                    approved_by_name: row.try_get("approved_by_name")?,
                    has_document: row.try_get("has_doc")?,
                });
            }

            let last_page = ((total + PER_PAGE - 1) / PER_PAGE).max(1);
            leaves_page = Some(Paginated {
                rows,
                page,
                last_page,
                total,
            });
        }
        "disciplinary" => {
            let total: i64 = db::query!(
                "SELECT COUNT(*)
                 FROM disciplinary_records dr
                 INNER JOIN employees e ON e.id = dr.employee_id AND e.deleted_at IS NULL
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR dr.letter_number ILIKE {search_like} OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})"
            )
            .scalar()
            .await?
            .unwrap_or(0);

            let d_rows = db::query!(
                "SELECT dr.id, dr.employee_id, e.employee_code, e.full_name,
                        COALESCE(d.name, '-') AS department_name,
                        dr.letter_type, dr.letter_number,
                        TO_CHAR(dr.issued_date, 'YYYY-MM-DD') AS i_date,
                        TO_CHAR(dr.valid_until, 'YYYY-MM-DD') AS v_date,
                        dr.violation_category, dr.description, dr.status,
                        u.name AS issued_by_name,
                        (dr.document_path IS NOT NULL) AS has_doc
                 FROM disciplinary_records dr
                 INNER JOIN employees e ON e.id = dr.employee_id AND e.deleted_at IS NULL
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN users u ON u.id = dr.issued_by
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR dr.letter_number ILIKE {search_like} OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
                 ORDER BY dr.issued_date DESC, dr.id DESC
                 LIMIT {PER_PAGE} OFFSET {offset}"
            )
            .select()
            .await?;

            // Precompute per-employee career non-revoked SP tally
            let mut sp_tally_by_emp: std::collections::HashMap<i64, Vec<(String, i64)>> =
                std::collections::HashMap::new();
            let emp_ids_page: Vec<i64> = d_rows
                .iter()
                .filter_map(|r| r.try_get::<i64>("employee_id").ok())
                .collect();
            if !emp_ids_page.is_empty() {
                let ids_json = serde_json::to_string(&emp_ids_page)?;
                let tally_rows = db::query!(
                    "SELECT employee_id, letter_type, COUNT(*) AS cnt
                     FROM disciplinary_records
                     WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
                       AND status IN ('active', 'expired')
                     GROUP BY employee_id, letter_type
                     ORDER BY employee_id, letter_type"
                )
                .select()
                .await?;
                for tr in tally_rows {
                    let eid: i64 = tr.try_get("employee_id")?;
                    let lt: String = tr.try_get("letter_type")?;
                    let cnt: i64 = tr.try_get("cnt")?;
                    sp_tally_by_emp.entry(eid).or_default().push((lt, cnt));
                }
            }

            let mut rows = Vec::with_capacity(d_rows.len());
            for row in d_rows {
                let emp_id_row: i64 = row.try_get("employee_id")?;
                let letter_type: String = row.try_get("letter_type")?;
                let letter_type_label = DisciplinaryLetterType::from_db(&letter_type)
                    .map(|t| t.label().to_string())
                    .unwrap_or_else(|| letter_type.clone());
                let emp_sp_summary = sp_tally_by_emp
                    .get(&emp_id_row)
                    .map(|list| {
                        list.iter()
                            .map(|(lt, cnt)| {
                                let short = match lt.as_str() {
                                    "coaching" => "Coaching",
                                    "sp1" => "SP1",
                                    "sp2" => "SP2",
                                    "sp3" => "SP3",
                                    "suspension" => "Skorsing",
                                    "regulation_violation" => "PP",
                                    _ => lt.as_str(),
                                };
                                format!("{short} {cnt}x")
                            })
                            .collect::<Vec<_>>()
                            .join(", ")
                    })
                    .filter(|s| !s.is_empty())
                    .unwrap_or_else(|| "0".to_string());
                rows.push(DisciplinaryRow {
                    id: row.try_get("id")?,
                    employee_id: emp_id_row,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    letter_type,
                    letter_type_label,
                    letter_number: row.try_get("letter_number")?,
                    issued_date: row.try_get("i_date")?,
                    valid_until: row.try_get("v_date")?,
                    violation_category: row.try_get("violation_category")?,
                    description: row.try_get("description")?,
                    status: row.try_get("status")?,
                    issued_by_name: row.try_get("issued_by_name")?,
                    has_document: row.try_get("has_doc")?,
                    emp_sp_summary,
                });
            }

            let last_page = ((total + PER_PAGE - 1) / PER_PAGE).max(1);
            disciplinary_page = Some(Paginated {
                rows,
                page,
                last_page,
                total,
            });
        }
        "training" => {
            let total: i64 = db::query!(
                "SELECT COUNT(*)
                 FROM training_records tr
                 INNER JOIN employees e ON e.id = tr.employee_id AND e.deleted_at IS NULL
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR tr.training_name ILIKE {search_like} OR tr.training_code ILIKE {search_like} OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})"
            )
            .scalar()
            .await?
            .unwrap_or(0);

            let t_rows = db::query!(
                "SELECT tr.id, tr.employee_id, e.employee_code, e.full_name,
                        COALESCE(d.name, '-') AS department_name,
                        tr.training_code, tr.training_name, tr.category,
                        tc.name AS custom_cat_name, tr.training_tier,
                        TO_CHAR(tr.scheduled_date, 'YYYY-MM-DD') AS sched_date,
                        TO_CHAR(tr.completed_date, 'YYYY-MM-DD') AS comp_date,
                        tr.is_mandatory, tr.completion_status,
                        CAST(tr.score AS text) AS score_text,
                        tr.notes
                 FROM training_records tr
                 INNER JOIN employees e ON e.id = tr.employee_id AND e.deleted_at IS NULL
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN training_categories tc ON tc.code = tr.category
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR tr.training_name ILIKE {search_like} OR tr.training_code ILIKE {search_like} OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
                 ORDER BY tr.scheduled_date DESC, tr.id DESC
                 LIMIT {PER_PAGE} OFFSET {offset}"
            )
            .select()
            .await?;

            let mut rows = Vec::with_capacity(t_rows.len());
            for row in t_rows {
                let category: String = row.try_get("category")?;
                let custom_cat: Option<String> = row.try_get("custom_cat_name")?;
                let category_label = custom_cat.unwrap_or_else(|| TrainingCategory::format_label(&category));
                let is_mandatory: bool = row.try_get("is_mandatory")?;
                let tier_raw: Option<String> = row.try_get("training_tier")?;
                let tier_enum = tier_raw
                    .as_deref()
                    .and_then(TrainingTier::from_db)
                    .unwrap_or(if is_mandatory {
                        TrainingTier::Mandatory
                    } else {
                        TrainingTier::Routine
                    });
                let completion_status: String = row.try_get("completion_status")?;
                let completion_status_label = TrainingCompletionStatus::from_db(&completion_status)
                    .map(|s| s.label().to_string())
                    .unwrap_or_else(|| completion_status.clone());
                rows.push(TrainingRow {
                    id: row.try_get("id")?,
                    employee_id: row.try_get("employee_id")?,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    training_code: row.try_get("training_code")?,
                    training_name: row.try_get("training_name")?,
                    category,
                    category_label,
                    training_tier: tier_enum.as_str().to_string(),
                    training_tier_label: tier_enum.short_label().to_string(),
                    scheduled_date: row.try_get("sched_date")?,
                    completed_date: row.try_get("comp_date")?,
                    is_mandatory,
                    completion_status,
                    completion_status_label,
                    score: row.try_get("score_text")?,
                    notes: row.try_get("notes")?,
                });
            }

            let last_page = ((total + PER_PAGE - 1) / PER_PAGE).max(1);
            training_page = Some(Paginated {
                rows,
                page,
                last_page,
                total,
            });
        }
        _ => {}
    }

    // Optional 7-indicator breakdown + personal HRD logs modal for selected employee
    let mut detail_row: Option<ScoreRow> = None;
    let mut detail_logs: Option<EmployeeDetailLogs> = None;
    if let Some(detail_emp_id) = query.detail {
        let emp_opt = db::query!(
            "SELECT e.id, e.employee_code, e.full_name, e.employment_status,
                    COALESCE(d.name, '-') AS department_name,
                    s.name AS section_name,
                    p.name AS position_name
             FROM employees e
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN sections s ON s.id = e.section_id
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE e.id = {detail_emp_id} AND e.deleted_at IS NULL
             LIMIT 1"
        )
        .select_one()
        .await?;

        if let Some(row) = emp_opt
            && let Some(ev) = scoring::evaluate_employee(detail_emp_id, period_start, period_end).await?
        {
            let emp_code: String = row.try_get("employee_code")?;
            let emp_name: String = row.try_get("full_name")?;
            let emp_dept: String = row.try_get("department_name")?;
            let emp_sec: Option<String> = row.try_get("section_name")?;

            // 1) Log Absensi milik karyawan pada bulan terpilih
            let d_att_rows = db::query!(
                "SELECT id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS att_date,
                        TO_CHAR(clock_in, 'HH24:MI') AS cin,
                        TO_CHAR(clock_out, 'HH24:MI') AS cout,
                        late_minutes, early_leave_minutes, actual_work_minutes,
                        status, source, is_locked, notes
                 FROM attendance_records
                 WHERE employee_id = {detail_emp_id}
                   AND attendance_date >= CAST({start_str} AS date)
                   AND attendance_date <= CAST({end_str} AS date)
                 ORDER BY attendance_date DESC"
            )
            .select()
            .await?;
            let mut emp_att = Vec::with_capacity(d_att_rows.len());
            for ar in d_att_rows {
                let st: String = ar.try_get("status")?;
                let st_label = AttendanceStatus::from_db(&st)
                    .map(|s| s.label().to_string())
                    .unwrap_or_else(|| st.clone());
                emp_att.push(AttendanceLogRow {
                    id: ar.try_get("id")?,
                    employee_id: detail_emp_id,
                    employee_code: emp_code.clone(),
                    full_name: emp_name.clone(),
                    department_name: emp_dept.clone(),
                    section_name: emp_sec.clone(),
                    attendance_date: ar.try_get("att_date")?,
                    clock_in: ar.try_get("cin")?,
                    clock_out: ar.try_get("cout")?,
                    late_minutes: ar.try_get("late_minutes")?,
                    early_leave_minutes: ar.try_get("early_leave_minutes")?,
                    actual_work_minutes: ar.try_get("actual_work_minutes")?,
                    status: st,
                    status_label: st_label,
                    source: ar.try_get("source")?,
                    is_locked: ar.try_get("is_locked")?,
                    notes: ar.try_get("notes")?,
                });
            }

            // 2) Cuti & Sakit Resmi milik karyawan
            let d_leave_rows = db::query!(
                "SELECT lr.id, lr.leave_type,
                        TO_CHAR(lr.start_date, 'YYYY-MM-DD') AS s_date,
                        TO_CHAR(lr.end_date, 'YYYY-MM-DD') AS e_date,
                        lr.total_days, lr.approval_status, lr.reason,
                        u.name AS approved_by_name,
                        (lr.document_path IS NOT NULL) AS has_doc
                 FROM leave_records lr
                 LEFT JOIN users u ON u.id = lr.approved_by
                 WHERE lr.employee_id = {detail_emp_id}
                 ORDER BY lr.start_date DESC, lr.id DESC
                 LIMIT 50"
            )
            .select()
            .await?;
            let mut emp_leaves = Vec::with_capacity(d_leave_rows.len());
            for lr in d_leave_rows {
                let lt: String = lr.try_get("leave_type")?;
                let lt_label = LeaveType::from_db(&lt)
                    .map(|t| t.label().to_string())
                    .unwrap_or_else(|| lt.clone());
                emp_leaves.push(LeaveRow {
                    id: lr.try_get("id")?,
                    employee_id: detail_emp_id,
                    employee_code: emp_code.clone(),
                    full_name: emp_name.clone(),
                    department_name: emp_dept.clone(),
                    leave_type: lt,
                    leave_type_label: lt_label,
                    start_date: lr.try_get("s_date")?,
                    end_date: lr.try_get("e_date")?,
                    total_days: lr.try_get("total_days")?,
                    approval_status: lr.try_get("approval_status")?,
                    reason: lr.try_get("reason")?,
                    approved_by_name: lr.try_get("approved_by_name")?,
                    has_document: lr.try_get("has_doc")?,
                });
            }

            // 3) Disiplin (SP) milik karyawan (riwayat masa kerja)
            let d_disc_rows = db::query!(
                "SELECT dr.id, dr.letter_type, dr.letter_number,
                        TO_CHAR(dr.issued_date, 'YYYY-MM-DD') AS i_date,
                        TO_CHAR(dr.valid_until, 'YYYY-MM-DD') AS v_date,
                        dr.violation_category, dr.description, dr.status,
                        u.name AS issued_by_name,
                        (dr.document_path IS NOT NULL) AS has_doc
                 FROM disciplinary_records dr
                 LEFT JOIN users u ON u.id = dr.issued_by
                 WHERE dr.employee_id = {detail_emp_id}
                 ORDER BY dr.issued_date DESC, dr.id DESC"
            )
            .select()
            .await?;
            let mut emp_disc = Vec::with_capacity(d_disc_rows.len());
            for dr in d_disc_rows {
                let lt: String = dr.try_get("letter_type")?;
                let lt_label = DisciplinaryLetterType::from_db(&lt)
                    .map(|t| t.label().to_string())
                    .unwrap_or_else(|| lt.clone());
                emp_disc.push(DisciplinaryRow {
                    id: dr.try_get("id")?,
                    employee_id: detail_emp_id,
                    employee_code: emp_code.clone(),
                    full_name: emp_name.clone(),
                    department_name: emp_dept.clone(),
                    letter_type: lt,
                    letter_type_label: lt_label,
                    letter_number: dr.try_get("letter_number")?,
                    issued_date: dr.try_get("i_date")?,
                    valid_until: dr.try_get("v_date")?,
                    violation_category: dr.try_get("violation_category")?,
                    description: dr.try_get("description")?,
                    status: dr.try_get("status")?,
                    issued_by_name: dr.try_get("issued_by_name")?,
                    has_document: dr.try_get("has_doc")?,
                    emp_sp_summary: String::new(),
                });
            }

            // 4) Pelatihan & Sertifikasi milik karyawan (berlaku selamanya)
            let d_trn_rows = db::query!(
                "SELECT tr.id, tr.training_code, tr.training_name, tr.category,
                        tc.name AS custom_cat_name, tr.training_tier,
                        TO_CHAR(tr.scheduled_date, 'YYYY-MM-DD') AS sched_date,
                        TO_CHAR(tr.completed_date, 'YYYY-MM-DD') AS comp_date,
                        tr.is_mandatory, tr.completion_status,
                        CAST(tr.score AS text) AS score_text, tr.notes
                 FROM training_records tr
                 LEFT JOIN training_categories tc ON tc.code = tr.category
                 WHERE tr.employee_id = {detail_emp_id}
                 ORDER BY tr.scheduled_date DESC, tr.id DESC"
            )
            .select()
            .await?;
            let mut emp_trn = Vec::with_capacity(d_trn_rows.len());
            for tr in d_trn_rows {
                let category: String = tr.try_get("category")?;
                let custom_cat: Option<String> = tr.try_get("custom_cat_name")?;
                let category_label = custom_cat.unwrap_or_else(|| TrainingCategory::format_label(&category));
                let is_mandatory: bool = tr.try_get("is_mandatory")?;
                let tier_raw: Option<String> = tr.try_get("training_tier")?;
                let tier_enum = tier_raw
                    .as_deref()
                    .and_then(TrainingTier::from_db)
                    .unwrap_or(if is_mandatory {
                        TrainingTier::Mandatory
                    } else {
                        TrainingTier::Routine
                    });
                let completion_status: String = tr.try_get("completion_status")?;
                let completion_status_label = TrainingCompletionStatus::from_db(&completion_status)
                    .map(|s| s.label().to_string())
                    .unwrap_or_else(|| completion_status.clone());
                emp_trn.push(TrainingRow {
                    id: tr.try_get("id")?,
                    employee_id: detail_emp_id,
                    employee_code: emp_code.clone(),
                    full_name: emp_name.clone(),
                    department_name: emp_dept.clone(),
                    training_code: tr.try_get("training_code")?,
                    training_name: tr.try_get("training_name")?,
                    category,
                    category_label,
                    training_tier: tier_enum.as_str().to_string(),
                    training_tier_label: tier_enum.short_label().to_string(),
                    scheduled_date: tr.try_get("sched_date")?,
                    completed_date: tr.try_get("comp_date")?,
                    is_mandatory,
                    completion_status,
                    completion_status_label,
                    score: tr.try_get("score_text")?,
                    notes: tr.try_get("notes")?,
                });
            }

            detail_row = Some(ScoreRow {
                employee: EmployeeSummary {
                    id: row.try_get("id")?,
                    employee_code: emp_code,
                    full_name: emp_name,
                    department_name: emp_dept,
                    section_name: emp_sec,
                    position_name: row.try_get("position_name")?,
                    employment_status: row.try_get("employment_status")?,
                },
                evaluation: ev,
            });
            detail_logs = Some(EmployeeDetailLogs {
                attendance: emp_att,
                leaves: emp_leaves,
                disciplinary: emp_disc,
                training: emp_trn,
            });
        }
    }

    let training_categories = load_training_categories().await?;

    Ok(inertia::render(
        "Hrd/Index",
        props! {
            canManage => can_manage,
            filters => props! {
                month => selected_month,
                periodLabel => period_label,
                tab => active_tab,
                search => search,
                departmentId => dept_id,
                status => status_filter,
                page => page,
            },
            summary => HrdSummaryStats {
                total_employees,
                complete_count,
                pending_count,
                avg_hrd_score,
                pending_leave_count,
                active_sp_count,
            },
            departments => departments,
            trainingCategories => training_categories,
            scores => scores_page,
            attendance => attendance_page,
            leaves => leaves_page,
            disciplinary => disciplinary_page,
            training => training_page,
            detail => detail_row,
            detailLogs => detail_logs,
        },
    ))
}

pub async fn import_fingerprint(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: FingerprintImportInput = request.validate().await?;

    let bytes = form.csv_file.bytes().await?;
    let filename = form.csv_file.client_name();
    let pkey = form.progress_key.as_deref();

    if !fingerprint_import::is_raw_machine_csv(&bytes) {
        invalid!(
            csv_file => "Format CSV mesin fingerprint tidak dikenali. Gunakan export raw 3 kolom: YYYY-MM-DD HH:MM:SS,MASUK|PULANG,PIN."
        );
    }

    crate::scoring::engine::report_job_progress(
        pkey,
        30,
        0,
        0,
        Some(filename.to_string()),
        "running",
        "Memproses log mesin fingerprint & jadwal kerja karyawan...",
    );

    let report = fingerprint_import::import_from_bytes_confirmed(
        &bytes,
        filename,
        Some(user.id),
        Some(&request),
        form.confirm_overwrite,
    )
    .await?;

    crate::scoring::engine::report_job_progress(
        pkey,
        100,
        report.imported,
        report.imported,
        None,
        "done",
        format!(
            "Selesai: {} karyawan cocok, {} catatan absensi tersimpan.",
            report.matched_employees, report.imported
        ),
    );

    let toast = format!(
        "Impor mesin fingerprint selesai: {} karyawan cocok, {} catatan absensi harian tersimpan.",
        report.matched_employees, report.imported
    );
    inertia::flash("toast", toast)?;
    inertia::flash("fingerprintReport", &report)?;

    Ok(Redirect::back())
}

pub async fn preview_absence_excel(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: AbsenceExcelInput = request.validate().await?;

    let bytes = form.absence_excel_file.bytes().await?;
    let filename = form.absence_excel_file.client_name();
    let filter_month = sanitize_filter_month(form.filter_month.as_deref());
    let pkey = form.progress_key.as_deref();

    crate::scoring::engine::report_job_progress(
        pkey,
        35,
        0,
        0,
        Some(filename.to_string()),
        "running",
        "Memindai seluruh sheet tanggal & menganalisis pratinjau absensi...",
    );

    let report = absence_excel_import::preview_from_bytes(&bytes, filename, filter_month.as_deref()).await?;

    crate::scoring::engine::report_job_progress(
        pkey,
        100,
        report.matched_rows,
        report.matched_rows,
        None,
        "done",
        format!(
            "Pratinjau selesai: {} baris cocok dari {} sheet tanggal.",
            report.matched_rows, report.total_date_sheets_found
        ),
    );

    inertia::flash("absencePreview", &report)?;

    Ok(Redirect::back())
}

pub async fn import_absence_excel(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: AbsenceExcelInput = request.validate().await?;

    let bytes = form.absence_excel_file.bytes().await?;
    let filename = form.absence_excel_file.client_name();
    let filter_month = sanitize_filter_month(form.filter_month.as_deref());
    let pkey = form.progress_key.as_deref();

    crate::scoring::engine::report_job_progress(
        pkey,
        35,
        0,
        0,
        Some(filename.to_string()),
        "running",
        "Menyimpan rekonsiliasi cuti, sakit, & absensi harian ke database...",
    );

    let report = absence_excel_import::import_from_bytes_confirmed(
        &bytes,
        filename,
        filter_month.as_deref(),
        Some(user.id),
        Some(&request),
        form.confirm_overwrite,
    )
    .await?;

    crate::scoring::engine::report_job_progress(
        pkey,
        100,
        report.records_to_write,
        report.records_to_write,
        None,
        "done",
        format!(
            "Selesai: {} catatan rekonsiliasi absensi tersimpan.",
            report.records_to_write
        ),
    );

    let mut toast = format!(
        "Rekonsiliasi rekap absensi selesai: {} catatan tersimpan ({} dikoreksi dari Mangkir ke Sakit/Cuti",
        report.records_to_write, report.reconciled_from_absent
    );
    if report.retroactive_reclassifications_count > 0 {
        toast.push_str(&format!(
            ", termasuk {} hari Alpa diubah otomatis ke Sakit dari keterangan 2x/3x+",
            report.retroactive_reclassifications_count
        ));
    }
    toast.push_str(").");
    if report.conflicts_count > 0 {
        toast.push_str(&format!(
            " {} konflik fingerprint dipertahankan untuk dicek HRD.",
            report.conflicts_count
        ));
    }

    inertia::flash("toast", toast)?;
    inertia::flash("absenceImportReport", &report)?;

    Ok(Redirect::back())
}

pub async fn download_fingerprint_template(Authenticated(user): Authenticated<User>) -> laravel::Result<Response> {
    user.require_permission("hrd.view").await?;
    let csv = concat!(
        "2026-11-30 07:24:00,MASUK,12345\n",
        "2026-11-30 16:33:00,PULANG,12345\n",
        "2026-11-30 07:45:00,MASUK,10103\n",
        "2026-11-30 16:30:00,PULANG,10103\n"
    );

    Ok(Response::new(csv.as_bytes().to_vec())
        .with_header("content-type", "text/csv; charset=UTF-8")
        .with_header(
            "content-disposition",
            "attachment; filename=\"template_fingerprint_epms.csv\"",
        )
        .with_header("x-content-type-options", "nosniff")
        .with_header("cache-control", "no-store"))
}

pub async fn download_leave_document(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    let row = db::query!(
        "SELECT l.employee_id, l.document_path, TO_CHAR(l.start_date, 'YYYYMMDD') AS dt_compact,
                e.employee_code
         FROM leave_records l
         INNER JOIN employees e ON e.id = l.employee_id AND e.deleted_at IS NULL
         WHERE l.id = {id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let emp_id: i64 = row.try_get("employee_id")?;
    let allowed = user.can("hrd.view").await?
        || (user.employee_id == Some(emp_id) && user.can("employees.view-self").await?);
    if !allowed {
        return Err(laravel::abort(403));
    }

    let doc_path: Option<String> = row.try_get("document_path")?;
    let Some(path) = doc_path.filter(|s| !s.trim().is_empty()) else {
        return Err(laravel::abort(404));
    };

    let code: String = row.try_get("employee_code")?;
    let dt: String = row.try_get("dt_compact")?;
    let ext = std::path::Path::new(&path)
        .extension()
        .and_then(|s| s.to_str())
        .filter(|s| !s.is_empty())
        .unwrap_or("pdf");
    let filename = format!("cuti_{code}_{dt}.{ext}");
    storage_compat::download_private_response(&path, &filename).await
}

pub async fn download_disciplinary_document(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    let row = db::query!(
        "SELECT d.employee_id, d.document_path, d.letter_number
         FROM disciplinary_records d
         INNER JOIN employees e ON e.id = d.employee_id AND e.deleted_at IS NULL
         WHERE d.id = {id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let emp_id: i64 = row.try_get("employee_id")?;
    let allowed = user.can("hrd.view").await?
        || (user.employee_id == Some(emp_id) && user.can("employees.view-self").await?);
    if !allowed {
        return Err(laravel::abort(403));
    }

    let doc_path: Option<String> = row.try_get("document_path")?;
    let Some(path) = doc_path.filter(|s| !s.trim().is_empty()) else {
        return Err(laravel::abort(404));
    };

    let letter_no: String = row.try_get("letter_number")?;
    let safe_no: String = letter_no
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || matches!(c, '-' | '_') {
                c
            } else {
                '_'
            }
        })
        .collect();
    let ext = std::path::Path::new(&path)
        .extension()
        .and_then(|s| s.to_str())
        .filter(|s| !s.is_empty())
        .unwrap_or("pdf");
    let filename = format!("{safe_no}.{ext}");
    storage_compat::download_private_response(&path, &filename).await
}

pub async fn generate_schedules(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: GenerateSchedulesInput = request.validate().await?;

    let trimmed_month = form.month.trim();
    if trimmed_month.len() != 7
        || trimmed_month.as_bytes().get(4) != Some(&b'-')
        || NaiveDate::parse_from_str(&format!("{trimmed_month}-01"), "%Y-%m-%d").is_err()
    {
        invalid!(month => "Format bulan harus YYYY-MM yang valid (contoh: 2026-11).");
    }
    let (ym, start_date, end_date, _label) = resolve_month(Some(trimmed_month));
    let start_t = parse_hm_time(&form.scheduled_start, "scheduled_start")?;
    let end_t = parse_hm_time(&form.scheduled_end, "scheduled_end")?;
    if end_t <= start_t {
        invalid!(scheduled_end => "Jam pulang harus lebih akhir daripada jam masuk.");
    }
    let gross_minutes = (end_t - start_t).num_minutes();
    let net_minutes = (gross_minutes - i64::from(form.break_minutes)).max(60) as i16;
    let start_t_str = start_t.format("%H:%M:%S").to_string();
    let end_t_str = end_t.format("%H:%M:%S").to_string();
    let shift_code = form.shift_code.trim().to_ascii_uppercase();
    let break_minutes = form.break_minutes;
    let include_saturday = form.include_saturday;
    let dept_id = form.department_id;
    let actor_id = user.id;
    let confirm_overwrite = form.confirm_overwrite;

    let locked_ranges = governance::locked_date_ranges().await?;
    if let Some((_, _, code)) = locked_ranges
        .iter()
        .find(|(ls, le, _)| *ls <= end_date && *le >= start_date)
    {
        invalid!(
            month => format!("Periode penilaian {code} berstatus terkunci (LOCKED). Generate jadwal bulan {ym} diblokir.")
        );
    }

    let holidays = holiday::holiday_dates_in_range(start_date, end_date).await?;

    let emp_rows = db::query!(
        "SELECT e.id, TO_CHAR(e.join_date, 'YYYY-MM-DD') AS jd, COALESCE(d.code, '') AS dept_code
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))"
    )
    .select()
    .await?;

    let mut employees: Vec<(i64, Option<NaiveDate>, String)> = Vec::with_capacity(emp_rows.len());
    for row in emp_rows {
        let id: i64 = row.try_get("id")?;
        let jd: Option<String> = row.try_get("jd")?;
        let dept_code: String = row.try_get("dept_code")?;
        let join_date = jd
            .as_deref()
            .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok());
        employees.push((id, join_date, dept_code));
    }

    let emp_count = employees.len();
    let start_s = start_date.format("%Y-%m-%d").to_string();
    let end_s = end_date.format("%Y-%m-%d").to_string();
    let existing_schedules: i64 = db::query!(
        "SELECT COUNT(*) FROM attendance_schedules s
         INNER JOIN employees e ON e.id = s.employee_id
         WHERE s.work_date >= CAST({start_s} AS date)
           AND s.work_date <= CAST({end_s} AS date)
           AND e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if existing_schedules > 0 && !confirm_overwrite {
        invalid!(
            confirm_overwrite => format!(
                "Generate jadwal akan menimpa {existing_schedules} jadwal yang sudah ada pada periode {ym}. Konfirmasi timpaan diperlukan."
            )
        );
    }

    #[derive(Serialize)]
    struct BulkScheduleRow {
        employee_id: i64,
        work_date: String,
        shift_code: String,
        scheduled_start: String,
        scheduled_end: String,
        scheduled_minutes: i16,
        break_minutes: i16,
        is_working_day: bool,
        created_by: i64,
    }

    let mut bulk_rows: Vec<BulkScheduleRow> = Vec::with_capacity(employees.len() * 31);
    for (emp_id, join_date, dept_code) in employees {
        let is_security = dept_code.trim().eq_ignore_ascii_case(holiday::SECURITY_DEPT_CODE);
        let mut day = start_date;
        while day <= end_date {
            if join_date.is_some_and(|jd| day < jd) {
                day += Duration::days(1);
                continue;
            }
            let is_holiday = holidays.contains(&day);
            let is_off_day = !is_security
                && (is_holiday || is_weekend(day) && !(include_saturday && day.weekday() == chrono::Weekday::Sat));
            let is_working_day = !is_off_day;
            let is_friday_std =
                is_working_day && !is_security && is_friday(day) && break_minutes == 60 && end_t_str == "16:30:00";
            let day_end = if is_friday_std {
                "17:00:00".to_string()
            } else {
                end_t_str.clone()
            };
            let day_break = if is_working_day {
                if is_friday_std { 90_i16 } else { break_minutes }
            } else {
                0_i16
            };
            let day_net = if is_working_day { net_minutes } else { 0_i16 };
            let day_shift = if is_off_day {
                if is_holiday {
                    "OFF-HOLIDAY".to_string()
                } else {
                    "OFF-WEEKEND".to_string()
                }
            } else if is_friday_std {
                "SHIFT-JUMAT".to_string()
            } else {
                shift_code.clone()
            };

            bulk_rows.push(BulkScheduleRow {
                employee_id: emp_id,
                work_date: day.format("%Y-%m-%d").to_string(),
                shift_code: day_shift,
                scheduled_start: start_t_str.clone(),
                scheduled_end: day_end,
                scheduled_minutes: day_net,
                break_minutes: day_break,
                is_working_day,
                created_by: actor_id,
            });
            day += Duration::days(1);
        }
    }

    let written = bulk_rows.len();
    db::transaction(async move |tx| {
        for chunk in bulk_rows.chunks(1000) {
            let payload = serde_json::to_string(chunk)?;
            db::query!(
                tx,
                "INSERT INTO attendance_schedules
                    (employee_id, work_date, shift_code, scheduled_start, scheduled_end,
                     scheduled_minutes, break_minutes, is_working_day, source, created_by, created_at, updated_at)
                 SELECT
                    r.employee_id, r.work_date, r.shift_code, r.scheduled_start, r.scheduled_end,
                    r.scheduled_minutes, r.break_minutes, r.is_working_day, 'shift_generator', r.created_by, NOW(), NOW()
                 FROM jsonb_to_recordset(CAST({payload} AS jsonb)) AS r(
                    employee_id bigint,
                    work_date date,
                    shift_code varchar(30),
                    scheduled_start time,
                    scheduled_end time,
                    scheduled_minutes smallint,
                    break_minutes smallint,
                    is_working_day boolean,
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
                     updated_at = NOW()"
            )
            .insert()
            .await?;
        }
        Ok(())
    })
    .await?;

    let new_v = json!({
        "period": ym,
        "employees_count": emp_count,
        "rows_written": written,
    });
    audit::record(
        Some(user.id),
        "hrd_schedules_generated",
        r"App\Modules\Hrd\Models\AttendanceSchedule",
        None,
        None,
        Some(&new_v),
        Some(&format!("Generate jadwal kerja bulanan periode {ym}")),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Jadwal kerja periode {ym} berhasil dibuat ({written} baris jadwal untuk {emp_count} karyawan)."),
    )?;
    Ok(Redirect::back())
}

pub async fn store_attendance(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: StoreAttendanceInput = request.validate().await?;
    let att_date = parse_date_field(&form.attendance_date, "attendance_date")?;
    governance::assert_date_not_locked(att_date, "attendance_date").await?;

    let emp_id = form.employee_id;
    let emp_name: Option<String> =
        db::query!("SELECT full_name FROM employees WHERE id = {emp_id} AND deleted_at IS NULL LIMIT 1")
            .scalar()
            .await?;
    let Some(emp_name) = emp_name else {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    };

    let date_s = att_date.format("%Y-%m-%d").to_string();
    let existing_status: Option<String> = db::query!(
        "SELECT status FROM attendance_records
         WHERE employee_id = {emp_id} AND attendance_date = CAST({date_s} AS date) LIMIT 1"
    )
    .scalar()
    .await?;
    if let Some(prev) = existing_status
        && !form.confirm_overwrite
    {
        invalid!(
            confirm_overwrite => format!(
                "Absensi {emp_name} tanggal {date_s} sudah ada (status: {prev}). Konfirmasi timpaan diperlukan."
            )
        );
    }

    let explicit_status = match form.status.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        Some(s) => match AttendanceStatus::from_db(s) {
            Some(st) => Some(st),
            None => invalid!(status => "Status absensi tidak valid."),
        },
        None => None,
    };

    let notes = form
        .notes
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("Pencatatan terverifikasi oleh HRD")
        .to_string();

    let (status_out, rec_id) = upsert_single_attendance(
        emp_id,
        att_date,
        form.clock_in.as_deref(),
        form.clock_out.as_deref(),
        explicit_status,
        "manual_verified",
        &notes,
        user.id,
    )
    .await?;

    let new_v = json!({
        "employee_id": emp_id,
        "attendance_date": att_date.format("%Y-%m-%d").to_string(),
        "status": status_out.as_str(),
        "source": "manual_verified",
    });
    audit::record(
        Some(user.id),
        "hrd_attendance_recorded",
        r"App\Modules\Hrd\Models\AttendanceRecord",
        Some(rec_id),
        None,
        Some(&new_v),
        Some(&notes),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Data absensi {emp_name} berhasil dicatat dan direkonsiliasi."),
    )?;
    Ok(Redirect::back())
}

pub async fn store_leave(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: StoreLeaveInput = request.validate().await?;
    let start_date = parse_date_field(&form.start_date, "start_date")?;
    let end_date = parse_date_field(&form.end_date, "end_date")?;
    if end_date < start_date {
        invalid!(end_date => "Tanggal selesai cuti harus sama atau setelah tanggal mulai.");
    }
    let Some(leave_type) = LeaveType::from_db(&form.leave_type) else {
        invalid!(leave_type => "Jenis cuti / izin tidak valid.");
    };

    let emp_id = form.employee_id;
    let emp_row = db::query!(
        "SELECT e.full_name, TO_CHAR(e.join_date, 'YYYY-MM-DD') AS jd, COALESCE(d.code, '') AS dept_code
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.id = {emp_id} AND e.deleted_at IS NULL LIMIT 1"
    )
    .select_one()
    .await?;
    let Some(emp_row) = emp_row else {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    };
    let emp_name: String = emp_row.try_get("full_name")?;
    let join_date_s: Option<String> = emp_row.try_get("jd")?;
    let dept_code: String = emp_row.try_get("dept_code")?;
    if let Some(jd) = join_date_s
        .as_deref()
        .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok())
        && start_date < jd
    {
        invalid!(start_date => "Tanggal mulai cuti tidak boleh sebelum tanggal masuk karyawan.");
    }

    let locked_ranges = governance::locked_date_ranges().await?;
    if let Some((_, _, code)) = locked_ranges
        .iter()
        .find(|(ls, le, _)| *ls <= end_date && *le >= start_date)
    {
        invalid!(
            start_date => format!("Periode penilaian {code} berstatus terkunci (LOCKED). Pengajuan cuti pada rentang tanggal ini diblokir.")
        );
    }

    let start_s = start_date.format("%Y-%m-%d").to_string();
    let end_s = end_date.format("%Y-%m-%d").to_string();
    let overlap_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM leave_records
         WHERE employee_id = {emp_id}
           AND approval_status <> 'rejected'
           AND start_date <= CAST({end_s} AS date)
           AND end_date >= CAST({start_s} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if overlap_cnt > 0 {
        invalid!(start_date => "Sudah ada pengajuan cuti/izin aktif yang beririsan dengan rentang tanggal ini.");
    }

    let doc_path = match form.document {
        Some(file) => {
            let bytes = file.bytes().await?;
            let ext = std::path::Path::new(file.client_name())
                .extension()
                .and_then(|s| s.to_str())
                .filter(|s| !s.is_empty())
                .unwrap_or("pdf");
            let ts = chrono::Local::now().format("%Y%m%d%H%M%S%3f");
            let rel = format!("hrd/leaves/{emp_id}/leave_{ts}.{ext}");
            Some(storage_compat::put_private_bytes(&rel, bytes).await?)
        }
        None => None,
    };

    let span_calendar_days = (end_date - start_date).num_days() + 1;
    if !(1..=366).contains(&span_calendar_days) {
        invalid!(end_date => "Rentang tanggal cuti/izin maksimal 366 hari.");
    }

    let holidays = holiday::holiday_dates_in_range(start_date, end_date).await?;
    let is_security = dept_code.trim().eq_ignore_ascii_case(holiday::SECURITY_DEPT_CODE);
    let mut total_days: i16 = 0;
    let mut cur = start_date;
    while cur <= end_date {
        if is_security || !holiday::is_holiday_or_weekend(cur, &holidays) {
            total_days = total_days.saturating_add(1);
        }
        cur += Duration::days(1);
    }
    if total_days <= 0 {
        invalid!(start_date => "Rentang tanggal yang dipilih hanya berisi akhir pekan / hari libur (0 hari kerja).");
    }

    let lt_str = leave_type.as_str().to_string();
    let approval_status = if form.auto_approve { "approved" } else { "pending" }.to_string();
    let approved_by = if form.auto_approve { Some(user.id) } else { None };
    let approval_notes = if form.auto_approve {
        Some("Disetujui langsung oleh HRD".to_string())
    } else {
        None
    };
    let reason = form.reason.trim().to_string();
    let actor_id = user.id;

    let leave_id: i64 = db::query!(
        "INSERT INTO leave_records
            (employee_id, leave_type, start_date, end_date, total_days, approval_status,
             is_excused, document_path, reason, approved_by, approved_at, approval_notes,
             created_by, created_at, updated_at)
         VALUES
            ({emp_id}, {lt_str}, CAST({start_s} AS date), CAST({end_s} AS date), {total_days},
             {approval_status}, true, {doc_path}, {reason}, {approved_by},
             CASE WHEN {approval_status} = 'approved' THEN NOW() ELSE NULL END,
             {approval_notes}, {actor_id}, NOW(), NOW())
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("leave_record id");

    if form.auto_approve {
        sync_approved_leave_to_attendance(leave_id, emp_id, leave_type, start_date, end_date, user.id).await?;
    }

    let new_v = json!({
        "employee_id": emp_id,
        "leave_type": leave_type.as_str(),
        "start_date": start_s,
        "end_date": end_s,
        "total_days": total_days,
        "approval_status": approval_status,
    });
    audit::record(
        Some(user.id),
        "hrd_leave_created",
        r"App\Modules\Hrd\Models\LeaveRecord",
        Some(leave_id),
        None,
        Some(&new_v),
        Some(&reason),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Data cuti/izin {emp_name} berhasil dicatat tanpa mengurangi skor kehadiran."),
    )?;
    Ok(Redirect::back())
}

pub async fn decide_leave(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: DecideLeaveInput = request.validate().await?;
    let decision = match form.decision.trim() {
        d @ ("approved" | "rejected") => d.to_string(),
        _ => invalid!(decision => "Keputusan cuti harus approved atau rejected."),
    };

    let row = db::query!(
        "SELECT l.employee_id, l.leave_type,
                TO_CHAR(l.start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(l.end_date, 'YYYY-MM-DD') AS e_date,
                l.approval_status, e.full_name
         FROM leave_records l
         INNER JOIN employees e ON e.id = l.employee_id
         WHERE l.id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let emp_id: i64 = row.try_get("employee_id")?;
    let emp_name: String = row.try_get("full_name")?;
    let lt_str: String = row.try_get("leave_type")?;
    let s_str: String = row.try_get("s_date")?;
    let e_str: String = row.try_get("e_date")?;
    let old_status: String = row.try_get("approval_status")?;

    if let (Ok(sd), Ok(ed)) = (
        NaiveDate::parse_from_str(&s_str, "%Y-%m-%d"),
        NaiveDate::parse_from_str(&e_str, "%Y-%m-%d"),
    ) {
        let locked_ranges = governance::locked_date_ranges().await?;
        if let Some((_, _, code)) = locked_ranges.iter().find(|(ls, le, _)| *ls <= ed && *le >= sd) {
            invalid!(
                decision => format!("Periode penilaian {code} berstatus terkunci (LOCKED). Keputusan cuti pada rentang tanggal ini diblokir.")
            );
        }
    }

    let notes = form
        .notes
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or(if decision == "approved" {
            "Disetujui oleh HRD — disinkronkan ke absensi tanpa penalti."
        } else {
            "Pengajuan cuti ditolak oleh HRD."
        })
        .to_string();
    let actor_id = user.id;

    db::query!(
        "UPDATE leave_records
         SET approval_status = {decision}, approved_by = {actor_id}, approved_at = NOW(),
             approval_notes = {notes}, updated_at = NOW()
         WHERE id = {id}"
    )
    .update()
    .await?;

    if decision == "approved"
        && let (Some(lt), Ok(sd), Ok(ed)) = (
            LeaveType::from_db(&lt_str),
            NaiveDate::parse_from_str(&s_str, "%Y-%m-%d"),
            NaiveDate::parse_from_str(&e_str, "%Y-%m-%d"),
        )
    {
        sync_approved_leave_to_attendance(id, emp_id, lt, sd, ed, user.id).await?;
    }

    let old_v = json!({ "approval_status": old_status });
    let new_v = json!({ "approval_status": decision, "approval_notes": notes });
    audit::record(
        Some(user.id),
        "hrd_leave_decided",
        r"App\Modules\Hrd\Models\LeaveRecord",
        Some(id),
        Some(&old_v),
        Some(&new_v),
        Some(&notes),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        if decision == "approved" {
            format!("Cuti {emp_name} disetujui dan disinkronkan ke absensi.")
        } else {
            format!("Pengajuan cuti {emp_name} ditolak.")
        },
    )?;
    Ok(Redirect::back())
}

pub async fn store_disciplinary(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: StoreDisciplinaryInput = request.validate().await?;
    let Some(letter_type) = DisciplinaryLetterType::from_db(&form.letter_type) else {
        invalid!(letter_type => "Jenis surat disiplin tidak valid.");
    };
    let issued_date = parse_date_field(&form.issued_date, "issued_date")?;
    governance::assert_date_not_locked(issued_date, "issued_date").await?;
    let valid_until = match form.valid_until.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        Some(s) => {
            let vu = parse_date_field(s, "valid_until")?;
            if vu < issued_date {
                invalid!(valid_until => "Tanggal berakhir masa berlaku SP harus sama atau setelah tanggal terbit.");
            }
            Some(vu)
        }
        None => None,
    };

    let emp_id = form.employee_id;
    let emp_exists: i64 = db::query!("SELECT COUNT(*) FROM employees WHERE id = {emp_id} AND deleted_at IS NULL")
        .scalar()
        .await?
        .unwrap_or(0);
    if emp_exists == 0 {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    }

    let letter_number = form.letter_number.trim().to_ascii_uppercase();
    let dup: i64 = db::query!("SELECT COUNT(*) FROM disciplinary_records WHERE letter_number = {letter_number}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(letter_number => "Nomor surat tersebut sudah terdaftar.");
    }

    let doc_path = match form.document {
        Some(file) => {
            let bytes = file.bytes().await?;
            let ext = std::path::Path::new(file.client_name())
                .extension()
                .and_then(|s| s.to_str())
                .filter(|s| !s.is_empty())
                .unwrap_or("pdf");
            let ts = chrono::Local::now().format("%Y%m%d%H%M%S%3f");
            let rel = format!("hrd/disciplinary/{emp_id}/sp_{ts}.{ext}");
            Some(storage_compat::put_private_bytes(&rel, bytes).await?)
        }
        None => None,
    };

    let lt_str = form.letter_type.trim().to_string();
    let issued_s = issued_date.format("%Y-%m-%d").to_string();
    let valid_s = valid_until.map(|d| d.format("%Y-%m-%d").to_string());
    let category = form.violation_category.trim().to_string();
    let description = form.description.trim().to_string();
    let actor_id = user.id;

    let rec_id: i64 = db::query!(
        "INSERT INTO disciplinary_records
            (employee_id, letter_type, letter_number, issued_date, valid_until,
             violation_category, description, document_path, status, issued_by, created_by,
             created_at, updated_at)
         VALUES
            ({emp_id}, {lt_str}, {letter_number}, CAST({issued_s} AS date), CAST({valid_s} AS date),
             {category}, {description}, {doc_path}, 'active', {actor_id}, {actor_id}, NOW(), NOW())
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("disciplinary_record id");

    let new_v = json!({
        "employee_id": emp_id,
        "letter_type": letter_type.label(),
        "letter_number": letter_number,
        "issued_date": issued_s,
        "valid_until": valid_s,
        "status": "active",
    });
    audit::record(
        Some(user.id),
        "hrd_disciplinary_issued",
        r"App\Modules\Hrd\Models\DisciplinaryRecord",
        Some(rec_id),
        None,
        Some(&new_v),
        Some(&description),
        Some(&letter_number),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Catatan disiplin resmi {letter_number} berhasil diterbitkan."),
    )?;
    Ok(Redirect::back())
}

pub async fn revoke_disciplinary(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: RevokeDisciplinaryInput = request.validate().await?;

    let row = db::query!(
        "SELECT letter_number, status, TO_CHAR(issued_date, 'YYYY-MM-DD') AS d FROM disciplinary_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let letter_number: String = row.try_get("letter_number")?;
    let old_status: String = row.try_get("status")?;
    let issued_d: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&issued_d, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "reason").await?;
    }
    let reason = form.reason.trim().to_string();

    db::query!(
        "UPDATE disciplinary_records
         SET status = 'revoked', revocation_reason = {reason}, updated_at = NOW()
         WHERE id = {id}"
    )
    .update()
    .await?;

    let old_v = json!({ "status": old_status });
    let new_v = json!({ "status": "revoked", "revocation_reason": reason });
    audit::record(
        Some(user.id),
        "hrd_disciplinary_revoked",
        r"App\Modules\Hrd\Models\DisciplinaryRecord",
        Some(id),
        Some(&old_v),
        Some(&new_v),
        Some(&reason),
        Some(&letter_number),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Surat {letter_number} telah dicabut (tidak lagi memotong skor)."),
    )?;
    Ok(Redirect::back())
}

pub async fn store_training(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: StoreTrainingInput = request.validate().await?;

    let (cat_str, _cat_label) =
        resolve_or_save_training_category(&form.category, form.custom_category.as_deref(), user.id).await?;
    let Some(tier) = TrainingTier::from_db(&form.training_tier) else {
        invalid!(training_tier => "Tingkat pelatihan harus certification, mandatory, atau routine.");
    };
    let Some(status) = TrainingCompletionStatus::from_db(&form.completion_status) else {
        invalid!(completion_status => "Status penyelesaian pelatihan tidak valid.");
    };
    let sched_date = parse_date_field(&form.scheduled_date, "scheduled_date")?;
    governance::assert_date_not_locked(sched_date, "scheduled_date").await?;
    let comp_date = match form.completed_date.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        Some(s) => {
            let cd = parse_date_field(s, "completed_date")?;
            governance::assert_date_not_locked(cd, "completed_date").await?;
            Some(cd)
        }
        None if status == TrainingCompletionStatus::Completed => Some(chrono::Local::now().date_naive()),
        None => None,
    };

    let score_str: Option<String> = match form.score.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        Some(raw) => {
            let parsed = raw.parse::<f64>().map_err(|_| ()).ok();
            let Some(v) = parsed.filter(|v| v.is_finite() && (0.0..=100.0).contains(v)) else {
                invalid!(score => "Nilai uji / post-test harus angka antara 0 sampai 100.");
            };
            Some(format!("{v:.2}"))
        }
        None => None,
    };

    let emp_id = form.employee_id;
    let emp_name: Option<String> =
        db::query!("SELECT full_name FROM employees WHERE id = {emp_id} AND deleted_at IS NULL LIMIT 1")
            .scalar()
            .await?;
    let Some(emp_name) = emp_name else {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    };

    let code = form.training_code.trim().to_ascii_uppercase();
    let name = form.training_name.trim().to_string();
    let tier_str = tier.as_str().to_string();
    let status_str = status.as_str().to_string();
    let is_mandatory = form.is_mandatory.unwrap_or_else(|| tier.default_is_mandatory());
    let sched_s = sched_date.format("%Y-%m-%d").to_string();
    let comp_s = comp_date.map(|d| d.format("%Y-%m-%d").to_string());
    let notes = form
        .notes
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(ToString::to_string);
    let actor_id = user.id;

    let (trn_id, action) = if let Some(existing_id) = form.id.filter(|&id| id > 0) {
        let existing_trn = db::query!(
            "SELECT employee_id, TO_CHAR(scheduled_date, 'YYYY-MM-DD') AS sd FROM training_records WHERE id = {existing_id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
        let old_sd: String = existing_trn.try_get("sd")?;
        if let Ok(dt) = NaiveDate::parse_from_str(&old_sd, "%Y-%m-%d") {
            governance::assert_date_not_locked(dt, "scheduled_date").await?;
        }
        db::query!(
            "UPDATE training_records
             SET employee_id = {emp_id}, training_code = {code}, training_name = {name}, category = {cat_str},
                 training_tier = {tier_str}, scheduled_date = CAST({sched_s} AS date),
                 completed_date = CAST({comp_s} AS date), is_mandatory = {is_mandatory},
                 completion_status = {status_str}, score = CAST({score_str} AS numeric(6,2)),
                 notes = {notes}, recorded_by = {actor_id}, updated_at = NOW()
             WHERE id = {existing_id}"
        )
        .update()
        .await?;
        (existing_id, "hrd_training_updated")
    } else {
        let id: i64 = db::query!(
            "INSERT INTO training_records
                (employee_id, training_code, training_name, category, training_tier,
                 scheduled_date, completed_date, is_mandatory, completion_status,
                 score, notes, recorded_by, created_at, updated_at)
             VALUES
                ({emp_id}, {code}, {name}, {cat_str}, {tier_str},
                 CAST({sched_s} AS date), CAST({comp_s} AS date), {is_mandatory}, {status_str},
                 CAST({score_str} AS numeric(6,2)), {notes}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .scalar()
        .await?
        .expect("training_record id");
        (id, "hrd_training_recorded")
    };

    let new_v = json!({
        "employee_id": emp_id,
        "training_code": code,
        "training_name": name,
        "training_tier": tier_str,
        "completion_status": status_str,
        "score": score_str,
    });
    audit::record(
        Some(user.id),
        action,
        r"App\Modules\Hrd\Models\TrainingRecord",
        Some(trn_id),
        None,
        Some(&new_v),
        Some(notes.as_deref().unwrap_or("Pencatatan pelatihan karyawan")),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!(
            "Catatan pelatihan {emp_name} ({}) berhasil disimpan.",
            tier.short_label()
        ),
    )?;
    Ok(Redirect::back())
}

#[allow(clippy::too_many_arguments)]
async fn upsert_single_attendance(
    emp_id: i64,
    att_date: NaiveDate,
    raw_in: Option<&str>,
    raw_out: Option<&str>,
    explicit_status: Option<AttendanceStatus>,
    source: &str,
    notes: &str,
    actor_id: i64,
) -> laravel::Result<(AttendanceStatus, i64)> {
    let date_s = att_date.format("%Y-%m-%d").to_string();

    let existing = db::query!(
        "SELECT id, is_locked FROM attendance_records
         WHERE employee_id = {emp_id} AND attendance_date = CAST({date_s} AS date)
         LIMIT 1"
    )
    .select_one()
    .await?;
    if let Some(ref ex) = existing
        && ex.try_get::<bool>("is_locked")?
    {
        invalid!(attendance_date => "Absensi tanggal ini sudah terkunci. Ajukan melalui Correction Request.");
    }

    let sched = db::query!(
        "SELECT TO_CHAR(scheduled_start, 'HH24:MI:SS') AS ss,
                TO_CHAR(scheduled_end, 'HH24:MI:SS') AS se,
                scheduled_minutes, break_minutes
         FROM attendance_schedules
         WHERE employee_id = {emp_id} AND work_date = CAST({date_s} AS date)
         LIMIT 1"
    )
    .select_one()
    .await?;

    let mut clock_in_t = raw_in
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(|s| parse_hm_time(s, "clock_in"))
        .transpose()?;
    let mut clock_out_t = raw_out
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(|s| parse_hm_time(s, "clock_out"))
        .transpose()?;

    let mut late_minutes: i16 = 0;
    let early_leave_minutes: i16 = 0;
    let mut actual_work_minutes: i16 = 0;

    let final_status = if let Some(
        st @ (AttendanceStatus::ExcusedLeave
        | AttendanceStatus::SickVerified
        | AttendanceStatus::UnexcusedAbsent
        | AttendanceStatus::Holiday),
    ) = explicit_status
    {
        clock_in_t = None;
        clock_out_t = None;
        st
    } else {
        let (sched_start, sched_end, sched_net_mins, break_min) = if let Some(srow) = sched {
            let ss: String = srow.try_get("ss")?;
            let se: String = srow.try_get("se")?;
            let sm: i16 = srow.try_get("scheduled_minutes")?;
            let bm: i16 = srow.try_get("break_minutes")?;
            (
                NaiveTime::parse_from_str(&ss, "%H:%M:%S")
                    .unwrap_or_else(|_| NaiveTime::from_hms_opt(7, 30, 0).expect("valid")),
                NaiveTime::parse_from_str(&se, "%H:%M:%S")
                    .unwrap_or_else(|_| NaiveTime::from_hms_opt(16, 30, 0).expect("valid")),
                if sm > 0 { sm } else { crate::hrd::REGULAR_NET_MINUTES },
                i64::from(bm),
            )
        } else if is_friday(att_date) {
            (
                NaiveTime::from_hms_opt(7, 30, 0).expect("valid"),
                NaiveTime::from_hms_opt(17, 0, 0).expect("valid"),
                crate::hrd::REGULAR_NET_MINUTES,
                i64::from(crate::hrd::FRIDAY_BREAK_MINUTES),
            )
        } else {
            (
                NaiveTime::from_hms_opt(7, 30, 0).expect("valid"),
                NaiveTime::from_hms_opt(16, 30, 0).expect("valid"),
                crate::hrd::REGULAR_NET_MINUTES,
                i64::from(crate::hrd::REGULAR_BREAK_MINUTES),
            )
        };

        let is_overnight = sched_end <= sched_start;
        let sched_start_dt = att_date.and_time(sched_start);
        let cin_dt = clock_in_t.map(|cin| {
            if is_overnight && cin < sched_end {
                (att_date + Duration::days(1)).and_time(cin)
            } else {
                att_date.and_time(cin)
            }
        });
        let cout_dt = clock_out_t.map(|cout| {
            if is_overnight && cout <= sched_start {
                (att_date + Duration::days(1)).and_time(cout)
            } else {
                att_date.and_time(cout)
            }
        });

        if let (Some(c_in), Some(c_out)) = (cin_dt, cout_dt)
            && c_out <= c_in
        {
            invalid!(clock_out => "Jam pulang harus lebih akhir daripada jam masuk.");
        }

        if let Some(c_in) = cin_dt {
            let diff = (c_in - sched_start_dt).num_minutes();
            if diff > GRACE_MINUTES {
                late_minutes = diff.min(1440) as i16;
            }
        }
        // Policy: early-leave penalty removed — only late check-in is penalized.
        if let (Some(c_in), Some(c_out)) = (cin_dt, cout_dt) {
            let gross = (c_out - c_in).num_minutes().max(0);
            actual_work_minutes = (if gross > 240 { (gross - break_min).max(0) } else { gross }).min(1440) as i16;
        } else {
            actual_work_minutes = (sched_net_mins - late_minutes).max(0);
        }

        if let Some(st) = explicit_status {
            st
        } else if late_minutes > 0 {
            AttendanceStatus::Late
        } else {
            AttendanceStatus::Present
        }
    };

    let cin_str = clock_in_t.map(|t| t.format("%H:%M:%S").to_string());
    let cout_str = clock_out_t.map(|t| t.format("%H:%M:%S").to_string());
    let st_str = final_status.as_str().to_string();
    let src_str = source.to_string();
    let notes_str = notes.to_string();

    let rec_id: Option<i64> = db::query!(
        "INSERT INTO attendance_records
            (employee_id, attendance_date, clock_in, clock_out, late_minutes, early_leave_minutes,
             actual_work_minutes, status, source, is_locked, notes, recorded_by, created_at, updated_at)
         VALUES
            ({emp_id}, CAST({date_s} AS date), CAST({cin_str} AS time), CAST({cout_str} AS time),
             {late_minutes}, {early_leave_minutes}, {actual_work_minutes}, {st_str}, {src_str},
             false, {notes_str}, {actor_id}, NOW(), NOW())
         ON CONFLICT (employee_id, attendance_date) DO UPDATE SET
             clock_in = EXCLUDED.clock_in,
             clock_out = EXCLUDED.clock_out,
             late_minutes = EXCLUDED.late_minutes,
             early_leave_minutes = EXCLUDED.early_leave_minutes,
             actual_work_minutes = EXCLUDED.actual_work_minutes,
             status = EXCLUDED.status,
             source = EXCLUDED.source,
             notes = EXCLUDED.notes,
             recorded_by = EXCLUDED.recorded_by,
             updated_at = NOW()
         WHERE attendance_records.is_locked = false
         RETURNING id"
    )
    .scalar()
    .await?;

    let Some(rec_id) = rec_id else {
        invalid!(attendance_date => "Catatan absensi pada tanggal tersebut sudah terkunci (LOCKED).");
    };

    Ok((final_status, rec_id))
}

async fn sync_approved_leave_to_attendance(
    leave_id: i64,
    emp_id: i64,
    leave_type: LeaveType,
    start_date: NaiveDate,
    end_date: NaiveDate,
    actor_id: i64,
) -> laravel::Result<()> {
    let target_status = if leave_type == LeaveType::SickDoctor {
        AttendanceStatus::SickVerified
    } else {
        AttendanceStatus::ExcusedLeave
    };
    let note = format!("Sinkronisasi otomatis dari {} (#{leave_id})", leave_type.label());
    let dept_code: String = db::query!(
        "SELECT COALESCE(d.code, '')
         FROM employees e LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.id = {emp_id} LIMIT 1"
    )
    .scalar()
    .await?
    .unwrap_or_default();
    let is_security = dept_code.trim().eq_ignore_ascii_case(holiday::SECURITY_DEPT_CODE);
    let holidays = holiday::holiday_dates_in_range(start_date, end_date).await?;
    let mut day = start_date;
    while day <= end_date {
        let day_s = day.format("%Y-%m-%d").to_string();
        let off_day = !is_security && holiday::is_holiday_or_weekend(day, &holidays);
        let sched_working: Option<bool> = db::query!(
            "SELECT is_working_day FROM attendance_schedules
             WHERE employee_id = {emp_id} AND work_date = CAST({day_s} AS date) LIMIT 1"
        )
        .scalar()
        .await?;
        let skip = if is_security {
            matches!(sched_working, Some(false))
        } else {
            off_day || matches!(sched_working, Some(false))
        };
        if !skip {
            let existing = db::query!(
                "SELECT status, is_locked FROM attendance_records
                 WHERE employee_id = {emp_id} AND attendance_date = CAST({day_s} AS date) LIMIT 1"
            )
            .select_one()
            .await?;
            let skip_existing = match existing {
                Some(row) => {
                    let is_locked: bool = row.try_get("is_locked")?;
                    let status_str: String = row.try_get("status")?;
                    is_locked
                        || matches!(
                            AttendanceStatus::from_db(&status_str),
                            Some(AttendanceStatus::Present | AttendanceStatus::Late | AttendanceStatus::Holiday)
                        )
                }
                None => false,
            };
            if !skip_existing {
                let _ = upsert_single_attendance(
                    emp_id,
                    day,
                    None,
                    None,
                    Some(target_status),
                    "leave_sync",
                    &note,
                    actor_id,
                )
                .await?;
            }
        }
        day += Duration::days(1);
    }
    Ok(())
}

fn parse_date_field(raw: &str, field: &str) -> laravel::Result<NaiveDate> {
    if let Ok(d) = NaiveDate::parse_from_str(raw.trim(), "%Y-%m-%d") {
        return Ok(d);
    }
    match field {
        "attendance_date" => invalid!(attendance_date => "Format tanggal harus YYYY-MM-DD."),
        "start_date" => invalid!(start_date => "Format tanggal harus YYYY-MM-DD."),
        "end_date" => invalid!(end_date => "Format tanggal harus YYYY-MM-DD."),
        "issued_date" => invalid!(issued_date => "Format tanggal harus YYYY-MM-DD."),
        "valid_until" => invalid!(valid_until => "Format tanggal harus YYYY-MM-DD."),
        "scheduled_date" => invalid!(scheduled_date => "Format tanggal harus YYYY-MM-DD."),
        "completed_date" => invalid!(completed_date => "Format tanggal harus YYYY-MM-DD."),
        _ => invalid!(date => "Format tanggal harus YYYY-MM-DD."),
    }
}

fn parse_hm_time(raw: &str, field: &str) -> laravel::Result<NaiveTime> {
    let t = raw.trim();
    if let Ok(nt) = NaiveTime::parse_from_str(t, "%H:%M") {
        return Ok(nt);
    }
    if let Ok(nt) = NaiveTime::parse_from_str(t, "%H:%M:%S") {
        return Ok(nt);
    }
    match field {
        "scheduled_start" => invalid!(scheduled_start => "Format jam harus HH:MM."),
        "scheduled_end" => invalid!(scheduled_end => "Format jam harus HH:MM."),
        "clock_in" => invalid!(clock_in => "Format jam harus HH:MM."),
        "clock_out" => invalid!(clock_out => "Format jam harus HH:MM."),
        _ => invalid!(time => "Format jam harus HH:MM."),
    }
}

fn sanitize_filter_month(raw: Option<&str>) -> Option<String> {
    let s = raw?.trim();
    if s.len() == 7 && NaiveDate::parse_from_str(&format!("{s}-01"), "%Y-%m-%d").is_ok() {
        Some(s.to_string())
    } else {
        None
    }
}

fn resolve_month(raw: Option<&str>) -> (String, NaiveDate, NaiveDate, String) {
    let default_ym = "2026-11";
    let candidate = raw.map(str::trim).filter(|s| s.len() == 7).unwrap_or(default_ym);
    let start = NaiveDate::parse_from_str(&format!("{candidate}-01"), "%Y-%m-%d")
        .unwrap_or_else(|_| NaiveDate::from_ymd_opt(2026, 11, 1).expect("valid date"));
    let (next_year, next_month) = if start.month() == 12 {
        (start.year() + 1, 1)
    } else {
        (start.year(), start.month() + 1)
    };
    let end = NaiveDate::from_ymd_opt(next_year, next_month, 1)
        .expect("valid next month")
        .pred_opt()
        .expect("valid end of month");
    let month_name = match start.month() {
        1 => "Januari",
        2 => "Februari",
        3 => "Maret",
        4 => "April",
        5 => "Mei",
        6 => "Juni",
        7 => "Juli",
        8 => "Agustus",
        9 => "September",
        10 => "Oktober",
        11 => "November",
        12 => "Desember",
        _ => "",
    };
    let ym = format!("{:04}-{:02}", start.year(), start.month());
    let label = format!("{month_name} {}", start.year());
    (ym, start, end, label)
}

async fn load_training_categories() -> laravel::Result<Vec<TrainingCategoryOption>> {
    let rows = db::query!("SELECT code, name FROM training_categories ORDER BY id ASC")
        .select()
        .await?;
    let mut out = Vec::with_capacity(rows.len());
    for r in rows {
        out.push(TrainingCategoryOption {
            value: r.try_get("code")?,
            label: r.try_get("name")?,
        });
    }
    if out.is_empty() {
        for c in [
            TrainingCategory::Hrd,
            TrainingCategory::Sop,
            TrainingCategory::Hse,
            TrainingCategory::Technical,
            TrainingCategory::FiveS,
        ] {
            out.push(TrainingCategoryOption {
                value: c.as_str().to_string(),
                label: c.label().to_string(),
            });
        }
    }
    Ok(out)
}

async fn resolve_or_save_training_category(
    raw_category: &str,
    custom_category: Option<&str>,
    actor_id: i64,
) -> laravel::Result<(String, String)> {
    let typed = custom_category.map(str::trim).filter(|s| !s.is_empty());
    let source = if raw_category.trim() == "__custom__" {
        match typed {
            Some(v) => v,
            None => invalid!(custom_category => "Nama kategori pelatihan baru wajib diisi."),
        }
    } else {
        typed.unwrap_or(raw_category.trim())
    };

    if source.is_empty() {
        invalid!(category => "Kategori pelatihan wajib dipilih atau diketik.");
    }

    let code = TrainingCategory::normalize_code(source);
    if code.is_empty() {
        invalid!(category => "Kategori pelatihan harus mengandung huruf atau angka.");
    }
    let label = if let Some(builtin) = TrainingCategory::from_db(&code) {
        builtin.label().to_string()
    } else if typed.is_some() || raw_category.trim() != code {
        source.chars().take(120).collect()
    } else {
        TrainingCategory::format_label(&code)
    };

    db::query!(
        "INSERT INTO training_categories (code, name, created_by, created_at, updated_at)
         VALUES ({code}, {label}, {actor_id}, NOW(), NOW())
         ON CONFLICT (code) DO UPDATE SET name = EXCLUDED.name, updated_at = NOW()"
    )
    .insert()
    .await?;

    Ok((code, label))
}

pub async fn delete_attendance(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let row = db::query!(
        "SELECT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS d, status, is_locked
         FROM attendance_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let is_locked: bool = row.try_get("is_locked")?;
    if is_locked {
        invalid!(attendance_date => "Catatan absensi ini sudah terkunci (LOCKED) dan tidak dapat dihapus.");
    }
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "attendance_date").await?;
    }
    let old_v = json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "attendance_date": d_str,
        "status": row.try_get::<String>("status")?,
    });
    db::query!("DELETE FROM attendance_records WHERE id = {id}")
        .delete()
        .await?;
    audit::record(
        Some(user.id),
        "hrd_attendance_deleted",
        r"App\Modules\Hrd\Models\AttendanceRecord",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan log absensi HRD"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Catatan absensi berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_leave(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let row = db::query!(
        "SELECT employee_id, leave_type, TO_CHAR(start_date, 'YYYY-MM-DD') AS sd, TO_CHAR(end_date, 'YYYY-MM-DD') AS ed
         FROM leave_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let sd_str: String = row.try_get("sd")?;
    let ed_str: String = row.try_get("ed")?;
    if let (Ok(sd), Ok(ed)) = (
        NaiveDate::parse_from_str(&sd_str, "%Y-%m-%d"),
        NaiveDate::parse_from_str(&ed_str, "%Y-%m-%d"),
    ) {
        let locked_ranges = governance::locked_date_ranges().await?;
        if let Some((_, _, code)) = locked_ranges
            .iter()
            .find(|(ls, le, _)| *ls <= ed && *le >= sd)
        {
            invalid!(
                date => format!("Periode penilaian {code} berstatus terkunci (LOCKED). Data cuti pada rentang tanggal ini tidak dapat dihapus.")
            );
        }
    }
    let emp_id: i64 = row.try_get("employee_id")?;
    let old_v = json!({
        "employee_id": emp_id,
        "leave_type": row.try_get::<String>("leave_type")?,
        "start_date": sd_str,
        "end_date": ed_str,
    });
    let sync_note_like = format!("%(#{id})%");
    db::transaction(async move |tx| {
        db::query!(tx, "DELETE FROM leave_records WHERE id = {id}")
            .delete()
            .await?;
        db::query!(
            tx,
            "DELETE FROM attendance_records
             WHERE employee_id = {emp_id}
               AND attendance_date >= CAST({sd_str} AS date)
               AND attendance_date <= CAST({ed_str} AS date)
               AND source = 'leave_sync'
               AND is_locked = false
               AND notes LIKE {sync_note_like}"
        )
        .delete()
        .await?;
        Ok(())
    })
    .await?;
    audit::record(
        Some(user.id),
        "hrd_leave_deleted",
        r"App\Modules\Hrd\Models\LeaveRequest",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data izin/cuti/sakit HRD"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data izin/cuti/sakit berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_disciplinary(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let row = db::query!(
        "SELECT employee_id, letter_type, letter_number, TO_CHAR(issued_date, 'YYYY-MM-DD') AS d
         FROM disciplinary_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "issued_date").await?;
    }
    let old_v = json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "letter_type": row.try_get::<String>("letter_type")?,
        "letter_number": row.try_get::<String>("letter_number")?,
        "issued_date": d_str,
    });
    db::query!("DELETE FROM disciplinary_records WHERE id = {id}")
        .delete()
        .await?;
    audit::record(
        Some(user.id),
        "hrd_disciplinary_deleted",
        r"App\Modules\Hrd\Models\DisciplinaryRecord",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data surat peringatan (SP)"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data Surat Peringatan (SP) berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_training(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let row = db::query!(
        "SELECT employee_id, training_code, training_name, TO_CHAR(scheduled_date, 'YYYY-MM-DD') AS d
         FROM training_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "scheduled_date").await?;
    }
    let old_v = json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "training_code": row.try_get::<String>("training_code")?,
        "training_name": row.try_get::<String>("training_name")?,
        "scheduled_date": d_str,
    });
    db::query!("DELETE FROM training_records WHERE id = {id}")
        .delete()
        .await?;
    audit::record(
        Some(user.id),
        "hrd_training_deleted",
        r"App\Modules\Hrd\Models\EmployeeTraining",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data pelatihan/sertifikasi karyawan"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data pelatihan/sertifikasi berhasil dihapus.")?;
    Ok(Redirect::back())
}
