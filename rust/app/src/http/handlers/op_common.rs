use std::future::Future;

use chrono::{Datelike, NaiveDate};
use laravel::db;
use laravel::storage::{self, FileResponse};
use laravel::validation::invalid;
use serde::Serialize;

use crate::hrd::scoring::{format_e2, parse_e2};
use crate::models::{ROLE_SUPER_ADMIN, User};
use crate::operations::ModuleEvaluation;

pub const OP_PER_PAGE: i64 = 15;

#[laravel::query]
pub struct OpFilterQuery {
    pub month: Option<String>,
    pub tab: Option<String>,
    pub search: Option<String>,
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub scope: Option<String>,
    pub status: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    pub page: i64,
    pub detail: Option<i64>,
}

#[derive(Serialize)]
pub struct OpDepartmentOption {
    pub id: i64,
    pub code: String,
    pub name: String,
}

#[derive(Serialize)]
pub struct OpSectionOption {
    pub id: i64,
    pub department_id: i64,
    pub code: String,
    pub name: String,
}

#[derive(Serialize)]
pub struct OpLocationOption {
    pub id: i64,
    pub code: String,
    pub name: String,
}

#[derive(Serialize)]
pub struct OpEmployeeSummary {
    pub id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub department_id: i64,
    pub department_name: String,
    pub section_id: Option<i64>,
    pub section_name: Option<String>,
    pub position_name: Option<String>,
    pub employment_status: String,
}

#[derive(Serialize)]
pub struct OpScoreRow {
    pub employee: OpEmployeeSummary,
    pub evaluation: ModuleEvaluation,
}

#[derive(Serialize)]
pub struct OpScoreBoard {
    pub rows: Vec<OpScoreRow>,
    pub page: i64,
    pub last_page: i64,
    pub total: i64,
    pub complete_count: usize,
    pub pending_count: usize,
    pub avg_score: Option<String>,
    pub detail: Option<OpScoreRow>,
}

pub fn resolve_month(raw: Option<&str>) -> (String, NaiveDate, NaiveDate, String) {
    let fallback = chrono::Local::now().format("%Y-%m").to_string();
    let candidate = raw.map(str::trim).filter(|s| s.len() == 7).unwrap_or(&fallback);
    let start = NaiveDate::parse_from_str(&format!("{candidate}-01"), "%Y-%m-%d")
        .unwrap_or_else(|_| chrono::Local::now().date_naive().with_day(1).expect("first day"));
    let (next_y, next_m) = if start.month() == 12 {
        (start.year() + 1, 1)
    } else {
        (start.year(), start.month() + 1)
    };
    let end = NaiveDate::from_ymd_opt(next_y, next_m, 1)
        .expect("next month")
        .pred_opt()
        .expect("last day");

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
    (ym, start, end, format!("{month_name} {}", start.year()))
}

pub fn parse_ymd(raw: &str, field: &str) -> laravel::Result<NaiveDate> {
    if let Ok(d) = NaiveDate::parse_from_str(raw.trim(), "%Y-%m-%d") {
        return Ok(d);
    }
    match field {
        "record_date" => invalid!(record_date => "Format tanggal harus YYYY-MM-DD."),
        "inspection_date" => invalid!(inspection_date => "Format tanggal harus YYYY-MM-DD."),
        "assessment_date" => invalid!(assessment_date => "Format tanggal harus YYYY-MM-DD."),
        "violation_date" => invalid!(violation_date => "Format tanggal harus YYYY-MM-DD."),
        "audit_date" => invalid!(audit_date => "Format tanggal harus YYYY-MM-DD."),
        "work_date" => invalid!(work_date => "Format tanggal harus YYYY-MM-DD."),
        "period_date" => invalid!(period_date => "Format tanggal harus YYYY-MM-DD."),
        "effective_date" => invalid!(effective_date => "Format tanggal harus YYYY-MM-DD."),
        "start_date" => invalid!(start_date => "Format tanggal harus YYYY-MM-DD."),
        "due_date" => invalid!(due_date => "Format tanggal harus YYYY-MM-DD."),
        _ => invalid!(date => "Format tanggal harus YYYY-MM-DD."),
    }
}

