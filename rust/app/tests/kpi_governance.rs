use std::collections::HashMap;

use chrono::NaiveDate;
use laravel::db;
use laravel::http::client::Attachment;
use laravel::testing::prelude::*;
use sha2::{Digest, Sha256};

use app::governance::{
    self, ALLOWED_ROLES, SystemSettingsValues, create_period, lock_period, unlock_period, update_settings,
    update_user_access,
};
use app::kpi::{
    self, AssessmentSource, CreateIndicatorPayload, FormulaType, ProfilePayload, PublishFormulaPayload,
    SourceWeightInput, create_indicator, publish_formula_version, save_profile, sync_simplified_profiles,
    update_source_weights,
};
use app::models::{SPATIE_USER_MODEL_TYPE, User};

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

async fn assign_role(user: &User, role_name: &str) -> laravel::Result<()> {
    let model_type = SPATIE_USER_MODEL_TYPE;
    let uid = user.id;
    let r_name = role_name.to_string();
    let rid: i64 = match db::query!("SELECT id FROM roles WHERE name = {r_name} LIMIT 1")
        .scalar()
        .await?
    {
        Some(id) => id,
        None => {
            let row = db::query!(
                "INSERT INTO roles (name, guard_name, created_at, updated_at)
                 VALUES ({r_name}, 'web', NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("role id");
            row.try_get("id")?
        }
    };

    db::query!(
        "INSERT INTO model_has_roles (role_id, model_type, model_id)
         VALUES ({rid}, {model_type}, {uid})
         ON CONFLICT DO NOTHING"
    )
    .insert()
    .await?;
    Ok(())
}

#[laravel::test]
async fn kpi_weights_enforce_100_pct_postgresql_immutability_and_formula_versioning(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    let eff = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();

    let pid = save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEWING".into(),
            name: "Profil KPI Sewing Operator".into(),
            department_id: None,
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: Some("Standar operasional sewing".into()),
            effective_date: eff,
            is_active: true,
        },
        "Buat profil awal",
        Some(actor.id),
        None,
    )
    .await?;

    // 1. Weights not summing to 100.00% must fail
    let mut bad_weights = HashMap::new();
    for src in AssessmentSource::ALL {
        bad_weights.insert(
            src,
            SourceWeightInput {
                weight_pct: if src == AssessmentSource::Hrd {
                    "19.00".into()
                } else {
                    src.default_weight().into()
                },
                is_required: true,
            },
        );
    }
    assert!(
        update_source_weights(pid, &bad_weights, eff, "Sum invalid", Some(actor.id), None)
            .await
            .is_err()
    );

    // 2. Exact 100.00% weight allocation succeeds at v1
    let mut v1_weights = HashMap::new();
    for src in AssessmentSource::ALL {
        v1_weights.insert(
            src,
            SourceWeightInput {
                weight_pct: src.default_weight().into(),
                is_required: true,
            },
        );
    }
    let ver1 = update_source_weights(
        pid,
        &v1_weights,
        eff,
        "Publish bobot v2 setelah profil awal",
        Some(actor.id),
        None,
    )
    .await?;
    assert_eq!(ver1, 2);

    // 3. Updating weights creates v3 while preserving immutable v1 & v2 history
    let mut v2_weights = v1_weights.clone();
    v2_weights.insert(
        AssessmentSource::Production,
        SourceWeightInput {
            weight_pct: "30.00".into(),
            is_required: true,
        },
    );
    v2_weights.insert(
        AssessmentSource::Ie,
        SourceWeightInput {
            weight_pct: "10.00".into(),
            is_required: true,
        },
    );
    let ver2 = update_source_weights(
        pid,
        &v2_weights,
        NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
        "Naikkan bobot produksi ke 30%",
        Some(actor.id),
        None,
    )
    .await?;
    assert_eq!(ver2, 3);
    app.assert_database_count("assessment_weights", 18).await;

    // 4. Direct DB tamper attempt on assessment_weights must fail via PostgreSQL trigger
    let tamper_w = db::query!("UPDATE assessment_weights SET weight_pct = 99.00")
        .update()
        .await;
    assert!(tamper_w.is_err());

    let delete_w = db::query!("DELETE FROM assessment_weights").delete().await;
    assert!(delete_w.is_err());

    // 5. Unsafe formula expression must be rejected
    assert!(kpi::assert_formula_expression_safe("eval('rm -rf')").is_err());
    let unsafe_ind = create_indicator(
        CreateIndicatorPayload {
            profile_id: pid,
            source_module: AssessmentSource::Hrd,
            code: "HRD-BAD".into(),
            name: "Bad".into(),
            description: None,
            data_source: "attendance_records".into(),
            weight_pct: "10.00".into(),
            min_score: "0.00".into(),
            max_score: "100.00".into(),
            applicable_position_id: None,
            effective_date: eff,
            is_active: true,
            formula_type: FormulaType::Percentage,
            formula_expression: "exec('whoami')".into(),
            parameters_json: serde_json::json!({}),
            change_notes: "Bad test".into(),
        },
        Some(actor.id),
        None,
    )
    .await;
    assert!(unsafe_ind.is_err());

    // 6. Create valid indicator + enforce chronological effective_date on formula updates
    let ind_id = create_indicator(
        CreateIndicatorPayload {
            profile_id: pid,
            source_module: AssessmentSource::Hrd,
            code: "HRD-ATT".into(),
            name: "Tingkat Kehadiran".into(),
            description: None,
            data_source: "attendance_records".into(),
            weight_pct: "25.00".into(),
            min_score: "0.00".into(),
            max_score: "100.00".into(),
            applicable_position_id: None,
            effective_date: eff,
            is_active: true,
            formula_type: FormulaType::Percentage,
            formula_expression: "(attended_days / scheduled_days) * 100".into(),
            parameters_json: serde_json::json!({ "grace_minutes": 0 }),
            change_notes: "Rumus awal HRD".into(),
        },
        Some(actor.id),
        None,
    )
    .await?;

    // Earlier effective date than current v1 (2026-11-01) must fail
    let backdated = publish_formula_version(
        ind_id,
        PublishFormulaPayload {
            formula_type: FormulaType::Percentage,
            formula_expression: "score".into(),
            parameters_json: serde_json::json!({}),
            effective_date: NaiveDate::from_ymd_opt(2026, 10, 15).unwrap(),
            change_notes: "Coba backdate".into(),
        },
        Some(actor.id),
        None,
    )
    .await;
    assert!(backdated.is_err());

    let f_v2 = publish_formula_version(
        ind_id,
        PublishFormulaPayload {
            formula_type: FormulaType::Percentage,
            formula_expression: "(attended_days / scheduled_days) * 100 - penalty".into(),
            parameters_json: serde_json::json!({ "penalty": 2 }),
            effective_date: NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
            change_notes: "Tambah pengurang penalty".into(),
        },
        Some(actor.id),
        None,
    )
    .await?;
    assert_eq!(f_v2, 2);

    // Tampering with formula history must fail via trigger
    let tamper_f = db::query!("UPDATE assessment_formulas SET formula_expression = 'hacked'")
        .update()
        .await;
    assert!(tamper_f.is_err());

    // 7. Simplified profile sync works in both Non-SMV and SMV modes and never touches HRD indicators
    let sync_non_smv = sync_simplified_profiles(false, eff, Some(actor.id), None).await?;
    assert_eq!(sync_non_smv.profiles_scanned, 1);
    assert!(sync_non_smv.indicators_created > 0);
    app.assert_database_has("assessment_indicators", json!({ "code": "HRD-ATT", "is_active": true }))
        .await;
    app.assert_database_has(
        "assessment_indicators",
        json!({ "code": "PROD-CST", "is_active": true }),
    )
    .await;

    // Second run with same mode is completely idempotent (0 created, 0 updated)
    let sync_repeat = sync_simplified_profiles(false, eff, Some(actor.id), None).await?;
    assert_eq!(sync_repeat.profiles_skipped, 1);
    assert_eq!(sync_repeat.indicators_created, 0);

    // Toggle to SMV mode activates SMV rework indicator & deactivates Line consistency
    let sync_smv = sync_simplified_profiles(true, eff, Some(actor.id), None).await?;
    assert_eq!(sync_smv.profiles_updated, 1);
    app.assert_database_has(
        "assessment_indicators",
        json!({
            "code": "PROD-RWK",
            "is_active": true,
            "data_source": "production_records",
        }),
    )
    .await;
    app.assert_database_has(
        "assessment_indicators",
        json!({ "code": "PROD-CST", "is_active": false }),
    )
    .await;

    Ok(())
}

