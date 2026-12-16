use std::collections::{BTreeMap, HashMap};
use std::io::Cursor;
use std::path::Path;

use calamine::{Data, Reader, open_workbook_auto_from_rs};
use chrono::{Datelike, Duration, NaiveDate};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::employee::{DutyKind, EmploymentStatus, EmploymentType};

const AUDITABLE_EMPLOYEE: &str = r"App\Modules\Employee\Models\Employee";

#[derive(Debug, Serialize)]
pub struct MasterlistImportReport {
    pub total_read: usize,
    pub created: usize,
    pub updated: usize,
    pub skipped: usize,
    pub active_imported: usize,
    pub exited_imported: usize,
    pub sections_created: usize,
    pub positions_created: usize,
    pub errors: Vec<String>,
}

struct ParsedRow {
    employee_code: String,
    nik: String,
    has_real_ktp: bool,
    kk_number: Option<String>,
    education_level: Option<String>,
    full_name: String,
    gender: String,
    join_date: String,
    dept_code: String,
    dept_name: String,
    job_family: String,
    position_name: String,
    department_id: i64,
    position_id: i64,
    employment_type: String,
    duty_kind: String,
    contract_start: String,
    contract_end: Option<String>,
    work_location_id: i64,
    employment_status: String,
    email: Option<String>,
    phone: Option<String>,
    notes: String,
    is_active_row: bool,
    exit_date: Option<String>,
    exit_reason: String,
}

#[derive(Serialize)]
struct EmpInsertRow<'a> {
    employee_code: &'a str,
    nik: &'a str,
    kk_number: Option<&'a str>,
    education_level: Option<&'a str>,
    full_name: &'a str,
    gender: &'a str,
    join_date: &'a str,
    department_id: i64,
    position_id: i64,
    employment_type: &'a str,
    duty_kind: &'a str,
    contract_start: &'a str,
    contract_end: Option<&'a str>,
    work_location_id: i64,
    employment_status: &'a str,
    email: Option<&'a str>,
    phone: Option<&'a str>,
    notes: &'a str,
    created_by: Option<i64>,
    updated_by: Option<i64>,
}

#[derive(Serialize)]
struct EmpUpdateRow<'a> {
    id: i64,
    nik: &'a str,
    kk_number: Option<&'a str>,
    education_level: Option<&'a str>,
    full_name: &'a str,
    gender: &'a str,
    join_date: &'a str,
    department_id: i64,
    position_id: i64,
    employment_type: &'a str,
    duty_kind: &'a str,
    contract_end: Option<&'a str>,
    employment_status: &'a str,
    email: Option<&'a str>,
    phone: Option<&'a str>,
    notes: &'a str,
    updated_by: Option<i64>,
}

#[derive(Serialize)]
struct DocSyncRow {
    employee_id: i64,
    document_type: &'static str,
    title: String,
    document_number: String,
    file_path: &'static str,
    original_filename: &'static str,
    uploaded_by: Option<i64>,
}

#[derive(Serialize)]
struct MovementInsertRow {
    employee_id: i64,
    movement_type: &'static str,
    effective_date: String,
    end_date: Option<String>,
    from_department_id: Option<i64>,
    from_position_id: Option<i64>,
    from_work_location_id: Option<i64>,
    from_employment_status: Option<&'static str>,
    from_employment_type: Option<String>,
    to_department_id: i64,
    to_position_id: i64,
    to_work_location_id: i64,
    to_employment_status: String,
    to_employment_type: String,
    decree_number: String,
    reason: String,
    approved_by: Option<i64>,
    created_by: Option<i64>,
}

#[derive(Serialize)]
struct ContractInsertRow {
    employee_id: i64,
    contract_number: String,
    contract_type: &'static str,
    start_date: String,
    end_date: Option<String>,
    status: &'static str,
    notes: &'static str,
    created_by: Option<i64>,
}

