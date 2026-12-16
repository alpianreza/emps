use app::hrd::{absence_excel_import, fingerprint_import};
use app::models::User;
use laravel::db;
use laravel::testing::prelude::*;
use rust_xlsxwriter::Workbook;

async fn seed_departments_and_employees() -> laravel::Result<()> {
    db::query!(
        "INSERT INTO departments (id, code, name, is_active) VALUES
            (1, 'SEW-L07', 'Sewing L07', true),
            (2, 'SEC', 'Security', true),
            (3, 'QC', 'Quality Control', true)"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, gender, join_date, department_id, position_id, employment_type, work_location_id, employment_status) VALUES
            (101, 'YHS14106', '3202110000014106', 'Ani Jahit', 'P', '2024-01-01', 1, 1, 'pkwt', 1, 'active'),
            (102, 'YHS13960', '3202110000013960', 'Solih Security', 'L', '2022-01-01', 2, 1, 'pkwtt', 1, 'active'),
            (103, 'YHS15348', '3202110000015348', 'Dimas Arya Putra', 'L', '2024-06-01', 3, 1, 'pkwt', 1, 'active'),
            (104, 'YHS15803', '3202110000015803', 'Jihan', 'P', '2024-06-01', 1, 1, 'pkwt', 1, 'active'),
            (105, 'YHS14991', '3202110000014991', 'Wina Nurhayati', 'P', '2024-06-01', 1, 1, 'pkwt', 1, 'active'),
            (106, 'YHS14060', '3202110000014060', 'Anggi Handayani', 'P', '2024-06-01', 1, 1, 'pkwt', 1, 'active'),
            (107, 'YHS16330', '3202110000016330', 'Revan', 'L', '2024-06-01', 1, 1, 'pkwt', 1, 'active'),
            (108, 'YHS15001', '3202110000015001', 'Budi Terkunci', 'L', '2024-06-01', 1, 1, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    Ok(())
}

#[laravel::test]
async fn raw_fingerprint_csv_importer_handles_regular_overtime_friday_absent_and_security_3_shifts(
    app: Application,
) -> laravel::Result<()> {
    seed_departments_and_employees().await?;
    let actor = User::factory().create().await?;

    // Build realistic PT YHS 3-column headerless fingerprint log CSV:
    // - Thu 2026-11-05: Ani morning OT (<06:30) + rapid double-tap dedup within 10m + normal checkout
    // - Fri 2026-11-06: Ani late (07:45 -> 15m late) + Friday 17:00 checkout (90m break -> 465m net)
    // - Sat 2026-11-07: Ani weekend overtime (Lembur Hari Libur)
    // - Mon 2026-11-09: Ani no scan -> unexcused_absent (last_completed_date = 2026-11-09 because >=20?
    //   Wait: single employee has <20 PULANG on max_date 2026-11-10 so 2026-11-09 is completed!)
    // - Tue 2026-11-10: Ani partial morning scan only (max_date has 0 PULANG -> not falsely absent)
    // - Security Solih (PIN 13960): Overnight Shift 3 on Thu 2026-11-05 22:55 -> Fri 2026-11-06 07:05!
    //   Plus rest days -> SEC-OFF (is_working_day = false, NOT absent)
    let csv_data = concat!(
        "\u{feff}2026-11-05 06:15:00,MASUK,14106\n",
        "2026-11-05 06:18:00,MASUK,14106\n", // deduped rapid tap
        "2026-11-05 16:35:00,PULANG,14106\n",
        "2026-11-06 07:45:00,MASUK,14106\n",
        "2026-11-06 17:00:00,PULANG,14106\n",
        "2026-11-07 08:00:00,MASUK,14106\n",
        "2026-11-07 15:00:00,PULANG,14106\n",
        "2026-11-09 07:20:00,MASUK,15348\n", // another employee worked Mon 09-11 so it's a completed factory day!
        "2026-11-09 16:35:00,PULANG,15348\n",
        "2026-11-10 07:20:00,MASUK,14106\n",
        "2026-11-05 22:55:00,MASUK,13960\n",
        "2026-11-06 07:05:00,PULANG,13960\n",
        "2026-11-05 07:00:00,MASUK,99999\n", // unmatched PIN
    );

    assert!(fingerprint_import::is_raw_machine_csv(csv_data.as_bytes()));

    let report = fingerprint_import::import_from_bytes(csv_data.as_bytes(), "fp-nov.csv", Some(actor.id), None).await?;

    assert_eq!(report.matched_employees, 3);
    assert_eq!(report.security_employees, 1);
    assert_eq!(report.morning_overtime_days, 1);
    assert_eq!(report.holiday_overtime_days, 1);
    assert_eq!(report.late_days, 1);
    assert_eq!(report.absent_days, 3); // Ani on Mon 09-11 + Dimas on Thu 05-11 & Fri 06-11
    assert_eq!(report.security_shifts_imported, 1); // Shift 3 overnight
    assert_eq!(report.unmatched_pins, vec!["99999"]);

    // Verify Ani Thu 05-11: morning OT -> 0 late, clock_in 06:15 (earliest tap kept!)
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 101,
            "attendance_date": "2026-11-05",
            "status": "present",
            "late_minutes": 0,
        }),
    )
    .await;

    // Verify Ani Fri 06-11: late 15m, Friday 90m break -> 555 gross - 90 = 465 net mins
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 101,
            "attendance_date": "2026-11-06",
            "status": "late",
            "late_minutes": 15,
            "actual_work_minutes": 465,
        }),
    )
    .await;

    // Verify Ani Mon 09-11 auto-marked unexcused_absent
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 101,
            "attendance_date": "2026-11-09",
            "status": "unexcused_absent",
        }),
    )
    .await;

    // Verify Security Solih overnight Shift 3 anchored on 2026-11-05 (490 mins worked, 0 late)
    app.assert_database_has(
        "attendance_schedules",
        json!({
            "employee_id": 102,
            "work_date": "2026-11-05",
            "shift_code": "SEC-SHIFT-3",
            "is_working_day": true,
        }),
    )
    .await;
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 102,
            "attendance_date": "2026-11-05",
            "status": "present",
            "late_minutes": 0,
            "actual_work_minutes": 490,
        }),
    )
    .await;
    // Security off day on 2026-11-06 is SEC-OFF (is_working_day = false), NOT absent
    app.assert_database_has(
        "attendance_schedules",
        json!({
            "employee_id": 102,
            "work_date": "2026-11-06",
            "shift_code": "SEC-OFF",
            "is_working_day": false,
        }),
    )
    .await;
    app.assert_database_missing(
        "attendance_records",
        json!({
            "employee_id": 102,
            "attendance_date": "2026-11-06",
        }),
    )
    .await;

    // Audit log recorded
    app.assert_database_has(
        "audit_logs",
        json!({
            "user_id": actor.id,
            "action": "hrd_fingerprint_raw_csv_imported",
        }),
    )
    .await;

    Ok(())
}

