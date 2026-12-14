use std::collections::HashMap;

use chrono::NaiveDate;
use laravel::db;
use laravel::testing::prelude::*;
use serde_json::Value;

use app::governance::{create_period, lock_period, unlock_period};
use app::kpi::runtime::resolve_profile_for_employee;
use app::kpi::{AssessmentSource, ProfilePayload, SourceWeightInput, save_profile, update_source_weights};
use app::models::{SPATIE_USER_MODEL_TYPE, User};
use app::operations::production::RecordLineProductionPayload;
use app::operations::qc::RecordLineQcPayload;
use app::operations::{production, qc};
use app::scoring::engine::{
    archive_verified_historical_result, calculate_period, preview_profile_weight_recalculation,
    recalculate_profile_weights, verify_snapshot_row,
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

async fn seed_two_departments_and_profiles(actor_id: i64) -> laravel::Result<(i64, i64)> {
    db::query!(
        "INSERT INTO departments (id, code, name, is_active) VALUES
           (1, 'SEW-1', 'Sewing Line 1', true),
           (2, 'CUT-1', 'Cutting 1', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO sections (id, department_id, code, name, is_active) VALUES
           (1, 1, 'S-SEW', 'Section Sewing', true),
           (2, 2, 'S-CUT', 'Section Cutting', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active) VALUES
           (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'sewing', true),
           (2, 2, 'OP-CUT', 'Operator Cutting', 1, 'cutting', true)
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

    let base_eff = NaiveDate::from_ymd_opt(2026, 1, 1).unwrap();
    let sew_profile_id = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEWING".into(),
            name: "Profil KPI Sewing".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: Some("Profil produksi sewing".into()),
            effective_date: base_eff,
            is_active: true,
        },
        "Init KPI Sewing",
        Some(actor_id),
        None,
    )
    .await?;

    let cut_profile_id = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-CUTTING".into(),
            name: "Profil KPI Cutting".into(),
            department_id: Some(2),
            section_id: None,
            position_id: None,
            job_family: "cutting".into(),
            description: Some("Profil produksi cutting".into()),
            effective_date: base_eff,
            is_active: true,
        },
        "Init KPI Cutting",
        Some(actor_id),
        None,
    )
    .await?;

    Ok((sew_profile_id, cut_profile_id))
}

fn make_three_source_weights(hrd: &str, prod: &str, qc: &str) -> HashMap<AssessmentSource, SourceWeightInput> {
    let mut map = HashMap::new();
    map.insert(
        AssessmentSource::Hrd,
        SourceWeightInput {
            weight_pct: hrd.into(),
            is_required: true,
        },
    );
    map.insert(
        AssessmentSource::Production,
        SourceWeightInput {
            weight_pct: prod.into(),
            is_required: true,
        },
    );
    map.insert(
        AssessmentSource::Qc,
        SourceWeightInput {
            weight_pct: qc.into(),
            is_required: true,
        },
    );
    map.insert(
        AssessmentSource::Ie,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: false,
        },
    );
    map.insert(
        AssessmentSource::Hse,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: false,
        },
    );
    map.insert(
        AssessmentSource::FiveS,
        SourceWeightInput {
            weight_pct: "0.00".into(),
            is_required: false,
        },
    );
    map
}