pub async fn import_from_path(
    path: impl AsRef<Path>,
    original_filename: &str,
    include_exited: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<MasterlistImportReport> {
    let bytes = tokio::fs::read(path.as_ref()).await?;
    import_from_bytes(&bytes, original_filename, include_exited, actor_id, request).await
}

pub async fn import_from_bytes(
    bytes: &[u8],
    original_filename: &str,
    include_exited: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<MasterlistImportReport> {
    import_from_bytes_inner(bytes, original_filename, include_exited, actor_id, request, true).await
}

pub async fn import_from_bytes_confirmed(
    bytes: &[u8],
    original_filename: &str,
    include_exited: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
    confirm_overwrite: bool,
) -> laravel::Result<MasterlistImportReport> {
    import_from_bytes_inner(bytes, original_filename, include_exited, actor_id, request, confirm_overwrite).await
}

async fn import_from_bytes_inner(
    bytes: &[u8],
    original_filename: &str,
    include_exited: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
    confirm_overwrite: bool,
) -> laravel::Result<MasterlistImportReport> {
    let mut workbook = match open_workbook_auto_from_rs(Cursor::new(bytes)) {
        Ok(wb) => wb,
        Err(_) => {
            invalid!(masterlist_file => "Berkas Masterlist Excel tidak dapat dibaca. Pastikan format .xlsx atau .xls valid.");
        }
    };

    let sheet_names = workbook.sheet_names();
    if sheet_names.is_empty() {
        invalid!(masterlist_file => "File Excel tidak memiliki lembar kerja (worksheet) yang valid.");
    }

    let target_sheet = sheet_names
        .iter()
        .find(|n| n.eq_ignore_ascii_case("ALL"))
        .cloned()
        .unwrap_or_else(|| sheet_names[0].clone());

    let range = match workbook.worksheet_range(&target_sheet) {
        Ok(r) => r,
        Err(_) => {
            invalid!(masterlist_file => "Worksheet Masterlist tidak dapat dibaca.");
        }
    };

    let (start_row, start_col) = range.start().unwrap_or((0, 0));
    let (end_row, end_col) = range.end().unwrap_or((0, 0));
    let max_col = end_col.min(start_col + 35);

    // Detect header row in first 10 rows containing both "nik" and "nama"
    let mut header_row: Option<u32> = None;
    let mut col_map: HashMap<&'static str, u32> = HashMap::new();

    for r in start_row..=end_row.min(start_row + 9) {
        let mut row_vals: Vec<(u32, String)> = Vec::new();
        for c in start_col..=max_col {
            if let Some(cell) = range.get_value((r, c)) {
                let s = cell_to_string(cell).trim().to_lowercase();
                if !s.is_empty() {
                    row_vals.push((c, s));
                }
            }
        }
        let has_nik = row_vals.iter().any(|(_, v)| v == "nik");
        let has_nama = row_vals.iter().any(|(_, v)| v == "nama");
        if has_nik && has_nama {
            header_row = Some(r);
            col_map = build_column_map(&row_vals);
            break;
        }
    }

    let (Some(hdr_row), Some(&nik_col), Some(&nama_col)) = (header_row, col_map.get("nik"), col_map.get("nama")) else {
        invalid!(
            masterlist_file => format!(
                "Header kolom wajib (\"NIK\" dan \"Nama\") tidak ditemukan pada sheet {target_sheet}. Pastikan memakai format Masterlist PT YoungHyun Star."
            )
        );
    };

    // Load default WorkLocation (create fallback only if empty — matches firstOrFail in live DB)
    let loc_row = db::query!("SELECT id FROM work_locations ORDER BY id ASC LIMIT 1")
        .select_one()
        .await?;
    let default_location_id: i64 = match loc_row {
        Some(r) => r.try_get("id")?,
        None => {
            invalid!(masterlist_file => "Belum ada Lokasi Kerja (work_locations) terdaftar di master organisasi.");
        }
    };

    // Preload ALL departments & positions (all position codes globally so `positions_code_unique` never collides)
    let dept_rows = db::query!("SELECT id, code FROM departments").select().await?;
    let mut dept_by_code: HashMap<String, i64> = HashMap::with_capacity(dept_rows.len());
    for row in dept_rows {
        let id: i64 = row.try_get("id")?;
        let code: String = row.try_get("code")?;
        dept_by_code.insert(code.trim().to_uppercase(), id);
    }

    let pos_rows = db::query!("SELECT id, department_id, section_id, name, code FROM positions")
        .select()
        .await?;
    let mut pos_by_key: HashMap<(i64, String), i64> = HashMap::with_capacity(pos_rows.len());
    let mut existing_pos_codes: HashMap<String, bool> = HashMap::with_capacity(pos_rows.len());
    for row in pos_rows {
        let id: i64 = row.try_get("id")?;
        let dept_id: i64 = row.try_get("department_id")?;
        let sec_id: Option<i64> = row.try_get("section_id")?;
        let name: String = row.try_get("name")?;
        let code: String = row.try_get("code")?;
        existing_pos_codes.insert(code.trim().to_uppercase(), true);
        if sec_id.is_none() {
            pos_by_key.insert((dept_id, collapse_whitespace(&name).to_lowercase()), id);
        }
    }

    let mut departments_created: usize = 0;
    let mut positions_created: usize = 0;

    // Parse & deduplicate rows BEFORE any DB writes (so rejecting confirm_overwrite leaves zero orphan org rows!)
    // On duplicate employee_code (e.g. rehire), prefer active row over exited row, otherwise newer join_date.
    let mut parsed_by_code: BTreeMap<String, ParsedRow> = BTreeMap::new();
    let mut total_read: usize = 0;
    let mut skipped: usize = 0;
    let mut errors: Vec<String> = Vec::new();

    for r in (hdr_row + 1)..=end_row {
        let raw_code = range
            .get_value((r, nik_col))
            .map(cell_to_string)
            .unwrap_or_default()
            .trim()
            .to_uppercase();
        let raw_name = range
            .get_value((r, nama_col))
            .map(cell_to_string)
            .unwrap_or_default()
            .trim()
            .to_string();

        if raw_code.is_empty() && raw_name.is_empty() {
            continue;
        }
        total_read += 1;

        if raw_code.is_empty() || raw_name.is_empty() {
            skipped += 1;
            if errors.len() < 25 {
                errors.push(format!("Baris {}: NIK atau Nama kosong.", r + 1));
            }
            continue;
        }

        let cell_str = |key: &str| -> String {
            col_map
                .get(key)
                .and_then(|&c| range.get_value((r, c)))
                .map(cell_to_string)
                .unwrap_or_default()
                .trim()
                .to_string()
        };
        let cell_raw = |key: &str| -> Option<&Data> { col_map.get(key).and_then(|&c| range.get_value((r, c))) };

        let raw_status = {
            let s = cell_str("status");
            if s.is_empty() { "Kerja".to_string() } else { s }
        };
        let is_active_row = raw_status.eq_ignore_ascii_case("kerja")
            || raw_status.eq_ignore_ascii_case("aktif")
            || raw_status.is_empty();

        if !include_exited && !is_active_row {
            skipped += 1;
            continue;
        }

        let raw_dept = cell_str("dept");
        let raw_jabatan = {
            let j = cell_str("jabatan");
            if j.is_empty() { "Operator".to_string() } else { j }
        };
        let raw_duty = {
            let d = cell_str("duty_kind");
            if d.is_empty() { "Kontrak".to_string() } else { d }
        };
        let raw_gender = cell_str("jk").to_uppercase();
        let raw_exit_reason = cell_str("alasan_keluar");
        let raw_email = cell_str("email");
        let raw_education = cell_str("pendidikan");
        let raw_address = cell_str("alamat");
        let raw_remark = cell_str("remark");

        let employee_code = truncate_chars(&raw_code, 30);
        let full_name = truncate_chars(&collapse_whitespace(&raw_name), 150);
        let gender = if raw_gender == "P" {
            "P".to_string()
        } else {
            "L".to_string()
        };

        let join_date = cell_raw("tgl_masuk")
            .and_then(parse_excel_date)
            .unwrap_or_else(|| "2020-01-01".to_string());
        let exit_date = cell_raw("tgl_keluar").and_then(parse_excel_date);
        let contract_end = cell_raw("habis_kontrak").and_then(parse_excel_date);

        let duty_kind = map_duty_kind(&raw_duty);
        let emp_type = map_employment_type(&raw_duty);
        let emp_status = map_employment_status(&raw_status, &raw_exit_reason);

        let ktp_clean = cell_raw("no_ktp").map(clean_numeric_cell).unwrap_or_default();
        let has_real_ktp = !ktp_clean.is_empty();
        let ktp = if has_real_ktp {
            truncate_chars(&ktp_clean, 32)
        } else {
            truncate_chars(&format!("NO-KTP-{employee_code}"), 32)
        };
        let kk_clean = cell_raw("no_kk").map(clean_numeric_cell).unwrap_or_default();
        let kk_number = (!kk_clean.is_empty()).then(|| truncate_chars(&kk_clean, 32));
        let edu_clean = collapse_whitespace(&raw_education);
        let education_level = (!edu_clean.is_empty() && edu_clean != "-").then(|| truncate_chars(&edu_clean, 40));

        let phone_clean = cell_raw("no_kontak").and_then(clean_phone_cell);
        let email_clean = {
            let low = raw_email.to_lowercase();
            if is_valid_email(&low) {
                Some(truncate_chars(&low, 150))
            } else {
                None
            }
        };

        let (dept_code, dept_name, job_family) = normalize_department(&raw_dept, &raw_jabatan);
        let position_name = truncate_chars(&collapse_whitespace(&raw_jabatan), 120);

        let mut note_parts: Vec<String> = Vec::new();
        if !raw_dept.is_empty() {
            note_parts.push(format!("Unit Excel: {raw_dept}"));
        }
        if !raw_duty.is_empty() {
            note_parts.push(format!("Duty: {raw_duty}"));
        }
        if !raw_education.is_empty() {
            note_parts.push(format!("Pendidikan: {raw_education}"));
        }
        if !is_active_row {
            let ex_d = exit_date.as_deref().unwrap_or("-");
            if raw_exit_reason.is_empty() {
                note_parts.push(format!("Keluar: {ex_d}"));
            } else {
                note_parts.push(format!("Keluar: {ex_d} ({raw_exit_reason})"));
            }
        }
        if !raw_address.is_empty() {
            note_parts.push(format!("Alamat: {}", truncate_chars(&raw_address, 200)));
        }
        if !raw_remark.is_empty() {
            note_parts.push(format!("Catatan: {raw_remark}"));
        }

        let candidate = ParsedRow {
            employee_code: employee_code.clone(),
            nik: ktp,
            has_real_ktp,
            kk_number,
            education_level,
            full_name,
            gender,
            join_date: join_date.clone(),
            dept_code,
            dept_name,
            job_family,
            position_name,
            department_id: 0,
            position_id: 0,
            employment_type: emp_type.as_str().to_string(),
            duty_kind: duty_kind.as_str().to_string(),
            contract_start: join_date,
            contract_end,
            work_location_id: default_location_id,
            employment_status: emp_status.as_str().to_string(),
            email: email_clean,
            phone: phone_clean,
            notes: note_parts.join(" | "),
            is_active_row,
            exit_date,
            exit_reason: raw_exit_reason,
        };

        let should_replace = match parsed_by_code.get(&employee_code) {
            None => true,
            Some(prev) => {
                if candidate.is_active_row != prev.is_active_row {
                    candidate.is_active_row
                } else {
                    candidate.join_date >= prev.join_date
                }
            }
        };
        if should_replace {
            parsed_by_code.insert(employee_code, candidate);
        }
    }

    // Load existing employee_code -> (id, department_id, section_id, position_id, work_location_id, status, type)
    let existing_rows = db::query!(
        "SELECT id, employee_code, department_id, section_id, position_id, work_location_id,
                employment_status, employment_type
         FROM employees
         WHERE deleted_at IS NULL"
    )
    .select()
    .await?;
    type ExistingEmpSnapshot = (i64, i64, Option<i64>, i64, i64, String, String);
    let mut existing_by_code: HashMap<String, ExistingEmpSnapshot> =
        HashMap::with_capacity(existing_rows.len());
    for row in existing_rows {
        let id: i64 = row.try_get("id")?;
        let code: String = row.try_get("employee_code")?;
        existing_by_code.insert(
            code.trim().to_uppercase(),
            (
                id,
                row.try_get("department_id")?,
                row.try_get("section_id")?,
                row.try_get("position_id")?,
                row.try_get("work_location_id")?,
                row.try_get("employment_status")?,
                row.try_get("employment_type")?,
            ),
        );
    }

    // Check overwrite confirmation BEFORE creating any new departments or positions!
    let overwrite_count = parsed_by_code
        .keys()
        .filter(|code| existing_by_code.contains_key(*code))
        .count();
    if overwrite_count > 0 && !confirm_overwrite {
        invalid!(confirm_overwrite => format!(
            "Masterlist berisi {overwrite_count} data karyawan yang sudah ada dan akan ditimpa. Konfirmasi timpaan diperlukan."
        ));
    }

    // Now resolve or create Departments & Positions cleanly
    for row in parsed_by_code.values_mut() {
        let department_id = if let Some(&id) = dept_by_code.get(&row.dept_code) {
            id
        } else {
            let desc = format!("Departemen {} — PT YoungHyun Star", row.dept_name);
            let d_code = &row.dept_code;
            let d_name = &row.dept_name;
            let ins = db::query!(
                "INSERT INTO departments (code, name, description, is_active, created_at, updated_at)
                 VALUES ({d_code}, {d_name}, {desc}, true, NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("insert department");
            let id: i64 = ins.try_get("id")?;
            dept_by_code.insert(row.dept_code.clone(), id);
            departments_created += 1;
            id
        };
        row.department_id = department_id;

        let pos_key = (department_id, row.position_name.to_lowercase());
        let position_id = if let Some(&id) = pos_by_key.get(&pos_key) {
            id
        } else {
            let base_code =
                truncate_chars(&format!("POS-{}-{}", row.dept_code, slugify(&row.position_name)), 32).to_uppercase();
            let mut pos_code = base_code.clone();
            let mut suffix = 1_u32;
            while existing_pos_codes.contains_key(&pos_code) {
                pos_code = format!("{}-{suffix:02}", truncate_chars(&base_code, 28));
                suffix += 1;
            }
            let level = infer_position_level(&row.position_name);
            let p_name = &row.position_name;
            let j_fam = &row.job_family;
            let ins = db::query!(
                "INSERT INTO positions (department_id, section_id, code, name, level, job_family, is_active, created_at, updated_at)
                 VALUES ({department_id}, NULL, {pos_code}, {p_name}, {level}, {j_fam}, true, NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("insert position");
            let id: i64 = ins.try_get("id")?;
            pos_by_key.insert(pos_key, id);
            existing_pos_codes.insert(pos_code, true);
            positions_created += 1;
            id
        };
        row.position_id = position_id;
    }

    let mut to_insert: Vec<&ParsedRow> = Vec::new();
    let mut to_update: Vec<(i64, &ParsedRow)> = Vec::new();
    let mut active_imported: usize = 0;
    let mut exited_imported: usize = 0;

    for (code, row) in &parsed_by_code {
        if row.is_active_row {
            active_imported += 1;
        } else {
            exited_imported += 1;
        }
        if let Some(&(existing_id, ..)) = existing_by_code.get(code) {
            to_update.push((existing_id, row));
        } else {
            to_insert.push(row);
        }
    }

    let mut created: usize = 0;
    let mut updated: usize = 0;

    // 1. Chunked PostgreSQL batch inserts for new employees + movements + contracts + admin docs
    let mut synced_emp_docs: Vec<(i64, &ParsedRow)> = Vec::with_capacity(to_insert.len() + to_update.len());
    for chunk in to_insert.chunks(400) {
        let emp_payload: Vec<EmpInsertRow<'_>> = chunk
            .iter()
            .map(|r| EmpInsertRow {
                employee_code: &r.employee_code,
                nik: &r.nik,
                kk_number: r.kk_number.as_deref(),
                education_level: r.education_level.as_deref(),
                full_name: &r.full_name,
                gender: &r.gender,
                join_date: &r.join_date,
                department_id: r.department_id,
                position_id: r.position_id,
                employment_type: &r.employment_type,
                duty_kind: &r.duty_kind,
                contract_start: &r.contract_start,
                contract_end: r.contract_end.as_deref(),
                work_location_id: r.work_location_id,
                employment_status: &r.employment_status,
                email: r.email.as_deref(),
                phone: r.phone.as_deref(),
                notes: &r.notes,
                created_by: actor_id,
                updated_by: actor_id,
            })
            .collect();
        let emp_json = serde_json::to_string(&emp_payload)?;

        #[derive(Clone)]
        struct InsertMeta {
            employee_code: String,
            join_date: String,
            department_id: i64,
            position_id: i64,
            work_location_id: i64,
            employment_status: String,
            employment_type: String,
            contract_start: String,
            contract_end: Option<String>,
            is_active_row: bool,
            exit_date: Option<String>,
            exit_reason: String,
        }
        let chunk_meta: Vec<InsertMeta> = chunk
            .iter()
            .map(|r| InsertMeta {
                employee_code: r.employee_code.clone(),
                join_date: r.join_date.clone(),
                department_id: r.department_id,
                position_id: r.position_id,
                work_location_id: r.work_location_id,
                employment_status: r.employment_status.clone(),
                employment_type: r.employment_type.clone(),
                contract_start: r.contract_start.clone(),
                contract_end: r.contract_end.clone(),
                is_active_row: r.is_active_row,
                exit_date: r.exit_date.clone(),
                exit_reason: r.exit_reason.clone(),
            })
            .collect();

        // Single atomic transaction for employees + initial movements + initial contracts
        let inserted_pairs: Vec<(i64, String)> = db::transaction(async move |tx| {
            let rows = db::query!(
                tx,
                "INSERT INTO employees (
                    employee_code, nik, kk_number, education_level, full_name, gender, join_date,
                    department_id, section_id, position_id, employment_type, duty_kind,
                    contract_start, contract_end, supervisor_id, work_location_id,
                    employment_status, email, phone, notes, created_by, updated_by, created_at, updated_at
                 )
                 SELECT
                    x.employee_code, x.nik, x.kk_number, x.education_level, x.full_name, x.gender, x.join_date,
                    x.department_id, NULL, x.position_id, x.employment_type, x.duty_kind,
                    x.contract_start, x.contract_end, NULL, x.work_location_id,
                    x.employment_status, x.email, x.phone, x.notes, x.created_by, x.updated_by, NOW(), NOW()
                 FROM jsonb_to_recordset(CAST({emp_json} AS jsonb)) AS x(
                    employee_code text, nik text, kk_number text, education_level text,
                    full_name text, gender text, join_date date,
                    department_id bigint, position_id bigint, employment_type text, duty_kind text,
                    contract_start date, contract_end date, work_location_id bigint,
                    employment_status text, email text, phone text, notes text,
                    created_by bigint, updated_by bigint
                 )
                 RETURNING id, employee_code"
            )
            .select()
            .await?;

            let mut pairs = Vec::with_capacity(rows.len());
            let mut id_by_code: HashMap<String, i64> = HashMap::with_capacity(rows.len());
            for row in rows {
                let id: i64 = row.try_get("id")?;
                let code: String = row.try_get("employee_code")?;
                id_by_code.insert(code.to_uppercase(), id);
                pairs.push((id, code));
            }

            let mut mov_payload: Vec<MovementInsertRow> = Vec::with_capacity(chunk_meta.len() * 2);
            let mut ctr_payload: Vec<ContractInsertRow> = Vec::with_capacity(chunk_meta.len());

            for r in &chunk_meta {
                let Some(&emp_id) = id_by_code.get(&r.employee_code) else {
                    continue;
                };
                let has_exited = !r.is_active_row;
                let raw_exit = r
                    .exit_date
                    .clone()
                    .or_else(|| r.contract_end.clone())
                    .unwrap_or_else(|| r.join_date.clone());
                let exit_eff = if raw_exit < r.join_date {
                    r.join_date.clone()
                } else {
                    raw_exit
                };

                mov_payload.push(MovementInsertRow {
                    employee_id: emp_id,
                    movement_type: "hiring",
                    effective_date: r.join_date.clone(),
                    end_date: if has_exited { Some(exit_eff.clone()) } else { None },
                    from_department_id: None,
                    from_position_id: None,
                    from_work_location_id: None,
                    from_employment_status: None,
                    from_employment_type: None,
                    to_department_id: r.department_id,
                    to_position_id: r.position_id,
                    to_work_location_id: r.work_location_id,
                    to_employment_status: "active".to_string(),
                    to_employment_type: r.employment_type.clone(),
                    decree_number: format!("ML-HIRE-{}", r.employee_code),
                    reason: "Impor Masterlist HRD PT YoungHyun Star".to_string(),
                    approved_by: actor_id,
                    created_by: actor_id,
                });

                if has_exited {
                    mov_payload.push(MovementInsertRow {
                        employee_id: emp_id,
                        movement_type: "status_change",
                        effective_date: exit_eff.clone(),
                        end_date: Some(exit_eff),
                        from_department_id: Some(r.department_id),
                        from_position_id: Some(r.position_id),
                        from_work_location_id: Some(r.work_location_id),
                        from_employment_status: Some("active"),
                        from_employment_type: Some(r.employment_type.clone()),
                        to_department_id: r.department_id,
                        to_position_id: r.position_id,
                        to_work_location_id: r.work_location_id,
                        to_employment_status: r.employment_status.clone(),
                        to_employment_type: r.employment_type.clone(),
                        decree_number: format!("ML-EXIT-{}", r.employee_code),
                        reason: if r.exit_reason.is_empty() {
                            "Status Keluar pada Masterlist HRD".to_string()
                        } else {
                            r.exit_reason.clone()
                        },
                        approved_by: actor_id,
                        created_by: actor_id,
                    });
                }

                let ctr_status = if has_exited {
                    if r.employment_status == "terminated" {
                        "terminated"
                    } else {
                        "completed"
                    }
                } else {
                    "active"
                };
                ctr_payload.push(ContractInsertRow {
                    employee_id: emp_id,
                    contract_number: format!("CTR-ML-{}", r.employee_code),
                    contract_type: "pkwt_1",
                    start_date: r.contract_start.clone(),
                    end_date: r.contract_end.clone(),
                    status: ctr_status,
                    notes: "Disinkronkan dari Masterlist HRD",
                    created_by: actor_id,
                });
            }

            let mov_json = serde_json::to_string(&mov_payload)?;
            let ctr_json = serde_json::to_string(&ctr_payload)?;

            if !mov_payload.is_empty() {
                db::query!(
                    tx,
                    "INSERT INTO employee_movements (
                        employee_id, movement_type, effective_date, end_date,
                        from_department_id, from_section_id, from_position_id, from_work_location_id,
                        from_employment_status, from_employment_type, from_supervisor_id,
                        to_department_id, to_section_id, to_position_id, to_work_location_id,
                        to_employment_status, to_employment_type, to_supervisor_id,
                        decree_number, reason, approved_by, created_by, created_at, updated_at
                     )
                     SELECT
                        x.employee_id, x.movement_type, x.effective_date, x.end_date,
                        x.from_department_id, NULL, x.from_position_id, x.from_work_location_id,
                        x.from_employment_status, x.from_employment_type, NULL,
                        x.to_department_id, NULL, x.to_position_id, x.to_work_location_id,
                        x.to_employment_status, x.to_employment_type, NULL,
                        x.decree_number, x.reason, x.approved_by, x.created_by, NOW(), NOW()
                     FROM jsonb_to_recordset(CAST({mov_json} AS jsonb)) AS x(
                        employee_id bigint, movement_type text, effective_date date, end_date date,
                        from_department_id bigint, from_position_id bigint, from_work_location_id bigint,
                        from_employment_status text, from_employment_type text,
                        to_department_id bigint, to_position_id bigint, to_work_location_id bigint,
                        to_employment_status text, to_employment_type text,
                        decree_number text, reason text, approved_by bigint, created_by bigint
                     )"
                )
                .insert()
                .await?;
            }

            if !ctr_payload.is_empty() {
                db::query!(
                    tx,
                    "INSERT INTO employee_contracts (
                        employee_id, contract_number, contract_type, start_date, end_date,
                        status, document_path, notes, created_by, created_at, updated_at
                     )
                     SELECT
                        x.employee_id, x.contract_number, x.contract_type, x.start_date, x.end_date,
                        x.status, NULL, x.notes, x.created_by, NOW(), NOW()
                     FROM jsonb_to_recordset(CAST({ctr_json} AS jsonb)) AS x(
                        employee_id bigint, contract_number text, contract_type text,
                        start_date date, end_date date, status text, notes text, created_by bigint
                     )"
                )
                .insert()
                .await?;
            }

            Ok(pairs)
        })
        .await?;

        let mut id_by_code: HashMap<String, i64> = HashMap::with_capacity(inserted_pairs.len());
        for (id, code) in inserted_pairs {
            id_by_code.insert(code.to_uppercase(), id);
        }
        created += id_by_code.len();
        for r in chunk {
            if let Some(&emp_id) = id_by_code.get(&r.employee_code) {
                synced_emp_docs.push((emp_id, r));
            }
        }
    }

    // 2. Chunked batch UPDATE for existing employees + contract/document sync
    for chunk in to_update.chunks(400) {
        let upd_payload: Vec<EmpUpdateRow<'_>> = chunk
            .iter()
            .map(|(id, r)| EmpUpdateRow {
                id: *id,
                nik: &r.nik,
                kk_number: r.kk_number.as_deref(),
                education_level: r.education_level.as_deref(),
                full_name: &r.full_name,
                gender: &r.gender,
                join_date: &r.join_date,
                department_id: r.department_id,
                position_id: r.position_id,
                employment_type: &r.employment_type,
                duty_kind: &r.duty_kind,
                contract_end: r.contract_end.as_deref(),
                employment_status: &r.employment_status,
                email: r.email.as_deref(),
                phone: r.phone.as_deref(),
                notes: &r.notes,
                updated_by: actor_id,
            })
            .collect();
        let upd_json = serde_json::to_string(&upd_payload)?;

        let ctr_sync_payload: Vec<ContractInsertRow> = chunk
            .iter()
            .map(|(id, r)| {
                let ctr_status = if !r.is_active_row {
                    if r.employment_status == "terminated" {
                        "terminated"
                    } else {
                        "completed"
                    }
                } else {
                    "active"
                };
                ContractInsertRow {
                    employee_id: *id,
                    contract_number: format!("CTR-ML-{}", r.employee_code),
                    contract_type: "pkwt_1",
                    start_date: r.contract_start.clone(),
                    end_date: r.contract_end.clone(),
                    status: ctr_status,
                    notes: "Disinkronkan dari Masterlist HRD",
                    created_by: actor_id,
                }
            })
            .collect();
        let ctr_sync_json = serde_json::to_string(&ctr_sync_payload)?;

        let today_str = chrono::Local::now().date_naive().format("%Y-%m-%d").to_string();
        type UpdateMovementTuple = (i64, i64, Option<i64>, i64, i64, String, String, i64, i64, String, String, String);
        let mut update_movements: Vec<UpdateMovementTuple> = Vec::new();
        for (id, r) in chunk {
            if let Some(&(_, old_dept, old_sec, old_pos, old_loc, ref old_status, ref old_type)) =
                existing_by_code.get(&r.employee_code)
            {
                let effective_type = if old_type == "pkwtt" {
                    "pkwtt".to_string()
                } else {
                    r.employment_type.clone()
                };
                if old_dept != r.department_id || old_pos != r.position_id || old_status != &r.employment_status {
                    let eff = if !r.is_active_row {
                        let raw = r
                            .exit_date
                            .clone()
                            .or_else(|| r.contract_end.clone())
                            .unwrap_or_else(|| today_str.clone());
                        if raw < r.join_date { r.join_date.clone() } else { raw }
                    } else {
                        today_str.clone()
                    };
                    let mov_type = if old_status != &r.employment_status {
                        "status_change"
                    } else {
                        "transfer"
                    };
                    update_movements.push((
                        *id,
                        old_dept,
                        old_sec,
                        old_pos,
                        old_loc,
                        old_status.clone(),
                        old_type.clone(),
                        r.department_id,
                        r.position_id,
                        r.employment_status.clone(),
                        effective_type,
                        format!("{mov_type}|{eff}|{}", r.employee_code),
                    ));
                }
            }
        }

        db::transaction(async move |tx| {
            db::query!(
                tx,
                "UPDATE employees AS e
                 SET nik = x.nik,
                     kk_number = x.kk_number,
                     education_level = x.education_level,
                     full_name = x.full_name,
                     gender = x.gender,
                     join_date = x.join_date,
                     department_id = x.department_id,
                     section_id = CASE WHEN e.department_id = x.department_id THEN e.section_id ELSE NULL END,
                     position_id = x.position_id,
                     employment_type = CASE WHEN e.employment_type = 'pkwtt' THEN 'pkwtt' ELSE x.employment_type END,
                     duty_kind = x.duty_kind,
                     contract_end = CASE WHEN e.employment_type = 'pkwtt' THEN NULL ELSE x.contract_end END,
                     employment_status = x.employment_status,
                     email = x.email,
                     phone = x.phone,
                     notes = x.notes,
                     updated_by = x.updated_by,
                     updated_at = NOW()
                 FROM jsonb_to_recordset(CAST({upd_json} AS jsonb)) AS x(
                     id bigint, nik text, kk_number text, education_level text,
                     full_name text, gender text, join_date date,
                     department_id bigint, position_id bigint, employment_type text, duty_kind text,
                     contract_end date, employment_status text, email text, phone text,
                     notes text, updated_by bigint
                 )
                 WHERE e.id = x.id"
            )
            .update()
            .await?;

            // Preserve PKWTT converted contracts; only sync non-PKWTT Masterlist contracts
            db::query!(
                tx,
                "UPDATE employee_contracts AS c
                 SET contract_type = x.contract_type,
                     start_date = x.start_date,
                     end_date = x.end_date,
                     status = x.status,
                     updated_at = NOW()
                 FROM jsonb_to_recordset(CAST({ctr_sync_json} AS jsonb)) AS x(
                     employee_id bigint, contract_number text, contract_type text,
                     start_date date, end_date date, status text, notes text, created_by bigint
                 )
                 WHERE c.employee_id = x.employee_id
                   AND c.contract_number = x.contract_number
                   AND c.contract_type <> 'pkwtt'
                   AND c.status <> 'converted_kartap'"
            )
            .update()
            .await?;

            db::query!(
                tx,
                "INSERT INTO employee_contracts (
                    employee_id, contract_number, contract_type, start_date, end_date,
                    status, document_path, notes, created_by, created_at, updated_at
                 )
                 SELECT
                    x.employee_id, x.contract_number, x.contract_type, x.start_date, x.end_date,
                    x.status, NULL, x.notes, x.created_by, NOW(), NOW()
                 FROM jsonb_to_recordset(CAST({ctr_sync_json} AS jsonb)) AS x(
                    employee_id bigint, contract_number text, contract_type text,
                    start_date date, end_date date, status text, notes text, created_by bigint
                 )
                 WHERE NOT EXISTS (
                    SELECT 1 FROM employee_contracts c WHERE c.employee_id = x.employee_id
                 )"
            )
            .insert()
            .await?;

            for (
                emp_id,
                old_dept,
                old_sec,
                old_pos,
                old_loc,
                old_status,
                old_type,
                new_dept,
                new_pos,
                new_status,
                new_type,
                meta,
            ) in update_movements
            {
                let mut parts = meta.splitn(3, '|');
                let mov_type = parts.next().unwrap_or("transfer");
                let raw_eff = parts.next().unwrap_or(&today_str);
                let emp_code = parts.next().unwrap_or("");
                let mut eff_d = NaiveDate::parse_from_str(raw_eff, "%Y-%m-%d")
                    .unwrap_or_else(|_| chrono::Local::now().date_naive());

                let cur_mov = db::query!(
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
                if let Some(cm) = cur_mov {
                    let cm_id: i64 = cm.try_get("id")?;
                    let cm_eff_s: String = cm.try_get("eff")?;
                    if let Ok(cm_eff) = NaiveDate::parse_from_str(&cm_eff_s, "%Y-%m-%d") {
                        if eff_d < cm_eff {
                            eff_d = cm_eff;
                        }
                        let closing = (eff_d - Duration::days(1)).max(cm_eff);
                        let closing_str = closing.format("%Y-%m-%d").to_string();
                        db::query!(
                            tx,
                            "UPDATE employee_movements SET end_date = CAST({closing_str} AS date), updated_at = NOW() WHERE id = {cm_id}"
                        )
                        .update()
                        .await?;
                    }
                }
                let eff_str = eff_d.format("%Y-%m-%d").to_string();
                let next_sec = if old_dept == new_dept { old_sec } else { None };
                let end_d: Option<String> = if matches!(new_status.as_str(), "active" | "probation") {
                    None
                } else {
                    Some(eff_str.clone())
                };
                let decree = format!("ML-SYNC-{emp_code}");
                let reason = "Sinkronisasi perubahan penempatan/status dari Masterlist HRD".to_string();
                db::query!(
                    tx,
                    "INSERT INTO employee_movements (
                        employee_id, movement_type, effective_date, end_date,
                        from_department_id, to_department_id,
                        from_section_id, to_section_id,
                        from_position_id, to_position_id,
                        from_work_location_id, to_work_location_id,
                        from_employment_status, to_employment_status,
                        from_employment_type, to_employment_type,
                        decree_number, reason, approved_by, created_by, created_at, updated_at
                     ) VALUES (
                        {emp_id}, {mov_type}, CAST({eff_str} AS date), CAST({end_d} AS date),
                        {old_dept}, {new_dept},
                        {old_sec}, {next_sec},
                        {old_pos}, {new_pos},
                        {old_loc}, {old_loc},
                        {old_status}, {new_status},
                        {old_type}, {new_type},
                        {decree}, {reason}, {actor_id}, {actor_id}, NOW(), NOW()
                     )"
                )
                .insert()
                .await?;
            }

            Ok(())
        })
        .await?;

        for (id, r) in chunk {
            synced_emp_docs.push((*id, *r));
        }
        updated += chunk.len();
    }

    // 3. Batch sync Masterlist administrative records (KTP, KK, Ijazah) without overwriting uploaded scans
    for chunk in synced_emp_docs.chunks(400) {
        let mut docs_payload: Vec<DocSyncRow> = Vec::with_capacity(chunk.len() * 3);
        for &(emp_id, r) in chunk {
            if r.has_real_ktp {
                docs_payload.push(DocSyncRow {
                    employee_id: emp_id,
                    document_type: "ktp",
                    title: "KTP — Terdata di Masterlist HRD".to_string(),
                    document_number: r.nik.clone(),
                    file_path: "masterlist:ktp",
                    original_filename: "Terdata di Masterlist HRD",
                    uploaded_by: actor_id,
                });
            }
            if let Some(ref kk) = r.kk_number {
                docs_payload.push(DocSyncRow {
                    employee_id: emp_id,
                    document_type: "kk",
                    title: "Kartu Keluarga (KK) — Terdata di Masterlist HRD".to_string(),
                    document_number: kk.clone(),
                    file_path: "masterlist:kk",
                    original_filename: "Terdata di Masterlist HRD",
                    uploaded_by: actor_id,
                });
            }
            if let Some(ref edu) = r.education_level {
                docs_payload.push(DocSyncRow {
                    employee_id: emp_id,
                    document_type: "ijazah",
                    title: format!("Ijazah Pendidikan ({edu}) — Terdata di Masterlist HRD"),
                    document_number: edu.clone(),
                    file_path: "masterlist:ijazah",
                    original_filename: "Terdata di Masterlist HRD",
                    uploaded_by: actor_id,
                });
            }
        }
        if docs_payload.is_empty() {
            continue;
        }
        let docs_json = serde_json::to_string(&docs_payload)?;
        db::transaction(async move |tx| {
            db::query!(
                tx,
                "UPDATE employee_documents AS ed
                 SET title = x.title,
                     document_number = x.document_number,
                     updated_at = NOW()
                 FROM jsonb_to_recordset(CAST({docs_json} AS jsonb)) AS x(
                     employee_id bigint, document_type text, title text, document_number text,
                     file_path text, original_filename text, uploaded_by bigint
                 )
                 WHERE ed.employee_id = x.employee_id
                   AND ed.document_type = x.document_type
                   AND ed.file_path LIKE 'masterlist:%'"
            )
            .update()
            .await?;

            db::query!(
                tx,
                "INSERT INTO employee_documents (
                    employee_id, document_type, title, document_number,
                    file_path, original_filename, mime_type, file_size,
                    uploaded_by, notes, created_at, updated_at
                 )
                 SELECT
                    x.employee_id, x.document_type, x.title, x.document_number,
                    x.file_path, x.original_filename, 'text/plain', 0,
                    x.uploaded_by, 'Disinkronkan dari Masterlist HRD', NOW(), NOW()
                 FROM jsonb_to_recordset(CAST({docs_json} AS jsonb)) AS x(
                    employee_id bigint, document_type text, title text, document_number text,
                    file_path text, original_filename text, uploaded_by bigint
                 )
                 WHERE NOT EXISTS (
                    SELECT 1 FROM employee_documents ed
                    WHERE ed.employee_id = x.employee_id AND ed.document_type = x.document_type
                 )"
            )
            .insert()
            .await?;

            Ok(())
        })
        .await?;
    }

    let report = MasterlistImportReport {
        total_read,
        created,
        updated,
        skipped,
        active_imported,
        exited_imported,
        sections_created: departments_created,
        positions_created,
        errors,
    };

    let reason = format!(
        "Impor Masterlist Excel HRD ({original_filename}): {created} baru, {updated} diperbarui ({active_imported} aktif, {exited_imported} historis keluar)"
    );
    let audit_new = json!({
        "filename": original_filename,
        "include_exited": include_exited,
        "total_read": report.total_read,
        "created": report.created,
        "updated": report.updated,
        "skipped": report.skipped,
        "active_imported": report.active_imported,
        "exited_imported": report.exited_imported,
        "sections_created": report.sections_created,
        "positions_created": report.positions_created,
    });
    audit::record(
        actor_id,
        "masterlist_excel_imported",
        AUDITABLE_EMPLOYEE,
        None,
        None,
        Some(&audit_new),
        Some(&reason),
        None,
        request,
    )
    .await?;

    Ok(report)
}

fn build_column_map(row_vals: &[(u32, String)]) -> HashMap<&'static str, u32> {
    let mut map: HashMap<&'static str, u32> = HashMap::new();
    for (col, label) in row_vals {
        let c = *col;
        if label == "nik" {
            map.entry("nik").or_insert(c);
        } else if label == "nama" {
            map.entry("nama").or_insert(c);
        } else if label == "dept" {
            map.entry("dept").or_insert(c);
        } else if label == "jabatan" {
            map.entry("jabatan").or_insert(c);
        } else if label == "status" {
            map.entry("status").or_insert(c);
        } else if label.contains("duty") {
            map.entry("duty_kind").or_insert(c);
        } else if label.contains("tgl masuk") {
            map.entry("tgl_masuk").or_insert(c);
        } else if label == "jk" {
            map.entry("jk").or_insert(c);
        } else if label.contains("tgl keluar") {
            map.entry("tgl_keluar").or_insert(c);
        } else if label.contains("alasan keluar") {
            map.entry("alasan_keluar").or_insert(c);
        } else if label.contains("habis kontrak") {
            map.entry("habis_kontrak").or_insert(c);
        } else if label.contains("pendidikan") {
            map.entry("pendidikan").or_insert(c);
        } else if label.contains("no kk") || label == "kk" {
            map.entry("no_kk").or_insert(c);
        } else if label.contains("ktp") {
            map.entry("no_ktp").or_insert(c);
        } else if label.contains("kontak") {
            map.entry("no_kontak").or_insert(c);
        } else if label.contains("email") {
            map.entry("email").or_insert(c);
        } else if label == "alamat" {
            map.entry("alamat").or_insert(c);
        } else if label.contains("remark") {
            map.entry("remark").or_insert(c);
        }
    }
    map
}

