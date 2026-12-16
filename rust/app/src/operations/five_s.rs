use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, parse_e4};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{resolve_for_module, resolve_profile_for_employee};
use crate::operations::{
    IndicatorRawInput, ModuleEvaluation, clamp_e6_by_def, finalize_evaluation, invalid_config_evaluation, pct_i128_e2,
    pending_evaluation, store_evidence_file,
};

pub struct PillarDef {
    pub key: &'static str,
    pub label: &'static str,
    pub indicator_code: &'static str,
    pub column: &'static str,
    pub items: [(&'static str, &'static str); 4],
}

pub const PILLARS: [PillarDef; 5] = [
    PillarDef {
        key: "seiri",
        label: "Ringkas (Seiri)",
        indicator_code: "5R-RINGKAS",
        column: "seiri_score",
        items: [
            (
                "no_unused_items",
                "Tidak ada barang/kain/alat tidak terpakai di meja kerja",
            ),
            (
                "reject_bin_clear",
                "Kain sisa / reject dipisahkan pada wadah khusus berlabel",
            ),
            (
                "tools_essential_only",
                "Hanya peralatan operasi aktif yang berada di area kerja",
            ),
            ("aisle_clear", "Jalur lintasan kerja bebas dari tumpukan material"),
        ],
    },
    PillarDef {
        key: "seiton",
        label: "Rapi (Seiton)",
        indicator_code: "5R-RAPI",
        column: "seiton_score",
        items: [
            (
                "tools_labeled",
                "Gunting, meteran, & jarum tersimpan di tempat bertanda",
            ),
            ("wip_aligned", "Bundle WIP tertata rapi di dalam garis batas (marking)"),
            (
                "doc_in_holder",
                "Techpack & kartu bundle diletakkan pada holder standar",
            ),
            ("chair_cable_neat", "Kabel mesin, pedal, & kursi tersusun rapi dan aman"),
        ],
    },
    PillarDef {
        key: "seiso",
        label: "Resik (Seiso)",
        indicator_code: "5R-RESIK",
        column: "seiso_score",
        items: [
            ("machine_clean", "Kepala mesin & meja bebas debu benang dan ceceran oli"),
            ("floor_clean", "Lantai area stasiun bersih dari potongan benang/kain"),
            ("needle_tray_clean", "Wadah jarum patah & tempat sampah tidak meluap"),
            (
                "cleaning_tools_ready",
                "Peralatan kebersihan stasiun bersih & siap pakai",
            ),
        ],
    },
    PillarDef {
        key: "seiketsu",
        label: "Rawat (Seiketsu)",
        indicator_code: "5R-RAWAT",
        column: "seiketsu_score",
        items: [
            (
                "visual_std_followed",
                "Standar visual 5R & batas warna area dipatuhi konsisten",
            ),
            (
                "checklist_updated",
                "Checklist kebersihan harian stasiun terisi lengkap",
            ),
            (
                "lighting_ergonomic",
                "Pencahayaan & penataan stasiun sesuai standar perawatan",
            ),
            (
                "prev_finding_sustained",
                "Tidak ada pengulangan temuan 5R dari audit sebelumnya",
            ),
        ],
    },
    PillarDef {
        key: "shitsuke",
        label: "Rajin (Shitsuke)",
        indicator_code: "5R-RAJIN",
        column: "shitsuke_score",
        items: [
            (
                "daily_habit",
                "Kebiasaan membersihkan stasiun 5 menit sebelum pulang dijalankan",
            ),
            (
                "uniform_badge",
                "Seragam, ID card, & atribut kerja sesuai ketentuan perusahaan",
            ),
            (
                "audit_cooperation",
                "Responsif & proaktif menindaklanjuti masukan auditor 5R",
            ),
            (
                "discipline_rules",
                "Tidak makan/minum/meletakkan barang pribadi di meja produksi",
            ),
        ],
    },
];

