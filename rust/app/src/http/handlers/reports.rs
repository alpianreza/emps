use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::Response;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde::Serialize;
use serde_json::json;

use crate::http::handlers::op_common::fetch_org_options;
use crate::models::{ROLE_SUPER_ADMIN, User};
use crate::scoring::reporting;
use crate::storage_compat;

#[laravel::query]
pub struct ReportFilterQuery {
    pub period_id: Option<i64>,
    pub department_id: Option<i64>,
    pub basis: Option<String>,
    pub employee_id: Option<i64>,
}

#[derive(Serialize)]
struct PeriodItem {
    id: i64,
    code: String,
    name: String,
    start_date: String,
    end_date: String,
}

#[derive(Serialize)]
struct EmployeeSelectOption {
    id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
}

fn binary_download_response(filename: &str, bytes: Vec<u8>, mime: &str) -> Response {
    let safe_name = storage_compat::sanitize_download_name(filename, "report.bin");
    Response::new(bytes)
        .with_header("content-type", mime)
        .with_header("content-disposition", format!("attachment; filename=\"{safe_name}\""))
        .with_header("x-content-type-options", "nosniff")
        .with_header("cache-control", "no-store")
}

async fn require_any_permission(user: &User, perms: &[&str]) -> laravel::Result<()> {
    for perm in perms {
        if user.can(perm).await? {
            return Ok(());
        }
    }
    Err(laravel::abort(403))
}

async fn actor_display_label(user: &User) -> laravel::Result<String> {
    let roles = user.roles().await?;
    let primary = roles.first().map(String::as_str).unwrap_or("User");
    Ok(format!("{} ({primary})", user.name))
}

async fn resolve_period_id_or_404(raw_id: Option<i64>) -> laravel::Result<i64> {
    match reporting::resolve_period_header(raw_id).await? {
        Some(p) => Ok(p.id),
        None => Err(laravel::abort(404)),
    }
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<ReportFilterQuery>,
) -> laravel::Result<Page> {
    user.require_permission("reports.view").await?;
    let can_export = user.can("reports.export").await?;

    let p_rows = db::query!(
        "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str
         FROM assessment_periods ORDER BY end_date DESC, id DESC"
    )
    .select()
    .await?;
    let mut periods = Vec::with_capacity(p_rows.len());
    for r in p_rows {
        periods.push(PeriodItem {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            start_date: r.try_get("s_str")?,
            end_date: r.try_get("e_str")?,
        });
    }

    let selected_period_id = query
        .period_id
        .and_then(|id| periods.iter().any(|p| p.id == id).then_some(id))
        .or_else(|| periods.first().map(|p| p.id));
    let dept_filter = query.department_id;
    let basis = if query.basis.as_deref() == Some("period") {
        "period".to_string()
    } else {
        "cumulative".to_string()
    };

    let (depts, _, _) = fetch_org_options().await?;

    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, e.department_id,
                COALESCE(d.name, '—') AS dept_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({dept_filter} AS bigint) IS NULL OR e.department_id = CAST({dept_filter} AS bigint))
         ORDER BY e.full_name ASC
         LIMIT 50"
    )
    .select()
    .await?;
    let mut employees = Vec::with_capacity(emp_rows.len());
    for r in emp_rows {
        employees.push(EmployeeSelectOption {
            id: r.try_get("id")?,
            employee_code: r.try_get("employee_code")?,
            full_name: r.try_get("full_name")?,
            department_name: r.try_get("dept_name")?,
        });
    }

    let selected_employee_id = query.employee_id.or_else(|| employees.first().map(|e| e.id));
    let selected_employee_label: Option<String> = if let Some(seid) = selected_employee_id {
        db::query!(
            "SELECT CONCAT(full_name, ' (', employee_code, ')')
             FROM employees WHERE id = {seid} AND deleted_at IS NULL LIMIT 1"
        )
        .scalar()
        .await?
    } else {
        None
    };

    let mut complete_count = 0usize;
    let mut pending_count = 0usize;
    let mut eligible_count = 0i64;
    let mut snapshot_count = 0i64;

    if let Some(spid) = selected_period_id {
        let res_rows = db::query!(
            "SELECT department_id_at_period, completeness_status
             FROM assessment_results WHERE assessment_period_id = {spid}"
        )
        .select()
        .await?;
        for r in res_rows {
            let did: i64 = r.try_get("department_id_at_period")?;
            if let Some(df) = dept_filter
                && did != df
            {
                continue;
            }
            let cs: String = r.try_get("completeness_status")?;
            if cs == "complete" {
                complete_count += 1;
            } else {
                pending_count += 1;
            }
        }

        eligible_count = db::query!(
            "SELECT COUNT(*) FROM kartap_recommendations kr
             INNER JOIN employees e ON e.id = kr.employee_id
             WHERE kr.assessment_period_id = {spid}
               AND kr.eligibility_passed = true
               AND (CAST({dept_filter} AS bigint) IS NULL OR e.department_id = CAST({dept_filter} AS bigint))"
        )
        .scalar()
        .await?
        .unwrap_or(0);

        snapshot_count = db::query!(
            "SELECT COUNT(*) FROM assessment_snapshots sn
             INNER JOIN assessment_results r ON r.id = sn.assessment_result_id
             WHERE sn.assessment_period_id = {spid}
               AND (CAST({dept_filter} AS bigint) IS NULL OR r.department_id_at_period = CAST({dept_filter} AS bigint))"
        )
        .scalar()
        .await?
        .unwrap_or(0);
    }

    Ok(inertia::render(
        "Reports/Center",
        props! {
            canExport => can_export,
            periods => periods,
            selectedPeriodId => selected_period_id,
            departments => depts,
            selectedDepartmentId => dept_filter,
            rankingBasis => basis,
            employees => employees,
            selectedEmployeeId => selected_employee_id,
            selectedEmployeeLabel => selected_employee_label,
            stats => json!({
                "complete_count": complete_count,
                "pending_count": pending_count,
                "eligible_count": eligible_count,
                "snapshot_count": snapshot_count,
            }),
        },
    ))
}

