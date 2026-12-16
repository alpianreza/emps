use std::collections::{BTreeMap, HashMap, HashSet};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, round2_from_e6};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{
    numeric_param_e4, resolve_for_module, resolve_profile_for_department, resolve_profile_for_employee,
};
use crate::operations::{
    IndicatorRawInput, ModuleEvaluation, clamp_e6_by_def, finalize_evaluation, format_param_factor,
    invalid_config_evaluation, pct_i128_e2, pending_evaluation, resolve_line_attendance,
};

pub struct DefectLineInput {
    pub defect_category_id: Option<i64>,
    pub root_cause_id: Option<i64>,
    pub defect_qty: i32,
    pub rework_qty: i32,
    pub is_repeated_defect: bool,
    pub investigation_status: Option<String>,
    pub investigation_notes: Option<String>,
}

pub struct RecordQcInspectionPayload {
    pub employee_id: i64,
    pub production_order_id: i64,
    pub operation_id: i64,
    pub inspection_date: NaiveDate,
    pub inspection_qty: i32,
    pub passed_first_pass_qty: Option<i32>,
    pub direct_defect_qty: Option<i32>,
    pub self_detected_qty: Option<i32>,
    pub quality_compliance_flag: bool,
    pub notes: Option<String>,
    pub defects: Vec<DefectLineInput>,
}

pub async fn record_inspection(
    payload: RecordQcInspectionPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.inspection_date, "inspection_date").await?;

    if payload.inspection_qty <= 0 {
        invalid!(inspection_qty => "Kuantitas inspeksi harus lebih besar dari nol.");
    }
    if payload.self_detected_qty.is_some_and(|v| v < 0) {
        invalid!(self_detected_qty => "Kuantitas self-detected tidak boleh bernilai negatif.");
    }

    let mut total_defect_qty = 0i32;
    let mut seen_keys: HashSet<String> = HashSet::new();
    for d in &payload.defects {
        if d.defect_qty < 0 || d.rework_qty < 0 {
            invalid!(defect_qty => "Kuantitas defect dan rework tidak boleh bernilai negatif.");
        }
        if d.rework_qty > payload.inspection_qty {
            invalid!(rework_qty => "Kuantitas rework tidak boleh melebihi kuantitas inspeksi.");
        }
        if d.defect_qty > 0 {
            let Some(cat_id) = d.defect_category_id else {
                invalid!(defect_category_id => "Setiap rincian temuan defect wajib memilih kategori defect yang valid.");
            };
            let key = format!(
                "{cat_id}:{}:{}",
                d.root_cause_id.unwrap_or(0),
                if d.is_repeated_defect { 1 } else { 0 }
            );
            if !seen_keys.insert(key) {
                invalid!(defect_qty => "Duplikasi baris defect dengan kategori yang sama dalam satu inspeksi tidak diizinkan.");
            }
        }
        total_defect_qty += d.defect_qty;
    }

    if total_defect_qty == 0
        && let Some(direct) = payload.direct_defect_qty
    {
        if direct < 0 {
            invalid!(defect_qty => "Jumlah defect tidak boleh bernilai negatif.");
        }
        total_defect_qty = direct;
    }

    if total_defect_qty > payload.inspection_qty {
        invalid!(defect_qty => "Jumlah defect tidak boleh melebihi kuantitas inspeksi.");
    }

    let fpy_qty = payload
        .passed_first_pass_qty
        .unwrap_or_else(|| (payload.inspection_qty - total_defect_qty).max(0))
        .max(0);

    let default_rca_opt: Option<i64> =
        db::query!("SELECT id FROM defect_root_causes WHERE is_active = true ORDER BY id ASC LIMIT 1")
            .scalar()
            .await?;

    struct ValidDefectRow {
        cat_id: i64,
        cat_name: String,
        rca_id: i64,
        affects_op: bool,
        defect_qty: i32,
        rework_qty: i32,
        repeated: bool,
        inv_status: String,
        inv_notes: Option<String>,
    }

    let mut prepared_defects = Vec::new();
    for d in payload.defects {
        if d.defect_qty <= 0 {
            continue;
        }
        let cat_id = d.defect_category_id.expect("validated");
        let cat_name: Option<String> =
            db::query!("SELECT name FROM defect_categories WHERE id = {cat_id} AND is_active = true LIMIT 1")
                .scalar()
                .await?;
        let Some(cat_name) = cat_name else {
            invalid!(defect_category_id => "Kategori defect tidak ditemukan atau sudah tidak aktif.");
        };

        let rca_id = match d.root_cause_id {
            Some(rid) => rid,
            None => match default_rca_opt {
                Some(did) => did,
                None => invalid!(root_cause_id => "Master root cause kualitas belum tersedia di database."),
            },
        };
        let rca_affects: Option<bool> = db::query!(
            "SELECT affects_operator_score FROM defect_root_causes WHERE id = {rca_id} AND is_active = true LIMIT 1"
        )
        .scalar()
        .await?;
        let Some(rca_affects) = rca_affects else {
            invalid!(root_cause_id => "Root cause defect tidak ditemukan atau sudah tidak aktif.");
        };

        let inv_status = match d.investigation_status.as_deref() {
            Some(s @ ("verified" | "under_investigation" | "reattributed" | "dismissed")) => s.to_string(),
            _ => "verified".to_string(),
        };
        let affects_op = rca_affects && inv_status != "dismissed";

        prepared_defects.push(ValidDefectRow {
            cat_id,
            cat_name,
            rca_id,
            affects_op,
            defect_qty: d.defect_qty,
            rework_qty: d.rework_qty,
            repeated: d.is_repeated_defect,
            inv_status,
            inv_notes: d.investigation_notes.filter(|s| !s.trim().is_empty()),
        });
    }

    let defects_logged = prepared_defects.len();
    let date_str = payload.inspection_date.format("%Y-%m-%d").to_string();
    let eid = payload.employee_id;
    let oid = payload.production_order_id;
    let opid = payload.operation_id;
    let iqty = payload.inspection_qty;
    let q_comp = payload.quality_compliance_flag;
    let notes_opt = payload.notes.clone().filter(|s| !s.trim().is_empty());

    let insp_id = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "INSERT INTO qc_inspections
                (employee_id, production_order_id, operation_id, inspection_date, inspection_qty,
                 passed_first_pass_qty, defect_qty, self_detected_qty, quality_compliance_flag,
                 inspector_id, is_locked, notes, created_at, updated_at)
             VALUES
                ({eid}, {oid}, {opid}, CAST({date_str} AS date), {iqty}, {fpy_qty}, {total_defect_qty},
                 0, {q_comp}, {actor_id}, false, {notes_opt}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("qc_inspection id");
        let iid: i64 = row.try_get("id")?;

        for df in prepared_defects {
            let cid = df.cat_id;
            let rid = df.rca_id;
            let dqty = df.defect_qty;
            let rep = df.repeated;
            let ist = df.inv_status;
            let inotes = df.inv_notes;
            let aff = df.affects_op;
            let def_row = db::query!(
                tx,
                "INSERT INTO defect_records
                    (qc_inspection_id, employee_id, defect_category_id, root_cause_id, defect_qty,
                     is_repeated_defect, investigation_status, investigation_notes, affects_operator_score,
                     created_at, updated_at)
                 VALUES
                    ({iid}, {eid}, {cid}, {rid}, {dqty}, {rep}, {ist}, {inotes}, {aff}, NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("defect_record id");
            let def_id: i64 = def_row.try_get("id")?;

            if df.rework_qty > 0 {
                let rqty = df.rework_qty;
                let rwk_note = format!("Rework dari inspeksi QC #{iid} ({})", df.cat_name);
                db::query!(
                    tx,
                    "INSERT INTO rework_records
                        (qc_inspection_id, defect_record_id, employee_id, root_cause_id, rework_qty,
                         completed_qty, rework_date, affects_operator_score, notes, verified_by, created_at, updated_at)
                     VALUES
                        ({iid}, {def_id}, {eid}, {rid}, {rqty}, {rqty}, CAST({date_str} AS date),
                         {aff}, {rwk_note}, {actor_id}, NOW(), NOW())"
                )
                .insert()
                .await?;
            }
        }

        Ok(iid)
    })
    .await?;

    let new_v = json!({
        "employee_id": eid,
        "inspection_date": payload.inspection_date.format("%Y-%m-%d").to_string(),
        "inspection_qty": iqty,
        "defect_qty": total_defect_qty,
        "self_detected_qty": 0,
        "defects_logged": defects_logged,
    });
    audit::record(
        Some(actor_id),
        "qc_inspection_recorded",
        r"App\Modules\Qc\Models\QcInspection",
        Some(insp_id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or("Pencatatan hasil inspeksi QC lini produksi"),
        ),
        None,
        request,
    )
    .await?;

    Ok(insp_id)
}