pub fn validate_checklist_completeness(checklist: &Value) -> Vec<String> {
    let Some(root) = checklist.as_object() else {
        return vec!["Seluruh 20 item checklist 5S (5 pilar) wajib diisi secara eksplisit.".into()];
    };
    if root.is_empty() {
        return vec!["Seluruh 20 item checklist 5S (5 pilar) wajib diisi secara eksplisit.".into()];
    }

    let mut errors = Vec::new();
    for pkey in root.keys() {
        if !PILLARS.iter().any(|p| p.key == pkey) {
            errors.push(format!("Pilar checklist 5S tidak dikenal: '{pkey}'."));
        }
    }

    for pillar in &PILLARS {
        let Some(pobj) = root.get(pillar.key).and_then(|v| v.as_object()) else {
            errors.push(format!("Pilar {} belum diisi.", pillar.label));
            continue;
        };
        for item_key in pobj.keys() {
            if !pillar.items.iter().any(|(ik, _)| ik == item_key) {
                errors.push(format!(
                    "Item checklist tidak dikenal pada pilar {}: '{item_key}'.",
                    pillar.key
                ));
            }
        }
        for &(expected_key, _) in &pillar.items {
            match pobj.get(expected_key) {
                None => errors.push(format!(
                    "Item checklist '{}.{}' belum dinilai.",
                    pillar.key, expected_key
                )),
                Some(v) if !v.is_boolean() => errors.push(format!(
                    "Item checklist '{}.{}' harus bernilai boolean (true/false), bukan null.",
                    pillar.key, expected_key
                )),
                Some(_) => {}
            }
        }
    }
    errors
}

pub struct AuditFindingInput {
    pub pillar: String,
    pub finding_description: String,
    pub corrective_action: Option<String>,
    pub due_date: Option<NaiveDate>,
}

pub struct RecordFiveSAuditPayload {
    pub audit_date: NaiveDate,
    pub work_location_id: Option<i64>,
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub employee_id: Option<i64>,
    pub attribution_scope: String,
    pub checklist: Value,
    pub findings: Vec<AuditFindingInput>,
    pub findings_summary: Option<String>,
    pub corrective_action: Option<String>,
    pub evidence: Option<(Vec<u8>, String)>,
}

