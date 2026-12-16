use std::collections::HashMap;

use calamine::Reader;
use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, format_e4, parse_e4, try_parse_e4};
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

pub fn skill_grade_label(level: i16) -> &'static str {
    match level {
        4 => "A",
        3 => "B",
        2 => "C",
        1 => "D",
        _ => "-",
    }
}

async fn generate_skill_code(name: &str, skill_type: &str) -> laravel::Result<String> {
    let prefix = match skill_type {
        "machine" => "SKL-MCH",
        "operation" => "SKL-OPR",
        "quality" => "SKL-QLT",
        "technical" => "SKL-TEC",
        "administrative" => "SKL-ADM",
        _ => "SKL-GEN",
    };
    let mut slug = String::new();
    let mut last_dash = false;
    for ch in name.trim().chars() {
        if ch.is_ascii_alphanumeric() {
            slug.push(ch.to_ascii_uppercase());
            last_dash = false;
        } else if !slug.is_empty() && !last_dash {
            slug.push('-');
            last_dash = true;
        }
        if slug.len() >= 18 {
            break;
        }
    }
    let slug = slug.trim_matches('-');
    let base = if slug.is_empty() {
        format!("{prefix}-ITEM")
    } else {
        format!("{prefix}-{slug}")
    };

    for idx in 0..1000u32 {
        let candidate = if idx == 0 {
            base.clone()
        } else {
            format!("{base}-{idx}")
        };
        let exists: i64 = db::query!("SELECT COUNT(*) FROM skill_categories WHERE code = {candidate}")
            .scalar()
            .await?
            .unwrap_or(0);
        if exists == 0 {
            return Ok(candidate);
        }
    }

    Ok(format!("{prefix}-{}", chrono::Utc::now().timestamp()))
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

    let name = payload.name.trim().to_string();
    if name.is_empty() {
        invalid!(name => "Nama kompetensi skill wajib diisi.");
    }
    let raw_code = payload.code.trim().to_ascii_uppercase();
    let code = if raw_code.is_empty() {
        if let Some(id) = payload.id {
            db::query!("SELECT code FROM skill_categories WHERE id = {id} LIMIT 1")
                .scalar::<String>()
                .await?
                .unwrap_or(generate_skill_code(&name, &payload.skill_type).await?)
        } else {
            generate_skill_code(&name, &payload.skill_type).await?
        }
    } else {
        raw_code
    };
    let stype = payload.skill_type.clone();
    let desc = payload.description.filter(|s| !s.trim().is_empty());
    let reason = payload
        .notes
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| "Pengelolaan master kategori skill IE".to_string());

    let dept = payload.department_id;
    let sec = payload.section_id;
    let act = payload.is_active;
    let code_audit = code.clone();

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
        "code": code_audit,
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

    if !(1..=4).contains(&payload.new_level) {
        invalid!(new_level => "Standar penilaian skill harus A, B, C, atau D.");
    }
    let Some(new_score_e2) = skill_level_score_e2(payload.new_level) else {
        invalid!(new_level => "Standar penilaian skill harus A, B, C, atau D.");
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
        "previous_level": skill_grade_label(prev_lvl),
        "new_level": skill_grade_label(new_lvl),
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
        "new_level": skill_grade_label(new_lvl),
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
            updated_at = NOW()
         WHERE EXCLUDED.last_assessed_at >= employee_skills.last_assessed_at"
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
    let Some(earned_e4) = try_parse_e4(&payload.earned_minutes) else {
        invalid!(earned_minutes => "Earned minutes harus berupa angka desimal valid.");
    };
    let Some(avail_e4) = try_parse_e4(&payload.available_minutes) else {
        invalid!(available_minutes => "Menit kerja tersedia harus berupa angka desimal valid.");
    };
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

    let eff_e4 = ((earned_e4.saturating_mul(1_000_000)) / avail_e4).clamp(0, 99_999_999);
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
    if let Some(weights) =
        crate::kpi::runtime::resolve_profile_module_weights(profile.as_ref(), period_end).await?
        && let Some(&(w_e2, is_req)) = weights.get("ie")
        && w_e2 <= 0
        && !is_req
    {
        return Ok(ModuleEvaluation {
            is_complete: true,
            status: "TIDAK DINILAI (NON-IE)",
            total_score: None,
            missing_reasons: Vec::new(),
            indicators: Vec::new(),
            metrics: json!({ "not_applicable": true, "scoring_mode": "non_ie_profile" }),
            profile_code: profile.as_ref().map(|p| p.code.clone()),
            profile_version: profile.as_ref().map(|p| p.version),
            executed_formulas: std::collections::BTreeMap::new(),
        });
    }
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
           AND sc.is_active = true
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
            detail: format!(
                "Rata-rata {total_skills} kompetensi terverifikasi berkala (skala baku A=100, B=75, C=50, D=25)"
            ),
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

pub async fn delete_skill_assessment(
    assessment_id: i64,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT employee_id, skill_category_id, TO_CHAR(assessment_date, 'YYYY-MM-DD') AS d,
                new_level, verification_status, evidence_path
         FROM skill_assessments WHERE id = {assessment_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "assessment_date").await?;
    }
    let eid: i64 = row.try_get("employee_id")?;
    let cat_id: i64 = row.try_get("skill_category_id")?;
    let new_lvl: i16 = row.try_get("new_level")?;
    let ver_status: String = row.try_get("verification_status")?;
    let ev_path: Option<String> = row.try_get("evidence_path")?;
    let old_v = json!({
        "employee_id": eid,
        "skill_category_id": cat_id,
        "assessment_date": d_str,
        "new_level": skill_grade_label(new_lvl),
        "verification_status": ver_status,
    });

    db::transaction(async move |tx| {
        let _: Option<String> = db::query!(tx, "SELECT set_config('epms.allow_skill_delete', 'on', true)")
            .scalar()
            .await?;

        // Remove pointer in employee_skills first so FK last_assessment_id never blocks delete.
        db::query!(
            tx,
            "DELETE FROM employee_skills WHERE employee_id = {eid} AND skill_category_id = {cat_id}"
        )
        .delete()
        .await?;

        db::query!(tx, "DELETE FROM skill_assessments WHERE id = {assessment_id}")
            .delete()
            .await?;

        // Recompute employee_skills from latest remaining verified assessment, if any.
        let latest = db::query!(
            tx,
            "SELECT id, new_level, CAST(new_score AS text) AS ns,
                    TO_CHAR(assessment_date, 'YYYY-MM-DD') AS d,
                    COALESCE(verified_by, assessor_id) AS vby
             FROM skill_assessments
             WHERE employee_id = {eid}
               AND skill_category_id = {cat_id}
               AND verification_status = 'verified'
             ORDER BY assessment_date DESC, id DESC
             LIMIT 1"
        )
        .select_one()
        .await?;

        if let Some(lr) = latest {
            let lid: i64 = lr.try_get("id")?;
            let llvl: i16 = lr.try_get("new_level")?;
            let lscore: String = lr.try_get("ns")?;
            let ld: String = lr.try_get("d")?;
            let lvby: i64 = lr.try_get("vby")?;
            let ldate =
                NaiveDate::parse_from_str(&ld, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());
            upsert_employee_skill_tx(
                tx,
                SkillUpsert {
                    employee_id: eid,
                    skill_category_id: cat_id,
                    current_level: llvl,
                    current_score_str: &lscore,
                    last_assessment_id: lid,
                    last_assessed_at: ldate,
                    verified_by: lvby,
                },
            )
            .await?;
        }

        Ok(())
    })
    .await?;

    if let Some(ref path) = ev_path {
        let _ = crate::storage_compat::delete_private_file(path).await;
    }

    audit::record(
        Some(actor_id),
        "ie_skill_assessment_deleted",
        r"App\Modules\Ie\Models\SkillAssessment",
        Some(assessment_id),
        Some(&old_v),
        None,
        Some("Penghapusan asesmen skill IE oleh admin/asesor"),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub async fn delete_employee_skill(
    employee_skill_id: i64,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT employee_id, skill_category_id, current_level, TO_CHAR(last_assessed_at, 'YYYY-MM-DD') AS d
         FROM employee_skills WHERE id = {employee_skill_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let eid: i64 = row.try_get("employee_id")?;
    let cat_id: i64 = row.try_get("skill_category_id")?;
    let lvl: i16 = row.try_get("current_level")?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "assessment_date").await?;
    }

    let asm_rows = db::query!(
        "SELECT TO_CHAR(assessment_date, 'YYYY-MM-DD') AS d, evidence_path
         FROM skill_assessments
         WHERE employee_id = {eid} AND skill_category_id = {cat_id}"
    )
    .select()
    .await?;
    let mut ev_paths: Vec<String> = Vec::new();
    for ar in asm_rows {
        let ad: String = ar.try_get("d")?;
        if let Ok(dt) = NaiveDate::parse_from_str(&ad, "%Y-%m-%d") {
            governance::assert_date_not_locked(dt, "assessment_date").await?;
        }
        if let Some(p) = ar.try_get::<Option<String>>("evidence_path")? {
            ev_paths.push(p);
        }
    }

    let old_v = json!({
        "employee_id": eid,
        "skill_category_id": cat_id,
        "current_level": skill_grade_label(lvl),
        "last_assessed_at": d_str,
    });

    db::transaction(async move |tx| {
        let _: Option<String> = db::query!(tx, "SELECT set_config('epms.allow_skill_delete', 'on', true)")
            .scalar()
            .await?;
        db::query!(tx, "DELETE FROM employee_skills WHERE id = {employee_skill_id}")
            .delete()
            .await?;
        db::query!(
            tx,
            "DELETE FROM skill_assessments WHERE employee_id = {eid} AND skill_category_id = {cat_id}"
        )
        .delete()
        .await?;
        Ok(())
    })
    .await?;

    for p in ev_paths {
        let _ = crate::storage_compat::delete_private_file(&p).await;
    }

    audit::record(
        Some(actor_id),
        "ie_employee_skill_deleted",
        r"App\Modules\Ie\Models\EmployeeSkill",
        Some(employee_skill_id),
        Some(&old_v),
        None,
        Some("Penghapusan entri skill matrix karyawan"),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub async fn delete_skill_category(cat_id: i64, actor_id: i64, request: Option<&Request>) -> laravel::Result<bool> {
    let row = db::query!("SELECT code, name, skill_type FROM skill_categories WHERE id = {cat_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let old_v = json!({
        "code": row.try_get::<String>("code")?,
        "name": row.try_get::<String>("name")?,
        "skill_type": row.try_get::<String>("skill_type")?,
    });

    let used_skills: i64 = db::query!("SELECT COUNT(*) FROM employee_skills WHERE skill_category_id = {cat_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    let used_asm: i64 = db::query!("SELECT COUNT(*) FROM skill_assessments WHERE skill_category_id = {cat_id}")
        .scalar()
        .await?
        .unwrap_or(0);

    let hard_deleted = if used_skills == 0 && used_asm == 0 {
        db::query!("DELETE FROM skill_categories WHERE id = {cat_id}")
            .delete()
            .await?;
        true
    } else {
        db::query!("UPDATE skill_categories SET is_active = false, updated_at = NOW() WHERE id = {cat_id}")
            .update()
            .await?;
        false
    };

    audit::record(
        Some(actor_id),
        if hard_deleted {
            "ie_skill_category_deleted"
        } else {
            "ie_skill_category_archived"
        },
        r"App\Modules\Ie\Models\SkillCategory",
        Some(cat_id),
        Some(&old_v),
        None,
        Some(if hard_deleted {
            "Penghapusan master kategori skill IE"
        } else {
            "Nonaktifkan kategori skill IE (sudah memiliki riwayat penilaian)"
        }),
        None,
        request,
    )
    .await?;

    Ok(hard_deleted)
}

pub async fn delete_efficiency(eff_id: i64, actor_id: i64, request: Option<&Request>) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT employee_id, TO_CHAR(period_date, 'YYYY-MM-DD') AS d, CAST(efficiency_pct AS text) AS ep
         FROM efficiency_records WHERE id = {eff_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "period_date").await?;
    }
    let old_v = json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "period_date": d_str,
        "efficiency_pct": row.try_get::<String>("ep")?,
    });
    db::query!("DELETE FROM efficiency_records WHERE id = {eff_id}")
        .delete()
        .await?;
    audit::record(
        Some(actor_id),
        "ie_efficiency_deleted",
        r"App\Modules\Ie\Models\EfficiencyRecord",
        Some(eff_id),
        Some(&old_v),
        None,
        Some("Penghapusan catatan efisiensi SMV"),
        None,
        request,
    )
    .await?;
    Ok(())
}

