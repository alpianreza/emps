use std::collections::{BTreeMap, HashMap, HashSet};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, format_e4, parse_e2, parse_e4, round2_from_e6, try_parse_e4};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{
    numeric_param_e4, resolve_for_module, resolve_profile_for_department, resolve_profile_for_employee,
};
use crate::operations::{
    IndicatorRawInput, ModuleEvaluation, clamp_e6_by_def, finalize_evaluation, format_param_factor,
    invalid_config_evaluation, pct_i128_e2, pending_evaluation, resolve_line_attendance,
};

pub fn default_multiplier_for_difficulty(level: &str) -> &'static str {
    match level {
        "easy" => "1.0000",
        "hard" => "1.1200",
        "critical" => "1.2000",
        _ => "1.0500",
    }
}

pub fn downtime_attributable_to_operator(category: &str) -> bool {
    category == "operator_caused"
}

pub struct ProductionOrderPayload {
    pub id: Option<i64>,
    pub order_number: String,
    pub buyer_name: String,
    pub style_code: String,
    pub style_name: String,
    pub order_qty: i32,
    pub completed_qty: Option<i32>,
    pub difficulty_factor: Option<String>,
    pub start_date: NaiveDate,
    pub due_date: NaiveDate,
    pub completed_date: Option<NaiveDate>,
    pub status: Option<String>,
    pub notes: Option<String>,
}