fn cell_to_string(cell: &Data) -> String {
    match cell {
        Data::Empty => String::new(),
        Data::String(s) => s.clone(),
        Data::Int(i) => i.to_string(),
        Data::Float(f) => {
            if f.fract().abs() < 1e-9 {
                format!("{:.0}", f)
            } else {
                f.to_string()
            }
        }
        Data::Bool(b) => if *b { "true" } else { "false" }.to_string(),
        Data::DateTime(dt) => excel_serial_to_date(dt.as_f64()).unwrap_or_default(),
        Data::DateTimeIso(s) | Data::DurationIso(s) => s.clone(),
        Data::Error(_) => String::new(),
    }
}

fn excel_serial_to_date(serial: f64) -> Option<String> {
    if !(20_000.0..75_000.0).contains(&serial) {
        return None;
    }
    let epoch = NaiveDate::from_ymd_opt(1899, 12, 30)?;
    let d = epoch + Duration::days(serial.trunc() as i64);
    if (1970..=2050).contains(&d.year()) {
        Some(d.format("%Y-%m-%d").to_string())
    } else {
        None
    }
}

fn parse_excel_date(cell: &Data) -> Option<String> {
    match cell {
        Data::Empty | Data::Error(_) | Data::Bool(_) => None,
        Data::DateTime(dt) => excel_serial_to_date(dt.as_f64()),
        Data::Float(f) => excel_serial_to_date(*f),
        Data::Int(i) => excel_serial_to_date(*i as f64),
        Data::String(s) | Data::DateTimeIso(s) | Data::DurationIso(s) => {
            let trimmed = s.trim();
            if trimmed.is_empty() || trimmed == "-" || trimmed.starts_with('#') {
                return None;
            }
            if let Ok(num) = trimmed.parse::<f64>()
                && let Some(d) = excel_serial_to_date(num)
            {
                return Some(d);
            }
            // Try full string first (preserves space-delimited dates like "15 Jan 2025"),
            // then fall back to the leading date token before 'T' or space (e.g. "2025-01-15 00:00:00").
            let date_part = trimmed.split(['T', ' ']).next().unwrap_or(trimmed);
            for candidate in [trimmed, date_part] {
                for fmt in [
                    "%Y-%m-%d", "%d/%m/%Y", "%d-%m-%Y", "%Y/%m/%d", "%d.%m.%Y", "%d-%b-%Y", "%d %b %Y", "%d %B %Y",
                    "%m/%d/%Y",
                ] {
                    if let Ok(d) = NaiveDate::parse_from_str(candidate, fmt)
                        && (1970..=2050).contains(&d.year())
                    {
                        return Some(d.format("%Y-%m-%d").to_string());
                    }
                }
            }
            None
        }
    }
}

