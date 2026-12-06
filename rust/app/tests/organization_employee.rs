use chrono::NaiveDate;
use laravel::db;
use laravel::testing::prelude::*;
use rust_xlsxwriter::Workbook;

use app::employee::masterlist_import;
use app::employee::{
    CreateEmployeePayload, EmploymentStatus, EmploymentType, MovementType, RecordMovementPayload,
    UpdateEmployeeProfilePayload, create_employee, record_movement, search_for_picker, update_employee_profile,
};
use app::models::{SPATIE_USER_MODEL_TYPE, User};
use app::organization::{
    DepartmentPayload, PositionPayload, SectionPayload, WorkLocationPayload, save_department, save_position,
    save_section, save_work_location, toggle_department_status,
};

#[laravel::test]
async fn organization_crud_guards_circular_parent_and_active_employee_deactivation(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;

    let loc_id = save_work_location(
        WorkLocationPayload {
            id: None,
            code: "pabrik-1".into(),
            name: "Plant 1 Majalengka".into(),
            address: Some("Jl. Raya Majalengka".into()),
            city: Some("Majalengka".into()),
            is_active: true,
        },
        "Setup lokasi awal",
        Some(actor.id),
        None,
    )
    .await?;

    let parent_dept = save_department(
        DepartmentPayload {
            id: None,
            code: "prod".into(),
            name: "Produksi".into(),
            parent_id: None,
            description: None,
            is_active: true,
        },
        "Setup dept",
        Some(actor.id),
        None,
    )
    .await?;

    let child_dept = save_department(
        DepartmentPayload {
            id: None,
            code: "sew-l07".into(),
            name: "Sewing L07".into(),
            parent_id: Some(parent_dept),
            description: None,
            is_active: true,
        },
        "Setup sub-dept",
        Some(actor.id),
        None,
    )
    .await?;

    // Circular ancestry must be rejected
    let circular = save_department(
        DepartmentPayload {
            id: Some(parent_dept),
            code: "PROD".into(),
            name: "Produksi".into(),
            parent_id: Some(child_dept),
            description: None,
            is_active: true,
        },
        "Test circular",
        Some(actor.id),
        None,
    )
    .await;
    assert!(circular.is_err());

    let sec_id = save_section(
        SectionPayload {
            id: None,
            department_id: child_dept,
            code: "line-7a".into(),
            name: "Line 7A".into(),
            description: None,
            is_active: true,
        },
        "Setup seksi",
        Some(actor.id),
        None,
    )
    .await?;

    let pos_id = save_position(
        PositionPayload {
            id: None,
            department_id: child_dept,
            section_id: Some(sec_id),
            code: "op-sew".into(),
            name: "Operator Sewing".into(),
            level: 1,
            job_family: "production_sewing".into(),
            description: None,
            is_active: true,
        },
        "Setup jabatan",
        Some(actor.id),
        None,
    )
    .await?;

    // Seed an active employee in child_dept
    let _emp_id = create_employee(
        CreateEmployeePayload {
            employee_code: "YHS77001".into(),
            nik: "3202000000077001".into(),
            kk_number: None,
            education_level: None,
            full_name: "Siti Rahayu".into(),
            gender: "P".into(),
            join_date: NaiveDate::from_ymd_opt(2025, 2, 1).unwrap(),
            department_id: child_dept,
            section_id: Some(sec_id),
            position_id: pos_id,
            employment_type: EmploymentType::Pkwt,
            duty_kind: app::employee::DutyKind::Contract,
            contract_start: Some(NaiveDate::from_ymd_opt(2025, 2, 1).unwrap()),
            contract_end: Some(NaiveDate::from_ymd_opt(2026, 2, 1).unwrap()),
            supervisor_id: None,
            work_location_id: loc_id,
            employment_status: EmploymentStatus::Active,
            email: None,
            phone: Some("081234567890".into()),
            notes: None,
            decree_number: None,
            initial_reason: None,
        },
        Some(actor.id),
        None,
    )
    .await?;

    // Cannot deactivate department with active employee
    let deact = toggle_department_status(child_dept, "Nonaktifkan", Some(actor.id), None).await;
    assert!(deact.is_err());

    // Parent dept has no direct active employees -> toggle works & writes audit log
    let now_active = toggle_department_status(parent_dept, "Nonaktifkan sementara", Some(actor.id), None).await?;
    assert!(!now_active);

    app.assert_database_has(
        "audit_logs",
        json!({
            "action": "department_deactivated",
            "auditable_id": parent_dept,
        }),
    )
    .await;

    Ok(())
}

