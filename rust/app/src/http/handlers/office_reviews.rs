use laravel::auth::Authenticated;
use laravel::db;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde::Serialize;

use crate::hrd::scoring::{format_e2, parse_e2};
use crate::http::handlers::op_common::{OP_PER_PAGE, OpDepartmentOption, parse_ymd, resolve_month};
use crate::models::User;
use crate::operations::office_review::{self, SaveOfficeReviewPayload};

#[laravel::query]
pub struct OfficeReviewFilterQuery {
    pub month: Option<String>,
    pub department_id: Option<i64>,
    pub search: Option<String>,
    pub status: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    pub page: i64,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveOfficeReviewInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    review_month: String,
    #[validate(required)]
    review_date: String,
    #[validate(required)]
    task_timeliness_score: String,
    #[validate(required)]
    work_quality_score: String,
    #[validate(required)]
    initiative_teamwork_score: String,
    notes: Option<String>,
}

#[derive(Serialize)]
struct OfficeReviewBoardRow {
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_id: i64,
    department_name: String,
    position_name: String,
    employment_status: String,
    review_id: Option<i64>,
    review_date: Option<String>,
    task_timeliness_score: Option<String>,
    work_quality_score: Option<String>,
    initiative_teamwork_score: Option<String>,
    total_score: Option<String>,
    notes: Option<String>,
    reviewer_name: Option<String>,
}

async fn require_office_review_view(user: &User) -> laravel::Result<()> {
    for perm in ["hrd.view", "production.view", "scoring.view"] {
        if user.can(perm).await? {
            return Ok(());
        }
    }
    Err(laravel::abort(403))
}