pub async fn record_audit(
    payload: RecordFiveSAuditPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    governance::assert_date_not_locked(payload.audit_date, "audit_date").await?;

    let scope = payload.attribution_scope.trim();
    if !matches!(scope, "individual" | "area_only") {
        invalid!(attribution_scope => "Scope atribusi 5R harus individual atau area_only.");
    }

    let mut emp_code = String::from("area");
    let mut resolved_loc = payload.work_location_id;
    let mut resolved_dept = payload.department_id;
    let mut resolved_sec = payload.section_id;
    let date_str = payload.audit_date.format("%Y-%m-%d").to_string();

    if scope == "individual" {
        let Some(eid) = payload.employee_id else {
            invalid!(employee_id => "Karyawan wajib dipilih untuk audit 5R dengan atribusi individu.");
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
            invalid!(department_id => "Departemen audit 5R tidak sesuai dengan departemen karyawan.");
        }
        if resolved_sec.is_some() && emp_sec.is_some() && resolved_sec != emp_sec {
            invalid!(section_id => "Section audit 5R tidak sesuai dengan section karyawan.");
        }

        let dup: i64 = db::query!(
            "SELECT COUNT(*) FROM five_s_audits
             WHERE employee_id = {eid}
               AND attribution_scope = 'individual'
               AND audit_date = CAST({date_str} AS date)"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if dup > 0 {
            invalid!(audit_date => "Audit 5R individu untuk karyawan ini pada tanggal yang sama sudah tercatat (duplikasi ditolak).");
        }

        resolved_loc.get_or_insert(emp_loc);
        resolved_dept.get_or_insert(emp_dept);
        if resolved_sec.is_none() {
            resolved_sec = emp_sec;
        }
    } else if payload.employee_id.is_some() {
        invalid!(employee_id => "Audit 5R dengan atribusi area_only tidak boleh mengikat employee_id individu.");
    }

    let errs = validate_checklist_completeness(&payload.checklist);
    if !errs.is_empty() {
        invalid!(checklist => errs.join(" "));
    }

    let root = payload.checklist.as_object().expect("validated");
    let mut norm_root = serde_json::Map::new();
    let mut pillar_e2: [i128; 5] = [0; 5];
    let mut pillar_sum_e2: i128 = 0;

    for (idx, pillar) in PILLARS.iter().enumerate() {
        let pobj = root.get(pillar.key).and_then(|v| v.as_object()).expect("validated");
        let mut norm_pillar = serde_json::Map::new();
        let mut passed: i128 = 0;
        for &(ik, _) in &pillar.items {
            let v = pobj.get(ik).and_then(|b| b.as_bool()).unwrap_or(false);
            if v {
                passed += 1;
            }
            norm_pillar.insert(ik.to_string(), Value::Bool(v));
        }
        norm_root.insert(pillar.key.to_string(), Value::Object(norm_pillar));
        let score_e2 = pct_i128_e2(passed, pillar.items.len() as i128);
        pillar_e2[idx] = score_e2;
        pillar_sum_e2 += score_e2;
    }

    let total_e2 = crate::operations::round2_from_e4_local((pillar_sum_e2 * 100) / 5);
    let total_str = format_e2(total_e2);
    let s_seiri = format_e2(pillar_e2[0]);
    let s_seiton = format_e2(pillar_e2[1]);
    let s_seiso = format_e2(pillar_e2[2]);
    let s_seiketsu = format_e2(pillar_e2[3]);
    let s_shitsuke = format_e2(pillar_e2[4]);

    let loc_id = match resolved_loc {
        Some(id) => id,
        None => invalid!(work_location_id => "Lokasi kerja wajib dipilih."),
    };
    let dept_id = match resolved_dept {
        Some(id) => id,
        None => invalid!(department_id => "Departemen wajib dipilih."),
    };

    for f in &payload.findings {
        if !f.finding_description.trim().is_empty() && !PILLARS.iter().any(|p| p.key == f.pillar.trim()) {
            invalid!(findings => "Pilar temuan 5R tidak valid.");
        }
    }

    let (ev_path, ev_orig) = match payload.evidence {
        Some((bytes, orig)) => {
            let folder = format!("five-s-evidence/{emp_code}");
            (Some(store_evidence_file(&folder, &orig, bytes).await?), Some(orig))
        }
        None => (None, None),
    };

    let has_findings = payload
        .findings
        .iter()
        .any(|f| !f.finding_description.trim().is_empty());
    let audit_status = if has_findings { "open" } else { "closed" };
    let emp_opt = if scope == "individual" {
        payload.employee_id
    } else {
        None
    };
    let chk_str = Value::Object(norm_root).to_string();
    let f_sum = payload.findings_summary.filter(|s| !s.trim().is_empty());
    let ca_opt = payload.corrective_action.filter(|s| !s.trim().is_empty());
    let scope_str = scope.to_string();

    let findings_data: Vec<(String, String, String, Option<String>)> = payload
        .findings
        .into_iter()
        .filter(|f| !f.finding_description.trim().is_empty())
        .map(|f| {
            (
                f.pillar.trim().to_string(),
                f.finding_description.trim().to_string(),
                f.corrective_action
                    .filter(|s| !s.trim().is_empty())
                    .unwrap_or_else(|| "Tindak lanjut perbaikan 5S sesuai standar.".to_string()),
                f.due_date.map(|d| d.format("%Y-%m-%d").to_string()),
            )
        })
        .collect();
    let findings_count = findings_data.len();

    let audit_id = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "INSERT INTO five_s_audits
                (auditor_id, audit_date, work_location_id, department_id, section_id, employee_id,
                 attribution_scope, seiri_score, seiton_score, seiso_score, seiketsu_score, shitsuke_score,
                 total_score, checklist_json, evidence_path, evidence_original_name,
                 findings_summary, corrective_action, status, is_locked, created_at, updated_at)
             VALUES
                ({actor_id}, CAST({date_str} AS date), {loc_id}, {dept_id}, {resolved_sec}, {emp_opt},
                 {scope_str}, CAST({s_seiri} AS numeric(6,2)), CAST({s_seiton} AS numeric(6,2)),
                 CAST({s_seiso} AS numeric(6,2)), CAST({s_seiketsu} AS numeric(6,2)),
                 CAST({s_shitsuke} AS numeric(6,2)), CAST({total_str} AS numeric(6,2)),
                 CAST({chk_str} AS json), {ev_path}, {ev_orig}, {f_sum}, {ca_opt},
                 {audit_status}, false, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("five_s_audit id");
        let aid: i64 = row.try_get("id")?;

        for (pillar, desc, corr, due_opt) in findings_data {
            db::query!(
                tx,
                "INSERT INTO audit_findings
                    (five_s_audit_id, employee_id, pillar, finding_description, corrective_action,
                     due_date, status, created_at, updated_at)
                 VALUES
                    ({aid}, {emp_opt}, {pillar}, {desc}, {corr},
                     CAST({due_opt} AS date), 'open', NOW(), NOW())"
            )
            .insert()
            .await?;
        }

        Ok(aid)
    })
    .await?;

    let new_v = json!({
        "attribution_scope": scope,
        "employee_id": emp_opt,
        "total_score": format_e2(total_e2),
        "findings_count": findings_count,
    });
    audit::record(
        Some(actor_id),
        "five_s_audit_recorded",
        r"App\Modules\FiveS\Models\FiveSAudit",
        Some(audit_id),
        None,
        Some(&new_v),
        Some("Pencatatan hasil audit 5R berbasis checklist objektif"),
        None,
        request,
    )
    .await?;

    Ok(audit_id)
}