#[laravel::test]
async fn system_settings_smv_toggle_user_rbac_guards_and_http_access(app: Application) -> laravel::Result<()> {
    let admin = User::factory().create().await?;
    let second_admin = User::factory().create().await?;
    let outsider = User::factory().create().await?;

    assign_role(&admin, "Super Admin").await?;
    assign_role(&second_admin, "Super Admin").await?;
    grant_permissions(
        &admin,
        &[
            "kpi.view",
            "kpi.manage",
            "settings.manage",
            "users.manage",
            "periods.manage",
            "periods.lock",
            "audit-logs.view",
        ],
    )
    .await?;

    let eff = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-SEWING".into(),
            name: "Sewing".into(),
            department_id: None,
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Init",
        Some(admin.id),
        None,
    )
    .await?;

    // Historical weights not summing to 100% must fail
    let bad = SystemSettingsValues {
        historical_weight_latest_12m: 50,
        historical_weight_prev_12m: 30,
        historical_weight_earlier: 10,
        ..Default::default()
    };
    assert!(
        update_settings(&bad, "Invalid sum", Some(admin.id), None)
            .await
            .is_err()
    );

    // Enabling enable_smv_module persists & triggers automatic simplified KPI sync
    let smv_on = SystemSettingsValues {
        enable_smv_module: true,
        ..Default::default()
    };
    update_settings(&smv_on, "Aktifkan SMV", Some(admin.id), None).await?;
    assert!(governance::is_smv_enabled().await?);
    app.assert_database_has(
        "assessment_indicators",
        json!({
            "code": "PROD-TGT",
            "is_active": true,
            "data_source": "production_records + working_hours",
        }),
    )
    .await;

    // Invalid role name rejected
    assert!(
        update_user_access(second_admin.id, "FakeRole", true, "Test invalid", admin.id, None)
            .await
            .is_err()
    );

    // Self-lockout (demoting or deactivating oneself) rejected
    assert!(
        update_user_access(admin.id, "HRD Manager", true, "Self demote", admin.id, None)
            .await
            .is_err()
    );
    assert!(
        update_user_access(admin.id, "Super Admin", false, "Self deactivate", admin.id, None)
            .await
            .is_err()
    );

    // Demote second_admin -> only 1 Super Admin remains (admin)
    assert!(ALLOWED_ROLES.contains(&"HRD Manager"));
    update_user_access(second_admin.id, "HRD Manager", true, "Rotasi peran", admin.id, None).await?;

    // Demoted operator trying to deactivate the LAST active Super Admin (admin) -> blocked!
    assert!(
        update_user_access(
            admin.id,
            "Super Admin",
            false,
            "Hapus super admin terakhir",
            second_admin.id,
            None,
        )
        .await
        .is_err()
    );

    // Outsider receives 403 on protected Wave 3 routes
    app.get("/kpi").acting_as(&outsider).await.assert_forbidden();
    app.get("/settings").acting_as(&outsider).await.assert_forbidden();
    app.get("/periods").acting_as(&outsider).await.assert_forbidden();
    app.get("/audit-logs").acting_as(&outsider).await.assert_forbidden();

    // Authorized admin receives expected Inertia components
    app.get("/kpi")
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Kpi/Index")
        .equals("smvEnabled", true);

    app.get("/settings")
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Governance/Settings")
        .equals("activeTab", "settings")
        .equals("settings.enable_smv_module", true);

    app.get("/periods")
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Governance/Settings")
        .equals("activeTab", "periods");

    app.get("/audit-logs")
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Governance/AuditLogs");

    Ok(())
}

