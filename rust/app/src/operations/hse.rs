use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, parse_e4, try_parse_e2};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{resolve_for_module, resolve_profile_for_employee};
use crate::operations::{
    IndicatorRawInput, ModuleEvaluation, clamp_e6_by_def, finalize_evaluation, invalid_config_evaluation, pct_i128_e2,
    pending_evaluation, store_evidence_file,
};

pub const STANDARD_CHECKLIST: [(&str, &str); 6] = [
    (
        "ppe_worn",
        "Penggunaan APD wajib sesuai stasiun kerja (masker, alas kaki, pelindung)",
    ),
    (
        "machine_guard",
        "Pelindung jarum / sabuk / mesin terpasang dan berfungsi",
    ),
    ("safety_sop", "Prosedur keselamatan kerja (Safety SOP) dipatuhi"),
    (
        "cable_electrical",
        "Kabel listrik, pedal, & saklar aman tanpa kerusakan",
    ),
    ("ergonomic_posture", "Posisi kerja & pencahayaan ergonomis aman"),
    ("emergency_access", "Akses jalur evakuasi & APAR tidak terhalang"),
];

pub fn validate_checklist_completeness(checklist: &Value) -> Vec<String> {
    let Some(obj) = checklist.as_object() else {
        return vec!["Seluruh 6 item checklist HSE wajib diisi secara eksplisit (tidak boleh kosong).".to_string()];
    };
    if obj.is_empty() {
        return vec!["Seluruh 6 item checklist HSE wajib diisi secara eksplisit (tidak boleh kosong).".to_string()];
    }

    let mut errors = Vec::new();
    for k in obj.keys() {
        if !STANDARD_CHECKLIST.iter().any(|(std_k, _)| std_k == k) {
            errors.push(format!("Item checklist HSE tidak dikenal: '{k}'."));
        }
    }
    for &(std_k, _) in &STANDARD_CHECKLIST {
        match obj.get(std_k) {
            None => errors.push(format!("Item checklist HSE '{std_k}' belum dinilai.")),
            Some(v) if !v.is_boolean() => errors.push(format!(
                "Item checklist HSE '{std_k}' harus bernilai boolean (true/false), bukan null/kosong."
            )),
            Some(_) => {}
        }
    }
    errors
}

pub fn default_penalty_for_severity(severity: &str) -> &'static str {
    match severity {
        "major" => "25.00",
        "critical" => "50.00",
        _ => "10.00",
    }
}

pub struct RecordSafetyInspectionPayload {
    pub inspection_date: NaiveDate,
    pub work_location_id: Option<i64>,
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub employee_id: Option<i64>,
    pub attribution_scope: String,
    pub ppe_compliant_explicit: Option<bool>,
    pub safety_sop_compliant_explicit: Option<bool>,
    pub hazard_reported_count: i32,
    pub checklist: Value,
    pub findings: Option<String>,
    pub corrective_action: Option<String>,
    pub status: Option<String>,
    pub evidence: Option<(Vec<u8>, String)>,
}