pub async fn update_finding_status(
    finding_id: i64,
    new_status: &str,
    notes: &str,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if !matches!(new_status, "open" | "in_progress" | "closed" | "dismissed") {
        invalid!(status => "Status temuan 5R tidak valid.");
    }

    let row = db::query!(
        "SELECT f.five_s_audit_id, f.status, f.corrective_action, TO_CHAR(a.audit_date, 'YYYY-MM-DD') AS ad_str, a.is_locked
         FROM audit_findings f
         INNER JOIN five_s_audits a ON a.id = f.five_s_audit_id
         WHERE f.id = {finding_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let audit_id: i64 = row.try_get("five_s_audit_id")?;
    let is_locked: bool = row.try_get("is_locked")?;
    if is_locked {
        invalid!(status => "Temuan audit 5S pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.");
    }
    let audit_date_str: String = row.try_get("ad_str")?;
    let audit_date =
        NaiveDate::parse_from_str(&audit_date_str, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());
    governance::assert_date_not_locked(audit_date, "status").await?;

    let old_status: String = row.try_get("status")?;
    let existing_ca: String = row.try_get("corrective_action")?;
    let ca_final = if notes.trim().is_empty() {
        existing_ca
    } else {
        notes.trim().to_string()
    };
    let is_closing = matches!(new_status, "closed" | "dismissed");
    let closed_by = if is_closing { Some(actor_id) } else { None };
    let new_status_tx = new_status.to_string();
    let ca_tx = ca_final.clone();

    db::transaction(async move |tx| {
        if is_closing {
            db::query!(
                tx,
                "UPDATE audit_findings
                 SET status = {new_status_tx}, closed_at = NOW(), closed_by = {closed_by},
                     corrective_action = {ca_tx}, updated_at = NOW()
                 WHERE id = {finding_id}"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE audit_findings
                 SET status = {new_status_tx}, closed_at = NULL, closed_by = NULL,
                     corrective_action = {ca_tx}, updated_at = NOW()
                 WHERE id = {finding_id}"
            )
            .update()
            .await?;
        }

        // Keep parent five_s_audits.status synchronized with remaining open/in_progress findings
        let open_remaining: i64 = db::query!(
            tx,
            "SELECT COUNT(*) FROM audit_findings
             WHERE five_s_audit_id = {audit_id} AND status IN ('open', 'in_progress')"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        let parent_status = if open_remaining == 0 { "closed" } else { "open" };
        db::query!(
            tx,
            "UPDATE five_s_audits SET status = {parent_status}, updated_at = NOW() WHERE id = {audit_id}"
        )
        .update()
        .await?;
        Ok(())
    })
    .await?;

    let old_v = json!({ "status": old_status });
    let new_v = json!({ "status": new_status, "corrective_action": ca_final });
    audit::record(
        Some(actor_id),
        "five_s_finding_updated",
        r"App\Modules\FiveS\Models\AuditFinding",
        Some(finding_id),
        Some(&old_v),
        Some(&new_v),
        Some(&ca_final),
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
    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::FiveS, period_end, smv_enabled).await?;

    if !cfg.is_valid {
        return Ok(invalid_config_evaluation(
            &cfg,
            "Konfigurasi indikator 5R tidak valid.",
            json!({ "individual_audits_count": 0 }),
        ));
    }

    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    let rows = db::query!(
        "SELECT id, checklist_json,
                CAST(seiri_score AS text) AS s1,
                CAST(seiton_score AS text) AS s2,
                CAST(seiso_score AS text) AS s3,
                CAST(seiketsu_score AS text) AS s4,
                CAST(shitsuke_score AS text) AS s5
         FROM five_s_audits
         WHERE employee_id = {employee_id}
           AND attribution_scope = 'individual'
           AND audit_date >= CAST({start_str} AS date)
           AND audit_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut incomplete = 0usize;
    let mut valid_sums_e4: [i128; 5] = [0; 5];
    let mut valid_ids: Vec<i64> = Vec::new();

    for r in rows {
        let chk: Value = r.try_get("checklist_json")?;
        if !validate_checklist_completeness(&chk).is_empty() {
            incomplete += 1;
            continue;
        }
        valid_ids.push(r.try_get("id")?);
        let cols = ["s1", "s2", "s3", "s4", "s5"];
        for (i, &c) in cols.iter().enumerate() {
            let val: String = r.try_get(c)?;
            valid_sums_e4[i] += parse_e4(&val);
        }
    }

    if valid_ids.is_empty() {
        let reason = if incomplete > 0 {
            format!(
                "Terdapat {incomplete} audit 5R individu dengan checklist tidak lengkap (<20 item boolean valid); tidak dapat dinilai sebagai audit lengkap."
            )
        } else {
            "Catatan audit 5R individu (five_s_audits) pada periode ini belum tersedia.".to_string()
        };
        return Ok(pending_evaluation(
            &cfg,
            reason,
            json!({
                "individual_audits_count": 0,
                "incomplete_audits_excluded": incomplete,
            }),
        ));
    }

    let audit_cnt = valid_ids.len() as i128;

    let mut open_cnt: i64 = 0;
    let mut closed_cnt: i64 = 0;
    let f_rows = db::query!("SELECT five_s_audit_id, status FROM audit_findings WHERE employee_id = {employee_id}")
        .select()
        .await?;
    for fr in f_rows {
        let aid: i64 = fr.try_get("five_s_audit_id")?;
        if !valid_ids.contains(&aid) {
            continue;
        }
        let st: String = fr.try_get("status")?;
        if matches!(st.as_str(), "open" | "in_progress") {
            open_cnt += 1;
        } else if st == "closed" {
            closed_cnt += 1;
        }
    }

    let mut inputs = Vec::with_capacity(5);
    for (idx, pillar) in PILLARS.iter().enumerate() {
        let avg_e4 = valid_sums_e4[idx] / audit_cnt;
        let raw_e6 = clamp_e6_by_def(avg_e4 * 100, cfg.find(pillar.indicator_code));
        inputs.push(IndicatorRawInput {
            code: pillar.indicator_code,
            raw_e6,
            detail: format!(
                "Rata-rata checklist {} dari {audit_cnt} audit 5R individu tervalidasi",
                pillar.label
            ),
        });
    }

    Ok(finalize_evaluation(
        &cfg,
        &inputs,
        json!({
            "individual_audits_count": audit_cnt,
            "incomplete_audits_excluded": incomplete,
            "open_findings_count": open_cnt,
            "closed_findings_count": closed_cnt,
            "findings_penalty_excluded_from_score": true,
        }),
    ))
}
