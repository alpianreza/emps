use std::collections::HashMap;

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, format_e4, parse_e4};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{resolve_for_module, resolve_profile_for_employee};
use crate::operations::{
    IndicatorRawInput, ModuleEvaluation, clamp_e6_by_def, finalize_evaluation, invalid_config_evaluation,
    pending_evaluation, store_evidence_file,
};

pub fn skill_level_score_e2(level: i16) -> Option<i128> {
    match level {
        0 => Some(0),
        1 => Some(2500),
        2 => Some(5000),
        3 => Some(7500),
        4 => Some(10_000),
        _ => None,
    }
}

pub struct SkillCategoryPayload {
    pub id: Option<i64>,
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub code: String,
    pub name: String,
    pub skill_type: String,
    pub description: Option<String>,
    pub is_active: bool,
    pub notes: Option<String>,
}

pub async fn save_skill_category(
    payload: SkillCategoryPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    if !matches!(
        payload.skill_type.as_str(),
        "operation" | "machine" | "quality" | "technical" | "administrative"
    ) {
        invalid!(skill_type => "Tipe kompetensi IE tidak valid.");
    }

    let code = payload.code.trim().to_ascii_uppercase();
    let name = payload.name.trim().to_string();
    let stype = payload.skill_type.clone();
    let desc = payload.description.filter(|s| !s.trim().is_empty());
    let reason = payload
        .notes
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "Pengelolaan master kategori skill IE".to_string());

    let dept = payload.department_id;
    let sec = payload.section_id;
    let act = payload.is_active;

    let (cat_id, is_new, old_snap) = if let Some(id) = payload.id {
        let existing = db::query!(
            "SELECT code, name, department_id, section_id, skill_type, is_active
             FROM skill_categories WHERE id = {id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
        let old_v = json!({
            "code": existing.try_get::<String>("code")?,
            "name": existing.try_get::<String>("name")?,
            "department_id": existing.try_get::<Option<i64>>("department_id")?,
            "section_id": existing.try_get::<Option<i64>>("section_id")?,
            "skill_type": existing.try_get::<String>("skill_type")?,
            "is_active": existing.try_get::<bool>("is_active")?,
        });

        db::query!(
            "UPDATE skill_categories
             SET department_id = {dept}, section_id = {sec}, code = {code}, name = {name},
                 skill_type = {stype}, description = {desc}, is_active = {act}, updated_at = NOW()
             WHERE id = {id}"
        )
        .update()
        .await?;

        (id, false, Some(old_v))
    } else {
        let id: i64 = db::query!(
            "INSERT INTO skill_categories
                (department_id, section_id, code, name, skill_type, description, is_active, created_at, updated_at)
             VALUES
                ({dept}, {sec}, {code}, {name}, {stype}, {desc}, {act}, NOW(), NOW())
             RETURNING id"
        )
        .scalar()
        .await?
        .expect("skill_category id");
        (id, true, None)
    };

    let new_v = json!({
        "code": payload.code.trim().to_ascii_uppercase(),
        "name": payload.name.trim(),
        "department_id": payload.department_id,
        "section_id": payload.section_id,
        "skill_type": payload.skill_type,
        "is_active": payload.is_active,
    });
    audit::record(
        Some(actor_id),
        if is_new {
            "ie_skill_category_created"
        } else {
            "ie_skill_category_updated"
        },
        r"App\Modules\Ie\Models\SkillCategory",
        Some(cat_id),
        old_snap.as_ref(),
        Some(&new_v),
        Some(&reason),
        None,
        request,
    )
    .await?;

    Ok(cat_id)
}

pub struct PublishSmvStandardPayload {
    pub operation_id: i64,
    pub style_code: String,
    pub smv_minutes: String,
    pub effective_date: NaiveDate,
    pub sync_to_operation: bool,
    pub notes: Option<String>,
}

pub async fn publish_smv_standard(
    payload: PublishSmvStandardPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<(i64, i32)> {
    let smv_e4 = parse_e4(&payload.smv_minutes);
    if smv_e4 <= 0 {
        invalid!(smv_minutes => "Nilai SMV standar harus lebih besar dari nol.");
    }
    let smv_str = format_e4(smv_e4);
    let style_code = payload.style_code.trim().to_ascii_uppercase();
    let eff_str = payload.effective_date.format("%Y-%m-%d").to_string();
    let op_id = payload.operation_id;
    let notes_opt = payload.notes.clone().filter(|s| !s.trim().is_empty());

    let (smv_id, ver) = db::transaction(async move |tx| {
        let max_ver: i32 = db::query!(
            tx,
            "SELECT COALESCE(MAX(version), 0) FROM smv_standards
             WHERE operation_id = {op_id} AND style_code = {style_code}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        let next_ver = max_ver + 1;

        db::query!(
            tx,
            "UPDATE smv_standards SET is_current = false, updated_at = NOW()
             WHERE operation_id = {op_id} AND style_code = {style_code} AND is_current = true"
        )
        .update()
        .await?;

        let smv_str_clone = smv_str.clone();
        let row = db::query!(
            tx,
            "INSERT INTO smv_standards
                (operation_id, style_code, smv_minutes, effective_date, version, is_current, approved_by, notes, created_at, updated_at)
             VALUES
                ({op_id}, {style_code}, CAST({smv_str_clone} AS numeric(10,4)), CAST({eff_str} AS date),
                 {next_ver}, true, {actor_id}, {notes_opt}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("smv_standard id");
        let id: i64 = row.try_get("id")?;

        if payload.sync_to_operation {
            db::query!(
                tx,
                "UPDATE production_operations SET standard_smv = CAST({smv_str} AS numeric(10,4)), updated_at = NOW()
                 WHERE id = {op_id}"
            )
            .update()
            .await?;
        }

        Ok((id, next_ver))
    })
    .await?;

    let new_v = json!({
        "operation_id": payload.operation_id,
        "style_code": payload.style_code.trim().to_ascii_uppercase(),
        "smv_minutes": format_e4(smv_e4),
        "effective_date": payload.effective_date.format("%Y-%m-%d").to_string(),
        "version": ver,
    });
    audit::record(
        Some(actor_id),
        "ie_smv_standard_published",
        r"App\Modules\Ie\Models\SmvStandard",
        Some(smv_id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or("Publikasi standar SMV baru"),
        ),
        None,
        request,
    )
    .await?;

    Ok((smv_id, ver))
}

pub struct RecordSkillAssessmentPayload {
    pub employee_id: i64,
    pub skill_category_id: i64,
    pub assessment_date: NaiveDate,
    pub new_level: i16,
    pub evidence_notes: Option<String>,
    pub verification_notes: Option<String>,
    pub notes: Option<String>,
    pub auto_verify: bool,
    pub evidence: Option<(Vec<u8>, String)>,
}

pub async fn record_skill_assessment(
    payload: RecordSkillAssessmentPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let ev_notes = payload.evidence_notes.unwrap_or_default().trim().to_string();
    if ev_notes.is_empty() && payload.evidence.is_none() {
        invalid!(evidence_notes => "Bukti hasil uji skill (catatan observasi time-study atau berkas bukti) wajib dilampirkan.");
    }

    let Some(new_score_e2) = skill_level_score_e2(payload.new_level) else {
        invalid!(new_level => "Level skill harus L0 hingga L4 (0..4).");
    };
    governance::assert_date_not_locked(payload.assessment_date, "assessment_date").await?;

    let eid = payload.employee_id;
    let emp_code: Option<String> = db::query!("SELECT employee_code FROM employees WHERE id = {eid} LIMIT 1")
        .scalar()
        .await?;
    let Some(emp_code) = emp_code else {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    };

    let date_str = payload.assessment_date.format("%Y-%m-%d").to_string();
    let cat_id = payload.skill_category_id;
    let new_lvl = payload.new_level;

    let dup: i64 = db::query!(
        "SELECT COUNT(*) FROM skill_assessments
         WHERE employee_id = {eid}
           AND skill_category_id = {cat_id}
           AND assessment_date = CAST({date_str} AS date)
           AND new_level = {new_lvl}
           AND verification_status IN ('pending', 'verified')"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if dup > 0 {
        invalid!(assessment_date => "Asesmen skill duplikat untuk karyawan, kompetensi, tanggal, dan level yang sama sudah tercatat.");
    }

    let (ev_path, ev_orig) = match payload.evidence {
        Some((bytes, orig)) => {
            let folder = format!("ie-evidence/{emp_code}");
            (Some(store_evidence_file(&folder, &orig, bytes).await?), Some(orig))
        }
        None => (None, None),
    };

    let auto_verify = payload.auto_verify;
    let status_str = if auto_verify { "verified" } else { "pending" };
    let new_score_str = format_e2(new_score_e2);
    let ev_notes_opt = (!ev_notes.is_empty()).then_some(ev_notes.clone());
    let ver_notes_opt = if auto_verify {
        Some(
            payload
                .verification_notes
                .filter(|s| !s.trim().is_empty())
                .unwrap_or_else(|| "Terverifikasi langsung oleh asesor berwenang IE.".to_string()),
        )
    } else {
        None
    };
    let notes_opt = payload.notes.filter(|s| !s.trim().is_empty());

    let (asm_id, prev_lvl) = db::transaction(async move |tx| {
        let existing_lvl: Option<i16> = db::query!(
            tx,
            "SELECT current_level FROM employee_skills
             WHERE employee_id = {eid} AND skill_category_id = {cat_id}
             LIMIT 1"
        )
        .scalar()
        .await?;
        let prev_lvl = existing_lvl.unwrap_or(0);
        let prev_score_str = format_e2(skill_level_score_e2(prev_lvl).unwrap_or(0));

        let id: i64 = if auto_verify {
            db::query!(
                tx,
                "INSERT INTO skill_assessments
                    (employee_id, skill_category_id, assessor_id, assessment_date, previous_level, new_level,
                     previous_score, new_score, evidence_path, evidence_original_name, evidence_notes,
                     verification_status, verified_by, verified_at, verification_notes, notes, created_at, updated_at)
                 VALUES
                    ({eid}, {cat_id}, {actor_id}, CAST({date_str} AS date), {prev_lvl}, {new_lvl},
                     CAST({prev_score_str} AS numeric(6,2)), CAST({new_score_str} AS numeric(6,2)),
                     {ev_path}, {ev_orig}, {ev_notes_opt}, {status_str}, {actor_id}, NOW(), {ver_notes_opt}, {notes_opt}, NOW(), NOW())
                 RETURNING id"
            )
            .scalar()
            .await?
            .expect("skill_assessment id")
        } else {
            db::query!(
                tx,
                "INSERT INTO skill_assessments
                    (employee_id, skill_category_id, assessor_id, assessment_date, previous_level, new_level,
                     previous_score, new_score, evidence_path, evidence_original_name, evidence_notes,
                     verification_status, notes, created_at, updated_at)
                 VALUES
                    ({eid}, {cat_id}, {actor_id}, CAST({date_str} AS date), {prev_lvl}, {new_lvl},
                     CAST({prev_score_str} AS numeric(6,2)), CAST({new_score_str} AS numeric(6,2)),
                     {ev_path}, {ev_orig}, {ev_notes_opt}, {status_str}, {notes_opt}, NOW(), NOW())
                 RETURNING id"
            )
            .scalar()
            .await?
            .expect("skill_assessment id")
        };

        if auto_verify {
            let cur_score_str = format_e2(new_score_e2);
            upsert_employee_skill_tx(
                tx,
                SkillUpsert {
                    employee_id: eid,
                    skill_category_id: cat_id,
                    current_level: new_lvl,
                    current_score_str: &cur_score_str,
                    last_assessment_id: id,
                    last_assessed_at: payload.assessment_date,
                    verified_by: actor_id,
                },
            )
            .await?;
        }

        Ok((id, prev_lvl))
    })
    .await?;

    let new_v = json!({
        "employee_id": eid,
        "skill_category_id": cat_id,
        "assessment_date": payload.assessment_date.format("%Y-%m-%d").to_string(),
        "previous_level": format!("L{prev_lvl}"),
        "new_level": format!("L{new_lvl}"),
        "verification_status": if auto_verify { "verified" } else { "pending" },
    });
    audit::record(
        Some(actor_id),
        "ie_skill_assessment_recorded",
        r"App\Modules\Ie\Models\SkillAssessment",
        Some(asm_id),
        None,
        Some(&new_v),
        Some(if ev_notes.is_empty() {
            "Pencatatan asesmen kompetensi skill IE"
        } else {
            &ev_notes
        }),
        None,
        request,
    )
    .await?;

    Ok(asm_id)
}

pub async fn verify_skill_assessment(
    assessment_id: i64,
    decision: &str,
    notes: &str,
    verifier_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if !matches!(decision, "verified" | "rejected") {
        invalid!(verification_status => "Keputusan verifikasi harus Terverifikasi atau Ditolak.");
    }

    let row = db::query!(
        "SELECT employee_id, skill_category_id, TO_CHAR(assessment_date, 'YYYY-MM-DD') AS asm_date_str,
                new_level, verification_status
         FROM skill_assessments WHERE id = {assessment_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let cur_status: String = row.try_get("verification_status")?;
    if cur_status != "pending" {
        invalid!(verification_status => "Asesmen skill ini sudah diputuskan sebelumnya dan tidak dapat diubah ulang.");
    }

    let asm_date_str: String = row.try_get("asm_date_str")?;
    let asm_date =
        NaiveDate::parse_from_str(&asm_date_str, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());
    governance::assert_date_not_locked(asm_date, "verification_status").await?;

    let eid: i64 = row.try_get("employee_id")?;
    let cat_id: i64 = row.try_get("skill_category_id")?;
    let new_lvl: i16 = row.try_get("new_level")?;
    let dec_str = decision.to_string();
    let clean_notes = notes.trim().to_string();

    db::transaction(async move |tx| {
        db::query!(
            tx,
            "UPDATE skill_assessments
             SET verification_status = {dec_str}, verified_by = {verifier_id},
                 verified_at = NOW(), verification_notes = {clean_notes}, updated_at = NOW()
             WHERE id = {assessment_id}"
        )
        .update()
        .await?;

        if dec_str == "verified" {
            let score_str = format_e2(skill_level_score_e2(new_lvl).unwrap_or(0));
            upsert_employee_skill_tx(
                tx,
                SkillUpsert {
                    employee_id: eid,
                    skill_category_id: cat_id,
                    current_level: new_lvl,
                    current_score_str: &score_str,
                    last_assessment_id: assessment_id,
                    last_assessed_at: asm_date,
                    verified_by: verifier_id,
                },
            )
            .await?;
        }

        Ok(())
    })
    .await?;

    let old_v = json!({ "verification_status": cur_status });
    let new_v = json!({
        "verification_status": decision,
        "verified_by": verifier_id,
        "new_level": format!("L{new_lvl}"),
    });
    audit::record(
        Some(verifier_id),
        if decision == "verified" {
            "ie_skill_assessment_verified"
        } else {
            "ie_skill_assessment_rejected"
        },
        r"App\Modules\Ie\Models\SkillAssessment",
        Some(assessment_id),
        Some(&old_v),
        Some(&new_v),
        Some(notes.trim()),
        None,
        request,
    )
    .await?;

    Ok(())
}

struct SkillUpsert<'a> {
    employee_id: i64,
    skill_category_id: i64,
    current_level: i16,
    current_score_str: &'a str,
    last_assessment_id: i64,
    last_assessed_at: NaiveDate,
    verified_by: i64,
}

async fn upsert_employee_skill_tx(
    tx: &mut laravel::db::AnyTransaction<'_>,
    skill: SkillUpsert<'_>,
) -> laravel::Result<()> {
    let employee_id = skill.employee_id;
    let skill_category_id = skill.skill_category_id;
    let current_level = skill.current_level;
    let last_assessment_id = skill.last_assessment_id;
    let verified_by = skill.verified_by;
    let d_str = skill.last_assessed_at.format("%Y-%m-%d").to_string();
    let sc_str = skill.current_score_str.to_string();
    db::query!(
        tx,
        "INSERT INTO employee_skills
            (employee_id, skill_category_id, current_level, current_score, last_assessment_id, last_assessed_at, verified_by, created_at, updated_at)
         VALUES
            ({employee_id}, {skill_category_id}, {current_level}, CAST({sc_str} AS numeric(6,2)),
             {last_assessment_id}, CAST({d_str} AS date), {verified_by}, NOW(), NOW())
         ON CONFLICT (employee_id, skill_category_id) DO UPDATE SET
            current_level = EXCLUDED.current_level,
            current_score = EXCLUDED.current_score,
            last_assessment_id = EXCLUDED.last_assessment_id,
            last_assessed_at = EXCLUDED.last_assessed_at,
            verified_by = EXCLUDED.verified_by,
            updated_at = NOW()"
    )
    .insert()
    .await?;
    Ok(())
}

pub struct RecordEfficiencyPayload {
    pub employee_id: i64,
    pub period_date: NaiveDate,
    pub earned_minutes: String,
    pub available_minutes: String,
    pub source_reference: Option<String>,
    pub notes: Option<String>,
}

pub async fn record_efficiency(
    payload: RecordEfficiencyPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let employee_id = payload.employee_id;
    let period_date = payload.period_date;
    let earned_e4 = parse_e4(&payload.earned_minutes);
    let avail_e4 = parse_e4(&payload.available_minutes);
    if avail_e4 <= 0 {
        invalid!(available_minutes => "Menit kerja tersedia (available_minutes) harus lebih besar dari nol.");
    }
    if earned_e4 < 0 {
        invalid!(earned_minutes => "Earned minutes tidak boleh bernilai negatif.");
    }
    governance::assert_date_not_locked(period_date, "period_date").await?;

    let date_str = period_date.format("%Y-%m-%d").to_string();
    let src_ref = payload
        .source_reference
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .unwrap_or("ie_time_study")
        .to_string();

    let locked: Option<bool> = db::query!(
        "SELECT is_locked FROM efficiency_records
         WHERE employee_id = {employee_id}
           AND period_date = CAST({date_str} AS date)
           AND source_reference = {src_ref}
         LIMIT 1"
    )
    .scalar()
    .await?;
    if locked == Some(true) {
        invalid!(period_date => "Catatan efisiensi periode terkunci tidak dapat diubah; ajukan Correction Request.");
    }

    let eff_e4 = (earned_e4 * 1_000_000) / avail_e4;
    let earned_str = format_e4(earned_e4);
    let avail_str = format_e4(avail_e4);
    let eff_str = format_e4(eff_e4);
    let notes_opt = payload
        .notes
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    let rec_id: i64 = db::query!(
        "INSERT INTO efficiency_records
            (employee_id, period_date, earned_minutes, available_minutes, efficiency_pct,
             source_reference, recorded_by, is_locked, notes, created_at, updated_at)
         VALUES
            ({employee_id}, CAST({date_str} AS date), CAST({earned_str} AS numeric(12,4)),
             CAST({avail_str} AS numeric(12,4)), CAST({eff_str} AS numeric(8,4)),
             {src_ref}, {actor_id}, false, {notes_opt}, NOW(), NOW())
         ON CONFLICT (employee_id, period_date, source_reference) DO UPDATE SET
            earned_minutes = EXCLUDED.earned_minutes,
            available_minutes = EXCLUDED.available_minutes,
            efficiency_pct = EXCLUDED.efficiency_pct,
            recorded_by = EXCLUDED.recorded_by,
            notes = EXCLUDED.notes,
            updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("efficiency id");

    let new_v = json!({
        "employee_id": employee_id,
        "period_date": date_str,
        "earned_minutes": earned_str,
        "available_minutes": avail_str,
        "efficiency_pct": eff_str,
        "source_reference": src_ref,
    });
    audit::record(
        Some(actor_id),
        "ie_efficiency_recorded",
        r"App\Modules\Ie\Models\EfficiencyRecord",
        Some(rec_id),
        None,
        Some(&new_v),
        Some(
            payload
                .notes
                .as_deref()
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .unwrap_or("Pencatatan efisiensi SMV oleh Industrial Engineering"),
        ),
        None,
        request,
    )
    .await?;

    Ok(rec_id)
}

pub async fn sync_efficiency_from_production(
    period_start: NaiveDate,
    period_end: NaiveDate,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<usize> {
    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    let emp_rows = db::query!(
        "SELECT DISTINCT pr.employee_id
         FROM production_records pr
         INNER JOIN employees e ON e.id = pr.employee_id
         WHERE pr.record_date >= CAST({start_str} AS date)
           AND pr.record_date <= CAST({end_str} AS date)
           AND e.employment_status IN ('active', 'probation')"
    )
    .select()
    .await?;

    let mut synced = 0usize;
    for er in emp_rows {
        let emp_id: i64 = er.try_get("employee_id")?;
        let pr_rows = db::query!(
            "SELECT TO_CHAR(record_date, 'YYYY-MM-DD') AS rec_date,
                    CAST(earned_standard_minutes AS text) AS earned
             FROM production_records
             WHERE employee_id = {emp_id}
               AND record_date >= CAST({start_str} AS date)
               AND record_date <= CAST({end_str} AS date)"
        )
        .select()
        .await?;
        if pr_rows.is_empty() {
            continue;
        }

        let mut earned_sum_e4: i128 = 0;
        let mut unique_dates: Vec<String> = Vec::new();
        for pr in pr_rows {
            let d: String = pr.try_get("rec_date")?;
            let e_str: String = pr.try_get("earned")?;
            earned_sum_e4 += parse_e4(&e_str);
            if !unique_dates.contains(&d) {
                unique_dates.push(d);
            }
        }

        let wh_rows = db::query!(
            "SELECT TO_CHAR(work_date, 'YYYY-MM-DD') AS w_date,
                    effective_working_minutes, overtime_minutes
             FROM working_hours
             WHERE employee_id = {emp_id}
               AND work_date >= CAST({start_str} AS date)
               AND work_date <= CAST({end_str} AS date)"
        )
        .select()
        .await?;
        let mut wh_map = HashMap::new();
        for wr in wh_rows {
            let wd: String = wr.try_get("w_date")?;
            let eff_m: i16 = wr.try_get("effective_working_minutes")?;
            let ot_m: i16 = wr.try_get("overtime_minutes")?;
            wh_map.insert(wd, i64::from(eff_m) + i64::from(ot_m));
        }

        let mut total_avail_min: i64 = 0;
        for d in &unique_dates {
            total_avail_min += wh_map.get(d).copied().unwrap_or(480);
        }
        let avail_str = total_avail_min.max(1).to_string();
        let earned_str = format_e4(earned_sum_e4);
        let note = format!(
            "Sinkronisasi operasional SMV Produksi periode {start_str} s/d {end_str} (jam kerja aktual tanpa pengurangan downtime)."
        );

        record_efficiency(
            RecordEfficiencyPayload {
                employee_id: emp_id,
                period_date: period_end,
                earned_minutes: earned_str,
                available_minutes: avail_str,
                source_reference: Some("production_smv_sync".to_string()),
                notes: Some(note),
            },
            actor_id,
            request,
        )
        .await?;
        synced += 1;
    }

    Ok(synced)
}

pub async fn evaluate(
    employee_id: i64,
    _period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<ModuleEvaluation> {
    let smv_enabled = governance::is_smv_enabled().await?;
    let profile = resolve_profile_for_employee(employee_id, period_end).await?;
    let cfg = resolve_for_module(profile.as_ref(), AssessmentSource::Ie, period_end, smv_enabled).await?;

    if !cfg.is_valid {
        return Ok(invalid_config_evaluation(
            &cfg,
            "Konfigurasi indikator IE tidak valid.",
            json!({ "assessed_skills_count": 0 }),
        ));
    }

    let end_str = period_end.format("%Y-%m-%d").to_string();
    let verified_rows = db::query!(
        "SELECT sa.skill_category_id, CAST(sa.new_score AS text) AS new_score, sc.skill_type
         FROM skill_assessments sa
         INNER JOIN skill_categories sc ON sc.id = sa.skill_category_id
         WHERE sa.employee_id = {employee_id}
           AND sa.verification_status = 'verified'
           AND sa.assessment_date <= CAST({end_str} AS date)
         ORDER BY sa.assessment_date ASC, sa.id ASC"
    )
    .select()
    .await?;

    let pending_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM skill_assessments
         WHERE employee_id = {employee_id}
           AND verification_status = 'pending'
           AND assessment_date <= CAST({end_str} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    if verified_rows.is_empty() {
        return Ok(pending_evaluation(
            &cfg,
            "Belum ada asesmen kompetensi Skill Matrix terverifikasi hingga akhir periode.",
            json!({
                "assessed_skills_count": 0,
                "pending_verifications_count": pending_cnt,
            }),
        ));
    }

    let mut latest_by_cat: HashMap<i64, (i128, String)> = HashMap::new();
    for r in verified_rows {
        let cat_id: i64 = r.try_get("skill_category_id")?;
        let sc_str: String = r.try_get("new_score")?;
        let stype: String = r.try_get("skill_type")?;
        latest_by_cat.insert(cat_id, (parse_e4(&sc_str), stype));
    }

    let total_skills = latest_by_cat.len() as i128;
    let mut sum_all_e4: i128 = 0;
    let mut machine_scores: Vec<i128> = Vec::new();
    let mut operation_scores: Vec<i128> = Vec::new();
    let mut fallback_tech_scores: Vec<i128> = Vec::new();

    for (sc_e4, stype) in latest_by_cat.values() {
        sum_all_e4 += *sc_e4;
        match stype.as_str() {
            "machine" => machine_scores.push(*sc_e4),
            "operation" => operation_scores.push(*sc_e4),
            _ => fallback_tech_scores.push(*sc_e4),
        }
    }

    let skill_matrix_raw_e6 = clamp_e6_by_def((sum_all_e4 / total_skills) * 100, cfg.find("IE-SKL"));

    let (mch_raw_e6, mch_detail) = if !machine_scores.is_empty() {
        let avg_e4: i128 = machine_scores.iter().sum::<i128>() / (machine_scores.len() as i128);
        let raw_e6 = clamp_e6_by_def(avg_e4 * 100, cfg.find("IE-MCH"));
        let disp = format_e2(crate::operations::round2_from_e4_local(raw_e6 / 100));
        (
            raw_e6,
            format!(
                "Rata-rata {} kompetensi mesin terverifikasi ({disp}%)",
                machine_scores.len()
            ),
        )
    } else if !fallback_tech_scores.is_empty() {
        let avg_e4: i128 = fallback_tech_scores.iter().sum::<i128>() / (fallback_tech_scores.len() as i128);
        let raw_e6 = clamp_e6_by_def(avg_e4 * 100, cfg.find("IE-MCH"));
        let disp = format_e2(crate::operations::round2_from_e4_local(raw_e6 / 100));
        (
            raw_e6,
            format!(
                "Rata-rata {} kompetensi teknis/alat terverifikasi ({disp}%)",
                fallback_tech_scores.len()
            ),
        )
    } else {
        (
            skill_matrix_raw_e6,
            "Menggunakan rata-rata Standar Kompetensi (belum ada kategori mesin khusus)".to_string(),
        )
    };

    let (opr_raw_e6, opr_detail) = if !operation_scores.is_empty() {
        let avg_e4: i128 = operation_scores.iter().sum::<i128>() / (operation_scores.len() as i128);
        let raw_e6 = clamp_e6_by_def(avg_e4 * 100, cfg.find("IE-OPR"));
        let disp = format_e2(crate::operations::round2_from_e4_local(raw_e6 / 100));
        (
            raw_e6,
            format!(
                "Rata-rata {} kompetensi operasi pekerjaan terverifikasi ({disp}%)",
                operation_scores.len()
            ),
        )
    } else {
        (
            skill_matrix_raw_e6,
            "Menggunakan rata-rata Standar Kompetensi (belum ada kategori operasi khusus)".to_string(),
        )
    };

    let inputs = [
        IndicatorRawInput {
            code: "IE-SKL",
            raw_e6: skill_matrix_raw_e6,
            detail: format!("Rata-rata {total_skills} kompetensi terverifikasi berkala (skala baku L0=0..L4=100)"),
        },
        IndicatorRawInput {
            code: "IE-MCH",
            raw_e6: mch_raw_e6,
            detail: mch_detail,
        },
        IndicatorRawInput {
            code: "IE-OPR",
            raw_e6: opr_raw_e6,
            detail: opr_detail,
        },
    ];

    Ok(finalize_evaluation(
        &cfg,
        &inputs,
        json!({
            "assessed_skills_count": total_skills,
            "machine_skills_count": machine_scores.len(),
            "operation_skills_count": operation_scores.len(),
            "pending_verifications_count": pending_cnt,
            "improvement_delta_excluded_from_score": true,
        }),
    ))
}
