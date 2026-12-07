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
    // HRD-TRN: 2 mandatory drills (1 completed, 1 assigned) -> 80.00 * (2/4) = 40.00 (w=10 -> 4.00)
    // HRD-ADM: 0/4 -> 0.00 (w=5 -> 0.00)
    // HRD-WHC: (6*480 + 465) / (10*480) = 3345 / 4800 = 69.6875 -> 69.69 (w=10 -> 6.9690 -> 6.97)
    // Weighted sum: 11.25 + 12.00 + 17.00 + 9.50 + 4.00 + 0.00 + 6.9690 = 60.7190 -> 60.72 (< 75.00 cap)
    assert_eq!(ev12.total_score.as_deref(), Some("60.72"));
    assert_eq!(ev12.metrics.alpha_score_cap.as_deref(), Some("75.00"));
    assert!(!ev12.metrics.alpha_score_cap_applied);

    let ind = |code: &str| ev12.indicators.iter().find(|i| i.code == code).unwrap();
    assert_eq!(ind("HRD-ATT").score.as_deref(), Some("45.00"));
    assert_eq!(ind("HRD-PNC").score.as_deref(), Some("60.00"));
    assert_eq!(ind("HRD-DSP").score.as_deref(), Some("85.00"));
    assert_eq!(ind("HRD-REG").score.as_deref(), Some("95.00"));
    assert_eq!(ind("HRD-TRN").score.as_deref(), Some("40.00"));
    assert_eq!(ind("HRD-ADM").score.as_deref(), Some("0.00"));
    assert_eq!(ind("HRD-WHC").score.as_deref(), Some("69.69"));

    Ok(())
}

#[laravel::test]
async fn three_tier_training_scoring_ranks_certification_above_mandatory_drill_above_routine(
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
           (21, 'YHS90021', '3200000000000021', 'Emp Sertifikasi Post-Test', '2025-01-01', 1, 1, 'active'),
           (22, 'YHS90022', '3200000000000022', 'Emp Drill Wajib', '2025-01-01', 1, 1, 'active'),
           (23, 'YHS90023', '3200000000000023', 'Emp Training Rutin', '2025-01-01', 1, 1, 'active'),
           (24, 'YHS90024', '3200000000000024', 'Emp Sertifikasi Plus Rutin', '2025-01-01', 1, 1, 'active'),
           (25, 'YHS90025', '3200000000000025', 'Emp Sertifikasi Miss Drill', '2025-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;

    for emp_id in [21_i64, 22, 23, 24, 25] {
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES ({emp_id}, '2026-11-02', 480, 60, true)"
        )
        .insert()
        .await?;
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES ({emp_id}, '2026-11-02', 'present', 0, 480)"
        )
        .insert()
        .await?;
    }

    // Emp 21: Sertifikasi dengan post-test 95.00 -> 95.00 (Nilai Tinggi)
    // Emp 22: Drill wajib K3 selesai -> 80.00 (Nilai Sedang)
    // Emp 23: Training rutin perusahaan selesai -> 60.00 (Nilai Kecil)
    // Emp 24: Sertifikasi (post-test 95) + Rutin selesai -> tetap 95.00 (tidak turun karena ikut rutin!)
    // Emp 25: Sertifikasi (post-test 90) selesai + Drill Wajib belum selesai -> 90 * (3/5) = 54.00
    db::query!(
        "INSERT INTO training_records
            (employee_id, training_code, training_name, category, training_tier, scheduled_date, is_mandatory, completion_status, score)
         VALUES
            (21, 'CERT-QC-01', 'Sertifikasi QC Endline', 'technical', 'certification', '2026-11-05', true, 'completed', 95.00),
            (22, 'DRL-K3-01', 'Drill Wajib APAR & Evakuasi', 'hse', 'mandatory', '2026-11-06', true, 'completed', NULL),
            (23, 'RTN-BRF-01', 'Briefing Rutin Kualitas', 'sop', 'routine', '2026-11-07', false, 'completed', NULL),
            (24, 'CERT-QC-02', 'Sertifikasi QC Endline', 'technical', 'certification', '2026-11-05', true, 'completed', 95.00),
            (24, 'RTN-BRF-02', 'Briefing Rutin 5R', 'five_s', 'routine', '2026-11-07', false, 'completed', NULL),
            (25, 'CERT-QC-03', 'Sertifikasi Jahit', 'technical', 'certification', '2026-11-05', true, 'completed', 90.00),
            (25, 'DRL-K3-02', 'Drill Wajib Evakuasi', 'hse', 'mandatory', '2026-11-08', true, 'assigned', NULL)"
    )
    .insert()
    .await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let map = evaluate_employees_batch(&[21, 22, 23, 24, 25], start, end).await?;

    let trn_score = |id: i64| -> Option<String> {
        map[&id]
            .indicators
            .iter()
            .find(|i| i.code == "HRD-TRN")
            .and_then(|i| i.score.clone())
    };

    assert_eq!(trn_score(21).as_deref(), Some("95.00"));
    assert_eq!(trn_score(22).as_deref(), Some("80.00"));
    assert_eq!(trn_score(23).as_deref(), Some("60.00"));
    assert_eq!(trn_score(24).as_deref(), Some("95.00"));
    assert_eq!(trn_score(25).as_deref(), Some("54.00"));

    assert_eq!(map[&21].metrics.certification_trainings_completed, 1);
    assert_eq!(map[&22].metrics.mandatory_trainings_completed, 1);
    assert_eq!(map[&23].metrics.routine_trainings_completed, 1);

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