#[laravel::test]
async fn fingerprint_confirm_overwrite_guard_returns_validation_error_instead_of_sql_crash(
    _app: Application,
) -> laravel::Result<()> {
    seed_departments_and_employees().await?;
    let actor = User::factory().create().await?;

    let csv_data = concat!(
        "2026-11-05 07:15:00,MASUK,14106\n",
        "2026-11-05 16:35:00,PULANG,14106\n",
    );

    // 1. First import with confirm_overwrite = false succeeds cleanly (no jsonb_to_recordset crash!)
    let first = fingerprint_import::import_from_bytes_confirmed(
        csv_data.as_bytes(),
        "fp-first.csv",
        Some(actor.id),
        None,
        false,
    )
    .await?;
    assert_eq!(first.matched_employees, 1);

    // 2. Re-uploading overlapping dates with confirm_overwrite = false must return validation error
    let blocked = fingerprint_import::import_from_bytes_confirmed(
        csv_data.as_bytes(),
        "fp-second.csv",
        Some(actor.id),
        None,
        false,
    )
    .await;
    let err_msg = blocked.expect_err("re-import without confirm_overwrite must fail").to_string();
    assert!(
        err_msg.contains("Konfirmasi timpaan diperlukan"),
        "expected confirm_overwrite validation error, got: {err_msg}"
    );

    // 3. Re-uploading with confirm_overwrite = true succeeds
    let confirmed = fingerprint_import::import_from_bytes_confirmed(
        csv_data.as_bytes(),
        "fp-second.csv",
        Some(actor.id),
        None,
        true,
    )
    .await?;
    assert_eq!(confirmed.matched_employees, 1);

    Ok(())
}

