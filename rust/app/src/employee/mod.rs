pub mod masterlist_import;

use std::collections::hash_map::RandomState;
use std::hash::{BuildHasher, Hasher};
use std::sync::atomic::{AtomicU64, Ordering};

use chrono::{Duration, NaiveDate};
use laravel::db;
use laravel::hash;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;
use sha2::{Digest, Sha256};

use crate::audit;
use crate::models::{ROLE_EMPLOYEE, ROLE_SUPER_ADMIN, SPATIE_USER_MODEL_TYPE, User};
use crate::storage_compat;

const AUDITABLE_EMPLOYEE: &str = r"App\Modules\Employee\Models\Employee";
const AUDITABLE_MOVEMENT: &str = r"App\Modules\Employee\Models\EmployeeMovement";
const AUDITABLE_CONTRACT: &str = r"App\Modules\Employee\Models\EmployeeContract";
const AUDITABLE_DOCUMENT: &str = r"App\Modules\Employee\Models\EmployeeDocument";
const AUDITABLE_USER: &str = r"App\Models\User";

static FILE_SEQ: AtomicU64 = AtomicU64::new(1);

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum EmploymentType {
    Pkwt,
    Pkwtt,
    Probation,
    Daily,
}

impl EmploymentType {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Pkwt => "pkwt",
            Self::Pkwtt => "pkwtt",
            Self::Probation => "probation",
            Self::Daily => "daily",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v {
            "pkwt" => Some(Self::Pkwt),
            "pkwtt" => Some(Self::Pkwtt),
            "probation" => Some(Self::Probation),
            "daily" => Some(Self::Daily),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Pkwt => "Kontrak (PKWT)",
            Self::Pkwtt => "Karyawan Tetap (PKWTT)",
            Self::Probation => "Masa Percobaan",
            Self::Daily => "Harian Lepas",
        }
    }
}

/// Overtime / payroll duty scheme (`Kontrak` = overtime eligible vs `All-In` = flat pay without overtime).
/// Distinct from `EmploymentType` (`PKWT`/`PKWTT`).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum DutyKind {
    Contract,
    AllIn,
}

impl DutyKind {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Contract => "contract",
            Self::AllIn => "all_in",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim().to_ascii_lowercase().as_str() {
            "contract" | "kontrak" => Some(Self::Contract),
            "all_in" | "all-in" | "all in" => Some(Self::AllIn),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Contract => "Kontrak (Lembur Dibayar)",
            Self::AllIn => "All-In (Tanpa Lembur)",
        }
    }

    pub const fn short_label(self) -> &'static str {
        match self {
            Self::Contract => "Kontrak",
            Self::AllIn => "All-In",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum EmploymentStatus {
    Active,
    Probation,
    Suspended,
    Resigned,
    Terminated,
    Retired,
}

impl EmploymentStatus {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Active => "active",
            Self::Probation => "probation",
            Self::Suspended => "suspended",
            Self::Resigned => "resigned",
            Self::Terminated => "terminated",
            Self::Retired => "retired",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v {
            "active" => Some(Self::Active),
            "probation" => Some(Self::Probation),
            "suspended" => Some(Self::Suspended),
            "resigned" => Some(Self::Resigned),
            "terminated" => Some(Self::Terminated),
            "retired" => Some(Self::Retired),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Active => "Aktif",
            Self::Probation => "Percobaan",
            Self::Suspended => "Skorsing",
            Self::Resigned => "Mengundurkan Diri",
            Self::Terminated => "PHK",
            Self::Retired => "Pensiun",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum MovementType {
    Hiring,
    Transfer,
    Promotion,
    Demotion,
    Mutation,
    StatusChange,
    ContractRenewal,
    KartapConversion,
}

impl MovementType {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Hiring => "hiring",
            Self::Transfer => "transfer",
            Self::Promotion => "promotion",
            Self::Demotion => "demotion",
            Self::Mutation => "mutation",
            Self::StatusChange => "status_change",
            Self::ContractRenewal => "contract_renewal",
            Self::KartapConversion => "kartap_conversion",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v {
            "hiring" => Some(Self::Hiring),
            "transfer" => Some(Self::Transfer),
            "promotion" => Some(Self::Promotion),
            "demotion" => Some(Self::Demotion),
            "mutation" => Some(Self::Mutation),
            "status_change" => Some(Self::StatusChange),
            "contract_renewal" => Some(Self::ContractRenewal),
            "kartap_conversion" => Some(Self::KartapConversion),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Hiring => "Penerimaan Awal",
            Self::Transfer => "Transfer Bagian",
            Self::Promotion => "Promosi Jabatan",
            Self::Demotion => "Demosi Jabatan",
            Self::Mutation => "Mutasi Departemen",
            Self::StatusChange => "Perubahan Status Kerja",
            Self::ContractRenewal => "Perpanjangan Kontrak",
            Self::KartapConversion => "Pengangkatan Karyawan Tetap (PKWTT)",
        }
    }
}

pub struct CreateEmployeePayload {
    pub employee_code: String,
    pub nik: String,
    pub kk_number: Option<String>,
    pub education_level: Option<String>,
    pub full_name: String,
    pub gender: String,
    pub join_date: NaiveDate,
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub position_id: i64,
    pub employment_type: EmploymentType,
    pub duty_kind: DutyKind,
    pub contract_start: Option<NaiveDate>,
    pub contract_end: Option<NaiveDate>,
    pub supervisor_id: Option<i64>,
    pub work_location_id: i64,
    pub employment_status: EmploymentStatus,
    pub email: Option<String>,
    pub phone: Option<String>,
    pub notes: Option<String>,
    pub decree_number: Option<String>,
    pub initial_reason: Option<String>,
}

pub struct UpdateEmployeeProfilePayload {
    pub employee_code: String,
    pub nik: String,
    pub kk_number: Option<String>,
    pub education_level: Option<String>,
    pub duty_kind: DutyKind,
    pub full_name: String,
    pub gender: String,
    pub join_date: NaiveDate,
    pub email: Option<String>,
    pub phone: Option<String>,
    pub notes: Option<String>,
}

pub struct RecordMovementPayload {
    pub movement_type: MovementType,
    pub effective_date: NaiveDate,
    pub to_department_id: Option<i64>,
    pub to_section_id: Option<Option<i64>>,
    pub to_position_id: Option<i64>,
    pub to_work_location_id: Option<i64>,
    pub to_employment_status: Option<EmploymentStatus>,
    pub to_employment_type: Option<EmploymentType>,
    pub to_supervisor_id: Option<Option<i64>>,
    pub decree_number: Option<String>,
    pub reason: String,
}

#[derive(Serialize)]
pub struct PickerEmployeeOption {
    pub id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub department_name: String,
    pub position_name: Option<String>,
}

/// Search active/probation employees by Nama Lengkap or NIK Karyawan (`employee_code`) ONLY —
/// NEVER queries or exposes KTP `nik`.
pub async fn search_for_picker(query: &str, limit: i64) -> laravel::Result<Vec<PickerEmployeeOption>> {
    let trimmed = query.trim();
    let lim = limit.clamp(1, 50);
    let like = if trimmed.is_empty() {
        None
    } else {
        Some(format!("%{trimmed}%"))
    };

    let rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name,
                COALESCE(d.name, '-') AS department_name,
                p.name AS position_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({like} AS text) IS NULL OR e.full_name ILIKE {like} OR e.employee_code ILIKE {like})
         ORDER BY e.full_name ASC, e.employee_code ASC
         LIMIT {lim}"
    )
    .select()
    .await?;

    let mut out = Vec::with_capacity(rows.len());
    for row in rows {
        out.push(PickerEmployeeOption {
            id: row.try_get("id")?,
            employee_code: row.try_get("employee_code")?,
            full_name: row.try_get("full_name")?,
            department_name: row.try_get("department_name")?,
            position_name: row.try_get("position_name")?,
        });
    }
    Ok(out)
}

