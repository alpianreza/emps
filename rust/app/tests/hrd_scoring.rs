use chrono::NaiveDate;
use laravel::db;
use laravel::testing::prelude::*;

use app::hrd::scoring::{evaluate_employee, evaluate_employees_batch};
use app::models::{SPATIE_USER_MODEL_TYPE, User};

#[laravel::test]
async fn pending_assessment_when_schedules_or_records_missing(_app: Application) -> laravel::Result<()> {
    db::query!("INSERT INTO departments (id, code, name, is_active) VALUES (1, 'SEW', 'Sewing', true)")
        .insert()
        .await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'production_sewing', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, employment_status)
         VALUES (10, 'YHS90001', '3200000000000001', 'Budi Pending', '2025-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    let ev = evaluate_employee(10, start, end).await?.expect("employee exists");
    assert!(!ev.is_complete);
    assert_eq!(ev.status, "PENDING ASSESSMENT");
    assert_eq!(ev.total_score, None);
    assert_eq!(ev.missing_reasons.len(), 2);
    assert_eq!(ev.indicators.len(), 7);
    assert!(ev.indicators.iter().all(|i| i.score.is_none()));

    Ok(())
}

#[laravel::test]
async fn seven_indicators_progressive_alpha_cap_excused_leaves_and_sp_penalties(
    _app: Application,
) -> laravel::Result<()> {
    db::query!("INSERT INTO departments (id, code, name, is_active) VALUES (1, 'SEW', 'Sewing', true)")
        .insert()
        .await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'production_sewing', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, employment_status)
         VALUES
           (11, 'YHS90011', '3200000000000011', 'Siti Sempurna', '2025-01-01', 1, 1, 'active'),
           (12, 'YHS90012', '3200000000000012', 'Andi Tiga Alpha', '2025-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;

    // 10 working days in Nov 2026 for both employees
    for emp_id in [11_i64, 12_i64] {
        for day in 2..=11_u32 {
            let d = format!("2026-11-{day:02}");
            db::query!(
                "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
                 VALUES ({emp_id}, CAST({d} AS date), 480, 60, true)"
            )
            .insert()
            .await?;
        }
    }

    // Employee 11: 8 present (480m), 1 sick_verified, 1 excused_leave -> 0 penalty, 100.00!
    for day in 2..=9_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES (11, CAST({d} AS date), 'present', 0, 480)"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES
           (11, '2026-11-10', 'sick_verified', 0, 0),
           (11, '2026-11-11', 'excused_leave', 0, 0)"
    )
    .insert()
    .await?;

    // Core docs (KTP, KK, Ijazah) + contract -> 4/4 admin compliance (100.00)
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title)
         VALUES
           (11, 'ktp', 'KTP'),
           (11, 'kk', 'KK'),
           (11, 'ijazah', 'Ijazah')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, status)
         VALUES (11, 'PKWT-11', 'pkwt_1', '2025-01-01', 'active')"
    )
    .insert()
    .await?;

    // Revoked SP1 on emp 11 must have 0 penalty
    db::query!(
        "INSERT INTO disciplinary_records (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES (11, 'sp1', 'SP1-REV-11', '2026-11-01', '2027-05-01', 'Disiplin', 'Dicabut', 'revoked')"
    )
    .insert()
    .await?;

    // Employee 12: 6 present (480m), 1 late (15m, 465m worked), 3 unexcused_absent -> Alpha Cap 75.00 + active SP1
    for day in 2..=7_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES (12, CAST({d} AS date), 'present', 0, 480)"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES
           (12, '2026-11-08', 'late', 15, 465),
           (12, '2026-11-09', 'unexcused_absent', 0, 0),
           (12, '2026-11-10', 'unexcused_absent', 0, 0),
           (12, '2026-11-11', 'unexcused_absent', 0, 0)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO disciplinary_records (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES (12, 'sp1', 'SP1-ACT-12', '2026-10-15', '2027-04-15', 'Kehadiran', 'Alpha 3 hari', 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO training_records (employee_id, training_code, training_name, scheduled_date, is_mandatory, completion_status)
         VALUES
           (12, 'TRN-1', 'SOP Jahit', '2026-11-05', true, 'completed'),
           (12, 'TRN-2', 'K3 Dasar', '2026-11-10', true, 'assigned')"
    )
    .insert()
    .await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let map = evaluate_employees_batch(&[11, 12], start, end).await?;

    let ev11 = &map[&11];
    assert!(ev11.is_complete);
    assert_eq!(ev11.total_score.as_deref(), Some("100.00"));
    assert_eq!(ev11.metrics.excused_leave_days, 1);
    assert_eq!(ev11.metrics.sick_verified_days, 1);
    assert!(!ev11.metrics.alpha_score_cap_applied);

    let ev12 = &map[&12];
    assert!(ev12.is_complete);
    // HRD-ATT: 3 alpha -> progressive 45.00 vs linear 70.00 -> 45.00 (w=25 -> 11.25)
    // HRD-PNC: 6/10 -> 60.00 (w=20 -> 12.00)
    // HRD-DSP: 100 - 15 (SP1) -> 85.00 (w=20 -> 17.00)
    // HRD-REG: 100 - 5 (SP1) -> 95.00 (w=10 -> 9.50)
    // HRD-TRN: 1/2 -> 50.00 (w=10 -> 5.00)
    // HRD-ADM: 0/4 -> 0.00 (w=5 -> 0.00)
    // HRD-WHC: (6*480 + 465) / (10*480) = 3345 / 4800 = 69.6875 -> 69.69 (w=10 -> 6.9690 -> 6.97)
    // Weighted sum: 11.25 + 12.00 + 17.00 + 9.50 + 5.00 + 0.00 + 6.9690 = 61.7190 -> 61.72 (< 75.00 cap)
    assert_eq!(ev12.total_score.as_deref(), Some("61.72"));
    assert_eq!(ev12.metrics.alpha_score_cap.as_deref(), Some("75.00"));
    assert!(!ev12.metrics.alpha_score_cap_applied);

    let ind = |code: &str| ev12.indicators.iter().find(|i| i.code == code).unwrap();
    assert_eq!(ind("HRD-ATT").score.as_deref(), Some("45.00"));
    assert_eq!(ind("HRD-PNC").score.as_deref(), Some("60.00"));
    assert_eq!(ind("HRD-DSP").score.as_deref(), Some("85.00"));
    assert_eq!(ind("HRD-REG").score.as_deref(), Some("95.00"));
    assert_eq!(ind("HRD-TRN").score.as_deref(), Some("50.00"));
    assert_eq!(ind("HRD-ADM").score.as_deref(), Some("0.00"));
    assert_eq!(ind("HRD-WHC").score.as_deref(), Some("69.69"));

    Ok(())
}

