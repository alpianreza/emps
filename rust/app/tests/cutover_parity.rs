use std::collections::HashMap;

use chrono::NaiveDate;
use laravel::db;
use laravel::http::client::Attachment;
use laravel::testing::prelude::*;

use app::governance::anomalies::{AnomalyStatus, run_reconciliation_scan, update_alert_status};
use app::governance::create_period;
use app::kpi::{ProfilePayload, save_profile};
use app::models::{ROLE_EMPLOYEE, SPATIE_USER_MODEL_TYPE, User};
use app::scoring::engine::{archive_verified_historical_result, calculate_employee_for_period};
use app::storage_compat;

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

async fn grant_role_perms(role_name: &str, perms: &[&str]) -> laravel::Result<()> {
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
            "INSERT INTO role_has_permissions (permission_id, role_id)
             VALUES ({pid}, {rid})
             ON CONFLICT DO NOTHING"
        )
        .insert()
        .await?;
    }

    Ok(())
}

async fn seed_org_and_employee(emp_id: i64, code: &str, nik: &str, name: &str) -> laravel::Result<()> {
    db::query!(
        "INSERT INTO departments (id, code, name, is_active)
         VALUES (1, 'SEW-1', 'Sewing Line 1', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO sections (id, department_id, code, name, is_active)
         VALUES (1, 1, 'S1', 'Section 1', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'sewing', true)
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
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            ({emp_id}, {code}, {nik}, {name}, 'P', '2024-01-15', 1, 1,
             1, 'pkwt', 1, 'active')
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;
    Ok(())
}

#[laravel::test]
async fn self_service_routing_password_change_and_account_provisioning(app: Application) -> laravel::Result<()> {
    grant_role_perms(ROLE_EMPLOYEE, &["employees.view-self"]).await?;
    let admin = User::factory().create().await?;
    let outsider = User::factory().create().await?;
    grant_permissions(&admin, &["employees.view-any", "employees.update"]).await?;

    seed_org_and_employee(6001, "YHS60001", "3206000000006001", "Nina Selfservice").await?;
    seed_org_and_employee(6002, "YHS60002", "3206000000006002", "Deni Rekan").await?;

    // Admin provisions employee account using NIK login
    app.post("/employees/6001/provision-account")
        .form([("send_email", "false")])
        .acting_as(&admin)
        .await
        .assert_redirect();

    let prov_row = db::query!("SELECT id, username, must_change_password FROM users WHERE employee_id = 6001 LIMIT 1")
        .select_one()
        .await?
        .expect("provisioned user");
    let emp_uid: i64 = prov_row.try_get("id")?;
    assert_eq!(
        prov_row.try_get::<Option<String>>("username")?.as_deref(),
        Some("YHS60001")
    );
    assert!(prov_row.try_get::<bool>("must_change_password")?);

    let emp_user = User::query().find(emp_uid).await?.expect("emp_user");

    // Self-service user hitting `/` and `/dashboard` redirects straight to `/my-profile`!
    app.get("/")
        .acting_as(&emp_user)
        .await
        .assert_redirect_to("/my-profile");
    app.get("/dashboard")
        .acting_as(&emp_user)
        .await
        .assert_redirect_to("/my-profile");

    // Own `/my-profile` & `/employees/6001` allowed, other employee `/employees/6002` & outsider blocked!
    app.get("/my-profile")
        .acting_as(&emp_user)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Employees/Show");
    app.get("/employees/6001").acting_as(&emp_user).await.assert_ok();
    app.get("/employees/6002").acting_as(&emp_user).await.assert_status(403);
    app.get("/employees/6001").acting_as(&outsider).await.assert_status(403);

    // Admin can view `/employees/6001` & `/employees/6002`
    app.get("/employees/6001")
        .acting_as(&admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Employees/Show");

    // Password change UI & validation (`outsider` has default factory password "password")
    app.get("/change-password")
        .acting_as(&outsider)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Auth/ChangePassword");

    app.post("/change-password")
        .form([
            ("current_password", "salah-banget"),
            ("new_password", "BaruAman2026!"),
            ("new_password_confirmation", "BaruAman2026!"),
        ])
        .acting_as(&outsider)
        .await
        .assert_invalid(&["current_password"]);

    app.post("/change-password")
        .form([
            ("current_password", "password"),
            ("new_password", "BaruAman2026!"),
            ("new_password_confirmation", "BaruAman2026!"),
        ])
        .acting_as(&outsider)
        .await
        .assert_redirect();

    let pw_logs: i64 = db::query!(
        "SELECT COUNT(*) FROM audit_logs WHERE action = 'user_password_changed' AND user_id = {outsider.id}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(pw_logs, 1);

    Ok(())
}

#[laravel::test]
async fn hrd_template_legacy_storage_fallback_documents_and_contracts(app: Application) -> laravel::Result<()> {
    grant_role_perms(ROLE_EMPLOYEE, &["employees.view-self"]).await?;
    let hr = User::factory().create().await?;
    let self_emp = User::factory().create().await?;
    let outsider = User::factory().create().await?;
    grant_permissions(
        &hr,
        &["hrd.view", "employees.view-any", "contracts.manage", "documents.manage"],
    )
    .await?;

    seed_org_and_employee(6101, "YHS61001", "3206000000006101", "Tomi Berkas").await?;
    db::query!("UPDATE users SET employee_id = 6101 WHERE id = {self_emp.id}")
        .update()
        .await?;
    let r_id: i64 = db::query!("SELECT id FROM roles WHERE name = {ROLE_EMPLOYEE} LIMIT 1")
        .scalar()
        .await?
        .expect("role");
    db::query!(
        "INSERT INTO model_has_roles (role_id, model_type, model_id)
         VALUES ({r_id}, {SPATIE_USER_MODEL_TYPE}, {self_emp.id})"
    )
    .insert()
    .await?;
    let self_emp = User::query().find(self_emp.id).await?.expect("self_emp");

    // 1. Fingerprint CSV template endpoint RBAC & output
    app.get("/hrd/fingerprint-template")
        .acting_as(&outsider)
        .await
        .assert_status(403);
    let tpl = app.get("/hrd/fingerprint-template").acting_as(&hr).await;
    tpl.assert_ok()
        .assert_header_contains("content-type", "text/csv")
        .assert_download("template_fingerprint_epms.csv");
    assert!(tpl.text().contains("employee_code,date,clock_in,clock_out,device_id"));

    // 2. Contract upload + download + PKWTT status conversion
    let con_pdf = b"%PDF-1.4\nKontrak PKWTT Resmi\n%%EOF".to_vec();
    app.post("/employees/6101/contracts")
        .attach("contract_file", Attachment::from_data(con_pdf.clone(), "sk-pkwtt.pdf"))
        .form([
            ("contract_number", "PKWTT-2026-6101"),
            ("contract_type", "pkwtt"),
            ("contract_start_date", "2026-12-01"),
            ("contract_status", "active"),
            ("contract_notes", "Pengangkatan resmi"),
        ])
        .acting_as(&hr)
        .await
        .assert_redirect();

    let con_id: i64 = db::query!(
        "SELECT id FROM employee_contracts WHERE employee_id = 6101 AND contract_number = 'PKWTT-2026-6101' LIMIT 1"
    )
    .scalar()
    .await?
    .expect("contract id");

    let con_dl = app
        .get(format!("/employees/6101/contracts/{con_id}/download"))
        .acting_as(&self_emp)
        .await;
    con_dl
        .assert_ok()
        .assert_header_contains("content-type", "application/pdf")
        .assert_download("PKWTT-2026-6101.pdf");
    assert!(con_dl.text().contains("Kontrak PKWTT Resmi"));

    // Verify employment_type converted automatically from pkwt -> pkwtt!
    let updated_type: String = db::query!("SELECT employment_type FROM employees WHERE id = 6101 LIMIT 1")
        .scalar()
        .await?
        .expect("emp type");
    assert_eq!(updated_type, "pkwtt");

    // 3. Employee Document upload + self-download + outsider 403 + audited delete
    let doc_pdf = b"%PDF-1.4\nScan KTP Tomi\n%%EOF".to_vec();
    app.post("/employees/6101/documents")
        .attach("doc_file", Attachment::from_data(doc_pdf.clone(), "ktp-tomi.pdf"))
        .form([
            ("doc_type", "ktp"),
            ("doc_title", "KTP Elektronik Tomi"),
            ("doc_number", "3206000000006101"),
        ])
        .acting_as(&hr)
        .await
        .assert_redirect();

    let doc_id: i64 = db::query!(
        "SELECT id FROM employee_documents WHERE employee_id = 6101 AND title = 'KTP Elektronik Tomi' LIMIT 1"
    )
    .scalar()
    .await?
    .expect("doc id");

    app.get(format!("/employees/6101/documents/{doc_id}/download"))
        .acting_as(&outsider)
        .await
        .assert_status(403);
    app.get(format!("/employees/6101/documents/{doc_id}/download"))
        .acting_as(&self_emp)
        .await
        .assert_ok()
        .assert_download("ktp-tomi.pdf");

    app.post(format!("/employees/6101/documents/{doc_id}/delete"))
        .form([("reason", "Diganti scan terbaru yang lebih jelas")])
        .acting_as(&hr)
        .await
        .assert_redirect();
    let del_audit: i64 = db::query!("SELECT COUNT(*) FROM audit_logs WHERE action = 'employee_document_deleted'")
        .scalar()
        .await?
        .unwrap_or(0);
    assert_eq!(del_audit, 1);

    // 4. HRD leave & disciplinary document downloads + path traversal guard
    storage_compat::put_private_bytes("hrd/leaves/leave-6101.pdf", b"%PDF-1.4\nSurat Cuti\n%%EOF".to_vec()).await?;
    storage_compat::put_private_bytes("hrd/sp/sp1-6101.pdf", b"%PDF-1.4\nSurat SP1\n%%EOF".to_vec()).await?;

    let leave_row = db::query!(
        "INSERT INTO leave_records (employee_id, leave_type, start_date, end_date, total_days, approval_status, is_excused, document_path, reason, created_at, updated_at)
         VALUES (6101, 'sick_certificate', '2026-11-04', '2026-11-04', 1, 'approved', true, 'hrd/leaves/leave-6101.pdf', 'Demam', NOW(), NOW())
         RETURNING id"
    )
    .select_one()
    .await?
    .expect("leave id");
    let lid: i64 = leave_row.try_get("id")?;

    let sp_row = db::query!(
        "INSERT INTO disciplinary_records (employee_id, letter_type, letter_number, issued_date, violation_category, description, document_path, status, created_at, updated_at)
         VALUES (6101, 'sp1', 'SP1/HRD/2026/001', '2026-11-05', 'Disiplin', 'Terlambat', 'hrd/sp/sp1-6101.pdf', 'active', NOW(), NOW())
         RETURNING id"
    )
    .select_one()
    .await?
    .expect("sp id");
    let spid: i64 = sp_row.try_get("id")?;

    app.get(format!("/hrd/leaves/{lid}/document"))
        .acting_as(&outsider)
        .await
        .assert_status(403);
    app.get(format!("/hrd/leaves/{lid}/document"))
        .acting_as(&self_emp)
        .await
        .assert_ok()
        .assert_download("cuti_YHS61001_20261104.pdf");

    app.get(format!("/hrd/disciplinary/{spid}/document"))
        .acting_as(&outsider)
        .await
        .assert_status(403);
    app.get(format!("/hrd/disciplinary/{spid}/document"))
        .acting_as(&hr)
        .await
        .assert_ok()
        .assert_download("SP1_HRD_2026_001.pdf");

    assert!(storage_compat::read_private_bytes("../../secret.txt").await?.is_none());

    Ok(())
}

#[laravel::test]
async fn data_integrity_anomaly_reconciliation_six_checks_and_resolution(app: Application) -> laravel::Result<()> {
    let auditor = User::factory().create().await?;
    let outsider = User::factory().create().await?;
    grant_permissions(&auditor, &["anomalies.view", "anomalies.resolve"]).await?;

    seed_org_and_employee(6201, "YHS62001", "3206000000006201", "Edo Anomali").await?;
    seed_org_and_employee(6202, "YHS62002", "3206000000006202", "Wati Pending").await?;

    let eff = NaiveDate::from_ymd_opt(2026, 1, 1).unwrap();
    save_profile(
        ProfilePayload {
            id: None,
            code: "KPI-ANOM-1".into(),
            name: "Profil Anomali".into(),
            department_id: Some(1),
            section_id: None,
            position_id: None,
            job_family: "sewing".into(),
            description: None,
            effective_date: eff,
            is_active: true,
        },
        "Profil anomali",
        Some(auditor.id),
        None,
    )
    .await?;

    let prev_pid = create_period(
        "PER-2026-10",
        "Oktober 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 10, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 10, 31).unwrap(),
        Some(auditor.id),
        None,
    )
    .await?;
    let pid = create_period(
        "PER-2026-11",
        "November 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
        Some(auditor.id),
        None,
    )
    .await?;

    // Historical baseline 70.00 -> Nov 95.00 triggers sudden_score_spike (>20 pts!)
    let mut s70 = HashMap::new();
    let mut s95 = HashMap::new();
    for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
        s70.insert(k, "70.00");
        s95.insert(k, "95.00");
    }
    archive_verified_historical_result(6201, prev_pid, &s70, "Prev 70", Some(auditor.id)).await?;
    archive_verified_historical_result(6201, pid, &s95, "Curr 95", Some(auditor.id)).await?;

    // Emp 6202 pending -> missing_required_sources
    calculate_employee_for_period(6202, pid, Some(auditor.id), false, "Pending anomaly", None).await?;

    // Check 1 & 2: Attendance absent on Nov 12 + extreme SMV production output 290 vs target 200 (145% > 140%)
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES (6201, '2026-11-12', 'unexcused_absent', 0, 0)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO production_records
            (employee_id, production_order_id, operation_id, record_date, actual_output, rework_qty,
             smv_applied, earned_standard_minutes, adjusted_target_snapshot, created_at, updated_at)
         VALUES
            (6201, 1, 1, '2026-11-12', 290, 0, 1.0000, 290.0000, 200.00, NOW(), NOW())"
    )
    .insert()
    .await?;

    // Check 3: QC inspected 500 > total production 290
    db::query!(
        "INSERT INTO qc_inspections
            (employee_id, production_order_id, operation_id, inspection_date, inspection_qty, passed_first_pass_qty, defect_qty, created_at, updated_at)
         VALUES
            (6201, 1, 1, '2026-11-15', 500, 495, 5, NOW(), NOW())"
    )
    .insert()
    .await?;

    // Outsider blocked, Auditor sees /anomalies Inertia page
    app.get("/anomalies").acting_as(&outsider).await.assert_status(403);
    app.get("/anomalies")
        .acting_as(&auditor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Governance/Anomalies");

    // Execute reconciliation scan -> detects all 5 data anomaly types + intact snapshots!
    let summary = run_reconciliation_scan(pid, Some(auditor.id), None).await?;
    assert_eq!(summary.alerts_created, 5);
    assert_eq!(summary.alerts_existing, 0);
    assert!(summary.snapshots_checked >= 2);
    assert_eq!(summary.snapshots_corrupted, 0);

    // 2nd scan via HTTP is idempotent (0 new duplicates!)
    app.post("/anomalies/scan")
        .form([("period_id", &pid.to_string())])
        .acting_as(&auditor)
        .await
        .assert_redirect();

    let types: Vec<_> = db::query!(
        "SELECT id, anomaly_type FROM anomaly_alerts WHERE assessment_period_id = {pid} ORDER BY anomaly_type ASC"
    )
    .select()
    .await?
    .into_iter()
    .map(|r| {
        (
            r.try_get::<i64>("id").unwrap(),
            r.try_get::<String>("anomaly_type").unwrap(),
        )
    })
    .collect();
    assert_eq!(types.len(), 5);
    let type_names: Vec<&str> = types.iter().map(|(_, t)| t.as_str()).collect();
    assert_eq!(
        type_names,
        vec![
            "extreme_smv_output",
            "missing_required_sources",
            "output_on_absent_day",
            "qc_exceeds_production",
            "sudden_score_spike",
        ]
    );

    // Resolve first alert via service & HTTP
    let first_id = types[0].0;
    app.post(format!("/anomalies/{first_id}/resolve"))
        .form([
            ("new_status", "resolved"),
            ("resolution_notes", "Sudah diverifikasi mandor line produksi."),
        ])
        .acting_as(&auditor)
        .await
        .assert_redirect();

    let st: String = db::query!("SELECT status FROM anomaly_alerts WHERE id = {first_id} LIMIT 1")
        .scalar()
        .await?
        .expect("status");
    assert_eq!(st, "resolved");

    let second_id = types[1].0;
    update_alert_status(
        second_id,
        AnomalyStatus::Investigating,
        "Menunggu klarifikasi QC",
        Some(auditor.id),
        None,
    )
    .await?;

    let audit_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM audit_logs WHERE action IN ('anomaly.scan_completed', 'anomaly.status_updated')"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert!(audit_cnt >= 4);

    Ok(())
}