pub async fn create_employee(
    payload: CreateEmployeePayload,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let code = payload.employee_code.trim().to_uppercase();
    let nik = payload.nik.trim().to_string();
    let kk_number = payload
        .kk_number
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let education_level = payload
        .education_level
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let full_name = payload.full_name.trim().to_string();
    let gender = if payload.gender.trim().eq_ignore_ascii_case("P") {
        "P".to_string()
    } else {
        "L".to_string()
    };
    let join_str = payload.join_date.format("%Y-%m-%d").to_string();
    let dept_id = payload.department_id;
    let sec_id = payload.section_id;
    let pos_id = payload.position_id;
    let emp_type = payload.employment_type;
    let emp_type_str = emp_type.as_str();
    let duty_kind_str = payload.duty_kind.as_str();
    let emp_status = payload.employment_status;
    let emp_status_str = emp_status.as_str();
    let c_start_str = payload.contract_start.map(|d| d.format("%Y-%m-%d").to_string());
    let c_end_str = if emp_type == EmploymentType::Pkwtt {
        None
    } else {
        payload.contract_end.map(|d| d.format("%Y-%m-%d").to_string())
    };
    let supervisor_id = payload.supervisor_id;
    let loc_id = payload.work_location_id;
    let email = payload.email.map(|s| s.trim().to_lowercase()).filter(|s| !s.is_empty());
    let phone = payload.phone.map(|s| s.trim().to_string()).filter(|s| !s.is_empty());
    let notes = payload.notes.map(|s| s.trim().to_string()).filter(|s| !s.is_empty());

    let dup: i64 =
        db::query!("SELECT COUNT(*) FROM employees WHERE UPPER(employee_code) = {code} AND deleted_at IS NULL")
            .scalar()
            .await?
            .unwrap_or(0);
    if dup > 0 {
        invalid!(employee_code => "NIK Karyawan sudah terdaftar.");
    }

    let decree = payload
        .decree_number
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| format!("SK-HIRE-{code}"));
    let init_reason = payload
        .initial_reason
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "Penerimaan karyawan baru ke perusahaan.".to_string());

    let audit_new = json!({
        "employee_code": code,
        "full_name": full_name,
        "gender": gender,
        "join_date": join_str,
        "department_id": dept_id,
        "section_id": sec_id,
        "position_id": pos_id,
        "employment_type": emp_type_str,
        "duty_kind": duty_kind_str,
        "employment_status": emp_status_str,
        "work_location_id": loc_id,
    });

    let emp_id = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "INSERT INTO employees (
                employee_code, nik, kk_number, education_level, full_name, gender, join_date,
                department_id, section_id, position_id, employment_type, duty_kind,
                contract_start, contract_end, supervisor_id, work_location_id,
                employment_status, email, phone, notes, created_by, updated_by, created_at, updated_at
             ) VALUES (
                {code}, {nik}, {kk_number}, {education_level}, {full_name}, {gender}, CAST({join_str} AS date),
                {dept_id}, {sec_id}, {pos_id}, {emp_type_str}, {duty_kind_str},
                CAST({c_start_str} AS date), CAST({c_end_str} AS date), {supervisor_id}, {loc_id},
                {emp_status_str}, {email}, {phone}, {notes}, {actor_id}, {actor_id}, NOW(), NOW()
             ) RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert employee id");
        let emp_id: i64 = row.try_get("id")?;

        // Initial immutable hiring movement
        db::query!(
            tx,
            "INSERT INTO employee_movements (
                employee_id, movement_type, effective_date, end_date,
                to_department_id, to_section_id, to_position_id, to_work_location_id,
                to_employment_status, to_employment_type, to_supervisor_id,
                decree_number, reason, approved_by, created_by, created_at, updated_at
             ) VALUES (
                {emp_id}, 'hiring', CAST({join_str} AS date), NULL,
                {dept_id}, {sec_id}, {pos_id}, {loc_id},
                {emp_status_str}, {emp_type_str}, {supervisor_id},
                {decree}, {init_reason}, {actor_id}, {actor_id}, NOW(), NOW()
             )"
        )
        .insert()
        .await?;

        // Initial contract record when applicable
        if c_start_str.is_some()
            || matches!(
                emp_type,
                EmploymentType::Pkwt | EmploymentType::Pkwtt | EmploymentType::Probation
            )
        {
            let contract_type = match emp_type {
                EmploymentType::Pkwtt => "pkwtt",
                EmploymentType::Probation => "probation",
                _ => "pkwt_1",
            };
            let contract_number = format!("CTR-{code}-01");
            let contract_start_eff = c_start_str.clone().unwrap_or_else(|| join_str.clone());
            db::query!(
                tx,
                "INSERT INTO employee_contracts (
                    employee_id, contract_number, contract_type, start_date, end_date,
                    status, notes, created_by, created_at, updated_at
                 ) VALUES (
                    {emp_id}, {contract_number}, {contract_type},
                    CAST({contract_start_eff} AS date), CAST({c_end_str} AS date),
                    'active', 'Kontrak kerja awal saat penerimaan karyawan.', {actor_id}, NOW(), NOW()
                 )"
            )
            .insert()
            .await?;
        }

        Ok(emp_id)
    })
    .await?;

    audit::record(
        actor_id,
        "employee_created",
        AUDITABLE_EMPLOYEE,
        Some(emp_id),
        None,
        Some(&audit_new),
        Some("Registrasi data master karyawan baru"),
        None,
        request,
    )
    .await?;

    Ok(emp_id)
}

