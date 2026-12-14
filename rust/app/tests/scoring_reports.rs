use std::collections::HashMap;
use std::io::Cursor;

use calamine::{Data, Reader, open_workbook_auto_from_rs};
use chrono::NaiveDate;
use laravel::db;
use laravel::testing::prelude::*;
use serde_json::{Value, json};

use app::governance::create_period;
use app::kpi::{AssessmentSource, ProfilePayload, SourceWeightInput, save_profile, update_source_weights};
use app::models::{SPATIE_USER_MODEL_TYPE, User};
use app::operations::five_s::RecordFiveSAuditPayload;
use app::operations::hse::{RecordSafetyInspectionPayload, RecordViolationPayload};
use app::operations::ie::{RecordSkillAssessmentPayload, SkillCategoryPayload};
use app::operations::production::RecordLineProductionPayload;
use app::operations::qc::RecordLineQcPayload;
use app::operations::{five_s, hse, ie, production, qc};
use app::scoring::engine::{
    archive_verified_historical_result, calculate_employee_for_period, calculate_period, verify_snapshot_row,
};
use app::scoring::historical::{compute_normalized_year_weights_e2, sync_all_employees, sync_employee_history};
use app::scoring::permanent::{
    RankFilters, evaluate_employee_for_period, generate_for_period, rank_peers, record_management_decision,
};
use app::scoring::{
    ManagementDecision, ScoreCategory, SystemRecommendation, TrendDirection, compute_snapshot_hash, reporting,
};

async fn grant_permissions(user: &User, perms: &[&str]) -> laravel::Result<()> {
    let model_type = SPATIE_USER_MODEL_TYPE;
    let uid = user.id;
    for perm in perms {
        let p_name = (*perm).to_string();
        let pid: i64 = match db::query!("SELECT id FROM permissions WHERE name = {p_name} LIMIT 1")
            .scalar()
            .await?
        {
            Some(id) => id,
            None => {
                let row = db::query!(
                    "INSERT INTO permissions (name, guard_name, created_at, updated_at)
                     VALUES ({p_name}, 'web', NOW(), NOW())
                     RETURNING id"
                )
                .select_one()
                .await?
                .expect("permission id");
                row.try_get("id")?
            }
        };

        db::query!(
            "INSERT INTO model_has_permissions (permission_id, model_type, model_id)
             VALUES ({pid}, {model_type}, {uid})
             ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;
    }
    Ok(())
}

async fn seed_org_master() -> laravel::Result<()> {
    db::query!(
        "INSERT INTO departments (id, code, name, is_active)
         VALUES
           (1, 'SEW-1', 'Sewing Line 1', true),
           (2, 'CUT-1', 'Cutting 1', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO sections (id, department_id, code, name, is_active)
         VALUES
           (1, 1, 'S-A', 'Section A', true),
           (2, 2, 'S-B', 'Section B', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES
           (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'sewing', true),
           (2, 1, 'LDR-SEW', 'Leader Sewing', 2, 'sewing', true),
           (3, 2, 'OP-CUT', 'Operator Cutting', 1, 'cutting', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO work_locations (id, code, name, is_active)
         VALUES (1, 'P1', 'Plant 1', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    Ok(())
}

async fn seed_employee(id: i64, code: &str, nik: &str, name: &str, join_date: &str) -> laravel::Result<()> {
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            ({id}, {code}, {nik}, {name}, 'P', CAST({join_date} AS date), 1, 1,
             1, 'pkwt', 1, 'active')
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;
    Ok(())
}

async fn seed_perfect_hrd(employee_id: i64, join_date: &str) -> laravel::Result<()> {
    for day in 2..=6_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES ({employee_id}, CAST({d} AS date), 480, 60, true)"
        )
        .insert()
        .await?;
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES ({employee_id}, CAST({d} AS date), 'present', 0, 480)"
        )
        .insert()
        .await?;
    }

    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title)
         VALUES
           ({employee_id}, 'ktp', 'KTP'),
           ({employee_id}, 'kk', 'KK'),
           ({employee_id}, 'ijazah', 'Ijazah')"
    )
    .insert()
    .await?;

    let cnum = format!("PKWT-2-{employee_id}");
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
         VALUES ({employee_id}, {cnum}, 'pkwt_2', CAST({join_date} AS date), '2026-12-31', 'active')"
    )
    .insert()
    .await?;

    Ok(())
}

fn hse_all_pass() -> Value {
    json!({
        "ppe_worn": true,
        "machine_guard": true,
        "safety_sop": true,
        "cable_electrical": true,
        "ergonomic_posture": true,
        "emergency_access": true,
    })
}

fn five_s_checklist_custom(seiton_4: bool, seiketsu_3: bool) -> Value {
    json!({
        "seiri": {
            "no_unused_items": true,
            "reject_bin_clear": true,
            "tools_essential_only": true,
            "aisle_clear": true,
        },
        "seiton": {
            "tools_labeled": true,
            "wip_aligned": true,
            "doc_in_holder": true,
            "chair_cable_neat": seiton_4,
        },
        "seiso": {
            "machine_clean": true,
            "floor_clean": true,
            "needle_tray_clean": true,
            "cleaning_tools_ready": true,
        },
        "seiketsu": {
            "visual_std_followed": true,
            "checklist_updated": true,
            "lighting_ergonomic": seiketsu_3,
            "prev_finding_sustained": true,
        },
        "shitsuke": {
            "daily_habit": true,
            "uniform_badge": true,
            "audit_cooperation": true,
            "discipline_rules": true,
        },
    })
}

async fn seed_all_six_sources_complete(
    employee_id: i64,
    actor_id: i64,
    dept_id: i64,
    sec_id: Option<i64>,
) -> laravel::Result<()> {
    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();
    let d06 = NaiveDate::from_ymd_opt(2026, 11, 6).unwrap();

    seed_perfect_hrd(employee_id, "2024-01-15").await?;

    production::record_line_production(
        RecordLineProductionPayload {
            department_id: dept_id,
            section_id: sec_id,
            production_order_id: None,
            style_code: Some("ST-W5".into()),
            record_date: d05,
            target_output: 1000,
            actual_output: 950,
            standard_manpower: 20,
            actual_manpower: 20,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        actor_id,
        None,
    )
    .await?;

    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: dept_id,
            section_id: sec_id,
            production_order_id: None,
            style_code: Some("ST-W5".into()),
            inspection_date: d05,
            stage: "endline".into(),
            inspection_qty: 1000,
            defect_qty: 10,
            rework_qty: 10,
            defect_category_id: None,
            notes: None,
        },
        actor_id,
        None,
    )
    .await?;

    let ie_cat_code = format!("IE-W5-{dept_id}-{employee_id}");
    let skill_cat = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(dept_id),
            section_id: sec_id,
            code: ie_cat_code,
            name: "Lockstitch Mastery".into(),
            skill_type: "machine".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        actor_id,
        None,
    )
    .await?;

    let sa_id = ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id,
            skill_category_id: skill_cat,
            assessment_date: d05,
            new_level: 4, // L4 = 90.00
            evidence_notes: Some("Skill L4 verified".into()),
            verification_notes: None,
            notes: None,
            auto_verify: false,
            evidence: None,
        },
        actor_id,
        None,
    )
    .await?;
    ie::verify_skill_assessment(sa_id, "verified", "Tervalidasi IE", actor_id, None).await?;

    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d06,
            work_location_id: Some(1),
            department_id: Some(dept_id),
            section_id: sec_id,
            employee_id: Some(employee_id),
            attribution_scope: "individual".into(),
            ppe_compliant_explicit: Some(true),
            safety_sop_compliant_explicit: Some(true),
            hazard_reported_count: 0,
            checklist: hse_all_pass(),
            findings: None,
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor_id,
        None,
    )
    .await?;

    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d06,
            work_location_id: Some(1),
            department_id: Some(dept_id),
            section_id: sec_id,
            employee_id: Some(employee_id),
            attribution_scope: "individual".into(),
            checklist: five_s_checklist_custom(true, true),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor_id,
        None,
    )
    .await?;

    Ok(())
}