#[laravel::test]
async fn lifetime_sp_counts_lifetime_trainings_and_custom_training_categories(app: Application) -> laravel::Result<()> {
    let hr_mgr = User::factory().create().await?;
    let model_type = SPATIE_USER_MODEL_TYPE;
    db::query!(
        "INSERT INTO permissions (id, name, guard_name) VALUES (1, 'hrd.view', 'web'), (2, 'hrd.manage', 'web')"
    )
    .insert()
    .await?;
    let mgr_id = hr_mgr.id;
    db::query!(
        "INSERT INTO model_has_permissions (permission_id, model_type, model_id)
         VALUES (1, {model_type}, {mgr_id}), (2, {model_type}, {mgr_id})"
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
         VALUES (60, 'YHS60060', '3200000000000060', 'Bima Disiplin', '2024-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
         VALUES (60, '2027-01-05', 480, 60, true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES (60, '2027-01-05', 'present', 0, 480)"
    )
    .insert()
    .await?;

    // Lifetime SP history across past years + expired status; revoked SP remains excluded.
    // SP1 2x (15 * 2 = 30) + SP2 1x (30) = 60 penalty -> HRD-DSP = 40.00.
    db::query!(
        "INSERT INTO disciplinary_records
            (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES
            (60, 'sp1', 'SP1-OLD-01', '2025-02-01', '2025-08-01', 'Disiplin', 'SP1 pertama lama', 'expired'),
            (60, 'sp1', 'SP1-OLD-02', '2026-03-10', '2026-09-10', 'Disiplin', 'SP1 kedua lama', 'expired'),
            (60, 'sp2', 'SP2-ACT-01', '2026-11-15', '2027-05-15', 'Disiplin', 'SP2 aktif', 'active'),
            (60, 'sp3', 'SP3-REV-01', '2026-12-01', '2027-06-01', 'Disiplin', 'SP3 dicabut', 'revoked')"
    )
    .insert()
    .await?;

    // Prior-year certification stays valid forever in subsequent periods (e.g. 2027-01).
    db::query!(
        "INSERT INTO training_records
            (employee_id, training_code, training_name, category, training_tier, scheduled_date, completed_date, is_mandatory, completion_status, score)
         VALUES
            (60, 'CERT-OLD-01', 'Sertifikasi Jahit Ekspor', 'technical', 'certification', '2026-12-10', '2026-12-12', true, 'completed', 92.00)"
    )
    .insert()
    .await?;

    let jan_start = NaiveDate::from_ymd_opt(2027, 1, 1).unwrap();
    let jan_end = NaiveDate::from_ymd_opt(2027, 1, 31).unwrap();
    let ev = evaluate_employee(60, jan_start, jan_end)
        .await?
        .expect("employee evaluated");
    assert!(ev.is_complete);

    let dsp = ev.indicators.iter().find(|i| i.code == "HRD-DSP").unwrap();
    assert_eq!(dsp.score.as_deref(), Some("40.00"));
    assert!(dsp.detail.contains("Riwayat SP semasa kerja"));
    assert!(dsp.detail.contains("SP1 2x"));
    assert!(dsp.detail.contains("SP2 1x"));
    assert!(!dsp.detail.contains("SP3-REV-01"));

    let trn = ev.indicators.iter().find(|i| i.code == "HRD-TRN").unwrap();
    assert_eq!(trn.score.as_deref(), Some("92.00"));
    assert!(trn.detail.contains("Berlaku selamanya"));

    // Custom typed training category submitted via HRD modal persists to training_categories.
    app.post("/hrd/trainings")
        .acting_as(&hr_mgr)
        .form([
            ("employee_id", "60"),
            ("training_code", "TRN-CUSTOM-01"),
            ("training_name", "Pelatihan Obras Ekspor"),
            ("category", "__custom__"),
            ("custom_category", "Kualitas Obras Ekspor"),
            ("training_tier", "certification"),
            ("scheduled_date", "2027-01-12"),
            ("completion_status", "completed"),
            ("score", "88.00"),
        ])
        .await
        .assert_redirect();

    let saved_cat_name: Option<String> =
        db::query!("SELECT name FROM training_categories WHERE code = 'kualitas_obras_ekspor' LIMIT 1")
            .scalar()
            .await?;
    assert_eq!(saved_cat_name.as_deref(), Some("Kualitas Obras Ekspor"));

    let saved_trn_cat: Option<String> =
        db::query!("SELECT category FROM training_records WHERE training_code = 'TRN-CUSTOM-01' LIMIT 1")
            .scalar()
            .await?;
    assert_eq!(saved_trn_cat.as_deref(), Some("kualitas_obras_ekspor"));

    Ok(())
}

#[laravel::test]
async fn working_hour_compliance_credits_missing_checkout_deducts_late_early_and_exempts_target_met_line(
    _app: Application,
) -> laravel::Result<()> {
    db::query!(
        "INSERT INTO departments (id, code, name, is_active) VALUES
            (1, 'SEW-L01', 'Sewing L01', true),
            (2, 'OFF', 'Office', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active) VALUES
            (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'production_sewing', true),
            (2, 2, 'ADM', 'Staff All-In', 2, 'admin_staff', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, duty_kind, employment_status) VALUES
            (70, 'YHS70070', '3200000000000070', 'Sari All-In Tanpa Finger Pulang', '2024-01-01', 2, 2, 'all_in', 'active'),
            (71, 'YHS70071', '3200000000000071', 'Tini Operator Sewing', '2024-01-01', 1, 1, 'contract', 'active')"
    )
    .insert()
    .await?;

    // 3 working days (3 * 480 = 1440 expected mins) for both employees
    for d in ["2026-11-02", "2026-11-03", "2026-11-04"] {
        for eid in [70_i64, 71_i64] {
            db::query!(
                "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
                 VALUES ({eid}, CAST({d} AS date), 480, 60, true)"
            )
            .insert()
            .await?;
        }
    }

    // All-In employee (70): clocked IN only (clock_out = NULL, actual_work_minutes = 0):
    // Day 1: present on time -> 480m
    // Day 2: late 30m -> 450m
    // Day 3: early leave 60m (Office has no production target) -> 420m
    // Total WHC = (480 + 450 + 420) / 1440 = 1350 / 1440 = 93.75
    db::query!(
        "INSERT INTO attendance_records
            (employee_id, attendance_date, clock_in, clock_out, late_minutes, early_leave_minutes, actual_work_minutes, status)
         VALUES
            (70, '2026-11-02', '07:20:00', NULL, 0, 0, 0, 'present'),
            (70, '2026-11-03', '08:00:00', NULL, 30, 0, 0, 'late'),
            (70, '2026-11-04', '07:25:00', '15:30:00', 0, 60, 420, 'present')"
    )
    .insert()
    .await?;

    // Sewing operator (71): left early 120m on Nov 2 (target MET) & left early 120m on Nov 3 (target NOT met), normal Nov 4
    // Line 1 daily outputs: Nov 2 = 420/400 (target MET!), Nov 3 = 310/400 (NOT met)
    // Total WHC = (480 + 360 + 480) / 1440 = 1320 / 1440 = 91.67
    db::query!(
        "INSERT INTO line_production_records
            (department_id, record_date, target_output, actual_output, standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes)
         VALUES
            (1, '2026-11-02', 400, 420, 20, 20, 480, 360),
            (1, '2026-11-03', 400, 310, 20, 20, 480, 480)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_records
            (employee_id, attendance_date, clock_in, clock_out, late_minutes, early_leave_minutes, actual_work_minutes, status)
         VALUES
            (71, '2026-11-02', '07:20:00', '14:30:00', 0, 120, 360, 'present'),
            (71, '2026-11-03', '07:20:00', '14:30:00', 0, 120, 360, 'present'),
            (71, '2026-11-04', '07:20:00', NULL, 0, 0, 0, 'present')"
    )
    .insert()
    .await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let evals = evaluate_employees_batch(&[70, 71], start, end).await?;

    let whc70 = evals[&70].indicators.iter().find(|i| i.code == "HRD-WHC").unwrap();
    assert_eq!(whc70.score.as_deref(), Some("93.75"));
    assert!(whc70.detail.contains("1350/1440 menit kerja efektif terpenuhi"));

    let whc71 = evals[&71].indicators.iter().find(|i| i.code == "HRD-WHC").unwrap();
    assert_eq!(whc71.score.as_deref(), Some("91.67"));
    assert!(whc71.detail.contains("1320/1440 menit kerja efektif terpenuhi"));
    assert!(whc71.detail.contains("1h pulang cepat target line tercapai"));

    Ok(())
}

#[laravel::test]
async fn new_hire_mid_period_excludes_pre_join_schedules_from_denominator(_app: Application) -> laravel::Result<()> {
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
         VALUES (81, 'YHS81081', '3200000000000081', 'Karyawan Baru Mid-Period', '2026-11-16', 1, 1, 'probation')"
    )
    .insert()
    .await?;

    // Pre-join schedules (Nov 2-6) MUST be ignored; only post-join schedules (Nov 16-20) enter denominator.
    for day in [2_u32, 3, 4, 5, 6, 16, 17, 18, 19, 20] {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES (81, CAST({d} AS date), 480, 60, true)"
        )
        .insert()
        .await?;
    }
    for day in 16..=20_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES (81, CAST({d} AS date), 'present', 0, 480)"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title)
         VALUES (81, 'ktp', 'KTP'), (81, 'kk', 'KK'), (81, 'ijazah', 'Ijazah')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, status)
         VALUES (81, 'PKWT-81', 'pkwt_1', '2026-11-16', 'active')"
    )
    .insert()
    .await?;

    let ev = evaluate_employee(
        81,
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
    )
    .await?
    .expect("new hire evaluated");

    assert!(ev.is_complete);
    assert_eq!(ev.metrics.scheduled_working_days, 5);
    assert_eq!(ev.metrics.attended_days, 5);
    assert_eq!(ev.total_score.as_deref(), Some("100.00"));
    for code in [
        "HRD-ATT", "HRD-PNC", "HRD-DSP", "HRD-REG", "HRD-TRN", "HRD-ADM", "HRD-WHC",
    ] {
        let score = ev.indicators.iter().find(|i| i.code == code).unwrap().score.as_deref();
        assert_eq!(score, Some("100.00"), "indicator {code}");
    }

    Ok(())
}