fn clean_numeric_cell(cell: &Data) -> String {
    let raw = match cell {
        Data::Float(f) => format!("{:.0}", f),
        Data::Int(i) => i.to_string(),
        _ => cell_to_string(cell),
    };
    let s = raw.trim().trim_start_matches('\'');
    if let Ok(f) = s.parse::<f64>()
        && (s.contains('E') || s.contains('e'))
    {
        return format!("{:.0}", f);
    }
    s.chars().filter(|c| c.is_ascii_alphanumeric() || *c == '-').collect()
}

fn clean_phone_cell(cell: &Data) -> Option<String> {
    let mut clean = clean_numeric_cell(cell);
    if clean.is_empty() {
        return None;
    }
    if clean.starts_with('8') && (9..=13).contains(&clean.len()) {
        clean.insert(0, '0');
    }
    Some(truncate_chars(&clean, 30))
}

fn is_valid_email(s: &str) -> bool {
    if s.is_empty() || s.contains(char::is_whitespace) {
        return false;
    }
    let Some((local, domain)) = s.split_once('@') else {
        return false;
    };
    !local.is_empty() && domain.contains('.') && !domain.starts_with('.') && !domain.ends_with('.')
}

fn map_duty_kind(duty_kind: &str) -> DutyKind {
    let low = duty_kind.trim().to_lowercase();
    if low.contains("all-in") || low.contains("all in") {
        DutyKind::AllIn
    } else {
        DutyKind::Contract
    }
}