pub async fn save_order(
    payload: ProductionOrderPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    if payload.order_qty <= 0 {
        invalid!(order_qty => "Jumlah order produksi harus lebih besar dari 0.");
    }
    if payload.completed_qty.is_some_and(|v| v < 0) {
        invalid!(completed_qty => "Jumlah output selesai tidak boleh bernilai negatif.");
    }
    if payload.due_date < payload.start_date {
        invalid!(due_date => "Tanggal target selesai (due_date) tidak boleh lebih awal dari tanggal mulai.");
    }
    let status = match payload.status.as_deref() {
        Some(s @ ("planned" | "in_progress" | "completed" | "delayed" | "cancelled")) => s.to_string(),
        _ => "in_progress".to_string(),
    };
    let ord_num = payload.order_number.trim().to_ascii_uppercase();
    let buyer = payload.buyer_name.trim().to_string();
    let style_c = payload.style_code.trim().to_ascii_uppercase();
    let style_n = payload.style_name.trim().to_string();
    let diff_e4 = match payload.difficulty_factor.as_deref().filter(|s| !s.trim().is_empty()) {
        Some(raw) => {
            let Some(v) = try_parse_e4(raw) else {
                invalid!(difficulty_factor => "Faktor kesulitan order harus berupa angka desimal valid.");
            };
            if !(1..=999_999).contains(&v) {
                invalid!(difficulty_factor => "Faktor kesulitan order harus antara 0.0001 hingga 99.9999.");
            }
            v
        }
        None => 10_000,
    };
    let diff_str = format_e4(diff_e4);
    let start_str = payload.start_date.format("%Y-%m-%d").to_string();
    let due_str = payload.due_date.format("%Y-%m-%d").to_string();
    let comp_date = payload
        .completed_date
        .map(|d| d.format("%Y-%m-%d").to_string())
        .or_else(|| (status == "completed").then(|| chrono::Local::now().format("%Y-%m-%d").to_string()));

    let oqty = payload.order_qty;
    let (oid, is_new, old_snap) = if let Some(id) = payload.id {
        let ex = db::query!(
            "SELECT order_number, buyer_name, style_code, order_qty, completed_qty,
                    CAST(difficulty_factor AS text) AS df, status
             FROM production_orders WHERE id = {id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
        let ex_completed: i32 = ex.try_get("completed_qty")?;
        let old_v = json!({
            "order_number": ex.try_get::<String>("order_number")?,
            "buyer_name": ex.try_get::<String>("buyer_name")?,
            "style_code": ex.try_get::<String>("style_code")?,
            "order_qty": ex.try_get::<i32>("order_qty")?,
            "difficulty_factor": ex.try_get::<String>("df")?,
            "status": ex.try_get::<String>("status")?,
        });
        let comp_qty = payload.completed_qty.unwrap_or(ex_completed);

        db::query!(
            "UPDATE production_orders
             SET order_number = {ord_num}, buyer_name = {buyer}, style_code = {style_c},
                 style_name = {style_n}, order_qty = {oqty}, completed_qty = {comp_qty},
                 difficulty_factor = CAST({diff_str} AS numeric(6,4)),
                 start_date = CAST({start_str} AS date), due_date = CAST({due_str} AS date),
                 completed_date = CAST({comp_date} AS date), status = {status}, updated_at = NOW()
             WHERE id = {id}"
        )
        .update()
        .await?;

        (id, false, Some(old_v))
    } else {
        let comp_qty = payload.completed_qty.unwrap_or(0);
        let id: i64 = db::query!(
            "INSERT INTO production_orders
                (order_number, buyer_name, style_code, style_name, order_qty, completed_qty,
                 difficulty_factor, start_date, due_date, completed_date, status, created_by, created_at, updated_at)
             VALUES
                ({ord_num}, {buyer}, {style_c}, {style_n}, {oqty}, {comp_qty},
                 CAST({diff_str} AS numeric(6,4)), CAST({start_str} AS date), CAST({due_str} AS date),
                 CAST({comp_date} AS date), {status}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .scalar()
        .await?
        .expect("order id");
        (id, true, None)
    };

    let new_v = json!({
        "order_number": payload.order_number.trim().to_ascii_uppercase(),
        "buyer_name": payload.buyer_name.trim(),
        "style_code": payload.style_code.trim().to_ascii_uppercase(),
        "order_qty": payload.order_qty,
        "difficulty_factor": format_e4(diff_e4),
        "status": status,
    });
    audit::record(
        Some(actor_id),
        if is_new {
            "production_order_created"
        } else {
            "production_order_updated"
        },
        r"App\Modules\Production\Models\ProductionOrder",
        Some(oid),
        old_snap.as_ref(),
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or("Pengelolaan Production Order"),
        ),
        None,
        request,
    )
    .await?;

    Ok(oid)
}

pub struct ProductionOperationPayload {
    pub id: Option<i64>,
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub operation_code: String,
    pub operation_name: String,
    pub machine_type: Option<String>,
    pub standard_smv: String,
    pub difficulty_level: String,
    pub difficulty_multiplier: Option<String>,
    pub is_active: bool,
}

pub async fn save_operation(
    payload: ProductionOperationPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let diff_lvl = if matches!(
        payload.difficulty_level.as_str(),
        "easy" | "medium" | "hard" | "critical"
    ) {
        payload.difficulty_level.clone()
    } else {
        "medium".to_string()
    };
    let mult_str = match payload
        .difficulty_multiplier
        .as_deref()
        .filter(|s| !s.trim().is_empty())
    {
        Some(raw) => {
            let Some(v) = try_parse_e4(raw) else {
                invalid!(difficulty_multiplier => "Multiplier kesulitan operasi harus berupa angka desimal valid.");
            };
            if !(1..=999_999).contains(&v) {
                invalid!(difficulty_multiplier => "Multiplier kesulitan operasi harus antara 0.0001 hingga 99.9999.");
            }
            format_e4(v)
        }
        None => default_multiplier_for_difficulty(&diff_lvl).to_string(),
    };
    let Some(smv_e4) = try_parse_e4(&payload.standard_smv) else {
        invalid!(standard_smv => "Nilai SMV standar harus berupa angka desimal valid.");
    };
    if smv_e4 <= 0 || smv_e4 > 9_999_999_999 {
        invalid!(standard_smv => "Nilai SMV standar harus lebih besar dari 0.");
    }
    let smv_str = format_e4(smv_e4);
    let op_code = payload.operation_code.trim().to_ascii_uppercase();
    let op_name = payload.operation_name.trim().to_string();
    let mach_opt = payload
        .machine_type
        .filter(|s| !s.trim().is_empty())
        .map(|s| s.trim().to_string());

    let did = payload.department_id;
    let dept_ok: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {did}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dept_ok == 0 {
        invalid!(department_id => "Departemen operasi produksi tidak ditemukan.");
    }
    let sec = payload.section_id;
    if let Some(sid) = sec {
        let sec_ok: i64 = db::query!("SELECT COUNT(*) FROM sections WHERE id = {sid}")
            .scalar()
            .await?
            .unwrap_or(0);
        if sec_ok == 0 {
            invalid!(section_id => "Seksi operasi produksi tidak ditemukan.");
        }
    }
    let act = payload.is_active;

    let (op_id, is_new, old_snap) = if let Some(id) = payload.id {
        let ex = db::query!(
            "SELECT operation_code, operation_name, CAST(standard_smv AS text) AS smv,
                    difficulty_level, CAST(difficulty_multiplier AS text) AS mult, is_active
             FROM production_operations WHERE id = {id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
        let old_v = json!({
            "operation_code": ex.try_get::<String>("operation_code")?,
            "operation_name": ex.try_get::<String>("operation_name")?,
            "standard_smv": ex.try_get::<String>("smv")?,
            "difficulty_level": ex.try_get::<String>("difficulty_level")?,
            "difficulty_multiplier": ex.try_get::<String>("mult")?,
        });

        db::query!(
            "UPDATE production_operations
             SET department_id = {did}, section_id = {sec}, operation_code = {op_code},
                 operation_name = {op_name}, machine_type = {mach_opt},
                 standard_smv = CAST({smv_str} AS numeric(10,4)),
                 difficulty_level = {diff_lvl},
                 difficulty_multiplier = CAST({mult_str} AS numeric(6,4)),
                 is_active = {act}, updated_at = NOW()
             WHERE id = {id}"
        )
        .update()
        .await?;

        (id, false, Some(old_v))
    } else {
        let id: i64 = db::query!(
            "INSERT INTO production_operations
                (department_id, section_id, operation_code, operation_name, machine_type,
                 standard_smv, difficulty_level, difficulty_multiplier, is_active, created_at, updated_at)
             VALUES
                ({did}, {sec}, {op_code}, {op_name}, {mach_opt},
                 CAST({smv_str} AS numeric(10,4)), {diff_lvl}, CAST({mult_str} AS numeric(6,4)),
                 {act}, NOW(), NOW())
             RETURNING id"
        )
        .scalar()
        .await?
        .expect("operation id");
        (id, true, None)
    };

    let new_v = json!({
        "operation_code": payload.operation_code.trim().to_ascii_uppercase(),
        "operation_name": payload.operation_name.trim(),
        "standard_smv": smv_str,
        "difficulty_level": payload.difficulty_level,
        "difficulty_multiplier": mult_str,
    });
    audit::record(
        Some(actor_id),
        if is_new {
            "production_operation_created"
        } else {
            "production_operation_updated"
        },
        r"App\Modules\Production\Models\ProductionOperation",
        Some(op_id),
        old_snap.as_ref(),
        Some(&new_v),
        Some("Pengelolaan standar operasi & SMV produksi"),
        None,
        request,
    )
    .await?;

    Ok(op_id)
}

pub struct RecordDowntimePayload {
    pub employee_id: Option<i64>,
    pub section_id: Option<i64>,
    pub production_order_id: Option<i64>,
    pub record_date: NaiveDate,
    pub downtime_minutes: i16,
    pub category: String,
    pub attributable_to_operator: Option<bool>,
    pub reason: String,
}

pub async fn record_downtime(
    payload: RecordDowntimePayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.record_date, "record_date").await?;
    if !(1..=1440).contains(&payload.downtime_minutes) {
        invalid!(downtime_minutes => "Durasi downtime harus berada di antara 1 hingga 1440 menit.");
    }
    if !matches!(
        payload.category.as_str(),
        "machine_breakdown"
            | "material_wait"
            | "power_outage"
            | "style_changeover"
            | "quality_hold"
            | "operator_caused"
    ) {
        invalid!(category => "Kategori downtime tidak valid.");
    }

    let mut sec_id = payload.section_id;
    if let Some(eid) = payload.employee_id {
        let row = db::query!("SELECT section_id FROM employees WHERE id = {eid} LIMIT 1")
            .select_one()
            .await?;
        let Some(erow) = row else {
            invalid!(employee_id => "Karyawan tidak ditemukan untuk pencatatan downtime.");
        };
        let emp_sec: Option<i64> = erow.try_get("section_id")?;
        if sec_id.is_some() && emp_sec.is_some() && sec_id != emp_sec {
            invalid!(section_id => "Section downtime tidak sesuai dengan section karyawan yang dipilih.");
        }
        if sec_id.is_none() {
            sec_id = emp_sec;
        }
    } else if let Some(sid) = sec_id {
        let cnt: i64 = db::query!("SELECT COUNT(*) FROM sections WHERE id = {sid}")
            .scalar()
            .await?
            .unwrap_or(0);
        if cnt == 0 {
            invalid!(section_id => "Section downtime tidak ditemukan.");
        }
    }

    let attr = payload
        .attributable_to_operator
        .unwrap_or_else(|| downtime_attributable_to_operator(&payload.category));
    let date_str = payload.record_date.format("%Y-%m-%d").to_string();
    let clean_reason = payload.reason.trim().to_string();
    let cat = payload.category.clone();

    let eid = payload.employee_id;
    let oid = payload.production_order_id;
    let mins = payload.downtime_minutes;

    let id: i64 = db::query!(
        "INSERT INTO downtime_records
            (employee_id, section_id, production_order_id, record_date, downtime_minutes,
             category, attributable_to_operator, reason, verified_by, created_at, updated_at)
         VALUES
            ({eid}, {sec_id}, {oid}, CAST({date_str} AS date), {mins},
             {cat}, {attr}, {clean_reason}, {actor_id}, NOW(), NOW())
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("downtime id");

    let new_v = json!({
        "employee_id": payload.employee_id,
        "section_id": sec_id,
        "record_date": payload.record_date.format("%Y-%m-%d").to_string(),
        "downtime_minutes": payload.downtime_minutes,
        "category": payload.category,
        "attributable_to_operator": attr,
    });
    audit::record(
        Some(actor_id),
        "production_downtime_recorded",
        r"App\Modules\Production\Models\DowntimeRecord",
        Some(id),
        None,
        Some(&new_v),
        Some(payload.reason.trim()),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub struct RecordWorkingHourPayload {
    pub employee_id: i64,
    pub work_date: NaiveDate,
    pub scheduled_minutes: i16,
    pub effective_working_minutes: i16,
    pub overtime_minutes: i16,
    pub idle_non_operator_minutes: i16,
    pub notes: Option<String>,
}

pub async fn record_working_hour(
    payload: RecordWorkingHourPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let employee_id = payload.employee_id;
    let work_date = payload.work_date;
    let scheduled_minutes = payload.scheduled_minutes;
    let effective_working_minutes = payload.effective_working_minutes;
    let overtime_minutes = payload.overtime_minutes;
    let idle_non_operator_minutes = payload.idle_non_operator_minutes;

    governance::assert_date_not_locked(work_date, "work_date").await?;

    if scheduled_minutes <= 0 || effective_working_minutes <= 0 || effective_working_minutes > 1440 {
        invalid!(effective_working_minutes => "Jam kerja efektif harus berada di antara 1 hingga 1440 menit.");
    }
    if !(0..=720).contains(&overtime_minutes) {
        invalid!(overtime_minutes => "Durasi lembur harus berada di antara 0 hingga 720 menit.");
    }
    if !(0..=1440).contains(&idle_non_operator_minutes) {
        invalid!(idle_non_operator_minutes => "Durasi idle non-operator tidak valid.");
    }

    let d_str = work_date.format("%Y-%m-%d").to_string();
    let notes_opt = payload
        .notes
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    let id: i64 = db::query!(
        "INSERT INTO working_hours
            (employee_id, work_date, scheduled_minutes, effective_working_minutes,
             overtime_minutes, idle_non_operator_minutes, notes, recorded_by, created_at, updated_at)
         VALUES
            ({employee_id}, CAST({d_str} AS date), {scheduled_minutes}, {effective_working_minutes},
             {overtime_minutes}, {idle_non_operator_minutes}, {notes_opt}, {actor_id}, NOW(), NOW())
         ON CONFLICT (employee_id, work_date) DO UPDATE SET
            scheduled_minutes = EXCLUDED.scheduled_minutes,
            effective_working_minutes = EXCLUDED.effective_working_minutes,
            overtime_minutes = EXCLUDED.overtime_minutes,
            idle_non_operator_minutes = EXCLUDED.idle_non_operator_minutes,
            notes = EXCLUDED.notes,
            recorded_by = EXCLUDED.recorded_by,
            updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("working_hour id");

    let new_v = json!({
        "employee_id": employee_id,
        "work_date": work_date.format("%Y-%m-%d").to_string(),
        "scheduled_minutes": scheduled_minutes,
        "effective_working_minutes": effective_working_minutes,
        "overtime_minutes": overtime_minutes,
        "idle_non_operator_minutes": idle_non_operator_minutes,
    });
    audit::record(
        Some(actor_id),
        "production_working_hours_recorded",
        r"App\Modules\Production\Models\WorkingHour",
        Some(id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .unwrap_or("Pencatatan jam kerja efektif produksi"),
        ),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub struct RecordProductionOutputPayload {
    pub employee_id: i64,
    pub production_order_id: i64,
    pub operation_id: i64,
    pub record_date: NaiveDate,
    pub actual_output: i32,
    pub rework_qty: i32,
    pub smv_applied: Option<String>,
    pub effective_working_minutes: Option<i16>,
    pub adjusted_target_qty: Option<String>,
    pub sop_compliance_flag: bool,
    pub order_completed_on_time: bool,
    pub notes: Option<String>,
}

pub async fn record_production_output(
    payload: RecordProductionOutputPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.record_date, "record_date").await?;

    if payload.actual_output < 0 || payload.rework_qty < 0 {
        invalid!(actual_output => "Output aktual dan jumlah rework tidak boleh bernilai negatif.");
    }
    if payload.actual_output > 0 && payload.rework_qty > payload.actual_output {
        invalid!(rework_qty => "Jumlah rework tidak boleh melebihi output aktual.");
    }
    let work_mins = payload.effective_working_minutes.unwrap_or(480);
    if work_mins <= 0 || work_mins > 1440 {
        invalid!(effective_working_minutes => "Jam kerja efektif harus berada di antara 1 hingga 1440 menit.");
    }

    let eid = payload.employee_id;
    let oid = payload.production_order_id;
    let opid = payload.operation_id;

    let emp_sec: Option<i64> = db::query!("SELECT section_id FROM employees WHERE id = {eid} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?
        .try_get("section_id")?;

    let ord_df_str: String =
        db::query!("SELECT CAST(difficulty_factor AS text) FROM production_orders WHERE id = {oid} LIMIT 1")
            .scalar()
            .await?
            .ok_or_else(|| laravel::abort(404))?;

    let op_smv_str: String =
        db::query!("SELECT CAST(standard_smv AS text) FROM production_operations WHERE id = {opid} LIMIT 1")
            .scalar()
            .await?
            .ok_or_else(|| laravel::abort(404))?;

    let smv_applied_e4 = match payload.smv_applied.as_deref().filter(|s| !s.trim().is_empty()) {
        Some(raw) => parse_e4(raw),
        None => (parse_e4(&op_smv_str) * parse_e4(&ord_df_str)) / 10_000,
    };
    if smv_applied_e4 <= 0 {
        invalid!(operation_id => "SMV operasi harus lebih besar dari nol.");
    }
    let smv_str = format_e4(smv_applied_e4);

    let date_str = payload.record_date.format("%Y-%m-%d").to_string();
    let eid = payload.employee_id;
    let oid = payload.production_order_id;
    let opid = payload.operation_id;
    let act_out = payload.actual_output;
    let rwk_qty = payload.rework_qty;
    let earned_e4 = i128::from(act_out) * smv_applied_e4;
    let earned_str = format_e4(earned_e4);
    let adj_target_override = payload.adjusted_target_qty.clone();
    let notes_opt = payload.notes.clone().filter(|s| !s.trim().is_empty());

    let (rec_id, adj_str_ret) = db::transaction(async move |tx| {
        db::query!(
            tx,
            "INSERT INTO working_hours
                (employee_id, work_date, scheduled_minutes, effective_working_minutes,
                 overtime_minutes, idle_non_operator_minutes, recorded_by, created_at, updated_at)
             VALUES
                ({eid}, CAST({date_str} AS date), 480, {work_mins}, 0, 0, {actor_id}, NOW(), NOW())
             ON CONFLICT (employee_id, work_date) DO NOTHING"
        )
        .insert()
        .await?;

        let wh_row = db::query!(
            tx,
            "SELECT effective_working_minutes, overtime_minutes
             FROM working_hours WHERE employee_id = {eid} AND work_date = CAST({date_str} AS date) LIMIT 1"
        )
        .select_one()
        .await?
        .expect("working hour row");
        let total_wm = i64::from(wh_row.try_get::<i16>("effective_working_minutes")?)
            + i64::from(wh_row.try_get::<i16>("overtime_minutes")?);

        let adj_target_e2 = match adj_target_override.as_deref().filter(|s| !s.trim().is_empty()) {
            Some(raw) => parse_e2(raw),
            None => (i128::from(total_wm) * 1_000_000) / smv_applied_e4,
        };
        let adj_str = format_e2(adj_target_e2);
        let base_target_qty = ((adj_target_e2 + 50) / 100).max(1) as i32;

        let smv_c1 = smv_str.clone();
        let adj_c1 = adj_str.clone();
        let total_wm_i16 = total_wm as i16;
        let tgt_row = db::query!(
            tx,
            "INSERT INTO production_targets
                (production_order_id, operation_id, employee_id, section_id, target_date,
                 base_target_qty, adjusted_target_qty, smv_used, working_minutes_planned,
                 version, change_reason, created_by, created_at, updated_at)
             VALUES
                ({oid}, {opid}, {eid}, {emp_sec}, CAST({date_str} AS date), {base_target_qty},
                 CAST({adj_c1} AS numeric(10,2)), CAST({smv_c1} AS numeric(10,4)), {total_wm_i16},
                 1, 'Target standar berbasis SMV, jam kerja aktual, & faktor kesulitan style', {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("target id");
        let tgt_id: i64 = tgt_row.try_get("id")?;

        let adj_c2 = adj_str.clone();
        let sop = payload.sop_compliance_flag;
        let ontime = payload.order_completed_on_time;
        let rec_row = db::query!(
            tx,
            "INSERT INTO production_records
                (employee_id, production_order_id, operation_id, production_target_id, record_date,
                 actual_output, rework_qty, smv_applied, earned_standard_minutes, adjusted_target_snapshot,
                 sop_compliance_flag, order_completed_on_time, is_locked, notes, recorded_by, created_at, updated_at)
             VALUES
                ({eid}, {oid}, {opid}, {tgt_id}, CAST({date_str} AS date), {act_out}, {rwk_qty},
                 CAST({smv_str} AS numeric(10,4)), CAST({earned_str} AS numeric(12,4)),
                 CAST({adj_c2} AS numeric(10,2)), {sop}, {ontime}, false, {notes_opt}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("production_record id");
        let rid: i64 = rec_row.try_get("id")?;

        db::query!(
            tx,
            "UPDATE production_orders SET completed_qty = completed_qty + {act_out}, updated_at = NOW()
             WHERE id = {oid}"
        )
        .update()
        .await?;

        Ok((rid, adj_str))
    })
    .await?;

    let new_v = json!({
        "employee_id": eid,
        "production_order_id": oid,
        "operation_id": opid,
        "record_date": payload.record_date.format("%Y-%m-%d").to_string(),
        "actual_output": act_out,
        "rework_qty": rwk_qty,
        "smv_applied": format_e4(smv_applied_e4),
        "earned_standard_minutes": format_e4(earned_e4),
        "adjusted_target_snapshot": adj_str_ret,
    });
    audit::record(
        Some(actor_id),
        "production_output_recorded",
        r"App\Modules\Production\Models\ProductionRecord",
        Some(rec_id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or("Pencatatan output produksi harian berbasis SMV"),
        ),
        None,
        request,
    )
    .await?;

    Ok(rec_id)
}

#[derive(Clone, Debug, Serialize)]
pub struct LineManpowerSnapshot {
    pub department_id: i64,
    pub record_date: String,
    pub standard_manpower: i64,
    pub attended_manpower: i64,
    pub present_count: i64,
    pub late_count: i64,
    pub absent_or_leave_count: i64,
    pub has_attendance_data: bool,
    pub line_style_code: Option<String>,
    pub line_style_source: Option<String>,
}

/// Resolve standard active manpower & actual HRD-attended operators (`present` + `late`)
/// for a given production line (`department_id`) on `record_date`.
pub async fn resolve_line_manpower(
    department_id: i64,
    record_date: NaiveDate,
) -> laravel::Result<LineManpowerSnapshot> {
    let date_str = record_date.format("%Y-%m-%d").to_string();

    // Match active/probation employees assigned to this department on `record_date`
    // (respecting historical movements if present, falling back to employees.department_id)
    let row = db::query!(
        "WITH line_emps AS (
             SELECT e.id
             FROM employees e
             LEFT JOIN LATERAL (
                 SELECT m.to_department_id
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
         SELECT
             (SELECT COUNT(*) FROM line_emps) AS std_mp,
             COUNT(ar.id) AS total_att_rows,
             COUNT(ar.id) FILTER (WHERE ar.status = 'present') AS present_cnt,
             COUNT(ar.id) FILTER (WHERE ar.status = 'late') AS late_cnt,
             COUNT(ar.id) FILTER (WHERE ar.status NOT IN ('present', 'late', 'holiday')) AS absent_leave_cnt
         FROM line_emps le
         LEFT JOIN attendance_records ar
           ON ar.employee_id = le.id
          AND ar.attendance_date = CAST({date_str} AS date)"
    )
    .select_one()
    .await?
    .expect("line manpower aggregate");

    let standard_manpower: i64 = row.try_get("std_mp")?;
    let total_att_rows: i64 = row.try_get("total_att_rows")?;
    let present_count: i64 = row.try_get("present_cnt")?;
    let late_count: i64 = row.try_get("late_cnt")?;
    let absent_or_leave_count: i64 = row.try_get("absent_leave_cnt")?;
    let attended_manpower = present_count + late_count;

    let prod_style_code: Option<String> = db::query!(
        "SELECT style_code
         FROM line_production_records
         WHERE department_id = {department_id}
           AND record_date = CAST({date_str} AS date)
           AND style_code IS NOT NULL
           AND TRIM(style_code) <> ''
         ORDER BY id DESC
         LIMIT 1"
    )
    .scalar()
    .await?;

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

    Ok(LineManpowerSnapshot {
        department_id,
        record_date: date_str,
        standard_manpower,
        attended_manpower,
        present_count,
        late_count,
        absent_or_leave_count,
        has_attendance_data: total_att_rows > 0,
        line_style_code,
        line_style_source,
    })
}

pub struct RecordLineProductionPayload {
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub production_order_id: Option<i64>,
    pub style_code: Option<String>,
    pub record_date: NaiveDate,
    pub target_output: i32,
    pub actual_output: i32,
    pub standard_manpower: i16,
    pub actual_manpower: i16,
    pub standard_working_minutes: i16,
    pub actual_working_minutes: i16,
    pub rework_qty: i32,
    pub notes: Option<String>,
}

pub async fn record_line_production(
    payload: RecordLineProductionPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.record_date, "record_date").await?;

    if payload.target_output <= 0 {
        invalid!(target_output => "Target produksi line harus lebih besar dari 0 pcs.");
    }
    if payload.actual_output < 0 || payload.rework_qty < 0 {
        invalid!(actual_output => "Realisasi output dan rework tidak boleh bernilai negatif.");
    }
    if payload.standard_manpower <= 0 || payload.actual_manpower <= 0 {
        invalid!(actual_manpower => "Jumlah manpower standar dan hadir aktual harus lebih besar dari 0.");
    }
    if payload.standard_working_minutes <= 0
        || payload.actual_working_minutes <= 0
        || payload.actual_working_minutes > 960
    {
        invalid!(actual_working_minutes => "Jam kerja aktual line harus antara 1 hingga 960 menit.");
    }

    let did = payload.department_id;
    let dept_name: Option<String> = db::query!("SELECT name FROM departments WHERE id = {did} LIMIT 1")
        .scalar()
        .await?;
    let Some(dept_name) = dept_name else {
        invalid!(department_id => "Departemen / line tidak ditemukan.");
    };

    let date_str = payload.record_date.format("%Y-%m-%d").to_string();
    let mut st = payload
        .style_code
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_ascii_uppercase);
    if st.is_none() {
        st = db::query!(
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
    let oid = payload.production_order_id;
    let sec = payload.section_id;
    let tgt = payload.target_output;
    let act_out = payload.actual_output;
    let std_mp = payload.standard_manpower;
    let act_mp = payload.actual_manpower;
    let std_min = payload.standard_working_minutes;
    let act_min = payload.actual_working_minutes;
    let rwk = payload.rework_qty;
    let st_tx = st.clone();
    let date_tx = date_str.clone();

    let id = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "INSERT INTO line_production_records
                (department_id, section_id, production_order_id, style_code, record_date,
                 target_output, actual_output, standard_manpower, actual_manpower,
                 standard_working_minutes, actual_working_minutes, rework_qty, notes, recorded_by, created_at, updated_at)
             VALUES
                ({did}, {sec}, {oid}, {st_tx}, CAST({date_tx} AS date), {tgt}, {act_out}, {std_mp}, {act_mp},
                 {std_min}, {act_min}, {rwk}, {notes_opt}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("line_production_record id");
        let lid: i64 = row.try_get("id")?;

        if let Some(order_id) = oid
            && act_out > 0
        {
            db::query!(
                tx,
                "UPDATE production_orders SET completed_qty = completed_qty + {act_out}, updated_at = NOW()
                 WHERE id = {order_id}"
            )
            .update()
            .await?;
        }

        Ok(lid)
    })
    .await?;

    if let Some(ref style_val) = st {
        db::query!(
            "UPDATE line_qc_inspections
             SET style_code = {style_val}, updated_at = NOW()
             WHERE department_id = {did}
               AND inspection_date = CAST({date_str} AS date)
               AND (style_code IS NULL OR TRIM(style_code) = '')"
        )
        .update()
        .await?;
    }

    crate::operations::upsert_style_code(st.as_deref(), actor_id).await?;

    let new_v = json!({
        "department_id": payload.department_id,
        "record_date": date_str,
        "style_code": st,
        "target_output": payload.target_output,
        "actual_output": payload.actual_output,
        "standard_manpower": payload.standard_manpower,
        "actual_manpower": payload.actual_manpower,
        "standard_working_minutes": payload.standard_working_minutes,
        "actual_working_minutes": payload.actual_working_minutes,
    });
    audit::record(
        Some(actor_id),
        "line_production_recorded",
        r"App\Modules\Production\Models\LineProductionRecord",
        Some(id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or(&format!("Pencatatan output harian line {dept_name} (Non-SMV)")),
        ),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub async fn update_line_production(
    id: i64,
    payload: RecordLineProductionPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let existing = db::query!(
        "SELECT department_id, production_order_id, style_code, TO_CHAR(record_date, 'YYYY-MM-DD') AS rdate,
                target_output, actual_output, standard_manpower, actual_manpower,
                standard_working_minutes, actual_working_minutes, notes
         FROM line_production_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let old_date_str: String = existing.try_get("rdate")?;
    if let Ok(old_d) = NaiveDate::parse_from_str(&old_date_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(old_d, "record_date").await?;
    }
    governance::assert_date_not_locked(payload.record_date, "record_date").await?;

    if payload.target_output <= 0 {
        invalid!(target_output => "Target produksi line harus lebih besar dari 0 pcs.");
    }
    if payload.actual_output < 0 || payload.rework_qty < 0 {
        invalid!(actual_output => "Realisasi output dan rework tidak boleh bernilai negatif.");
    }
    if payload.standard_manpower <= 0 || payload.actual_manpower <= 0 {
        invalid!(actual_manpower => "Jumlah manpower standar dan hadir aktual harus lebih besar dari 0.");
    }
    if payload.standard_working_minutes <= 0
        || payload.actual_working_minutes <= 0
        || payload.actual_working_minutes > 960
    {
        invalid!(actual_working_minutes => "Jam kerja aktual line harus antara 1 hingga 960 menit.");
    }

    let did = payload.department_id;
    let dept_exists: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {did}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dept_exists == 0 {
        invalid!(department_id => "Departemen / line tidak ditemukan.");
    }

    let old_order_id: Option<i64> = existing.try_get("production_order_id")?;
    let old_actual_out: i32 = existing.try_get("actual_output")?;

    let old_v = json!({
        "department_id": existing.try_get::<i64>("department_id")?,
        "production_order_id": old_order_id,
        "record_date": old_date_str,
        "style_code": existing.try_get::<Option<String>>("style_code")?,
        "target_output": existing.try_get::<i32>("target_output")?,
        "actual_output": old_actual_out,
        "standard_manpower": existing.try_get::<i16>("standard_manpower")?,
        "actual_manpower": existing.try_get::<i16>("actual_manpower")?,
        "standard_working_minutes": existing.try_get::<i16>("standard_working_minutes")?,
        "actual_working_minutes": existing.try_get::<i16>("actual_working_minutes")?,
        "notes": existing.try_get::<Option<String>>("notes")?,
    });

    let new_order_id = payload.production_order_id.or(old_order_id);
    let st = payload
        .style_code
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_ascii_uppercase);
    let notes_opt = payload.notes.clone().filter(|s| !s.trim().is_empty());
    let date_str = payload.record_date.format("%Y-%m-%d").to_string();
    let tgt = payload.target_output;
    let act_out = payload.actual_output;
    let std_mp = payload.standard_manpower;
    let act_mp = payload.actual_manpower;
    let std_min = payload.standard_working_minutes;
    let act_min = payload.actual_working_minutes;
    let rwk = payload.rework_qty;
    let st_tx = st.clone();
    let date_tx = date_str.clone();
    let notes_tx = notes_opt.clone();

    db::transaction(async move |tx| {
        db::query!(
            tx,
            "UPDATE line_production_records
             SET department_id = {did}, production_order_id = {new_order_id}, style_code = {st_tx},
                 record_date = CAST({date_tx} AS date),
                 target_output = {tgt}, actual_output = {act_out},
                 standard_manpower = {std_mp}, actual_manpower = {act_mp},
                 standard_working_minutes = {std_min}, actual_working_minutes = {act_min},
                 rework_qty = {rwk}, notes = {notes_tx}, recorded_by = {actor_id}, updated_at = NOW()
             WHERE id = {id}"
        )
        .update()
        .await?;

        if old_order_id == new_order_id {
            if let Some(oid) = new_order_id {
                let delta = act_out - old_actual_out;
                if delta != 0 {
                    db::query!(
                        tx,
                        "UPDATE production_orders
                         SET completed_qty = GREATEST(0, completed_qty + {delta}), updated_at = NOW()
                         WHERE id = {oid}"
                    )
                    .update()
                    .await?;
                }
            }
        } else {
            if let Some(old_oid) = old_order_id
                && old_actual_out > 0
            {
                db::query!(
                    tx,
                    "UPDATE production_orders
                     SET completed_qty = GREATEST(0, completed_qty - {old_actual_out}), updated_at = NOW()
                     WHERE id = {old_oid}"
                )
                .update()
                .await?;
            }
            if let Some(new_oid) = new_order_id
                && act_out > 0
            {
                db::query!(
                    tx,
                    "UPDATE production_orders
                     SET completed_qty = completed_qty + {act_out}, updated_at = NOW()
                     WHERE id = {new_oid}"
                )
                .update()
                .await?;
            }
        }

        Ok(())
    })
    .await?;

    if let Some(ref style_val) = st {
        db::query!(
            "UPDATE line_qc_inspections
             SET style_code = {style_val}, updated_at = NOW()
             WHERE department_id = {did}
               AND inspection_date = CAST({date_str} AS date)
               AND (style_code IS NULL OR TRIM(style_code) = '')"
        )
        .update()
        .await?;
    }

    crate::operations::upsert_style_code(st.as_deref(), actor_id).await?;

    let new_v = json!({
        "department_id": did,
        "record_date": date_str,
        "style_code": st,
        "target_output": tgt,
        "actual_output": act_out,
        "standard_manpower": std_mp,
        "actual_manpower": act_mp,
        "standard_working_minutes": std_min,
        "actual_working_minutes": act_min,
        "notes": notes_opt,
    });
    audit::record(
        Some(actor_id),
        "line_production_updated",
        r"App\Modules\Production\Models\LineProductionRecord",
        Some(id),
        Some(&old_v),
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or("Pembaruan output & style harian line (Non-SMV)"),
        ),
        None,
        request,
    )
    .await?;

    Ok(())
}

#[derive(Clone, Debug, Serialize)]
pub struct LineProductionSummary {
    pub has_data: bool,
    pub working_days_count: usize,
    pub records_count: usize,
    pub total_target_output: i64,
    pub total_actual_output: i64,
    pub target_achievement_score: Option<String>,
    pub manpower_productivity_score: Option<String>,
    pub target_consistency_score: Option<String>,
    pub total_score: Option<String>,
    pub consistent_days: usize,
    pub consistency_threshold_pct: String,
    pub avg_actual_manpower: String,
    pub avg_standard_manpower: String,
}

#[derive(Clone)]
struct LineProdRow {
    department_id: i64,
    record_date: String,
    target_output: i64,
    actual_output: i64,
    standard_manpower: i64,
    actual_manpower: i64,
    standard_working_minutes: i64,
    actual_working_minutes: i64,
}

struct LineCalcResult {
    working_days_count: usize,
    total_target_output: i64,
    total_actual_output: i64,
    target_raw_pct_e2: i128,
    target_score_e6: i128,
    productivity_raw_pct_e2: i128,
    productivity_score_e6: i128,
    consistent_days: usize,
    consistency_score_e6: i128,
}

struct LineScoreParams {
    tgt_cap_e6: i128,
    prd_cap_e6: i128,
    consistency_threshold_e4: i128,
    tgt_min_e6: i128,
    prd_min_e6: i128,
    cst_min_e6: i128,
    max_consistency_e6: i128,
}

fn compute_line_non_smv_scores(records: &[LineProdRow], p: &LineScoreParams) -> LineCalcResult {
    let mut total_actual: i64 = 0;
    let mut total_target: i64 = 0;
    let mut consistent_days = 0usize;
    let mut sum_daily_prod_e6: i128 = 0;

    let mut by_line_day: BTreeMap<(i64, String), Vec<&LineProdRow>> = BTreeMap::new();
    for r in records {
        by_line_day
            .entry((r.department_id, r.record_date.clone()))
            .or_default()
            .push(r);
    }

    let working_days_count = by_line_day.len();
    for day_recs in by_line_day.values() {
        let mut day_target: i64 = 0;
        let mut day_actual: i64 = 0;
        let mut day_prod_weighted_sum_e6: i128 = 0;
        let mut day_prod_weight_total: i128 = 0;

        for rec in day_recs {
            day_target += rec.target_output;
            day_actual += rec.actual_output;

            if rec.target_output > 0
                && rec.actual_manpower > 0
                && rec.actual_working_minutes > 0
                && rec.standard_manpower > 0
                && rec.standard_working_minutes > 0
            {
                let num = i128::from(rec.actual_output)
                    * i128::from(rec.standard_manpower * rec.standard_working_minutes)
                    * 100;
                let den = i128::from(rec.target_output) * i128::from(rec.actual_manpower * rec.actual_working_minutes);
                let row_prod_e6 = if den > 0 { (num * 1_000_000) / den } else { 0 };
                day_prod_weighted_sum_e6 += row_prod_e6 * i128::from(rec.target_output);
                day_prod_weight_total += i128::from(rec.target_output);
            }
        }

        total_target += day_target;
        total_actual += day_actual;

        let day_ach_e6 = if day_target > 0 {
            (i128::from(day_actual) * 100_000_000) / i128::from(day_target)
        } else {
            0
        };
        if day_ach_e6 >= p.consistency_threshold_e4 * 100 {
            consistent_days += 1;
        }

        let day_prod_pct_e6 = if day_prod_weight_total > 0 {
            day_prod_weighted_sum_e6 / day_prod_weight_total
        } else {
            0
        };
        sum_daily_prod_e6 += day_prod_pct_e6;
    }

    let target_raw_pct_e2 = pct_i128_e2(i128::from(total_actual), i128::from(total_target));
    let target_score_e6 = (target_raw_pct_e2 * 10_000).clamp(p.tgt_min_e6, p.tgt_cap_e6);

    let prod_raw_pct_e2 = if working_days_count > 0 {
        round2_from_e6(sum_daily_prod_e6 / (working_days_count as i128))
    } else {
        0
    };
    let productivity_score_e6 = (prod_raw_pct_e2 * 10_000).clamp(p.prd_min_e6, p.prd_cap_e6);

    let cons_e2 = pct_i128_e2(consistent_days as i128, working_days_count as i128);
    let consistency_score_e6 = (cons_e2 * 10_000).clamp(p.cst_min_e6, p.max_consistency_e6);

    LineCalcResult {
        working_days_count,
        total_target_output: total_target,
        total_actual_output: total_actual,
        target_raw_pct_e2,
        target_score_e6,
        productivity_raw_pct_e2: prod_raw_pct_e2,
        productivity_score_e6,
        consistent_days,
        consistency_score_e6,
    }
}

pub async fn evaluate_line_summary(
    department_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<LineProductionSummary> {
    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    let rows = db::query!(
        "SELECT department_id, TO_CHAR(record_date, 'YYYY-MM-DD') AS rec_date,
                target_output, actual_output,
                standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes
         FROM line_production_records
         WHERE department_id = {department_id}
           AND record_date >= CAST({start_str} AS date)
           AND record_date <= CAST({end_str} AS date)
         ORDER BY record_date ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        return Ok(LineProductionSummary {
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
        });
    }

    let mut recs = Vec::with_capacity(rows.len());
    let mut sum_act_mp: i128 = 0;
    let mut sum_std_mp: i128 = 0;
    for r in rows {
        let act_mp = i64::from(r.try_get::<i16>("actual_manpower")?);
        let std_mp = i64::from(r.try_get::<i16>("standard_manpower")?);
        sum_act_mp += i128::from(act_mp);
        sum_std_mp += i128::from(std_mp);
        recs.push(LineProdRow {
            department_id: r.try_get("department_id")?,
            record_date: r.try_get("rec_date")?,
            target_output: i64::from(r.try_get::<i32>("target_output")?),
            actual_output: i64::from(r.try_get::<i32>("actual_output")?),
            standard_manpower: std_mp,
            actual_manpower: act_mp,
            standard_working_minutes: i64::from(r.try_get::<i16>("standard_working_minutes")?),
            actual_working_minutes: i64::from(r.try_get::<i16>("actual_working_minutes")?),
        });
    }

    let profile = resolve_profile_for_department(department_id, period_end).await?;
    // Line summary always evaluates the Non-SMV 3-indicator contract (PROD-TGT, PROD-PRD, PROD-CST).
    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::Production, period_end, false).await?;
    let cnt = recs.len() as i128;
    let scorable_recs: Vec<LineProdRow> = recs.iter().filter(|r| r.target_output > 0).cloned().collect();
    let total_actual_all: i64 = recs.iter().map(|r| r.actual_output).sum();
    let unique_days_all: HashSet<&str> = recs.iter().map(|r| r.record_date.as_str()).collect();

    if !cfg.is_valid || scorable_recs.is_empty() {
        return Ok(LineProductionSummary {
            has_data: true,
            working_days_count: unique_days_all.len(),
            records_count: recs.len(),
            total_target_output: 0,
            total_actual_output: total_actual_all,
            target_achievement_score: None,
            manpower_productivity_score: None,
            target_consistency_score: None,
            total_score: None,
            consistent_days: 0,
            consistency_threshold_pct: "95".into(),
            avg_actual_manpower: format_e2(crate::operations::round2_from_e4_local((sum_act_mp * 10_000) / cnt)),
            avg_standard_manpower: format_e2(crate::operations::round2_from_e4_local((sum_std_mp * 10_000) / cnt)),
        });
    }

    let tgt_def = cfg.find("PROD-TGT");
    let prd_def = cfg.find("PROD-PRD");
    let cst_def = cfg.find("PROD-CST");
    let tgt_cap_e4 = tgt_def.map_or(1_000_000, |d| {
        numeric_param_e4(&d.parameters, "cap_max", d.max_score_e2 * 100, 10_000, 2_000_000)
    });
    let prd_cap_e4 = prd_def.map_or(1_000_000, |d| {
        numeric_param_e4(&d.parameters, "cap_max", d.max_score_e2 * 100, 10_000, 2_000_000)
    });
    let cst_thresh_e4 = cst_def.map_or(950_000, |d| {
        numeric_param_e4(&d.parameters, "consistency_threshold_pct", 950_000, 10_000, 1_500_000)
    });
    let calc = compute_line_non_smv_scores(
        &scorable_recs,
        &LineScoreParams {
            tgt_cap_e6: tgt_cap_e4 * 100,
            prd_cap_e6: prd_cap_e4 * 100,
            consistency_threshold_e4: cst_thresh_e4,
            tgt_min_e6: tgt_def.map_or(0, |d| d.min_score_e2 * 10_000),
            prd_min_e6: prd_def.map_or(0, |d| d.min_score_e2 * 10_000),
            cst_min_e6: cst_def.map_or(0, |d| d.min_score_e2 * 10_000),
            max_consistency_e6: cst_def.map_or(100_000_000, |d| d.max_score_e2 * 10_000),
        },
    );
    let w_sum_e4 = ((calc.target_score_e6 * tgt_def.map_or(4500, |d| d.weight_e2)) / 1_000_000)
        + ((calc.productivity_score_e6 * prd_def.map_or(3500, |d| d.weight_e2)) / 1_000_000)
        + ((calc.consistency_score_e6 * cst_def.map_or(2000, |d| d.weight_e2)) / 1_000_000);

    Ok(LineProductionSummary {
        has_data: true,
        working_days_count: calc.working_days_count,
        records_count: recs.len(),
        total_target_output: calc.total_target_output,
        total_actual_output: calc.total_actual_output,
        target_achievement_score: Some(format_e2(round2_from_e6(calc.target_score_e6))),
        manpower_productivity_score: Some(format_e2(round2_from_e6(calc.productivity_score_e6))),
        target_consistency_score: Some(format_e2(round2_from_e6(calc.consistency_score_e6))),
        total_score: Some(format_e2(crate::operations::round2_from_e4_local(
            w_sum_e4.clamp(0, 1_000_000),
        ))),
        consistent_days: calc.consistent_days,
        consistency_threshold_pct: format_param_factor(cst_thresh_e4),
        avg_actual_manpower: format_e2(crate::operations::round2_from_e4_local((sum_act_mp * 10_000) / cnt)),
        avg_standard_manpower: format_e2(crate::operations::round2_from_e4_local((sum_std_mp * 10_000) / cnt)),
    })
}

pub async fn evaluate(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<ModuleEvaluation> {
    let smv_enabled = governance::is_smv_enabled().await?;
    let profile = resolve_profile_for_employee(employee_id, period_end).await?;
    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::Production, period_end, smv_enabled).await?;

    if !cfg.is_valid {
        return Ok(invalid_config_evaluation(
            &cfg,
            "Konfigurasi indikator Production tidak valid.",
            json!({ "records_count": 0 }),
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

    let rows = db::query!(
        "SELECT TO_CHAR(record_date, 'YYYY-MM-DD') AS rec_date, actual_output, rework_qty,
                CAST(smv_applied AS text) AS smv_a,
                CAST(earned_standard_minutes AS text) AS earned_m,
                CAST(adjusted_target_snapshot AS text) AS adj_tgt
         FROM production_records
         WHERE employee_id = {employee_id}
           AND record_date >= CAST({start_str} AS date)
           AND record_date <= CAST({end_str} AS date)
         ORDER BY record_date ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        return Ok(pending_evaluation(
            cfg,
            "Catatan produksi (production_records) periode ini belum tersedia.",
            json!({ "records_count": 0 }),
        ));
    }

    struct ProdItem {
        actual_output: i32,
        rework_qty: i32,
        smv_e4: i128,
        earned_e4: i128,
        adj_tgt_e2: i128,
    }

    let mut by_date: BTreeMap<String, Vec<ProdItem>> = BTreeMap::new();
    let mut rec_count = 0usize;
    for r in rows {
        let d: String = r.try_get("rec_date")?;
        let item = ProdItem {
            actual_output: r.try_get("actual_output")?,
            rework_qty: r.try_get("rework_qty")?,
            smv_e4: parse_e4(&r.try_get::<String>("smv_a")?),
            earned_e4: parse_e4(&r.try_get::<String>("earned_m")?),
            adj_tgt_e2: parse_e2(&r.try_get::<String>("adj_tgt")?),
        };
        by_date.entry(d).or_default().push(item);
        rec_count += 1;
    }

    let wh_rows = db::query!(
        "SELECT TO_CHAR(work_date, 'YYYY-MM-DD') AS w_date,
                effective_working_minutes, overtime_minutes
         FROM working_hours
         WHERE employee_id = {employee_id}
           AND work_date >= CAST({start_str} AS date)
           AND work_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;
    let mut wh_map: HashMap<String, i64> = HashMap::new();
    for wr in wh_rows {
        let wd: String = wr.try_get("w_date")?;
        let eff_m: i16 = wr.try_get("effective_working_minutes")?;
        let ot_m: i16 = wr.try_get("overtime_minutes")?;
        wh_map.insert(wd, i64::from(eff_m) + i64::from(ot_m));
    }

    let mut missing_wh_dates = Vec::new();
    let mut actual_work_mins: i64 = 0;
    for d in by_date.keys() {
        let mins = wh_map.get(d).copied().unwrap_or(0);
        if mins <= 0 {
            missing_wh_dates.push(d.clone());
        } else {
            actual_work_mins += mins;
        }
    }

    if !missing_wh_dates.is_empty() {
        let msg = format!(
            "Jam kerja efektif (working_hours) belum tersedia untuk tanggal produksi: {}.",
            missing_wh_dates.join(", ")
        );
        return Ok(pending_evaluation(
            cfg,
            msg,
            json!({
                "records_count": rec_count,
                "missing_working_hour_dates": missing_wh_dates,
            }),
        ));
    }
    actual_work_mins = actual_work_mins.max(1);

    let mut total_output: i64 = 0;
    let mut total_rework: i64 = 0;
    let mut earned_smv_e4: i128 = 0;
    let mut target_smv_e4: i128 = 0;

    for (d, day_items) in &by_date {
        let mut day_raw_tgt_e4: i128 = 0;
        for rec in day_items {
            total_output += i64::from(rec.actual_output);
            total_rework += i64::from(rec.rework_qty);
            earned_smv_e4 += rec.earned_e4;
            day_raw_tgt_e4 += (rec.adj_tgt_e2 * rec.smv_e4) / 100;
        }
        let day_wm_e4 = i128::from(wh_map.get(d).copied().unwrap_or(1).max(1)) * 10_000;
        if day_items.len() > 1 && day_raw_tgt_e4 > day_wm_e4 {
            day_raw_tgt_e4 = day_wm_e4;
        }
        target_smv_e4 += day_raw_tgt_e4;
    }

    let tgt_def = cfg.find("PROD-TGT");
    let prd_def = cfg.find("PROD-PRD");
    let rwk_def = cfg.find("PROD-RWK");

    let tgt_cap_e4 = tgt_def.map_or(1_000_000, |d| {
        numeric_param_e4(&d.parameters, "cap_max", d.max_score_e2 * 100, 10_000, 2_000_000)
    });
    let prd_cap_e4 = prd_def.map_or(1_000_000, |d| {
        numeric_param_e4(&d.parameters, "cap_max", d.max_score_e2 * 100, 10_000, 2_000_000)
    });
    let rwk_factor_e4 = rwk_def.map_or(80_000, |d| {
        numeric_param_e4(&d.parameters, "penalty_multiplier", 80_000, 0, 1_000_000)
    });

    let tgt_raw_e2 = if target_smv_e4 > 0 {
        round2_from_e6((earned_smv_e4 * 100_000_000) / target_smv_e4)
    } else {
        0
    };
    let tgt_score_e6 = (tgt_raw_e2 * 10_000).clamp(tgt_def.map_or(0, |d| d.min_score_e2 * 10_000), tgt_cap_e4 * 100);

    let prd_raw_e2 = round2_from_e6((earned_smv_e4 * 100_000_000) / (i128::from(actual_work_mins) * 10_000));
    let prd_score_e6 = (prd_raw_e2 * 10_000).clamp(prd_def.map_or(0, |d| d.min_score_e2 * 10_000), prd_cap_e4 * 100);

    let (rwk_rate_disp, rwk_score_e6) = if total_output > 0 {
        let raw_rwk_pct_e6 = (i128::from(total_rework) * 100_000_000) / i128::from(total_output);
        let rwk_pen_e6 = (raw_rwk_pct_e6 * rwk_factor_e4) / 10_000;
        (
            format_e2(round2_from_e6(raw_rwk_pct_e6)),
            clamp_e6_by_def(100_000_000 - rwk_pen_e6, rwk_def),
        )
    } else {
        (
            if total_rework > 0 {
                "100.00".into()
            } else {
                "0.00".into()
            },
            rwk_def.map_or(0, |d| d.min_score_e2 * 10_000),
        )
    };

    let earned_disp = format_e2(crate::operations::round2_from_e4_local(earned_smv_e4));
    let target_disp = format_e2(crate::operations::round2_from_e4_local(target_smv_e4));

    let inputs = [
        IndicatorRawInput {
            code: "PROD-TGT",
            raw_e6: tgt_score_e6,
            detail: format!(
                "SMV Aktual {earned_disp} / Target SMV {target_disp} mnt (Cap {}%; Aktual {}%)",
                format_param_factor(tgt_cap_e4),
                format_e2(tgt_raw_e2),
            ),
        },
        IndicatorRawInput {
            code: "PROD-PRD",
            raw_e6: prd_score_e6,
            detail: format!(
                "Earned SMV {earned_disp} mnt / Jam Kerja Aktual {actual_work_mins} mnt (Efisiensi {}%; Downtime tidak memengaruhi skor)",
                format_e2(prd_raw_e2),
            ),
        },
        IndicatorRawInput {
            code: "PROD-RWK",
            raw_e6: rwk_score_e6,
            detail: format!(
                "Rework {total_rework} / {total_output} pcs ({rwk_rate_disp}% · Faktor penalti {}×)",
                format_param_factor(rwk_factor_e4),
            ),
        },
    ];

    Ok(finalize_evaluation(
        cfg,
        &inputs,
        json!({
            "records_count": rec_count,
            "working_days_count": by_date.len(),
            "total_actual_output": total_output,
            "total_rework_qty": total_rework,
            "rework_rate_pct": rwk_rate_disp,
            "earned_standard_minutes": earned_disp,
            "target_standard_minutes": target_disp,
            "actual_working_minutes": actual_work_mins,
            "available_working_minutes": actual_work_mins,
            "downtime_excluded_from_score": true,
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
                "records_count": 0,
            }),
        ));
    }

    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let dept_ids_json = serde_json::to_string(&att.department_ids)?;

    let rows = db::query!(
        "SELECT department_id, TO_CHAR(record_date, 'YYYY-MM-DD') AS rec_date,
                target_output, actual_output,
                standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes
         FROM line_production_records
         WHERE department_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({dept_ids_json} AS jsonb)))
           AND record_date >= CAST({start_str} AS date)
           AND record_date <= CAST({end_str} AS date)
         ORDER BY record_date ASC"
    )
    .select()
    .await?;

    let mut matched = Vec::new();
    let mut waiting_target_count = 0usize;
    for r in rows {
        let did: i64 = r.try_get("department_id")?;
        let d: String = r.try_get("rec_date")?;
        if att.date_to_department.get(&d) == Some(&did) {
            let tgt = i64::from(r.try_get::<i32>("target_output")?);
            if tgt <= 0 {
                waiting_target_count += 1;
                continue;
            }
            matched.push(LineProdRow {
                department_id: did,
                record_date: d,
                target_output: tgt,
                actual_output: i64::from(r.try_get::<i32>("actual_output")?),
                standard_manpower: i64::from(r.try_get::<i16>("standard_manpower")?),
                actual_manpower: i64::from(r.try_get::<i16>("actual_manpower")?),
                standard_working_minutes: i64::from(r.try_get::<i16>("standard_working_minutes")?),
                actual_working_minutes: i64::from(r.try_get::<i16>("actual_working_minutes")?),
            });
        }
    }

    if matched.is_empty() {
        let line_names: Vec<&str> = att.department_names.values().map(String::as_str).collect();
        let reason = if waiting_target_count > 0 {
            format!(
                "Output QC Finishing tersedia untuk line ({}), namun jadwal Target Produksi (Weekly Target) belum diimpor sehingga nilai produksi belum dapat dihitung.",
                line_names.join(", ")
            )
        } else {
            format!(
                "Belum ada catatan output produksi harian line ({}) pada hari hadir karyawan periode ini.",
                line_names.join(", ")
            )
        };
        return Ok(pending_evaluation(
            cfg,
            reason,
            json!({
                "scoring_mode": "line_non_smv",
                "attended_days_count": att.attended_days_count,
                "matched_line_days": 0,
                "records_count": 0,
                "waiting_target_rows": waiting_target_count,
                "lines_covered": line_names,
            }),
        ));
    }

    let tgt_def = cfg.find("PROD-TGT");
    let prd_def = cfg.find("PROD-PRD");
    let cst_def = cfg.find("PROD-CST");

    let tgt_cap_e4 = tgt_def.map_or(1_000_000, |d| {
        numeric_param_e4(&d.parameters, "cap_max", d.max_score_e2 * 100, 10_000, 2_000_000)
    });
    let prd_cap_e4 = prd_def.map_or(1_000_000, |d| {
        numeric_param_e4(&d.parameters, "cap_max", d.max_score_e2 * 100, 10_000, 2_000_000)
    });
    let cst_thresh_e4 = cst_def.map_or(950_000, |d| {
        numeric_param_e4(&d.parameters, "consistency_threshold_pct", 950_000, 10_000, 1_500_000)
    });

    let calc = compute_line_non_smv_scores(
        &matched,
        &LineScoreParams {
            tgt_cap_e6: tgt_cap_e4 * 100,
            prd_cap_e6: prd_cap_e4 * 100,
            consistency_threshold_e4: cst_thresh_e4,
            tgt_min_e6: tgt_def.map_or(0, |d| d.min_score_e2 * 10_000),
            prd_min_e6: prd_def.map_or(0, |d| d.min_score_e2 * 10_000),
            cst_min_e6: cst_def.map_or(0, |d| d.min_score_e2 * 10_000),
            max_consistency_e6: cst_def.map_or(100_000_000, |d| d.max_score_e2 * 10_000),
        },
    );

    let mut by_dept: BTreeMap<i64, Vec<&LineProdRow>> = BTreeMap::new();
    for m in &matched {
        by_dept.entry(m.department_id).or_default().push(m);
    }

    let mut breakdown = Vec::new();
    let mut summary_parts = Vec::new();
    for (did, list) in by_dept {
        let dname = att
            .department_names
            .get(&did)
            .cloned()
            .unwrap_or_else(|| format!("Line #{did}"));
        let uniq: HashSet<&str> = list.iter().map(|x| x.record_date.as_str()).collect();
        let dcnt = uniq.len();
        summary_parts.push(format!("{dname} ({dcnt} hr)"));
        breakdown.push(json!({
            "department_id": did,
            "department_name": dname,
            "matched_days": dcnt,
            "actual_output": list.iter().map(|x| x.actual_output).sum::<i64>(),
            "target_output": list.iter().map(|x| x.target_output).sum::<i64>(),
        }));
    }
    let summary_text = summary_parts.join(" + ");
    let thresh_label = format_param_factor(cst_thresh_e4);

    let inputs = [
        IndicatorRawInput {
            code: "PROD-TGT",
            raw_e6: calc.target_score_e6,
            detail: format!(
                "Output Line {} / Target {} pcs ({}% · Cap {}% · {summary_text})",
                calc.total_actual_output,
                calc.total_target_output,
                format_e2(calc.target_raw_pct_e2),
                format_param_factor(tgt_cap_e4),
            ),
        },
        IndicatorRawInput {
            code: "PROD-PRD",
            raw_e6: calc.productivity_score_e6,
            detail: format!(
                "Rata-rata produktivitas manpower line {}% dari {} hari hadir aktif (Cap {}%)",
                format_e2(calc.productivity_raw_pct_e2),
                calc.working_days_count,
                format_param_factor(prd_cap_e4),
            ),
        },
        IndicatorRawInput {
            code: "PROD-CST",
            raw_e6: calc.consistency_score_e6,
            detail: format!(
                "{} dari {} hari hadir line mencapai ≥ {thresh_label}% target harian",
                calc.consistent_days, calc.working_days_count,
            ),
        },
    ];

    Ok(finalize_evaluation(
        cfg,
        &inputs,
        json!({
            "scoring_mode": "line_non_smv",
            "records_count": matched.len(),
            "attended_days_count": att.attended_days_count,
            "working_days_count": calc.working_days_count,
            "total_actual_output": calc.total_actual_output,
            "total_target_output": calc.total_target_output,
            "consistent_days": calc.consistent_days,
            "consistency_threshold_pct": thresh_label,
            "line_breakdown": breakdown,
            "downtime_excluded_from_score": true,
        }),
    ))
}