pub async fn record_inspection(
    payload: RecordSafetyInspectionPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.inspection_date, "inspection_date").await?;

    let scope = payload.attribution_scope.trim();
    if !matches!(scope, "individual" | "area_only") {
        invalid!(attribution_scope => "Scope atribusi HSE harus individual atau area_only.");
    }

    let mut emp_code = String::from("area");
    let mut resolved_loc = payload.work_location_id;
    let mut resolved_dept = payload.department_id;
    let mut resolved_sec = payload.section_id;
    let date_str = payload.inspection_date.format("%Y-%m-%d").to_string();

    if scope == "individual" {
        let Some(eid) = payload.employee_id else {
            invalid!(employee_id => "Karyawan wajib dipilih untuk inspeksi dengan atribusi individu.");
        };
        let emp = db::query!(
            "SELECT employee_code, work_location_id, department_id, section_id FROM employees WHERE id = {eid} LIMIT 1"
        )
        .select_one()
        .await?;
        let Some(erow) = emp else {
            invalid!(employee_id => "Karyawan tidak ditemukan.");
        };
        emp_code = erow.try_get("employee_code")?;
        let emp_loc: i64 = erow.try_get("work_location_id")?;
        let emp_dept: i64 = erow.try_get("department_id")?;
        let emp_sec: Option<i64> = erow.try_get("section_id")?;

        if resolved_dept.is_some_and(|d| d != emp_dept) {
            invalid!(department_id => "Departemen inspeksi tidak sesuai dengan departemen karyawan.");
        }
        if resolved_sec.is_some() && emp_sec.is_some() && resolved_sec != emp_sec {
            invalid!(section_id => "Section inspeksi tidak sesuai dengan section karyawan.");
        }

        let dup: i64 = db::query!(
            "SELECT COUNT(*) FROM safety_inspections
             WHERE employee_id = {eid}
               AND attribution_scope = 'individual'
               AND inspection_date = CAST({date_str} AS date)"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if dup > 0 {
            invalid!(inspection_date => "Inspeksi HSE individu untuk karyawan ini pada tanggal yang sama sudah tercatat (duplikasi ditolak).");
        }

        resolved_loc.get_or_insert(emp_loc);
        resolved_dept.get_or_insert(emp_dept);
        if resolved_sec.is_none() {
            resolved_sec = emp_sec;
        }
    } else if payload.employee_id.is_some() {
        invalid!(employee_id => "Audit HSE dengan atribusi area_only tidak boleh mengikat employee_id individu.");
    }

    if !(0..=i32::from(i16::MAX)).contains(&payload.hazard_reported_count) {
        invalid!(hazard_reported_count => "Jumlah laporan bahaya harus berada di antara 0 hingga 32767.");
    }

    let checklist_errs = validate_checklist_completeness(&payload.checklist);
    if !checklist_errs.is_empty() {
        invalid!(checklist => checklist_errs.join(" "));
    }

    let obj = payload.checklist.as_object().expect("validated object");
    let ppe_worn = obj.get("ppe_worn").and_then(|v| v.as_bool()).unwrap_or(false);
    let safety_sop = obj.get("safety_sop").and_then(|v| v.as_bool()).unwrap_or(false);

    if payload.ppe_compliant_explicit.is_some_and(|v| v != ppe_worn) {
        invalid!(ppe_compliant => "Nilai kepatuhan APD (ppe_compliant) tidak konsisten dengan checklist ppe_worn.");
    }
    if payload.safety_sop_compliant_explicit.is_some_and(|v| v != safety_sop) {
        invalid!(safety_sop_compliant => "Nilai kepatuhan Safety SOP (safety_sop_compliant) tidak konsisten dengan checklist safety_sop.");
    }

    let mut passed: i128 = 0;
    let mut norm_map = serde_json::Map::new();
    for &(k, _) in &STANDARD_CHECKLIST {
        let v = obj.get(k).and_then(|val| val.as_bool()).unwrap_or(false);
        if v {
            passed += 1;
        }
        norm_map.insert(k.to_string(), Value::Bool(v));
    }
    let normalized_checklist = Value::Object(norm_map);
    let compliance_e2 = pct_i128_e2(passed, STANDARD_CHECKLIST.len() as i128);
    let compliance_str = format_e2(compliance_e2);

    let loc_id = match resolved_loc {
        Some(id) => id,
        None => invalid!(work_location_id => "Lokasi kerja wajib dipilih."),
    };
    let dept_id = match resolved_dept {
        Some(id) => id,
        None => invalid!(department_id => "Departemen wajib dipilih."),
    };

    let status = match payload.status.as_deref() {
        Some(s @ ("open" | "in_progress" | "closed")) => s.to_string(),
        _ => {
            if payload.findings.as_deref().is_some_and(|s| !s.trim().is_empty()) {
                "open".to_string()
            } else {
                "closed".to_string()
            }
        }
    };

    let (ev_path, ev_orig) = match payload.evidence {
        Some((bytes, orig)) => {
            let folder = format!("hse-evidence/{emp_code}");
            (Some(store_evidence_file(&folder, &orig, bytes).await?), Some(orig))
        }
        None => (None, None),
    };

    let checklist_json_str = normalized_checklist.to_string();
    let findings_opt = payload.findings.filter(|s| !s.trim().is_empty());
    let ca_opt = payload.corrective_action.filter(|s| !s.trim().is_empty());
    let emp_opt = if scope == "individual" {
        payload.employee_id
    } else {
        None
    };
    let hazard_cnt = payload.hazard_reported_count as i16;
    let scope_str = scope.to_string();

    let insp_id: i64 = db::query!(
        "INSERT INTO safety_inspections
            (inspector_id, inspection_date, work_location_id, department_id, section_id, employee_id,
             attribution_scope, ppe_compliant, safety_sop_compliant, hazard_reported_count,
             checklist_results, compliance_score, evidence_path, evidence_original_name,
             findings, corrective_action, status, is_locked, created_at, updated_at)
         VALUES
            ({actor_id}, CAST({date_str} AS date), {loc_id}, {dept_id}, {resolved_sec}, {emp_opt},
             {scope_str}, {ppe_worn}, {safety_sop}, {hazard_cnt},
             CAST({checklist_json_str} AS json), CAST({compliance_str} AS numeric(6,2)),
             {ev_path}, {ev_orig}, {findings_opt}, {ca_opt}, {status}, false, NOW(), NOW())
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("safety_inspection id");

    let new_v = json!({
        "attribution_scope": scope,
        "employee_id": emp_opt,
        "inspection_date": date_str,
        "ppe_compliant": ppe_worn,
        "safety_sop_compliant": safety_sop,
        "compliance_score": compliance_str,
    });
    audit::record(
        Some(actor_id),
        "hse_inspection_recorded",
        r"App\Modules\Hse\Models\SafetyInspection",
        Some(insp_id),
        None,
        Some(&new_v),
        Some("Pencatatan inspeksi keselamatan kerja (HSE)"),
        None,
        request,
    )
    .await?;

    Ok(insp_id)
}