#[laravel::test]
async fn disciplinary_status_whitelist_excludes_unverified_cancelled_and_verifies_dsp_reg_matrix(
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
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, employment_status) VALUES
            (82, 'YHS82082', '3200000000000082', 'Emp Mixed SP Matrix', '2024-01-01', 1, 1, 'active'),
            (83, 'YHS83083', '3200000000000083', 'Emp Unverified Only', '2024-01-01', 1, 1, 'active'),
            (84, 'YHS84084', '3200000000000084', 'Emp Floor Clamp', '2024-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;

    for eid in [82_i64, 83, 84] {
        for day in 2..=5_u32 {
            let d = format!("2026-11-{day:02}");
            db::query!(
                "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
                 VALUES ({eid}, CAST({d} AS date), 480, 60, true)"
            )
            .insert()
            .await?;
            db::query!(
                "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
                 VALUES ({eid}, CAST({d} AS date), 'present', 0, 480)"
            )
            .insert()
            .await?;
        }
        db::query!(
            "INSERT INTO employee_documents (employee_id, document_type, title)
             VALUES ({eid}, 'ktp', 'KTP'), ({eid}, 'kk', 'KK'), ({eid}, 'ijazah', 'Ijazah')"
        )
        .insert()
        .await?;
        let cnum = format!("PKWT-{eid}");
        db::query!(
            "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, status)
             VALUES ({eid}, {cnum}, 'pkwt_1', '2024-01-01', 'active')"
        )
        .insert()
        .await?;
    }

    // Emp 82: verified Coaching (-5 DSP / 0 REG), expired SP1 (-15 DSP / -5 REG), active RegViolation (0 DSP / -15 REG),
    // PLUS unverified/cancelled/future records that MUST be excluded.
    db::query!(
        "INSERT INTO disciplinary_records
            (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES
            (82, 'sp3', 'SP3-DRAFT-82', '2026-11-01', '2027-05-01', 'Disiplin', 'Belum diverifikasi', 'draft'),
            (82, 'sp2', 'SP2-PEND-82', '2026-11-02', '2027-05-02', 'Disiplin', 'Menunggu approval', 'pending'),
            (82, 'sp1', 'SP1-CANC-82', '2026-11-03', '2027-05-03', 'Disiplin', 'Dibatalkan', 'cancelled'),
            (82, 'suspension', 'SUSP-REV-82', '2026-11-04', '2027-05-04', 'Disiplin', 'Dicabut', 'revoked'),
            (82, 'coaching', 'COACH-82', '2026-05-01', '2026-11-01', 'Disiplin', 'Coaching resmi', 'active'),
            (82, 'sp1', 'SP1-82', '2026-06-01', '2026-10-01', 'Disiplin', 'SP1 lampau', 'expired'),
            (82, 'regulation_violation', 'PP-82', '2026-11-10', '2027-05-10', 'Peraturan', 'Pelanggaran PP', 'active'),
            (82, 'sp3', 'SP3-FUT-82', '2026-12-05', '2027-06-05', 'Disiplin', 'Periode depan', 'active')"
    )
    .insert()
    .await?;

    // Emp 83: ONLY unverified / revoked / cancelled records -> 100.00 across both DSP & REG
    db::query!(
        "INSERT INTO disciplinary_records
            (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES
            (83, 'sp3', 'SP3-DRAFT-83', '2026-11-01', '2027-05-01', 'Disiplin', 'Draft', 'draft'),
            (83, 'sp2', 'SP2-REV-83', '2026-11-02', '2027-05-02', 'Disiplin', 'Revoked', 'revoked'),
            (83, 'sp1', 'SP1-CANC-83', '2026-11-03', '2027-05-03', 'Disiplin', 'Cancelled', 'cancelled')"
    )
    .insert()
    .await?;

    // Emp 84: 3x active SP3 (-150 DSP -> floor 0.00; -60 REG -> 40.00)
    for idx in 1..=3_u32 {
        let num = format!("SP3-84-{idx}");
        db::query!(
            "INSERT INTO disciplinary_records
                (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
             VALUES (84, 'sp3', {num}, '2026-11-01', '2027-05-01', 'Disiplin', 'Berat', 'active')"
        )
        .insert()
        .await?;
    }

    let map = evaluate_employees_batch(
        &[82, 83, 84],
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
    )
    .await?;

    let ev82 = &map[&82];
    let dsp82 = ev82.indicators.iter().find(|i| i.code == "HRD-DSP").unwrap();
    let reg82 = ev82.indicators.iter().find(|i| i.code == "HRD-REG").unwrap();
    assert_eq!(dsp82.score.as_deref(), Some("80.00"));
    assert_eq!(reg82.score.as_deref(), Some("80.00"));
    assert!(dsp82.detail.contains("COACH-82") && dsp82.detail.contains("SP1-82"));
    assert!(!dsp82.detail.contains("PP-82") && !dsp82.detail.contains("SP3-DRAFT-82"));
    assert!(reg82.detail.contains("SP1-82") && reg82.detail.contains("PP-82"));
    assert!(!reg82.detail.contains("COACH-82"));
    assert_eq!(ev82.total_score.as_deref(), Some("94.00"));

    let ev83 = &map[&83];
    assert_eq!(
        ev83.indicators
            .iter()
            .find(|i| i.code == "HRD-DSP")
            .unwrap()
            .score
            .as_deref(),
        Some("100.00")
    );
    assert_eq!(
        ev83.indicators
            .iter()
            .find(|i| i.code == "HRD-REG")
            .unwrap()
            .score
            .as_deref(),
        Some("100.00")
    );
    assert_eq!(ev83.total_score.as_deref(), Some("100.00"));

    let ev84 = &map[&84];
    assert_eq!(
        ev84.indicators
            .iter()
            .find(|i| i.code == "HRD-DSP")
            .unwrap()
            .score
            .as_deref(),
        Some("0.00")
    );
    assert_eq!(
        ev84.indicators
            .iter()
            .find(|i| i.code == "HRD-REG")
            .unwrap()
            .score
            .as_deref(),
        Some("40.00")
    );

    Ok(())
}

#[laravel::test]
async fn training_future_completion_and_adm_expiry_and_contract_validity(_app: Application) -> laravel::Result<()> {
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
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, employment_status) VALUES
            (85, 'YHS85085', '3200000000000085', 'Emp Expired Docs & Future Trn', '2024-01-01', 1, 1, 'active'),
            (86, 'YHS86086', '3200000000000086', 'Emp Valid Historical Contract', '2024-01-01', 1, 1, 'active'),
            (87, 'YHS87087', '3200000000000087', 'Emp Partial Docs Zero Overlap', '2024-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;

    for eid in [85_i64, 86, 87] {
        for d in ["2026-11-02", "2026-12-07"] {
            db::query!(
                "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
                 VALUES ({eid}, CAST({d} AS date), 480, 60, true)"
            )
            .insert()
            .await?;
            db::query!(
                "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
                 VALUES ({eid}, CAST({d} AS date), 'present', 0, 480)"
            )
            .insert()
            .await?;
        }
    }

    // Emp 85: Mandatory training scheduled Nov 5 but completed Dec 3 -> INCOMPLETE in Nov (0.00), COMPLETE in Dec (80.00)!
    // Excused routine training excluded from denominator.
    db::query!(
        "INSERT INTO training_records
            (employee_id, training_code, training_name, category, training_tier, scheduled_date, completed_date, is_mandatory, completion_status)
         VALUES
            (85, 'DRL-85', 'Drill K3', 'hse', 'mandatory', '2026-11-05', '2026-12-03', true, 'completed'),
            (85, 'RTN-EXC-85', 'Briefing Izin', 'sop', 'routine', '2026-11-06', NULL, false, 'excused')"
    )
    .insert()
    .await?;

    // Emp 85 docs: expired KTP (2026-10-31), valid KK, future Ijazah (2026-12-05), expired certificate (2026-10-15)
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title, issued_date, expiry_date) VALUES
            (85, 'ktp', 'KTP Lama', '2020-01-01', '2026-10-31'),
            (85, 'kk', 'KK Valid', '2020-01-01', NULL),
            (85, 'ijazah', 'Ijazah Baru', '2026-12-05', NULL),
            (85, 'certificate', 'Sertifikat Expired', '2024-01-01', '2026-10-15')"
    )
    .insert()
    .await?;
    // Emp 85 contracts: terminated + expired + future -> NONE valid in Nov 2026!
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status) VALUES
            (85, 'TERM-85', 'pkwt_1', '2026-01-01', '2026-12-31', 'terminated'),
            (85, 'OLD-85', 'pkwt_1', '2025-01-01', '2026-10-31', 'completed'),
            (85, 'FUT-85', 'pkwt_2', '2026-12-01', '2027-12-01', 'active')"
    )
    .insert()
    .await?;

    // Emp 86: all 3 core docs valid + completed contract covering Nov 2026 -> 4/4 (100.00)
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title, issued_date, expiry_date) VALUES
            (86, 'ktp', 'KTP Valid', '2020-01-01', '2027-01-01'),
            (86, 'kk', 'KK Valid', '2020-01-01', NULL),
            (86, 'ijazah', 'Ijazah Valid', '2020-01-01', NULL)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, end_date, status)
         VALUES (86, 'COMP-86', 'pkwt_1', '2026-01-01', '2026-11-30', 'completed')"
    )
    .insert()
    .await?;

    // Emp 87: incomplete docs (KTP + KK only -> 2/4 = 50.00) & no trainings -> TRN = 100.00 (zero TRN+ADM overlap)
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title) VALUES
            (87, 'ktp', 'KTP'), (87, 'kk', 'KK')"
    )
    .insert()
    .await?;

    let nov_map = evaluate_employees_batch(
        &[85, 86, 87],
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
    )
    .await?;

    // Emp 85 in Nov: TRN = 0.00 (completed_date Dec 3 > Nov 30), ADM = 25.00 (1/4 valid: KK only)
    assert_eq!(
        nov_map[&85]
            .indicators
            .iter()
            .find(|i| i.code == "HRD-TRN")
            .unwrap()
            .score
            .as_deref(),
        Some("0.00")
    );
    assert_eq!(
        nov_map[&85]
            .indicators
            .iter()
            .find(|i| i.code == "HRD-ADM")
            .unwrap()
            .score
            .as_deref(),
        Some("25.00")
    );
    assert_eq!(nov_map[&85].metrics.core_documents_fulfilled, 1);

    // Emp 86 in Nov: ADM = 100.00 (4/4)
    assert_eq!(
        nov_map[&86]
            .indicators
            .iter()
            .find(|i| i.code == "HRD-ADM")
            .unwrap()
            .score
            .as_deref(),
        Some("100.00")
    );

    // Emp 87 in Nov: ADM = 50.00 (2/4), TRN = 100.00 (independent)
    assert_eq!(
        nov_map[&87]
            .indicators
            .iter()
            .find(|i| i.code == "HRD-ADM")
            .unwrap()
            .score
            .as_deref(),
        Some("50.00")
    );
    assert_eq!(
        nov_map[&87]
            .indicators
            .iter()
            .find(|i| i.code == "HRD-TRN")
            .unwrap()
            .score
            .as_deref(),
        Some("100.00")
    );

    // Emp 85 in Dec: now completed_date Dec 3 <= Dec 31 -> TRN = 80.00; future Ijazah & future active contract become valid -> 3/4 (75.00)!
    let dec_ev85 = evaluate_employee(
        85,
        NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 12, 31).unwrap(),
    )
    .await?
    .expect("dec 85");
    assert_eq!(
        dec_ev85
            .indicators
            .iter()
            .find(|i| i.code == "HRD-TRN")
            .unwrap()
            .score
            .as_deref(),
        Some("80.00")
    );
    assert_eq!(
        dec_ev85
            .indicators
            .iter()
            .find(|i| i.code == "HRD-ADM")
            .unwrap()
            .score
            .as_deref(),
        Some("75.00")
    );

    Ok(())
}