pub async fn delete_smv_standard(smv_id: i64, actor_id: i64, request: Option<&Request>) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT operation_id, style_code, version, is_current, CAST(smv_minutes AS text) AS smv
         FROM smv_standards WHERE id = {smv_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let op_id: i64 = row.try_get("operation_id")?;
    let style_code: String = row.try_get("style_code")?;
    let was_current: bool = row.try_get("is_current")?;
    let old_v = json!({
        "operation_id": op_id,
        "style_code": style_code,
        "version": row.try_get::<i32>("version")?,
        "smv_minutes": row.try_get::<String>("smv")?,
    });

    db::transaction(async move |tx| {
        db::query!(tx, "DELETE FROM smv_standards WHERE id = {smv_id}")
            .delete()
            .await?;
        if was_current {
            let next_id: Option<i64> = db::query!(
                tx,
                "SELECT id FROM smv_standards
                 WHERE operation_id = {op_id} AND style_code = {style_code}
                 ORDER BY version DESC, id DESC LIMIT 1"
            )
            .scalar()
            .await?;
            if let Some(nid) = next_id {
                db::query!(
                    tx,
                    "UPDATE smv_standards SET is_current = true, updated_at = NOW() WHERE id = {nid}"
                )
                .update()
                .await?;
            }
        }
        Ok(())
    })
    .await?;

    audit::record(
        Some(actor_id),
        "ie_smv_standard_deleted",
        r"App\Modules\Ie\Models\SmvStandard",
        Some(smv_id),
        Some(&old_v),
        None,
        Some("Penghapusan standar SMV IE"),
        None,
        request,
    )
    .await?;
    Ok(())
}