pub struct RecordViolationPayload {
    pub employee_id: i64,
    pub violation_date: NaiveDate,
    pub violation_type: String,
    pub severity: String,
    pub penalty_points: Option<String>,
    pub description: String,
    pub corrective_action: Option<String>,
    pub verification_notes: Option<String>,
    pub auto_verify: bool,
    pub evidence: Option<(Vec<u8>, String)>,
}

pub async fn record_violation(
    payload: RecordViolationPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.violation_date, "violation_date").await?;

    if !matches!(
        payload.violation_type.as_str(),
        "ppe" | "safety_sop" | "unsafe_act" | "hazard_unreported"
    ) {
        invalid!(violation_type => "Jenis pelanggaran K3 tidak valid.");
    }
    if !matches!(payload.severity.as_str(), "minor" | "major" | "critical") {
        invalid!(severity => "Tingkat keparahan pelanggaran harus minor, major, atau critical.");
    }

    let eid = payload.employee_id;
    let emp_code: Option<String> = db::query!("SELECT employee_code FROM employees WHERE id = {eid} LIMIT 1")
        .scalar()
        .await?;
    let Some(emp_code) = emp_code else {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    };

    let penalty_str = match payload.penalty_points.as_deref().filter(|s| !s.trim().is_empty()) {
        Some(raw) => {
            let Some(e2) = try_parse_e2(raw) else {
                invalid!(penalty_points => "Poin penalti pelanggaran K3 harus berupa angka desimal valid.");
            };
            if !(0..=10_000).contains(&e2) {
                invalid!(penalty_points => "Poin penalti pelanggaran K3 harus berada di antara 0 hingga 100.");
            }
            format_e2(e2)
        }
        None => default_penalty_for_severity(&payload.severity).to_string(),
    };

    let (ev_path, ev_orig) = match payload.evidence {
        Some((bytes, orig)) => {
            let folder = format!("hse-violations/{emp_code}");
            (Some(store_evidence_file(&folder, &orig, bytes).await?), Some(orig))
        }
        None => (None, None),
    };

    let date_str = payload.violation_date.format("%Y-%m-%d").to_string();
    let status = if payload.auto_verify { "verified" } else { "reported" };
    let ver_by = if payload.auto_verify { Some(actor_id) } else { None };
    let ver_notes = if payload.auto_verify {
        Some(
            payload
                .verification_notes
                .unwrap_or_else(|| "Diverifikasi langsung oleh Petugas HSE.".to_string()),
        )
    } else {
        None
    };

    let desc = payload.description.trim().to_string();
    let vio_type = payload.violation_type.clone();
    let sev = payload.severity.clone();
    let eid = payload.employee_id;
    let ca_opt = payload.corrective_action.filter(|s| !s.trim().is_empty());

    let vid: i64 = if payload.auto_verify {
        db::query!(
            "INSERT INTO safety_violations
                (employee_id, violation_date, violation_type, severity, penalty_points, description,
                 corrective_action, evidence_path, evidence_original_name, reported_by, verified_by,
                 verified_at, status, verification_notes, is_locked, created_at, updated_at)
             VALUES
                ({eid}, CAST({date_str} AS date), {vio_type}, {sev}, CAST({penalty_str} AS numeric(6,2)),
                 {desc}, {ca_opt}, {ev_path}, {ev_orig}, {actor_id}, {ver_by}, NOW(), {status}, {ver_notes}, false, NOW(), NOW())
             RETURNING id"
        )
        .scalar()
        .await?
        .expect("violation id")
    } else {
        db::query!(
            "INSERT INTO safety_violations
                (employee_id, violation_date, violation_type, severity, penalty_points, description,
                 corrective_action, evidence_path, evidence_original_name, reported_by,
                 status, is_locked, created_at, updated_at)
             VALUES
                ({eid}, CAST({date_str} AS date), {vio_type}, {sev}, CAST({penalty_str} AS numeric(6,2)),
                 {desc}, {ca_opt}, {ev_path}, {ev_orig}, {actor_id}, {status}, false, NOW(), NOW())
             RETURNING id"
        )
        .scalar()
        .await?
        .expect("violation id")
    };

    let new_v = json!({
        "employee_id": eid,
        "violation_date": date_str,
        "violation_type": payload.violation_type,
        "severity": payload.severity,
        "penalty_points": penalty_str,
        "status": status,
    });
    audit::record(
        Some(actor_id),
        "hse_violation_recorded",
        r"App\Modules\Hse\Models\SafetyViolation",
        Some(vid),
        None,
        Some(&new_v),
        Some(&desc),
        None,
        request,
    )
    .await?;

    Ok(vid)
}

