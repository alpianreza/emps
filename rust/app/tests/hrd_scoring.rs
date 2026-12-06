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
async fn lifetime_sp_counts_lifetime_trainings_and_custom_training_categories(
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

    let saved_cat_name: Option<String> = db::query!(
        "SELECT name FROM training_categories WHERE code = 'kualitas_obras_ekspor' LIMIT 1"
    )
    .scalar()
    .await?;
    assert_eq!(saved_cat_name.as_deref(), Some("Kualitas Obras Ekspor"));

    let saved_trn_cat: Option<String> = db::query!(
        "SELECT category FROM training_records WHERE training_code = 'TRN-CUSTOM-01' LIMIT 1"
    )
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
