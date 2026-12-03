use chrono::{Datelike, NaiveDate};
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::{Response, UploadedFile};
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;

use crate::employee::can_view_employee;
use crate::hrd::scoring::{self, HrdEvaluation, format_e2, parse_e2};
use crate::hrd::{AttendanceStatus, DisciplinaryLetterType, LeaveType, absence_excel_import, fingerprint_import};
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
}

#[laravel::input]
#[validate(authenticated)]
pub struct AbsenceExcelInput {
    #[validate(required, extensions("xlsx", "xls"), max_kilobytes(15360))]
    absence_excel_file: UploadedFile,
    filter_month: Option<String>,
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
    scheduled_date: String,
    completed_date: Option<String>,
    is_mandatory: bool,
    completion_status: String,
    score: Option<String>,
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

    // Active departments for filter dropdown
    let dept_rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY name ASC")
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
         WHERE status = 'active'
           AND issued_date <= CAST({end_str} AS date)
           AND (valid_until IS NULL OR valid_until >= CAST({start_str} AS date))"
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
                        u.name AS approved_by_name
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
                        u.name AS issued_by_name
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

            let mut rows = Vec::with_capacity(d_rows.len());
            for row in d_rows {
                let letter_type: String = row.try_get("letter_type")?;
                let letter_type_label = DisciplinaryLetterType::from_db(&letter_type)
                    .map(|t| t.label().to_string())
                    .unwrap_or_else(|| letter_type.clone());
                rows.push(DisciplinaryRow {
                    id: row.try_get("id")?,
                    employee_id: row.try_get("employee_id")?,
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
                        TO_CHAR(tr.scheduled_date, 'YYYY-MM-DD') AS sched_date,
                        TO_CHAR(tr.completed_date, 'YYYY-MM-DD') AS comp_date,
                        tr.is_mandatory, tr.completion_status,
                        CAST(tr.score AS text) AS score_text
                 FROM training_records tr
                 INNER JOIN employees e ON e.id = tr.employee_id AND e.deleted_at IS NULL
                 LEFT JOIN departments d ON d.id = e.department_id
                 WHERE (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
                   AND (CAST({search_like} AS text) IS NULL OR tr.training_name ILIKE {search_like} OR tr.training_code ILIKE {search_like} OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
                 ORDER BY tr.scheduled_date DESC, tr.id DESC
                 LIMIT {PER_PAGE} OFFSET {offset}"
            )
            .select()
            .await?;

            let mut rows = Vec::with_capacity(t_rows.len());
            for row in t_rows {
                rows.push(TrainingRow {
                    id: row.try_get("id")?,
                    employee_id: row.try_get("employee_id")?,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    training_code: row.try_get("training_code")?,
                    training_name: row.try_get("training_name")?,
                    category: row.try_get("category")?,
                    scheduled_date: row.try_get("sched_date")?,
                    completed_date: row.try_get("comp_date")?,
                    is_mandatory: row.try_get("is_mandatory")?,
                    completion_status: row.try_get("completion_status")?,
                    score: row.try_get("score_text")?,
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

    // Optional 7-indicator breakdown drawer for selected employee
    let mut detail_row: Option<ScoreRow> = None;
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
            detail_row = Some(ScoreRow {
                employee: EmployeeSummary {
                    id: row.try_get("id")?,
                    employee_code: row.try_get("employee_code")?,
                    full_name: row.try_get("full_name")?,
                    department_name: row.try_get("department_name")?,
                    section_name: row.try_get("section_name")?,
                    position_name: row.try_get("position_name")?,
                    employment_status: row.try_get("employment_status")?,
                },
                evaluation: ev,
            });
        }
    }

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
            scores => scores_page,
            attendance => attendance_page,
            leaves => leaves_page,
            disciplinary => disciplinary_page,
            training => training_page,
            detail => detail_row,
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

    if !fingerprint_import::is_raw_machine_csv(&bytes) {
        invalid!(
            csv_file => "Format CSV mesin fingerprint tidak dikenali. Gunakan export raw 3 kolom: YYYY-MM-DD HH:MM:SS,MASUK|PULANG,PIN."
        );
    }

    let report = fingerprint_import::import_from_bytes(&bytes, filename, Some(user.id), Some(&request)).await?;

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

    let report = absence_excel_import::preview_from_bytes(&bytes, filename, filter_month.as_deref()).await?;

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

    let report = absence_excel_import::import_from_bytes(
        &bytes,
        filename,
        filter_month.as_deref(),
        Some(user.id),
        Some(&request),
    )
    .await?;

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
        "employee_code,date,clock_in,clock_out,device_id\n",
        "YHS12345,2026-11-30,07:24,16:33,FP-PLANT1-GATE-A\n",
        "YHS10103,2026-11-30,07:45,16:30,FP-PLANT1-GATE-A\n",
        "YHS10106,2026-11-30,,,FP-PLANT1-GATE-A\n"
    );

    Ok(Response::new(csv.as_bytes().to_vec())
        .with_header("content-type", "text/csv; charset=UTF-8")
        .with_header(
            "content-disposition",
            "attachment; filename=\"template_fingerprint_epms.csv\"",
        )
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
    if !can_view_employee(&user, emp_id).await? {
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
    if !can_view_employee(&user, emp_id).await? {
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
