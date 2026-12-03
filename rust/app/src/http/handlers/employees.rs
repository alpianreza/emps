use chrono::NaiveDate;
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::{Response, UploadedFile};
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::employee::masterlist_import;
use crate::employee::{
    self, AddContractPayload, ContractStatus, ContractType, CreateEmployeePayload, DocumentType, EmploymentStatus,
    EmploymentType, MovementType, PickerEmployeeOption, RecordMovementPayload, UpdateEmployeeProfilePayload,
    UploadDocumentPayload, add_contract, can_view_employee, delete_document, provision_account, upload_document,
};
use crate::models::User;
use crate::scoring::{historical, tenure_description};
use crate::storage_compat;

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

#[laravel::query]
pub struct EmployeeShowQuery {
    pub period_id: Option<i64>,
    pub lookup_date: Option<String>,
    pub tab: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreContractInput {
    #[validate(required, max_length(60))]
    contract_number: String,
    #[validate(required)]
    contract_type: String,
    #[validate(required)]
    contract_start_date: String,
    contract_end_date: Option<String>,
    #[validate(required)]
    contract_status: String,
    #[validate(max_length(1000))]
    contract_notes: Option<String>,
    contract_file: Option<UploadedFile>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreDocumentInput {
    #[validate(required)]
    doc_type: String,
    #[validate(required, max_length(150))]
    doc_title: String,
    #[validate(max_length(80))]
    doc_number: Option<String>,
    doc_issued_date: Option<String>,
    doc_expiry_date: Option<String>,
    #[validate(max_length(500))]
    doc_notes: Option<String>,
    #[validate(required, max_kilobytes(5120))]
    doc_file: UploadedFile,
}

#[laravel::input]
#[validate(authenticated)]
pub struct DeleteDocumentInput {
    #[validate(required, min_length(5), max_length(300))]
    reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ProvisionAccountInput {
    #[serde(default)]
    send_email: bool,
}

fn validate_doc_extension(name: &str, allowed: &[&str]) -> bool {
    let ext = std::path::Path::new(name)
        .extension()
        .and_then(|s| s.to_str())
        .map(|s| s.to_ascii_lowercase())
        .unwrap_or_default();
    allowed.contains(&ext.as_str())
}

pub async fn my_profile(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<EmployeeShowQuery>,
) -> laravel::Result<Page> {
    let emp_id = user.employee_id;
    render_profile_page(&user, emp_id, query, true).await
}

pub async fn show(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    Query(query): Query<EmployeeShowQuery>,
) -> laravel::Result<Page> {
    render_profile_page(&user, Some(id), query, false).await
}

async fn render_profile_page(
    user: &User,
    employee_id_opt: Option<i64>,
    query: EmployeeShowQuery,
    is_self_route: bool,
) -> laravel::Result<Page> {
    let active_tab = match query.tab.as_deref() {
        Some(t @ ("info" | "movements" | "contracts" | "documents" | "performance")) => t.to_string(),
        _ => "info".to_string(),
    };
    let lookup_date = query
        .lookup_date
        .as_deref()
        .map(str::trim)
        .filter(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").is_ok())
        .map(str::to_string)
        .unwrap_or_else(|| chrono::Local::now().format("%Y-%m-%d").to_string());

    let Some(employee_id) = employee_id_opt else {
        return Ok(inertia::render(
            "Employees/Show",
            props! {
                employee => Value::Null,
                isSelfRoute => is_self_route,
                activeTab => active_tab,
                lookupDate => lookup_date,
                periods => Vec::<Value>::new(),
                selectedPeriodId => None::<i64>,
                dossier => Value::Null,
                historicalAssignment => Value::Null,
                departments => Vec::<SimpleOption>::new(),
                sections => Vec::<SimpleOption>::new(),
                positions => Vec::<SimpleOption>::new(),
                workLocations => Vec::<SimpleOption>::new(),
                canUpdate => false,
                canRecordMovement => false,
                canManageContracts => false,
                canManageDocuments => false,
                hasUserAccount => false,
                userAccountLogin => None::<String>,
            },
        ));
    };

    if !can_view_employee(user, employee_id).await? {
        return Err(laravel::abort(403));
    }

    let erow = db::query!(
        "SELECT e.id, e.employee_code, e.nik, e.full_name, e.gender,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS join_str,
                e.department_id, COALESCE(d.name, '—') AS dept_name,
                e.section_id, s.name AS sec_name,
                e.position_id, COALESCE(p.name, '—') AS pos_name,
                e.work_location_id, COALESCE(wl.name, '—') AS loc_name,
                e.supervisor_id,
                CASE WHEN sup.id IS NOT NULL THEN sup.full_name || ' (' || sup.employee_code || ')' ELSE NULL END AS sup_label,
                e.employment_type, e.employment_status,
                TO_CHAR(e.contract_start, 'YYYY-MM-DD') AS c_start,
                TO_CHAR(e.contract_end, 'YYYY-MM-DD') AS c_end,
                e.email, e.phone, e.notes,
                u.id AS account_user_id, u.username AS account_username
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN work_locations wl ON wl.id = e.work_location_id
         LEFT JOIN employees sup ON sup.id = e.supervisor_id
         LEFT JOIN users u ON u.employee_id = e.id
         WHERE e.id = {employee_id} AND e.deleted_at IS NULL
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let emp_type: String = erow.try_get("employment_type")?;
    let emp_status: String = erow.try_get("employment_status")?;
    let join_str: String = erow.try_get("join_str")?;
    let join_d = NaiveDate::parse_from_str(&join_str, "%Y-%m-%d").unwrap_or_default();
    let tenure_lbl = tenure_description(Some(join_d), chrono::Local::now().date_naive());
    let has_account = erow.try_get::<Option<i64>>("account_user_id")?.is_some();
    let account_login: Option<String> = erow.try_get("account_username")?;

    let emp_json = json!({
        "id": erow.try_get::<i64>("id")?,
        "employee_code": erow.try_get::<String>("employee_code")?,
        "full_name": erow.try_get::<String>("full_name")?,
        "gender": erow.try_get::<String>("gender")?,
        "join_date": join_str,
        "tenure_label": tenure_lbl,
        "department_id": erow.try_get::<i64>("department_id")?,
        "department_name": erow.try_get::<String>("dept_name")?,
        "section_id": erow.try_get::<Option<i64>>("section_id")?,
        "section_name": erow.try_get::<Option<String>>("sec_name")?,
        "position_id": erow.try_get::<i64>("position_id")?,
        "position_name": erow.try_get::<String>("pos_name")?,
        "work_location_id": erow.try_get::<i64>("work_location_id")?,
        "work_location_name": erow.try_get::<String>("loc_name")?,
        "supervisor_id": erow.try_get::<Option<i64>>("supervisor_id")?,
        "supervisor_label": erow.try_get::<Option<String>>("sup_label")?,
        "employment_type": emp_type,
        "employment_type_label": EmploymentType::from_db(&emp_type).map(|t| t.label()).unwrap_or(&emp_type),
        "employment_status": emp_status,
        "employment_status_label": EmploymentStatus::from_db(&emp_status).map(|s| s.label()).unwrap_or(&emp_status),
        "contract_start": erow.try_get::<Option<String>>("c_start")?,
        "contract_end": erow.try_get::<Option<String>>("c_end")?,
        "email": erow.try_get::<Option<String>>("email")?,
        "phone": erow.try_get::<Option<String>>("phone")?,
        "notes": erow.try_get::<Option<String>>("notes")?,
    });

    // Historical assignment at lookup_date
    let assign_row = db::query!(
        "SELECT TO_CHAR(m.effective_date, 'YYYY-MM-DD') AS eff_str,
                COALESCE(d.name, '—') AS dept_name, s.name AS sec_name,
                COALESCE(p.name, '—') AS pos_name, m.movement_type
         FROM employee_movements m
         LEFT JOIN departments d ON d.id = m.to_department_id
         LEFT JOIN sections s ON s.id = m.to_section_id
         LEFT JOIN positions p ON p.id = m.to_position_id
         WHERE m.employee_id = {employee_id}
           AND m.effective_date <= CAST({lookup_date} AS date)
           AND (m.end_date IS NULL OR m.end_date >= CAST({lookup_date} AS date))
         ORDER BY m.effective_date DESC, m.id DESC
         LIMIT 1"
    )
    .select_one()
    .await?;
    let hist_assign = match assign_row {
        Some(r) => json!({
            "effective_date": r.try_get::<String>("eff_str")?,
            "department_name": r.try_get::<String>("dept_name")?,
            "section_name": r.try_get::<Option<String>>("sec_name")?,
            "position_name": r.try_get::<String>("pos_name")?,
            "movement_type": r.try_get::<String>("movement_type")?,
        }),
        None => Value::Null,
    };

    // Movements list
    let mov_rows = db::query!(
        "SELECT m.id, m.movement_type, TO_CHAR(m.effective_date, 'YYYY-MM-DD') AS eff_str,
                TO_CHAR(m.end_date, 'YYYY-MM-DD') AS end_str,
                COALESCE(fd.name, '—') AS from_dept, COALESCE(td.name, '—') AS to_dept,
                COALESCE(fp.name, '—') AS from_pos, COALESCE(tp.name, '—') AS to_pos,
                m.to_employment_type, m.to_employment_status, m.decree_number, m.reason
         FROM employee_movements m
         LEFT JOIN departments fd ON fd.id = m.from_department_id
         LEFT JOIN departments td ON td.id = m.to_department_id
         LEFT JOIN positions fp ON fp.id = m.from_position_id
         LEFT JOIN positions tp ON tp.id = m.to_position_id
         WHERE m.employee_id = {employee_id}
         ORDER BY m.effective_date DESC, m.id DESC"
    )
    .select()
    .await?;
    let mut movements = Vec::with_capacity(mov_rows.len());
    for mr in mov_rows {
        let mt: String = mr.try_get("movement_type")?;
        let tet: String = mr.try_get("to_employment_type")?;
        let tes: String = mr.try_get("to_employment_status")?;
        movements.push(json!({
            "id": mr.try_get::<i64>("id")?,
            "movement_type": mt,
            "movement_type_label": MovementType::from_db(&mt).map(|t| t.label()).unwrap_or(&mt),
            "effective_date": mr.try_get::<String>("eff_str")?,
            "end_date": mr.try_get::<Option<String>>("end_str")?,
            "from_department": mr.try_get::<String>("from_dept")?,
            "to_department": mr.try_get::<String>("to_dept")?,
            "from_position": mr.try_get::<String>("from_pos")?,
            "to_position": mr.try_get::<String>("to_pos")?,
            "to_employment_type_label": EmploymentType::from_db(&tet).map(|t| t.label()).unwrap_or(&tet),
            "to_employment_status_label": EmploymentStatus::from_db(&tes).map(|s| s.label()).unwrap_or(&tes),
            "decree_number": mr.try_get::<Option<String>>("decree_number")?,
            "reason": mr.try_get::<String>("reason")?,
        }));
    }

    // Contracts list
    let con_rows = db::query!(
        "SELECT id, contract_number, contract_type, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str, status, document_path, notes
         FROM employee_contracts
         WHERE employee_id = {employee_id}
         ORDER BY start_date DESC, id DESC"
    )
    .select()
    .await?;
    let mut contracts = Vec::with_capacity(con_rows.len());
    for cr in con_rows {
        let ct: String = cr.try_get("contract_type")?;
        let st: String = cr.try_get("status")?;
        let has_file = cr
            .try_get::<Option<String>>("document_path")?
            .is_some_and(|p| !p.trim().is_empty());
        contracts.push(json!({
            "id": cr.try_get::<i64>("id")?,
            "contract_number": cr.try_get::<String>("contract_number")?,
            "contract_type": ct,
            "contract_type_label": ContractType::from_db(&ct).map(|t| t.label()).unwrap_or(&ct),
            "start_date": cr.try_get::<String>("s_str")?,
            "end_date": cr.try_get::<Option<String>>("e_str")?,
            "status": st,
            "status_label": ContractStatus::from_db(&st).map(|s| s.label()).unwrap_or(&st),
            "has_file": has_file,
            "notes": cr.try_get::<Option<String>>("notes")?,
        }));
    }

    // Documents list
    let doc_rows = db::query!(
        "SELECT id, document_type, title, document_number, original_filename, file_size,
                TO_CHAR(issued_date, 'YYYY-MM-DD') AS iss_str,
                TO_CHAR(expiry_date, 'YYYY-MM-DD') AS exp_str, notes
         FROM employee_documents
         WHERE employee_id = {employee_id}
         ORDER BY id DESC"
    )
    .select()
    .await?;
    let mut documents = Vec::with_capacity(doc_rows.len());
    for dr in doc_rows {
        let dt: String = dr.try_get("document_type")?;
        documents.push(json!({
            "id": dr.try_get::<i64>("id")?,
            "document_type": dt,
            "document_type_label": DocumentType::from_db(&dt).map(|t| t.label()).unwrap_or(&dt),
            "title": dr.try_get::<String>("title")?,
            "document_number": dr.try_get::<Option<String>>("document_number")?,
            "original_filename": dr.try_get::<String>("original_filename")?,
            "file_size": dr.try_get::<i64>("file_size")?,
            "issued_date": dr.try_get::<Option<String>>("iss_str")?,
            "expiry_date": dr.try_get::<Option<String>>("exp_str")?,
            "notes": dr.try_get::<Option<String>>("notes")?,
        }));
    }

    // Periods & assessment dossier summary
    let p_rows = db::query!(
        "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str
         FROM assessment_periods ORDER BY end_date DESC, id DESC"
    )
    .select()
    .await?;
    let mut periods = Vec::with_capacity(p_rows.len());
    for pr in p_rows {
        periods.push(json!({
            "id": pr.try_get::<i64>("id")?,
            "code": pr.try_get::<String>("code")?,
            "name": pr.try_get::<String>("name")?,
            "start_date": pr.try_get::<String>("s_str")?,
            "end_date": pr.try_get::<String>("e_str")?,
        }));
    }
    let selected_period_id = query
        .period_id
        .and_then(|pid| periods.iter().any(|p| p["id"].as_i64() == Some(pid)).then_some(pid))
        .or_else(|| periods.first().and_then(|p| p["id"].as_i64()));

    let period_result = if let Some(spid) = selected_period_id {
        let r = db::query!(
            "SELECT ar.completeness_status, CAST(ar.final_score AS text) AS fs,
                    CAST(ar.hrd_score AS text) AS hrd, CAST(ar.production_score AS text) AS prod,
                    CAST(ar.qc_score AS text) AS qc, CAST(ar.ie_score AS text) AS ie,
                    CAST(ar.hse_score AS text) AS hse, CAST(ar.five_s_score AS text) AS f5s
             FROM assessment_results ar
             WHERE ar.employee_id = {employee_id} AND ar.assessment_period_id = {spid}
             LIMIT 1"
        )
        .select_one()
        .await?;
        match r {
            Some(row) => json!({
                "completeness_status": row.try_get::<String>("completeness_status")?,
                "final_score": row.try_get::<Option<String>>("fs")?,
                "hrd": row.try_get::<Option<String>>("hrd")?,
                "production": row.try_get::<Option<String>>("prod")?,
                "qc": row.try_get::<Option<String>>("qc")?,
                "ie": row.try_get::<Option<String>>("ie")?,
                "hse": row.try_get::<Option<String>>("hse")?,
                "five_s": row.try_get::<Option<String>>("f5s")?,
            }),
            None => Value::Null,
        }
    } else {
        Value::Null
    };

    let hist = historical::get_employee_historical_summary(employee_id).await?;
    let (departments, sections, positions, work_locations) = load_org_selects().await?;

    let can_update = user.can("employees.update").await?;
    let can_record_movement = user.can("movements.create").await?;
    let can_manage_contracts = user.can("contracts.manage").await?;
    let can_manage_documents = user.can("documents.manage").await?;

    Ok(inertia::render(
        "Employees/Show",
        props! {
            employee => emp_json,
            isSelfRoute => is_self_route,
            activeTab => active_tab,
            lookupDate => lookup_date,
            periods => periods,
            selectedPeriodId => selected_period_id,
            dossier => props! {
                movements => movements,
                contracts => contracts,
                documents => documents,
                periodResult => period_result,
                historical => hist,
            },
            historicalAssignment => hist_assign,
            departments => departments,
            sections => sections,
            positions => positions,
            workLocations => work_locations,
            canUpdate => can_update,
            canRecordMovement => can_record_movement,
            canManageContracts => can_manage_contracts,
            canManageDocuments => can_manage_documents,
            hasUserAccount => has_account,
            userAccountLogin => account_login,
        },
    ))
}

async fn load_org_selects() -> laravel::Result<(
    Vec<SimpleOption>,
    Vec<SimpleOption>,
    Vec<SimpleOption>,
    Vec<SimpleOption>,
)> {
    let d_rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut depts = Vec::with_capacity(d_rows.len());
    for r in d_rows {
        depts.push(SimpleOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            department_id: None,
        });
    }

    let s_rows =
        db::query!("SELECT id, department_id, code, name FROM sections WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut secs = Vec::with_capacity(s_rows.len());
    for r in s_rows {
        secs.push(SimpleOption {
            id: r.try_get("id")?,
            department_id: Some(r.try_get("department_id")?),
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    let p_rows =
        db::query!("SELECT id, department_id, code, name FROM positions WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut poss = Vec::with_capacity(p_rows.len());
    for r in p_rows {
        poss.push(SimpleOption {
            id: r.try_get("id")?,
            department_id: Some(r.try_get("department_id")?),
            code: r.try_get("code")?,
            name: r.try_get("name")?,
        });
    }

    let wl_rows = db::query!("SELECT id, code, name FROM work_locations WHERE is_active = true ORDER BY name ASC")
        .select()
        .await?;
    let mut locs = Vec::with_capacity(wl_rows.len());
    for r in wl_rows {
        locs.push(SimpleOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            department_id: None,
        });
    }

    Ok((depts, secs, poss, locs))
}

pub async fn download_document(
    Params((employee_id, doc_id)): Params<(i64, i64)>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    if !can_view_employee(&user, employee_id).await? {
        return Err(laravel::abort(403));
    }

    let row = db::query!(
        "SELECT employee_id, file_path, original_filename
         FROM employee_documents
         WHERE id = {doc_id} AND employee_id = {employee_id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let path: String = row.try_get("file_path")?;
    let orig: String = row.try_get("original_filename")?;
    storage_compat::download_private_response(&path, &orig).await
}

pub async fn download_contract(
    Params((employee_id, contract_id)): Params<(i64, i64)>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    if !can_view_employee(&user, employee_id).await? {
        return Err(laravel::abort(403));
    }

    let row = db::query!(
        "SELECT employee_id, contract_number, document_path
         FROM employee_contracts
         WHERE id = {contract_id} AND employee_id = {employee_id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let path_opt: Option<String> = row.try_get("document_path")?;
    let Some(path) = path_opt.filter(|s| !s.trim().is_empty()) else {
        return Err(laravel::abort(404));
    };

    let cno: String = row.try_get("contract_number")?;
    let safe_cno: String = cno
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
    let filename = format!("{safe_cno}.{ext}");
    storage_compat::download_private_response(&path, &filename).await
}

pub async fn store_contract(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("contracts.manage").await?;
    let form: StoreContractInput = request.validate().await?;

    let Some(c_type) = ContractType::from_db(&form.contract_type) else {
        invalid!(contract_type => "Jenis kontrak tidak valid.");
    };
    let Some(c_status) = ContractStatus::from_db(&form.contract_status) else {
        invalid!(contract_status => "Status kontrak tidak valid.");
    };
    let start_d = parse_date_field(&form.contract_start_date, "contract_start")?;
    let end_d = match form
        .contract_end_date
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
    {
        Some(raw) => Some(parse_date_field(raw, "contract_end")?),
        None => None,
    };

    let file_opt = match form.contract_file {
        Some(f) => {
            let orig = f.client_name().to_string();
            if !validate_doc_extension(&orig, &["pdf", "jpg", "jpeg", "png"]) {
                invalid!(contract_file => "Format berkas kontrak harus PDF, JPG, atau PNG.");
            }
            let bytes = f.bytes().await?;
            if bytes.len() > 5 * 1024 * 1024 {
                invalid!(contract_file => "Ukuran berkas kontrak maksimal 5 MB.");
            }
            Some((bytes, orig))
        }
        None => None,
    };

    add_contract(
        id,
        AddContractPayload {
            contract_number: &form.contract_number,
            contract_type: c_type,
            start_date: start_d,
            end_date: end_d,
            status: c_status,
            notes: form.contract_notes.as_deref(),
            file: file_opt,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Kontrak kerja berhasil ditambahkan dan disinkronkan.")?;
    Ok(Redirect::back())
}

pub async fn store_document(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("documents.manage").await?;
    let form: StoreDocumentInput = request.validate().await?;

    let Some(doc_type) = DocumentType::from_db(&form.doc_type) else {
        invalid!(doc_type => "Jenis dokumen tidak valid.");
    };
    let orig = form.doc_file.client_name().to_string();
    if !validate_doc_extension(&orig, &["pdf", "jpg", "jpeg", "png", "webp"]) {
        invalid!(doc_file => "Format berkas harus PDF, JPG, PNG, atau WEBP.");
    }
    let mime = form
        .doc_file
        .content_type()
        .unwrap_or("application/octet-stream")
        .to_string();
    let bytes = form.doc_file.bytes().await?;
    let issued_d = match form.doc_issued_date.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        Some(raw) => Some(parse_date_field(raw, "contract_start")?),
        None => None,
    };
    let expiry_d = match form.doc_expiry_date.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        Some(raw) => Some(parse_date_field(raw, "contract_end")?),
        None => None,
    };

    upload_document(
        id,
        UploadDocumentPayload {
            document_type: doc_type,
            title: &form.doc_title,
            document_number: form.doc_number.as_deref(),
            issued_date: issued_d,
            expiry_date: expiry_d,
            notes: form.doc_notes.as_deref(),
            bytes,
            original_filename: orig,
            mime_type: mime,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Dokumen karyawan berhasil diunggah.")?;
    Ok(Redirect::back())
}

pub async fn destroy_document(
    Params((employee_id, doc_id)): Params<(i64, i64)>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("documents.manage").await?;
    let form: DeleteDocumentInput = request.validate().await?;
    delete_document(employee_id, doc_id, &form.reason, Some(user.id), Some(&request)).await?;
    inertia::flash("toast", "Dokumen berhasil dihapus dan dicatat di Audit Trail.")?;
    Ok(Redirect::back())
}

pub async fn store_provision_account(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("employees.update").await?;
    let form: ProvisionAccountInput = request.validate().await?;
    let creds = provision_account(id, form.send_email, Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        format!(
            "Akun login NIK {} berhasil dibuat/diperbarui (kata sandi sementara: {}).",
            creds.nik_login, creds.plain_password
        ),
    )?;
    inertia::flash("provisionedCredentials", &creds)?;
    Ok(Redirect::back())
}