async fn can_manage_office_reviews(user: &User) -> laravel::Result<bool> {
    for perm in ["hrd.manage", "production.manage", "scoring.run"] {
        if user.can(perm).await? {
            return Ok(true);
        }
    }
    Ok(false)
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OfficeReviewFilterQuery>,
) -> laravel::Result<Page> {
    require_office_review_view(&user).await?;
    let can_manage = can_manage_office_reviews(&user).await?;

    let (ym, _start, _end, month_label) = resolve_month(query.month.as_deref());
    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let status_filter = match query.status.as_deref() {
        Some("reviewed") => "reviewed",
        Some("pending") => "pending",
        _ => "all",
    };

    // Non-production / Office / Support departments (excluding factory production lines,
    // and excluding QC Operators `POS-QC-OPERATOR` who are evaluated via `/qc?tab=operators` DHU).
    let dept_rows = db::query!(
        "SELECT d.id, d.code, d.name
         FROM departments d
         WHERE d.is_active = true
           AND d.code NOT IN ('PROD', 'CUT', 'PCK', 'IRN', 'FIN', 'WSH', 'AWSH', 'SMP')
           AND d.code NOT LIKE 'SEW-%'
           AND EXISTS (
               SELECT 1 FROM employees e
               LEFT JOIN positions p ON p.id = e.position_id
               WHERE e.department_id = d.id
                 AND e.deleted_at IS NULL
                 AND e.employment_status IN ('active', 'probation')
                 AND NOT (
                     UPPER(d.code) = 'QC'
                     AND (
                         UPPER(COALESCE(p.code, '')) = 'POS-QC-OPERATOR'
                         OR LOWER(TRIM(COALESCE(p.name, ''))) IN ('operator', 'operator qc', 'qc operator')
                     )
                 )
           )
         ORDER BY d.name ASC"
    )
    .select()
    .await?;

    let mut departments = Vec::with_capacity(dept_rows.len());
    let mut non_prod_dept_ids = Vec::with_capacity(dept_rows.len());
    for r in dept_rows {
        let did: i64 = r.try_get("id")?;
        non_prod_dept_ids.push(did);
        departments.push(OpDepartmentOption {
            id: did,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    let dept_ids_json = serde_json::to_string(&non_prod_dept_ids)?;
    let filter_dept = query.department_id;
    let st_filter = status_filter.to_string();

    // Summary stats across filtered non-production scope (ignoring status filter)
    let stats_row = db::query!(
        "SELECT COUNT(*) AS total_emp,
                COUNT(r.id) AS reviewed_cnt,
                AVG(r.total_score)::numeric(6,2)::text AS avg_score
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN office_performance_reviews r
           ON r.employee_id = e.id AND r.review_month = {ym} AND r.status = 'verified'
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND e.department_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({dept_ids_json} AS jsonb)))
           AND NOT (
               UPPER(COALESCE(d.code, '')) = 'QC'
               AND (
                   UPPER(COALESCE(p.code, '')) = 'POS-QC-OPERATOR'
                   OR LOWER(TRIM(COALESCE(p.name, ''))) IN ('operator', 'operator qc', 'qc operator')
               )
           )
           AND (CAST({filter_dept} AS bigint) IS NULL OR e.department_id = CAST({filter_dept} AS bigint))
           AND (
               CAST({search_like} AS text) IS NULL
               OR e.full_name ILIKE {search_like}
               OR e.employee_code ILIKE {search_like}
           )"
    )
    .select_one()
    .await?;

    let total_employees: i64 = stats_row
        .as_ref()
        .map(|r| r.try_get("total_emp"))
        .transpose()?
        .unwrap_or(0);
    let reviewed_count: i64 = stats_row
        .as_ref()
        .map(|r| r.try_get("reviewed_cnt"))
        .transpose()?
        .unwrap_or(0);
    let pending_count = (total_employees - reviewed_count).max(0);
    let avg_score: Option<String> = stats_row
        .as_ref()
        .map(|r| r.try_get::<Option<String>>("avg_score"))
        .transpose()?
        .flatten()
        .map(|s| format_e2(parse_e2(&s)));

    let filtered_total: i64 = db::query!(
        "SELECT COUNT(*)
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN office_performance_reviews r
           ON r.employee_id = e.id AND r.review_month = {ym} AND r.status = 'verified'
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND e.department_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({dept_ids_json} AS jsonb)))
           AND NOT (
               UPPER(COALESCE(d.code, '')) = 'QC'
               AND (
                   UPPER(COALESCE(p.code, '')) = 'POS-QC-OPERATOR'
                   OR LOWER(TRIM(COALESCE(p.name, ''))) IN ('operator', 'operator qc', 'qc operator')
               )
           )
           AND (CAST({filter_dept} AS bigint) IS NULL OR e.department_id = CAST({filter_dept} AS bigint))
           AND (
               CAST({search_like} AS text) IS NULL
               OR e.full_name ILIKE {search_like}
               OR e.employee_code ILIKE {search_like}
           )
           AND (
               {st_filter} = 'all'
               OR ({st_filter} = 'reviewed' AND r.id IS NOT NULL)
               OR ({st_filter} = 'pending' AND r.id IS NULL)
           )"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let last_page = ((filtered_total + OP_PER_PAGE - 1) / OP_PER_PAGE).max(1);
    let safe_page = query.page.min(last_page).max(1);
    let offset = (safe_page - 1) * OP_PER_PAGE;

    let rows_db = db::query!(
        "SELECT e.id AS emp_id, e.employee_code, e.full_name, e.department_id,
                COALESCE(d.name, '-') AS dept_name,
                COALESCE(p.name, '-') AS pos_name,
                e.employment_status,
                r.id AS review_id,
                TO_CHAR(r.review_date, 'YYYY-MM-DD') AS review_date,
                CAST(r.task_timeliness_score AS text) AS t_s,
                CAST(r.work_quality_score AS text) AS q_s,
                CAST(r.initiative_teamwork_score AS text) AS i_s,
                CAST(r.total_score AS text) AS total_s,
                r.notes,
                u.name AS reviewer_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN office_performance_reviews r
           ON r.employee_id = e.id AND r.review_month = {ym} AND r.status = 'verified'
         LEFT JOIN users u ON u.id = r.reviewer_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND e.department_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({dept_ids_json} AS jsonb)))
           AND NOT (
               UPPER(COALESCE(d.code, '')) = 'QC'
               AND (
                   UPPER(COALESCE(p.code, '')) = 'POS-QC-OPERATOR'
                   OR LOWER(TRIM(COALESCE(p.name, ''))) IN ('operator', 'operator qc', 'qc operator')
               )
           )
           AND (CAST({filter_dept} AS bigint) IS NULL OR e.department_id = CAST({filter_dept} AS bigint))
           AND (
               CAST({search_like} AS text) IS NULL
               OR e.full_name ILIKE {search_like}
               OR e.employee_code ILIKE {search_like}
           )
           AND (
               {st_filter} = 'all'
               OR ({st_filter} = 'reviewed' AND r.id IS NOT NULL)
               OR ({st_filter} = 'pending' AND r.id IS NULL)
           )
         ORDER BY (r.id IS NULL) DESC, d.name ASC, e.full_name ASC
         LIMIT {OP_PER_PAGE} OFFSET {offset}"
    )
    .select()
    .await?;

    let mut rows = Vec::with_capacity(rows_db.len());
    for r in rows_db {
        rows.push(OfficeReviewBoardRow {
            employee_id: r.try_get("emp_id")?,
            employee_code: r.try_get("employee_code")?,
            full_name: r.try_get("full_name")?,
            department_id: r.try_get("department_id")?,
            department_name: r.try_get("dept_name")?,
            position_name: r.try_get("pos_name")?,
            employment_status: r.try_get("employment_status")?,
            review_id: r.try_get("review_id")?,
            review_date: r.try_get("review_date")?,
            task_timeliness_score: r.try_get::<Option<String>>("t_s")?.map(|s| format_e2(parse_e2(&s))),
            work_quality_score: r.try_get::<Option<String>>("q_s")?.map(|s| format_e2(parse_e2(&s))),
            initiative_teamwork_score: r.try_get::<Option<String>>("i_s")?.map(|s| format_e2(parse_e2(&s))),
            total_score: r.try_get::<Option<String>>("total_s")?.map(|s| format_e2(parse_e2(&s))),
            notes: r.try_get("notes")?,
            reviewer_name: r.try_get("reviewer_name")?,
        });
    }

    Ok(inertia::render(
        "Operations/OfficeReviews",
        props! {
            canManage => can_manage,
            month => ym,
            monthLabel => month_label,
            filters => props! {
                search => search,
                departmentId => filter_dept,
                status => status_filter,
            },
            stats => props! {
                totalEmployees => total_employees,
                reviewedCount => reviewed_count,
                pendingCount => pending_count,
                avgScore => avg_score,
            },
            rows => rows,
            page => safe_page,
            lastPage => last_page,
            total => filtered_total,
            departments => departments,
        },
    ))
}

pub async fn store(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    if !can_manage_office_reviews(&user).await? {
        return Err(laravel::abort(403));
    }
    let form: SaveOfficeReviewInput = request.validate().await?;
    let review_date = parse_ymd(&form.review_date, "review_date")?;

    let saved = office_review::save_office_review(
        SaveOfficeReviewPayload {
            employee_id: form.employee_id,
            review_month: form.review_month,
            review_date,
            task_timeliness_score: form.task_timeliness_score,
            work_quality_score: form.work_quality_score,
            initiative_teamwork_score: form.initiative_teamwork_score,
            notes: form.notes,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Penilaian kinerja Office berhasil disimpan (Skor Total: {}).", saved.total_score),
    )?;
    Ok(Redirect::back())
}

pub async fn destroy(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    if !can_manage_office_reviews(&user).await? {
        return Err(laravel::abort(403));
    }
    office_review::delete_office_review(id, Some(user.id), Some(&request)).await?;
    inertia::flash("toast", "Penilaian kinerja Office berhasil dihapus.")?;
    Ok(Redirect::back())
}