pub struct BatchSkillRating {
    pub skill_category_id: i64,
    pub new_level: i16,
}

pub struct RecordBatchSkillAssessmentPayload {
    pub employee_id: i64,
    pub assessment_date: NaiveDate,
    pub ratings: Vec<BatchSkillRating>,
    pub evidence_notes: Option<String>,
    pub notes: Option<String>,
    pub auto_verify: bool,
    pub evidence: Option<(Vec<u8>, String)>,
}

pub async fn record_skill_assessments_batch(
    payload: RecordBatchSkillAssessmentPayload,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<usize> {
    if payload.ratings.is_empty() {
        invalid!(ratings_json => "Pilih minimal satu kompetensi skill dengan nilai A, B, C, atau D.");
    }
    for r in &payload.ratings {
        if !(1..=4).contains(&r.new_level) {
            invalid!(ratings_json => "Nilai skill harus A, B, C, atau D.");
        }
    }
    governance::assert_date_not_locked(payload.assessment_date, "assessment_date").await?;

    let eid = payload.employee_id;
    let emp_code: Option<String> = db::query!("SELECT employee_code FROM employees WHERE id = {eid} LIMIT 1")
        .scalar()
        .await?;
    let Some(emp_code) = emp_code else {
        invalid!(employee_id => "Karyawan tidak ditemukan.");
    };

    let (ev_path, ev_orig) = match payload.evidence {
        Some((bytes, orig)) => {
            let folder = format!("ie-evidence/{emp_code}");
            (Some(store_evidence_file(&folder, &orig, bytes).await?), Some(orig))
        }
        None => (None, None),
    };

    let date_str = payload.assessment_date.format("%Y-%m-%d").to_string();
    let auto_verify = payload.auto_verify;
    let status_str = if auto_verify { "verified" } else { "pending" };
    let ev_notes = payload.evidence_notes.unwrap_or_default().trim().to_string();
    let ev_notes_opt = (!ev_notes.is_empty()).then_some(ev_notes.clone());
    let notes_opt = payload.notes.filter(|s| !s.trim().is_empty());
    let ver_notes_opt = auto_verify.then(|| "Terverifikasi langsung oleh asesor berwenang IE.".to_string());
    let ratings = payload.ratings;
    let asm_date = payload.assessment_date;

    let saved = db::transaction(async move |tx| {
        let mut count = 0usize;
        for item in ratings {
            let cat_id = item.skill_category_id;
            let new_lvl = item.new_level;
            let new_score_e2 = skill_level_score_e2(new_lvl).unwrap_or(0);
            let new_score_str = format_e2(new_score_e2);

            let dup: i64 = db::query!(
                tx,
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
                continue;
            }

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
                upsert_employee_skill_tx(
                    tx,
                    SkillUpsert {
                        employee_id: eid,
                        skill_category_id: cat_id,
                        current_level: new_lvl,
                        current_score_str: &new_score_str,
                        last_assessment_id: id,
                        last_assessed_at: asm_date,
                        verified_by: actor_id,
                    },
                )
                .await?;
            }
            count += 1;
        }
        Ok(count)
    })
    .await?;

    let new_v = json!({
        "employee_id": eid,
        "assessment_date": asm_date.format("%Y-%m-%d").to_string(),
        "saved_skills_count": saved,
        "auto_verify": auto_verify,
    });
    audit::record(
        Some(actor_id),
        "ie_skill_assessment_batch_recorded",
        r"App\Modules\Ie\Models\SkillAssessment",
        None,
        None,
        Some(&new_v),
        Some("Pencatatan asesmen batch multi-skill IE"),
        None,
        request,
    )
    .await?;

    Ok(saved)
}