fn setup_headers_and_merges(
    ws: &mut rust_xlsxwriter::Worksheet,
    end_row_0based: u32,
) -> Result<(), rust_xlsxwriter::XlsxError> {
    let fmt = rust_xlsxwriter::Format::new();
    ws.merge_range(1, 1, end_row_0based, 1, "ALPA", &fmt)?;
    ws.merge_range(1, 5, end_row_0based, 5, "SAKIT", &fmt)?;
    ws.merge_range(1, 10, end_row_0based, 10, "CUTI & IZIN", &fmt)?;
    Ok(())
}

fn build_synthetic_absence_workbook() -> Vec<u8> {
    let mut wb = Workbook::new();

    // Sheet 0: empty Sheet2 -> ignored
    let s0 = wb.add_worksheet();
    s0.set_name("Sheet2").unwrap();

    // Sheet 1: '12-11-2026' -> Jihan unrelated ALPA (must STAY ALPA!)
    let s12 = wb.add_worksheet();
    s12.set_name("12-11-2026").unwrap();
    setup_headers_and_merges(s12, 20).unwrap();
    s12.write_string(1, 2, "YHS15803").unwrap();
    s12.write_string(1, 3, "Jihan").unwrap();
    s12.write_string(1, 4, "Sewing L07").unwrap();

    // Sheet 2: '24-11-2026' -> Jihan ALPA (day 1 of sick streak)
    let s24 = wb.add_worksheet();
    s24.set_name("24-11-2026").unwrap();
    setup_headers_and_merges(s24, 20).unwrap();
    s24.write_string(1, 2, "YHS15803").unwrap();
    s24.write_string(1, 3, "Jihan").unwrap();

    // Sheet 3: '25-11-2026 ' (trailing space!) -> Jihan ALPA 2x
    let s25 = wb.add_worksheet();
    s25.set_name("25-11-2026 ").unwrap();
    setup_headers_and_merges(s25, 20).unwrap();
    s25.write_string(1, 2, "YHS15803").unwrap();
    s25.write_string(1, 3, "Jihan 2x").unwrap();

    // Sheet 4: '26-11-2026' -> Jihan SAKIT 3x with multi-line diagnosis!
    let s26 = wb.add_worksheet();
    s26.set_name("26-11-2026").unwrap();
    setup_headers_and_merges(s26, 20).unwrap();
    s26.write_string(1, 6, "YHS15803").unwrap();
    s26.write_string(1, 7, "Jihan 3x").unwrap();
    s26.write_string(1, 8, "Sewing L07").unwrap();
    s26.write_string(1, 9, "SINUSITIS (Radang").unwrap();
    // Multi-line wrapped diagnosis continuation (empty G, text in J)
    s26.write_string(2, 9, "rongga sinus)").unwrap();

    // Sheet 5: '27-11-2026  ' (Friday, trailing spaces!) ->
    //   ALPA: YHS15348 Dimas A (retroactively becomes SAKIT from 30-11 2x!)
    //   ALPA: YHS14991 Wina (conflict: has fingerprint LATE scan!)
    //   ALPA: YHS15001 Budi (locked record!)
    //   CUTI: YHS14060 Anggi (Cuti Melahirkan) + YHS16330 Revan (Ijin)
    //   Scratchpad below merge (row 22) & Col R -> MUST BE IGNORED!
    let s27 = wb.add_worksheet();
    s27.set_name("27-11-2026  ").unwrap();
    setup_headers_and_merges(s27, 20).unwrap();
    s27.write_string(1, 2, "YHS15348").unwrap();
    s27.write_string(1, 3, "Dimas A").unwrap();
    s27.write_string(2, 2, "YHS14991").unwrap();
    s27.write_string(2, 3, "Wina N").unwrap();
    s27.write_string(3, 2, "YHS15001").unwrap();
    s27.write_string(3, 3, "Budi T").unwrap();
    s27.write_string(1, 11, "YHS14060").unwrap();
    s27.write_string(1, 12, "Anggi H").unwrap();
    s27.write_string(1, 13, "Cuti Melahirkan").unwrap();
    s27.write_string(2, 11, "YHS16330").unwrap();
    s27.write_string(2, 12, "Revan").unwrap();
    s27.write_string(2, 13, "Ijin").unwrap();
    // Scratchpad traps below merge & Col R
    s27.write_string(22, 2, "YHS14106").unwrap();
    s27.write_string(22, 3, "Yeni A (14892)").unwrap();
    s27.write_string(2, 17, "YHS14106").unwrap();

    // Sheet 6: '30-11-2026 ' (Monday) ->
    //   SAKIT: YHS15348 Dimas A 2x (DYSPEPSIA (Maag)) -> promotes Fri 27-11!
    //   CUTI: YHS14060 Anggi (Cuti Melahirkan) -> bridges weekend Fri 27 + Mon 30 = 2 working days!
    let s30 = wb.add_worksheet();
    s30.set_name("30-11-2026 ").unwrap();
    setup_headers_and_merges(s30, 20).unwrap();
    s30.write_string(1, 6, "YHS15348").unwrap();
    s30.write_string(1, 7, "Dimas A 2x").unwrap();
    s30.write_string(1, 8, "QC").unwrap();
    s30.write_string(1, 9, "DYSPEPSIA (Maag)").unwrap();
    s30.write_string(1, 11, "YHS14060").unwrap();
    s30.write_string(1, 12, "Anggi H").unwrap();
    s30.write_string(1, 13, "Cuti Melahirkan").unwrap();

    // Sheet 7: '30-10-2026 ' -> out of period for 2026-11
    let soct = wb.add_worksheet();
    soct.set_name("30-10-2026 ").unwrap();
    setup_headers_and_merges(soct, 20).unwrap();
    soct.write_string(1, 2, "YHS15348").unwrap();

    // Sheet 8: Sheet3 -> ignored email template
    let s3 = wb.add_worksheet();
    s3.set_name("Sheet3").unwrap();
    s3.write_string(1, 1, "Dear All, Absent Report 2023").unwrap();

    wb.save_to_buffer().unwrap()
}