/// Update non-structural biodata ONLY (never mutates department/position/status/type directly).
pub async fn update_employee_profile(
    emp_id: i64,
    payload: UpdateEmployeeProfilePayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let existing = db::query!(
        "SELECT employee_code, nik, kk_number, education_level, duty_kind, full_name, gender,
                TO_CHAR(join_date, 'YYYY-MM-DD') AS join_date, email, phone, notes
         FROM employees WHERE id = {emp_id} AND deleted_at IS NULL LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let code = payload.employee_code.trim().to_uppercase();
    let nik = payload.nik.trim().to_string();
    let kk_number = payload
        .kk_number
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let education_level = payload
        .education_level
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let duty_kind_str = payload.duty_kind.as_str().to_string();
    let full_name = payload.full_name.trim().to_string();
    let gender = if payload.gender.trim().eq_ignore_ascii_case("P") {
        "P".to_string()
    } else {
        "L".to_string()
    };
    let join_str = payload.join_date.format("%Y-%m-%d").to_string();
    let email = payload.email.map(|s| s.trim().to_lowercase()).filter(|s| !s.is_empty());
    let phone = payload.phone.map(|s| s.trim().to_string()).filter(|s| !s.is_empty());
    let notes = payload.notes.map(|s| s.trim().to_string()).filter(|s| !s.is_empty());

    let dup: i64 = db::query!(
        "SELECT COUNT(*) FROM employees WHERE UPPER(employee_code) = {code} AND id <> {emp_id} AND deleted_at IS NULL"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if dup > 0 {
        invalid!(employee_code => "NIK Karyawan sudah digunakan karyawan lain.");
    }

    let old_code = existing.try_get::<String>("employee_code")?;
    let old_vals = json!({
        "employee_code": old_code,
        "kk_number": existing.try_get::<Option<String>>("kk_number")?,
        "education_level": existing.try_get::<Option<String>>("education_level")?,
        "duty_kind": existing.try_get::<String>("duty_kind")?,
        "full_name": existing.try_get::<String>("full_name")?,
        "gender": existing.try_get::<String>("gender")?,
        "join_date": existing.try_get::<String>("join_date")?,
        "email": existing.try_get::<Option<String>>("email")?,
        "phone": existing.try_get::<Option<String>>("phone")?,
        "notes": existing.try_get::<Option<String>>("notes")?,
    });

    let code_tx = code.clone();
    let nik_tx = nik.clone();
    let kk_tx = kk_number.clone();
    let edu_tx = education_level.clone();
    let duty_tx = duty_kind_str.clone();
    let name_tx = full_name.clone();
    let gender_tx = gender.clone();
    let join_tx = join_str.clone();
    let email_tx = email.clone();
    let phone_tx = phone.clone();
    let notes_tx = notes.clone();

    db::transaction(async move |tx| {
        if !old_code.eq_ignore_ascii_case(&code_tx) {
            let username_taken: i64 = db::query!(
                tx,
                "SELECT COUNT(*) FROM users
                 WHERE UPPER(COALESCE(username, '')) = {code_tx}
                   AND COALESCE(employee_id, -1) <> {emp_id}"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if username_taken > 0 {
                invalid!(employee_code => "NIK Karyawan sudah digunakan sebagai username akun pengguna lain.");
            }
        }

        db::query!(
            tx,
            "UPDATE employees
             SET employee_code = {code_tx}, nik = {nik_tx}, kk_number = {kk_tx}, education_level = {edu_tx},
                 duty_kind = {duty_tx}, full_name = {name_tx}, gender = {gender_tx},
                 join_date = CAST({join_tx} AS date), email = {email_tx}, phone = {phone_tx},
                 notes = {notes_tx}, updated_by = {actor_id}, updated_at = NOW()
             WHERE id = {emp_id}"
        )
        .update()
        .await?;

        if !old_code.eq_ignore_ascii_case(&code_tx) {
            db::query!(
                tx,
                "UPDATE users
                 SET username = {code_tx}, name = {name_tx}, updated_at = NOW()
                 WHERE employee_id = {emp_id}"
            )
            .update()
            .await?;
        }

        Ok(())
    })
    .await?;

    let audit_new = json!({
        "employee_code": code,
        "kk_number": kk_number,
        "education_level": education_level,
        "duty_kind": duty_kind_str,
        "full_name": full_name,
        "gender": gender,
        "join_date": join_str,
        "email": email,
        "phone": phone,
        "notes": notes,
    });
    audit::record(
        actor_id,
        "employee_profile_updated",
        AUDITABLE_EMPLOYEE,
        Some(emp_id),
        Some(&old_vals),
        Some(&audit_new),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(())
}

/// Record an immutable employment movement, closing the previous open movement's `end_date`
/// (compatible with PostgreSQL `trg_guard_employee_movements`) and updating current assignment.
pub async fn record_movement(
    emp_id: i64,
    payload: RecordMovementPayload,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    if let Some(Some(sup_id)) = payload.to_supervisor_id
        && sup_id == emp_id
    {
        invalid!(to_supervisor_id => "Karyawan tidak dapat menjadi atasan bagi dirinya sendiri.");
    }

    let mov_type_str = payload.movement_type.as_str();
    let eff_date = payload.effective_date;
    let eff_str = eff_date.format("%Y-%m-%d").to_string();
    let decree = payload
        .decree_number
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let reason = payload.reason.trim().to_string();
    let req_to_dept = payload.to_department_id;
    let req_to_sec = payload.to_section_id;
    let req_to_pos = payload.to_position_id;
    let req_to_loc = payload.to_work_location_id;
    let req_to_status = payload.to_employment_status.map(|s| s.as_str().to_string());
    let req_to_type = payload.to_employment_type.map(|t| t.as_str().to_string());
    let req_to_sup = payload.to_supervisor_id;

    let (mov_id, audit_old, audit_new, audit_decree, audit_reason) = db::transaction(async move |tx| {
        let emp = db::query!(
            tx,
            "SELECT department_id, section_id, position_id, work_location_id,
                    employment_status, employment_type, supervisor_id
             FROM employees WHERE id = {emp_id} AND deleted_at IS NULL
             FOR UPDATE"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let from_dept: i64 = emp.try_get("department_id")?;
        let from_sec: Option<i64> = emp.try_get("section_id")?;
        let from_pos: i64 = emp.try_get("position_id")?;
        let from_loc: i64 = emp.try_get("work_location_id")?;
        let from_status: String = emp.try_get("employment_status")?;
        let from_type: String = emp.try_get("employment_type")?;
        let from_sup: Option<i64> = emp.try_get("supervisor_id")?;

        let to_dept = req_to_dept.unwrap_or(from_dept);
        let to_sec = req_to_sec.unwrap_or(from_sec);
        let to_pos = req_to_pos.unwrap_or(from_pos);
        let to_loc = req_to_loc.unwrap_or(from_loc);
        let to_status = req_to_status.unwrap_or_else(|| from_status.clone());
        let to_type = req_to_type.unwrap_or_else(|| from_type.clone());
        let to_sup = req_to_sup.unwrap_or(from_sup);

        if to_dept != from_dept {
            let dept_ok: i64 = db::query!(tx, "SELECT COUNT(*) FROM departments WHERE id = {to_dept}")
                .scalar()
                .await?
                .unwrap_or(0);
            if dept_ok == 0 {
                invalid!(to_department_id => "Departemen tujuan tidak ditemukan.");
            }
        }
        if let Some(sec_id) = to_sec
            && (Some(sec_id) != from_sec || to_dept != from_dept)
        {
            let sec_dept: Option<i64> = db::query!(tx, "SELECT department_id FROM sections WHERE id = {sec_id} LIMIT 1")
                .scalar()
                .await?;
            if sec_dept != Some(to_dept) {
                invalid!(to_section_id => "Bagian tujuan tidak berada di bawah departemen tujuan.");
            }
        }
        if to_pos != from_pos || to_dept != from_dept {
            let pos_dept: Option<i64> =
                db::query!(tx, "SELECT department_id FROM positions WHERE id = {to_pos} LIMIT 1")
                    .scalar()
                    .await?;
            if pos_dept != Some(to_dept) {
                invalid!(to_position_id => "Jabatan tujuan tidak berada di bawah departemen tujuan.");
            }
        }
        if to_loc != from_loc {
            let loc_ok: i64 = db::query!(tx, "SELECT COUNT(*) FROM work_locations WHERE id = {to_loc}")
                .scalar()
                .await?
                .unwrap_or(0);
            if loc_ok == 0 {
                invalid!(to_work_location_id => "Lokasi kerja tujuan tidak ditemukan.");
            }
        }
        if let Some(sup_id) = to_sup
            && Some(sup_id) != from_sup
        {
            let sup_ok: i64 =
                db::query!(tx, "SELECT COUNT(*) FROM employees WHERE id = {sup_id} AND deleted_at IS NULL")
                    .scalar()
                    .await?
                    .unwrap_or(0);
            if sup_ok == 0 {
                invalid!(to_supervisor_id => "Atasan tujuan tidak ditemukan.");
            }
        }

        let audit_old = json!({
            "department_id": from_dept,
            "section_id": from_sec,
            "position_id": from_pos,
            "work_location_id": from_loc,
            "employment_status": from_status,
            "employment_type": from_type,
            "supervisor_id": from_sup,
        });
        let audit_new = json!({
            "department_id": to_dept,
            "section_id": to_sec,
            "position_id": to_pos,
            "work_location_id": to_loc,
            "employment_status": to_status,
            "employment_type": to_type,
            "supervisor_id": to_sup,
            "movement_type": mov_type_str,
            "effective_date": eff_str,
            "decree_number": decree,
        });

        let current = db::query!(
            tx,
            "SELECT id, TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff
             FROM employee_movements
             WHERE employee_id = {emp_id} AND end_date IS NULL
             ORDER BY effective_date DESC, id DESC
             LIMIT 1
             FOR UPDATE"
        )
        .select_one()
        .await?;

        if let Some(cur) = current {
            let cur_id: i64 = cur.try_get("id")?;
            let cur_eff_str: String = cur.try_get("eff")?;
            if let Ok(cur_eff) = NaiveDate::parse_from_str(&cur_eff_str, "%Y-%m-%d") {
                if eff_date < cur_eff {
                    invalid!(
                        effective_date => format!(
                            "Tanggal efektif mutasi ({}) tidak boleh lebih awal dari histori aktif terakhir ({}).",
                            eff_date.format("%d/%m/%Y"),
                            cur_eff.format("%d/%m/%Y")
                        )
                    );
                }
                let closing = (eff_date - Duration::days(1)).max(cur_eff);
                let closing_str = closing.format("%Y-%m-%d").to_string();
                db::query!(
                    tx,
                    "UPDATE employee_movements SET end_date = CAST({closing_str} AS date), updated_at = NOW() WHERE id = {cur_id}"
                )
                .update()
                .await?;
            }
        }

        let inserted = db::query!(
            tx,
            "INSERT INTO employee_movements (
                employee_id, movement_type, effective_date, end_date,
                from_department_id, to_department_id,
                from_section_id, to_section_id,
                from_position_id, to_position_id,
                from_work_location_id, to_work_location_id,
                from_employment_status, to_employment_status,
                from_employment_type, to_employment_type,
                from_supervisor_id, to_supervisor_id,
                decree_number, reason, approved_by, created_by, created_at, updated_at
             ) VALUES (
                {emp_id}, {mov_type_str}, CAST({eff_str} AS date), NULL,
                {from_dept}, {to_dept},
                {from_sec}, {to_sec},
                {from_pos}, {to_pos},
                {from_loc}, {to_loc},
                {from_status}, {to_status},
                {from_type}, {to_type},
                {from_sup}, {to_sup},
                {decree}, {reason}, {actor_id}, {actor_id}, NOW(), NOW()
             ) RETURNING id"
        )
        .select_one()
        .await?
        .expect("movement id");
        let mov_id: i64 = inserted.try_get("id")?;

        db::query!(
            tx,
            "UPDATE employees
             SET department_id = {to_dept}, section_id = {to_sec}, position_id = {to_pos},
                 work_location_id = {to_loc}, employment_status = {to_status},
                 employment_type = {to_type}, supervisor_id = {to_sup},
                 updated_by = {actor_id}, updated_at = NOW()
             WHERE id = {emp_id}"
        )
        .update()
        .await?;

        Ok((mov_id, audit_old, audit_new, decree, reason))
    })
    .await?;

    audit::record(
        actor_id,
        "employee_movement_recorded",
        AUDITABLE_MOVEMENT,
        Some(mov_id),
        Some(&audit_old),
        Some(&audit_new),
        Some(&audit_reason),
        audit_decree.as_deref(),
        request,
    )
    .await?;

    Ok(mov_id)
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ContractType {
    Probation,
    Pkwt1,
    Pkwt2,
    Pkwt3,
    Pkwtt,
}

impl ContractType {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Probation => "probation",
            Self::Pkwt1 => "pkwt_1",
            Self::Pkwt2 => "pkwt_2",
            Self::Pkwt3 => "pkwt_3",
            Self::Pkwtt => "pkwtt",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim() {
            "probation" => Some(Self::Probation),
            "pkwt_1" => Some(Self::Pkwt1),
            "pkwt_2" => Some(Self::Pkwt2),
            "pkwt_3" => Some(Self::Pkwt3),
            "pkwtt" => Some(Self::Pkwtt),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Probation => "Masa Percobaan",
            Self::Pkwt1 => "PKWT Tahap 1",
            Self::Pkwt2 => "PKWT Tahap 2",
            Self::Pkwt3 => "PKWT Tahap 3",
            Self::Pkwtt => "PKWTT (Karyawan Tetap)",
        }
    }

    pub const fn employment_type(self) -> EmploymentType {
        match self {
            Self::Probation => EmploymentType::Probation,
            Self::Pkwt1 | Self::Pkwt2 | Self::Pkwt3 => EmploymentType::Pkwt,
            Self::Pkwtt => EmploymentType::Pkwtt,
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ContractStatus {
    Active,
    Completed,
    Renewed,
    ConvertedKartap,
    Terminated,
}

impl ContractStatus {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Active => "active",
            Self::Completed => "completed",
            Self::Renewed => "renewed",
            Self::ConvertedKartap => "converted_kartap",
            Self::Terminated => "terminated",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim() {
            "active" => Some(Self::Active),
            "completed" => Some(Self::Completed),
            "renewed" => Some(Self::Renewed),
            "converted_kartap" => Some(Self::ConvertedKartap),
            "terminated" => Some(Self::Terminated),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Active => "Aktif",
            Self::Completed => "Selesai",
            Self::Renewed => "Diperpanjang",
            Self::ConvertedKartap => "Diangkat Karyawan Tetap (PKWTT)",
            Self::Terminated => "Diakhiri",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum DocumentType {
    Ktp,
    Kk,
    Ijazah,
    Pkwt,
    SkPengangkatan,
    Sertifikat,
    Skck,
    SuratKesehatan,
    Lainnya,
}

impl DocumentType {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Ktp => "ktp",
            Self::Kk => "kk",
            Self::Ijazah => "ijazah",
            Self::Pkwt => "pkwt",
            Self::SkPengangkatan => "sk_pengangkatan",
            Self::Sertifikat => "sertifikat",
            Self::Skck => "skck",
            Self::SuratKesehatan => "surat_kesehatan",
            Self::Lainnya => "lainnya",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim() {
            "ktp" => Some(Self::Ktp),
            "kk" => Some(Self::Kk),
            "ijazah" => Some(Self::Ijazah),
            "pkwt" => Some(Self::Pkwt),
            "sk_pengangkatan" => Some(Self::SkPengangkatan),
            "sertifikat" => Some(Self::Sertifikat),
            "skck" => Some(Self::Skck),
            "surat_kesehatan" => Some(Self::SuratKesehatan),
            "lainnya" => Some(Self::Lainnya),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Ktp => "KTP",
            Self::Kk => "Kartu Keluarga",
            Self::Ijazah => "Ijazah Terakhir",
            Self::Pkwt => "Dokumen PKWT",
            Self::SkPengangkatan => "SK Pengangkatan / Mutasi",
            Self::Sertifikat => "Sertifikat Pelatihan / Kompetensi",
            Self::Skck => "SKCK",
            Self::SuratKesehatan => "Surat Keterangan Sehat",
            Self::Lainnya => "Dokumen Lainnya",
        }
    }
}

pub async fn can_view_employee(user: &User, employee_id: i64) -> laravel::Result<bool> {
    if user.can("employees.view-any").await? {
        return Ok(true);
    }
    Ok(user.employee_id == Some(employee_id) && user.can("employees.view-self").await?)
}

fn next_unique_filename(orig_name: &str) -> String {
    let seq = FILE_SEQ.fetch_add(1, Ordering::Relaxed);
    let nanos = chrono::Local::now().timestamp_nanos_opt().unwrap_or(0) as u64;
    let ext = std::path::Path::new(orig_name)
        .extension()
        .and_then(|s| s.to_str())
        .map(|s| s.chars().filter(|c| c.is_ascii_alphanumeric()).collect::<String>())
        .filter(|s| !s.is_empty());
    match ext {
        Some(e) => format!("{nanos:016x}-{seq:06}.{e}"),
        None => format!("{nanos:016x}-{seq:06}"),
    }
}

pub struct AddContractPayload<'a> {
    pub contract_number: &'a str,
    pub contract_type: ContractType,
    pub start_date: NaiveDate,
    pub end_date: Option<NaiveDate>,
    pub status: ContractStatus,
    pub notes: Option<&'a str>,
    pub file: Option<(Vec<u8>, String)>,
}

pub async fn add_contract(
    employee_id: i64,
    payload: AddContractPayload<'_>,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let emp_row = db::query!(
        "SELECT id, department_id, section_id, position_id, work_location_id,
                employment_status, employment_type, supervisor_id,
                TO_CHAR(contract_start, 'YYYY-MM-DD') AS cs_str,
                TO_CHAR(contract_end, 'YYYY-MM-DD') AS ce_str
         FROM employees WHERE id = {employee_id} AND deleted_at IS NULL LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let contract_no = payload.contract_number.trim().to_ascii_uppercase();
    if contract_no.is_empty() {
        invalid!(contract_number => "Nomor kontrak wajib diisi.");
    }
    let dup: i64 = db::query!("SELECT COUNT(*) FROM employee_contracts WHERE UPPER(contract_number) = {contract_no}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(contract_number => "Nomor kontrak sudah terdaftar.");
    }

    if let Some(end_d) = payload.end_date
        && end_d < payload.start_date
    {
        invalid!(contract_end_date => "Tanggal akhir kontrak tidak boleh sebelum tanggal mulai.");
    }

    let document_path = match payload.file {
        Some((bytes, orig_name)) if !bytes.is_empty() => {
            let rel = format!("employees/contracts/{employee_id}/{}", next_unique_filename(&orig_name));
            Some(storage_compat::put_private_bytes(&rel, bytes).await?)
        }
        _ => None,
    };

    let c_type_str = payload.contract_type.as_str().to_string();
    let status_str = payload.status.as_str().to_string();
    let start_str = payload.start_date.format("%Y-%m-%d").to_string();
    let effective_end_date = if payload.contract_type == ContractType::Pkwtt {
        None
    } else {
        payload.end_date
    };
    let end_str = effective_end_date.map(|d| d.format("%Y-%m-%d").to_string());
    let notes_opt = payload
        .notes
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    let prior_status = if payload.contract_type == ContractType::Pkwtt {
        ContractStatus::ConvertedKartap.as_str()
    } else {
        ContractStatus::Renewed.as_str()
    }
    .to_string();
    let is_active = payload.status == ContractStatus::Active;

    let cno_tx = contract_no.clone();
    let ct_tx = c_type_str.clone();
    let st_tx = status_str.clone();
    let s_tx = start_str.clone();
    let e_tx = end_str.clone();
    let dp_tx = document_path.clone();
    let n_tx = notes_opt.clone();
    let new_emp_type = payload.contract_type.employment_type();
    let new_emp_type_str = new_emp_type.as_str().to_string();
    let start_date_val = payload.start_date;
    let contract_type_label = payload.contract_type.label();
    let old_type_str: String = emp_row.try_get("employment_type")?;
    let old_cs: Option<String> = emp_row.try_get("cs_str")?;
    let old_ce: Option<String> = emp_row.try_get("ce_str")?;

    let (contract_id, recorded_mov_audit) = db::transaction(async move |tx| {
        let locked_emp = db::query!(
            tx,
            "SELECT department_id, section_id, position_id, work_location_id,
                    employment_status, employment_type, supervisor_id
             FROM employees WHERE id = {employee_id} AND deleted_at IS NULL
             FOR UPDATE"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let cur_dept: i64 = locked_emp.try_get("department_id")?;
        let cur_sec: Option<i64> = locked_emp.try_get("section_id")?;
        let cur_pos: i64 = locked_emp.try_get("position_id")?;
        let cur_loc: i64 = locked_emp.try_get("work_location_id")?;
        let cur_status: String = locked_emp.try_get("employment_status")?;
        let cur_type: String = locked_emp.try_get("employment_type")?;
        let cur_sup: Option<i64> = locked_emp.try_get("supervisor_id")?;

        if is_active {
            db::query!(
                tx,
                "UPDATE employee_contracts
                 SET status = {prior_status}, updated_at = NOW()
                 WHERE employee_id = {employee_id} AND status = 'active'"
            )
            .update()
            .await?;
        }

        let row = db::query!(
            tx,
            "INSERT INTO employee_contracts
                (employee_id, contract_number, contract_type, start_date, end_date,
                 status, document_path, notes, created_by, created_at, updated_at)
             VALUES
                ({employee_id}, {cno_tx}, {ct_tx}, CAST({s_tx} AS date), CAST({e_tx} AS date),
                 {st_tx}, {dp_tx}, {n_tx}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("contract id");
        let cid: i64 = row.try_get("id")?;

        let mut mov_audit: Option<(i64, String, serde_json::Value, serde_json::Value)> = None;
        if is_active {
            let needs_type_movement = cur_type != new_emp_type_str;
            if needs_type_movement {
                let current_mov = db::query!(
                    tx,
                    "SELECT id, TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff
                     FROM employee_movements
                     WHERE employee_id = {employee_id} AND end_date IS NULL
                     ORDER BY effective_date DESC, id DESC
                     LIMIT 1
                     FOR UPDATE"
                )
                .select_one()
                .await?;

                if let Some(cm) = current_mov {
                    let cm_id: i64 = cm.try_get("id")?;
                    let cm_eff_str: String = cm.try_get("eff")?;
                    if let Ok(cm_eff) = NaiveDate::parse_from_str(&cm_eff_str, "%Y-%m-%d") {
                        if start_date_val < cm_eff {
                            invalid!(
                                contract_start_date => format!(
                                    "Tanggal mulai kontrak ({}) tidak boleh lebih awal dari histori aktif terakhir ({}).",
                                    start_date_val.format("%d/%m/%Y"),
                                    cm_eff.format("%d/%m/%Y")
                                )
                            );
                        }
                        let closing = (start_date_val - Duration::days(1)).max(cm_eff);
                        let closing_str = closing.format("%Y-%m-%d").to_string();
                        db::query!(
                            tx,
                            "UPDATE employee_movements SET end_date = CAST({closing_str} AS date), updated_at = NOW() WHERE id = {cm_id}"
                        )
                        .update()
                        .await?;
                    }
                }

                let mov_type = if new_emp_type == EmploymentType::Pkwtt {
                    MovementType::KartapConversion.as_str()
                } else {
                    MovementType::ContractRenewal.as_str()
                };
                let mov_reason = format!("Pembaruan jenis kontrak ke {contract_type_label} ({cno_tx}).");
                let m_ins = db::query!(
                    tx,
                    "INSERT INTO employee_movements (
                        employee_id, movement_type, effective_date, end_date,
                        from_department_id, to_department_id,
                        from_section_id, to_section_id,
                        from_position_id, to_position_id,
                        from_work_location_id, to_work_location_id,
                        from_employment_status, to_employment_status,
                        from_employment_type, to_employment_type,
                        from_supervisor_id, to_supervisor_id,
                        decree_number, reason, approved_by, created_by, created_at, updated_at
                     ) VALUES (
                        {employee_id}, {mov_type}, CAST({s_tx} AS date), NULL,
                        {cur_dept}, {cur_dept},
                        {cur_sec}, {cur_sec},
                        {cur_pos}, {cur_pos},
                        {cur_loc}, {cur_loc},
                        {cur_status}, 'active',
                        {cur_type}, {new_emp_type_str},
                        {cur_sup}, {cur_sup},
                        {cno_tx}, {mov_reason}, {actor_id}, {actor_id}, NOW(), NOW()
                     ) RETURNING id"
                )
                .select_one()
                .await?
                .expect("movement id");
                let mid: i64 = m_ins.try_get("id")?;
                mov_audit = Some((
                    mid,
                    mov_reason,
                    json!({ "employment_type": cur_type, "employment_status": cur_status }),
                    json!({
                        "employment_type": new_emp_type_str,
                        "employment_status": "active",
                        "movement_type": mov_type,
                        "effective_date": s_tx,
                        "decree_number": cno_tx,
                    }),
                ));
            }

            let next_emp_type = if needs_type_movement {
                new_emp_type_str.as_str()
            } else {
                cur_type.as_str()
            };
            let next_emp_status = if needs_type_movement {
                "active"
            } else {
                cur_status.as_str()
            };

            db::query!(
                tx,
                "UPDATE employees
                 SET employment_type = {next_emp_type},
                     employment_status = {next_emp_status},
                     contract_start = CAST({s_tx} AS date),
                     contract_end = CAST({e_tx} AS date),
                     updated_by = {actor_id},
                     updated_at = NOW()
                 WHERE id = {employee_id}"
            )
            .update()
            .await?;
        }

        Ok((cid, mov_audit))
    })
    .await?;

    if let Some((mov_id, mov_reason, mov_old, mov_new)) = recorded_mov_audit {
        audit::record(
            actor_id,
            "employee_movement_recorded",
            AUDITABLE_MOVEMENT,
            Some(mov_id),
            Some(&mov_old),
            Some(&mov_new),
            Some(&mov_reason),
            Some(&contract_no),
            request,
        )
        .await?;
    }

    let old_audit = json!({
        "employment_type": old_type_str,
        "contract_start": old_cs,
        "contract_end": old_ce,
    });
    let new_audit = json!({
        "contract_number": contract_no,
        "contract_type": c_type_str,
        "start_date": start_str,
        "end_date": end_str,
        "status": status_str,
    });
    let action_name = if is_active {
        "employee_contract_added"
    } else {
        "employee_contract_archived"
    };
    audit::record(
        actor_id,
        action_name,
        AUDITABLE_CONTRACT,
        Some(contract_id),
        Some(&old_audit),
        Some(&new_audit),
        Some(notes_opt.as_deref().unwrap_or(if is_active {
            "Penambahan kontrak kerja karyawan"
        } else {
            "Pencatatan histori kontrak karyawan"
        })),
        Some(&contract_no),
        request,
    )
    .await?;

    Ok(contract_id)
}

pub struct UploadDocumentPayload<'a> {
    pub document_type: DocumentType,
    pub title: &'a str,
    pub document_number: Option<&'a str>,
    pub issued_date: Option<NaiveDate>,
    pub expiry_date: Option<NaiveDate>,
    pub notes: Option<&'a str>,
    pub bytes: Vec<u8>,
    pub original_filename: String,
    pub mime_type: String,
}

pub async fn upload_document(
    employee_id: i64,
    payload: UploadDocumentPayload<'_>,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let exists: Option<i64> =
        db::query!("SELECT id FROM employees WHERE id = {employee_id} AND deleted_at IS NULL LIMIT 1")
            .scalar()
            .await?;
    if exists.is_none() {
        return Err(laravel::abort(404));
    }

    if let (Some(iss), Some(exp)) = (payload.issued_date, payload.expiry_date)
        && exp < iss
    {
        invalid!(doc_expiry_date => "Tanggal kedaluwarsa dokumen tidak boleh sebelum tanggal terbit.");
    }

    let file_size = payload.bytes.len() as i64;
    let rel_path = format!(
        "employees/documents/{employee_id}/{}",
        next_unique_filename(&payload.original_filename)
    );
    storage_compat::put_private_bytes(&rel_path, payload.bytes).await?;

    let doc_type = payload.document_type.as_str().to_string();
    let title = payload.title.trim().to_string();
    let doc_num = payload
        .document_number
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);
    let iss_str = payload.issued_date.map(|d| d.format("%Y-%m-%d").to_string());
    let exp_str = payload.expiry_date.map(|d| d.format("%Y-%m-%d").to_string());
    let notes = payload
        .notes
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    let orig_name = payload.original_filename;
    let mime = payload.mime_type;

    let row = db::query!(
        "INSERT INTO employee_documents
            (employee_id, document_type, title, document_number, file_path,
             original_filename, mime_type, file_size, issued_date, expiry_date,
             uploaded_by, notes, created_at, updated_at)
         VALUES
            ({employee_id}, {doc_type}, {title}, {doc_num}, {rel_path},
             {orig_name}, {mime}, {file_size}, CAST({iss_str} AS date), CAST({exp_str} AS date),
             {actor_id}, {notes}, NOW(), NOW())
         RETURNING id"
    )
    .select_one()
    .await?
    .expect("document id");
    let doc_id: i64 = row.try_get("id")?;

    let new_v = json!({
        "employee_id": employee_id,
        "document_type": doc_type,
        "title": title,
        "document_number": doc_num,
        "original_filename": orig_name,
    });
    audit::record(
        actor_id,
        "employee_document_uploaded",
        AUDITABLE_DOCUMENT,
        Some(doc_id),
        None,
        Some(&new_v),
        Some("Unggah dokumen karyawan"),
        None,
        request,
    )
    .await?;

    Ok(doc_id)
}

pub async fn delete_document(
    employee_id: i64,
    document_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT id, employee_id, document_type, title, document_number, file_path, original_filename
         FROM employee_documents
         WHERE id = {document_id} AND employee_id = {employee_id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let file_path: String = row.try_get("file_path")?;
    let old_v = json!({
        "employee_id": employee_id,
        "document_type": row.try_get::<String>("document_type")?,
        "title": row.try_get::<String>("title")?,
        "document_number": row.try_get::<Option<String>>("document_number")?,
        "original_filename": row.try_get::<String>("original_filename")?,
    });

    db::query!("DELETE FROM employee_documents WHERE id = {document_id}")
        .delete()
        .await?;
    if !file_path.starts_with("masterlist:") {
        storage_compat::delete_private_file(&file_path).await?;
    }

    audit::record(
        actor_id,
        "employee_document_deleted",
        AUDITABLE_DOCUMENT,
        Some(document_id),
        Some(&old_v),
        None,
        Some(reason.trim()),
        None,
        request,
    )
    .await?;

    Ok(())
}

#[derive(Clone, Debug, Serialize)]
pub struct ProvisionedCredentials {
    pub user_id: i64,
    pub nik_login: String,
    pub plain_password: String,
    pub email_sent: bool,
    pub recipient_email: Option<String>,
}

pub fn generate_secure_password() -> String {
    // Draw fresh OS CSPRNG entropy via multiple independent RandomState seeds (BCryptGenRandom / getrandom)
    // mixed through SHA-256 so temporary passwords are never predictable from timestamps or counters.
    let mut hasher = Sha256::new();
    for i in 0_u8..4 {
        let rs = RandomState::new();
        let mut h = rs.build_hasher();
        h.write_u8(i);
        hasher.update(h.finish().to_le_bytes());
    }
    hasher.update(FILE_SEQ.fetch_add(1, Ordering::Relaxed).to_le_bytes());
    let digest = hasher.finalize();

    let digits = (u32::from_le_bytes([digest[0], digest[1], digest[2], digest[3]]) % 9000) + 1000;
    const UPPER: &[u8] = b"ABCDEFGHJKLMNPQRSTUVWXYZ";
    const LOWER: &[u8] = b"abcdefghjkmnpqrstuvwxyz";
    let c1 = UPPER[(digest[4] as usize) % UPPER.len()] as char;
    let c2 = LOWER[(digest[5] as usize) % LOWER.len()] as char;
    let c3 = UPPER[(digest[6] as usize) % UPPER.len()] as char;
    let c4 = LOWER[(digest[7] as usize) % LOWER.len()] as char;
    let c5 = UPPER[(digest[8] as usize) % UPPER.len()] as char;
    let c6 = LOWER[(digest[9] as usize) % LOWER.len()] as char;
    format!("Yhs-{digits}{c1}{c2}{c3}{c4}{c5}{c6}")
}

pub async fn provision_account(
    employee_id: i64,
    send_email: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<ProvisionedCredentials> {
    let emp_row = db::query!(
        "SELECT id, employee_code, full_name, email
         FROM employees WHERE id = {employee_id} AND deleted_at IS NULL LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let nik_login = emp_row.try_get::<String>("employee_code")?.trim().to_ascii_uppercase();
    let full_name: String = emp_row.try_get("full_name")?;
    let email_opt = emp_row
        .try_get::<Option<String>>("email")?
        .map(|s| s.trim().to_ascii_lowercase())
        .filter(|s| !s.is_empty());

    if send_email && email_opt.is_none() {
        invalid!(email => format!(
            "Karyawan {full_name} ({nik_login}) tidak memiliki alamat email. Hapus centang kirim email untuk membuat akun login NIK & kata sandi otomatis tanpa email."
        ));
    }

    // Strict lookup ONLY by `employee_id` to prevent hijacking an unrelated admin/user account via email or username!
    let existing_id: Option<i64> = db::query!(
        "SELECT id FROM users WHERE employee_id = {employee_id} ORDER BY id ASC LIMIT 1"
    )
    .scalar()
    .await?;

    let exclude_uid = existing_id.unwrap_or(-1);
    let username_conflict: i64 = db::query!(
        "SELECT COUNT(*) FROM users WHERE UPPER(COALESCE(username, '')) = {nik_login} AND id <> {exclude_uid}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if username_conflict > 0 {
        invalid!(email => format!(
            "Username NIK {nik_login} sudah terdaftar pada akun pengguna lain. Periksa Manajemen Akun terlebih dahulu."
        ));
    }
    if let Some(ref em) = email_opt {
        let email_conflict: i64 = db::query!(
            "SELECT COUNT(*) FROM users WHERE LOWER(COALESCE(email, '')) = {em} AND id <> {exclude_uid}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if email_conflict > 0 {
            invalid!(email => format!(
                "Alamat email {em} sudah digunakan akun pengguna lain. Gunakan email berbeda atau kosongkan email pada profil karyawan."
            ));
        }
    }

    // Prevent non-Super-Admin HRD staff from resetting passwords of privileged admin/manager accounts.
    if let Some(target_uid) = existing_id {
        let privileged_roles: i64 = db::query!(
            "SELECT COUNT(*)
             FROM model_has_roles mhr
             INNER JOIN roles r ON r.id = mhr.role_id
             WHERE mhr.model_id = {target_uid}
               AND mhr.model_type = {SPATIE_USER_MODEL_TYPE}
               AND r.name <> {ROLE_EMPLOYEE}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if privileged_roles > 0 {
            let actor_is_super_admin = match actor_id {
                Some(aid) => {
                    let cnt: i64 = db::query!(
                        "SELECT COUNT(*)
                         FROM model_has_roles mhr
                         INNER JOIN roles r ON r.id = mhr.role_id
                         WHERE mhr.model_id = {aid}
                           AND mhr.model_type = {SPATIE_USER_MODEL_TYPE}
                           AND r.name = {ROLE_SUPER_ADMIN}"
                    )
                    .scalar()
                    .await?
                    .unwrap_or(0);
                    cnt > 0
                }
                None => false,
            };
            if !actor_is_super_admin {
                invalid!(email => "Akun karyawan ini memiliki peran manajemen/admin. Hanya Super Admin yang dapat mereset kata sandinya.");
            }
        }
    }

    let plain_password = generate_secure_password();
    let hashed = hash::make(&plain_password).await?;
    let hashed_str = hashed.as_str().to_string();

    let is_new = existing_id.is_none();
    let uid = if let Some(id) = existing_id {
        db::query!(
            "UPDATE users
             SET name = {full_name},
                 username = {nik_login},
                 email = COALESCE({email_opt}, email),
                 password = {hashed_str},
                 is_active = true,
                 must_change_password = true,
                 updated_at = NOW()
             WHERE id = {id}"
        )
        .update()
        .await?;
        id
    } else {
        let row = db::query!(
            "INSERT INTO users
                (employee_id, name, username, email, password, is_active, must_change_password,
                 password_sent_at, created_at, updated_at)
             VALUES
                ({employee_id}, {full_name}, {nik_login}, {email_opt}, {hashed_str}, true, true,
                 NULL, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("provisioned user id");
        row.try_get("id")?
    };

    let role_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM model_has_roles WHERE model_id = {uid} AND model_type = {SPATIE_USER_MODEL_TYPE}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if role_cnt == 0 {
        let emp_role_id: i64 = match db::query!("SELECT id FROM roles WHERE name = {ROLE_EMPLOYEE} LIMIT 1")
            .scalar()
            .await?
        {
            Some(rid) => rid,
            None => {
                let r = db::query!(
                    "INSERT INTO roles (name, guard_name, created_at, updated_at)
                     VALUES ({ROLE_EMPLOYEE}, 'web', NOW(), NOW()) RETURNING id"
                )
                .select_one()
                .await?
                .expect("employee role id");
                r.try_get("id")?
            }
        };
        db::query!(
            "INSERT INTO model_has_roles (role_id, model_type, model_id)
             VALUES ({emp_role_id}, {SPATIE_USER_MODEL_TYPE}, {uid})
             ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;
    }

    let action = if is_new {
        "employee_account_provisioned"
    } else {
        "employee_password_reset_generated"
    };
    let payload = json!({
        "employee_id": employee_id,
        "nik_login": nik_login,
        "email": email_opt,
        "email_dispatched": false,
    });
    audit::record(
        actor_id,
        action,
        AUDITABLE_USER,
        Some(uid),
        None,
        Some(&payload),
        Some("Generate password login otomatis untuk karyawan"),
        None,
        request,
    )
    .await?;

    Ok(ProvisionedCredentials {
        user_id: uid,
        nik_login,
        plain_password,
        email_sent: false,
        recipient_email: email_opt,
    })
}

#[derive(Clone, Debug, Serialize)]
pub struct BulkProvisionedRow {
    pub employee_code: String,
    pub full_name: String,
    pub department_name: String,
    pub position_name: String,
    pub nik_login: String,
    pub plain_password: String,
    pub status_label: String,
}

#[derive(Clone, Debug, Serialize)]
pub struct BulkProvisionReport {
    pub total_candidates: usize,
    pub created_count: usize,
    pub reset_count: usize,
    pub skipped_existing: usize,
    pub skipped_privileged: usize,
    pub skipped_conflicts: usize,
    pub rows: Vec<BulkProvisionedRow>,
}

/// Bulk-provisions portal login accounts for active/probation employees (optionally filtered by department).
/// Never resets accounts holding non-Employee admin/manager roles.
pub async fn bulk_provision_accounts(
    department_id: Option<i64>,
    reset_existing: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<BulkProvisionReport> {
    let emp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, e.email,
                COALESCE(d.name, '-') AS dept_name,
                COALESCE(p.name, '-') AS pos_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')
           AND (CAST({department_id} AS bigint) IS NULL OR e.department_id = CAST({department_id} AS bigint))
         ORDER BY d.name ASC, e.employee_code ASC"
    )
    .select()
    .await?;

    let emp_role_id: i64 = match db::query!("SELECT id FROM roles WHERE name = {ROLE_EMPLOYEE} LIMIT 1")
        .scalar()
        .await?
    {
        Some(rid) => rid,
        None => {
            let r = db::query!(
                "INSERT INTO roles (name, guard_name, created_at, updated_at)
                 VALUES ({ROLE_EMPLOYEE}, 'web', NOW(), NOW()) RETURNING id"
            )
            .select_one()
            .await?
            .expect("employee role id");
            r.try_get("id")?
        }
    };

    // Batch-load existing users & privileged role holders to avoid N+1 queries
    let user_rows = db::query!("SELECT id, employee_id, UPPER(COALESCE(username, '')) AS uname FROM users")
        .select()
        .await?;
    let mut user_by_emp: std::collections::HashMap<i64, i64> = std::collections::HashMap::new();
    let mut username_owner: std::collections::HashMap<String, i64> = std::collections::HashMap::new();
    for ur in user_rows {
        let uid: i64 = ur.try_get("id")?;
        let eid: Option<i64> = ur.try_get("employee_id")?;
        let uname: String = ur.try_get("uname")?;
        if let Some(emp_id) = eid {
            user_by_emp.entry(emp_id).or_insert(uid);
        }
        if !uname.is_empty() {
            username_owner.entry(uname).or_insert(uid);
        }
    }

    let priv_rows = db::query!(
        "SELECT DISTINCT mhr.model_id
         FROM model_has_roles mhr
         INNER JOIN roles r ON r.id = mhr.role_id
         WHERE mhr.model_type = {SPATIE_USER_MODEL_TYPE}
           AND r.name <> {ROLE_EMPLOYEE}"
    )
    .select()
    .await?;
    let mut privileged_uids: std::collections::HashSet<i64> = std::collections::HashSet::with_capacity(priv_rows.len());
    for pr in priv_rows {
        privileged_uids.insert(pr.try_get("model_id")?);
    }

    let mut created_count = 0usize;
    let mut reset_count = 0usize;
    let mut skipped_existing = 0usize;
    let mut skipped_privileged = 0usize;
    let mut skipped_conflicts = 0usize;
    let mut generated_rows: Vec<BulkProvisionedRow> = Vec::new();
    let total_candidates = emp_rows.len();

    for er in emp_rows {
        let emp_id: i64 = er.try_get("id")?;
        let nik_login = er.try_get::<String>("employee_code")?.trim().to_ascii_uppercase();
        if nik_login.is_empty() {
            skipped_conflicts += 1;
            continue;
        }
        let full_name: String = er.try_get("full_name")?;
        let dept_name: String = er.try_get("dept_name")?;
        let pos_name: String = er.try_get("pos_name")?;
        let email_opt = er
            .try_get::<Option<String>>("email")?
            .map(|s| s.trim().to_ascii_lowercase())
            .filter(|s| !s.is_empty());

        let existing_uid = user_by_emp.get(&emp_id).copied();
        if let Some(uid) = existing_uid {
            if !reset_existing {
                skipped_existing += 1;
                continue;
            }
            if privileged_uids.contains(&uid) {
                skipped_privileged += 1;
                continue;
            }
        }

        if let Some(&owner_uid) = username_owner.get(&nik_login)
            && Some(owner_uid) != existing_uid
        {
            skipped_conflicts += 1;
            continue;
        }

        let plain_password = generate_secure_password();
        let hashed = hash::make(&plain_password).await?;
        let hashed_str = hashed.as_str().to_string();

        let (uid, status_label) = if let Some(id) = existing_uid {
            db::query!(
                "UPDATE users
                 SET name = {full_name},
                     username = {nik_login},
                     password = {hashed_str},
                     is_active = true,
                     must_change_password = true,
                     password_sent_at = NULL,
                     updated_at = NOW()
                 WHERE id = {id}"
            )
            .update()
            .await?;
            reset_count += 1;
            (id, "Sandi Direset".to_string())
        } else {
            // Avoid email unique constraint conflict if an employee shares an email with an existing user
            let safe_email = if let Some(ref em) = email_opt {
                let ecnt: i64 = db::query!(
                    "SELECT COUNT(*) FROM users WHERE LOWER(COALESCE(email, '')) = {em}"
                )
                .scalar()
                .await?
                .unwrap_or(0);
                if ecnt > 0 { None } else { Some(em.clone()) }
            } else {
                None
            };
            let row = db::query!(
                "INSERT INTO users
                    (employee_id, name, username, email, password, is_active, must_change_password,
                     password_sent_at, created_at, updated_at)
                 VALUES
                    ({emp_id}, {full_name}, {nik_login}, {safe_email}, {hashed_str}, true, true,
                     NULL, NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("bulk provisioned user id");
            let new_uid: i64 = row.try_get("id")?;
            user_by_emp.insert(emp_id, new_uid);
            username_owner.insert(nik_login.clone(), new_uid);
            created_count += 1;
            (new_uid, "Akun Baru".to_string())
        };

        db::query!(
            "INSERT INTO model_has_roles (role_id, model_type, model_id)
             VALUES ({emp_role_id}, {SPATIE_USER_MODEL_TYPE}, {uid})
             ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;

        generated_rows.push(BulkProvisionedRow {
            employee_code: nik_login.clone(),
            full_name,
            department_name: dept_name,
            position_name: pos_name,
            nik_login,
            plain_password,
            status_label,
        });
    }

    let audit_val = json!({
        "department_id": department_id,
        "reset_existing": reset_existing,
        "total_candidates": total_candidates,
        "created_count": created_count,
        "reset_count": reset_count,
        "skipped_existing": skipped_existing,
        "skipped_privileged": skipped_privileged,
        "skipped_conflicts": skipped_conflicts,
    });
    audit::record(
        actor_id,
        "employee_accounts_bulk_provisioned",
        AUDITABLE_USER,
        None,
        None,
        Some(&audit_val),
        Some("Generate akun portal karyawan secara massal"),
        None,
        request,
    )
    .await?;

    Ok(BulkProvisionReport {
        total_candidates,
        created_count,
        reset_count,
        skipped_existing,
        skipped_privileged,
        skipped_conflicts,
        rows: generated_rows,
    })
}

pub async fn change_own_password(
    user: &User,
    current_password: &str,
    new_password: &str,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if !hash::check(current_password, &user.password).await {
        invalid!(current_password => "Kata sandi saat ini tidak sesuai.");
    }
    if new_password.len() < 8 {
        invalid!(new_password => "Kata sandi baru minimal 8 karakter.");
    }

    let hashed = hash::make(new_password).await?;
    let hashed_str = hashed.as_str().to_string();
    let uid = user.id;

    db::query!(
        "UPDATE users
         SET password = {hashed_str}, must_change_password = false, updated_at = NOW()
         WHERE id = {uid}"
    )
    .update()
    .await?;

    let audit_val = json!({ "must_change_password": false });
    audit::record(
        Some(uid),
        "user_password_changed",
        AUDITABLE_USER,
        Some(uid),
        None,
        Some(&audit_val),
        Some("Pengguna memperbarui kata sandi akun"),
        None,
        request,
    )
    .await?;

    Ok(())
}