pub async fn employee_dossier_pdf(
    Authenticated(user): Authenticated<User>,
    Params(employee_id): Params<i64>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    let is_self = user.employee_id == Some(employee_id);
    if !is_self {
        let can_view = user.has_role(ROLE_SUPER_ADMIN).await?
            || user.can("reports.export").await?
            || (user.can("reports.view").await? && user.can("employees.view-any").await?);
        if !can_view {
            return Err(laravel::abort(403));
        }
    }

    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_employee_dossier_pdf(
        employee_id,
        query.period_id,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    Ok(binary_download_response(&filename, bytes, "application/pdf"))
}

pub async fn period_scoring(
    Authenticated(user): Authenticated<User>,
    Params(format): Params<String>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    user.require_permission("scoring.view").await?;
    if !matches!(format.as_str(), "pdf" | "xlsx") {
        return Err(laravel::abort(404));
    }
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_period_scoring(
        period_id,
        query.department_id,
        &format,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    let mime = if format == "pdf" {
        "application/pdf"
    } else {
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    };
    Ok(binary_download_response(&filename, bytes, mime))
}

pub async fn permanent_recommendations(
    Authenticated(user): Authenticated<User>,
    Params(format): Params<String>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    user.require_permission("kartap.view").await?;
    if !matches!(format.as_str(), "pdf" | "xlsx") {
        return Err(laravel::abort(404));
    }
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_permanent_recommendations(
        period_id,
        query.department_id,
        &format,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    let mime = if format == "pdf" {
        "application/pdf"
    } else {
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    };
    Ok(binary_download_response(&filename, bytes, mime))
}

pub async fn employee_ranking(
    Authenticated(user): Authenticated<User>,
    Params(format): Params<String>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    user.require_permission("ranking.view").await?;
    if !matches!(format.as_str(), "pdf" | "xlsx") {
        return Err(laravel::abort(404));
    }
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let basis = query.basis.as_deref().unwrap_or("cumulative");
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_employee_ranking(
        period_id,
        query.department_id,
        basis,
        &format,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    let mime = if format == "pdf" {
        "application/pdf"
    } else {
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    };
    Ok(binary_download_response(&filename, bytes, mime))
}

pub async fn historical_performance(
    Authenticated(user): Authenticated<User>,
    Params(format): Params<String>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    user.require_permission("scoring.view").await?;
    if !matches!(format.as_str(), "pdf" | "xlsx") {
        return Err(laravel::abort(404));
    }
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_historical_performance(
        query.department_id,
        &format,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    let mime = if format == "pdf" {
        "application/pdf"
    } else {
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
    };
    Ok(binary_download_response(&filename, bytes, mime))
}

pub async fn hrd_summary_xlsx(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    require_any_permission(&user, &["hrd.view", "scoring.view"]).await?;
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_hrd_summary_xlsx(
        period_id,
        query.department_id,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    Ok(binary_download_response(
        &filename,
        bytes,
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    ))
}

pub async fn production_smv_xlsx(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    require_any_permission(&user, &["production.view", "scoring.view"]).await?;
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_production_smv_xlsx(
        period_id,
        query.department_id,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    Ok(binary_download_response(
        &filename,
        bytes,
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    ))
}

pub async fn qc_defect_xlsx(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    require_any_permission(&user, &["qc.view", "scoring.view"]).await?;
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_qc_defect_xlsx(
        period_id,
        query.department_id,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    Ok(binary_download_response(
        &filename,
        bytes,
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    ))
}

pub async fn ie_hse_five_s_xlsx(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<ReportFilterQuery>,
    request: Request,
) -> laravel::Result<Response> {
    user.require_permission("reports.export").await?;
    require_any_permission(&user, &["ie.view", "hse.view", "five-s.view", "scoring.view"]).await?;
    let period_id = resolve_period_id_or_404(query.period_id).await?;
    let actor_label = actor_display_label(&user).await?;
    let (filename, bytes) = reporting::export_ie_hse_five_s_xlsx(
        period_id,
        query.department_id,
        &actor_label,
        Some(user.id),
        Some(&request),
    )
    .await?;
    Ok(binary_download_response(
        &filename,
        bytes,
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    ))
}