#[derive(Debug, Default)]
pub struct SkillMatrixImportReport {
    pub employees_matched: usize,
    pub skills_saved: usize,
    pub skills_unchanged: usize,
    pub categories_created: usize,
    pub unmatched_niks: Vec<String>,
}

fn normalize_machine_name(raw: &str) -> String {
    let words: Vec<String> = raw
        .split_whitespace()
        .filter(|w| !w.is_empty())
        .map(|w| {
            let mut chars = w.chars();
            match chars.next() {
                Some(first) => {
                    let mut s = first.to_uppercase().to_string();
                    s.push_str(&chars.as_str().to_lowercase());
                    s
                }
                None => String::new(),
            }
        })
        .collect();
    words.join(" ")
}

fn norm_key(raw: &str) -> String {
    raw.split_whitespace()
        .collect::<Vec<_>>()
        .join(" ")
        .to_ascii_lowercase()
}

fn parse_grade_letter(raw: &str) -> Option<i16> {
    match raw.trim().to_ascii_uppercase().as_str() {
        "A" => Some(4),
        "B" => Some(3),
        "C" => Some(2),
        "D" => Some(1),
        _ => None,
    }
}

fn parse_excel_or_text_date(raw: &str) -> Option<NaiveDate> {
    let t = raw.trim();
    if t.is_empty() {
        return None;
    }
    if let Ok(d) = NaiveDate::parse_from_str(t, "%Y-%m-%d") {
        return Some(d);
    }
    if let Ok(d) = NaiveDate::parse_from_str(t, "%d/%m/%Y") {
        return Some(d);
    }
    if let Ok(d) = NaiveDate::parse_from_str(t, "%d-%m-%Y") {
        return Some(d);
    }
    if let Ok(serial) = t.parse::<f64>()
        && (30_000.0..=80_000.0).contains(&serial)
        && let Some(epoch) = NaiveDate::from_ymd_opt(1899, 12, 30)
    {
        return epoch.checked_add_signed(chrono::Duration::days(serial.trunc() as i64));
    }
    None
}