pub async fn fetch_org_options()
-> laravel::Result<(Vec<OpDepartmentOption>, Vec<OpSectionOption>, Vec<OpLocationOption>)> {
    let dept_rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut departments = Vec::with_capacity(dept_rows.len());
    for r in dept_rows {
        departments.push(OpDepartmentOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    let sec_rows =
        db::query!("SELECT id, department_id, code, name FROM sections WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut sections = Vec::with_capacity(sec_rows.len());
    for r in sec_rows {
        sections.push(OpSectionOption {
            id: r.try_get("id")?,
            department_id: r.try_get("department_id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    let loc_rows = db::query!("SELECT id, code, name FROM work_locations WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut locations = Vec::with_capacity(loc_rows.len());
    for r in loc_rows {
        locations.push(OpLocationOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    Ok((departments, sections, locations))
}

#[allow(clippy::too_many_arguments)]
pub async fn evaluate_employee_board<F, Fut>(
    period_start: NaiveDate,
    period_end: NaiveDate,
    search: &str,
    dept_id: Option<i64>,
    sec_id: Option<i64>,
    page: i64,
    detail_emp_id: Option<i64>,
    eval_fn: F,
) -> laravel::Result<OpScoreBoard>
where
    F: Fn(i64, NaiveDate, NaiveDate) -> Fut,
    Fut: Future<Output = laravel::Result<ModuleEvaluation>>,
{
    let search_like = if search.trim().is_empty() {
        None
    } else {
        Some(format!("%{}%", search.trim()))
    };

    let total: i64 = db::query!(
        "SELECT COUNT(*) FROM employees e
         WHERE e.employment_status IN ('active', 'probation')
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
           AND (CAST({sec_id} AS bigint) IS NULL OR e.section_id = CAST({sec_id} AS bigint))
           AND (
               CAST({search_like} AS text) IS NULL
               OR e.full_name ILIKE {search_like}
               OR e.employee_code ILIKE {search_like}
           )"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let last_page = ((total + OP_PER_PAGE - 1) / OP_PER_PAGE).max(1);
    let safe_page = page.min(last_page).max(1);
    let offset = (safe_page - 1) * OP_PER_PAGE;

    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, e.department_id,
                COALESCE(d.name, '-') AS dept_name,
                e.section_id, s.name AS sec_name, p.name AS pos_name, e.employment_status
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.employment_status IN ('active', 'probation')
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
           AND (CAST({sec_id} AS bigint) IS NULL OR e.section_id = CAST({sec_id} AS bigint))
           AND (
               CAST({search_like} AS text) IS NULL
               OR e.full_name ILIKE {search_like}
               OR e.employee_code ILIKE {search_like}
           )
         ORDER BY e.employee_code ASC
         LIMIT {OP_PER_PAGE} OFFSET {offset}"
    )
    .select()
    .await?;

    let mut rows = Vec::with_capacity(emp_rows.len());
    let mut complete_count = 0usize;
    let mut pending_count = 0usize;
    let mut score_sum_e2: i128 = 0;

    for r in emp_rows {
        let emp_id: i64 = r.try_get("id")?;
        let evaluation = eval_fn(emp_id, period_start, period_end).await?;
        if evaluation.is_complete {
            complete_count += 1;
            if let Some(ref sc) = evaluation.total_score {
                score_sum_e2 += parse_e2(sc);
            }
        } else {
            pending_count += 1;
        }
        rows.push(OpScoreRow {
            employee: OpEmployeeSummary {
                id: emp_id,
                employee_code: r.try_get("employee_code")?,
                full_name: r.try_get("full_name")?,
                department_id: r.try_get("department_id")?,
                department_name: r.try_get("dept_name")?,
                section_id: r.try_get("section_id")?,
                section_name: r.try_get("sec_name")?,
                position_name: r.try_get("pos_name")?,
                employment_status: r.try_get("employment_status")?,
            },
            evaluation,
        });
    }

    let avg_score = if complete_count > 0 {
        Some(format_e2(crate::operations::round2_from_e4_local(
            (score_sum_e2 * 100) / (complete_count as i128),
        )))
    } else {
        None
    };

    let detail = if let Some(did) = detail_emp_id {
        let er = db::query!(
            "SELECT e.id, e.employee_code, e.full_name, e.department_id,
                    COALESCE(d.name, '-') AS dept_name,
                    e.section_id, s.name AS sec_name, p.name AS pos_name, e.employment_status
             FROM employees e
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN sections s ON s.id = e.section_id
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE e.id = {did} LIMIT 1"
        )
        .select_one()
        .await?;

        if let Some(r) = er {
            let ev = eval_fn(did, period_start, period_end).await?;
            Some(OpScoreRow {
                employee: OpEmployeeSummary {
                    id: did,
                    employee_code: r.try_get("employee_code")?,
                    full_name: r.try_get("full_name")?,
                    department_id: r.try_get("department_id")?,
                    department_name: r.try_get("dept_name")?,
                    section_id: r.try_get("section_id")?,
                    section_name: r.try_get("sec_name")?,
                    position_name: r.try_get("pos_name")?,
                    employment_status: r.try_get("employment_status")?,
                },
                evaluation: ev,
            })
        } else {
            None
        }
    } else {
        None
    };

    Ok(OpScoreBoard {
        rows,
        page: safe_page,
        last_page,
        total,
        complete_count,
        pending_count,
        avg_score,
        detail,
    })
}

pub async fn serve_op_evidence(
    user: &User,
    view_perm: &str,
    row_employee_id: Option<i64>,
    evidence_path: Option<String>,
    original_name: Option<String>,
) -> laravel::Result<FileResponse> {
    let authorized = user.has_role(ROLE_SUPER_ADMIN).await?
        || user.can(view_perm).await?
        || (user.employee_id.is_some() && user.employee_id == row_employee_id);
    if !authorized {
        return Err(laravel::abort(403));
    }

    let Some(path) = evidence_path.filter(|s| !s.trim().is_empty()) else {
        return Err(laravel::abort(404));
    };

    let disk = storage::disk("local")?;
    if !disk.exists(&path).await? {
        return Err(laravel::abort(404));
    }

    let dl_name = original_name.filter(|s| !s.trim().is_empty()).unwrap_or_else(|| {
        std::path::Path::new(&path)
            .file_name()
            .and_then(|s| s.to_str())
            .unwrap_or("evidence.bin")
            .to_string()
    });

    Ok(disk.download(&path)?.name(dl_name))
}