#[laravel::test]
async fn daily_absence_excel_importer_handles_dry_run_retroactive_sakit_nx_conflicts_weekends_and_idempotency(
    app: Application,
) -> laravel::Result<()> {
    seed_departments_and_employees().await?;
    let actor = User::factory().create().await?;

    // Seed prior fingerprint records on Fri 2026-11-27 & Mon 2026-11-30:
    // - Dimas: unexcused_absent on both days (reconciled to sick_verified!)
    // - Wina: real LATE scan on 27-11 (Rule A1: preserved & flagged as conflict!)
    // - Budi: locked record on 27-11 (skipped!)
    // - Revan: unexcused_absent on 27-11 (Rule A2: Ijin -> excused_leave!)
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, clock_in, clock_out, late_minutes, status, source, is_locked) VALUES
            (103, '2026-11-27', NULL, NULL, 0, 'unexcused_absent', 'fingerprint_import', false),
            (103, '2026-11-30', NULL, NULL, 0, 'unexcused_absent', 'fingerprint_import', false),
            (105, '2026-11-27', '08:21:58', '15:33:26', 51, 'late', 'fingerprint_import', false),
            (107, '2026-11-27', NULL, NULL, 0, 'unexcused_absent', 'fingerprint_import', false),
            (108, '2026-11-27', NULL, NULL, 0, 'unexcused_absent', 'fingerprint_import', true)"
    )
    .insert()
    .await?;

    let xlsx_bytes = build_synthetic_absence_workbook();

    // 1. Dry-Run Preview writes ZERO rows to DB
    let preview = absence_excel_import::preview_from_bytes(&xlsx_bytes, "detail_absen.xlsx", Some("2026-11")).await?;

    assert!(preview.dry_run);
    assert_eq!(preview.total_sheets_in_workbook, 9);
    assert_eq!(preview.total_date_sheets_found, 7);
    assert_eq!(preview.processed_sheets.len(), 6);
    assert_eq!(preview.out_of_period_sheets.len(), 1);
    assert_eq!(preview.out_of_period_sheets[0].sheet, "30-10-2026");
    assert_eq!(preview.ignored_sheets, vec!["Sheet2", "Sheet3"]);
    assert_eq!(preview.merged_multiline_diagnoses, 1);
    assert_eq!(preview.retroactive_reclassifications_count, 3); // Dimas 27-11 + Jihan 24-11 & 25-11
    assert_eq!(preview.conflicts_count, 1);
    assert_eq!(preview.conflicts[0].employee_code, "YHS14991");
    assert_eq!(preview.conflicts[0].clock_in.as_deref(), Some("08:21"));
    assert_eq!(preview.skipped_locked, 1);
    app.assert_database_count("leave_records", 0).await;

    // 2. Commit Import
    let res = absence_excel_import::import_from_bytes(
        &xlsx_bytes,
        "detail_absen.xlsx",
        Some("2026-11"),
        Some(actor.id),
        None,
    )
    .await?;

    assert!(!res.dry_run);
    assert_eq!(res.retroactive_reclassifications_count, 3);
    assert_eq!(res.reconciled_from_absent, 3); // Dimas x2 + Revan x1

    // Scratchpad employee YHS14106 (id 101) was NEVER imported!
    app.assert_database_missing("attendance_records", json!({ "employee_id": 101 }))
        .await;

    // Dimas YHS15348 (id 103): BOTH Fri 27-11 AND Mon 30-11 are sick_verified!
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 103,
            "attendance_date": "2026-11-27",
            "status": "sick_verified",
            "source": "hrd_absence_excel",
        }),
    )
    .await;
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 103,
            "attendance_date": "2026-11-30",
            "status": "sick_verified",
        }),
    )
    .await;
    // Dimas LeaveRecord bridges weekend Fri 27-11 -> Mon 30-11 with total_days = 2 (Sat/Sun excluded!)
    app.assert_database_has(
        "leave_records",
        json!({
            "employee_id": 103,
            "leave_type": "sick_doctor",
            "start_date": "2026-11-27",
            "end_date": "2026-11-30",
            "total_days": 2,
            "approval_status": "approved",
            "is_excused": true,
        }),
    )
    .await;

    // Jihan YHS15803 (id 104): 12-11 stays ALPA, 24..26-11 all sick_verified with merged multi-line diagnosis!
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 104,
            "attendance_date": "2026-11-12",
            "status": "unexcused_absent",
        }),
    )
    .await;
    app.assert_database_has(
        "leave_records",
        json!({
            "employee_id": 104,
            "leave_type": "sick_doctor",
            "start_date": "2026-11-24",
            "end_date": "2026-11-26",
            "total_days": 3,
            "reason": "Sakit: SINUSITIS (Radang rongga sinus)",
        }),
    )
    .await;

    // Wina YHS14991 (id 105): fingerprint LATE scan preserved (Rule A1!)
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 105,
            "attendance_date": "2026-11-27",
            "status": "late",
            "source": "fingerprint_import",
        }),
    )
    .await;

    // Anggi YHS14060 (id 106): Cuti Melahirkan Fri 27 + Mon 30 = 1 LeaveRecord, total_days = 2!
    app.assert_database_has(
        "leave_records",
        json!({
            "employee_id": 106,
            "leave_type": "maternity",
            "start_date": "2026-11-27",
            "end_date": "2026-11-30",
            "total_days": 2,
        }),
    )
    .await;

    // Revan YHS16330 (id 107): 'Ijin' -> excused_leave (Rule A2!)
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 107,
            "attendance_date": "2026-11-27",
            "status": "excused_leave",
        }),
    )
    .await;

    // Budi YHS15001 (id 108): locked record untouched
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 108,
            "attendance_date": "2026-11-27",
            "status": "unexcused_absent",
            "source": "fingerprint_import",
            "is_locked": true,
        }),
    )
    .await;

    // 3. Idempotent re-upload creates 0 duplicate LeaveRecords!
    let second = absence_excel_import::import_from_bytes(
        &xlsx_bytes,
        "detail_absen.xlsx",
        Some("2026-11"),
        Some(actor.id),
        None,
    )
    .await?;

    assert_eq!(second.leave_sync.created, 0);
    assert_eq!(second.leave_sync.updated, 0);
    assert_eq!(second.leave_sync.unchanged, 4); // Dimas, Jihan, Anggi, Revan
    app.assert_database_count("leave_records", 4).await;

    Ok(())
}