fn map_employment_type(duty_kind: &str) -> EmploymentType {
    let low = duty_kind.trim().to_lowercase();
    if low.contains("percobaan") || low.contains("probation") {
        EmploymentType::Probation
    } else if low.contains("harian") || low.contains("daily") {
        EmploymentType::Daily
    } else {
        // Both `Kontrak` and `All-in` duty kinds are PKWT (no PKWTT employees yet per Masterlist)
        EmploymentType::Pkwt
    }
}

fn map_employment_status(status: &str, exit_reason: &str) -> EmploymentStatus {
    let st = status.trim().to_lowercase();
    if st.is_empty() || st == "kerja" || st == "aktif" || st == "active" {
        return EmploymentStatus::Active;
    }
    let reason = exit_reason.trim().to_lowercase();
    if reason.contains("pensiun") {
        EmploymentStatus::Retired
    } else if reason.contains("putus") || reason.contains("tanpa keterangan") || reason.contains("phk") {
        EmploymentStatus::Terminated
    } else {
        EmploymentStatus::Resigned
    }
}

/// Exact port of PHP `MasterlistExcelImportService::normalizeDepartment` (2-level hierarchy).
pub fn normalize_department(raw_dept: &str, raw_jabatan: &str) -> (String, String, String) {
    let dept = raw_dept.trim();
    let lower = dept.to_lowercase();
    let job_lower = raw_jabatan.trim().to_lowercase();

    if lower.contains("security") || job_lower.contains("security") {
        return ("SEC".into(), "Security".into(), "security".into());
    }
    if lower.contains("driver") || job_lower == "driver" {
        return ("DRV".into(), "Driver".into(), "general_affairs".into());
    }
    if lower == "c service" || lower.contains("clean") || lower.contains("kebersihan") {
        return ("CS".into(), "Cleaning Service".into(), "general_affairs".into());
    }
    if lower.contains("hrd") || job_lower.contains("personalia") || job_lower.contains("hrd") {
        return ("HRD".into(), "HRD & Personalia".into(), "hrd_staff".into());
    }

    if let Some((prefix, num)) = parse_sewing_line(dept) {
        return (
            format!("SEW-{prefix}{num:02}"),
            format!("Sewing {prefix}{num:02}"),
            "production_sewing".into(),
        );
    }
    if lower.contains("sewing") {
        return ("SEW-SUP".into(), "Support Sewing".into(), "production_sewing".into());
    }
    if lower.contains("cutting") {
        return ("CUT".into(), "Cutting".into(), "production_cutting".into());
    }
    if lower.contains("packing") {
        return ("PCK".into(), "Packing".into(), "production_packing".into());
    }
    if lower.contains("ironing") {
        return ("IRN".into(), "Ironing".into(), "production_finishing".into());
    }
    if lower.contains("after washing") {
        return ("AWSH".into(), "After Washing".into(), "production_finishing".into());
    }
    if lower.contains("washing") {
        return ("WSH".into(), "Washing".into(), "production_finishing".into());
    }
    if lower.contains("finishing") {
        return ("FIN".into(), "Finishing".into(), "production_finishing".into());
    }
    if lower.contains("embroid") {
        return ("EMB".into(), "Embroidery".into(), "production_embroidery".into());
    }
    if lower.contains("print") {
        return ("PRT".into(), "Printing".into(), "production_printing".into());
    }
    if lower == "qco" {
        return ("QCO".into(), "QCO".into(), "qc_inspector".into());
    }
    if lower == "qc" || lower.contains("quality") {
        return ("QC".into(), "Quality Control".into(), "qc_inspector".into());
    }
    if lower.contains("mekanik") || lower.contains("mechanic") {
        return ("MEK".into(), "Mekanik".into(), "maintenance_tech".into());
    }
    if lower.contains("maint") {
        return ("MTC".into(), "Maintenance".into(), "maintenance_tech".into());
    }
    if lower.contains("industrial") || lower == "ie" || lower == "te" {
        return ("IE".into(), "Industrial Engineering".into(), "ie_staff".into());
    }
    if lower.contains("gudang") || lower.contains("warehouse") {
        return ("WH".into(), "Gudang / Warehouse".into(), "warehouse_staff".into());
    }
    if lower.contains("sample") {
        return ("SMP".into(), "Sample Room".into(), "sample_maker".into());
    }
    if lower.contains("ppic") {
        return ("PPIC".into(), "PPIC".into(), "ppic_staff".into());
    }
    if lower.contains("hse") || lower.contains("k3") {
        return ("HSE".into(), "HSE / K3".into(), "hse_officer".into());
    }
    if lower.contains("prod office") {
        return ("POFF".into(), "Production Office".into(), "admin_staff".into());
    }
    if lower.contains("adm output") {
        return ("AOI".into(), "Adm Output / Input".into(), "admin_staff".into());
    }
    if lower == "office" || lower.is_empty() {
        return ("OFF".into(), "Office".into(), "admin_staff".into());
    }

    let clean_name = title_case(&collapse_whitespace(dept));
    let alnum: String = clean_name.chars().filter(|c| c.is_ascii_alphanumeric()).collect();
    let code = if alnum.is_empty() {
        "DEPT".to_string()
    } else {
        truncate_chars(&alnum, 12).to_uppercase()
    };
    (code, truncate_chars(&clean_name, 100), "general".into())
}