#[laravel::test]
async fn composite_scoring_strict_completeness_optional_weight_and_immutable_snapshots(
    _app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_org_master().await?;
    seed_employee(1001, "YHS51001", "3205000000001001", "Rina Composite", "2024-01-15").await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let period_id = create_period(
        "PER-2026-11",
        "Periode November 2026",
        "monthly",
        start,
        end,
        Some(actor.id),
        None,
    )
    .await?;

    // 1. Missing KPI profile -> MUST become pending_assessment (never fall back to default weights)
    let no_profile =
        calculate_employee_for_period(1001, period_id, Some(actor.id), true, "Uji tanpa profil KPI", None).await?;
    assert_eq!(no_profile.completeness_status, "pending_assessment");
    assert_eq!(no_profile.final_score, None);
    assert_eq!(no_profile.snapshot_version, 1);

    let miss_json: String = db::query!(
        "SELECT CAST(missing_sources AS text) FROM assessment_results WHERE id = {no_profile.result_id} LIMIT 1"
    )
    .scalar()
    .await?
    .unwrap_or_default();
    assert!(miss_json.contains("kpi_profile"));

    let snap_1_id: i64 = db::query!(
        "SELECT id FROM assessment_snapshots WHERE assessment_result_id = {no_profile.result_id} AND version_number = 1"
    )
    .scalar()
    .await?
    .expect("snapshot v1");
    assert!(verify_snapshot_row(snap_1_id).await?);

    // 2. KPI profile with optional five_s (`is_required = false`) having weight_pct = 10.00 > 0,
    //    plus complete HRD/Production/QC/IE/HSE while five_s is MISSING -> STILL pending_assessment (NO silent weight renormalization!)
    let eff = NaiveDate::from_ymd_opt(2026, 1, 1).unwrap();
    let prof_id = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEW-W5".into(),
            name: "Profil Sewing Wave 5".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil KPI Wave 5",
        Some(actor.id),
        None,
    )
    .await?;

    let mut weights = HashMap::new();
    for src in AssessmentSource::ALL {
        weights.insert(
            src,
            SourceWeightInput {
                weight_pct: src.default_weight().into(), // 20, 25, 20, 15, 10, 10
                is_required: src != AssessmentSource::FiveS,
            },
        );
    }
    update_source_weights(
        prof_id,
        &weights,
        eff,
        "FiveS optional tapi berbobot 10%",
        Some(actor.id),
        None,
    )
    .await?;

    // Seed first 5 sources, omit 5S
    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();
    let d06 = NaiveDate::from_ymd_opt(2026, 11, 6).unwrap();
    seed_perfect_hrd(1001, "2024-01-15").await?;
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-W5".into()),
            record_date: d05,
            target_output: 1000,
            actual_output: 950,
            standard_manpower: 20,
            actual_manpower: 20,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-W5".into()),
            inspection_date: d05,
            stage: "endline".into(),
            inspection_qty: 1000,
            defect_qty: 10,
            rework_qty: 10,
            defect_category_id: None,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    let cat_id = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: Some(1),
            code: "IE-W5-S1".into(),
            name: "Single Needle".into(),
            skill_type: "machine".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    let sa_id = ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 1001,
            skill_category_id: cat_id,
            assessment_date: d05,
            new_level: 4,
            evidence_notes: Some("L4".into()),
            verification_notes: None,
            notes: None,
            auto_verify: false,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    ie::verify_skill_assessment(sa_id, "verified", "OK", actor.id, None).await?;
    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d06,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(1001),
            attribution_scope: "individual".into(),
            ppe_compliant_explicit: Some(true),
            safety_sop_compliant_explicit: Some(true),
            hazard_reported_count: 0,
            checklist: hse_all_pass(),
            findings: None,
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    let opt_missing = calculate_employee_for_period(
        1001,
        period_id,
        Some(actor.id),
        true,
        "Uji optional source 10% kosong",
        None,
    )
    .await?;
    assert_eq!(opt_missing.completeness_status, "pending_assessment");
    assert_eq!(opt_missing.final_score, None);
    assert_eq!(opt_missing.snapshot_version, 2);

    // 3. Complete 5S audit -> period calculation succeeds with deterministic SHA-256 snapshot v3!
    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d06,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(1001),
            attribution_scope: "individual".into(),
            checklist: five_s_checklist_custom(true, true),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    let batch = calculate_period(period_id, Some(actor.id), "Kalkulasi resmi November 2026", None).await?;
    assert_eq!(batch.total_processed, 1);
    assert_eq!(batch.complete_count, 1);
    assert_eq!(batch.pending_count, 0);

    let snap_3_row = db::query!(
        "SELECT id, version_number, completeness_status, CAST(final_score_snapshot AS text) AS fs, snapshot_hash
         FROM assessment_snapshots
         WHERE assessment_result_id = {opt_missing.result_id}
         ORDER BY version_number DESC
         LIMIT 1"
    )
    .select_one()
    .await?
    .expect("snapshot v3");
    let snap_3_id: i64 = snap_3_row.try_get("id")?;
    assert_eq!(snap_3_row.try_get::<i32>("version_number")?, 3);
    assert_eq!(snap_3_row.try_get::<String>("completeness_status")?, "complete");
    assert!(snap_3_row.try_get::<Option<String>>("fs")?.is_some());
    assert!(verify_snapshot_row(snap_3_id).await?);

    // 4. PostgreSQL immutability trigger MUST block DELETE & UPDATE on assessment_snapshots!
    assert!(
        db::query!("DELETE FROM assessment_snapshots WHERE id = {snap_3_id}")
            .delete()
            .await
            .is_err()
    );
    assert!(
        db::query!("UPDATE assessment_snapshots SET final_score_snapshot = 50.0000 WHERE id = {snap_3_id}")
            .update()
            .await
            .is_err()
    );

    // 5. Verify canonical SHA-256 recursive key sorting hash parity
    let a = json!({ "z": 1, "a": { "d": "10.00", "b": [1, 2] } });
    let b = json!({ "a": { "b": [1, 2], "d": "10.00" }, "z": 1 });
    assert_eq!(compute_snapshot_hash(&a), compute_snapshot_hash(&b));
    assert_eq!(compute_snapshot_hash(&a).len(), 64);

    Ok(())
}