#[laravel::test]
async fn periods_and_two_step_correction_workflow_with_sha256_evidence_and_lock_guards(
    app: Application,
) -> laravel::Result<()> {
    let requester = User::factory().create().await?;
    let hrd_mgr = User::factory().create().await?;
    let mgmt = User::factory().create().await?;
    let super_admin = User::factory().create().await?;

    assign_role(&hrd_mgr, "HRD Manager").await?;
    assign_role(&mgmt, "Management").await?;
    assign_role(&super_admin, "Super Admin").await?;

    grant_permissions(&requester, &["corrections.submit", "corrections.view-any"]).await?;
    grant_permissions(
        &hrd_mgr,
        &["corrections.submit", "corrections.view-any", "corrections.approve"],
    )
    .await?;
    grant_permissions(&mgmt, &["corrections.view-any", "corrections.approve"]).await?;
    grant_permissions(
        &super_admin,
        &[
            "periods.manage",
            "periods.lock",
            "periods.unlock",
            "corrections.view-any",
        ],
    )
    .await?;

    // Seed employee & attendance record in Nov 2026
    db::query!("INSERT INTO departments (id, code, name, is_active) VALUES (1, 'SEW', 'Sewing', true)")
        .insert()
        .await?;
    db::query!("INSERT INTO positions (id, department_id, code, name, level, job_family, is_active) VALUES (1, 1, 'OP', 'Operator', 1, 'sewing', true)")
        .insert()
        .await?;
    db::query!("INSERT INTO work_locations (id, code, name, is_active) VALUES (1, 'P1', 'Plant 1', true)")
        .insert()
        .await?;
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, gender, join_date, department_id, position_id, employment_type, work_location_id, employment_status)
         VALUES (701, 'YHS17001', '3202110000017001', 'Rina Sari', 'P', '2024-02-01', 1, 1, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_records (id, employee_id, attendance_date, status, late_minutes, early_leave_minutes, actual_work_minutes, is_locked)
         VALUES (801, 701, '2026-11-10', 'unexcused_absent', 0, 0, 0, false)"
    )
    .insert()
    .await?;

    let period_id = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(super_admin.id),
        None,
    )
    .await?;

    // Locking before any assessment_results exist must be blocked
    assert!(
        lock_period(period_id, "Belum ada hasil", Some(super_admin.id), None)
            .await
            .is_err()
    );

    // Seed an assessment result so period can be locked/unlocked later
    db::query!(
        "INSERT INTO assessment_results
            (employee_id, assessment_period_id, department_id_at_period, position_id_at_period,
             hrd_score, final_score, completeness_status, calculated_at, calculation_run_id, created_at, updated_at)
         VALUES
            (701, {period_id}, 1, 1, 88.5000, 88.5000, 'complete', NOW(), 'run-test-1', NOW(), NOW())"
    )
    .insert()
    .await?;

    // Non-whitelisted table rejected on HTTP POST /corrections
    let pdf_bytes = b"%PDF-1.4\nSurat keterangan dokter resmi RSUD\n%%EOF".to_vec();
    let expected_sha: String = Sha256::digest(&pdf_bytes).iter().map(|b| format!("{b:02x}")).collect();

    app.post("/corrections")
        .attach("evidence_file", Attachment::from_data(pdf_bytes.clone(), "surat.pdf"))
        .form([
            ("employee_id", "701"),
            ("assessment_period_id", &period_id.to_string()),
            ("target_table", "assessment_results"),
            ("target_record_id", "1"),
            ("field_name", "final_score"),
            ("field_value", "99.00"),
            ("reason", "Coba ubah skor akhir secara langsung harus ditolak."),
        ])
        .acting_as(&requester)
        .await
        .assert_invalid(&["target_table"]);

    // JSON helper lists employee's attendance_records for target selection
    app.get("/corrections/sources?employee_id=701&target_table=attendance_records")
        .acting_as(&requester)
        .await
        .assert_ok()
        .assert_json_path("0.id", 801);

    // Valid whitelisted correction submitted via multipart upload
    app.post("/corrections")
        .attach(
            "evidence_file",
            Attachment::from_data(pdf_bytes.clone(), "surat-dokter.pdf"),
        )
        .form([
            ("employee_id", "701"),
            ("assessment_period_id", &period_id.to_string()),
            ("target_table", "attendance_records"),
            ("target_record_id", "801"),
            ("field_name", "status"),
            ("field_value", "sick_verified"),
            (
                "reason",
                "Karyawan menyerahkan surat dokter resmi dari klinik setelah tanggal rekap.",
            ),
        ])
        .acting_as(&requester)
        .await
        .assert_redirect();

    let cid: i64 = db::query!("SELECT id FROM correction_requests ORDER BY id DESC LIMIT 1")
        .scalar()
        .await?
        .expect("correction id");
    let ev_id: i64 = db::query!("SELECT id FROM evidence_attachments WHERE attachable_id = {cid} LIMIT 1")
        .scalar()
        .await?
        .expect("evidence id");

    app.assert_database_has(
        "evidence_attachments",
        json!({
            "id": ev_id,
            "original_filename": "surat-dokter.pdf",
            "sha256_hash": expected_sha,
        }),
    )
    .await;

    // Private evidence download works for requester and rejects unauthorized outside user
    let dl = app
        .get(format!("/governance/evidence/{ev_id}/download"))
        .acting_as(&requester)
        .await;
    dl.assert_ok().assert_download("surat-dokter.pdf");
    assert_eq!(dl.text().as_bytes(), pdf_bytes.as_slice());

    let nobody = User::factory().create().await?;
    app.get(format!("/governance/evidence/{ev_id}/download"))
        .acting_as(&nobody)
        .await
        .assert_forbidden();

    // HRD Manager approves Step 1 -> moves to pending_l2
    app.post(format!("/corrections/{cid}/approve"))
        .form([("notes", "Dokumen surat dokter terverifikasi asli oleh HRD.")])
        .acting_as(&hrd_mgr)
        .await
        .assert_redirect();

    app.assert_database_has("correction_requests", json!({ "id": cid, "status": "pending_l2" }))
        .await;

    // Lock period -> attendance_records becomes frozen (is_locked = true)
    lock_period(period_id, "Tutup buku November 2026", Some(super_admin.id), None).await?;
    app.assert_database_has("attendance_records", json!({ "id": 801, "is_locked": true }))
        .await;

    // Step 2 final approval is BLOCKED while period is locked!
    app.post(format!("/corrections/{cid}/approve"))
        .form([("notes", "Setujui tahap manajemen")])
        .acting_as(&mgmt)
        .await
        .assert_invalid(&["approval"]);

    // Unlock period -> attendance_records unfrozen, Step 2 approval succeeds & applies patch!
    unlock_period(
        period_id,
        "Buka sementara untuk menerapkan koreksi COR resmi",
        Some(super_admin.id),
        None,
    )
    .await?;
    app.assert_database_has("attendance_records", json!({ "id": 801, "is_locked": false }))
        .await;

    app.post(format!("/corrections/{cid}/approve"))
        .form([("notes", "Disetujui final oleh Manajemen setelah buka kunci periode.")])
        .acting_as(&mgmt)
        .await
        .assert_redirect();

    app.assert_database_has(
        "correction_requests",
        json!({ "id": cid, "status": "approved_applied" }),
    )
    .await;
    app.assert_database_has("attendance_records", json!({ "id": 801, "status": "sick_verified" }))
        .await;

    // Separation of duties check: HRD Manager submits own request and cannot self-approve
    app.post("/corrections")
        .attach("evidence_file", Attachment::from_data(pdf_bytes, "bukti2.pdf"))
        .form([
            ("employee_id", "701"),
            ("target_table", "attendance_records"),
            ("target_record_id", "801"),
            ("field_name", "notes"),
            ("field_value", "Pembaruan catatan resmi"),
            ("reason", "Tes pemisahan tugas tidak boleh self approve."),
        ])
        .acting_as(&hrd_mgr)
        .await
        .assert_redirect();

    let own_cid: i64 = db::query!("SELECT id FROM correction_requests ORDER BY id DESC LIMIT 1")
        .scalar()
        .await?
        .expect("own correction id");

    app.post(format!("/corrections/{own_cid}/approve"))
        .form([("notes", "Coba setujui pengajuan sendiri")])
        .acting_as(&hrd_mgr)
        .await
        .assert_invalid(&["approval"]);

    // Corrections page renders with stats & workflows
    app.get("/corrections")
        .acting_as(&requester)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Governance/Corrections")
        .equals("stats.approved_applied", 1);

    Ok(())
}
