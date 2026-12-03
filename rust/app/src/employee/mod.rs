pub mod masterlist_import;

use chrono::{Duration, NaiveDate};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;

const AUDITABLE_EMPLOYEE: &str = r"App\Modules\Employee\Models\Employee";
const AUDITABLE_MOVEMENT: &str = r"App\Modules\Employee\Models\EmployeeMovement";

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
    pub full_name: String,
    pub gender: String,
    pub join_date: NaiveDate,
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub position_id: i64,
    pub employment_type: EmploymentType,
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
        "employment_status": emp_status_str,
        "work_location_id": loc_id,
    });

    let emp_id = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "INSERT INTO employees (
                employee_code, nik, full_name, gender, join_date,
                department_id, section_id, position_id, employment_type,
                contract_start, contract_end, supervisor_id, work_location_id,
                employment_status, email, phone, notes, created_by, updated_by, created_at, updated_at
             ) VALUES (
                {code}, {nik}, {full_name}, {gender}, CAST({join_str} AS date),
                {dept_id}, {sec_id}, {pos_id}, {emp_type_str},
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
        "SELECT employee_code, nik, full_name, gender, TO_CHAR(join_date, 'YYYY-MM-DD') AS join_date,
                email, phone, notes
         FROM employees WHERE id = {emp_id} AND deleted_at IS NULL LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let code = payload.employee_code.trim().to_uppercase();
    let nik = payload.nik.trim().to_string();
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

    let old_vals = json!({
        "employee_code": existing.try_get::<String>("employee_code")?,
        "full_name": existing.try_get::<String>("full_name")?,
        "gender": existing.try_get::<String>("gender")?,
        "join_date": existing.try_get::<String>("join_date")?,
        "email": existing.try_get::<Option<String>>("email")?,
        "phone": existing.try_get::<Option<String>>("phone")?,
        "notes": existing.try_get::<Option<String>>("notes")?,
    });

    db::query!(
        "UPDATE employees
         SET employee_code = {code}, nik = {nik}, full_name = {full_name}, gender = {gender},
             join_date = CAST({join_str} AS date), email = {email}, phone = {phone},
             notes = {notes}, updated_by = {actor_id}, updated_at = NOW()
         WHERE id = {emp_id}"
    )
    .update()
    .await?;

    let audit_new = json!({
        "employee_code": code,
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

    let emp = db::query!(
        "SELECT department_id, section_id, position_id, work_location_id,
                employment_status, employment_type, supervisor_id
         FROM employees WHERE id = {emp_id} AND deleted_at IS NULL LIMIT 1"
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

    let to_dept = payload.to_department_id.unwrap_or(from_dept);
    let to_sec = payload.to_section_id.unwrap_or(from_sec);
    let to_pos = payload.to_position_id.unwrap_or(from_pos);
    let to_loc = payload.to_work_location_id.unwrap_or(from_loc);
    let to_status = payload
        .to_employment_status
        .map(|s| s.as_str().to_string())
        .unwrap_or_else(|| from_status.clone());
    let to_type = payload
        .to_employment_type
        .map(|t| t.as_str().to_string())
        .unwrap_or_else(|| from_type.clone());
    let to_sup = payload.to_supervisor_id.unwrap_or(from_sup);
    let mov_type_str = payload.movement_type.as_str();
    let eff_date = payload.effective_date;
    let eff_str = eff_date.format("%Y-%m-%d").to_string();
    let decree = payload
        .decree_number
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let reason = payload.reason.trim().to_string();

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

    let (mov_id, audit_decree, audit_reason) = db::transaction(async move |tx| {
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

        Ok((mov_id, decree, reason))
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
