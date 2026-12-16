use std::future::Future;

use chrono::{Datelike, NaiveDate};
use laravel::db;
use laravel::http::Response;
use laravel::validation::invalid;
use serde::Serialize;

use crate::hrd::scoring::{format_e2, parse_e2};
use crate::models::{ROLE_SUPER_ADMIN, User};
use crate::operations::ModuleEvaluation;
use crate::storage_compat;

pub const OP_PER_PAGE: i64 = 15;

#[laravel::query]
pub struct OpFilterQuery {
    pub month: Option<String>,
    pub year: Option<i32>,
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

#[derive(Clone, Serialize)]
pub struct ProdLineOption {
    pub id: i64,
    pub code: String,
    pub name: String,
    pub active_employees_count: i64,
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

pub struct ResolvedPeriod {
    pub scope: String,
    pub month: String,
    pub year: i32,
    pub start: NaiveDate,
    pub end: NaiveDate,
    pub label: String,
}

pub fn resolve_period(scope: Option<&str>, month: Option<&str>, year: Option<i32>) -> ResolvedPeriod {
    let (ym, m_start, m_end, m_label) = resolve_month(month);
    if scope.map(str::trim) == Some("yearly") {
        let y = year
            .filter(|&v| (2020..=2100).contains(&v))
            .unwrap_or_else(|| m_start.year());
        let start = NaiveDate::from_ymd_opt(y, 1, 1).expect("year start");
        let end = NaiveDate::from_ymd_opt(y, 12, 31).expect("year end");
        ResolvedPeriod {
            scope: "yearly".to_string(),
            month: format!("{:04}-{:02}", y, m_start.month()),
            year: y,
            start,
            end,
            label: format!("Tahun {y}"),
        }
    } else {
        ResolvedPeriod {
            scope: "monthly".to_string(),
            month: ym,
            year: m_start.year(),
            start: m_start,
            end: m_end,
            label: m_label,
        }
    }
}

pub fn available_years_for(selected_year: i32) -> Vec<i32> {
    let current = chrono::Local::now().year();
    let min_y = 2024.min(selected_year).min(current);
    let max_y = (current + 1).max(selected_year);
    (min_y..=max_y).collect()
}

pub fn parse_ymd(raw: &str, field: &str) -> laravel::Result<NaiveDate> {
    let trimmed = raw.trim();
    for fmt in ["%Y-%m-%d", "%d/%m/%Y", "%d-%m-%Y"] {
        if let Ok(d) = NaiveDate::parse_from_str(trimmed, fmt) {
            return Ok(d);
        }
    }
    match field {
        "record_date" => invalid!(record_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "inspection_date" => invalid!(inspection_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "assessment_date" => invalid!(assessment_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "violation_date" => invalid!(violation_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "audit_date" => invalid!(audit_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "work_date" => invalid!(work_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "period_date" => invalid!(period_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "effective_date" => invalid!(effective_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "start_date" => invalid!(start_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "due_date" => invalid!(due_date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
        "review_date" => invalid!(review_date => "Format tanggal penilaian harus DD/MM/YYYY atau YYYY-MM-DD."),
        _ => invalid!(date => "Format tanggal harus DD/MM/YYYY atau YYYY-MM-DD."),
    }
}

pub async fn fetch_org_options()
-> laravel::Result<(Vec<OpDepartmentOption>, Vec<OpSectionOption>, Vec<OpLocationOption>)> {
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
    for r in dept_rows {
        departments.push(OpDepartmentOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    let sec_rows = db::query!(
        "SELECT s.id, s.department_id, s.code, s.name
         FROM sections s
         INNER JOIN departments d ON d.id = s.department_id AND d.is_active = true
         WHERE s.is_active = true
           AND EXISTS (
               SELECT 1 FROM employees e
               WHERE e.department_id = d.id
                 AND e.deleted_at IS NULL
                 AND e.employment_status IN ('active', 'probation')
           )
         ORDER BY s.name ASC"
    )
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

pub async fn fetch_prod_lines() -> laravel::Result<Vec<ProdLineOption>> {
    let rows = db::query!(
        "SELECT d.id, d.code, d.name,
                (SELECT COUNT(*) FROM employees e
                 WHERE e.department_id = d.id
                   AND e.deleted_at IS NULL
                   AND e.employment_status IN ('active', 'probation')) AS active_cnt
         FROM departments d
         WHERE d.is_active = true
           AND (d.code IN ('PROD', 'CUT', 'PCK', 'IRN', 'FIN', 'WSH', 'AWSH', 'SMP') OR d.code LIKE 'SEW-%')
         ORDER BY CASE WHEN d.code LIKE 'SEW-%' THEN 0 ELSE 1 END, d.code ASC"
    )
    .select()
    .await?;

    let mut prod_all = Vec::with_capacity(rows.len());
    for r in rows {
        prod_all.push(ProdLineOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            active_employees_count: r.try_get("active_cnt")?,
        });
    }

    // Prefer production lines that have active/probation employees (> 0) so empty lines do not clutter pickers/grids.
    let staffed_prod: Vec<ProdLineOption> = prod_all
        .iter()
        .filter(|l| l.active_employees_count > 0)
        .cloned()
        .collect();
    if !staffed_prod.is_empty() {
        return Ok(staffed_prod);
    }

    let all_rows = db::query!(
        "SELECT d.id, d.code, d.name,
                (SELECT COUNT(*) FROM employees e
                 WHERE e.department_id = d.id
                   AND e.deleted_at IS NULL
                   AND e.employment_status IN ('active', 'probation')) AS active_cnt
         FROM departments d
         WHERE d.is_active = true
         ORDER BY d.name ASC"
    )
    .select()
    .await?;
    let mut all_depts = Vec::with_capacity(all_rows.len());
    for r in all_rows {
        all_depts.push(ProdLineOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            active_employees_count: r.try_get("active_cnt")?,
        });
    }

    let staffed_all: Vec<ProdLineOption> = all_depts
        .iter()
        .filter(|l| l.active_employees_count > 0)
        .cloned()
        .collect();
    if !staffed_all.is_empty() {
        return Ok(staffed_all);
    }

    Ok(if !prod_all.is_empty() { prod_all } else { all_depts })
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
    evaluate_employee_board_scoped(
        period_start,
        period_end,
        search,
        dept_id,
        sec_id,
        None,
        page,
        detail_emp_id,
        eval_fn,
    )
    .await
}

#[allow(clippy::too_many_arguments)]
pub async fn evaluate_employee_board_scoped<F, Fut>(
    period_start: NaiveDate,
    period_end: NaiveDate,
    search: &str,
    dept_id: Option<i64>,
    sec_id: Option<i64>,
    allowed_dept_ids: Option<&[i64]>,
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
    let allowed_dept_json: Option<String> = match allowed_dept_ids {
        Some(ids) => Some(serde_json::to_string(ids)?),
        None => None,
    };

    let total: i64 = db::query!(
        "SELECT COUNT(*) FROM employees e
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (
               CAST({allowed_dept_json} AS text) IS NULL
               OR e.department_id IN (
                   SELECT value::bigint
                   FROM jsonb_array_elements_text(CAST(COALESCE({allowed_dept_json}, '[]') AS jsonb))
               )
           )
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
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (
               CAST({allowed_dept_json} AS text) IS NULL
               OR e.department_id IN (
                   SELECT value::bigint
                   FROM jsonb_array_elements_text(CAST(COALESCE({allowed_dept_json}, '[]') AS jsonb))
               )
           )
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
             WHERE e.id = {did} AND e.deleted_at IS NULL LIMIT 1"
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
) -> laravel::Result<Response> {
    let authorized = user.has_role(ROLE_SUPER_ADMIN).await?
        || user.can(view_perm).await?
        || (user.employee_id.is_some() && user.employee_id == row_employee_id);
    if !authorized {
        return Err(laravel::abort(403));
    }

    let Some(path) = evidence_path.filter(|s| !s.trim().is_empty()) else {
        return Err(laravel::abort(404));
    };

    let dl_name = original_name.filter(|s| !s.trim().is_empty()).unwrap_or_else(|| {
        std::path::Path::new(&path)
            .file_name()
            .and_then(|s| s.to_str())
            .unwrap_or("evidence.bin")
            .to_string()
    });

    storage_compat::download_private_response(&path, &dl_name).await
}

#[derive(Clone, Serialize)]
pub struct LineLeaderInfo {
    pub employee_id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub position_name: String,
    pub role_group: String, // manager | chief | spv | as_spv | adm | leader
    pub role_label: String,
    pub employment_status: String,
    pub duty_kind: String,
}

#[derive(Clone, Serialize)]
pub struct LinePositionBreakdown {
    pub position_name: String,
    pub count: usize,
}

#[derive(Clone, Serialize)]
pub struct LineAttendanceSummary {
    pub total_records: i64,
    pub present_count: i64,
    pub late_count: i64,
    pub excused_count: i64,
    pub alpha_count: i64,
    pub attendance_rate_pct: Option<String>,
}

#[derive(Clone, Serialize)]
pub struct LineStyleSummary {
    pub style_code: String,
    pub prod_days: i64,
    pub total_output: i64,
    pub qc_inspections: i64,
    pub qc_defects: i64,
}

#[derive(Clone, Serialize)]
pub struct LineMemberRow {
    pub id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub position_name: String,
    pub role_group: String,
    pub employment_status: String,
    pub employment_type: String,
    pub duty_kind: String,
    pub join_date: String,
    pub present_days: i64,
    pub late_days: i64,
    pub excused_days: i64,
    pub alpha_days: i64,
    pub inline_qc_count: i64,
    pub sp_count: i64,
}

#[derive(Clone, Serialize)]
pub struct LineMonthlyPoint {
    pub month_num: i32,
    pub ym: String,
    pub month_label: String,
    pub prod_days: i64,
    pub target_output: i64,
    pub actual_output: i64,
    pub target_pct: Option<String>,
    pub qc_inspections: i64,
    pub qc_inspected_qty: i64,
    pub qc_defect_qty: i64,
    pub qc_fpy_pct: Option<String>,
}

#[derive(Clone, Serialize)]
pub struct LineProfileData {
    pub department_id: i64,
    pub department_code: String,
    pub department_name: String,
    pub total_members: usize,
    pub active_count: usize,
    pub probation_count: usize,
    pub contract_count: usize,
    pub all_in_count: usize,
    pub leaders: Vec<LineLeaderInfo>,
    pub position_breakdown: Vec<LinePositionBreakdown>,
    pub attendance_summary: LineAttendanceSummary,
    pub styles_worked: Vec<LineStyleSummary>,
    pub monthly_trend: Vec<LineMonthlyPoint>,
    pub members: Vec<LineMemberRow>,
}

fn classify_line_role(position_name: &str) -> (&'static str, &'static str, u8) {
    let p = position_name.trim().to_ascii_lowercase();
    if p.contains("mgr") || p.contains("manager") {
        ("manager", "Manager", 1)
    } else if p.contains("chief") || p.contains("head") {
        ("chief", "Chief / Kepala", 2)
    } else if p.contains("as.") || p.contains("asisten") || p.contains("ass.") || p.contains("asst") {
        ("as_spv", "Asisten Supervisor", 4)
    } else if p.contains("spv") || p.contains("supervisor") {
        ("spv", "Supervisor", 3)
    } else if p == "adm" || p.starts_with("adm ") || p.starts_with("adm.") || p.contains("admin") {
        ("adm", "Admin Line", 5)
    } else if p.contains("leader") || p.contains("koord") {
        ("leader", "Leader", 6)
    } else {
        ("member", "Anggota", 99)
    }
}

/// Returns a map of `department_id -> primary leader label` (e.g. `"Spv: Ajat Sudrajat"`)
/// for fast display on the 20-line overview cards without N+1 queries.
pub async fn fetch_line_supervisors_map() -> laravel::Result<std::collections::HashMap<i64, String>> {
    let rows = db::query!(
        "SELECT e.department_id, e.full_name, COALESCE(p.name, '') AS pos_name
         FROM employees e
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND e.department_id IS NOT NULL
           AND (
               p.name ILIKE '%spv%'
               OR p.name ILIKE '%supervisor%'
               OR p.name ILIKE '%chief%'
               OR p.name ILIKE '%mgr%'
               OR p.name ILIKE '%manager%'
               OR p.name ILIKE '%leader%'
           )
         ORDER BY e.department_id ASC, e.full_name ASC"
    )
    .select()
    .await?;

    let mut best: std::collections::HashMap<i64, (u8, String)> = std::collections::HashMap::new();
    for r in rows {
        let did: i64 = r.try_get("department_id")?;
        let name: String = r.try_get("full_name")?;
        let pos: String = r.try_get("pos_name")?;
        let (group, _, rank) = classify_line_role(&pos);
        // Prefer direct Supervisor (spv) over Manager/Chief/As.Spv for line card summary.
        let card_priority = match group {
            "spv" => 1,
            "chief" => 2,
            "manager" => 3,
            "as_spv" => 4,
            "leader" => 5,
            _ => 9,
        };
        if card_priority < 9 {
            let prefix = match group {
                "spv" => "Spv",
                "chief" => "Chief",
                "manager" => "Mgr",
                "as_spv" => "As. Spv",
                _ => "Leader",
            };
            let label = format!("{prefix}: {name}");
            let replace = match best.get(&did) {
                None => true,
                Some((prev_prio, _)) => card_priority < *prev_prio,
            };
            if replace {
                let _ = rank;
                best.insert(did, (card_priority, label));
            }
        }
    }

    Ok(best.into_iter().map(|(k, (_, v))| (k, v)).collect())
}

pub async fn fetch_line_profile(
    dept_id: i64,
    start: NaiveDate,
    end: NaiveDate,
    period_scope: &str,
    year: i32,
) -> laravel::Result<Option<LineProfileData>> {
    let dept_row = db::query!("SELECT id, code, name FROM departments WHERE id = {dept_id} LIMIT 1")
        .select_one()
        .await?;
    let Some(dept_row) = dept_row else {
        return Ok(None);
    };
    let department_id: i64 = dept_row.try_get("id")?;
    let department_code: String = dept_row.try_get("code")?;
    let department_name: String = dept_row.try_get("name")?;

    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();

    let member_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name,
                COALESCE(p.name, 'Operator') AS pos_name,
                e.employment_status,
                e.employment_type,
                COALESCE(e.duty_kind, 'contract') AS duty_kind,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS join_date,
                COALESCE(att.present_cnt, 0) AS present_cnt,
                COALESCE(att.late_cnt, 0) AS late_cnt,
                COALESCE(att.excused_cnt, 0) AS excused_cnt,
                COALESCE(att.alpha_cnt, 0) AS alpha_cnt,
                COALESCE(iqc.inline_cnt, 0) AS inline_cnt,
                COALESCE(sp.sp_cnt, 0) AS sp_cnt
         FROM employees e
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN (
             SELECT employee_id,
                    COUNT(*) FILTER (WHERE status = 'present') AS present_cnt,
                    COUNT(*) FILTER (WHERE status = 'late') AS late_cnt,
                    COUNT(*) FILTER (WHERE status IN ('sick', 'excused', 'leave', 'permit')) AS excused_cnt,
                    COUNT(*) FILTER (WHERE status = 'absent') AS alpha_cnt
             FROM attendance_records
             WHERE attendance_date >= CAST({start_str} AS date)
               AND attendance_date <= CAST({end_str} AS date)
             GROUP BY employee_id
         ) att ON att.employee_id = e.id
         LEFT JOIN (
             SELECT employee_id, COUNT(*) AS inline_cnt
             FROM line_qc_inspections
             WHERE employee_id IS NOT NULL
               AND stage = 'inline'
               AND inspection_date >= CAST({start_str} AS date)
               AND inspection_date <= CAST({end_str} AS date)
             GROUP BY employee_id
         ) iqc ON iqc.employee_id = e.id
         LEFT JOIN (
             SELECT employee_id, COUNT(*) AS sp_cnt
             FROM disciplinary_records
             WHERE status <> 'revoked'
               AND issued_date <= CAST({end_str} AS date)
             GROUP BY employee_id
         ) sp ON sp.employee_id = e.id
         WHERE e.department_id = {dept_id}
           AND e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
         ORDER BY e.full_name ASC"
    )
    .select()
    .await?;

    let mut leaders_ranked: Vec<(u8, LineLeaderInfo)> = Vec::new();
    let mut pos_counts: std::collections::HashMap<String, (u8, usize)> = std::collections::HashMap::new();
    let mut members_ranked: Vec<(u8, LineMemberRow)> = Vec::with_capacity(member_rows.len());

    let mut active_count = 0usize;
    let mut probation_count = 0usize;
    let mut contract_count = 0usize;
    let mut all_in_count = 0usize;

    let mut att_present = 0i64;
    let mut att_late = 0i64;
    let mut att_excused = 0i64;
    let mut att_alpha = 0i64;

    for r in member_rows {
        let emp_id: i64 = r.try_get("id")?;
        let employee_code: String = r.try_get("employee_code")?;
        let full_name: String = r.try_get("full_name")?;
        let position_name: String = r.try_get("pos_name")?;
        let employment_status: String = r.try_get("employment_status")?;
        let employment_type: String = r.try_get("employment_type")?;
        let duty_kind: String = r.try_get("duty_kind")?;
        let join_date: String = r.try_get("join_date")?;
        let present_days: i64 = r.try_get("present_cnt")?;
        let late_days: i64 = r.try_get("late_cnt")?;
        let excused_days: i64 = r.try_get("excused_cnt")?;
        let alpha_days: i64 = r.try_get("alpha_cnt")?;
        let inline_qc_count: i64 = r.try_get("inline_cnt")?;
        let sp_count: i64 = r.try_get("sp_cnt")?;

        if employment_status == "probation" {
            probation_count += 1;
        } else {
            active_count += 1;
        }
        if duty_kind == "all_in" {
            all_in_count += 1;
        } else {
            contract_count += 1;
        }

        att_present += present_days;
        att_late += late_days;
        att_excused += excused_days;
        att_alpha += alpha_days;

        let (role_group, role_label, rank) = classify_line_role(&position_name);
        let entry = pos_counts.entry(position_name.clone()).or_insert((rank, 0));
        entry.1 += 1;

        if rank < 99 {
            leaders_ranked.push((
                rank,
                LineLeaderInfo {
                    employee_id: emp_id,
                    employee_code: employee_code.clone(),
                    full_name: full_name.clone(),
                    position_name: position_name.clone(),
                    role_group: role_group.to_string(),
                    role_label: role_label.to_string(),
                    employment_status: employment_status.clone(),
                    duty_kind: duty_kind.clone(),
                },
            ));
        }

        members_ranked.push((
            rank,
            LineMemberRow {
                id: emp_id,
                employee_code,
                full_name,
                position_name,
                role_group: role_group.to_string(),
                employment_status,
                employment_type,
                duty_kind,
                join_date,
                present_days,
                late_days,
                excused_days,
                alpha_days,
                inline_qc_count,
                sp_count,
            },
        ));
    }

    leaders_ranked.sort_by(|a, b| (a.0, &a.1.full_name).cmp(&(b.0, &b.1.full_name)));
    let leaders: Vec<LineLeaderInfo> = leaders_ranked.into_iter().map(|(_, info)| info).collect();

    members_ranked.sort_by(|a, b| (a.0, &a.1.full_name).cmp(&(b.0, &b.1.full_name)));
    let members: Vec<LineMemberRow> = members_ranked.into_iter().map(|(_, m)| m).collect();

    let mut pos_vec: Vec<(u8, LinePositionBreakdown)> = pos_counts
        .into_iter()
        .map(|(position_name, (rank, count))| (rank, LinePositionBreakdown { position_name, count }))
        .collect();
    pos_vec.sort_by(|a, b| {
        (a.0, std::cmp::Reverse(a.1.count), &a.1.position_name).cmp(&(
            b.0,
            std::cmp::Reverse(b.1.count),
            &b.1.position_name,
        ))
    });
    let position_breakdown = pos_vec.into_iter().map(|(_, p)| p).collect();

    let total_att = att_present + att_late + att_excused + att_alpha;
    let attendance_rate_pct = if total_att > 0 {
        let attended = att_present + att_late;
        Some(format!("{:.1}", (attended as f64 / total_att as f64) * 100.0))
    } else {
        None
    };

    // Unique styles worked on this line during the selected period (Production + QC combined).
    let style_rows = db::query!(
        "WITH prod_st AS (
             SELECT UPPER(TRIM(style_code)) AS st,
                    COUNT(DISTINCT record_date) AS prod_days,
                    COALESCE(SUM(actual_output), 0)::bigint AS total_output
             FROM line_production_records
             WHERE department_id = {dept_id}
               AND record_date >= CAST({start_str} AS date)
               AND record_date <= CAST({end_str} AS date)
               AND style_code IS NOT NULL AND TRIM(style_code) <> ''
             GROUP BY UPPER(TRIM(style_code))
         ),
         qc_st AS (
             SELECT UPPER(TRIM(style_code)) AS st,
                    CASE
                        WHEN COUNT(*) FILTER (WHERE stage = 'finishing') > 0
                            THEN COUNT(*) FILTER (WHERE stage = 'finishing')
                        ELSE COUNT(*)
                    END AS qc_inspections,
                    CASE
                        WHEN COUNT(*) FILTER (WHERE stage = 'finishing') > 0
                            THEN COALESCE(SUM(defect_qty) FILTER (WHERE stage = 'finishing'), 0)::bigint
                        ELSE COALESCE(SUM(defect_qty), 0)::bigint
                    END AS qc_defects
             FROM line_qc_inspections
             WHERE department_id = {dept_id}
               AND employee_id IS NULL
               AND inspection_date >= CAST({start_str} AS date)
               AND inspection_date <= CAST({end_str} AS date)
               AND style_code IS NOT NULL AND TRIM(style_code) <> ''
             GROUP BY UPPER(TRIM(style_code))
         )
         SELECT COALESCE(p.st, q.st) AS style_code,
                COALESCE(p.prod_days, 0) AS prod_days,
                COALESCE(p.total_output, 0) AS total_output,
                COALESCE(q.qc_inspections, 0) AS qc_inspections,
                COALESCE(q.qc_defects, 0) AS qc_defects
         FROM prod_st p
         FULL OUTER JOIN qc_st q ON p.st = q.st
         ORDER BY COALESCE(p.total_output, 0) DESC, COALESCE(q.qc_inspections, 0) DESC, style_code ASC"
    )
    .select()
    .await?;

    let mut styles_worked = Vec::with_capacity(style_rows.len());
    for sr in style_rows {
        styles_worked.push(LineStyleSummary {
            style_code: sr.try_get("style_code")?,
            prod_days: sr.try_get("prod_days")?,
            total_output: sr.try_get("total_output")?,
            qc_inspections: sr.try_get("qc_inspections")?,
            qc_defects: sr.try_get("qc_defects")?,
        });
    }

    // Monthly breakdown when viewing Tahunan (Jan..Des for selected year).
    let mut monthly_trend = Vec::new();
    if period_scope == "yearly" {
        let pm_rows = db::query!(
            "SELECT EXTRACT(MONTH FROM record_date)::int AS m,
                    COUNT(DISTINCT record_date) AS prod_days,
                    COALESCE(SUM(target_output), 0)::bigint AS target_sum,
                    COALESCE(SUM(actual_output), 0)::bigint AS actual_sum
             FROM line_production_records
             WHERE department_id = {dept_id}
               AND record_date >= CAST({start_str} AS date)
               AND record_date <= CAST({end_str} AS date)
             GROUP BY EXTRACT(MONTH FROM record_date)::int"
        )
        .select()
        .await?;
        let mut prod_by_m: std::collections::HashMap<i32, (i64, i64, i64)> = std::collections::HashMap::new();
        for r in pm_rows {
            let m: i32 = r.try_get("m")?;
            prod_by_m.insert(
                m,
                (
                    r.try_get("prod_days")?,
                    r.try_get("target_sum")?,
                    r.try_get("actual_sum")?,
                ),
            );
        }

        let qm_rows = db::query!(
            "SELECT EXTRACT(MONTH FROM inspection_date)::int AS m,
                    CASE
                        WHEN COUNT(*) FILTER (WHERE stage = 'finishing') > 0
                            THEN COUNT(*) FILTER (WHERE stage = 'finishing')
                        ELSE COUNT(*)
                    END AS insp_cnt,
                    CASE
                        WHEN COUNT(*) FILTER (WHERE stage = 'finishing') > 0
                            THEN COALESCE(SUM(inspection_qty) FILTER (WHERE stage = 'finishing'), 0)::bigint
                        ELSE COALESCE(SUM(inspection_qty), 0)::bigint
                    END AS insp_sum,
                    CASE
                        WHEN COUNT(*) FILTER (WHERE stage = 'finishing') > 0
                            THEN COALESCE(SUM(defect_qty) FILTER (WHERE stage = 'finishing'), 0)::bigint
                        ELSE COALESCE(SUM(defect_qty), 0)::bigint
                    END AS def_sum
             FROM line_qc_inspections
             WHERE department_id = {dept_id}
               AND employee_id IS NULL
               AND inspection_date >= CAST({start_str} AS date)
               AND inspection_date <= CAST({end_str} AS date)
             GROUP BY EXTRACT(MONTH FROM inspection_date)::int"
        )
        .select()
        .await?;
        let mut qc_by_m: std::collections::HashMap<i32, (i64, i64, i64)> = std::collections::HashMap::new();
        for r in qm_rows {
            let m: i32 = r.try_get("m")?;
            qc_by_m.insert(
                m,
                (r.try_get("insp_cnt")?, r.try_get("insp_sum")?, r.try_get("def_sum")?),
            );
        }

        let short_months = [
            "Jan", "Feb", "Mar", "Apr", "Mei", "Jun", "Jul", "Agu", "Sep", "Okt", "Nov", "Des",
        ];
        for (idx, label) in short_months.iter().enumerate() {
            let m = (idx + 1) as i32;
            let (prod_days, target_output, actual_output) = prod_by_m.get(&m).copied().unwrap_or((0, 0, 0));
            let (qc_inspections, qc_inspected_qty, qc_defect_qty) = qc_by_m.get(&m).copied().unwrap_or((0, 0, 0));
            let target_pct = if target_output > 0 {
                Some(format!("{:.1}", (actual_output as f64 / target_output as f64) * 100.0))
            } else {
                None
            };
            let qc_fpy_pct = if qc_inspected_qty > 0 {
                let good = (qc_inspected_qty - qc_defect_qty).max(0);
                Some(format!("{:.2}", (good as f64 / qc_inspected_qty as f64) * 100.0))
            } else {
                None
            };
            monthly_trend.push(LineMonthlyPoint {
                month_num: m,
                ym: format!("{year:04}-{m:02}"),
                month_label: (*label).to_string(),
                prod_days,
                target_output,
                actual_output,
                target_pct,
                qc_inspections,
                qc_inspected_qty,
                qc_defect_qty,
                qc_fpy_pct,
            });
        }
    }

    let total_members = members.len();
    Ok(Some(LineProfileData {
        department_id,
        department_code,
        department_name,
        total_members,
        active_count,
        probation_count,
        contract_count,
        all_in_count,
        leaders,
        position_breakdown,
        attendance_summary: LineAttendanceSummary {
            total_records: total_att,
            present_count: att_present,
            late_count: att_late,
            excused_count: att_excused,
            alpha_count: att_alpha,
            attendance_rate_pct,
        },
        styles_worked,
        monthly_trend,
        members,
    }))
}

#[derive(Serialize)]
struct LineProfileProdLog {
    id: i64,
    department_id: i64,
    record_date: String,
    department_name: String,
    style_code: Option<String>,
    target_output: i32,
    actual_output: i32,
    target_per_slot: Option<i32>,
    time_slots: Option<i16>,
    output_source: Option<String>,
    standard_manpower: i16,
    actual_manpower: i16,
    standard_working_minutes: i16,
    actual_working_minutes: i16,
    rework_qty: i32,
    notes: Option<String>,
}

#[derive(Serialize)]
struct LineProfileQcLog {
    id: i64,
    department_id: i64,
    employee_id: Option<i64>,
    employee_code: Option<String>,
    employee_name: Option<String>,
    inspection_date: String,
    department_name: String,
    stage: String,
    style_code: Option<String>,
    inspection_qty: i32,
    defect_qty: i32,
    rework_qty: i32,
    defect_category_id: Option<i64>,
    defect_category_name: Option<String>,
    defect_breakdown_json: Option<serde_json::Value>,
    notes: Option<String>,
}

#[derive(Serialize)]
struct LineProfileDefectCategory {
    id: i64,
    code: String,
    name: String,
    severity: String,
}

/// Shared handler renderer for dedicated Line Profile pages (`/production/lines/{id}` and `/qc/lines/{id}`).
pub async fn render_line_profile(
    module: &str,
    dept_id: i64,
    user: &User,
    query: OpFilterQuery,
) -> laravel::Result<laravel::inertia::Page> {
    let is_qc = module == "qc";
    if is_qc {
        user.require_permission("qc.view").await?;
    } else {
        user.require_permission("production.view").await?;
    }

    let can_manage = if is_qc {
        user.can("qc.manage").await?
    } else {
        user.can("production.manage").await?
    };
    let can_view_other = if is_qc {
        user.can("production.view").await?
    } else {
        user.can("qc.view").await?
    };

    let period = resolve_period(query.scope.as_deref(), query.month.as_deref(), query.year);
    let start_str = period.start.format("%Y-%m-%d").to_string();
    let end_str = period.end.format("%Y-%m-%d").to_string();
    let available_years = available_years_for(period.year);
    let search = query.search.unwrap_or_default().trim().to_string();
    let active_tab = match query.tab.as_deref() {
        Some("scores") => "scores",
        Some("members") => "members",
        Some("cross") => "cross",
        _ => "overview",
    };

    let Some(profile) = fetch_line_profile(dept_id, period.start, period.end, &period.scope, period.year).await? else {
        return Err(laravel::abort(404));
    };

    let allow_prod = !is_qc || can_view_other;
    let allow_qc = is_qc || can_view_other;

    let prod_summary = if allow_prod {
        crate::operations::production::evaluate_line_summary(dept_id, period.start, period.end).await?
    } else {
        crate::operations::production::LineProductionSummary {
            has_data: false,
            working_days_count: 0,
            records_count: 0,
            total_target_output: 0,
            total_actual_output: 0,
            target_achievement_score: None,
            manpower_productivity_score: None,
            target_consistency_score: None,
            total_score: None,
            consistent_days: 0,
            consistency_threshold_pct: "95".into(),
            avg_actual_manpower: "0".into(),
            avg_standard_manpower: "0".into(),
        }
    };
    let qc_summary = if allow_qc {
        crate::operations::qc::evaluate_line_summary(dept_id, period.start, period.end).await?
    } else {
        crate::operations::qc::LineQcSummary {
            has_data: false,
            inspections_count: 0,
            inspected_days_count: 0,
            total_inspected_qty: 0,
            actual_defect_qty: 0,
            actual_rework_qty: 0,
            defect_rate_pct: None,
            fpy_pct: None,
            rework_rate_pct: None,
            defect_score: None,
            fpy_score: None,
            rework_score: None,
            total_score: None,
            primary_stage: None,
            finishing_checked_qty: 0,
            finishing_defect_qty: 0,
            finishing_defect_pct: None,
            endline_checked_qty: 0,
            endline_defect_qty: 0,
            endline_defect_pct: None,
            endline_finishing_gap_qty: 0,
        }
    };

    let mut prod_logs = Vec::new();
    if allow_prod {
        let p_rows = db::query!(
            "SELECT l.id, l.department_id, TO_CHAR(l.record_date, 'YYYY-MM-DD') AS d, d.name AS dept_name,
                    l.style_code, l.target_output, l.actual_output,
                    l.target_per_slot, l.time_slots, l.output_source,
                    l.standard_manpower, l.actual_manpower,
                    l.standard_working_minutes, l.actual_working_minutes,
                    l.rework_qty, l.notes
             FROM line_production_records l
             INNER JOIN departments d ON d.id = l.department_id
             WHERE l.department_id = {dept_id}
               AND l.record_date >= CAST({start_str} AS date)
               AND l.record_date <= CAST({end_str} AS date)
             ORDER BY l.record_date DESC, l.id DESC
             LIMIT 500"
        )
        .select()
        .await?;
        prod_logs.reserve(p_rows.len());
        for r in p_rows {
            prod_logs.push(LineProfileProdLog {
                id: r.try_get("id")?,
                department_id: r.try_get("department_id")?,
                record_date: r.try_get("d")?,
                department_name: r.try_get("dept_name")?,
                style_code: r.try_get("style_code")?,
                target_output: r.try_get("target_output")?,
                actual_output: r.try_get("actual_output")?,
                target_per_slot: r.try_get("target_per_slot")?,
                time_slots: r.try_get("time_slots")?,
                output_source: r.try_get("output_source")?,
                standard_manpower: r.try_get("standard_manpower")?,
                actual_manpower: r.try_get("actual_manpower")?,
                standard_working_minutes: r.try_get("standard_working_minutes")?,
                actual_working_minutes: r.try_get("actual_working_minutes")?,
                rework_qty: r.try_get("rework_qty")?,
                notes: r.try_get("notes")?,
            });
        }
    }

    let mut qc_logs = Vec::new();
    if allow_qc {
        let q_rows = db::query!(
            "SELECT l.id, l.department_id, l.employee_id, e.employee_code, e.full_name AS emp_name,
                    TO_CHAR(l.inspection_date, 'YYYY-MM-DD') AS d,
                    d.name AS dept_name, l.stage, l.style_code, l.inspection_qty,
                    l.defect_qty, l.rework_qty, l.defect_category_id, dc.name AS def_name,
                    l.defect_breakdown_json, l.notes
             FROM line_qc_inspections l
             INNER JOIN departments d ON d.id = l.department_id
             LEFT JOIN employees e ON e.id = l.employee_id
             LEFT JOIN defect_categories dc ON dc.id = l.defect_category_id
             WHERE l.department_id = {dept_id}
               AND l.inspection_date >= CAST({start_str} AS date)
               AND l.inspection_date <= CAST({end_str} AS date)
             ORDER BY l.inspection_date DESC, l.id DESC
             LIMIT 500"
        )
        .select()
        .await?;
        qc_logs.reserve(q_rows.len());
        for r in q_rows {
            qc_logs.push(LineProfileQcLog {
                id: r.try_get("id")?,
                department_id: r.try_get("department_id")?,
                employee_id: r.try_get("employee_id")?,
                employee_code: r.try_get("employee_code")?,
                employee_name: r.try_get("emp_name")?,
                inspection_date: r.try_get("d")?,
                department_name: r.try_get("dept_name")?,
                stage: r.try_get("stage")?,
                style_code: r.try_get("style_code")?,
                inspection_qty: r.try_get("inspection_qty")?,
                defect_qty: r.try_get("defect_qty")?,
                rework_qty: r.try_get("rework_qty")?,
                defect_category_id: r.try_get("defect_category_id")?,
                defect_category_name: r.try_get("def_name")?,
                defect_breakdown_json: r.try_get("defect_breakdown_json")?,
                notes: r.try_get("notes")?,
            });
        }
    }

    let board = if is_qc {
        evaluate_employee_board(
            period.start,
            period.end,
            &search,
            Some(dept_id),
            None,
            query.page,
            query.detail,
            crate::operations::qc::evaluate,
        )
        .await?
    } else {
        evaluate_employee_board(
            period.start,
            period.end,
            &search,
            Some(dept_id),
            None,
            query.page,
            query.detail,
            crate::operations::production::evaluate,
        )
        .await?
    };

    let dc_rows =
        db::query!("SELECT id, code, name, severity FROM defect_categories WHERE is_active = true ORDER BY code ASC")
            .select()
            .await?;
    let mut defect_categories = Vec::with_capacity(dc_rows.len());
    for r in dc_rows {
        defect_categories.push(LineProfileDefectCategory {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            severity: r.try_get("severity")?,
        });
    }

    let prod_lines = fetch_prod_lines().await?;
    let styles = crate::operations::list_saved_styles().await?;

    Ok(laravel::inertia::render(
        "Operations/LineProfile",
        laravel::inertia::props! {
            module => module,
            canManage => can_manage,
            canViewOther => can_view_other,
            month => period.month,
            monthLabel => period.label,
            periodScope => period.scope,
            year => period.year,
            availableYears => available_years,
            activeTab => active_tab,
            filters => laravel::inertia::props! {
                search => search,
            },
            profile => profile,
            prodSummary => prod_summary,
            qcSummary => qc_summary,
            prodLogs => prod_logs,
            qcLogs => qc_logs,
            board => board,
            prodLines => prod_lines,
            defectCategories => defect_categories,
            styles => styles,
        },
    ))
}