#[laravel::test]
async fn grace_period_special_shifts_alpha_cap_rounding_nulls_and_php_rust_parity_reference(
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
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, section_id, position_id, employment_status) VALUES
            (88, 'YHS88088', '3200000000000088', 'Emp Grace & Special Shifts', '2024-01-01', 1, NULL, 1, 'active'),
            (89, 'YHS89089', '3200000000000089', 'Emp 5 Alpha Rounding & Nulls', '2024-01-01', 1, NULL, 1, 'active'),
            (90, 'YHS90090', '3200000000000090', 'Emp 3 Alpha Cap Triggered', '2024-01-01', 1, NULL, 1, 'active'),
            (91, 'YHS91091', '3200000000000091', 'Emp PHP Rust Parity Ref', '2024-01-01', 1, NULL, 1, 'active')"
    )
    .insert()
    .await?;

    // --- Emp 88: Grace period (status='present', residual late=4m -> 0 penalty), late 20m, Fri 90m break, Sat half-day 240m ---
    let shifts_88 = [
        ("2026-11-02", 480, 60, "present", 4, 476), // within 5m grace -> present, 0 WHC deduction
        ("2026-11-03", 480, 60, "late", 20, 460),   // beyond grace -> late 20m
        ("2026-11-06", 480, 90, "present", 0, 480), // Friday 90m break shift
        ("2026-11-07", 240, 0, "present", 0, 240),  // Half-day special shift
    ];
    for (d, sm, bm, st, lm, awm) in shifts_88 {
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES (88, CAST({d} AS date), {sm}, {bm}, true)"
        )
        .insert()
        .await?;
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES (88, CAST({d} AS date), {st}, {lm}, {awm})"
        )
        .insert()
        .await?;
    }

    // --- Emp 89: 1 present + 5 alpha -> 1/6 = 16.67% half-up rounding, progressive 0.00, alpha cap 55.00 ---
    for day in 2..=7_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES (89, CAST({d} AS date), 480, 60, true)"
        )
        .insert()
        .await?;
        let st = if day == 2 { "present" } else { "unexcused_absent" };
        let awm = if day == 2 { 480 } else { 0 };
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES (89, CAST({d} AS date), {st}, 0, {awm})"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title)
         VALUES (89, 'ktp', 'KTP'), (89, 'kk', 'KK'), (89, 'ijazah', 'Ijazah'), (89, 'pkwt', 'PKWT')"
    )
    .insert()
    .await?;

    // --- Emp 90: 7 present + 3 alpha -> uncapped 77.25 > 75.00 cap -> Alpha Cap ACTIVE -> 75.00 ---
    for day in 2..=11_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES (90, CAST({d} AS date), 480, 60, true)"
        )
        .insert()
        .await?;
        let st = if day <= 8 { "present" } else { "unexcused_absent" };
        let awm = if day <= 8 { 480 } else { 0 };
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES (90, CAST({d} AS date), {st}, 0, {awm})"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title)
         VALUES (90, 'ktp', 'KTP'), (90, 'kk', 'KK'), (90, 'ijazah', 'Ijazah'), (90, 'sk_pengangkatan', 'SK')"
    )
    .insert()
    .await?;

    // --- Emp 91: Canonical PHP HrdScoringService.php vs Rust parity reference dataset ---
    for day in 2..=7_u32 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES (91, CAST({d} AS date), 480, 60, true)"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO line_production_records
            (department_id, record_date, target_output, actual_output, standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes)
         VALUES
            (1, '2026-11-02', 500, 500, 20, 20, 480, 420),
            (1, '2026-11-03', 500, 300, 20, 20, 480, 450)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO attendance_records
            (employee_id, attendance_date, clock_in, clock_out, late_minutes, early_leave_minutes, actual_work_minutes, status)
         VALUES
            (91, '2026-11-02', '07:25:00', '15:30:00', 0, 60, 420, 'present'),
            (91, '2026-11-03', '08:00:00', '16:00:00', 30, 30, 420, 'late'),
            (91, '2026-11-04', '07:20:00', NULL, 0, 0, 0, 'present'),
            (91, '2026-11-05', NULL, NULL, 0, 0, 0, 'unexcused_absent'),
            (91, '2026-11-06', NULL, NULL, 0, 0, 0, 'unexcused_absent'),
            (91, '2026-11-07', NULL, NULL, 0, 0, 0, 'sick_verified')"
    )
    .insert()
    .await?;
    // Approved excused leave overrides Day 4 unexcused_absent -> zero penalty!
    db::query!(
        "INSERT INTO leave_records (employee_id, leave_type, start_date, end_date, total_days, reason, is_excused, approval_status)
         VALUES (91, 'annual', '2026-11-05', '2026-11-05', 1, 'Cuti tahunan resmi', true, 'approved')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO disciplinary_records
            (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status)
         VALUES
            (91, 'sp1', 'SP1-91', '2026-04-01', '2026-10-01', 'Disiplin', 'SP1', 'expired'),
            (91, 'coaching', 'COACH-91', '2026-08-01', '2027-02-01', 'Disiplin', 'Coaching', 'active'),
            (91, 'regulation_violation', 'PP-91', '2026-11-01', '2027-05-01', 'Peraturan', 'PP', 'active'),
            (91, 'sp3', 'SP3-DRAFT-91', '2026-11-01', '2027-05-01', 'Disiplin', 'Draft', 'draft')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO training_records
            (employee_id, training_code, training_name, category, training_tier, scheduled_date, completed_date, is_mandatory, completion_status, score)
         VALUES
            (91, 'CERT-91', 'Sertifikasi QC', 'technical', 'certification', '2026-10-10', '2026-10-15', true, 'completed', 90.00),
            (91, 'DRL-91', 'Drill APAR', 'hse', 'mandatory', '2026-11-08', '2026-11-10', true, 'completed', NULL),
            (91, 'RTN-91', 'Briefing Rutin', 'sop', 'routine', '2026-11-12', NULL, false, 'assigned', NULL)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_documents (employee_id, document_type, title) VALUES
            (91, 'ktp', 'KTP'), (91, 'kk', 'KK')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employee_contracts (employee_id, contract_number, contract_type, start_date, status)
         VALUES (91, 'PKWT-91', 'pkwt_1', '2024-01-01', 'active')"
    )
    .insert()
    .await?;

    let map = evaluate_employees_batch(
        &[88, 89, 90, 91],
        NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
    )
    .await?;

    // Verify Emp 88 (Grace period + Special shifts)
    let ev88 = &map[&88];
    assert_eq!(ev88.metrics.expected_attended_minutes, 1680);
    assert_eq!(ev88.metrics.compliant_worked_minutes, 1660);
    assert_eq!(
        ev88.indicators
            .iter()
            .find(|i| i.code == "HRD-ATT")
            .unwrap()
            .score
            .as_deref(),
        Some("100.00")
    );
    assert_eq!(
        ev88.indicators
            .iter()
            .find(|i| i.code == "HRD-PNC")
            .unwrap()
            .score
            .as_deref(),
        Some("75.00")
    );
    assert_eq!(
        ev88.indicators
            .iter()
            .find(|i| i.code == "HRD-WHC")
            .unwrap()
            .score
            .as_deref(),
        Some("98.81")
    );
    assert_eq!(ev88.total_score.as_deref(), Some("89.88"));

    // Verify Emp 89 (5 Alpha + half-up rounding 1/6 = 16.67 + nulls)
    let ev89 = &map[&89];
    assert_eq!(
        ev89.indicators
            .iter()
            .find(|i| i.code == "HRD-ATT")
            .unwrap()
            .score
            .as_deref(),
        Some("0.00")
    );
    assert_eq!(
        ev89.indicators
            .iter()
            .find(|i| i.code == "HRD-PNC")
            .unwrap()
            .score
            .as_deref(),
        Some("16.67")
    );
    assert_eq!(
        ev89.indicators
            .iter()
            .find(|i| i.code == "HRD-WHC")
            .unwrap()
            .score
            .as_deref(),
        Some("16.67")
    );
    assert_eq!(ev89.metrics.alpha_score_cap.as_deref(), Some("55.00"));
    assert_eq!(ev89.total_score.as_deref(), Some("50.00"));

    // Verify Emp 90 (3 Alpha triggers Alpha Cap 75.00 over uncapped 77.25)
    let ev90 = &map[&90];
    assert_eq!(ev90.metrics.uncapped_total_score.as_deref(), Some("77.25"));
    assert!(ev90.metrics.alpha_score_cap_applied);
    assert_eq!(ev90.total_score.as_deref(), Some("75.00"));

    // Verify Emp 91 (Exact 1:1 PHP HrdScoringService.php bcmath parity reference)
    let ev91 = &map[&91];
    let s91 = |code: &str| {
        ev91.indicators
            .iter()
            .find(|i| i.code == code)
            .unwrap()
            .score
            .as_deref()
    };
    assert_eq!(s91("HRD-ATT"), Some("83.33"));
    assert_eq!(s91("HRD-PNC"), Some("50.00"));
    assert_eq!(s91("HRD-DSP"), Some("80.00"));
    assert_eq!(s91("HRD-REG"), Some("80.00"));
    assert_eq!(s91("HRD-TRN"), Some("75.00"));
    assert_eq!(s91("HRD-ADM"), Some("75.00"));
    assert_eq!(s91("HRD-WHC"), Some("71.88"));
    assert_eq!(ev91.total_score.as_deref(), Some("73.27"));

    Ok(())
}

