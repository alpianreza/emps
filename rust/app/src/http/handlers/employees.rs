use chrono::NaiveDate;
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::UploadedFile;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;

use crate::employee::masterlist_import;
use crate::employee::{
    self, CreateEmployeePayload, EmploymentStatus, EmploymentType, MovementType, PickerEmployeeOption,
    RecordMovementPayload, UpdateEmployeeProfilePayload,
};
use crate::models::User;

const PER_PAGE: i64 = 15;

#[laravel::query]
pub struct EmployeesIndexQuery {
    search: Option<String>,
    department_id: Option<i64>,
    status: Option<String>,
    employment_type: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    page: i64,
}

#[laravel::query]
pub struct EmployeeSearchQuery {
    q: Option<String>,
    #[default = 15]
    #[validate(min_value(1), max_value(50))]
    limit: i64,
}

#[laravel::query]
pub struct HistoryQuery {
    search: Option<String>,
    department_id: Option<i64>,
    movement_type: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    page: i64,
}

#[laravel::input]
#[validate(authenticated)]
pub struct CreateEmployeeInput {
    #[validate(required, max_length(30))]
    employee_code: String,
    #[validate(required, max_length(32))]
    nik: String,
    #[validate(required, max_length(150))]
    full_name: String,
    #[validate(required, max_length(1))]
    gender: String,
    #[validate(required)]
    join_date: String,
    #[validate(required, min_value(1))]
    department_id: i64,
    section_id: Option<i64>,
    #[validate(required, min_value(1))]
    position_id: i64,
    #[validate(required, min_value(1))]
    work_location_id: i64,
    #[validate(required)]
    employment_type: String,
    employment_status: Option<String>,
    contract_start: Option<String>,
    contract_end: Option<String>,
    supervisor_id: Option<i64>,
    email: Option<String>,
    phone: Option<String>,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct UpdateProfileInput {
    #[validate(required, max_length(30))]
    employee_code: String,
    #[validate(required, max_length(32))]
    nik: String,
    #[validate(required, max_length(150))]
    full_name: String,
    #[validate(required, max_length(1))]
    gender: String,
    #[validate(required)]
    join_date: String,
    email: Option<String>,
    phone: Option<String>,
    notes: Option<String>,
    reason: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct RecordMovementInput {
    #[validate(required)]
    movement_type: String,
    #[validate(required)]
    effective_date: String,
    to_department_id: Option<i64>,
    to_section_id: Option<i64>,
    to_position_id: Option<i64>,
    to_work_location_id: Option<i64>,
    to_employment_status: Option<String>,
    to_employment_type: Option<String>,
    to_supervisor_id: Option<i64>,
    decree_number: Option<String>,
    #[validate(required, min_length(5), max_length(500))]
    reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct MasterlistUploadInput {
    #[validate(required, extensions("xlsx", "xls"), max_kilobytes(20480))]
    masterlist_file: UploadedFile,
    #[serde(default)]
    include_exited: bool,
}

#[derive(Serialize)]
struct SimpleOption {
    id: i64,
    code: String,
    name: String,
    department_id: Option<i64>,
}

#[derive(Serialize)]
struct EmployeeRow {
    id: i64,
    employee_code: String,
    nik: Option<String>,
    full_name: String,
    gender: String,
    join_date: String,
    department_id: i64,
    department_name: String,
    section_id: Option<i64>,
    section_name: Option<String>,
    position_id: i64,
    position_name: String,
    work_location_id: i64,
    work_location_name: String,
    supervisor_id: Option<i64>,
    supervisor_label: Option<String>,
    employment_type: String,
    employment_type_label: String,
    employment_status: String,
    employment_status_label: String,
    contract_start: Option<String>,
    contract_end: Option<String>,
    email: Option<String>,
    phone: Option<String>,
    notes: Option<String>,
}

#[derive(Serialize)]
struct MovementHistoryRow {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    movement_type: String,
    movement_type_label: String,
    effective_date: String,
    end_date: Option<String>,
    from_department_name: Option<String>,
    to_department_name: String,
    from_position_name: Option<String>,
    to_position_name: String,
    from_employment_type: Option<String>,
    to_employment_type: String,
    to_employment_type_label: String,
    to_employment_status: String,
    to_employment_status_label: String,
    decree_number: Option<String>,
    reason: String,
}

#[derive(Serialize)]
struct EmployeeStats {
    total: i64,
    active: i64,
    pkwt: i64,
    pkwtt: i64,
    exited: i64,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<EmployeesIndexQuery>,
) -> laravel::Result<Page> {
    user.require_permission("employees.view-any").await?;
    let can_create = user.can("employees.create").await?;
    let can_update = user.can("employees.update").await?;
    let can_record_movement = user.can("movements.create").await?;

    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let dept_id = query.department_id;
    let status_filter = query.status.filter(|s| EmploymentStatus::from_db(s).is_some());
    let type_filter = query.employment_type.filter(|t| EmploymentType::from_db(t).is_some());
    let page = query.page.max(1);
    let offset = (page - 1) * PER_PAGE;

    // Summary stats
    let stat_row = db::query!(
        "SELECT
            COUNT(*) AS total,
            COUNT(*) FILTER (WHERE employment_status IN ('active', 'probation')) AS active_cnt,
            COUNT(*) FILTER (WHERE employment_status IN ('active', 'probation') AND employment_type = 'pkwt') AS pkwt_cnt,
            COUNT(*) FILTER (WHERE employment_status IN ('active', 'probation') AND employment_type = 'pkwtt') AS pkwtt_cnt,
            COUNT(*) FILTER (WHERE employment_status IN ('resigned', 'terminated', 'retired')) AS exited_cnt
         FROM employees
         WHERE deleted_at IS NULL"
    )
    .select_one()
    .await?
    .expect("aggregate row");

    let stats = EmployeeStats {
        total: stat_row.try_get("total")?,
        active: stat_row.try_get("active_cnt")?,
        pkwt: stat_row.try_get("pkwt_cnt")?,
        pkwtt: stat_row.try_get("pkwtt_cnt")?,
        exited: stat_row.try_get("exited_cnt")?,
    };

    let filtered_total: i64 = db::query!(
        "SELECT COUNT(*)
         FROM employees e
         WHERE e.deleted_at IS NULL
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
           AND (CAST({status_filter} AS text) IS NULL OR e.employment_status = CAST({status_filter} AS text))
           AND (CAST({type_filter} AS text) IS NULL OR e.employment_type = CAST({type_filter} AS text))
           AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.nik, e.full_name, e.gender,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS join_date,
                e.department_id, COALESCE(d.name, '-') AS dept_name,
                e.section_id, s.name AS sec_name,
                e.position_id, COALESCE(p.name, '-') AS pos_name,
                e.work_location_id, COALESCE(w.name, '-') AS loc_name,
                e.supervisor_id,
                CASE WHEN sup.id IS NOT NULL THEN sup.full_name || ' (' || sup.employee_code || ')' ELSE NULL END AS sup_label,
                e.employment_type, e.employment_status,
                TO_CHAR(e.contract_start, 'YYYY-MM-DD') AS c_start,
                TO_CHAR(e.contract_end, 'YYYY-MM-DD') AS c_end,
                e.email, e.phone, e.notes
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN work_locations w ON w.id = e.work_location_id
         LEFT JOIN employees sup ON sup.id = e.supervisor_id
         WHERE e.deleted_at IS NULL
           AND (CAST({dept_id} AS bigint) IS NULL OR e.department_id = CAST({dept_id} AS bigint))
           AND (CAST({status_filter} AS text) IS NULL OR e.employment_status = CAST({status_filter} AS text))
           AND (CAST({type_filter} AS text) IS NULL OR e.employment_type = CAST({type_filter} AS text))
           AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
         ORDER BY
           CASE WHEN e.employment_status IN ('active', 'probation') THEN 0 ELSE 1 END,
           e.employee_code ASC
         LIMIT {PER_PAGE} OFFSET {offset}"
    )
    .select()
    .await?;

    let mut rows = Vec::with_capacity(emp_rows.len());
    for row in emp_rows {
        let emp_type: String = row.try_get("employment_type")?;
        let emp_type_label = EmploymentType::from_db(&emp_type)
            .map(|t| t.label().to_string())
            .unwrap_or_else(|| emp_type.clone());
        let emp_status: String = row.try_get("employment_status")?;
        let emp_status_label = EmploymentStatus::from_db(&emp_status)
            .map(|s| s.label().to_string())
            .unwrap_or_else(|| emp_status.clone());

        // Only expose raw KTP `nik` to users with `employees.update` permission (needed for edit modal)
        let nik_val: Option<String> = if can_update { row.try_get("nik")? } else { None };

        rows.push(EmployeeRow {
            id: row.try_get("id")?,
            employee_code: row.try_get("employee_code")?,
            nik: nik_val,
            full_name: row.try_get("full_name")?,
            gender: row.try_get("gender")?,
            join_date: row.try_get("join_date")?,
            department_id: row.try_get("department_id")?,
            department_name: row.try_get("dept_name")?,
            section_id: row.try_get("section_id")?,
            section_name: row.try_get("sec_name")?,
            position_id: row.try_get("position_id")?,
            position_name: row.try_get("pos_name")?,
            work_location_id: row.try_get("work_location_id")?,
            work_location_name: row.try_get("loc_name")?,
            supervisor_id: row.try_get("supervisor_id")?,
            supervisor_label: row.try_get("sup_label")?,
            employment_type: emp_type,
            employment_type_label: emp_type_label,
            employment_status: emp_status,
            employment_status_label: emp_status_label,
            contract_start: row.try_get("c_start")?,
            contract_end: row.try_get("c_end")?,
            email: row.try_get("email")?,
            phone: row.try_get("phone")?,
            notes: row.try_get("notes")?,
        });
    }

    let last_page = ((filtered_total + PER_PAGE - 1) / PER_PAGE).max(1);

    // Dropdown master data
    let dept_rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut departments = Vec::with_capacity(dept_rows.len());
    for row in dept_rows {
        departments.push(SimpleOption {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            department_id: None,
        });
    }

    let sec_rows =
        db::query!("SELECT id, code, name, department_id FROM sections WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut sections = Vec::with_capacity(sec_rows.len());
    for row in sec_rows {
        sections.push(SimpleOption {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            department_id: Some(row.try_get("department_id")?),
        });
    }

    let pos_rows =
        db::query!("SELECT id, code, name, department_id FROM positions WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut positions = Vec::with_capacity(pos_rows.len());
    for row in pos_rows {
        positions.push(SimpleOption {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            department_id: Some(row.try_get("department_id")?),
        });
    }

    let loc_rows = db::query!("SELECT id, code, name FROM work_locations WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut locations = Vec::with_capacity(loc_rows.len());
    for row in loc_rows {
        locations.push(SimpleOption {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            department_id: None,
        });
    }

    Ok(inertia::render(
        "Employees/Index",
        props! {
            canCreate => can_create,
            canUpdate => can_update,
            canRecordMovement => can_record_movement,
            filters => props! {
                search => search,
                departmentId => dept_id,
                status => status_filter,
                employmentType => type_filter,
                page => page,
            },
            stats => stats,
            employees => props! {
                rows => rows,
                page => page,
                last_page => last_page,
                total => filtered_total,
            },
            departments => departments,
            sections => sections,
            positions => positions,
            locations => locations,
        },
    ))
}

/// Reusable JSON search endpoint for the React `EmployeePicker` component.
/// Searches active/probation employees by Nama Lengkap or NIK Karyawan (`employee_code`) ONLY.
pub async fn search(
    Authenticated(_user): Authenticated<User>,
    Query(query): Query<EmployeeSearchQuery>,
) -> laravel::Result<Json<Vec<PickerEmployeeOption>>> {
    let items = employee::search_for_picker(query.q.as_deref().unwrap_or(""), query.limit).await?;
    Ok(Json(items))
}

pub async fn store(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("employees.create").await?;
    let form: CreateEmployeeInput = request.validate().await?;

    let join_date = parse_date_field(&form.join_date, "join_date")?;
    let contract_start = match form.contract_start.as_deref().filter(|s| !s.is_empty()) {
        Some(s) => Some(parse_date_field(s, "contract_start")?),
        None => None,
    };
    let contract_end = match form.contract_end.as_deref().filter(|s| !s.is_empty()) {
        Some(s) => Some(parse_date_field(s, "contract_end")?),
        None => None,
    };
    let Some(emp_type) = EmploymentType::from_db(&form.employment_type) else {
        invalid!(employment_type => "Jenis hubungan kerja tidak valid.");
    };
    let emp_status = match form.employment_status.as_deref() {
        Some(s) if !s.is_empty() => match EmploymentStatus::from_db(s) {
            Some(st) => st,
            None => invalid!(employment_status => "Status kerja tidak valid."),
        },
        _ => EmploymentStatus::Active,
    };

    employee::create_employee(
        CreateEmployeePayload {
            employee_code: form.employee_code,
            nik: form.nik,
            full_name: form.full_name,
            gender: form.gender,
            join_date,
            department_id: form.department_id,
            section_id: form.section_id,
            position_id: form.position_id,
            employment_type: emp_type,
            contract_start,
            contract_end,
            supervisor_id: form.supervisor_id,
            work_location_id: form.work_location_id,
            employment_status: emp_status,
            email: form.email,
            phone: form.phone,
            notes: form.notes,
            decree_number: None,
            initial_reason: None,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Data karyawan baru berhasil didaftarkan.")?;
    Ok(Redirect::back())
}

pub async fn update_profile(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("employees.update").await?;
    let form: UpdateProfileInput = request.validate().await?;
    let join_date = parse_date_field(&form.join_date, "join_date")?;
    let reason = form
        .reason
        .unwrap_or_else(|| "Pembaruan profil biodata karyawan".to_string());

    employee::update_employee_profile(
        id,
        UpdateEmployeeProfilePayload {
            employee_code: form.employee_code,
            nik: form.nik,
            full_name: form.full_name,
            gender: form.gender,
            join_date,
            email: form.email,
            phone: form.phone,
            notes: form.notes,
        },
        &reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Biodata karyawan berhasil diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn store_movement(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("movements.create").await?;
    let form: RecordMovementInput = request.validate().await?;
    let effective_date = parse_date_field(&form.effective_date, "effective_date")?;

    let Some(movement_type) = MovementType::from_db(&form.movement_type) else {
        invalid!(movement_type => "Jenis mutasi tidak valid.");
    };
    let to_status = match form.to_employment_status.as_deref() {
        Some(s) if !s.is_empty() => match EmploymentStatus::from_db(s) {
            Some(st) => Some(st),
            None => invalid!(to_employment_status => "Status kerja tujuan tidak valid."),
        },
        _ => None,
    };
    let to_type = match form.to_employment_type.as_deref() {
        Some(s) if !s.is_empty() => match EmploymentType::from_db(s) {
            Some(t) => Some(t),
            None => invalid!(to_employment_type => "Jenis hubungan kerja tujuan tidak valid."),
        },
        _ => None,
    };

    employee::record_movement(
        id,
        RecordMovementPayload {
            movement_type,
            effective_date,
            to_department_id: form.to_department_id,
            to_section_id: Some(form.to_section_id),
            to_position_id: form.to_position_id,
            to_work_location_id: form.to_work_location_id,
            to_employment_status: to_status,
            to_employment_type: to_type,
            to_supervisor_id: Some(form.to_supervisor_id),
            decree_number: form.decree_number,
            reason: form.reason,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        "Riwayat mutasi resmi berhasil dicatat (histori lama dikunci otomatis).",
    )?;
    Ok(Redirect::back())
}

pub async fn import_masterlist(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("employees.create").await?;
    let form: MasterlistUploadInput = request.validate().await?;

    let bytes = form.masterlist_file.bytes().await?;
    let filename = form.masterlist_file.client_name();

    let report =
        masterlist_import::import_from_bytes(&bytes, filename, form.include_exited, Some(user.id), Some(&request))
            .await?;

    let toast = format!(
        "Impor Masterlist selesai: {} baru, {} diperbarui ({} aktif, {} keluar).",
        report.created, report.updated, report.active_imported, report.exited_imported
    );
    inertia::flash("toast", toast)?;
    inertia::flash("masterlistReport", &report)?;

    Ok(Redirect::back())
}

pub async fn history(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<HistoryQuery>,
) -> laravel::Result<Page> {
    user.require_permission("movements.view-any").await?;

    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let dept_id = query.department_id;
    let mov_type_filter = query.movement_type.filter(|t| MovementType::from_db(t).is_some());
    let page = query.page.max(1);
    let offset = (page - 1) * PER_PAGE;

    let total: i64 = db::query!(
        "SELECT COUNT(*)
         FROM employee_movements m
         INNER JOIN employees e ON e.id = m.employee_id AND e.deleted_at IS NULL
         WHERE (CAST({dept_id} AS bigint) IS NULL OR m.to_department_id = CAST({dept_id} AS bigint))
           AND (CAST({mov_type_filter} AS text) IS NULL OR m.movement_type = CAST({mov_type_filter} AS text))
           AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like} OR COALESCE(m.decree_number, '') ILIKE {search_like})"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let mov_rows = db::query!(
        "SELECT m.id, m.employee_id, e.employee_code, e.full_name,
                m.movement_type,
                TO_CHAR(m.effective_date, 'YYYY-MM-DD') AS eff_date,
                TO_CHAR(m.end_date, 'YYYY-MM-DD') AS end_date,
                fd.name AS from_dept_name,
                COALESCE(td.name, '-') AS to_dept_name,
                fp.name AS from_pos_name,
                COALESCE(tp.name, '-') AS to_pos_name,
                m.from_employment_type,
                m.to_employment_type,
                m.to_employment_status,
                m.decree_number,
                m.reason
         FROM employee_movements m
         INNER JOIN employees e ON e.id = m.employee_id AND e.deleted_at IS NULL
         LEFT JOIN departments fd ON fd.id = m.from_department_id
         LEFT JOIN departments td ON td.id = m.to_department_id
         LEFT JOIN positions fp ON fp.id = m.from_position_id
         LEFT JOIN positions tp ON tp.id = m.to_position_id
         WHERE (CAST({dept_id} AS bigint) IS NULL OR m.to_department_id = CAST({dept_id} AS bigint))
           AND (CAST({mov_type_filter} AS text) IS NULL OR m.movement_type = CAST({mov_type_filter} AS text))
           AND (CAST({search_like} AS text) IS NULL OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like} OR COALESCE(m.decree_number, '') ILIKE {search_like})
         ORDER BY m.effective_date DESC, m.id DESC
         LIMIT {PER_PAGE} OFFSET {offset}"
    )
    .select()
    .await?;

    let mut rows = Vec::with_capacity(mov_rows.len());
    for row in mov_rows {
        let m_type: String = row.try_get("movement_type")?;
        let m_label = MovementType::from_db(&m_type)
            .map(|t| t.label().to_string())
            .unwrap_or_else(|| m_type.clone());
        let to_type: String = row.try_get("to_employment_type")?;
        let to_type_label = EmploymentType::from_db(&to_type)
            .map(|t| t.label().to_string())
            .unwrap_or_else(|| to_type.clone());
        let to_status: String = row.try_get("to_employment_status")?;
        let to_status_label = EmploymentStatus::from_db(&to_status)
            .map(|s| s.label().to_string())
            .unwrap_or_else(|| to_status.clone());

        rows.push(MovementHistoryRow {
            id: row.try_get("id")?,
            employee_id: row.try_get("employee_id")?,
            employee_code: row.try_get("employee_code")?,
            full_name: row.try_get("full_name")?,
            movement_type: m_type,
            movement_type_label: m_label,
            effective_date: row.try_get("eff_date")?,
            end_date: row.try_get("end_date")?,
            from_department_name: row.try_get("from_dept_name")?,
            to_department_name: row.try_get("to_dept_name")?,
            from_position_name: row.try_get("from_pos_name")?,
            to_position_name: row.try_get("to_pos_name")?,
            from_employment_type: row.try_get("from_employment_type")?,
            to_employment_type: to_type,
            to_employment_type_label: to_type_label,
            to_employment_status: to_status,
            to_employment_status_label: to_status_label,
            decree_number: row.try_get("decree_number")?,
            reason: row.try_get("reason")?,
        });
    }

    let dept_rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut departments = Vec::with_capacity(dept_rows.len());
    for row in dept_rows {
        departments.push(SimpleOption {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            department_id: None,
        });
    }

    let last_page = ((total + PER_PAGE - 1) / PER_PAGE).max(1);

    Ok(inertia::render(
        "Employees/History",
        props! {
            filters => props! {
                search => search,
                departmentId => dept_id,
                movementType => mov_type_filter,
                page => page,
            },
            movements => props! {
                rows => rows,
                page => page,
                last_page => last_page,
                total => total,
            },
            departments => departments,
        },
    ))
}

fn parse_date_field(raw: &str, field: &str) -> laravel::Result<NaiveDate> {
    match NaiveDate::parse_from_str(raw.trim(), "%Y-%m-%d") {
        Ok(d) => Ok(d),
        Err(_) => {
            if field == "join_date" {
                invalid!(join_date => "Format tanggal masuk harus YYYY-MM-DD.");
            } else if field == "effective_date" {
                invalid!(effective_date => "Format tanggal efektif harus YYYY-MM-DD.");
            } else if field == "contract_start" {
                invalid!(contract_start => "Format tanggal mulai kontrak harus YYYY-MM-DD.");
            } else {
                invalid!(contract_end => "Format tanggal akhir kontrak harus YYYY-MM-DD.");
            }
        }
    }
}