pub async fn investigate_defect(
    defect_id: i64,
    new_root_cause_id: i64,
    new_status: &str,
    investigation_notes: &str,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if !matches!(
        new_status,
        "verified" | "under_investigation" | "reattributed" | "dismissed"
    ) {
        invalid!(investigation_status => "Status investigasi tidak valid.");
    }

    let drow = db::query!(
        "SELECT d.qc_inspection_id, d.root_cause_id, d.investigation_status, d.affects_operator_score,
                d.investigation_notes, TO_CHAR(i.inspection_date, 'YYYY-MM-DD') AS idate_str, i.is_locked
         FROM defect_records d
         LEFT JOIN qc_inspections i ON i.id = d.qc_inspection_id
         WHERE d.id = {defect_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    if drow.try_get::<Option<bool>>("is_locked")? == Some(true) {
        invalid!(investigation_notes => "Inspeksi QC pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.");
    }
    if let Some(idate_str) = drow.try_get::<Option<String>>("idate_str")?
        && let Ok(idate) = NaiveDate::parse_from_str(&idate_str, "%Y-%m-%d")
    {
        governance::assert_date_not_locked(idate, "investigation_notes").await?;
    }

    let rca_affects: Option<bool> =
        db::query!("SELECT affects_operator_score FROM defect_root_causes WHERE id = {new_root_cause_id} LIMIT 1")
            .scalar()
            .await?;
    let Some(rca_affects) = rca_affects else {
        invalid!(root_cause_id => "Root cause defect tidak ditemukan.");
    };

    let new_affects = rca_affects && new_status != "dismissed";
    let old_snap = json!({
        "root_cause_id": drow.try_get::<i64>("root_cause_id")?,
        "investigation_status": drow.try_get::<String>("investigation_status")?,
        "affects_operator_score": drow.try_get::<bool>("affects_operator_score")?,
        "investigation_notes": drow.try_get::<Option<String>>("investigation_notes")?,
    });
    let clean_notes = investigation_notes.trim().to_string();
    let st_str = new_status.to_string();

    db::transaction(async move |tx| {
        db::query!(
            tx,
            "UPDATE defect_records
             SET root_cause_id = {new_root_cause_id}, investigation_status = {st_str},
                 investigation_notes = {clean_notes}, investigated_by = {actor_id},
                 investigated_at = NOW(), affects_operator_score = {new_affects}, updated_at = NOW()
             WHERE id = {defect_id}"
        )
        .update()
        .await?;

        db::query!(
            tx,
            "UPDATE rework_records
             SET root_cause_id = {new_root_cause_id}, affects_operator_score = {new_affects}, updated_at = NOW()
             WHERE defect_record_id = {defect_id}"
        )
        .update()
        .await?;

        Ok(())
    })
    .await?;

    let new_snap = json!({
        "root_cause_id": new_root_cause_id,
        "investigation_status": new_status,
        "affects_operator_score": new_affects,
        "investigation_notes": investigation_notes.trim(),
    });
    audit::record(
        Some(actor_id),
        "qc_defect_investigated",
        r"App\Modules\Qc\Models\DefectRecord",
        Some(defect_id),
        Some(&old_snap),
        Some(&new_snap),
        Some(investigation_notes.trim()),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub struct RecordLineQcPayload {
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub production_order_id: Option<i64>,
    pub style_code: Option<String>,
    pub inspection_date: NaiveDate,
    pub stage: String,
    pub inspection_qty: i32,
    pub defect_qty: i32,
    pub rework_qty: i32,
    pub defect_category_id: Option<i64>,
    pub notes: Option<String>,
}

#[derive(Clone, Debug, Serialize)]
pub struct QcInlineEmployeeOption {
    pub id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub position_name: Option<String>,
    pub attendance_status: Option<String>,
}

#[derive(Clone, Debug, Serialize)]
pub struct QcInlineContext {
    pub department_id: i64,
    pub inspection_date: String,
    pub line_daily_output: i64,
    pub line_output_records_count: i64,
    pub line_style_code: Option<String>,
    pub line_style_source: Option<String>,
    pub total_line_employees: usize,
    pub completed_count: usize,
    pub pending_employees: Vec<QcInlineEmployeeOption>,
}

/// Resolve per-employee QC Inline checklist context for a line & date:
/// - Lists active/probation employees assigned to `department_id` on `inspection_date`
/// - Excludes employees who already received an `inline` inspection on `inspection_date`
/// - Pulls daily `line_production_records.actual_output` sum & latest `style_code` for that line/date
pub async fn resolve_qc_inline_context(
    department_id: i64,
    inspection_date: NaiveDate,
) -> laravel::Result<QcInlineContext> {
    let date_str = inspection_date.format("%Y-%m-%d").to_string();

    let prod_row = db::query!(
        "SELECT COALESCE(SUM(actual_output), 0)::bigint AS out_sum,
                COUNT(*) AS rec_cnt,
                (SELECT style_code FROM line_production_records
                 WHERE department_id = {department_id}
                   AND record_date = CAST({date_str} AS date)
                   AND style_code IS NOT NULL AND TRIM(style_code) <> ''
                 ORDER BY id DESC LIMIT 1) AS st_code
         FROM line_production_records
         WHERE department_id = {department_id}
           AND record_date = CAST({date_str} AS date)"
    )
    .select_one()
    .await?
    .expect("line production aggregate");

    let line_daily_output: i64 = prod_row.try_get("out_sum")?;
    let line_output_records_count: i64 = prod_row.try_get("rec_cnt")?;
    let prod_style_code: Option<String> = prod_row.try_get("st_code")?;
    let (line_style_code, line_style_source) = if let Some(st) = prod_style_code {
        (Some(st), Some("production".to_string()))
    } else {
        let qc_style_code: Option<String> = db::query!(
            "SELECT style_code
             FROM line_qc_inspections
             WHERE department_id = {department_id}
               AND inspection_date = CAST({date_str} AS date)
               AND style_code IS NOT NULL
               AND TRIM(style_code) <> ''
             ORDER BY id DESC
             LIMIT 1"
        )
        .scalar()
        .await?;
        match qc_style_code {
            Some(st) => (Some(st), Some("qc".to_string())),
            None => (None, None),
        }
    };

    let emp_rows = db::query!(
        "WITH line_emps AS (
             SELECT e.id, e.employee_code, e.full_name, e.position_id, mv.to_position_id
             FROM employees e
             LEFT JOIN LATERAL (
                 SELECT m.to_department_id, m.to_position_id
                 FROM employee_movements m
                 WHERE m.employee_id = e.id
                   AND m.effective_date <= CAST({date_str} AS date)
                   AND (m.end_date IS NULL OR m.end_date >= CAST({date_str} AS date))
                 ORDER BY m.effective_date DESC, m.id DESC
                 LIMIT 1
             ) mv ON true
             WHERE e.deleted_at IS NULL
               AND e.employment_status IN ('active', 'probation')
               AND e.join_date <= CAST({date_str} AS date)
               AND COALESCE(mv.to_department_id, e.department_id) = {department_id}
         )
         SELECT le.id, le.employee_code, le.full_name,
                p.name AS pos_name,
                ar.status AS att_status,
                EXISTS (
                    SELECT 1 FROM line_qc_inspections q
                    WHERE q.employee_id = le.id
                      AND q.inspection_date = CAST({date_str} AS date)
                      AND q.stage = 'inline'
                ) AS already_inspected
         FROM line_emps le
         LEFT JOIN positions p ON p.id = COALESCE(le.to_position_id, le.position_id)
         LEFT JOIN attendance_records ar
           ON ar.employee_id = le.id
          AND ar.attendance_date = CAST({date_str} AS date)
         ORDER BY
           CASE WHEN ar.status IN ('present', 'late') THEN 0 ELSE 1 END,
           le.full_name ASC"
    )
    .select()
    .await?;

    let total_line_employees = emp_rows.len();
    let mut completed_count = 0usize;
    let mut pending_employees = Vec::with_capacity(emp_rows.len());

    for r in emp_rows {
        let already: bool = r.try_get("already_inspected")?;
        if already {
            completed_count += 1;
            continue;
        }
        pending_employees.push(QcInlineEmployeeOption {
            id: r.try_get("id")?,
            employee_code: r.try_get("employee_code")?,
            full_name: r.try_get("full_name")?,
            position_name: r.try_get("pos_name")?,
            attendance_status: r.try_get("att_status")?,
        });
    }

    Ok(QcInlineContext {
        department_id,
        inspection_date: date_str,
        line_daily_output,
        line_output_records_count,
        line_style_code,
        line_style_source,
        total_line_employees,
        completed_count,
        pending_employees,
    })
}

pub async fn record_line_qc_inspection(
    payload: RecordLineQcPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    record_line_qc_inspection_with_employee(payload, None, actor_id, request).await
}

pub async fn record_line_qc_inspection_with_employee(
    payload: RecordLineQcPayload,
    employee_id: Option<i64>,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.inspection_date, "inspection_date").await?;

    if payload.inspection_qty <= 0 {
        invalid!(inspection_qty => "Jumlah unit diperiksa QC harus lebih besar dari 0.");
    }
    if payload.defect_qty < 0 || payload.rework_qty < 0 {
        invalid!(defect_qty => "Jumlah defect dan rework tidak boleh negatif.");
    }
    if payload.defect_qty > payload.inspection_qty {
        invalid!(defect_qty => format!("Jumlah defect ({}) tidak boleh melebihi jumlah diperiksa ({}).", payload.defect_qty, payload.inspection_qty));
    }
    if payload.rework_qty > payload.inspection_qty {
        invalid!(rework_qty => format!("Jumlah rework ({}) tidak boleh melebihi jumlah diperiksa ({}).", payload.rework_qty, payload.inspection_qty));
    }

    let did = payload.department_id;
    let dept_name: Option<String> = db::query!("SELECT name FROM departments WHERE id = {did} LIMIT 1")
        .scalar()
        .await?;
    let Some(dept_name) = dept_name else {
        invalid!(department_id => "Departemen / line tidak ditemukan.");
    };

    let stage = if matches!(payload.stage.as_str(), "inline" | "endline" | "finishing" | "final_aql") {
        payload.stage.clone()
    } else {
        "endline".to_string()
    };
    let emp_opt = if stage == "inline" {
        employee_id.filter(|&eid| eid > 0)
    } else {
        None
    };

    let date_str = payload.inspection_date.format("%Y-%m-%d").to_string();
    let mut emp_label: Option<String> = None;
    if let Some(eid) = emp_opt {
        let emp_name: Option<String> =
            db::query!("SELECT full_name FROM employees WHERE id = {eid} AND deleted_at IS NULL LIMIT 1")
                .scalar()
                .await?;
        let Some(name) = emp_name else {
            invalid!(employee_id => "Karyawan tidak ditemukan.");
        };
        let dup: i64 = db::query!(
            "SELECT COUNT(*) FROM line_qc_inspections
             WHERE employee_id = {eid}
               AND inspection_date = CAST({date_str} AS date)
               AND stage = 'inline'"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if dup > 0 {
            invalid!(employee_id => format!("Karyawan {name} sudah selesai diisi inspeksi QC Inline pada tanggal {date_str}."));
        }
        emp_label = Some(name);
    }

    let mut st_code = payload
        .style_code
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_ascii_uppercase);
    if st_code.is_none() {
        st_code = db::query!(
            "SELECT style_code FROM line_production_records
             WHERE department_id = {did}
               AND record_date = CAST({date_str} AS date)
               AND style_code IS NOT NULL AND TRIM(style_code) <> ''
             ORDER BY id DESC LIMIT 1"
        )
        .scalar()
        .await?;
    }
    if st_code.is_none() {
        st_code = db::query!(
            "SELECT style_code FROM line_qc_inspections
             WHERE department_id = {did}
               AND inspection_date = CAST({date_str} AS date)
               AND style_code IS NOT NULL AND TRIM(style_code) <> ''
             ORDER BY id DESC LIMIT 1"
        )
        .scalar()
        .await?;
    }
    let notes_opt = payload.notes.clone().filter(|s| !s.trim().is_empty());
    let sec = payload.section_id;
    let oid = payload.production_order_id;
    let iqty = payload.inspection_qty;
    let dqty = payload.defect_qty;
    let rqty = payload.rework_qty;
    let dcat = payload.defect_category_id;

    let id: i64 = db::query!(
        "INSERT INTO line_qc_inspections
            (department_id, section_id, employee_id, production_order_id, style_code, inspection_date, stage,
             inspection_qty, defect_qty, rework_qty, defect_category_id, inspector_id, notes, created_at, updated_at)
         VALUES
            ({did}, {sec}, {emp_opt}, {oid}, {st_code}, CAST({date_str} AS date), {stage}, {iqty}, {dqty}, {rqty},
             {dcat}, {actor_id}, {notes_opt}, NOW(), NOW())
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("line_qc_inspection id");

    if let Some(ref style_val) = st_code {
        db::query!(
            "UPDATE line_production_records
             SET style_code = {style_val}, updated_at = NOW()
             WHERE department_id = {did}
               AND record_date = CAST({date_str} AS date)
               AND (style_code IS NULL OR TRIM(style_code) = '')"
        )
        .update()
        .await?;
    }

    crate::operations::upsert_style_code(st_code.as_deref(), actor_id).await?;

    let new_v = json!({
        "department_id": did,
        "employee_id": emp_opt,
        "inspection_date": date_str,
        "stage": stage,
        "inspection_qty": iqty,
        "defect_qty": dqty,
        "rework_qty": rqty,
        "defect_category_id": dcat,
        "style_code": st_code,
    });
    let default_reason = match emp_label {
        Some(ref name) => format!("Pencatatan inspeksi QC Inline {name} ({dept_name})"),
        None => format!("Pencatatan inspeksi QC harian line {dept_name}"),
    };
    audit::record(
        Some(actor_id),
        "line_qc_inspection_recorded",
        r"App\Modules\Qc\Models\LineQcInspection",
        Some(id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or(&default_reason),
        ),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub async fn update_line_qc_inspection(
    id: i64,
    payload: RecordLineQcPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    update_line_qc_inspection_with_employee(id, payload, None, actor_id, request).await
}

pub async fn update_line_qc_inspection_with_employee(
    id: i64,
    payload: RecordLineQcPayload,
    employee_id: Option<i64>,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let existing = db::query!(
        "SELECT department_id, employee_id, style_code, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS idate,
                stage, inspection_qty, defect_qty, rework_qty, defect_category_id, notes
         FROM line_qc_inspections WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let old_date_str: String = existing.try_get("idate")?;
    if let Ok(old_d) = NaiveDate::parse_from_str(&old_date_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(old_d, "inspection_date").await?;
    }
    governance::assert_date_not_locked(payload.inspection_date, "inspection_date").await?;

    if payload.inspection_qty <= 0 {
        invalid!(inspection_qty => "Jumlah unit diperiksa QC harus lebih besar dari 0.");
    }
    if payload.defect_qty < 0 || payload.rework_qty < 0 {
        invalid!(defect_qty => "Jumlah defect dan rework tidak boleh negatif.");
    }
    if payload.defect_qty > payload.inspection_qty {
        invalid!(defect_qty => format!("Jumlah defect ({}) tidak boleh melebihi jumlah diperiksa ({}).", payload.defect_qty, payload.inspection_qty));
    }
    if payload.rework_qty > payload.inspection_qty {
        invalid!(rework_qty => format!("Jumlah rework ({}) tidak boleh melebihi jumlah diperiksa ({}).", payload.rework_qty, payload.inspection_qty));
    }

    let prev_emp_id: Option<i64> = existing.try_get("employee_id")?;
    let old_v = json!({
        "department_id": existing.try_get::<i64>("department_id")?,
        "employee_id": prev_emp_id,
        "inspection_date": old_date_str,
        "stage": existing.try_get::<String>("stage")?,
        "style_code": existing.try_get::<Option<String>>("style_code")?,
        "inspection_qty": existing.try_get::<i32>("inspection_qty")?,
        "defect_qty": existing.try_get::<i32>("defect_qty")?,
        "rework_qty": existing.try_get::<i32>("rework_qty")?,
        "defect_category_id": existing.try_get::<Option<i64>>("defect_category_id")?,
        "notes": existing.try_get::<Option<String>>("notes")?,
    });

    let did = payload.department_id;
    let dept_ok: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {did}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dept_ok == 0 {
        invalid!(department_id => "Departemen / line tidak ditemukan.");
    }

    let stage = if matches!(payload.stage.as_str(), "inline" | "endline" | "finishing" | "final_aql") {
        payload.stage.clone()
    } else {
        "endline".to_string()
    };
    let next_emp_id = if stage == "inline" {
        employee_id.filter(|&eid| eid > 0).or(prev_emp_id)
    } else {
        None
    };
    let date_str = payload.inspection_date.format("%Y-%m-%d").to_string();
    if stage == "inline" {
        let Some(eid) = next_emp_id else {
            invalid!(employee_id => "Pilih karyawan line untuk inspeksi QC Inline per orang.");
        };
        let emp_name: Option<String> =
            db::query!("SELECT full_name FROM employees WHERE id = {eid} AND deleted_at IS NULL LIMIT 1")
                .scalar()
                .await?;
        let Some(name) = emp_name else {
            invalid!(employee_id => "Karyawan tidak ditemukan.");
        };
        let dup: i64 = db::query!(
            "SELECT COUNT(*) FROM line_qc_inspections
             WHERE employee_id = {eid}
               AND inspection_date = CAST({date_str} AS date)
               AND stage = 'inline'
               AND id <> {id}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if dup > 0 {
            invalid!(employee_id => format!("Karyawan {name} sudah selesai diisi inspeksi QC Inline pada tanggal {date_str}."));
        }
    }
    let st_code = payload
        .style_code
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_ascii_uppercase);
    let notes_opt = payload.notes.clone().filter(|s| !s.trim().is_empty());
    let iqty = payload.inspection_qty;
    let dqty = payload.defect_qty;
    let rqty = payload.rework_qty;
    let dcat = payload.defect_category_id;
    let old_dqty: i32 = existing.try_get("defect_qty")?;
    let clear_breakdown = dqty != old_dqty;

    db::query!(
        "UPDATE line_qc_inspections
         SET department_id = {did}, employee_id = {next_emp_id}, style_code = {st_code},
             inspection_date = CAST({date_str} AS date),
             stage = {stage}, inspection_qty = {iqty}, defect_qty = {dqty}, rework_qty = {rqty},
             defect_category_id = {dcat},
             defect_breakdown_json = CASE WHEN {clear_breakdown} THEN NULL ELSE defect_breakdown_json END,
             inspector_id = {actor_id}, notes = {notes_opt}, updated_at = NOW()
         WHERE id = {id}"
    )
    .update()
    .await?;

    if let Some(ref style_val) = st_code {
        db::query!(
            "UPDATE line_production_records
             SET style_code = {style_val}, updated_at = NOW()
             WHERE department_id = {did}
               AND record_date = CAST({date_str} AS date)
               AND (style_code IS NULL OR TRIM(style_code) = '')"
        )
        .update()
        .await?;
    }

    crate::operations::upsert_style_code(st_code.as_deref(), actor_id).await?;

    let new_v = json!({
        "department_id": did,
        "employee_id": next_emp_id,
        "inspection_date": date_str,
        "stage": stage,
        "style_code": st_code,
        "inspection_qty": iqty,
        "defect_qty": dqty,
        "rework_qty": rqty,
        "defect_category_id": dcat,
        "notes": notes_opt,
    });
    audit::record(
        Some(actor_id),
        "line_qc_inspection_updated",
        r"App\Modules\Qc\Models\LineQcInspection",
        Some(id),
        Some(&old_v),
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or("Pembaruan inspeksi & style QC harian line"),
        ),
        None,
        request,
    )
    .await?;

    Ok(())
}

#[derive(Clone, Debug, Serialize)]
pub struct LineQcSummary {
    pub has_data: bool,
    pub inspections_count: usize,
    pub inspected_days_count: usize,
    pub total_inspected_qty: i64,
    pub actual_defect_qty: i64,
    pub actual_rework_qty: i64,
    pub defect_rate_pct: Option<String>,
    pub fpy_pct: Option<String>,
    pub rework_rate_pct: Option<String>,
    pub defect_score: Option<String>,
    pub fpy_score: Option<String>,
    pub rework_score: Option<String>,
    pub total_score: Option<String>,
    pub primary_stage: Option<String>,
    pub finishing_checked_qty: i64,
    pub finishing_defect_qty: i64,
    pub finishing_defect_pct: Option<String>,
    pub endline_checked_qty: i64,
    pub endline_defect_qty: i64,
    pub endline_defect_pct: Option<String>,
    pub endline_finishing_gap_qty: i64,
}

pub async fn evaluate_line_summary(
    department_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<LineQcSummary> {
    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    let rows = db::query!(
        "SELECT TO_CHAR(inspection_date, 'YYYY-MM-DD') AS idate_str,
                stage, inspection_qty, defect_qty, rework_qty
         FROM line_qc_inspections
         WHERE department_id = {department_id}
           AND employee_id IS NULL
           AND inspection_date >= CAST({start_str} AS date)
           AND inspection_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    struct StageRow {
        date: String,
        stage: String,
        iqty: i64,
        dqty: i64,
        rqty: i64,
    }
    let mut parsed_rows = Vec::with_capacity(rows.len());
    let mut fin_checked: i64 = 0;
    let mut fin_defect: i64 = 0;
    let mut end_checked: i64 = 0;
    let mut end_defect: i64 = 0;

    for r in &rows {
        let stage: String = r.try_get("stage")?;
        let iqty = i64::from(r.try_get::<i32>("inspection_qty")?);
        let dqty = i64::from(r.try_get::<i32>("defect_qty")?);
        let rqty = i64::from(r.try_get::<i32>("rework_qty")?);
        if stage == "finishing" {
            fin_checked += iqty;
            fin_defect += dqty;
        } else if stage == "endline" {
            end_checked += iqty;
            end_defect += dqty;
        }
        parsed_rows.push(StageRow {
            date: r.try_get("idate_str")?,
            stage,
            iqty,
            dqty,
            rqty,
        });
    }

    let use_finishing_primary = fin_checked > 0;
    let mut total_iqty: i64 = 0;
    let mut total_dqty: i64 = 0;
    let mut total_rqty: i64 = 0;
    let mut days: HashSet<String> = HashSet::new();
    let mut counted_rows = 0usize;

    for pr in &parsed_rows {
        if use_finishing_primary && pr.stage != "finishing" {
            continue;
        }
        days.insert(pr.date.clone());
        total_iqty += pr.iqty;
        total_dqty += pr.dqty;
        total_rqty += pr.rqty;
        counted_rows += 1;
    }

    let finishing_defect_pct = if fin_checked > 0 {
        let raw_e6 = (i128::from(fin_defect) * 100_000_000) / i128::from(fin_checked);
        Some(format_e2(round2_from_e6(raw_e6)))
    } else {
        None
    };
    let endline_defect_pct = if end_checked > 0 {
        let raw_e6 = (i128::from(end_defect) * 100_000_000) / i128::from(end_checked);
        Some(format_e2(round2_from_e6(raw_e6)))
    } else {
        None
    };
    let endline_finishing_gap_qty = if fin_checked > 0 && end_checked > 0 {
        end_checked - fin_checked
    } else {
        0
    };

    if parsed_rows.is_empty() || total_iqty <= 0 {
        return Ok(LineQcSummary {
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
        });
    }

    let profile = resolve_profile_for_department(department_id, period_end).await?;
    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::Qc, period_end, false).await?;
    if !cfg.is_valid {
        return Ok(LineQcSummary {
            has_data: true,
            inspections_count: counted_rows,
            inspected_days_count: days.len(),
            total_inspected_qty: total_iqty,
            actual_defect_qty: total_dqty,
            actual_rework_qty: total_rqty,
            defect_rate_pct: None,
            fpy_pct: None,
            rework_rate_pct: None,
            defect_score: None,
            fpy_score: None,
            rework_score: None,
            total_score: None,
            primary_stage: Some(if use_finishing_primary {
                "finishing".to_string()
            } else {
                "all".to_string()
            }),
            finishing_checked_qty: fin_checked,
            finishing_defect_qty: fin_defect,
            finishing_defect_pct,
            endline_checked_qty: end_checked,
            endline_defect_qty: end_defect,
            endline_defect_pct,
            endline_finishing_gap_qty,
        });
    }
    let def_def = cfg.find("QC-DEF");
    let fpy_def = cfg.find("QC-FPY");
    let rwk_def = cfg.find("QC-RWK");
    let def_factor_e4 = def_def.map_or(120_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 120_000, 0, 1_000_000)
    });
    let rwk_factor_e4 = rwk_def.map_or(100_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 100_000, 0, 1_000_000)
    });

    let iq = i128::from(total_iqty);
    let raw_def_e6 = (i128::from(total_dqty) * 100_000_000) / iq;
    let def_raw_e6 = clamp_e6_by_def(
        100_000_000 - (raw_def_e6 * def_factor_e4) / 10_000,
        def_def,
    );

    let clean_fpy = (total_iqty - total_dqty).max(0);
    let fpy_e2 = pct_i128_e2(i128::from(clean_fpy), iq);
    let fpy_raw_e6 = clamp_e6_by_def(fpy_e2 * 10_000, fpy_def);

    let raw_rwk_e6 = (i128::from(total_rqty) * 100_000_000) / iq;
    let rwk_raw_e6 = clamp_e6_by_def(
        100_000_000 - (raw_rwk_e6 * rwk_factor_e4) / 10_000,
        rwk_def,
    );

    let w_def_e4 = (def_raw_e6 * def_def.map_or(5000, |d| d.weight_e2)) / 1_000_000;
    let w_fpy_e4 = (fpy_raw_e6 * fpy_def.map_or(3000, |d| d.weight_e2)) / 1_000_000;
    let w_rwk_e4 = (rwk_raw_e6 * rwk_def.map_or(2000, |d| d.weight_e2)) / 1_000_000;
    let weighted_e4 = (w_def_e4 + w_fpy_e4 + w_rwk_e4).clamp(0, 1_000_000);

    Ok(LineQcSummary {
        has_data: true,
        inspections_count: counted_rows,
        inspected_days_count: days.len(),
        total_inspected_qty: total_iqty,
        actual_defect_qty: total_dqty,
        actual_rework_qty: total_rqty,
        defect_rate_pct: Some(format_e2(round2_from_e6(raw_def_e6))),
        fpy_pct: Some(format_e2(fpy_e2)),
        rework_rate_pct: Some(format_e2(round2_from_e6(raw_rwk_e6))),
        defect_score: Some(format_e2(round2_from_e6(def_raw_e6))),
        fpy_score: Some(format_e2(round2_from_e6(fpy_raw_e6))),
        rework_score: Some(format_e2(round2_from_e6(rwk_raw_e6))),
        total_score: Some(format_e2(crate::operations::round2_from_e4_local(weighted_e4))),
        primary_stage: Some(if use_finishing_primary {
            "finishing".to_string()
        } else {
            "all".to_string()
        }),
        finishing_checked_qty: fin_checked,
        finishing_defect_qty: fin_defect,
        finishing_defect_pct,
        endline_checked_qty: end_checked,
        endline_defect_qty: end_defect,
        endline_defect_pct,
        endline_finishing_gap_qty,
    })
}

pub async fn evaluate(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<ModuleEvaluation> {
    let smv_enabled = governance::is_smv_enabled().await?;
    let profile = resolve_profile_for_employee(employee_id, period_end).await?;
    if let Some(weights) =
        crate::kpi::runtime::resolve_profile_module_weights(profile.as_ref(), period_end).await?
        && let Some(&(w_e2, is_req)) = weights.get("qc")
        && w_e2 <= 0
        && !is_req
    {
        return Ok(ModuleEvaluation {
            is_complete: true,
            status: "TIDAK DINILAI (NON-QC)",
            total_score: None,
            missing_reasons: Vec::new(),
            indicators: Vec::new(),
            metrics: json!({ "not_applicable": true, "scoring_mode": "non_qc_profile" }),
            profile_code: profile.as_ref().map(|p| p.code.clone()),
            profile_version: profile.as_ref().map(|p| p.version),
            executed_formulas: BTreeMap::new(),
        });
    }
    if profile
        .as_ref()
        .is_some_and(|p| crate::operations::qc_operator::is_qc_operator_profile_code(&p.code))
    {
        return crate::operations::qc_operator::evaluate(employee_id, period_start, period_end).await;
    }

    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::Qc, period_end, smv_enabled).await?;

    if !cfg.is_valid {
        return Ok(invalid_config_evaluation(
            &cfg,
            "Konfigurasi indikator QC tidak valid.",
            json!({ "inspections_count": 0 }),
        ));
    }

    if !smv_enabled {
        return evaluate_line_non_smv(employee_id, period_start, period_end, &cfg).await;
    }

    evaluate_smv(employee_id, period_start, period_end, &cfg).await
}

async fn evaluate_smv(
    employee_id: i64,
    start: NaiveDate,
    end: NaiveDate,
    cfg: &crate::kpi::runtime::ResolvedModuleConfig,
) -> laravel::Result<ModuleEvaluation> {
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();

    let insp_rows = db::query!(
        "SELECT id, inspection_qty, defect_qty
         FROM qc_inspections
         WHERE employee_id = {employee_id}
           AND inspection_date >= CAST({start_str} AS date)
           AND inspection_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut total_iqty: i64 = 0;
    let mut insp_ids = Vec::with_capacity(insp_rows.len());
    let mut direct_defect_map = HashMap::new();
    for r in &insp_rows {
        let id: i64 = r.try_get("id")?;
        let iq: i32 = r.try_get("inspection_qty")?;
        let dq: i32 = r.try_get("defect_qty")?;
        total_iqty += i64::from(iq);
        insp_ids.push(id);
        direct_defect_map.insert(id, i64::from(dq.max(0)));
    }

    if insp_rows.is_empty() || total_iqty <= 0 {
        let reason = if insp_rows.is_empty() {
            "Catatan inspeksi QC (qc_inspections) periode ini belum tersedia."
        } else {
            "Total kuantitas inspeksi QC bernilai nol/tidak valid sehingga tidak dapat dinilai."
        };
        return Ok(pending_evaluation(
            cfg,
            reason,
            json!({
                "inspections_count": insp_rows.len(),
                "total_inspected_qty": total_iqty,
            }),
        ));
    }

    let def_rows = db::query!(
        "SELECT qc_inspection_id, defect_qty, investigation_status
         FROM defect_records
         WHERE employee_id = {employee_id}"
    )
    .select()
    .await?;

    let mut defs_by_insp: HashMap<i64, Vec<(i32, String)>> = HashMap::new();
    for dr in def_rows {
        let iid: i64 = dr.try_get("qc_inspection_id")?;
        if !insp_ids.contains(&iid) {
            continue;
        }
        defs_by_insp
            .entry(iid)
            .or_default()
            .push((dr.try_get("defect_qty")?, dr.try_get("investigation_status")?));
    }

    let mut actual_defect_qty: i64 = 0;
    let mut dismissed_defect_qty: i64 = 0;
    for iid in &insp_ids {
        if let Some(list) = defs_by_insp.get(iid)
            && !list.is_empty()
        {
            for (dq, st) in list {
                if st == "dismissed" {
                    dismissed_defect_qty += i64::from(*dq);
                } else {
                    actual_defect_qty += i64::from(*dq);
                }
            }
        } else {
            actual_defect_qty += direct_defect_map.get(iid).copied().unwrap_or(0);
        }
    }

    let rwk_rows = db::query!(
        "SELECT r.rework_qty, d.investigation_status AS defect_status
         FROM rework_records r
         LEFT JOIN defect_records d ON d.id = r.defect_record_id
         WHERE r.employee_id = {employee_id}
           AND r.rework_date >= CAST({start_str} AS date)
           AND r.rework_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut actual_rework_qty: i64 = 0;
    for rr in rwk_rows {
        let def_st: Option<String> = rr.try_get("defect_status")?;
        if def_st.as_deref() == Some("dismissed") {
            continue;
        }
        actual_rework_qty += i64::from(rr.try_get::<i32>("rework_qty")?);
    }

    let def_factor_e4 = cfg.find("QC-DEF").map_or(120_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 120_000, 0, 1_000_000)
    });
    let rwk_factor_e4 = cfg.find("QC-RWK").map_or(100_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 100_000, 0, 1_000_000)
    });

    let iq = i128::from(total_iqty);
    let raw_def_pct_e6 = (i128::from(actual_defect_qty) * 100_000_000) / iq;
    let def_pct_disp = format_e2(round2_from_e6(raw_def_pct_e6));
    let def_penalty_e6 = (raw_def_pct_e6 * def_factor_e4) / 10_000;
    let def_score_e6 = clamp_e6_by_def(100_000_000 - def_penalty_e6, cfg.find("QC-DEF"));

    let clean_fpy = (total_iqty - actual_defect_qty).max(0);
    let fpy_e2 = pct_i128_e2(i128::from(clean_fpy), iq);
    let fpy_score_e6 = clamp_e6_by_def(fpy_e2 * 10_000, cfg.find("QC-FPY"));

    let raw_rwk_pct_e6 = (i128::from(actual_rework_qty) * 100_000_000) / iq;
    let rwk_pct_disp = format_e2(round2_from_e6(raw_rwk_pct_e6));
    let rwk_penalty_e6 = (raw_rwk_pct_e6 * rwk_factor_e4) / 10_000;
    let rwk_score_e6 = clamp_e6_by_def(100_000_000 - rwk_penalty_e6, cfg.find("QC-RWK"));

    let inputs = [
        IndicatorRawInput {
            code: "QC-DEF",
            raw_e6: def_score_e6,
            detail: format!(
                "Defect Aktual {actual_defect_qty} pcs dari {total_iqty} inspeksi ({def_pct_disp}% · penalti {}× · berbasis hasil inspeksi aktual)",
                format_param_factor(def_factor_e4),
            ),
        },
        IndicatorRawInput {
            code: "QC-FPY",
            raw_e6: fpy_score_e6,
            detail: format!("{clean_fpy} / {total_iqty} pcs lolos pertama kali (hasil inspeksi aktual)"),
        },
        IndicatorRawInput {
            code: "QC-RWK",
            raw_e6: rwk_score_e6,
            detail: format!(
                "Rework Aktual {actual_rework_qty} pcs dari {total_iqty} inspeksi ({rwk_pct_disp}% · penalti {}×)",
                format_param_factor(rwk_factor_e4),
            ),
        },
    ];

    Ok(finalize_evaluation(
        cfg,
        &inputs,
        json!({
            "inspections_count": insp_rows.len(),
            "total_inspected_qty": total_iqty,
            "actual_defect_qty": actual_defect_qty,
            "actual_defect_rate_pct": def_pct_disp,
            "actual_rework_qty": actual_rework_qty,
            "actual_rework_rate_pct": rwk_pct_disp,
            "actual_fpy_qty": clean_fpy,
            "dismissed_defect_qty": dismissed_defect_qty,
            "attribution_excluded_from_score": true,
        }),
    ))
}