/// Match `/sewing[.\s]*([la])?0?(\d+)/i` without needing a regex crate.
fn parse_sewing_line(dept: &str) -> Option<(char, u32)> {
    let lower = dept.to_lowercase();
    let idx = lower.find("sewing")?;
    let mut rest = lower[idx + 6..].trim_start_matches(['.', ' ', '\t']);
    let mut prefix = 'L';
    if let Some(ch) = rest.chars().next()
        && (ch == 'l' || ch == 'a')
    {
        prefix = ch.to_ascii_uppercase();
        rest = &rest[1..];
    }
    let digits: String = rest.chars().take_while(|c| c.is_ascii_digit()).collect();
    if digits.is_empty() {
        return None;
    }
    let num: u32 = digits.parse().ok()?;
    Some((prefix, num))
}

fn infer_position_level(name: &str) -> i16 {
    let low = name.to_lowercase();
    if low.contains("dir") || low.contains("gm") || low.contains("mgr") || low.contains("manager") {
        4
    } else if low.contains("spv") || low.contains("chief") || low.contains("koord") {
        3
    } else if low.contains("adm")
        || low.contains("staff")
        || low.contains("account")
        || low.contains("hrd")
        || low.contains("leader")
        || low.contains("qc")
        || low.contains("maint")
        || low.contains("mekanik")
    {
        2
    } else {
        1
    }
}

fn collapse_whitespace(s: &str) -> String {
    s.split_whitespace().collect::<Vec<_>>().join(" ")
}

fn title_case(s: &str) -> String {
    s.split_whitespace()
        .map(|w| {
            let mut chars = w.chars();
            match chars.next() {
                Some(first) => {
                    let mut out = first.to_uppercase().to_string();
                    out.push_str(&chars.as_str().to_lowercase());
                    out
                }
                None => String::new(),
            }
        })
        .collect::<Vec<_>>()
        .join(" ")
}

fn slugify(s: &str) -> String {
    let mut out = String::new();
    let mut prev_dash = false;
    for ch in s.chars() {
        if ch.is_ascii_alphanumeric() {
            out.push(ch.to_ascii_lowercase());
            prev_dash = false;
        } else if !prev_dash && !out.is_empty() {
            out.push('-');
            prev_dash = true;
        }
    }
    out.trim_end_matches('-').to_string()
}

fn truncate_chars(s: &str, max_chars: usize) -> String {
    s.chars().take(max_chars).collect()
}