/// Seed deterministic HRD=80.00, Production=100.00, QC=90.00 for an employee on a specific month.
/// - HRD = 80.00: ATT=100 (25), PNC=100 (20), DSP=75 via 5x Coaching (-25, 0 REG) (15),
///   REG=100 (10), TRN=0 via 1 uncompleted mandatory training (0), ADM=0 via 0 docs (0), WHC=100 (10).
///   Weighted sum = 25 + 20 + 15 + 10 + 0 + 0 + 10 = 80.00.
/// - Production = 100.00: target 500 / actual 500, standard mp 20 / actual mp 20.
/// - QC = 90.00: inspected 1000, defect 0 (QC-DEF=100*50%=50, QC-FPY=100*30%=30), rework 50 (5%*10=50 -> QC-RWK=50*20%=10).
async fn seed_deterministic_80_100_90(
    emp_id: i64,
    dept_id: i64,
    year: i32,
    month: u32,
    actor_id: i64,
) -> laravel::Result<()> {
    for day in 2..=6_u32 {
        let d = format!("{year:04}-{month:02}-{day:02}");
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES ({emp_id}, CAST({d} AS date), 480, 60, true)
             ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES ({emp_id}, CAST({d} AS date), 'present', 0, 480)
             ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;

        let rec_date = NaiveDate::from_ymd_opt(year, month, day).unwrap();
        production::record_line_production(
            RecordLineProductionPayload {
                department_id: dept_id,
                section_id: None,
                production_order_id: None,
                style_code: Some("STY-DET".into()),
                record_date: rec_date,
                target_output: 500,
                actual_output: 500,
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
    }

    // 10x Coaching (-50 DSP -> DSP = 50.00 -> -10.00 weighted) + 0 training (-10.00 weighted) => HRD = 80.00
    let existing_disc: i64 = db::query!("SELECT COUNT(*) FROM disciplinary_records WHERE employee_id = {emp_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if existing_disc == 0 {
        for i in 1..=10_u32 {
            let num = format!("COACH-{emp_id}-{i}");
            db::query!(
                "INSERT INTO disciplinary_records
                    (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
                 VALUES ({emp_id}, 'coaching', {num}, '2026-01-10', '2026-07-10', 'Disiplin', 'Coaching deterministik', 'active')"
            )
            .insert()
            .await?;
        }
    }

    // 1 assigned (not completed) mandatory training -> HRD-TRN = 0.00
    let existing_trn: i64 = db::query!("SELECT COUNT(*) FROM training_records WHERE employee_id = {emp_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if existing_trn == 0 {
        let tcode = format!("TRN-DET-{emp_id}");
        db::query!(
            "INSERT INTO training_records
                (employee_id, training_code, training_name, category, training_tier, scheduled_date, is_mandatory, completion_status)
             VALUES ({emp_id}, {tcode}, 'SOP Wajib', 'sop', 'mandatory', '2026-01-15', true, 'assigned')"
        )
        .insert()
        .await?;
    }

    // Line QC on day 2: 1000 inspected, 0 defect, 50 rework -> QC = 90.00
    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: dept_id,
            section_id: None,
            production_order_id: None,
            style_code: Some("STY-DET".into()),
            inspection_date: NaiveDate::from_ymd_opt(year, month, 2).unwrap(),
            stage: "endline".into(),
            inspection_qty: 1000,
            defect_qty: 0,
            rework_qty: 50,
            defect_category_id: None,
            notes: None,
        },
        actor_id,
        None,
    )
    .await?;

    Ok(())
}

/// Covers Section 5.1 requirements #1–#10, #16 (profile isolation), #18 (double submit), and RBAC (`kpi.manage` + `scoring.run`).
#[laravel::test]
async fn confirm_flow_updates_final_score_preserves_sources_snapshots_isolates_profiles_and_prevents_double_submit(
    app: Application,
) -> laravel::Result<()> {
    let full_admin = User::factory().create().await?;
    let kpi_only_user = User::factory().create().await?;
    grant_permissions(&full_admin, &["kpi.view", "kpi.manage", "scoring.run"]).await?;
    grant_permissions(&kpi_only_user, &["kpi.view", "kpi.manage"]).await?;

    let (sew_pid, cut_pid) = seed_two_departments_and_profiles(full_admin.id).await?;

    // Publish v2 on both profiles effective 2026-11-01: HRD=50%, Production=30%, QC=20%
    let eff_nov = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let old_w = make_three_source_weights("50.00", "30.00", "20.00");
    let sew_v2 = update_source_weights(
        sew_pid,
        &old_w,
        eff_nov,
        "Bobot awal 50/30/20",
        Some(full_admin.id),
        None,
    )
    .await?;
    let cut_v2 = update_source_weights(
        cut_pid,
        &old_w,
        eff_nov,
        "Bobot awal cutting 50/30/20",
        Some(full_admin.id),
        None,
    )
    .await?;
    assert_eq!(sew_v2, 2);
    assert_eq!(cut_v2, 2);

    // Seed Employee 101 (Sewing -> KPI-SEWING) and Employee 201 (Cutting -> KPI-CUTTING)
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            (101, 'YHSW101', '3201000000000101', 'Operator Sewing Det', 'P', '2025-01-01', 1, 1, 1, 'pkwt', 1, 'active'),
            (201, 'YHSW201', '3201000000000201', 'Operator Cutting Det', 'L', '2025-01-01', 2, 2, 2, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    seed_deterministic_80_100_90(101, 1, 2026, 11, full_admin.id).await?;
    seed_deterministic_80_100_90(201, 2, 2026, 11, full_admin.id).await?;

    let p_nov = create_period(
        "2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(full_admin.id),
        None,
    )
    .await?;

    // Baseline calculation under v2 (50/30/20): 80*0.50 + 100*0.30 + 90*0.20 = 88.00
    let calc_sum = calculate_period(p_nov, Some(full_admin.id), "Kalkulasi awal", None).await?;
    assert_eq!(calc_sum.total_processed, 2);
    assert_eq!(calc_sum.complete_count, 2);

    let r101_before = db::query!(
        "SELECT CAST(hrd_score AS text) AS h, CAST(production_score AS text) AS p,
                CAST(qc_score AS text) AS q, CAST(final_score AS text) AS f,
                calculation_run_id, CAST(applied_weights_json AS text) AS wj
         FROM assessment_results WHERE employee_id = 101 AND assessment_period_id = {p_nov}"
    )
    .select_one()
    .await?
    .expect("emp 101 result");
    assert_eq!(r101_before.try_get::<String>("h")?, "80.0000");
    assert_eq!(r101_before.try_get::<String>("p")?, "100.0000");
    assert_eq!(r101_before.try_get::<String>("q")?, "90.0000");
    assert_eq!(r101_before.try_get::<String>("f")?, "88.0000");

    let r201_before = db::query!(
        "SELECT CAST(final_score AS text) AS f, calculation_run_id
         FROM assessment_results WHERE employee_id = 201 AND assessment_period_id = {p_nov}"
    )
    .select_one()
    .await?
    .expect("emp 201 result");
    let cut_run_before: String = r201_before.try_get("calculation_run_id")?;
    assert_eq!(r201_before.try_get::<String>("f")?, "88.0000");

    let snap101_v1_id: i64 = db::query!(
        "SELECT id FROM assessment_snapshots
         WHERE employee_id = 101 AND assessment_period_id = {p_nov} AND version_number = 1"
    )
    .scalar()
    .await?
    .expect("snap v1");
    assert!(verify_snapshot_row(snap101_v1_id).await?);

    // #1, #2, #3: Publish new weights v3 (HRD=20%, Production=50%, QC=30%) via HTTP handler.
    // Exact expected weighted final score under v3: 80*0.20 + 100*0.50 + 90*0.30 = 16 + 50 + 27 = 93.00.
    let weight_rows_before: i64 =
        db::query!("SELECT COUNT(*) FROM assessment_weights WHERE assessment_profile_id = {sew_pid}")
            .scalar()
            .await?
            .unwrap_or(0);

    app.post(format!("/kpi/profiles/{sew_pid}/weights"))
        .acting_as(&full_admin)
        .form([
            ("effective_date", "2026-11-01"),
            ("change_notes", "Prioritaskan produksi 50% dan QC 30%"),
            ("hrd_weight", "20.00"),
            ("hrd_required", "true"),
            ("production_weight", "50.00"),
            ("production_required", "true"),
            ("qc_weight", "30.00"),
            ("qc_required", "true"),
            ("ie_weight", "0.00"),
            ("ie_required", "false"),
            ("hse_weight", "0.00"),
            ("hse_required", "false"),
            ("five_s_weight", "0.00"),
            ("five_s_required", "false"),
        ])
        .await
        .assert_redirect();

    // #2: Old weight versions remain intact (+6 new rows for v3)
    let weight_rows_after: i64 =
        db::query!("SELECT COUNT(*) FROM assessment_weights WHERE assessment_profile_id = {sew_pid}")
            .scalar()
            .await?
            .unwrap_or(0);
    assert_eq!(weight_rows_after, weight_rows_before + 6);

    // #3 & #4: BEFORE confirmation (or when admin clicks Cancel without submitting),
    // published v3 remains saved, while assessment_results & snapshots stay completely UNCHANGED!
    let f101_unconfirmed: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results
         WHERE employee_id = 101 AND assessment_period_id = {p_nov}"
    )
    .scalar()
    .await?
    .expect("f101");
    assert_eq!(f101_unconfirmed, "88.0000");

    let snap_cnt_unconfirmed: i64 = db::query!(
        "SELECT COUNT(*) FROM assessment_snapshots
         WHERE employee_id = 101 AND assessment_period_id = {p_nov}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(snap_cnt_unconfirmed, 1);

    // Fetch preview via HTTP JSON endpoint
    let preview_resp = app
        .get(format!("/kpi/profiles/{sew_pid}/weights/recalculate-preview"))
        .acting_as(&full_admin)
        .await;
    preview_resp.assert_ok();
    let preview_json: Value = preview_resp.json();
    assert_eq!(preview_json["profile_code"], "KPI-SEWING");
    assert_eq!(preview_json["weight_version"], 3);
    assert_eq!(preview_json["recalculable_periods_count"], 1);
    assert_eq!(preview_json["total_affected_employees"], 1); // ONLY Emp 101, NOT Emp 201 (Cutting)!
    let token = preview_json["confirmation_token"].as_str().expect("token").to_string();

    // RBAC guard: user with `kpi.manage` but WITHOUT `scoring.run` MUST receive 403 Forbidden
    app.post(format!("/kpi/profiles/{sew_pid}/weights/recalculate"))
        .acting_as(&kpi_only_user)
        .form([
            ("expected_version", "3"),
            ("period_ids_json", &format!("[{p_nov}]")),
            ("confirmation_token", &token),
            ("reason", "Coba tanpa scoring.run"),
        ])
        .await
        .assert_forbidden();

    // #5–#10 & #16: Admin approves recalculation via HTTP CONFIRM endpoint
    app.post(format!("/kpi/profiles/{sew_pid}/weights/recalculate"))
        .acting_as(&full_admin)
        .form([
            ("expected_version", "3"),
            ("period_ids_json", &format!("[{p_nov}]")),
            ("confirmation_token", &token),
            ("reason", "Persetujuan admin ubah bobot sewing v3"),
        ])
        .await
        .assert_redirect();

    // #6, #7, #8: Emp 101 final_score updates to 93.0000; source scores stay 80 / 100 / 90; applied_weights_json shows v3
    let r101_after = db::query!(
        "SELECT CAST(hrd_score AS text) AS h, CAST(production_score AS text) AS p,
                CAST(qc_score AS text) AS q, CAST(final_score AS text) AS f,
                CAST(applied_weights_json AS text) AS wj
         FROM assessment_results WHERE employee_id = 101 AND assessment_period_id = {p_nov}"
    )
    .select_one()
    .await?
    .expect("emp 101 updated");
    assert_eq!(r101_after.try_get::<String>("h")?, "80.0000");
    assert_eq!(r101_after.try_get::<String>("p")?, "100.0000");
    assert_eq!(r101_after.try_get::<String>("q")?, "90.0000");
    assert_eq!(r101_after.try_get::<String>("f")?, "93.0000");

    let wj_after: Value = serde_json::from_str(&r101_after.try_get::<String>("wj")?)?;
    assert_eq!(wj_after["hrd"]["weight_pct"], "20.00");
    assert_eq!(wj_after["hrd"]["version"], 3);
    assert_eq!(wj_after["production"]["weight_pct"], "50.00");
    assert_eq!(wj_after["production"]["version"], 3);
    assert_eq!(wj_after["qc"]["weight_pct"], "30.00");
    assert_eq!(wj_after["qc"]["version"], 3);

    // #9 & #10: New snapshot v2 created with valid hash, AND old snapshot v1 remains 100% intact & hash-valid!
    let snap101_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM assessment_snapshots
         WHERE employee_id = 101 AND assessment_period_id = {p_nov}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(snap101_cnt, 2);

    let snap101_v1_score: String =
        db::query!("SELECT CAST(final_score_snapshot AS text) FROM assessment_snapshots WHERE id = {snap101_v1_id}")
            .scalar()
            .await?
            .expect("v1 score");
    assert_eq!(snap101_v1_score, "88.0000");
    assert!(verify_snapshot_row(snap101_v1_id).await?);

    let snap101_v2 = db::query!(
        "SELECT id, CAST(final_score_snapshot AS text) AS fs
         FROM assessment_snapshots
         WHERE employee_id = 101 AND assessment_period_id = {p_nov} AND version_number = 2"
    )
    .select_one()
    .await?
    .expect("v2 snap");
    assert_eq!(snap101_v2.try_get::<String>("fs")?, "93.0000");
    assert!(verify_snapshot_row(snap101_v2.try_get::<i64>("id")?).await?);

    // #16: Employee 201 (KPI-CUTTING) was NOT recalculated at all!
    let r201_after = db::query!(
        "SELECT CAST(final_score AS text) AS f, calculation_run_id
         FROM assessment_results WHERE employee_id = 201 AND assessment_period_id = {p_nov}"
    )
    .select_one()
    .await?
    .expect("emp 201 result");
    assert_eq!(r201_after.try_get::<String>("f")?, "88.0000");
    assert_eq!(r201_after.try_get::<String>("calculation_run_id")?, cut_run_before);
    let snap201_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM assessment_snapshots
         WHERE employee_id = 201 AND assessment_period_id = {p_nov}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(snap201_cnt, 1);

    // Audit trail contains all 3 events: published, approved, completed
    for action in [
        "kpi_weights_version_published",
        "kpi_weight_recalculation_approved",
        "kpi_weight_recalculation_completed",
    ] {
        let cnt: i64 =
            db::query!("SELECT COUNT(*) FROM audit_logs WHERE action = {action} AND auditable_id = {sew_pid}")
                .scalar()
                .await?
                .unwrap_or(0);
        assert!(cnt >= 1, "expected audit log action '{action}' to be recorded");
    }

    // #18: Double submission with same confirmation_token is rejected and creates NO duplicate snapshot
    let dup_err = recalculate_profile_weights(
        sew_pid,
        3,
        &[p_nov],
        &token,
        Some(full_admin.id),
        "Duplicate click",
        None,
    )
    .await;
    assert!(dup_err.is_err(), "duplicate confirmation_token must be rejected");
    let snap101_cnt_after_dup: i64 = db::query!(
        "SELECT COUNT(*) FROM assessment_snapshots
         WHERE employee_id = 101 AND assessment_period_id = {p_nov}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(snap101_cnt_after_dup, 2);

    Ok(())
}

/// Covers Section 5.1 requirements #11 (locked rejected), #12 (reopened allowed), #13 & #14 (effective date boundary),
/// #15 (backdated effective date selects ORDER BY effective_date DESC, version DESC LIMIT 1), #16 (historical movements),
/// and #17 (stale version rejected).
#[laravel::test]
async fn effective_date_backdating_locked_reopened_stale_version_and_historical_movements(
    _app: Application,
) -> laravel::Result<()> {
    let admin = User::factory().create().await?;
    let (sew_pid, cut_pid) = seed_two_departments_and_profiles(admin.id).await?;

    // Baseline v1 effective 2026-01-01 (already created by save_profile); now publish:
    // - v2 effective 2026-01-01: 50/30/20 (score 88.00)
    // - v3 effective 2026-12-01: 40/40/20 (80*0.4 + 100*0.4 + 90*0.2 = 90.00)
    // - v4 effective 2026-06-01 (BACKDATED!): 30/40/30 (80*0.3 + 100*0.4 + 90*0.3 = 91.00)
    let w_50_30_20 = make_three_source_weights("50.00", "30.00", "20.00");
    let w_40_40_20 = make_three_source_weights("40.00", "40.00", "20.00");
    let w_30_40_30 = make_three_source_weights("30.00", "40.00", "30.00");

    let v2 = update_source_weights(
        sew_pid,
        &w_50_30_20,
        NaiveDate::from_ymd_opt(2026, 1, 1).unwrap(),
        "v2 Jan 2026",
        Some(admin.id),
        None,
    )
    .await?;
    assert_eq!(v2, 2);
    update_source_weights(
        cut_pid,
        &w_50_30_20,
        NaiveDate::from_ymd_opt(2026, 1, 1).unwrap(),
        "Cutting v2",
        Some(admin.id),
        None,
    )
    .await?;

    let v3 = update_source_weights(
        sew_pid,
        &w_40_40_20,
        NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
        "v3 Dec 2026",
        Some(admin.id),
        None,
    )
    .await?;
    assert_eq!(v3, 3);

    // Employee 301: historically in Dept 1 (Sewing) from Jan 1 to Sep 30, moved to Dept 2 (Cutting) Oct 1!
    // Current employees row already reflects Dept 2 (Cutting).
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            (301, 'YHSW301', '3201000000000301', 'Mutasi Sewing ke Cutting', 'P', '2025-01-01', 2, 2, 2, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_movements
            (employee_id, movement_type, effective_date, end_date,
             from_department_id, to_department_id, from_section_id, to_section_id,
             from_position_id, to_position_id, reason)
         VALUES
            (301, 'transfer', '2026-01-01', '2026-09-30', 1, 1, 1, 1, 1, 1, 'Penempatan Sewing Jan-Sep'),
            (301, 'transfer', '2026-10-01', NULL, 1, 2, 1, 2, 1, 2, 'Mutasi ke Cutting Okt')"
    )
    .insert()
    .await?;

    // Verify historical profile resolution honors employee_movements at as_of_date
    let prof_jul = resolve_profile_for_employee(301, NaiveDate::from_ymd_opt(2026, 7, 31).unwrap())
        .await?
        .expect("jul profile");
    let prof_dec = resolve_profile_for_employee(301, NaiveDate::from_ymd_opt(2026, 12, 31).unwrap())
        .await?
        .expect("dec profile");
    assert_eq!(prof_jul.code, "KPI-SEWING");
    assert_eq!(prof_dec.code, "KPI-CUTTING");

    // Also Employee 302 who stays in Dept 1 (Sewing) all year
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            (302, 'YHSW302', '3201000000000302', 'Tetap Sewing', 'P', '2025-01-01', 1, 1, 1, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    // Seed Mar, Jul, Dec data
    seed_deterministic_80_100_90(301, 1, 2026, 3, admin.id).await?;
    seed_deterministic_80_100_90(302, 1, 2026, 3, admin.id).await?;
    seed_deterministic_80_100_90(301, 1, 2026, 7, admin.id).await?;
    seed_deterministic_80_100_90(302, 1, 2026, 7, admin.id).await?;
    seed_deterministic_80_100_90(301, 2, 2026, 12, admin.id).await?;
    seed_deterministic_80_100_90(302, 1, 2026, 12, admin.id).await?;

    let p_mar = create_period(
        "2026-03",
        "Maret 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 3, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 3, 31).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;
    let p_jul = create_period(
        "2026-07",
        "Juli 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 7, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 7, 31).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;
    let p_dec = create_period(
        "2026-12",
        "Desember 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 12, 31).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;

    calculate_period(p_mar, Some(admin.id), "Init Mar", None).await?;
    calculate_period(p_jul, Some(admin.id), "Init Jul", None).await?;
    calculate_period(p_dec, Some(admin.id), "Init Dec", None).await?;

    // Check baseline: Mar=88 (v2), Jul=88 (v2), Dec for Emp 302 = 90.00 (v3: 40/40/20)
    let f302_dec_before: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results WHERE employee_id = 302 AND assessment_period_id = {p_dec}"
    )
    .scalar()
    .await?
    .expect("dec 302");
    assert_eq!(f302_dec_before, "90.0000");

    // Lock July 2026 formally
    lock_period(p_jul, "Kunci Juli 2026", Some(admin.id), None).await?;

    // Now publish BACKDATED v4 effective 2026-06-01 (30/40/30 -> 91.00)!
    // - 2026-03 ends 2026-03-31 < 2026-06-01 -> MUST NOT be governed by v4 (#13)
    // - 2026-07 ends 2026-07-31 >= 2026-06-01 and < 2026-12-01 -> governed by v4 (#14 & #15), currently LOCKED (#11)
    // - 2026-12 ends 2026-12-31 >= 2026-12-01 -> still governed by v3 (2026-12-01 > 2026-06-01), NOT v4! (#15)
    let v4 = update_source_weights(
        sew_pid,
        &w_30_40_30,
        NaiveDate::from_ymd_opt(2026, 6, 1).unwrap(),
        "Backdated v4 efektif Juni 2026 (30/40/30)",
        Some(admin.id),
        None,
    )
    .await?;
    assert_eq!(v4, 4);

    let prev_v4 = preview_profile_weight_recalculation(sew_pid, 4).await?;
    assert_eq!(prev_v4.unaffected_before_effective_count, 1); // 2026-03
    assert_eq!(prev_v4.locked_periods_count, 1); // 2026-07
    assert_eq!(prev_v4.recalculable_periods_count, 0);
    assert_eq!(prev_v4.periods.len(), 1);
    assert_eq!(prev_v4.periods[0].period_id, p_jul);
    assert!(prev_v4.periods[0].requires_reopen);
    assert!(!prev_v4.periods[0].can_recalculate);
    // Both Emp 301 (historically Sewing in Jul!) and Emp 302 are counted
    assert_eq!(prev_v4.periods[0].affected_employees_count, 2);

    // #13: Forcing 2026-03 (before effective date) MUST fail
    assert!(
        recalculate_profile_weights(sew_pid, 4, &[p_mar], "TOK-MAR", Some(admin.id), "Force Mar", None)
            .await
            .is_err()
    );
    // #15: Forcing 2026-12 (governed by v3 2026-12-01, NOT backdated v4 2026-06-01) MUST fail
    assert!(
        recalculate_profile_weights(sew_pid, 4, &[p_dec], "TOK-DEC", Some(admin.id), "Force Dec", None)
            .await
            .is_err()
    );
    // #11: Forcing locked 2026-07 MUST fail and leave results untouched
    assert!(
        recalculate_profile_weights(sew_pid, 4, &[p_jul], "TOK-LOCK", Some(admin.id), "Force Locked", None)
            .await
            .is_err()
    );
    let f302_jul_locked: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results WHERE employee_id = 302 AND assessment_period_id = {p_jul}"
    )
    .scalar()
    .await?
    .expect("jul locked");
    assert_eq!(f302_jul_locked, "88.0000");

    // #12: Formally reopen July 2026 -> now preview marks it recalculable and recalculation updates BOTH Emp 301 & 302 to 91.0000!
    unlock_period(p_jul, "Reopen resmi untuk koreksi bobot Juni", Some(admin.id), None).await?;
    let prev_v4_reopened = preview_profile_weight_recalculation(sew_pid, 4).await?;
    assert_eq!(prev_v4_reopened.recalculable_periods_count, 1);
    assert_eq!(prev_v4_reopened.periods[0].status, "reopened");
    assert!(prev_v4_reopened.periods[0].can_recalculate);

    let report = recalculate_profile_weights(
        sew_pid,
        4,
        &[p_jul],
        &prev_v4_reopened.confirmation_token,
        Some(admin.id),
        "Rekalkulasi Juli setelah reopen resmi",
        None,
    )
    .await?;
    assert_eq!(report.succeeded_periods, 1);
    assert_eq!(report.failed_periods, 0);
    assert_eq!(report.total_employees_recalculated, 2);

    // Verify July scores updated to 91.0000 (v4: 30/40/30), while Mar remains 88.0000 (v2) and Dec remains 90.0000 (v3)!
    for eid in [301_i64, 302_i64] {
        let f_jul: String = db::query!(
            "SELECT CAST(final_score AS text) FROM assessment_results WHERE employee_id = {eid} AND assessment_period_id = {p_jul}"
        )
        .scalar()
        .await?
        .expect("jul updated");
        assert_eq!(f_jul, "91.0000");
    }
    let f302_mar: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results WHERE employee_id = 302 AND assessment_period_id = {p_mar}"
    )
    .scalar()
    .await?
    .expect("mar");
    assert_eq!(f302_mar, "88.0000");

    let f302_dec_after: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results WHERE employee_id = 302 AND assessment_period_id = {p_dec}"
    )
    .scalar()
    .await?
    .expect("dec");
    assert_eq!(f302_dec_after, "90.0000");

    // #17: Stale version rejection — open preview for v4, then publish v5 -> confirming v4 MUST be rejected!
    let stale_preview = preview_profile_weight_recalculation(sew_pid, 4).await?;
    assert!(!stale_preview.is_stale);

    let v5 = update_source_weights(
        sew_pid,
        &w_50_30_20,
        NaiveDate::from_ymd_opt(2026, 7, 15).unwrap(),
        "v5 supersede v4",
        Some(admin.id),
        None,
    )
    .await?;
    assert_eq!(v5, 5);

    let stale_recheck = preview_profile_weight_recalculation(sew_pid, 4).await?;
    assert!(stale_recheck.is_stale);
    assert_eq!(stale_recheck.latest_version, 5);

    let stale_err = recalculate_profile_weights(
        sew_pid,
        4,
        &[p_jul],
        &stale_preview.confirmation_token,
        Some(admin.id),
        "Coba submit dialog v4 basi",
        None,
    )
    .await;
    assert!(stale_err.is_err(), "stale weight version confirmation must be rejected");

    Ok(())
}

/// Covers archived historical result reweighting (`reweight_archived_result_with_period`),
/// missing-effective-version fallback behavior (Section 3.5), and Inertia permission props (`canRunScoring`).
#[laravel::test]
async fn archived_result_reweighting_fallback_weights_and_inertia_permission_props(
    app: Application,
) -> laravel::Result<()> {
    let full_admin = User::factory().create().await?;
    let kpi_only = User::factory().create().await?;
    grant_permissions(&full_admin, &["kpi.view", "kpi.manage", "scoring.run"]).await?;
    grant_permissions(&kpi_only, &["kpi.view", "kpi.manage"]).await?;

    let (sew_pid, _cut_pid) = seed_two_departments_and_profiles(full_admin.id).await?;

    // Inertia props expose canRunScoring accurately per user permission
    app.get(format!("/kpi?profile_id={sew_pid}"))
        .acting_as(&full_admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Kpi/Index")
        .equals("canManage", true)
        .equals("canRunScoring", true);

    app.get(format!("/kpi?profile_id={sew_pid}"))
        .acting_as(&kpi_only)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Kpi/Index")
        .equals("canManage", true)
        .equals("canRunScoring", false);

    // Publish v2 (50/30/20) effective 2026-06-01
    let w_50_30_20 = make_three_source_weights("50.00", "30.00", "20.00");
    update_source_weights(
        sew_pid,
        &w_50_30_20,
        NaiveDate::from_ymd_opt(2026, 6, 1).unwrap(),
        "v2 archived baseline",
        Some(full_admin.id),
        None,
    )
    .await?;

    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            (401, 'YHSW401', '3201000000000401', 'Emp Arsip Historis', 'P', '2024-01-01', 1, 1, 1, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    // Period 2026-08 (governed by v2) & Period 2025-12 (BEFORE profile/weight effective_date 2026-01-01 -> fallback path!)
    let p_aug = create_period(
        "2026-08",
        "Agustus 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 8, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 8, 31).unwrap(),
        Some(full_admin.id),
        None,
    )
    .await?;
    let p_prev_yr = create_period(
        "2025-12",
        "Desember 2025",
        "monthly",
        NaiveDate::from_ymd_opt(2025, 12, 1).unwrap(),
        NaiveDate::from_ymd_opt(2025, 12, 31).unwrap(),
        Some(full_admin.id),
        None,
    )
    .await?;

    let mut arch_scores = HashMap::new();
    arch_scores.insert("hrd", "80.00");
    arch_scores.insert("production", "100.00");
    arch_scores.insert("qc", "90.00");
    archive_verified_historical_result(401, p_aug, &arch_scores, "Arsip Ags 2026", Some(full_admin.id)).await?;

    // Fallback test: 2025-12 has NO effective weight version <= 2025-12-31 -> falls back cleanly to system defaults (20/25/20/15/10/10)
    let mut full_arch = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        full_arch.insert(k, "85.00");
    }
    let fallback_res =
        archive_verified_historical_result(401, p_prev_yr, &full_arch, "Arsip Fallback 2025", Some(full_admin.id))
            .await?;
    assert_eq!(fallback_res.completeness_status, "complete");
    assert_eq!(fallback_res.final_score.as_deref(), Some("85.00"));

    // Verify Aug archive baseline = 88.0000
    let aug_before: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results WHERE employee_id = 401 AND assessment_period_id = {p_aug}"
    )
    .scalar()
    .await?
    .expect("aug before");
    assert_eq!(aug_before, "88.0000");

    // Publish v3 (30/40/30 -> 91.0000) effective 2026-08-01 and confirm recalculation
    let w_30_40_30 = make_three_source_weights("30.00", "40.00", "30.00");
    let v3 = update_source_weights(
        sew_pid,
        &w_30_40_30,
        NaiveDate::from_ymd_opt(2026, 8, 1).unwrap(),
        "v3 reweight archive 30/40/30",
        Some(full_admin.id),
        None,
    )
    .await?;
    assert_eq!(v3, 3);

    let prev = preview_profile_weight_recalculation(sew_pid, 3).await?;
    assert_eq!(prev.recalculable_periods_count, 1);
    assert_eq!(prev.unaffected_before_effective_count, 1); // 2025-12 unaffected!
    assert_eq!(prev.periods[0].period_id, p_aug);

    let report = recalculate_profile_weights(
        sew_pid,
        3,
        &[p_aug],
        &prev.confirmation_token,
        Some(full_admin.id),
        "Konfirmasi reweight arsip Ags",
        None,
    )
    .await?;
    assert_eq!(report.succeeded_periods, 1);
    assert_eq!(report.failed_periods, 0);
    assert_eq!(report.total_employees_recalculated, 1);

    // Archived source scores stay 80/100/90 while final_score updates from 88.0000 -> 91.0000!
    let aug_after = db::query!(
        "SELECT CAST(hrd_score AS text) AS h, CAST(production_score AS text) AS p,
                CAST(qc_score AS text) AS q, CAST(final_score AS text) AS f
         FROM assessment_results WHERE employee_id = 401 AND assessment_period_id = {p_aug}"
    )
    .select_one()
    .await?
    .expect("aug after");
    assert_eq!(aug_after.try_get::<String>("h")?, "80.0000");
    assert_eq!(aug_after.try_get::<String>("p")?, "100.0000");
    assert_eq!(aug_after.try_get::<String>("q")?, "90.0000");
    assert_eq!(aug_after.try_get::<String>("f")?, "91.0000");

    // Both snapshots v1 (88.0000) and v2 (91.0000) exist and pass SHA-256 verification
    let snaps = db::query!(
        "SELECT id, version_number, CAST(final_score_snapshot AS text) AS fs
         FROM assessment_snapshots
         WHERE employee_id = 401 AND assessment_period_id = {p_aug}
         ORDER BY version_number ASC"
    )
    .select()
    .await?;
    assert_eq!(snaps.len(), 2);
    assert_eq!(snaps[0].try_get::<String>("fs")?, "88.0000");
    assert_eq!(snaps[1].try_get::<String>("fs")?, "91.0000");
    assert!(verify_snapshot_row(snaps[0].try_get::<i64>("id")?).await?);
    assert!(verify_snapshot_row(snaps[1].try_get::<i64>("id")?).await?);

    Ok(())
}

#[laravel::test]
async fn dynamic_auto_recalc_on_kpi_weight_change_updates_open_periods_and_history_while_protecting_locked_and_other_profiles(
    app: Application,
) -> laravel::Result<()> {
    let admin = User::factory().create().await?;
    grant_permissions(&admin, &["kpi.view", "kpi.manage", "scoring.run", "scoring.view"]).await?;

    let (sew_pid, cut_pid) = seed_two_departments_and_profiles(admin.id).await?;
    let eff_oct = NaiveDate::from_ymd_opt(2026, 10, 1).unwrap();
    let base_w = make_three_source_weights("50.00", "30.00", "20.00");
    update_source_weights(sew_pid, &base_w, eff_oct, "Base 50/30/20", Some(admin.id), None).await?;
    update_source_weights(cut_pid, &base_w, eff_oct, "Base Cut 50/30/20", Some(admin.id), None).await?;

    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            (501, 'YHSW501', '3201000000000501', 'Dyn Sewing Emp', 'P', '2025-01-01', 1, 1, 1, 'pkwt', 1, 'active'),
            (502, 'YHSW502', '3201000000000502', 'Dyn Cutting Emp', 'L', '2025-01-01', 2, 2, 2, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    seed_deterministic_80_100_90(501, 1, 2026, 10, admin.id).await?;
    seed_deterministic_80_100_90(501, 1, 2026, 11, admin.id).await?;
    seed_deterministic_80_100_90(502, 2, 2026, 11, admin.id).await?;

    let p_oct_locked = create_period(
        "PER-2026-10",
        "Oktober 2026 (Locked)",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 10, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 10, 31).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;
    let p_nov_open = create_period(
        "PER-2026-11",
        "November 2026 (Open)",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(admin.id),
        None,
    )
    .await?;

    // Baseline: both periods = 88.00 under 50/30/20
    calculate_period(p_oct_locked, Some(admin.id), "Init Okt", None).await?;
    lock_period(p_oct_locked, "Tutup buku Oktober resmi", Some(admin.id), None).await?;
    calculate_period(p_nov_open, Some(admin.id), "Init Nov", None).await?;

    // Publish v3 (20/50/30 -> 93.00) WITH auto_recalculate=true!
    let pkey = "dyn-kpi-weight-sync-01";
    app.post(format!("/kpi/profiles/{sew_pid}/weights"))
        .acting_as(&admin)
        .form([
            ("effective_date", "2026-10-01"),
            ("change_notes", "Uji sinkronisasi dinamis otomatis 20/50/30"),
            ("hrd_weight", "20.00"),
            ("hrd_required", "true"),
            ("production_weight", "50.00"),
            ("production_required", "true"),
            ("qc_weight", "30.00"),
            ("qc_required", "true"),
            ("ie_weight", "0.00"),
            ("ie_required", "false"),
            ("hse_weight", "0.00"),
            ("hse_required", "false"),
            ("five_s_weight", "0.00"),
            ("five_s_required", "false"),
            ("auto_recalculate", "true"),
            ("progress_key", pkey),
        ])
        .await
        .assert_redirect();

    // Poll /jobs/progress/{key} until done
    let mut done_payload: Option<Value> = None;
    for _ in 0..80 {
        let p: Value = app
            .get(format!("/jobs/progress/{pkey}"))
            .acting_as(&admin)
            .await
            .assert_ok()
            .json();
        if p.get("status").and_then(|s| s.as_str()) == Some("done") {
            done_payload = Some(p);
            break;
        }
        tokio::time::sleep(std::time::Duration::from_millis(50)).await;
    }
    let done = done_payload.expect("dynamic KPI recalc should finish with status done");
    assert_eq!(done["percent"], 100);

    // 1. Open period November for Sewing emp 501 automatically updated from 88.0000 -> 93.0000!
    let nov_sew: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results
         WHERE employee_id = 501 AND assessment_period_id = {p_nov_open}"
    )
    .scalar()
    .await?
    .expect("nov sew");
    assert_eq!(nov_sew, "93.0000");

    // 2. Locked period October for Sewing emp 501 remains PROTECTED at 88.0000!
    let oct_sew: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results
         WHERE employee_id = 501 AND assessment_period_id = {p_oct_locked}"
    )
    .scalar()
    .await?
    .expect("oct sew");
    assert_eq!(oct_sew, "88.0000");

    // 3. Cutting emp 502 (different KPI profile) remains ISOLATED at 88.0000!
    let nov_cut: String = db::query!(
        "SELECT CAST(final_score AS text) FROM assessment_results
         WHERE employee_id = 502 AND assessment_period_id = {p_nov_open}"
    )
    .scalar()
    .await?
    .expect("nov cut");
    assert_eq!(nov_cut, "88.0000");

    // 4. Downstream Historical Performance for Sewing emp 501 was automatically synced!
    // 2026 average across Oct (88.00) + Nov (93.00) = 90.50!
    let hist_avg: Option<String> = db::query!(
        "SELECT CAST(average_score AS text) FROM employee_performance_history
         WHERE employee_id = 501 AND assessment_year = 2026
         LIMIT 1"
    )
    .scalar()
    .await?;
    assert_eq!(hist_avg.as_deref(), Some("90.5000"));

    Ok(())
}