async fn evaluate_line_non_smv(
    employee_id: i64,
    start: NaiveDate,
    end: NaiveDate,
    cfg: &crate::kpi::runtime::ResolvedModuleConfig,
) -> laravel::Result<ModuleEvaluation> {
    let att = resolve_line_attendance(employee_id, start, end).await?;
    if !att.has_attendance {
        return Ok(pending_evaluation(
            cfg,
            att.missing_reason
                .unwrap_or_else(|| "Catatan kehadiran aktif periode ini belum tersedia.".into()),
            json!({
                "scoring_mode": "line_non_smv",
                "attended_days_count": 0,
                "inspections_count": 0,
                "total_inspected_qty": 0,
            }),
        ));
    }

    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let dept_ids_json = serde_json::to_string(&att.department_ids)?;

    let rows = db::query!(
        "SELECT department_id, employee_id, stage, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS idate_str,
                inspection_qty, defect_qty, rework_qty
         FROM line_qc_inspections
         WHERE department_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({dept_ids_json} AS jsonb)))
           AND inspection_date >= CAST({start_str} AS date)
           AND inspection_date <= CAST({end_str} AS date)
           AND (employee_id IS NULL OR employee_id = {employee_id})
         ORDER BY inspection_date ASC"
    )
    .select()
    .await?;

    struct MatchedLineQc {
        dept_id: i64,
        employee_id: Option<i64>,
        stage: String,
        date: String,
        iqty: i64,
        dqty: i64,
        rqty: i64,
    }

    let mut all_matched = Vec::new();
    for r in rows {
        let did: i64 = r.try_get("department_id")?;
        let d: String = r.try_get("idate_str")?;
        if att.date_to_department.get(&d) == Some(&did) {
            all_matched.push(MatchedLineQc {
                dept_id: did,
                employee_id: r.try_get("employee_id")?,
                stage: r.try_get("stage")?,
                date: d,
                iqty: i64::from(r.try_get::<i32>("inspection_qty")?),
                dqty: i64::from(r.try_get::<i32>("defect_qty")?),
                rqty: i64::from(r.try_get::<i32>("rework_qty")?),
            });
        }
    }

    let fin_checked: i64 = all_matched
        .iter()
        .filter(|m| m.stage == "finishing" && m.employee_id.is_none())
        .map(|m| m.iqty)
        .sum();
    let fin_defect: i64 = all_matched
        .iter()
        .filter(|m| m.stage == "finishing" && m.employee_id.is_none())
        .map(|m| m.dqty)
        .sum();
    let end_checked: i64 = all_matched
        .iter()
        .filter(|m| m.stage == "endline" && m.employee_id.is_none())
        .map(|m| m.iqty)
        .sum();
    let end_defect: i64 = all_matched
        .iter()
        .filter(|m| m.stage == "endline" && m.employee_id.is_none())
        .map(|m| m.dqty)
        .sum();
    let use_finishing_primary = fin_checked > 0;
    // Prevent double-counting per-employee inline rows on top of line-level finishing/endline totals on the same day.
    let line_level_days: HashSet<(i64, String)> = all_matched
        .iter()
        .filter(|m| m.employee_id.is_none() && (!use_finishing_primary || m.stage == "finishing"))
        .map(|m| (m.dept_id, m.date.clone()))
        .collect();
    let matched: Vec<MatchedLineQc> = if use_finishing_primary {
        all_matched
            .into_iter()
            .filter(|m| {
                (m.stage == "finishing" && m.employee_id.is_none())
                    || (m.employee_id.is_some() && !line_level_days.contains(&(m.dept_id, m.date.clone())))
            })
            .collect()
    } else {
        // When no finishing data exists, prefer line-level endline/final_aql on days that have it,
        // and include per-employee inline only on days without line-level totals.
        let endline_days: HashSet<(i64, String)> = all_matched
            .iter()
            .filter(|m| m.employee_id.is_none() && m.stage == "endline")
            .map(|m| (m.dept_id, m.date.clone()))
            .collect();
        all_matched
            .into_iter()
            .filter(|m| {
                if m.employee_id.is_some() {
                    !line_level_days.contains(&(m.dept_id, m.date.clone()))
                } else {
                    !(m.stage != "endline" && endline_days.contains(&(m.dept_id, m.date.clone())))
                }
            })
            .collect()
    };

    let total_iqty: i64 = matched.iter().map(|m| m.iqty).sum();
    if matched.is_empty() || total_iqty <= 0 {
        let line_names: Vec<&str> = att.department_names.values().map(String::as_str).collect();
        return Ok(pending_evaluation(
            cfg,
            format!(
                "Belum ada catatan inspeksi QC harian line ({}) pada hari hadir karyawan periode ini.",
                line_names.join(", ")
            ),
            json!({
                "scoring_mode": "line_non_smv",
                "attended_days_count": att.attended_days_count,
                "inspections_count": matched.len(),
                "total_inspected_qty": total_iqty,
                "lines_covered": line_names,
            }),
        ));
    }

    let total_dqty: i64 = matched.iter().map(|m| m.dqty).sum();
    let total_rqty: i64 = matched.iter().map(|m| m.rqty).sum();

    let def_factor_e4 = cfg.find("QC-DEF").map_or(120_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 120_000, 0, 1_000_000)
    });
    let rwk_factor_e4 = cfg.find("QC-RWK").map_or(100_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 100_000, 0, 1_000_000)
    });

    let iq = i128::from(total_iqty);
    let raw_def_pct_e6 = (i128::from(total_dqty) * 100_000_000) / iq;
    let def_pct_disp = format_e2(round2_from_e6(raw_def_pct_e6));
    let def_score_e6 = clamp_e6_by_def(
        100_000_000 - (raw_def_pct_e6 * def_factor_e4) / 10_000,
        cfg.find("QC-DEF"),
    );

    let clean_fpy = (total_iqty - total_dqty).max(0);
    let fpy_e2 = pct_i128_e2(i128::from(clean_fpy), iq);
    let fpy_score_e6 = clamp_e6_by_def(fpy_e2 * 10_000, cfg.find("QC-FPY"));

    let raw_rwk_pct_e6 = (i128::from(total_rqty) * 100_000_000) / iq;
    let rwk_pct_disp = format_e2(round2_from_e6(raw_rwk_pct_e6));
    let rwk_score_e6 = clamp_e6_by_def(
        100_000_000 - (raw_rwk_pct_e6 * rwk_factor_e4) / 10_000,
        cfg.find("QC-RWK"),
    );

    let mut by_dept: BTreeMap<i64, Vec<&MatchedLineQc>> = BTreeMap::new();
    for m in &matched {
        by_dept.entry(m.dept_id).or_default().push(m);
    }

    let mut breakdown = Vec::new();
    let mut summary_parts = Vec::new();
    for (did, list) in by_dept {
        let dname = att
            .department_names
            .get(&did)
            .cloned()
            .unwrap_or_else(|| format!("Line #{did}"));
        let uniq_days: HashSet<&str> = list.iter().map(|x| x.date.as_str()).collect();
        let days_cnt = uniq_days.len();
        summary_parts.push(format!("{dname} ({days_cnt} hr)"));
        breakdown.push(json!({
            "department_id": did,
            "department_name": dname,
            "matched_days": days_cnt,
            "inspected_qty": list.iter().map(|x| x.iqty).sum::<i64>(),
            "defect_qty": list.iter().map(|x| x.dqty).sum::<i64>(),
            "rework_qty": list.iter().map(|x| x.rqty).sum::<i64>(),
        }));
    }
    let summary_text = summary_parts.join(" + ");

    let inputs = [
        IndicatorRawInput {
            code: "QC-DEF",
            raw_e6: def_score_e6,
            detail: format!(
                "Defect Line {total_dqty} / {total_iqty} pcs ({def_pct_disp}% · penalti {}× · {summary_text})",
                format_param_factor(def_factor_e4),
            ),
        },
        IndicatorRawInput {
            code: "QC-FPY",
            raw_e6: fpy_score_e6,
            detail: format!("{clean_fpy} / {total_iqty} pcs lolos inspeksi QC pertama kali ({summary_text})"),
        },
        IndicatorRawInput {
            code: "QC-RWK",
            raw_e6: rwk_score_e6,
            detail: format!(
                "Rework Line {total_rqty} / {total_iqty} pcs ({rwk_pct_disp}% · penalti {}×)",
                format_param_factor(rwk_factor_e4),
            ),
        },
    ];

    Ok(finalize_evaluation(
        cfg,
        &inputs,
        json!({
            "scoring_mode": "line_non_smv",
            "attended_days_count": att.attended_days_count,
            "inspections_count": matched.len(),
            "total_inspected_qty": total_iqty,
            "actual_defect_qty": total_dqty,
            "actual_defect_rate_pct": def_pct_disp,
            "actual_rework_qty": total_rqty,
            "actual_rework_rate_pct": rwk_pct_disp,
            "actual_fpy_qty": clean_fpy,
            "primary_stage": if use_finishing_primary { "finishing" } else { "all" },
            "finishing_checked_qty": fin_checked,
            "finishing_defect_qty": fin_defect,
            "endline_checked_qty": end_checked,
            "endline_defect_qty": end_defect,
            "endline_finishing_gap_qty": if fin_checked > 0 && end_checked > 0 {
                end_checked - fin_checked
            } else {
                0
            },
            "line_breakdown": breakdown,
            "attribution_excluded_from_score": true,
        }),
    ))
}