#[laravel::test]
async fn hrd_detail_modal_returns_employee_personal_logs_and_hides_empty_departments(
    app: Application,
) -> laravel::Result<()> {
    let hr_mgr = User::factory().create().await?;
    let model_type = SPATIE_USER_MODEL_TYPE;
    db::query!(
        "INSERT INTO permissions (id, name, guard_name) VALUES (1, 'hrd.view', 'web'), (2, 'hrd.manage', 'web')"
    )
    .insert()
    .await?;
    let mgr_id = hr_mgr.id;
    db::query!(
        "INSERT INTO model_has_permissions (permission_id, model_type, model_id)
         VALUES (1, {model_type}, {mgr_id}), (2, {model_type}, {mgr_id})"
    )
    .insert()
    .await?;

    // Dept 1 has active employees; Dept 2 has 0 active employees and MUST be omitted from filter dropdown.
    db::query!(
        "INSERT INTO departments (id, code, name, is_active) VALUES
            (1, 'SEW', 'Sewing', true),
            (2, 'EMPTY', 'Departemen Kosong', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'production_sewing', true)"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, join_date, department_id, position_id, employment_status) VALUES
            (95, 'YHS95095', '3200000000000095', 'Rani Detail HRD', '2024-01-01', 1, 1, 'active'),
            (96, 'YHS96096', '3200000000000096', 'Budi Karyawan Lain', '2024-01-01', 1, 1, 'active')"
    )
    .insert()
    .await?;

    // Seed personal attendance, leave, SP, and training for Emp 95 (plus a record for Emp 96 that MUST NOT leak into Emp 95 detailLogs).
    for eid in [95_i64, 96_i64] {
        db::query!(
            "INSERT INTO attendance_schedules (employee_id, work_date, scheduled_minutes, break_minutes, is_working_day)
             VALUES ({eid}, '2026-11-05', 480, 60, true)"
        )
        .insert()
        .await?;
    }
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, clock_in, clock_out, late_minutes, actual_work_minutes, status, notes) VALUES
            (95, '2026-11-05', '07:20:00', '16:30:00', 0, 480, 'present', 'Hadir tepat waktu Rani'),
            (96, '2026-11-05', '08:15:00', '16:30:00', 45, 435, 'late', 'Budi terlambat')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO leave_records (employee_id, leave_type, start_date, end_date, total_days, reason, is_excused, approval_status) VALUES
            (95, 'annual', '2026-11-10', '2026-11-11', 2, 'Urusan keluarga Rani', true, 'approved'),
            (96, 'sick_doctor', '2026-11-12', '2026-11-12', 1, 'Sakit Budi', true, 'approved')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO disciplinary_records (employee_id, letter_type, letter_number, issued_date, valid_until, violation_category, description, status) VALUES
            (95, 'sp1', 'SP1-RANI-01', '2026-06-01', '2026-12-01', 'Kedisiplinan', 'Terlambat berulang', 'active'),
            (96, 'sp2', 'SP2-BUDI-01', '2026-06-01', '2026-12-01', 'SOP', 'SP Budi', 'active')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO training_records (employee_id, training_code, training_name, category, training_tier, scheduled_date, completed_date, is_mandatory, completion_status, score) VALUES
            (95, 'TRN-RANI-01', 'Sertifikasi Obras Rani', 'technical', 'certification', '2026-10-01', '2026-10-02', true, 'completed', 92.50),
            (96, 'TRN-BUDI-01', 'Pelatihan Budi', 'sop', 'routine', '2026-10-05', '2026-10-05', false, 'completed', NULL)"
    )
    .insert()
    .await?;

    app.get("/hrd?month=2026-11&detail=95")
        .acting_as(&hr_mgr)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Hrd/Index")
        .equals("departments.0.name", "Sewing")
        .missing("departments.1")
        .equals("detail.employee.id", 95)
        .equals("detailLogs.attendance.0.employee_id", 95)
        .equals("detailLogs.attendance.0.notes", "Hadir tepat waktu Rani")
        .missing("detailLogs.attendance.1")
        .equals("detailLogs.leaves.0.employee_id", 95)
        .equals("detailLogs.leaves.0.reason", "Urusan keluarga Rani")
        .missing("detailLogs.leaves.1")
        .equals("detailLogs.disciplinary.0.employee_id", 95)
        .equals("detailLogs.disciplinary.0.letter_number", "SP1-RANI-01")
        .missing("detailLogs.disciplinary.1")
        .equals("detailLogs.training.0.employee_id", 95)
        .equals("detailLogs.training.0.training_code", "TRN-RANI-01")
        .missing("detailLogs.training.1");

    Ok(())
}