#[laravel::test]
async fn incremental_single_sheet_sakit_2x_promotes_previous_excel_alpa_in_db(app: Application) -> laravel::Result<()> {
    seed_departments_and_employees().await?;
    let actor = User::factory().create().await?;

    // Day 1 upload: ONLY Fri 27-11 with Dimas ALPA
    let mut wb1 = Workbook::new();
    let ws1 = wb1.add_worksheet();
    ws1.set_name("27-11-2026").unwrap();
    setup_headers_and_merges(ws1, 20).unwrap();
    ws1.write_string(1, 2, "YHS15348").unwrap();
    ws1.write_string(1, 3, "Dimas A").unwrap();
    let bytes1 = wb1.save_to_buffer().unwrap();

    absence_excel_import::import_from_bytes(&bytes1, "day1.xlsx", Some("2026-11"), Some(actor.id), None).await?;
    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 103,
            "attendance_date": "2026-11-27",
            "status": "unexcused_absent",
        }),
    )
    .await;

    // Day 2 upload: ONLY Mon 30-11 with Dimas SAKIT 2x (27-11 not in workbook!)
    let mut wb2 = Workbook::new();
    let ws2 = wb2.add_worksheet();
    ws2.set_name("30-11-2026").unwrap();
    setup_headers_and_merges(ws2, 20).unwrap();
    ws2.write_string(1, 6, "YHS15348").unwrap();
    ws2.write_string(1, 7, "Dimas A 2x").unwrap();
    ws2.write_string(1, 9, "DYSPEPSIA").unwrap();
    let bytes2 = wb2.save_to_buffer().unwrap();

    let res2 =
        absence_excel_import::import_from_bytes(&bytes2, "day2.xlsx", Some("2026-11"), Some(actor.id), None).await?;

    assert_eq!(res2.retroactive_reclassifications_count, 1);
    assert!(res2.retroactive_reclassifications[0].via_db_fallback);

    app.assert_database_has(
        "attendance_records",
        json!({
            "employee_id": 103,
            "attendance_date": "2026-11-27",
            "status": "sick_verified",
        }),
    )
    .await;
    app.assert_database_has(
        "leave_records",
        json!({
            "employee_id": 103,
            "start_date": "2026-11-27",
            "end_date": "2026-11-30",
            "total_days": 2,
        }),
    )
    .await;

    Ok(())
}