fn parse_csv_rows(bytes: &[u8]) -> Vec<Vec<String>> {
    let raw_text = String::from_utf8_lossy(bytes);
    let text = raw_text.strip_prefix('\u{FEFF}').unwrap_or(&raw_text);
    // Auto-detect semicolon vs comma delimiter (Indonesian Excel CSV exports often use ';')
    let delimiter = text
        .lines()
        .find(|l| !l.trim().is_empty())
        .map(|first| {
            let semis = first.matches(';').count();
            let commas = first.matches(',').count();
            if semis > commas { ';' } else { ',' }
        })
        .unwrap_or(',');
    let mut rows = Vec::new();
    for line in text.lines() {
        let mut fields = Vec::new();
        let mut cur = String::new();
        let mut in_quotes = false;
        let mut chars = line.chars().peekable();
        while let Some(ch) = chars.next() {
            if in_quotes {
                if ch == '"' {
                    if chars.peek() == Some(&'"') {
                        chars.next();
                        cur.push('"');
                    } else {
                        in_quotes = false;
                    }
                } else {
                    cur.push(ch);
                }
            } else if ch == '"' {
                in_quotes = true;
            } else if ch == delimiter {
                fields.push(cur.trim().to_string());
                cur.clear();
            } else if ch != '\r' {
                cur.push(ch);
            }
        }
        fields.push(cur.trim().to_string());
        rows.push(fields);
    }
    rows
}

fn calamine_cell_to_string(cell: &calamine::Data) -> String {
    match cell {
        calamine::Data::Empty => String::new(),
        calamine::Data::String(s) => s.trim().to_string(),
        calamine::Data::Int(i) => i.to_string(),
        calamine::Data::Float(f) => {
            if (f.fract()).abs() < 1e-9 {
                format!("{}", *f as i64)
            } else {
                f.to_string()
            }
        }
        calamine::Data::Bool(b) => b.to_string(),
        calamine::Data::DateTime(dt) => format!("{}", dt.as_f64().trunc() as i64),
        calamine::Data::DateTimeIso(s) | calamine::Data::DurationIso(s) => s.trim().to_string(),
        calamine::Data::Error(_) => String::new(),
    }
}

fn is_stop_machine_header(upper: &str) -> bool {
    matches!(
        upper,
        "" | "RUMUS"
            | "A"
            | "B"
            | "C"
            | "D"
            | "TOTAL NILAI"
            | "GRADE"
            | "KETERANGAN"
            | "KETERANGAN HASIL TRAINING"
            | "LINK DOKUMENTASI TRAINING"
            | "NO"
            | "NIK"
            | "NAMA"
            | "DEPT"
    ) || upper.starts_with("TOTAL")
        || upper.starts_with("KETERANGAN")
        || upper.starts_with("LINK")
}

struct ParsedMatrixEntry {
    nik: String,
    date: NaiveDate,
    skills: Vec<(String, i16)>,
    notes: Option<String>,
}