#[laravel::test]
async fn employee_lifecycle_movements_and_picker_never_match_ktp_nik(app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;

    let loc_id = save_work_location(
        WorkLocationPayload {
            id: None,
            code: "PLT1".into(),
            name: "Plant 1".into(),
            address: None,
            city: None,
            is_active: true,
        },
        "Init",
        Some(actor.id),
        None,
    )
    .await?;
    let dept1 = save_department(
        DepartmentPayload {
            id: None,
            code: "SEW-L01".into(),
            name: "Sewing L01".into(),
            parent_id: None,
            description: None,
            is_active: true,
        },
        "Init",
        Some(actor.id),
        None,
    )
    .await?;
    let dept2 = save_department(
        DepartmentPayload {
            id: None,
            code: "QC".into(),
            name: "Quality Control".into(),
            parent_id: None,
            description: None,
            is_active: true,
        },
        "Init",
        Some(actor.id),
        None,
    )
    .await?;
    let pos1 = save_position(
        PositionPayload {
            id: None,
            department_id: dept1,
            section_id: None,
            code: "OP1".into(),
            name: "Operator".into(),
            level: 1,
            job_family: "production_sewing".into(),
            description: None,
            is_active: true,
        },
        "Init",
        Some(actor.id),
        None,
    )
    .await?;
    let pos2 = save_position(
        PositionPayload {
            id: None,
            department_id: dept2,
            section_id: None,
            code: "QC1".into(),
            name: "QC Inspector".into(),
            level: 2,
            job_family: "qc_inspector".into(),
            description: None,
            is_active: true,
        },
        "Init",
        Some(actor.id),
        None,
    )
    .await?;

    let emp_id = create_employee(
        CreateEmployeePayload {
            employee_code: "YHS88001".into(),
            nik: "3209998887776661".into(),
            kk_number: None,
            education_level: None,
            full_name: "Dimas Anggara".into(),
            gender: "L".into(),
            join_date: NaiveDate::from_ymd_opt(2025, 1, 10).unwrap(),
            department_id: dept1,
            section_id: None,
            position_id: pos1,
            employment_type: EmploymentType::Pkwt,
            duty_kind: app::employee::DutyKind::Contract,
            contract_start: Some(NaiveDate::from_ymd_opt(2025, 1, 10).unwrap()),
            contract_end: Some(NaiveDate::from_ymd_opt(2026, 1, 10).unwrap()),
            supervisor_id: None,
            work_location_id: loc_id,
            employment_status: EmploymentStatus::Active,
            email: Some("dimas@yhs.local".into()),
            phone: None,
            notes: None,
            decree_number: None,
            initial_reason: None,
        },
        Some(actor.id),
        None,
    )
    .await?;

    // Profile update keeps department untouched
    update_employee_profile(
        emp_id,
        UpdateEmployeeProfilePayload {
            employee_code: "YHS88001".into(),
            nik: "3209998887776661".into(),
            kk_number: None,
            education_level: None,
            duty_kind: app::employee::DutyKind::Contract,
            full_name: "Dimas Anggara Putra".into(),
            gender: "L".into(),
            join_date: NaiveDate::from_ymd_opt(2025, 1, 10).unwrap(),
            email: Some("dimas@yhs.local".into()),
            phone: Some("081111222333".into()),
            notes: Some("Koreksi nama lengkap".into()),
        },
        "Update biodata",
        Some(actor.id),
        None,
    )
    .await?;

    // Backdated movement before join_date must fail
    let backdated = record_movement(
        emp_id,
        RecordMovementPayload {
            movement_type: MovementType::Mutation,
            effective_date: NaiveDate::from_ymd_opt(2025, 1, 1).unwrap(),
            to_department_id: Some(dept2),
            to_section_id: None,
            to_position_id: Some(pos2),
            to_work_location_id: None,
            to_employment_status: None,
            to_employment_type: None,
            to_supervisor_id: None,
            decree_number: Some("SK-ERR".into()),
            reason: "Backdate test".into(),
        },
        Some(actor.id),
        None,
    )
    .await;
    assert!(backdated.is_err());

    // Valid promotion + mutation to QC & PKWTT closes initial hiring movement on day prior (2026-05-31)
    let _mov_id = record_movement(
        emp_id,
        RecordMovementPayload {
            movement_type: MovementType::Promotion,
            effective_date: NaiveDate::from_ymd_opt(2026, 6, 1).unwrap(),
            to_department_id: Some(dept2),
            to_section_id: None,
            to_position_id: Some(pos2),
            to_work_location_id: None,
            to_employment_status: Some(EmploymentStatus::Active),
            to_employment_type: Some(EmploymentType::Pkwtt),
            to_supervisor_id: None,
            decree_number: Some("SK-PROM-88001".into()),
            reason: "Promosi ke QC Inspector & Karyawan Tetap (PKWTT)".into(),
        },
        Some(actor.id),
        None,
    )
    .await?;

    app.assert_database_has(
        "employee_movements",
        json!({
            "employee_id": emp_id,
            "movement_type": "hiring",
            "end_date": "2026-05-31",
        }),
    )
    .await;

    app.assert_database_has(
        "employees",
        json!({
            "id": emp_id,
            "department_id": dept2,
            "position_id": pos2,
            "employment_type": "pkwtt",
        }),
    )
    .await;

    // Picker searches by Nama and employee_code, NEVER by KTP nik!
    let by_name = search_for_picker("Dimas", 10).await?;
    assert_eq!(by_name.len(), 1);
    assert_eq!(by_name[0].employee_code, "YHS88001");

    let by_code = search_for_picker("88001", 10).await?;
    assert_eq!(by_code.len(), 1);

    let by_ktp = search_for_picker("3209998887776661", 10).await?;
    assert!(by_ktp.is_empty());

    Ok(())
}