#[laravel::test]
async fn hrd_index_enforces_rbac_renders_inertia_props_and_detail_breakdown(app: Application) -> laravel::Result<()> {
    let viewer = User::factory().create().await?;
    let outsider = User::factory().create().await?;
    let model_type = SPATIE_USER_MODEL_TYPE;

    db::query!(
        "INSERT INTO permissions (id, name, guard_name) VALUES (1, 'hrd.view', 'web'), (2, 'hrd.manage', 'web')"
    )
    .insert()
    .await?;
    let viewer_id = viewer.id;
    db::query!(
        "INSERT INTO model_has_permissions (permission_id, model_type, model_id)
         VALUES (1, {model_type}, {viewer_id})"
    )
    .insert()
    .await?;

    db::query!("INSERT INTO departments (id, code, name, is_active) VALUES (1, 'SEW', 'Sewing', true)")
        .insert()
        .await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'production_sewing', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, employment_status)
         VALUES (50, 'YHS50050', '3200000000000050', 'Rina Operasional', '2025-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
         VALUES (50, '2026-11-02', 480, 60, true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES (50, '2026-11-02', 'present', 0, 480)"
    )
    .insert()
    .await?;

    // Unauthorized user gets 403 on /hrd
    app.get("/hrd").acting_as(&outsider).await.assert_forbidden();

    // Viewer with hrd.view gets Hrd/Index with detail breakdown & canManage=false
    app.get("/hrd?month=2026-11&detail=50")
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Hrd/Index")
        .equals("canManage", false)
        .equals("summary.complete_count", 1)
        .equals("detail.employee.employee_code", "YHS50050")
        .equals("detail.evaluation.status", "COMPLETE")
        .missing("detail.employee.nik");

    // Viewer without hrd.manage is blocked from uploading fingerprint CSV
    app.post("/hrd/import-fingerprint")
        .acting_as(&viewer)
        .await
        .assert_forbidden();

    Ok(())
}