fn extract_entries_from_grid(rows: &[Vec<String>], fallback_date: NaiveDate) -> Vec<ParsedMatrixEntry> {
    let mut entries = Vec::new();
    let mut active_date = fallback_date;
    let mut nik_col: Option<usize> = None;
    let mut machine_cols: Vec<(usize, String)> = Vec::new();
    let mut notes_col: Option<usize> = None;
    let mut link_col: Option<usize> = None;
    let mut skip_row: Option<usize> = None;

    for (r_idx, row) in rows.iter().enumerate() {
        if skip_row == Some(r_idx) {
            continue;
        }
        // Check metadata date ("Update" followed by ":" and value, or "Update : ...")
        for (c_idx, cell) in row.iter().enumerate() {
            let low = cell.trim().to_ascii_lowercase();
            if low == "update" || low.starts_with("update:") || low.starts_with("update :") {
                if let Some(after) = cell.split_once(':').map(|(_, rhs)| rhs)
                    && let Some(d) = parse_excel_or_text_date(after)
                {
                    active_date = d;
                } else {
                    for candidate in row.iter().take(row.len().min(c_idx + 4)).skip(c_idx + 1) {
                        if let Some(d) = parse_excel_or_text_date(candidate) {
                            active_date = d;
                            break;
                        }
                    }
                }
            }
        }

        // Detect header row containing NIK
        let found_nik = row.iter().position(|c| c.trim().eq_ignore_ascii_case("NIK"));
        if let Some(nc) = found_nik {
            nik_col = Some(nc);
            notes_col = row.iter().position(|c| c.to_ascii_lowercase().contains("keterangan"));
            link_col = row.iter().position(|c| c.to_ascii_lowercase().contains("link"));

            let end_col = row
                .iter()
                .enumerate()
                .skip(nc + 1)
                .find(|(_, c)| {
                    let u = c.trim().to_ascii_uppercase();
                    u == "RUMUS" || u.starts_with("TOTAL") || u == "GRADE"
                })
                .map(|(i, _)| i)
                .unwrap_or(row.len());

            let jenis_col = row
                .iter()
                .position(|c| c.trim().to_ascii_uppercase().contains("JENIS MESIN"));

            let mut parsed_machines = Vec::new();
            // Case A: two-row header (JENIS MESIN on row r_idx, machine names on r_idx + 1).
            // Never consume row r_idx + 1 if it already looks like an employee data row (has a NIK in col `nc`
            // or single-letter grade values A/B/C/D) when `JENIS MESIN` is absent.
            if let Some(next_row) = rows.get(r_idx + 1) {
                let next_nik = next_row.get(nc).map(|s| s.trim()).unwrap_or("");
                let looks_like_data_row = jenis_col.is_none()
                    && (!next_nik.is_empty()
                        || next_row
                            .iter()
                            .skip(nc + 1)
                            .any(|c| parse_grade_letter(c).is_some()));
                if !looks_like_data_row {
                    let start_c = jenis_col.unwrap_or(nc + 3);
                    let upper_bound = end_col.min(next_row.len());
                    for (c, cell) in next_row.iter().enumerate().take(upper_bound).skip(start_c) {
                        let u = cell
                            .split_whitespace()
                            .collect::<Vec<_>>()
                            .join(" ")
                            .to_ascii_uppercase();
                        if is_stop_machine_header(&u) {
                            if !parsed_machines.is_empty() {
                                break;
                            }
                            continue;
                        }
                        parsed_machines.push((c, normalize_machine_name(cell)));
                    }
                    if !parsed_machines.is_empty() {
                        skip_row = Some(r_idx + 1);
                    }
                }
            }
            // Case B: single-row flat header (NIK, Nama, Dept, Jarum 1, Jarum 2, ...)
            if parsed_machines.is_empty() {
                let start_c = nc + 1;
                for (c, cell) in row.iter().enumerate().take(end_col).skip(start_c) {
                    let u = cell
                        .split_whitespace()
                        .collect::<Vec<_>>()
                        .join(" ")
                        .to_ascii_uppercase();
                    if is_stop_machine_header(&u) {
                        continue;
                    }
                    parsed_machines.push((c, normalize_machine_name(cell)));
                }
            }
            machine_cols = parsed_machines;
            continue;
        }

        let Some(nc) = nik_col else {
            continue;
        };
        if machine_cols.is_empty() {
            continue;
        }
        let nik = row.get(nc).map(|s| s.trim().to_ascii_uppercase()).unwrap_or_default();
        if nik.is_empty()
            || nik == "NIK"
            || nik.starts_with("SKILL MATRIX")
            || nik.starts_with("A =")
            || nik.starts_with("B =")
        {
            continue;
        }

        let mut skills = Vec::new();
        for (mc, mname) in &machine_cols {
            if let Some(val) = row.get(*mc)
                && let Some(lvl) = parse_grade_letter(val)
            {
                skills.push((mname.clone(), lvl));
            }
        }
        if skills.is_empty() {
            continue;
        }

        let note_part = notes_col
            .and_then(|c| row.get(c))
            .map(|s| s.trim())
            .filter(|s| !s.is_empty() && *s != "-");
        let link_part = link_col
            .and_then(|c| row.get(c))
            .map(|s| s.trim())
            .filter(|s| !s.is_empty() && *s != "-");
        let combined_note = match (note_part, link_part) {
            (Some(n), Some(l)) => Some(format!("{n} | Dokumentasi: {l}")),
            (Some(n), None) => Some(n.to_string()),
            (None, Some(l)) => Some(format!("Dokumentasi: {l}")),
            (None, None) => None,
        };

        entries.push(ParsedMatrixEntry {
            nik,
            date: active_date,
            skills,
            notes: combined_note,
        });
    }
    entries
}