#[laravel::test]
async fn masterlist_excel_importer_creates_departments_positions_employees_and_is_idempotent(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;

    save_work_location(
        WorkLocationPayload {
            id: None,
            code: "YHS-MAIN".into(),
            name: "PT YoungHyun Star".into(),
            address: None,
            city: None,
            is_active: true,
        },
        "Init",
        Some(actor.id),
        None,
    )
    .await?;

    // Build realistic PT YHS Masterlist workbook with ALL sheet
    let mut wb = Workbook::new();
    let sheet = wb.add_worksheet();
    sheet.set_name("ALL").unwrap();

    let headers = [
        "No",
        "NIK",
        "Nama",
        "Dept",
        "Jabatan",
        "Status",
        "Duty Kind",
        "Tgl Masuk",
        "JK",
        "Tgl Keluar",
        "Alasan Keluar",
        "Habis Kontrak",
        "PENDIDIKAN",
        "No KTP",
        "NO KK",
        "No Kontak",
        "Email",
    ];
    for (c, h) in headers.iter().enumerate() {
        sheet.write_string(1, c as u16, *h).unwrap();
    }

    // Row 1: Active Sewing L07 Kontrak
    sheet.write_string(2, 1, "YHS15348").unwrap();
    sheet.write_string(2, 2, "Dimas A").unwrap();
    sheet.write_string(2, 3, "Sewing.L7").unwrap();
    sheet.write_string(2, 4, "Operator").unwrap();
    sheet.write_string(2, 5, "Kerja").unwrap();
    sheet.write_string(2, 6, "Kontrak").unwrap();
    sheet.write_string(2, 7, "2024-03-15").unwrap();
    sheet.write_string(2, 8, "L").unwrap();
    sheet.write_string(2, 11, "2026-03-15").unwrap();
    sheet.write_string(2, 12, "SMA").unwrap();
    sheet.write_string(2, 13, "3202000015348001").unwrap();
    sheet.write_string(2, 14, "3202000015348099").unwrap();
    sheet.write_string(2, 15, "81234567890").unwrap();

    // Row 2: Active Security All-in -> duty_kind=all_in, remains pkwt with Habis Kontrak preserved!
    sheet.write_string(3, 1, "YHS10002").unwrap();
    sheet.write_string(3, 2, "Joko Santoso").unwrap();
    sheet.write_string(3, 3, "Security").unwrap();
    sheet.write_string(3, 4, "Komandan Regu").unwrap();
    sheet.write_string(3, 5, "Kerja").unwrap();
    sheet.write_string(3, 6, "All-in").unwrap();
    sheet.write_string(3, 7, "2021-06-01").unwrap();
    sheet.write_string(3, 8, "L").unwrap();
    sheet.write_string(3, 11, "2027-06-01").unwrap();
    sheet.write_string(3, 12, "D3").unwrap();
    sheet.write_string(3, 13, "3202000010002001").unwrap();
    sheet.write_string(3, 14, "3202000010002099").unwrap();

    // Row 3: Exited employee (Keluar / Mengundurkan Diri) -> 2 movements (hiring + status_change)
    sheet.write_string(4, 1, "YHS10003").unwrap();
    sheet.write_string(4, 2, "Rini Lama").unwrap();
    sheet.write_string(4, 3, "QC").unwrap();
    sheet.write_string(4, 4, "QC Inspector").unwrap();
    sheet.write_string(4, 5, "Keluar").unwrap();
    sheet.write_string(4, 6, "Kontrak").unwrap();
    sheet.write_string(4, 7, "2023-01-01").unwrap();
    sheet.write_string(4, 8, "P").unwrap();
    sheet.write_string(4, 9, "2025-12-31").unwrap();
    sheet.write_string(4, 10, "Mengundurkan Diri").unwrap();

    let bytes = wb.save_to_buffer().unwrap();

    let r1 = masterlist_import::import_from_bytes(&bytes, "masterlist.xlsx", true, Some(actor.id), None).await?;
    assert_eq!(r1.total_read, 3);
    assert_eq!(r1.created, 3);
    assert_eq!(r1.updated, 0);
    assert_eq!(r1.active_imported, 2);
    assert_eq!(r1.exited_imported, 1);
    assert_eq!(r1.sections_created, 3); // SEW-L07, SEC, QC
    assert_eq!(r1.positions_created, 3);

    app.assert_database_has("departments", json!({ "code": "SEW-L07", "name": "Sewing L07" }))
        .await;
    app.assert_database_has(
        "employees",
        json!({
            "employee_code": "YHS15348",
            "phone": "081234567890",
            "employment_type": "pkwt",
            "duty_kind": "contract",
            "kk_number": "3202000015348099",
            "education_level": "SMA",
            "employment_status": "active",
        }),
    )
    .await;
    app.assert_database_has(
        "employees",
        json!({
            "employee_code": "YHS10002",
            "employment_type": "pkwt",
            "duty_kind": "all_in",
            "contract_end": "2027-06-01",
            "kk_number": "3202000010002099",
            "education_level": "D3",
        }),
    )
    .await;
    app.assert_database_has(
        "employees",
        json!({
            "employee_code": "YHS10003",
            "employment_status": "resigned",
        }),
    )
    .await;
    // Masterlist KTP, KK, Ijazah docs are automatically synced for HRD-ADM 4/4
    let docs_cnt_15348: i64 = db::query!(
        "SELECT COUNT(*) FROM employee_documents d JOIN employees e ON e.id = d.employee_id
         WHERE e.employee_code = 'YHS15348' AND d.document_type IN ('ktp','kk','ijazah')"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(docs_cnt_15348, 3);

    // Re-importing the exact same file is 100% idempotent (0 created, 3 updated)
    let r2 = masterlist_import::import_from_bytes(&bytes, "masterlist.xlsx", true, Some(actor.id), None).await?;
    assert_eq!(r2.created, 0);
    assert_eq!(r2.updated, 3);
    assert_eq!(r2.sections_created, 0);
    assert_eq!(r2.positions_created, 0);

    Ok(())
}

#[laravel::test]
async fn organization_employees_history_and_picker_http_routes_enforce_rbac(app: Application) -> laravel::Result<()> {
    let viewer = User::factory().create().await?;
    let outsider = User::factory().create().await?;
    let model_type = SPATIE_USER_MODEL_TYPE;
    let viewer_id = viewer.id;

    db::query!(
        "INSERT INTO permissions (id, name, guard_name) VALUES
           (1, 'organization.view', 'web'),
           (2, 'employees.view-any', 'web'),
           (3, 'movements.view-any', 'web')"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO model_has_permissions (permission_id, model_type, model_id) VALUES
           (1, {model_type}, {viewer_id}),
           (2, {model_type}, {viewer_id}),
           (3, {model_type}, {viewer_id})"
    )
    .insert()
    .await?;

    let loc_id = save_work_location(
        WorkLocationPayload {
            id: None,
            code: "LOC1".into(),
            name: "Plant 1".into(),
            address: None,
            city: None,
            is_active: true,
        },
        "Init",
        Some(viewer_id),
        None,
    )
    .await?;
    let dept_id = save_department(
        DepartmentPayload {
            id: None,
            code: "SEW-L05".into(),
            name: "Sewing L05".into(),
            parent_id: None,
            description: None,
            is_active: true,
        },
        "Init",
        Some(viewer_id),
        None,
    )
    .await?;
    let pos_id = save_position(
        PositionPayload {
            id: None,
            department_id: dept_id,
            section_id: None,
            code: "OP5".into(),
            name: "Operator".into(),
            level: 1,
            job_family: "production_sewing".into(),
            description: None,
            is_active: true,
        },
        "Init",
        Some(viewer_id),
        None,
    )
    .await?;
    create_employee(
        CreateEmployeePayload {
            employee_code: "YHS55001".into(),
            nik: "3201112223334445".into(),
            kk_number: None,
            education_level: None,
            full_name: "Nadia Kartika".into(),
            gender: "P".into(),
            join_date: NaiveDate::from_ymd_opt(2025, 4, 1).unwrap(),
            department_id: dept_id,
            section_id: None,
            position_id: pos_id,
            employment_type: EmploymentType::Pkwtt,
            duty_kind: app::employee::DutyKind::AllIn,
            contract_start: None,
            contract_end: None,
            supervisor_id: None,
            work_location_id: loc_id,
            employment_status: EmploymentStatus::Active,
            email: None,
            phone: None,
            notes: None,
            decree_number: None,
            initial_reason: None,
        },
        Some(viewer_id),
        None,
    )
    .await?;

    // Outsider gets 403 on all protected pages
    app.get("/organization").acting_as(&outsider).await.assert_forbidden();
    app.get("/employees").acting_as(&outsider).await.assert_forbidden();
    app.get("/employment-history")
        .acting_as(&outsider)
        .await
        .assert_forbidden();

    // Viewer renders Inertia pages cleanly and hides KTP nik when lacking employees.update
    app.get("/organization")
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Organization/Index")
        .equals("canManage", false);

    app.get("/employees")
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Employees/Index")
        .equals("stats.pkwtt", 1)
        .equals("employees.rows.0.employee_code", "YHS55001")
        .equals("employees.rows.0.employment_type_label", "Karyawan Tetap (PKWTT)")
        .equals("employees.rows.0.nik", serde_json::Value::Null);

    app.get("/employment-history")
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Employees/History")
        .equals("movements.total", 1);

    // Picker JSON search matches Nama & employee_code, never KTP nik
    app.get("/employees/search?q=Nadia")
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_json_path("0.employee_code", "YHS55001");

    app.get("/employees/search?q=3201112223334445")
        .acting_as(&viewer)
        .await
        .assert_ok()
        .assert_json(json!([]));

    Ok(())
}