#[laravel::test]
async fn multi_year_historical_normalization_trends_and_positions_held(_app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_org_master().await?;
    seed_employee(2001, "YHS52001", "3205000000002001", "Dewi Multiyear", "2024-01-10").await?;
    seed_employee(2002, "YHS52002", "3205000000002002", "Bima Twoyear", "2025-01-10").await?;

    // Pure normalized weights unit check
    assert_eq!(compute_normalized_year_weights_e2(1, 5000, 3000, 2000), vec![10_000]);
    assert_eq!(
        compute_normalized_year_weights_e2(2, 5000, 3000, 2000),
        vec![3750, 6250]
    );
    assert_eq!(
        compute_normalized_year_weights_e2(3, 5000, 3000, 2000),
        vec![2000, 3000, 5000]
    );
    assert_eq!(
        compute_normalized_year_weights_e2(4, 5000, 3000, 2000),
        vec![1000, 1000, 3000, 5000]
    );

    // Seed KPI profile effective since 2024-01-01
    let eff = NaiveDate::from_ymd_opt(2024, 1, 1).unwrap();
    save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-HIST-24".into(),
            name: "Profil Historis Sewing".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil historis",
        Some(actor.id),
        None,
    )
    .await?;

    // Historical movement: Op Sewing (2024-01-10..2025-06-30) -> Leader Sewing (2025-07-01..)
    db::query!(
        "INSERT INTO employee_movements
            (employee_id, movement_type, effective_date, end_date,
             to_department_id, to_section_id, to_position_id, reason, approved_by)
         VALUES
            (2001, 'hire', '2024-01-10', '2025-06-30', 1, 1, 1, 'Masuk awal', {actor.id}),
            (2001, 'promotion', '2025-07-01', NULL, 1, 1, 2, 'Promosi Leader', {actor.id})"
    )
    .insert()
    .await?;

    let p24 = create_period(
        "PER-2024-Y",
        "Evaluasi Tahunan 2024",
        "annual",
        NaiveDate::from_ymd_opt(2024, 1, 1).unwrap(),
        NaiveDate::from_ymd_opt(2024, 12, 31).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;
    let p25 = create_period(
        "PER-2025-Y",
        "Evaluasi Tahunan 2025",
        "annual",
        NaiveDate::from_ymd_opt(2025, 1, 1).unwrap(),
        NaiveDate::from_ymd_opt(2025, 12, 31).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;
    let p26 = create_period(
        "PER-2026-Y",
        "Evaluasi Tahunan 2026",
        "annual",
        NaiveDate::from_ymd_opt(2026, 1, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;

    let mut s24 = HashMap::new();
    s24.insert("hrd", "78.00");
    s24.insert("production", "78.00");
    s24.insert("qc", "78.00");
    s24.insert("ie", "78.00");
    s24.insert("hse", "78.00");
    s24.insert("five_s", "78.00");
    archive_verified_historical_result(2001, p24, &s24, "Arsip 2024", Some(actor.id)).await?;

    let mut s25 = HashMap::new();
    s25.insert("hrd", "84.00");
    s25.insert("production", "84.00");
    s25.insert("qc", "84.00");
    s25.insert("ie", "84.00");
    s25.insert("hse", "84.00");
    s25.insert("five_s", "84.00");
    archive_verified_historical_result(2001, p25, &s25, "Arsip 2025", Some(actor.id)).await?;

    let mut s26 = HashMap::new();
    s26.insert("hrd", "91.00");
    s26.insert("production", "91.00");
    s26.insert("qc", "91.00");
    s26.insert("ie", "91.00");
    s26.insert("hse", "91.00");
    s26.insert("five_s", "91.00");
    archive_verified_historical_result(2001, p26, &s26, "Arsip 2026", Some(actor.id)).await?;

    // Employee 2002 (2 years: 2025=80.00, 2026=88.00) -> 62.50% * 88 + 37.50% * 80 = 85.00
    let mut b25 = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        b25.insert(k, "80.00");
    }
    archive_verified_historical_result(2002, p25, &b25, "Arsip 2025 Bima", Some(actor.id)).await?;
    let mut b26 = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        b26.insert(k, "88.00");
    }
    archive_verified_historical_result(2002, p26, &b26, "Arsip 2026 Bima", Some(actor.id)).await?;

    let sum_batch = sync_all_employees(Some(actor.id), None).await?;
    assert_eq!(sum_batch.employees_synced, 2);
    assert_eq!(sum_batch.multi_year_count, 2);

    let sum_3y = sync_employee_history(2001, Some(actor.id), true, None).await?;
    assert!(sum_3y.has_history);
    assert_eq!(sum_3y.years_count, 3);
    // 78*0.20 + 84*0.30 + 91*0.50 = 15.60 + 25.20 + 45.50 = 86.30
    assert_eq!(sum_3y.cumulative_score.as_deref(), Some("86.30"));
    assert_eq!(sum_3y.trend_direction, TrendDirection::Improving);
    assert_eq!(sum_3y.trend_delta.as_deref(), Some("13.00"));
    assert_eq!(sum_3y.timeline.len(), 3);
    assert_eq!(sum_3y.timeline[1].positions_held.as_array().map(|a| a.len()), Some(2));

    let sum_2y = sync_employee_history(2002, Some(actor.id), false, None).await?;
    assert_eq!(sum_2y.years_count, 2);
    assert_eq!(sum_2y.cumulative_score.as_deref(), Some("85.00"));
    assert_eq!(sum_2y.trend_direction, TrendDirection::Improving);

    Ok(())
}

#[laravel::test]
async fn pkwtt_six_rule_gate_conversion_and_fair_peer_ranking(_app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_org_master().await?;

    // 4 employees in Dept 1 / Pos 1:
    // 3001: >24m tenure, PKWT, no severe SP, no critical HSE, complete score = 92.00 -> ELIGIBLE
    seed_employee(3001, "YHS53001", "3205000000003001", "Eligible Siti", "2023-06-01").await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
         VALUES (3001, 'C-3001', 'pkwt_2', '2025-06-01', '2026-12-31', 'active')"
    )
    .insert()
    .await?;

    // 3002: <24m tenure (joined 2025-06-01), tied score = 92.00 -> blocked on minimum_tenure
    seed_employee(3002, "YHS53002", "3205000000003002", "ShortTenure Ani", "2025-06-01").await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
         VALUES (3002, 'C-3002', 'pkwt_1', '2025-06-01', '2026-12-31', 'active')"
    )
    .insert()
    .await?;

    // 3003: >24m tenure, score = 88.00, active SP2 -> blocked on no_severe_sp
    seed_employee(3003, "YHS53003", "3205000000003003", "SP2 Budi", "2023-01-10").await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
         VALUES (3003, 'C-3003', 'pkwt_2', '2025-01-10', '2026-12-31', 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO disciplinary_records
            (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES
            (3003, 'sp2', 'SP2-2026-01', '2026-09-01', '2027-03-01', 'Kedisiplinan', 'Pelanggaran SOP berulang', 'active')"
    )
    .insert()
    .await?;

    // 3004: pending_assessment (incomplete data!) -> unranked_pending & blocked from ApprovedPermanent!
    seed_employee(3004, "YHS53004", "3205000000003004", "Pending Cici", "2023-01-10").await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
         VALUES (3004, 'C-3004', 'pkwt_2', '2025-01-10', '2026-12-31', 'active')"
    )
    .insert()
    .await?;

    let eff = NaiveDate::from_ymd_opt(2026, 1, 1).unwrap();
    save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEW-REC".into(),
            name: "Profil PKWTT".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil PKWTT",
        Some(actor.id),
        None,
    )
    .await?;

    let pid = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;

    let mut s92 = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        s92.insert(k, "92.00");
    }
    archive_verified_historical_result(3001, pid, &s92, "Skor 3001", Some(actor.id)).await?;
    archive_verified_historical_result(3002, pid, &s92, "Skor 3002", Some(actor.id)).await?;

    let mut s88 = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        s88.insert(k, "88.00");
    }
    archive_verified_historical_result(3003, pid, &s88, "Skor 3003", Some(actor.id)).await?;

    // Compute emp 3004 dynamically without data -> pending_assessment
    calculate_employee_for_period(3004, pid, Some(actor.id), false, "Emp pending", None).await?;

    let gen_summary = generate_for_period(pid, Some(actor.id), None).await?;
    assert_eq!(gen_summary.total_evaluated, 4);
    assert_eq!(gen_summary.eligible_count, 1);
    assert_eq!(gen_summary.blocked_count, 1);

    // Check individual recommendations
    let rec_rows = db::query!(
        "SELECT id, employee_id, system_recommendation, is_data_complete, eligibility_passed, score_category
         FROM kartap_recommendations WHERE assessment_period_id = {pid} ORDER BY employee_id ASC"
    )
    .select()
    .await?;
    assert_eq!(rec_rows.len(), 4);

    assert_eq!(rec_rows[0].try_get::<i64>("employee_id")?, 3001);
    assert!(rec_rows[0].try_get::<bool>("is_data_complete")?);
    assert!(rec_rows[0].try_get::<bool>("eligibility_passed")?);
    assert_eq!(
        rec_rows[0].try_get::<String>("score_category")?,
        ScoreCategory::PriorityRecommended.as_str()
    );
    assert_eq!(
        rec_rows[0].try_get::<String>("system_recommendation")?,
        SystemRecommendation::RecommendPermanent.as_str()
    );

    let rec_3001: i64 = rec_rows[0].try_get("id")?;
    let rec_3004: i64 = rec_rows[3].try_get("id")?;

    // Pending employee MUST be blocked from ApprovedPermanent!
    let blocked_approve = record_management_decision(
        rec_3004,
        ManagementDecision::ApprovedPermanent,
        "Coba approve pending",
        None,
        true,
        Some(actor.id),
        None,
    )
    .await;
    assert!(blocked_approve.is_err());

    // Execute atomic PKWTT conversion for 3001
    let decided = record_management_decision(
        rec_3001,
        ManagementDecision::ApprovedPermanent,
        "Lulus seluruh syarat PKWTT",
        Some("SK-PKWTT-2026-001"),
        true,
        Some(actor.id),
        None,
    )
    .await?;
    assert_eq!(decided.management_decision, ManagementDecision::ApprovedPermanent);
    assert_eq!(decided.employment_type, "pkwtt");

    let mov_count: i64 = db::query!(
        "SELECT COUNT(*) FROM employee_movements WHERE employee_id = 3001 AND movement_type = 'kartap_conversion'"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(mov_count, 1);

    let pkwtt_c: i64 = db::query!(
        "SELECT COUNT(*) FROM employee_contracts WHERE employee_id = 3001 AND contract_type = 'pkwtt' AND status = 'active'"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(pkwtt_c, 1);

    // Competition peer ranking (standard competition 1, 1, 3 + unranked_pending)
    let ranked = rank_peers(
        pid,
        RankFilters {
            department_id: Some(1),
            section_id: None,
            position_id: Some(1),
            tenure_band: None,
            basis: "period".into(),
            search: String::new(),
        },
    )
    .await?;
    assert_eq!(ranked.peer_count, 3);
    assert_eq!(ranked.pending_count, 1);
    assert_eq!(ranked.top_score.as_deref(), Some("92.00"));
    // (92.00 + 92.00 + 88.00) / 3 = 90.6666... -> 90.67
    assert_eq!(ranked.peer_average.as_deref(), Some("90.67"));
    assert_eq!(ranked.ranked[0].rank, Some(1));
    assert_eq!(ranked.ranked[1].rank, Some(1));
    assert_eq!(ranked.ranked[2].rank, Some(3));
    assert_eq!(ranked.ranked[2].employee_id, 3003);
    assert_eq!(ranked.unranked_pending.len(), 1);
    assert_eq!(ranked.unranked_pending[0].employee_id, 3004);
    assert_eq!(ranked.unranked_pending[0].rank, None);
    assert_eq!(ranked.unranked_pending[0].ranking_score, None);

    Ok(())
}

#[laravel::test]
async fn reports_http_rbac_all_nine_pdf_xlsx_exports_and_audit_logs(app: Application) -> laravel::Result<()> {
    let admin = User::factory().create().await?;
    let outsider = User::factory().create().await?;
    seed_org_master().await?;
    seed_employee(4001, "YHS54001", "3205000000004001", "Tari Laporan", "2024-01-15").await?;

    // Link an employee self-service user to employee 4001 without admin report permissions
    let self_user = User::factory().create().await?;
    db::query!("UPDATE users SET employee_id = 4001 WHERE id = {self_user.id}")
        .update()
        .await?;
    let self_user = User::query().find(self_user.id).await?.expect("self_user");

    grant_permissions(
        &admin,
        &[
            "scoring.view",
            "scoring.run",
            "periods.manage",
            "periods.lock",
            "periods.unlock",
            "kartap.view",
            "kartap.review",
            "kartap.decide",
            "ranking.view",
            "reports.view",
            "reports.export",
        ],
    )
    .await?;

    let eff = NaiveDate::from_ymd_opt(2026, 1, 1).unwrap();
    save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-RPT-1".into(),
            name: "Profil Report".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil Report",
        Some(admin.id),
        None,
    )
    .await?;

    seed_all_six_sources_complete(4001, admin.id, 1, Some(1)).await?;

    let period_id = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;

    calculate_period(period_id, Some(admin.id), "Kalkulasi report", None).await?;
    sync_all_employees(Some(admin.id), None).await?;
    generate_for_period(period_id, Some(admin.id), None).await?;

    // 1. Guest redirected to /login; outsider blocked with 403 across Wave 5 permissioned endpoints
    app.get("/dashboard").await.assert_redirect_to("/login");
    for path in [
        "/scoring",
        "/historical-performance",
        "/permanent-recommendations",
        "/ranking",
        "/reports",
        "/reports/employee-dossier/4001/pdf",
        "/reports/period-scoring/pdf",
        "/reports/period-scoring/xlsx",
    ] {
        app.get(path).acting_as(&outsider).await.assert_status(403);
    }

    // 2. Self-service employee can download their own dossier PDF without admin permissions!
    let self_pdf = app
        .get(format!("/reports/employee-dossier/4001/pdf?period_id={period_id}"))
        .acting_as(&self_user)
        .await;
    self_pdf
        .assert_ok()
        .assert_header_contains("content-type", "application/pdf")
        .assert_header_contains("content-disposition", "attachment");
    assert!(self_pdf.text().starts_with("%PDF-1.4"));

    // 3. Authenticated admin receives all Inertia Wave 5 components cleanly
    for (url, component) in [
        ("/dashboard", "Dashboard"),
        ("/scoring", "Scoring/Engine"),
        ("/historical-performance", "Scoring/Historical"),
        ("/permanent-recommendations", "Scoring/PermanentRecommendations"),
        ("/ranking", "Scoring/Ranking"),
        ("/reports", "Reports/Center"),
    ] {
        app.get(url)
            .acting_as(&admin)
            .await
            .assert_ok()
            .assert_inertia()
            .component(component);
    }

    // 4. All PDF HTTP routes return valid %PDF-1.4 attachments
    for pdf_url in [
        format!("/reports/employee-dossier/4001/pdf?period_id={period_id}"),
        format!("/reports/period-scoring/pdf?period_id={period_id}"),
        format!("/reports/permanent-recommendations/pdf?period_id={period_id}"),
        format!("/reports/employee-ranking/pdf?period_id={period_id}&basis=period"),
        "/reports/historical-performance/pdf".to_string(),
    ] {
        let resp = app.get(&pdf_url).acting_as(&admin).await;
        resp.assert_ok()
            .assert_header_contains("content-type", "application/pdf")
            .assert_header_contains("content-disposition", ".pdf");
        let text = resp.text();
        assert!(text.starts_with("%PDF-1.4"), "invalid PDF header on {pdf_url}");
        assert!(text.contains("%%EOF"), "missing PDF EOF on {pdf_url}");
    }

    // 5. All XLSX HTTP routes respond with OOXML spreadsheet headers
    for xlsx_url in [
        format!("/reports/period-scoring/xlsx?period_id={period_id}"),
        format!("/reports/permanent-recommendations/xlsx?period_id={period_id}"),
        format!("/reports/employee-ranking/xlsx?period_id={period_id}&basis=period"),
        "/reports/historical-performance/xlsx".to_string(),
        format!("/reports/hrd-summary/xlsx?period_id={period_id}"),
        format!("/reports/production-smv/xlsx?period_id={period_id}"),
        format!("/reports/qc-defect-attribution/xlsx?period_id={period_id}"),
        format!("/reports/ie-hse-fives/xlsx?period_id={period_id}"),
    ] {
        app.get(&xlsx_url)
            .acting_as(&admin)
            .await
            .assert_ok()
            .assert_header_contains(
                "content-type",
                "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            )
            .assert_header_contains("content-disposition", ".xlsx");
    }

    // 6. Verify every Excel exporter generates real, parseable workbooks via calamine with sheets & rows
    let xlsx_workbooks = vec![
        reporting::export_period_scoring(period_id, None, "xlsx", "Admin", Some(admin.id), None).await?,
        reporting::export_permanent_recommendations(period_id, None, "xlsx", "Admin", Some(admin.id), None).await?,
        reporting::export_employee_ranking(period_id, None, "period", "xlsx", "Admin", Some(admin.id), None).await?,
        reporting::export_historical_performance(None, "xlsx", "Admin", Some(admin.id), None).await?,
        reporting::export_hrd_summary_xlsx(period_id, None, "Admin", Some(admin.id), None).await?,
        reporting::export_production_smv_xlsx(period_id, None, "Admin", Some(admin.id), None).await?,
        reporting::export_qc_defect_xlsx(period_id, None, "Admin", Some(admin.id), None).await?,
        reporting::export_ie_hse_five_s_xlsx(period_id, None, "Admin", Some(admin.id), None).await?,
    ];

    for (filename, bytes) in xlsx_workbooks {
        assert!(filename.ends_with(".xlsx"));
        assert_eq!(&bytes[..2], b"PK", "expected ZIP header for {filename}");
        let mut wb = open_workbook_auto_from_rs(Cursor::new(bytes)).expect("open xlsx workbook");
        let sheets = wb.sheet_names().to_vec();
        assert!(!sheets.is_empty(), "empty workbook {filename}");
        let first = wb.worksheet_range(&sheets[0]).expect("read first worksheet");
        let title_cell = first
            .get_value((0, 0))
            .map(|d| match d {
                Data::String(s) => s.clone(),
                other => other.to_string(),
            })
            .unwrap_or_default();
        assert!(
            title_cell.contains("EPMS") || !title_cell.is_empty(),
            "missing header banner in {filename}"
        );
    }

    // 7. Verify audit log captures 'report.exported' events
    let export_logs: i64 = db::query!("SELECT COUNT(*) FROM audit_logs WHERE action = 'report.exported'")
        .scalar()
        .await?
        .unwrap_or(0);
    assert!(export_logs >= 21);

    Ok(())
}

#[laravel::test]
async fn php_wave5_fractional_parity_verification(_app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_org_master().await?;

    // Same uneven custom profile weights & fractional records verified against PHP 8.2 bcmath engine (`wave5_parity.php`)
    let eff = NaiveDate::from_ymd_opt(2024, 1, 1).unwrap();
    let prof_id = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-PAR-W5".into(),
            name: "KPI Parity Wave 5".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil parity",
        Some(actor.id),
        None,
    )
    .await?;

    let mut weights = HashMap::new();
    for (src, pct) in [
        (AssessmentSource::Hrd, "17.50"),
        (AssessmentSource::Production, "28.25"),
        (AssessmentSource::Qc, "19.75"),
        (AssessmentSource::Ie, "14.25"),
        (AssessmentSource::Hse, "11.15"),
        (AssessmentSource::FiveS, "9.10"),
    ] {
        weights.insert(
            src,
            SourceWeightInput {
                weight_pct: pct.into(),
                is_required: true,
            },
        );
    }
    update_source_weights(prof_id, &weights, eff, "Uneven weights", Some(actor.id), None).await?;

    seed_employee(501, "YHSPAR501", "3299500000000501", "Parity W5 Satu", "2024-01-10").await?;
    seed_employee(502, "YHSPAR502", "3299500000000502", "Parity W5 Dua", "2025-02-10").await?;
    seed_employee(503, "YHSPAR503", "3299500000000503", "Parity W5 Pending", "2023-05-01").await?;

    for (eid, join_d) in [(501_i64, "2024-01-10"), (502, "2025-02-10"), (503, "2023-05-01")] {
        let cnum = format!("PAR-C-{eid}");
        db::query!(
            "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
             VALUES ({eid}, {cnum}, 'pkwt_2', CAST({join_d} AS date), '2026-12-31', 'active')"
        )
        .insert()
        .await?;
        db::query!(
            "INSERT INTO employee_documents (employee_id, document_type, title)
             VALUES ({eid}, 'ktp', 'KTP'), ({eid}, 'kk', 'KK'), ({eid}, 'ijazah', 'IJAZAH')"
        )
        .insert()
        .await?;
    }

    // Attendance for E1 (3 present + 1 late 10m -> 94.95 HRD) & E2 (4 present -> 100.00 HRD)
    for (idx, d) in ["2026-11-02", "2026-11-03", "2026-11-04", "2026-11-05"]
        .iter()
        .enumerate()
    {
        let d_str = *d;
        for eid in [501_i64, 502_i64] {
            db::query!(
                "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
                 VALUES ({eid}, CAST({d_str} AS date), 480, 60, true)"
            )
            .insert()
            .await?;
            let (st, lm, awm): (&str, i16, i16) = if eid == 501 && idx == 1 {
                ("late", 10, 470)
            } else {
                ("present", 0, 480)
            };
            db::query!(
                "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
                 VALUES ({eid}, CAST({d_str} AS date), {st}, {lm}, {awm})"
            )
            .insert()
            .await?;
        }
    }

    let d02 = NaiveDate::from_ymd_opt(2026, 11, 2).unwrap();
    let d03 = NaiveDate::from_ymd_opt(2026, 11, 3).unwrap();
    let d04 = NaiveDate::from_ymd_opt(2026, 11, 4).unwrap();
    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();

    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: None,
            record_date: d02,
            target_output: 1137,
            actual_output: 1089,
            standard_manpower: 23,
            actual_manpower: 24,
            standard_working_minutes: 480,
            actual_working_minutes: 450,
            rework_qty: 4,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: None,
            record_date: d03,
            target_output: 983,
            actual_output: 1041,
            standard_manpower: 21,
            actual_manpower: 21,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 2,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: None,
            inspection_date: d02,
            stage: "endline".into(),
            inspection_qty: 413,
            defect_qty: 11,
            rework_qty: 17,
            defect_category_id: None,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: None,
            inspection_date: d03,
            stage: "inline".into(),
            inspection_qty: 389,
            defect_qty: 7,
            rework_qty: 9,
            defect_category_id: None,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    let cat = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: Some(1),
            code: "IE-PAR-W5".into(),
            name: "Single Needle Parity".into(),
            skill_type: "machine".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 501,
            skill_category_id: cat,
            assessment_date: d02,
            new_level: 3,
            evidence_notes: Some("Parity test L3".into()),
            verification_notes: None,
            notes: None,
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 502,
            skill_category_id: cat,
            assessment_date: d02,
            new_level: 4,
            evidence_notes: Some("Parity test L4".into()),
            verification_notes: None,
            notes: None,
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    // HSE for 501 (5/6 + 7.35 violation -> 94.36) & 502 (6/6 clean -> 100.00)
    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d04,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(501),
            attribution_scope: "individual".into(),
            ppe_compliant_explicit: Some(true),
            safety_sop_compliant_explicit: Some(true),
            hazard_reported_count: 0,
            checklist: json!({
                "ppe_worn": true,
                "machine_guard": false,
                "safety_sop": true,
                "cable_electrical": true,
                "ergonomic_posture": true,
                "emergency_access": true,
            }),
            findings: None,
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    hse::record_violation(
        RecordViolationPayload {
            employee_id: 501,
            violation_date: d05,
            violation_type: "ppe".into(),
            severity: "minor".into(),
            penalty_points: Some("7.35".into()),
            description: "Masker longgar parity".into(),
            corrective_action: None,
            verification_notes: Some("Verified parity".into()),
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d04,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(502),
            attribution_scope: "individual".into(),
            ppe_compliant_explicit: Some(true),
            safety_sop_compliant_explicit: Some(true),
            hazard_reported_count: 0,
            checklist: hse_all_pass(),
            findings: None,
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    // 5S for 501 (17/20 = 85.00) & 502 (20/20 = 100.00)
    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d05,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(501),
            attribution_scope: "individual".into(),
            checklist: json!({
                "seiri": { "no_unused_items": true, "reject_bin_clear": true, "tools_essential_only": false, "aisle_clear": true },
                "seiton": { "tools_labeled": true, "wip_aligned": true, "doc_in_holder": true, "chair_cable_neat": false },
                "seiso": { "machine_clean": true, "floor_clean": true, "needle_tray_clean": true, "cleaning_tools_ready": true },
                "seiketsu": { "visual_std_followed": true, "checklist_updated": true, "lighting_ergonomic": false, "prev_finding_sustained": true },
                "shitsuke": { "daily_habit": true, "uniform_badge": true, "audit_cooperation": true, "discipline_rules": true },
            }),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d05,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(502),
            attribution_scope: "individual".into(),
            checklist: five_s_checklist_custom(true, true),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    let p24 = create_period(
        "PAR-2024",
        "Parity 2024",
        "annual",
        NaiveDate::from_ymd_opt(2024, 1, 1).unwrap(),
        NaiveDate::from_ymd_opt(2024, 12, 31).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;
    let p25 = create_period(
        "PAR-2025",
        "Parity 2025",
        "annual",
        NaiveDate::from_ymd_opt(2025, 1, 1).unwrap(),
        NaiveDate::from_ymd_opt(2025, 12, 31).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;
    let p26 = create_period(
        "PAR-2026-11",
        "Parity Nov 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;

    let mut hm24 = HashMap::new();
    let mut hm25a = HashMap::new();
    let mut hm25b = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        hm24.insert(k, "77.33");
        hm25a.insert(k, "83.67");
        hm25b.insert(k, "81.19");
    }
    archive_verified_historical_result(501, p24, &hm24, "Arsip 2024", Some(actor.id)).await?;
    archive_verified_historical_result(501, p25, &hm25a, "Arsip 2025 A", Some(actor.id)).await?;
    archive_verified_historical_result(502, p25, &hm25b, "Arsip 2025 B", Some(actor.id)).await?;

    // Seed completed certification training (100.00) for 501 & 502 so HRD-TRN = 100.00 under the new 0-baseline policy
    for eid in [501_i64, 502_i64] {
        let tcode = format!("TRN-PAR-{eid}");
        db::query!(
            "INSERT INTO training_records
                (employee_id, training_code, training_name, category, training_tier, scheduled_date, completed_date, score, is_mandatory, completion_status)
             VALUES ({eid}, {tcode}, 'Sertifikasi Parity', 'technical', 'certification', '2026-11-05', '2026-11-05', 100.00, true, 'completed')"
        )
        .insert()
        .await?;
    }

    let r1 = calculate_employee_for_period(501, p26, Some(actor.id), false, "PAR-1", None).await?;
    let r2 = calculate_employee_for_period(502, p26, Some(actor.id), false, "PAR-2", None).await?;
    let r3 = calculate_employee_for_period(503, p26, Some(actor.id), false, "PAR-3", None).await?;

    // Exact 0.00 match vs PHP AutomatedScoringEngine & Snapshot weights
    assert_eq!(r1.completeness_status, "complete");
    assert_eq!(r1.final_score.as_deref(), Some("89.49"));
    assert_eq!(r2.completeness_status, "complete");
    assert_eq!(r2.final_score.as_deref(), Some("95.93"));
    assert_eq!(r3.completeness_status, "pending_assessment");
    assert_eq!(r3.final_score, None);

    let r1_row = db::query!(
        "SELECT CAST(hrd_score AS text) AS hrd, CAST(production_score AS text) AS prod,
                CAST(qc_score AS text) AS qc, CAST(ie_score AS text) AS ie,
                CAST(hse_score AS text) AS hse, CAST(five_s_score AS text) AS f5s,
                CAST(final_score AS text) AS fs, CAST(applied_weights_json AS text) AS wjson
         FROM assessment_results WHERE id = {r1.result_id} LIMIT 1"
    )
    .select_one()
    .await?
    .expect("r1 row");
    assert_eq!(r1_row.try_get::<Option<String>>("hrd")?.as_deref(), Some("94.9500"));
    assert_eq!(r1_row.try_get::<Option<String>>("prod")?.as_deref(), Some("100.0000"));
    assert_eq!(r1_row.try_get::<Option<String>>("qc")?.as_deref(), Some("79.3800"));
    assert_eq!(r1_row.try_get::<Option<String>>("ie")?.as_deref(), Some("75.0000"));
    assert_eq!(r1_row.try_get::<Option<String>>("hse")?.as_deref(), Some("94.3600"));
    assert_eq!(r1_row.try_get::<Option<String>>("f5s")?.as_deref(), Some("85.0000"));
    assert_eq!(r1_row.try_get::<Option<String>>("fs")?.as_deref(), Some("89.4900"));

    let weights_val: Value = serde_json::from_str(&r1_row.try_get::<String>("wjson")?).unwrap();
    assert_eq!(weights_val["hrd"]["weighted_contribution"], "16.6162");
    assert_eq!(weights_val["production"]["weighted_contribution"], "28.2500");
    assert_eq!(weights_val["qc"]["weighted_contribution"], "15.6775");
    assert_eq!(weights_val["ie"]["weighted_contribution"], "10.6875");
    assert_eq!(weights_val["hse"]["weighted_contribution"], "10.5211");
    assert_eq!(weights_val["five_s"]["weighted_contribution"], "7.7350");

    let snap_1_id: i64 = db::query!(
        "SELECT id FROM assessment_snapshots WHERE assessment_result_id = {r1.result_id} ORDER BY version_number DESC LIMIT 1"
    )
    .scalar()
    .await?
    .expect("snap 1");
    assert!(verify_snapshot_row(snap_1_id).await?);

    // Historical parity vs PHP HistoricalPerformanceService
    let h1 = sync_employee_history(501, Some(actor.id), false, None).await?;
    assert_eq!(h1.years_count, 3);
    assert_eq!(h1.cumulative_score.as_deref(), Some("85.31"));
    assert_eq!(h1.trend_direction, TrendDirection::Improving);
    assert_eq!(h1.trend_delta.as_deref(), Some("12.16"));

    let h2 = sync_employee_history(502, Some(actor.id), false, None).await?;
    assert_eq!(h2.years_count, 2);
    assert_eq!(h2.cumulative_score.as_deref(), Some("90.40"));
    assert_eq!(h2.trend_direction, TrendDirection::Improving);
    assert_eq!(h2.trend_delta.as_deref(), Some("14.74"));

    // PKWTT 6-rule gate parity vs PHP PermanentRecommendationService
    let rec1 = evaluate_employee_for_period(501, p26, Some(actor.id)).await?;
    let rec2 = evaluate_employee_for_period(502, p26, Some(actor.id)).await?;
    let rec3 = evaluate_employee_for_period(503, p26, Some(actor.id)).await?;
    assert!(rec1.eligibility_passed);
    assert_eq!(rec1.system_recommendation, SystemRecommendation::RecommendPermanent);
    assert_eq!(rec1.score_category, ScoreCategory::Recommended);
    assert!(!rec2.eligibility_passed);
    assert_eq!(rec2.system_recommendation, SystemRecommendation::RecommendWithReview);
    assert_eq!(rec2.score_category, ScoreCategory::PriorityRecommended);
    assert!(!rec3.eligibility_passed);
    assert_eq!(rec3.system_recommendation, SystemRecommendation::BlockedIncompleteData);
    assert_eq!(rec3.score_category, ScoreCategory::PendingData);

    // Peer ranking parity (period + cumulative basis) vs PHP EmployeeRankingService
    let rank_period = rank_peers(
        p26,
        RankFilters {
            department_id: Some(1),
            section_id: None,
            position_id: Some(1),
            tenure_band: None,
            basis: "period".into(),
            search: String::new(),
        },
    )
    .await?;
    assert_eq!(rank_period.peer_count, 2);
    assert_eq!(rank_period.pending_count, 1);
    assert_eq!(rank_period.peer_average.as_deref(), Some("92.71"));
    assert_eq!(rank_period.top_score.as_deref(), Some("95.93"));
    assert_eq!(rank_period.ranked[0].employee_code, "YHSPAR502");
    assert_eq!(rank_period.ranked[0].rank, Some(1));
    assert_eq!(rank_period.ranked[0].ranking_score.as_deref(), Some("95.93"));
    assert_eq!(rank_period.ranked[0].gap_to_average.as_deref(), Some("3.22"));
    assert_eq!(rank_period.ranked[0].percentile.as_deref(), Some("100.00"));
    assert_eq!(rank_period.ranked[1].employee_code, "YHSPAR501");
    assert_eq!(rank_period.ranked[1].rank, Some(2));
    assert_eq!(rank_period.ranked[1].ranking_score.as_deref(), Some("89.49"));
    assert_eq!(rank_period.ranked[1].gap_to_average.as_deref(), Some("-3.22"));
    assert_eq!(rank_period.ranked[1].percentile.as_deref(), Some("50.00"));

    let rank_cum = rank_peers(
        p26,
        RankFilters {
            department_id: Some(1),
            section_id: None,
            position_id: Some(1),
            tenure_band: None,
            basis: "cumulative".into(),
            search: String::new(),
        },
    )
    .await?;
    assert_eq!(rank_cum.peer_average.as_deref(), Some("87.86"));
    assert_eq!(rank_cum.top_score.as_deref(), Some("90.40"));
    assert_eq!(rank_cum.ranked[0].employee_code, "YHSPAR502");
    assert_eq!(rank_cum.ranked[0].ranking_score.as_deref(), Some("90.40"));
    assert_eq!(rank_cum.ranked[0].gap_to_average.as_deref(), Some("2.54"));
    assert_eq!(rank_cum.ranked[0].percentile.as_deref(), Some("100.00"));
    assert_eq!(rank_cum.ranked[1].employee_code, "YHSPAR501");
    assert_eq!(rank_cum.ranked[1].ranking_score.as_deref(), Some("85.31"));
    assert_eq!(rank_cum.ranked[1].gap_to_average.as_deref(), Some("-2.55"));
    assert_eq!(rank_cum.ranked[1].percentile.as_deref(), Some("50.00"));

    Ok(())
}

#[laravel::test]
async fn scoring_progress_dept_scoped_stats_empty_dept_omission_and_reports_filters(
    app: Application,
) -> laravel::Result<()> {
    seed_org_master().await?;
    // Seed an empty active department (0 active employees) — MUST NOT appear in dropdowns.
    db::query!("INSERT INTO departments (id, code, name, is_active) VALUES (99, 'ZERO', 'Departemen Kosong 0', true)")
        .insert()
        .await?;

    seed_employee(5101, "YHS55101", "3205000000005101", "Dina Sewing", "2024-01-10").await?;
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id, position_id, work_location_id, employment_type, employment_status)
         VALUES
            (5102, 'YHS55102', '3205000000005102', 'Eko Cutting Pending', 'L', '2024-02-10', 2, 2, 3, 1, 'pkwt', 'active')"
    )
    .insert()
    .await?;

    let admin = User::factory().create().await?;
    grant_permissions(
        &admin,
        &[
            "scoring.view",
            "scoring.run",
            "kartap.view",
            "kartap.review",
            "ranking.view",
            "reports.view",
        ],
    )
    .await?;

    let eff = NaiveDate::from_ymd_opt(2026, 1, 1).unwrap();
    save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEW-PROG".into(),
            name: "Profil Sewing Progress".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil Sewing Progress",
        Some(admin.id),
        None,
    )
    .await?;

    seed_all_six_sources_complete(5101, admin.id, 1, Some(1)).await?;

    let period_id = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;

    // 1. Run batch calculation with explicit progress_key and verify live JSON progress endpoint
    let progress_key = "prog-test-2026-11";
    app.post("/scoring/calculate")
        .json(json!({
            "period_id": period_id,
            "reason": "Uji progress bar mesin skor",
            "progress_key": progress_key,
        }))
        .acting_as(&admin)
        .await
        .assert_redirect();

    let prog_json: Value = app
        .get(format!("/scoring/progress/{progress_key}"))
        .acting_as(&admin)
        .await
        .assert_ok()
        .json();
    assert_eq!(prog_json["status"], "done");
    assert_eq!(prog_json["percent"], 100);
    assert_eq!(prog_json["total"], 2);
    assert_eq!(prog_json["processed"], 2);
    assert_eq!(prog_json["complete"], 1);
    assert_eq!(prog_json["pending"], 1);

    // 2. Verify /scoring hides empty dept (id=99) and scopes stat cards to department_id=1
    app.get(format!("/scoring?period_id={period_id}&department_id=1"))
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Scoring/Engine")
        .equals("departments.0.name", "Cutting 1")
        .equals("departments.1.name", "Sewing Line 1")
        .missing("departments.2")
        .equals("stats.complete_count", 1)
        .equals("stats.pending_count", 0)
        .equals("stats.snapshots_count", 1);

    // 3. Generate PKWTT recommendations and verify paginated single-query /permanent-recommendations
    generate_for_period(period_id, Some(admin.id), None).await?;
    app.get(format!(
        "/permanent-recommendations?period_id={period_id}&department_id=1"
    ))
    .acting_as(&admin)
    .await
    .assert_ok()
    .assert_inertia()
    .component("Scoring/PermanentRecommendations")
    .equals("departments.0.name", "Cutting 1")
    .equals("departments.1.name", "Sewing Line 1")
    .missing("departments.2")
    .equals("page", 1)
    .equals("lastPage", 1)
    .equals("total", 1)
    .equals("rows.0.employee_code", "YHS55101");

    // 4. Verify /reports hides empty dept, scopes eligible_count & snapshot_count to department_id,
    //    and populates selectedEmployeeLabel when employee_id is given.
    app.get(format!(
        "/reports?period_id={period_id}&department_id=1&employee_id=5101"
    ))
    .acting_as(&admin)
    .await
    .assert_ok()
    .assert_inertia()
    .component("Reports/Center")
    .equals("departments.0.name", "Cutting 1")
    .equals("departments.1.name", "Sewing Line 1")
    .missing("departments.2")
    .equals("stats.complete_count", 1)
    .equals("stats.pending_count", 0)
    .equals("stats.eligible_count", 1)
    .equals("stats.snapshot_count", 1)
    .equals("selectedEmployeeLabel", "Dina Sewing (YHS55101)");

    Ok(())
}

#[laravel::test]
async fn zero_weight_hse_and_five_s_completes_scoring_and_async_batch_executes_without_timeout(
    app: Application,
) -> laravel::Result<()> {
    seed_org_master().await?;
    seed_employee(
        5201,
        "YHS55201",
        "3205000000005201",
        "Siti Sewing Zero HSE5R",
        "2024-01-10",
    )
    .await?;

    let admin = User::factory().create().await?;
    grant_permissions(&admin, &["scoring.view", "scoring.run", "periods.manage"]).await?;

    let eff = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let prof_id = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEW-ZERO-H5".into(),
            name: "Profil Sewing Tanpa HSE & 5R".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil Sewing 0% HSE & 5R",
        Some(admin.id),
        None,
    )
    .await?;

    // Set HRD 30%, Production 35%, QC 20%, IE 15%, HSE 0%, 5R 0% (even passing is_required=true for 0% MUST normalize to false!).
    let mut weights = HashMap::new();
    weights.insert(
        AssessmentSource::Hrd,
        SourceWeightInput {
            weight_pct: "30.00".into(),
            is_required: true,
        },
    );
    weights.insert(
        AssessmentSource::Production,
        SourceWeightInput {
            weight_pct: "35.00".into(),
            is_required: true,
        },
    );
    weights.insert(
        AssessmentSource::Qc,
        SourceWeightInput {
            weight_pct: "20.00".into(),
            is_required: true,
        },
    );
    weights.insert(
        AssessmentSource::Ie,
        SourceWeightInput {
            weight_pct: "15.00".into(),
            is_required: true,
        },
    );
    weights.insert(
        AssessmentSource::Hse,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: true,
        },
    );
    weights.insert(
        AssessmentSource::FiveS,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: true,
        },
    );
    update_source_weights(prof_id, &weights, eff, "Nolkan bobot HSE & 5R", Some(admin.id), None).await?;

    // Seed ONLY HRD, Production, QC, and IE — intentionally ZERO HSE and ZERO 5R data!
    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();
    let d06 = NaiveDate::from_ymd_opt(2026, 11, 6).unwrap();
    seed_perfect_hrd(5201, "2024-01-10").await?;
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-ZH5".into()),
            record_date: d05,
            target_output: 1000,
            actual_output: 1000,
            standard_manpower: 20,
            actual_manpower: 20,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        admin.id,
        None,
    )
    .await?;
    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-ZH5".into()),
            inspection_date: d05,
            stage: "final_aql".into(),
            inspection_qty: 500,
            defect_qty: 0,
            rework_qty: 0,
            defect_category_id: None,
            notes: None,
        },
        admin.id,
        None,
    )
    .await?;
    let cat_id = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            code: "SK-ZH5".into(),
            name: "Single Needle".into(),
            skill_type: "machine".into(),
            department_id: Some(1),
            section_id: None,
            description: None,
            is_active: true,
            notes: None,
        },
        admin.id,
        None,
    )
    .await?;
    let sa_id = ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 5201,
            skill_category_id: cat_id,
            assessment_date: d06,
            new_level: 4,
            evidence_notes: Some("Verified L4".into()),
            verification_notes: None,
            notes: None,
            auto_verify: false,
            evidence: None,
        },
        admin.id,
        None,
    )
    .await?;
    ie::verify_skill_assessment(sa_id, "verified", "OK", admin.id, None).await?;

    let period_id = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;

    // Trigger non-blocking async batch execution (never times out with 503!)
    let progress_key = "async-zero-h5-2026-11";
    app.post("/scoring/calculate")
        .json(json!({
            "period_id": period_id,
            "reason": "Uji async batch dengan HSE 0% dan 5R 0%",
            "progress_key": progress_key,
            "async_mode": true,
        }))
        .acting_as(&admin)
        .await
        .assert_redirect();

    // Poll until background Tokio task finishes
    let mut final_prog: Option<Value> = None;
    for _ in 0..80 {
        let p: Value = app
            .get(format!("/scoring/progress/{progress_key}"))
            .acting_as(&admin)
            .await
            .assert_ok()
            .json();
        if p.get("status").and_then(|s| s.as_str()) == Some("done") {
            final_prog = Some(p);
            break;
        }
        tokio::time::sleep(std::time::Duration::from_millis(50)).await;
    }

    let done = final_prog.expect("async scoring job should reach done status");
    assert_eq!(done["percent"], 100);
    assert_eq!(done["total"], 1);
    assert_eq!(done["complete"], 1);
    assert_eq!(done["pending"], 0);

    // Verify stored result is COMPLETE with non-null final_score, while 0%-weight HSE & 5R are NOT evaluated (NULL)!
    let row = db::query!(
        "SELECT completeness_status,
                CAST(final_score AS text) AS fs,
                CAST(hse_score AS text) AS hs,
                CAST(five_s_score AS text) AS f5s,
                applied_weights_json
         FROM assessment_results
         WHERE employee_id = 5201 AND assessment_period_id = {period_id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .expect("result row");
    assert_eq!(row.try_get::<String>("completeness_status")?, "complete");
    assert!(row.try_get::<Option<String>>("fs")?.is_some());
    assert_eq!(
        row.try_get::<Option<String>>("hs")?,
        None,
        "0%-weight HSE must not be scored"
    );
    assert_eq!(
        row.try_get::<Option<String>>("f5s")?,
        None,
        "0%-weight 5R must not be scored"
    );
    let weights_v: Value = row.try_get("applied_weights_json")?;
    assert_eq!(weights_v["hse"]["not_evaluated"], true);
    assert_eq!(weights_v["five_s"]["not_evaluated"], true);

    // GET /scoring exposes source_weights & period results_count so UI renders 0% badge cleanly
    app.get(format!("/scoring?period_id={period_id}"))
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Scoring/Engine")
        .equals("periods.0.results_count", 1)
        .equals("rows.0.source_weights.hse", "0.00")
        .equals("rows.0.source_weights.five_s", "0.00")
        .missing("rows.1");

    // Period management: update open period succeeds; deleting non-empty period is rejected; deleting empty period succeeds
    app.post(format!("/periods/{period_id}/update"))
        .json(json!({
            "name": "November 2026 (Revisi)",
            "period_type": "monthly",
            "start_date": "2026-11-01",
            "end_date": "2026-11-30",
        }))
        .acting_as(&admin)
        .await
        .assert_redirect();
    let updated_name: String = db::query!("SELECT name FROM assessment_periods WHERE id = {period_id}")
        .scalar()
        .await?
        .expect("updated period name");
    assert_eq!(updated_name, "November 2026 (Revisi)");

    // Non-empty period (has snapshots & results) cannot be deleted
    app.post(format!("/periods/{period_id}/delete"))
        .json(json!({}))
        .acting_as(&admin)
        .await
        .assert_status(422);
    let still_exists: i64 = db::query!("SELECT COUNT(*) FROM assessment_periods WHERE id = {period_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    assert_eq!(still_exists, 1, "period with results/snapshots must remain protected");

    // Empty open period CAN be deleted cleanly
    let empty_pid = create_period(
        "PER-2027-01",
        "Januari 2027 Kosong",
        "monthly",
        NaiveDate::from_ymd_opt(2027, 1, 1).unwrap(),
        NaiveDate::from_ymd_opt(2027, 1, 31).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;
    app.post(format!("/periods/{empty_pid}/delete"))
        .acting_as(&admin)
        .await
        .assert_redirect();
    let empty_left: i64 = db::query!("SELECT COUNT(*) FROM assessment_periods WHERE id = {empty_pid}")
        .scalar()
        .await?
        .unwrap_or(0);
    assert_eq!(empty_left, 0, "empty open period must be deleted");

    Ok(())
}

#[laravel::test]
async fn scoring_detects_future_effective_weights_and_one_click_apply_recalculates_period(
    app: Application,
) -> laravel::Result<()> {
    seed_org_master().await?;
    seed_employee(5211, "YHS55211", "3205000000005211", "Basri Sewing Nov", "2024-01-10").await?;

    let admin = User::factory().create().await?;
    grant_permissions(&admin, &["scoring.view", "scoring.run", "kpi.manage"]).await?;

    // v1 (effective 2023-01-01): HSE 10% & 5R 10% (required)
    let prof_id = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEW-FUTURE".into(),
            name: "Profil Sewing Future v2".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "production_sewing".into(),
            description: None,
            effective_date: NaiveDate::from_ymd_opt(2023, 1, 1).unwrap(),
            is_active: true,
        },
        "v1 default",
        Some(admin.id),
        None,
    )
    .await?;

    // v2 (effective 2026-12-04 — AFTER November end_date 2026-11-30): HSE 0% & 5R 0%
    let mut w_v2 = HashMap::new();
    w_v2.insert(
        AssessmentSource::Hrd,
        SourceWeightInput {
            weight_pct: "30.00".into(),
            is_required: true,
        },
    );
    w_v2.insert(
        AssessmentSource::Production,
        SourceWeightInput {
            weight_pct: "35.00".into(),
            is_required: true,
        },
    );
    w_v2.insert(
        AssessmentSource::Qc,
        SourceWeightInput {
            weight_pct: "20.00".into(),
            is_required: true,
        },
    );
    w_v2.insert(
        AssessmentSource::Ie,
        SourceWeightInput {
            weight_pct: "15.00".into(),
            is_required: true,
        },
    );
    w_v2.insert(
        AssessmentSource::Hse,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: false,
        },
    );
    w_v2.insert(
        AssessmentSource::FiveS,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: false,
        },
    );
    let v2 = update_source_weights(
        prof_id,
        &w_v2,
        NaiveDate::from_ymd_opt(2026, 12, 4).unwrap(),
        "Nolkan HSE & 5R dengan tanggal efektif default Desember",
        Some(admin.id),
        None,
    )
    .await?;
    assert_eq!(v2, 2);

    // Seed HRD + Prod + QC + IE complete for November 2026 (NO HSE, NO 5R)
    db::query!(
        "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
         VALUES (5211, '2026-11-05', 480, 60, true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, clock_in, clock_out, late_minutes, actual_work_minutes, status)
         VALUES (5211, '2026-11-05', '07:20:00', '16:30:00', 0, 480, 'present')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title)
         VALUES (5211, 'ktp', 'KTP'), (5211, 'kk', 'KK'), (5211, 'ijazah', 'Ijazah'), (5211, 'pkwt', 'PKWT')"
    )
    .insert()
    .await?;
    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-FUT".into()),
            record_date: d05,
            target_output: 1000,
            actual_output: 1000,
            standard_manpower: 20,
            actual_manpower: 20,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        admin.id,
        None,
    )
    .await?;
    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-FUT".into()),
            inspection_date: d05,
            stage: "final_aql".into(),
            inspection_qty: 500,
            defect_qty: 0,
            rework_qty: 0,
            defect_category_id: None,
            notes: None,
        },
        admin.id,
        None,
    )
    .await?;
    let cat_id = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            code: "SK-FUT".into(),
            name: "Single Needle".into(),
            skill_type: "machine".into(),
            department_id: Some(1),
            section_id: None,
            description: None,
            is_active: true,
            notes: None,
        },
        admin.id,
        None,
    )
    .await?;
    let sa_id = ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 5211,
            skill_category_id: cat_id,
            assessment_date: d05,
            new_level: 4,
            evidence_notes: None,
            verification_notes: None,
            notes: None,
            auto_verify: true,
            evidence: None,
        },
        admin.id,
        None,
    )
    .await?;
    let _ = sa_id;

    let nov_pid = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;

    // Initial calculation uses v1 (effective 2023-01-01) -> PENDING because HSE & 5R missing
    calculate_period(nov_pid, Some(admin.id), "Kalkulasi awal v1", None).await?;
    app.get(format!("/scoring?period_id={nov_pid}"))
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Scoring/Engine")
        .equals("rows.0.completeness_status", "pending_assessment")
        .equals("rows.0.applied_weight_version", 1)
        .equals("pendingEffectiveWeights.0.profile_code", "KPI-SEW-FUTURE")
        .equals("pendingEffectiveWeights.0.latest_version", 2)
        .equals("pendingEffectiveWeights.0.applied_version", 1);

    // 1-click apply latest weights (publishes immutable v3 effective 2026-11-01 + recalculates)
    app.post("/scoring/apply-latest-weights")
        .json(json!({
            "period_id": nov_pid,
            "profile_id": prof_id,
            "async_mode": false,
        }))
        .acting_as(&admin)
        .await
        .assert_redirect();

    // Now period is COMPLETE with v3, HSE & 5R = 0.00% (NULL scores), and warning banner disappears!
    app.get(format!("/scoring?period_id={nov_pid}"))
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Scoring/Engine")
        .equals("rows.0.completeness_status", "complete")
        .equals("rows.0.applied_weight_version", 3)
        .equals("rows.0.source_weights.hse", "0.00")
        .equals("rows.0.source_weights.five_s", "0.00")
        .missing("pendingEffectiveWeights.0");

    Ok(())
}