pub async fn import_skill_matrix_bytes(
    bytes: &[u8],
    filename: &str,
    default_department_id: Option<i64>,
    fallback_date: NaiveDate,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<SkillMatrixImportReport> {
    import_skill_matrix_bytes_with_progress(
        bytes,
        filename,
        default_department_id,
        fallback_date,
        actor_id,
        request,
        None,
    )
    .await
}

pub async fn import_skill_matrix_bytes_with_progress(
    bytes: &[u8],
    filename: &str,
    default_department_id: Option<i64>,
    fallback_date: NaiveDate,
    actor_id: i64,
    request: Option<&Request>,
    progress_key: Option<&str>,
) -> laravel::Result<SkillMatrixImportReport> {
    import_skill_matrix_bytes_with_options(
        bytes,
        filename,
        default_department_id,
        fallback_date,
        actor_id,
        true,
        request,
        progress_key,
    )
    .await
}

#[allow(clippy::too_many_arguments)]
pub async fn import_skill_matrix_bytes_with_options(
    bytes: &[u8],
    filename: &str,
    default_department_id: Option<i64>,
    fallback_date: NaiveDate,
    actor_id: i64,
    auto_verify: bool,
    request: Option<&Request>,
    progress_key: Option<&str>,
) -> laravel::Result<SkillMatrixImportReport> {
    crate::scoring::engine::report_job_progress(
        progress_key,
        25,
        0,
        0,
        Some(filename.to_string()),
        "running",
        "Membaca seluruh sheet Excel/CSV Skill Matrix...",
    );

    let lower = filename.to_ascii_lowercase();
    let mut grids: Vec<Vec<Vec<String>>> = Vec::new();

    if lower.ends_with(".csv") || lower.ends_with(".txt") {
        grids.push(parse_csv_rows(bytes));
    } else {
        let cursor = std::io::Cursor::new(bytes.to_vec());
        let Ok(mut wb) = calamine::open_workbook_auto_from_rs(cursor) else {
            invalid!(matrix_file => "File Excel Skill Matrix tidak dapat dibaca. Pastikan format .xlsx, .xls, atau .csv valid.");
        };
        let sheet_names = wb.sheet_names();
        for sname in sheet_names {
            if let Ok(range) = wb.worksheet_range(&sname) {
                let mut rows = Vec::with_capacity(range.height());
                for r in range.rows() {
                    rows.push(r.iter().map(calamine_cell_to_string).collect());
                }
                grids.push(rows);
            }
        }
    }

    let mut all_entries = Vec::new();
    for grid in &grids {
        all_entries.extend(extract_entries_from_grid(grid, fallback_date));
    }
    if all_entries.is_empty() {
        invalid!(matrix_file => "Tidak ditemukan baris Skill Matrix (NIK & nilai A/B/C/D) pada file yang diunggah.");
    }

    let locked_ranges = governance::locked_date_ranges().await?;
    for entry in &all_entries {
        if let Some((_, _, period_code)) = locked_ranges
            .iter()
            .find(|(s, e, _)| entry.date >= *s && entry.date <= *e)
        {
            invalid!(
                matrix_file => format!(
                    "Tanggal asesmen Skill Matrix ({}) berada dalam periode terkunci ({period_code}). Gunakan tanggal pada periode terbuka atau ajukan Correction Request.",
                    entry.date.format("%d/%m/%Y")
                )
            );
        }
    }

    // Resolve default Sewing department ID when not explicitly passed.
    let target_dept_id: Option<i64> = if default_department_id.is_some() {
        default_department_id
    } else {
        db::query!(
            "SELECT department_id FROM assessment_profiles
             WHERE code = 'KPI-SEWING' AND department_id IS NOT NULL LIMIT 1"
        )
        .scalar::<i64>()
        .await?
        .or(
            db::query!("SELECT id FROM departments WHERE LOWER(name) = 'sewing' OR code = 'SEW' LIMIT 1")
                .scalar::<i64>()
                .await?,
        )
    };

    // Preload active employees map: UPPER(TRIM(employee_code)) -> id
    let emp_rows = db::query!("SELECT id, employee_code FROM employees WHERE deleted_at IS NULL")
        .select()
        .await?;
    let mut emp_by_nik: HashMap<String, i64> = HashMap::with_capacity(emp_rows.len());
    for r in emp_rows {
        let id: i64 = r.try_get("id")?;
        let code: String = r.try_get("employee_code")?;
        emp_by_nik.insert(code.trim().to_ascii_uppercase(), id);
    }

    // Preload skill categories map: norm_key(name) -> id
    let cat_rows = db::query!("SELECT id, name FROM skill_categories WHERE is_active = true")
        .select()
        .await?;
    let mut cat_by_name: HashMap<String, i64> = HashMap::with_capacity(cat_rows.len());
    for r in cat_rows {
        let id: i64 = r.try_get("id")?;
        let name: String = r.try_get("name")?;
        cat_by_name.insert(norm_key(&name), id);
    }

    // Ensure all machine names from the file exist in skill_categories.
    let mut report = SkillMatrixImportReport::default();
    for entry in &all_entries {
        for (mname, _) in &entry.skills {
            let key = norm_key(mname);
            if let std::collections::hash_map::Entry::Vacant(e) = cat_by_name.entry(key) {
                let code = generate_skill_code(mname, "machine").await?;
                let dept = target_dept_id;
                let desc = Some("Kategori mesin dari Skill Matrix IE (Skala A/B/C/D)".to_string());
                let cid: i64 = db::query!(
                    "INSERT INTO skill_categories
                        (department_id, section_id, code, name, skill_type, description, is_active, created_at, updated_at)
                     VALUES
                        ({dept}, NULL, {code}, {mname}, 'machine', {desc}, true, NOW(), NOW())
                     RETURNING id"
                )
                .scalar()
                .await?
                .expect("skill_category id");
                e.insert(cid);
                report.categories_created += 1;
            }
        }
    }

    // Preload current employee_skills levels so re-imports skip unchanged records.
    let cur_rows = db::query!("SELECT employee_id, skill_category_id, current_level FROM employee_skills")
        .select()
        .await?;
    let mut cur_levels: HashMap<(i64, i64), i16> = HashMap::with_capacity(cur_rows.len());
    for r in cur_rows {
        let eid: i64 = r.try_get("employee_id")?;
        let cid: i64 = r.try_get("skill_category_id")?;
        let lvl: i16 = r.try_get("current_level")?;
        cur_levels.insert((eid, cid), lvl);
    }

    let mut matched_emp_ids = std::collections::HashSet::new();
    let mut unmatched_seen = std::collections::HashSet::new();

    // Prepare resolved write items before single transaction.
    struct ResolvedSkillWrite {
        employee_id: i64,
        category_id: i64,
        date: NaiveDate,
        prev_level: i16,
        new_level: i16,
        notes: Option<String>,
    }
    let mut writes: Vec<ResolvedSkillWrite> = Vec::new();
    for entry in all_entries {
        let Some(&eid) = emp_by_nik.get(&entry.nik) else {
            if unmatched_seen.insert(entry.nik.clone()) && report.unmatched_niks.len() < 10 {
                report.unmatched_niks.push(entry.nik);
            }
            continue;
        };
        matched_emp_ids.insert(eid);
        for (mname, new_lvl) in entry.skills {
            let Some(&cid) = cat_by_name.get(&norm_key(&mname)) else {
                continue;
            };
            let prev_lvl = cur_levels.get(&(eid, cid)).copied().unwrap_or(0);
            if prev_lvl == new_lvl {
                report.skills_unchanged += 1;
                continue;
            }
            cur_levels.insert((eid, cid), new_lvl);
            writes.push(ResolvedSkillWrite {
                employee_id: eid,
                category_id: cid,
                date: entry.date,
                prev_level: prev_lvl,
                new_level: new_lvl,
                notes: entry.notes.clone(),
            });
        }
    }

    let total_writes = writes.len();
    crate::scoring::engine::report_job_progress(
        progress_key,
        45,
        0,
        total_writes,
        Some(filename.to_string()),
        "running",
        format!(
            "Menyimpan {total_writes} entri skill ({} karyawan cocok)...",
            matched_emp_ids.len()
        ),
    );
    if !writes.is_empty() {
        let progress_key_owned = progress_key.map(str::to_string);
        db::transaction(async move |tx| {
            let ver_note = Some("Impor otomatis Skill Matrix IE.".to_string());
            for (idx, w) in writes.into_iter().enumerate() {
                let eid = w.employee_id;
                let cid = w.category_id;
                let d_str = w.date.format("%Y-%m-%d").to_string();
                let prev_lvl = w.prev_level;
                let new_lvl = w.new_level;
                let prev_score_str = format_e2(skill_level_score_e2(prev_lvl).unwrap_or(0));
                let new_score_str = format_e2(skill_level_score_e2(new_lvl).unwrap_or(0));
                let ev_notes = w.notes;

                if auto_verify {
                    let asm_id: i64 = db::query!(
                        tx,
                        "INSERT INTO skill_assessments
                            (employee_id, skill_category_id, assessor_id, assessment_date, previous_level, new_level,
                             previous_score, new_score, evidence_notes, verification_status, verified_by, verified_at,
                             verification_notes, created_at, updated_at)
                         VALUES
                            ({eid}, {cid}, {actor_id}, CAST({d_str} AS date), {prev_lvl}, {new_lvl},
                             CAST({prev_score_str} AS numeric(6,2)), CAST({new_score_str} AS numeric(6,2)),
                             {ev_notes}, 'verified', {actor_id}, NOW(), {ver_note}, NOW(), NOW())
                         RETURNING id"
                    )
                    .scalar()
                    .await?
                    .expect("skill_assessment id");

                    upsert_employee_skill_tx(
                        tx,
                        SkillUpsert {
                            employee_id: eid,
                            skill_category_id: cid,
                            current_level: new_lvl,
                            current_score_str: &new_score_str,
                            last_assessment_id: asm_id,
                            last_assessed_at: w.date,
                            verified_by: actor_id,
                        },
                    )
                    .await?;
                } else {
                    db::query!(
                        tx,
                        "INSERT INTO skill_assessments
                            (employee_id, skill_category_id, assessor_id, assessment_date, previous_level, new_level,
                             previous_score, new_score, evidence_notes, verification_status, created_at, updated_at)
                         VALUES
                            ({eid}, {cid}, {actor_id}, CAST({d_str} AS date), {prev_lvl}, {new_lvl},
                             CAST({prev_score_str} AS numeric(6,2)), CAST({new_score_str} AS numeric(6,2)),
                             {ev_notes}, 'pending', NOW(), NOW())"
                    )
                    .insert()
                    .await?;
                }

                let done = idx + 1;
                if done % 25 == 0 || done == total_writes {
                    let pct = (45 + (done * 50) / total_writes.max(1)).min(95) as u8;
                    crate::scoring::engine::report_job_progress(
                        progress_key_owned.as_deref(),
                        pct,
                        done,
                        total_writes,
                        None,
                        "running",
                        format!("Menyimpan {done} / {total_writes} entri skill..."),
                    );
                }
            }
            Ok(())
        })
        .await?;
    }

    report.employees_matched = matched_emp_ids.len();
    report.skills_saved = total_writes;

    let summary_v = json!({
        "filename": filename,
        "employees_matched": report.employees_matched,
        "skills_saved": report.skills_saved,
        "skills_unchanged": report.skills_unchanged,
        "categories_created": report.categories_created,
        "unmatched_count": unmatched_seen.len(),
    });
    audit::record(
        Some(actor_id),
        "ie_skill_matrix_imported",
        r"App\Modules\Ie\Models\EmployeeSkill",
        None,
        None,
        Some(&summary_v),
        Some("Impor massal Skill Matrix IE (Excel/CSV)"),
        None,
        request,
    )
    .await?;

    crate::scoring::engine::report_job_progress(
        progress_key,
        100,
        total_writes,
        total_writes,
        None,
        "done",
        format!(
            "Selesai: {} karyawan cocok, {} entri skill disimpan.",
            report.employees_matched, report.skills_saved
        ),
    );

    Ok(report)
}