pub async fn review_violation(
    violation_id: i64,
    new_status: &str,
    notes: &str,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if !matches!(new_status, "verified" | "dismissed") {
        invalid!(status => "Status keputusan harus Terverifikasi atau Dibatalkan.");
    }

    let row = db::query!(
        "SELECT TO_CHAR(violation_date, 'YYYY-MM-DD') AS vd_str, status, is_locked
         FROM safety_violations WHERE id = {violation_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let is_locked: bool = row.try_get("is_locked")?;
    if is_locked {
        invalid!(status => "Pelanggaran K3 pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.");
    }
    let vd_str: String = row.try_get("vd_str")?;
    let vdate = NaiveDate::parse_from_str(&vd_str, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());
    governance::assert_date_not_locked(vdate, "status").await?;

    let old_status: String = row.try_get("status")?;
    let clean_notes = notes.trim().to_string();

    db::query!(
        "UPDATE safety_violations
         SET status = {new_status}, verified_by = {actor_id}, verified_at = NOW(),
             verification_notes = {clean_notes}, updated_at = NOW()
         WHERE id = {violation_id}"
    )
    .update()
    .await?;

    let old_v = json!({ "status": old_status });
    let new_v = json!({ "status": new_status, "verification_notes": clean_notes });
    let action = if new_status == "verified" {
        "hse_violation_verified"
    } else {
        "hse_violation_dismissed"
    };
    audit::record(
        Some(actor_id),
        action,
        r"App\Modules\Hse\Models\SafetyViolation",
        Some(violation_id),
        Some(&old_v),
        Some(&new_v),
        Some(&clean_notes),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub async fn evaluate(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<ModuleEvaluation> {
    let smv_enabled = governance::is_smv_enabled().await?;
    let profile = resolve_profile_for_employee(employee_id, period_end).await?;
    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::Hse, period_end, smv_enabled).await?;

    if !cfg.is_valid {
        return Ok(invalid_config_evaluation(
            &cfg,
            "Konfigurasi indikator HSE tidak valid.",
            json!({ "individual_inspections_count": 0 }),
        ));
    }

    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    let rows = db::query!(
        "SELECT ppe_compliant, safety_sop_compliant, checklist_results
         FROM safety_inspections
         WHERE employee_id = {employee_id}
           AND attribution_scope = 'individual'
           AND inspection_date >= CAST({start_str} AS date)
           AND inspection_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut incomplete = 0usize;
    let mut valid_rows: Vec<(bool, bool, Value)> = Vec::new();
    for r in rows {
        let chk: Value = r.try_get("checklist_results")?;
        if !validate_checklist_completeness(&chk).is_empty() {
            incomplete += 1;
            continue;
        }
        let ppe: bool = r.try_get("ppe_compliant")?;
        let sop: bool = r.try_get("safety_sop_compliant")?;
        valid_rows.push((ppe, sop, chk));
    }

    if valid_rows.is_empty() {
        let reason = if incomplete > 0 {
            format!(
                "Terdapat {incomplete} inspeksi HSE individu dengan checklist tidak lengkap (<6 item boolean valid)."
            )
        } else {
            "Catatan inspeksi HSE individu (safety_inspections) pada periode ini belum tersedia.".to_string()
        };
        return Ok(pending_evaluation(
            &cfg,
            reason,
            json!({
                "individual_inspections_count": 0,
                "incomplete_inspections_excluded": incomplete,
            }),
        ));
    }

    let insp_cnt = valid_rows.len() as i128;
    let mut ppe_cnt: i128 = 0;
    let mut sop_cnt: i128 = 0;
    let mut checklist_sum_e4: i128 = 0;

    for (ppe_flag, sop_flag, chk) in &valid_rows {
        let obj = chk.as_object().expect("validated");
        if *ppe_flag && obj.get("ppe_worn").and_then(|v| v.as_bool()) == Some(true) {
            ppe_cnt += 1;
        }
        if *sop_flag && obj.get("safety_sop").and_then(|v| v.as_bool()) == Some(true) {
            sop_cnt += 1;
        }

        let mut passed: i128 = 0;
        for &(std_k, _) in &STANDARD_CHECKLIST {
            if obj.get(std_k).and_then(|v| v.as_bool()) == Some(true) {
                passed += 1;
            }
        }
        let insp_chk_e4 = (passed * 1_000_000) / (STANDARD_CHECKLIST.len() as i128);
        checklist_sum_e4 += insp_chk_e4;
    }

    let chk_raw_e4 = checklist_sum_e4 / insp_cnt;
    let chk_avg_str = format_e2(crate::operations::round2_from_e4_local(chk_raw_e4));

    let v_rows = db::query!(
        "SELECT CAST(penalty_points AS text) AS pts
         FROM safety_violations
         WHERE employee_id = {employee_id}
           AND status = 'verified'
           AND violation_date >= CAST({start_str} AS date)
           AND violation_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let vio_cnt = v_rows.len();
    let mut total_penalty_e4: i128 = 0;
    for vr in v_rows {
        let pts: String = vr.try_get("pts")?;
        total_penalty_e4 += parse_e4(&pts);
    }

    let ppe_raw_e6 = clamp_e6_by_def(pct_i128_e2(ppe_cnt, insp_cnt) * 10_000, cfg.find("HSE-PPE"));
    let sop_raw_e6 = clamp_e6_by_def(pct_i128_e2(sop_cnt, insp_cnt) * 10_000, cfg.find("HSE-SOP"));
    let chk_raw_e6 = clamp_e6_by_def(chk_raw_e4 * 100, cfg.find("HSE-CHK"));
    let vio_raw_e6 = clamp_e6_by_def((1_000_000 - total_penalty_e4) * 100, cfg.find("HSE-VIO"));

    let total_penalty_str = format_e2(crate::operations::round2_from_e4_local(total_penalty_e4));
    let vio_detail = if vio_cnt == 0 {
        "Nihil pelanggaran K3 terverifikasi pada periode berjalan".to_string()
    } else {
        format!("{vio_cnt} pelanggaran K3 terverifikasi (Total penalti -{total_penalty_str})")
    };

    let inputs = [
        IndicatorRawInput {
            code: "HSE-PPE",
            raw_e6: ppe_raw_e6,
            detail: format!("{ppe_cnt} / {insp_cnt} inspeksi individu patuh APD lengkap"),
        },
        IndicatorRawInput {
            code: "HSE-SOP",
            raw_e6: sop_raw_e6,
            detail: format!("{sop_cnt} / {insp_cnt} inspeksi individu patuh SOP Keselamatan"),
        },
        IndicatorRawInput {
            code: "HSE-CHK",
            raw_e6: chk_raw_e6,
            detail: format!(
                "Rata-rata kepatuhan 6 item checklist keselamatan kerja ({chk_avg_str}%) dari {insp_cnt} inspeksi"
            ),
        },
        IndicatorRawInput {
            code: "HSE-VIO",
            raw_e6: vio_raw_e6,
            detail: vio_detail,
        },
    ];

    Ok(finalize_evaluation(
        &cfg,
        &inputs,
        json!({
            "individual_inspections_count": insp_cnt,
            "incomplete_inspections_excluded": incomplete,
            "ppe_compliant_count": ppe_cnt,
            "sop_compliant_count": sop_cnt,
            "checklist_compliance_avg": chk_avg_str,
            "verified_violations_count": vio_cnt,
            "total_violation_penalty": total_penalty_str,
            "hazard_reporting_excluded_from_score": true,
        }),
    ))
}
