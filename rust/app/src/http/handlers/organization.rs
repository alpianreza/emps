use laravel::auth::Authenticated;
use laravel::db;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde::Serialize;

use crate::models::User;
use crate::organization::{self, DepartmentPayload, PositionPayload, SectionPayload, WorkLocationPayload};

#[laravel::query]
pub struct OrgIndexQuery {
    tab: Option<String>,
    search: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveDepartmentInput {
    id: Option<i64>,
    #[validate(required, max_length(30))]
    code: String,
    #[validate(required, max_length(120))]
    name: String,
    parent_id: Option<i64>,
    description: Option<String>,
    #[serde(default)]
    is_active: bool,
    reason: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveSectionInput {
    id: Option<i64>,
    #[validate(required, min_value(1))]
    department_id: i64,
    #[validate(required, max_length(30))]
    code: String,
    #[validate(required, max_length(120))]
    name: String,
    description: Option<String>,
    #[serde(default)]
    is_active: bool,
    reason: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SavePositionInput {
    id: Option<i64>,
    #[validate(required, min_value(1))]
    department_id: i64,
    section_id: Option<i64>,
    #[validate(required, max_length(40))]
    code: String,
    #[validate(required, max_length(120))]
    name: String,
    #[validate(min_value(1), max_value(10))]
    level: Option<i16>,
    #[validate(required, max_length(40))]
    job_family: String,
    description: Option<String>,
    #[serde(default)]
    is_active: bool,
    reason: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveLocationInput {
    id: Option<i64>,
    #[validate(required, max_length(30))]
    code: String,
    #[validate(required, max_length(120))]
    name: String,
    address: Option<String>,
    city: Option<String>,
    #[serde(default)]
    is_active: bool,
    reason: Option<String>,
}

#[derive(Serialize)]
struct DepartmentRow {
    id: i64,
    code: String,
    name: String,
    parent_id: Option<i64>,
    parent_name: Option<String>,
    description: Option<String>,
    is_active: bool,
    active_employees_count: i64,
}

#[derive(Serialize)]
struct SectionRow {
    id: i64,
    department_id: i64,
    department_name: String,
    code: String,
    name: String,
    description: Option<String>,
    is_active: bool,
    active_employees_count: i64,
}

#[derive(Serialize)]
struct PositionRow {
    id: i64,
    department_id: i64,
    department_name: String,
    section_id: Option<i64>,
    section_name: Option<String>,
    code: String,
    name: String,
    level: i16,
    job_family: String,
    description: Option<String>,
    is_active: bool,
    active_employees_count: i64,
}

#[derive(Serialize)]
struct WorkLocationRow {
    id: i64,
    code: String,
    name: String,
    address: Option<String>,
    city: Option<String>,
    is_active: bool,
    active_employees_count: i64,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OrgIndexQuery>,
) -> laravel::Result<Page> {
    user.require_permission("organization.view").await?;
    let can_manage = user.can("organization.manage").await?;

    let active_tab = match query.tab.as_deref().unwrap_or("departments") {
        t @ ("departments" | "sections" | "positions" | "locations") => t.to_string(),
        _ => "departments".to_string(),
    };
    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };

    let dept_rows = db::query!(
        "SELECT d.id, d.code, d.name, d.parent_id, p.name AS parent_name, d.description, d.is_active,
                COALESCE(ec.cnt, 0) AS emp_cnt
         FROM departments d
         LEFT JOIN departments p ON p.id = d.parent_id
         LEFT JOIN (
             SELECT department_id, COUNT(*) AS cnt
             FROM employees
             WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation')
             GROUP BY department_id
         ) ec ON ec.department_id = d.id
         WHERE CAST({search_like} AS text) IS NULL OR d.name ILIKE {search_like} OR d.code ILIKE {search_like}
         ORDER BY d.is_active DESC, d.name ASC"
    )
    .select()
    .await?;

    let mut departments = Vec::with_capacity(dept_rows.len());
    for row in dept_rows {
        departments.push(DepartmentRow {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            parent_id: row.try_get("parent_id")?,
            parent_name: row.try_get("parent_name")?,
            description: row.try_get("description")?,
            is_active: row.try_get("is_active")?,
            active_employees_count: row.try_get("emp_cnt")?,
        });
    }

    let sec_rows = db::query!(
        "SELECT s.id, s.department_id, COALESCE(d.name, '-') AS dept_name, s.code, s.name, s.description, s.is_active,
                COALESCE(ec.cnt, 0) AS emp_cnt
         FROM sections s
         LEFT JOIN departments d ON d.id = s.department_id
         LEFT JOIN (
             SELECT section_id, COUNT(*) AS cnt
             FROM employees
             WHERE section_id IS NOT NULL AND deleted_at IS NULL AND employment_status IN ('active', 'probation')
             GROUP BY section_id
         ) ec ON ec.section_id = s.id
         WHERE CAST({search_like} AS text) IS NULL OR s.name ILIKE {search_like} OR s.code ILIKE {search_like} OR d.name ILIKE {search_like}
         ORDER BY d.name ASC, s.name ASC"
    )
    .select()
    .await?;

    let mut sections = Vec::with_capacity(sec_rows.len());
    for row in sec_rows {
        sections.push(SectionRow {
            id: row.try_get("id")?,
            department_id: row.try_get("department_id")?,
            department_name: row.try_get("dept_name")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            description: row.try_get("description")?,
            is_active: row.try_get("is_active")?,
            active_employees_count: row.try_get("emp_cnt")?,
        });
    }

    let pos_rows = db::query!(
        "SELECT pos.id, pos.department_id, COALESCE(d.name, '-') AS dept_name,
                pos.section_id, s.name AS sec_name, pos.code, pos.name, pos.level,
                pos.job_family, pos.description, pos.is_active,
                COALESCE(ec.cnt, 0) AS emp_cnt
         FROM positions pos
         LEFT JOIN departments d ON d.id = pos.department_id
         LEFT JOIN sections s ON s.id = pos.section_id
         LEFT JOIN (
             SELECT position_id, COUNT(*) AS cnt
             FROM employees
             WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation')
             GROUP BY position_id
         ) ec ON ec.position_id = pos.id
         WHERE CAST({search_like} AS text) IS NULL OR pos.name ILIKE {search_like} OR pos.code ILIKE {search_like} OR pos.job_family ILIKE {search_like} OR d.name ILIKE {search_like}
         ORDER BY d.name ASC, pos.level DESC, pos.name ASC"
    )
    .select()
    .await?;

    let mut positions = Vec::with_capacity(pos_rows.len());
    for row in pos_rows {
        positions.push(PositionRow {
            id: row.try_get("id")?,
            department_id: row.try_get("department_id")?,
            department_name: row.try_get("dept_name")?,
            section_id: row.try_get("section_id")?,
            section_name: row.try_get("sec_name")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            level: row.try_get("level")?,
            job_family: row.try_get("job_family")?,
            description: row.try_get("description")?,
            is_active: row.try_get("is_active")?,
            active_employees_count: row.try_get("emp_cnt")?,
        });
    }

    let loc_rows = db::query!(
        "SELECT w.id, w.code, w.name, w.address, w.city, w.is_active,
                COALESCE(ec.cnt, 0) AS emp_cnt
         FROM work_locations w
         LEFT JOIN (
             SELECT work_location_id, COUNT(*) AS cnt
             FROM employees
             WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation')
             GROUP BY work_location_id
         ) ec ON ec.work_location_id = w.id
         WHERE CAST({search_like} AS text) IS NULL OR w.name ILIKE {search_like} OR w.code ILIKE {search_like} OR w.city ILIKE {search_like}
         ORDER BY w.is_active DESC, w.name ASC"
    )
    .select()
    .await?;

    let mut locations = Vec::with_capacity(loc_rows.len());
    for row in loc_rows {
        locations.push(WorkLocationRow {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            address: row.try_get("address")?,
            city: row.try_get("city")?,
            is_active: row.try_get("is_active")?,
            active_employees_count: row.try_get("emp_cnt")?,
        });
    }

    Ok(inertia::render(
        "Organization/Index",
        props! {
            canManage => can_manage,
            filters => props! {
                tab => active_tab,
                search => search,
            },
            departments => departments,
            sections => sections,
            positions => positions,
            locations => locations,
        },
    ))
}

pub async fn save_department(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let form: SaveDepartmentInput = request.validate().await?;
    let is_new = form.id.is_none();
    let reason = form
        .reason
        .unwrap_or_else(|| "Pengelolaan master departemen".to_string());

    organization::save_department(
        DepartmentPayload {
            id: form.id,
            code: form.code,
            name: form.name,
            parent_id: form.parent_id,
            description: form.description,
            is_active: form.is_active,
        },
        &reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        if is_new {
            "Departemen berhasil ditambahkan."
        } else {
            "Departemen berhasil diperbarui."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn toggle_department(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let now_active =
        organization::toggle_department_status(id, "Perubahan status aktif departemen", Some(user.id), Some(&request))
            .await?;
    inertia::flash(
        "toast",
        if now_active {
            "Departemen diaktifkan."
        } else {
            "Departemen dinonaktifkan."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn save_section(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let form: SaveSectionInput = request.validate().await?;
    let is_new = form.id.is_none();
    let reason = form
        .reason
        .unwrap_or_else(|| "Pengelolaan master bagian / section".to_string());

    organization::save_section(
        SectionPayload {
            id: form.id,
            department_id: form.department_id,
            code: form.code,
            name: form.name,
            description: form.description,
            is_active: form.is_active,
        },
        &reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        if is_new {
            "Bagian berhasil ditambahkan."
        } else {
            "Bagian berhasil diperbarui."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn toggle_section(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let now_active =
        organization::toggle_section_status(id, "Perubahan status aktif bagian", Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        if now_active {
            "Bagian diaktifkan."
        } else {
            "Bagian dinonaktifkan."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn save_position(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let form: SavePositionInput = request.validate().await?;
    let is_new = form.id.is_none();
    let reason = form.reason.unwrap_or_else(|| "Pengelolaan master jabatan".to_string());

    organization::save_position(
        PositionPayload {
            id: form.id,
            department_id: form.department_id,
            section_id: form.section_id,
            code: form.code,
            name: form.name,
            level: form.level.unwrap_or(1),
            job_family: form.job_family,
            description: form.description,
            is_active: form.is_active,
        },
        &reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        if is_new {
            "Jabatan berhasil ditambahkan."
        } else {
            "Jabatan berhasil diperbarui."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn toggle_position(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let now_active =
        organization::toggle_position_status(id, "Perubahan status aktif jabatan", Some(user.id), Some(&request))
            .await?;
    inertia::flash(
        "toast",
        if now_active {
            "Jabatan diaktifkan."
        } else {
            "Jabatan dinonaktifkan."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn save_location(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let form: SaveLocationInput = request.validate().await?;
    let is_new = form.id.is_none();
    let reason = form.reason.unwrap_or_else(|| "Pengelolaan lokasi kerja".to_string());

    organization::save_work_location(
        WorkLocationPayload {
            id: form.id,
            code: form.code,
            name: form.name,
            address: form.address,
            city: form.city,
            is_active: form.is_active,
        },
        &reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        if is_new {
            "Lokasi kerja berhasil ditambahkan."
        } else {
            "Lokasi kerja berhasil diperbarui."
        },
    )?;
    Ok(Redirect::back())
}

pub async fn toggle_location(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("organization.manage").await?;
    let now_active = organization::toggle_work_location_status(
        id,
        "Perubahan status aktif lokasi kerja",
        Some(user.id),
        Some(&request),
    )
    .await?;
    inertia::flash(
        "toast",
        if now_active {
            "Lokasi kerja diaktifkan."
        } else {
            "Lokasi kerja dinonaktifkan."
        },
    )?;
    Ok(Redirect::back())
}
