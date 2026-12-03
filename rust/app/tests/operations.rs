use chrono::NaiveDate;
use laravel::db;
use laravel::http::client::Attachment;
use laravel::testing::prelude::*;
use serde_json::json;

use app::governance::{SystemSettingsValues, create_period, lock_period, update_settings};
use app::models::{SPATIE_USER_MODEL_TYPE, User};
use app::operations::five_s::{AuditFindingInput, RecordFiveSAuditPayload};
use app::operations::hse::{RecordSafetyInspectionPayload, RecordViolationPayload};
use app::operations::ie::{PublishSmvStandardPayload, RecordSkillAssessmentPayload, SkillCategoryPayload};
use app::operations::production::{
    ProductionOperationPayload, ProductionOrderPayload, RecordDowntimePayload, RecordLineProductionPayload,
    RecordProductionOutputPayload, RecordWorkingHourPayload,
};
use app::operations::qc::{DefectLineInput, RecordLineQcPayload, RecordQcInspectionPayload};
use app::operations::{five_s, hse, ie, production, qc};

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

async fn seed_core_org() -> laravel::Result<()> {
    db::query!(
        "INSERT INTO departments (id, code, name, is_active)
         VALUES
           (1, 'SEW-L1', 'Sewing Line 1', true),
           (2, 'SEW-L2', 'Sewing Line 2', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO sections (id, department_id, code, name, is_active)
         VALUES
           (1, 1, 'S1', 'Section 1', true),
           (2, 2, 'S2', 'Section 2', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (1, 1, 'OP-SEW', 'Operator Sewing', 1, 'production_sewing', true)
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

async fn seed_employee(
    id: i64,
    code: &str,
    nik: &str,
    name: &str,
    dept_id: i64,
    sec_id: Option<i64>,
) -> laravel::Result<()> {
    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            ({id}, {code}, {nik}, {name}, 'P', '2024-01-15', {dept_id}, {sec_id},
             1, 'pkwt', 1, 'active')
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;
    Ok(())
}

fn hse_checklist_all(val: bool) -> serde_json::Value {
    json!({
        "ppe_worn": val,
        "machine_guard": val,
        "safety_sop": val,
        "cable_electrical": val,
        "ergonomic_posture": val,
        "emergency_access": val,
    })
}

fn five_s_checklist(
    seiri: [bool; 4],
    seiton: [bool; 4],
    seiso: [bool; 4],
    seiketsu: [bool; 4],
    shitsuke: [bool; 4],
) -> serde_json::Value {
    json!({
        "seiri": {
            "no_unused_items": seiri[0],
            "reject_bin_clear": seiri[1],
            "tools_essential_only": seiri[2],
            "aisle_clear": seiri[3],
        },
        "seiton": {
            "tools_labeled": seiton[0],
            "wip_aligned": seiton[1],
            "doc_in_holder": seiton[2],
            "chair_cable_neat": seiton[3],
        },
        "seiso": {
            "machine_clean": seiso[0],
            "floor_clean": seiso[1],
            "needle_tray_clean": seiso[2],
            "cleaning_tools_ready": seiso[3],
        },
        "seiketsu": {
            "visual_std_followed": seiketsu[0],
            "checklist_updated": seiketsu[1],
            "lighting_ergonomic": seiketsu[2],
            "prev_finding_sustained": seiketsu[3],
        },
        "shitsuke": {
            "daily_habit": shitsuke[0],
            "uniform_badge": shitsuke[1],
            "audit_cooperation": shitsuke[2],
            "discipline_rules": shitsuke[3],
        },
    })
}

#[laravel::test]
async fn production_line_non_smv_transfer_attendance_and_period_lock(_app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    seed_employee(101, "YHS40101", "3204000000000101", "Ani Mutasi", 2, Some(2)).await?;

    // Mid-month transfer: Line 1 until 2026-11-15, Line 2 starting 2026-11-16
    db::query!(
        "INSERT INTO employee_movements
            (employee_id, movement_type, effective_date, end_date, to_department_id, to_section_id, to_position_id, reason)
         VALUES
            (101, 'hire', '2024-01-15', '2026-11-15', 1, 1, 1, 'Penempatan awal'),
            (101, 'transfer', '2026-11-16', NULL, 2, 2, 1, 'Mutasi ke Line 2')"
    )
    .insert()
    .await?;

    // Attended dates: Nov 2 (present, Line 1), Nov 3 (alpha -> MUST NOT COUNT),
    // Nov 16 (late -> counts on Line 2), Nov 17 (present -> counts on Line 2)
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES
            (101, '2026-11-02', 'present', 0, 480),
            (101, '2026-11-03', 'alpha', 0, 0),
            (101, '2026-11-16', 'late', 15, 465),
            (101, '2026-11-17', 'present', 0, 480)"
    )
    .insert()
    .await?;

    let d02 = NaiveDate::from_ymd_opt(2026, 11, 2).unwrap();
    let d03 = NaiveDate::from_ymd_opt(2026, 11, 3).unwrap();
    let d16 = NaiveDate::from_ymd_opt(2026, 11, 16).unwrap();
    let d17 = NaiveDate::from_ymd_opt(2026, 11, 17).unwrap();

    // Line 1 Nov 2 (attended): 1100/1000, mp 20/20 -> 110%
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-A".into()),
            record_date: d02,
            target_output: 1000,
            actual_output: 1100,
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

    // Line 1 Nov 3 (employee alpha -> must NOT pull down score)
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-A".into()),
            record_date: d03,
            target_output: 1000,
            actual_output: 200,
            standard_manpower: 20,
            actual_manpower: 20,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 10,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    // Line 2 Nov 16 (attended late): 900/1000, std_mp 20, act_mp 25 -> 72% prod, inconsistent (<95%)
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 2,
            section_id: Some(2),
            production_order_id: None,
            style_code: Some("STY-B".into()),
            record_date: d16,
            target_output: 1000,
            actual_output: 900,
            standard_manpower: 20,
            actual_manpower: 25,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    // Line 2 Nov 17 (attended present): 970/1000, mp 20/20 -> 97%
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 2,
            section_id: Some(2),
            production_order_id: None,
            style_code: Some("STY-B".into()),
            record_date: d17,
            target_output: 1000,
            actual_output: 970,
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

    // Distractor on Line 1 Nov 17 (after transfer) -> must be ignored for employee 101!
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-A".into()),
            record_date: d17,
            target_output: 1000,
            actual_output: 100,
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

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let ev = production::evaluate(101, start, end).await?;

    assert!(ev.is_complete);
    assert_eq!(ev.status, "COMPLETE");
    // 2970 / 3000 = 99.00%, avg daily prod (110 + 72 + 97)/3 = 93.00%, consistent 2/3 = 66.67%
    // Weighted: 99*0.45 (44.55) + 93*0.35 (32.55) + 66.67*0.20 (13.334) = 90.434 -> 90.43
    assert_eq!(ev.total_score.as_deref(), Some("90.43"));
    assert_eq!(ev.indicators[0].code, "PROD-TGT");
    assert_eq!(ev.indicators[0].score.as_deref(), Some("99.00"));
    assert_eq!(ev.indicators[1].code, "PROD-PRD");
    assert_eq!(ev.indicators[1].score.as_deref(), Some("93.00"));
    assert_eq!(ev.indicators[2].code, "PROD-CST");
    assert_eq!(ev.indicators[2].score.as_deref(), Some("66.67"));

    // Department line summaries
    let line2_sum = production::evaluate_line_summary(2, start, end).await?;
    assert!(line2_sum.has_data);
    assert_eq!(line2_sum.working_days_count, 2);
    assert_eq!(line2_sum.total_target_output, 2000);
    assert_eq!(line2_sum.total_actual_output, 1870);
    assert_eq!(line2_sum.target_achievement_score.as_deref(), Some("93.50"));

    // Locking period blocks new production record inside November 2026
    let pid = create_period("PER-2026-11", "Nov 2026", "monthly", start, end, Some(actor.id), None).await?;
    db::query!(
        "INSERT INTO assessment_results
            (employee_id, assessment_period_id, department_id_at_period, position_id_at_period,
             hrd_score, final_score, completeness_status, calculated_at, calculation_run_id, created_at, updated_at)
         VALUES (101, {pid}, 2, 1, 90.0000, 90.0000, 'complete', NOW(), 'run-op-1', NOW(), NOW())"
    )
    .insert()
    .await?;
    lock_period(pid, "Lock test", Some(actor.id), None).await?;

    let blocked = production::record_line_production(
        RecordLineProductionPayload {
            department_id: 2,
            section_id: Some(2),
            production_order_id: None,
            style_code: None,
            record_date: NaiveDate::from_ymd_opt(2026, 11, 20).unwrap(),
            target_output: 100,
            actual_output: 100,
            standard_manpower: 10,
            actual_manpower: 10,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        actor.id,
        None,
    )
    .await;
    assert!(blocked.is_err());

    Ok(())
}

#[laravel::test]
async fn production_smv_mode_missing_working_hours_downtime_exclusion_and_switch_reversibility(
    _app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    seed_employee(102, "YHS40102", "3204000000000102", "Dewi SMV", 1, Some(1)).await?;

    // Turn ON SMV mode
    update_settings(
        &SystemSettingsValues {
            enable_smv_module: true,
            ..Default::default()
        },
        "Aktifkan SMV",
        Some(actor.id),
        None,
    )
    .await?;

    let order_id = production::save_order(
        ProductionOrderPayload {
            id: None,
            order_number: "PO-2026-001".into(),
            buyer_name: "Buyer A".into(),
            style_code: "ST-100".into(),
            style_name: "Polo Classic".into(),
            order_qty: 500,
            completed_qty: Some(0),
            difficulty_factor: Some("1.0000".into()),
            start_date: NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
            due_date: NaiveDate::from_ymd_opt(2026, 11, 30).unwrap(),
            completed_date: None,
            status: Some("in_progress".into()),
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    let op_id = production::save_operation(
        ProductionOperationPayload {
            id: None,
            department_id: 1,
            section_id: Some(1),
            operation_code: "OP-ATTACH-COLLAR".into(),
            operation_name: "Attach Collar".into(),
            machine_type: Some("Single Needle".into()),
            standard_smv: "2.0000".into(),
            difficulty_level: "easy".into(),
            difficulty_multiplier: Some("1.0000".into()),
            is_active: true,
        },
        actor.id,
        None,
    )
    .await?;

    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();
    // 200 pcs * 2.0 SMV = 400 earned mins; adjusted target snapshot = 240; rework = 10 -> 5% rework rate
    production::record_production_output(
        RecordProductionOutputPayload {
            employee_id: 102,
            production_order_id: order_id,
            operation_id: op_id,
            record_date: d05,
            actual_output: 200,
            rework_qty: 10,
            smv_applied: Some("2.0000".into()),
            effective_working_minutes: Some(480),
            adjusted_target_qty: Some("240.00".into()),
            sop_compliance_flag: true,
            order_completed_on_time: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    // Remove auto-created working_hours to verify missing working_hours triggers PENDING ASSESSMENT
    db::query!("DELETE FROM working_hours WHERE employee_id = 102")
        .delete()
        .await?;
    let missing = production::evaluate(102, start, end).await?;
    assert!(!missing.is_complete);
    assert_eq!(missing.status, "PENDING ASSESSMENT");

    // Add working hours (480 effective + 0 idle -> 400/480 = 83.33% productivity)
    // Add operator_caused & machine_breakdown downtime -> MUST be excluded (0% penalty in score!)
    production::record_working_hour(
        RecordWorkingHourPayload {
            employee_id: 102,
            work_date: d05,
            scheduled_minutes: 480,
            effective_working_minutes: 480,
            overtime_minutes: 0,
            idle_non_operator_minutes: 0,
            notes: Some("Shift normal".into()),
        },
        actor.id,
        None,
    )
    .await?;
    production::record_downtime(
        RecordDowntimePayload {
            employee_id: Some(102),
            section_id: Some(1),
            production_order_id: Some(order_id),
            record_date: d05,
            downtime_minutes: 60,
            category: "operator_caused".into(),
            attributable_to_operator: Some(true),
            reason: "Setel ulang benang".into(),
        },
        actor.id,
        None,
    )
    .await?;

    let complete = production::evaluate(102, start, end).await?;
    assert!(complete.is_complete);
    assert_eq!(complete.status, "COMPLETE");
    assert_eq!(complete.indicators.len(), 3);
    // Target: 200/240 = 83.33% (PROD-TGT 45%), SMV Eff: 400/480 = 83.33% (PROD-PRD 35%),
    // Rework discipline: 100 - (5.00 * 8) = 60.00% (PROD-RWK 20%)
    // Weighted: 37.4985 + 29.1655 + 12.0000 = 78.6640 -> 78.66
    assert_eq!(complete.indicators[0].code, "PROD-TGT");
    assert_eq!(complete.indicators[0].score.as_deref(), Some("83.33"));
    assert_eq!(complete.indicators[1].code, "PROD-PRD");
    assert_eq!(complete.indicators[1].score.as_deref(), Some("83.33"));
    assert_eq!(complete.indicators[2].code, "PROD-RWK");
    assert_eq!(complete.indicators[2].score.as_deref(), Some("60.00"));
    assert_eq!(complete.total_score.as_deref(), Some("78.66"));

    // Toggle SMV OFF cleanly returns to Line Non-SMV evaluation
    update_settings(
        &SystemSettingsValues {
            enable_smv_module: false,
            ..Default::default()
        },
        "Matikan SMV",
        Some(actor.id),
        None,
    )
    .await?;
    let switched_back = production::evaluate(102, start, end).await?;
    assert_eq!(switched_back.status, "PENDING ASSESSMENT");
    assert_eq!(switched_back.indicators[2].code, "PROD-CST");

    Ok(())
}

#[laravel::test]
async fn qc_inspector_only_no_self_detection_no_operator_blame_exclusion_and_rca(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    seed_employee(201, "YHS40201", "3204000000000201", "Rudi QC", 1, Some(1)).await?;

    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES (201, '2026-11-10', 'present', 0, 480)"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO defect_categories (id, code, name, severity, weight_multiplier, is_active)
         VALUES (1, 'DEF-SKIP', 'Skip Stitch', 'major', 1.0, true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO defect_root_causes (id, code, name, cause_group, affects_operator_score, is_active)
         VALUES
           (1, 'RCA-MCH', 'Tegangan Mesin', 'machine', false, true),
           (2, 'RCA-OPR', 'Kesalahan Jahit', 'operator', true, true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    let d10 = NaiveDate::from_ymd_opt(2026, 11, 10).unwrap();
    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    // 1. Line Non-SMV QC mode (1000 inspected, 20 defect = 2%, 30 rework = 3%)
    qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("ST-QC".into()),
            inspection_date: d10,
            stage: "endline".into(),
            inspection_qty: 1000,
            defect_qty: 20,
            rework_qty: 30,
            defect_category_id: Some(1),
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    let line_qc = qc::evaluate_line_summary(1, start, end).await?;
    assert!(line_qc.has_data);
    // DEF: 100 - 2*12 = 76.00 (50% = 38.00)
    // FPY: 980/1000 = 98.00 (30% = 29.40)
    // RWK: 100 - 3*10 = 70.00 (20% = 14.00) => Total = 81.40
    assert_eq!(line_qc.total_score.as_deref(), Some("81.40"));
    let ev_line = qc::evaluate(201, start, end).await?;
    assert!(ev_line.is_complete);
    assert_eq!(ev_line.total_score.as_deref(), Some("81.40"));

    // 2. Switch to SMV Individual QC mode
    update_settings(
        &SystemSettingsValues {
            enable_smv_module: true,
            ..Default::default()
        },
        "Aktifkan SMV QC",
        Some(actor.id),
        None,
    )
    .await?;

    let order_id = production::save_order(
        ProductionOrderPayload {
            id: None,
            order_number: "PO-QC-01".into(),
            buyer_name: "Buyer Q".into(),
            style_code: "ST-Q".into(),
            style_name: "Jacket Q".into(),
            order_qty: 500,
            completed_qty: None,
            difficulty_factor: None,
            start_date: start,
            due_date: end,
            completed_date: None,
            status: None,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    let op_id = production::save_operation(
        ProductionOperationPayload {
            id: None,
            department_id: 1,
            section_id: Some(1),
            operation_code: "OP-SEAM-Q".into(),
            operation_name: "Side Seam".into(),
            machine_type: None,
            standard_smv: "1.5000".into(),
            difficulty_level: "medium".into(),
            difficulty_multiplier: None,
            is_active: true,
        },
        actor.id,
        None,
    )
    .await?;

    // Inspection with self_detected_qty=25 MUST force self_detected_qty=0 in DB!
    // Line defect uses root_cause_id=1 (affects_operator_score=false), status='verified' -> MUST STILL COUNT!
    // Second line defect uses status='dismissed' -> MUST BE EXCLUDED!
    let insp_id = qc::record_inspection(
        RecordQcInspectionPayload {
            employee_id: 201,
            production_order_id: order_id,
            operation_id: op_id,
            inspection_date: d10,
            inspection_qty: 200,
            passed_first_pass_qty: Some(192),
            direct_defect_qty: None,
            self_detected_qty: Some(25),
            quality_compliance_flag: true,
            notes: None,
            defects: vec![
                DefectLineInput {
                    defect_category_id: Some(1),
                    root_cause_id: Some(1),
                    defect_qty: 4,
                    rework_qty: 6,
                    is_repeated_defect: false,
                    investigation_status: Some("verified".into()),
                    investigation_notes: None,
                },
                DefectLineInput {
                    defect_category_id: Some(1),
                    root_cause_id: Some(2),
                    defect_qty: 4,
                    rework_qty: 4,
                    is_repeated_defect: true,
                    investigation_status: Some("dismissed".into()),
                    investigation_notes: Some("False alarm".into()),
                },
            ],
        },
        actor.id,
        None,
    )
    .await?;

    app.assert_database_has("qc_inspections", json!({ "id": insp_id, "self_detected_qty": 0 }))
        .await;

    let ev_smv = qc::evaluate(201, start, end).await?;
    assert!(ev_smv.is_complete);
    // Valid defects (non-dismissed): 4 / 200 = 2.00% -> 100 - 24 = 76.00 (50% = 38.00)
    // FPY: (200 - 4) / 200 = 98.00% (30% = 29.40) [note: if self-detect wasn't 0 or dismissed wasn't excluded this differs]
    // Rework (non-dismissed): 6 / 200 = 3.00% -> 100 - 30 = 70.00 (20% = 14.00)
    assert_eq!(ev_smv.indicators[0].score.as_deref(), Some("76.00"));
    assert_eq!(ev_smv.indicators[1].score.as_deref(), Some("98.00"));
    assert_eq!(ev_smv.indicators[2].score.as_deref(), Some("70.00"));
    assert_eq!(ev_smv.total_score.as_deref(), Some("81.40"));

    // Investigate defect moves status to reattributed with RCA-OPR
    let def_id: i64 = db::query!(
        "SELECT id FROM defect_records WHERE qc_inspection_id = {insp_id} AND investigation_status = 'verified' LIMIT 1"
    )
    .scalar()
    .await?
    .expect("defect id");
    qc::investigate_defect(
        def_id,
        2,
        "reattributed",
        "Uji ulang bersama supervisor",
        actor.id,
        None,
    )
    .await?;
    app.assert_database_has(
        "defect_records",
        json!({ "id": def_id, "root_cause_id": 2, "investigation_status": "reattributed" }),
    )
    .await;

    Ok(())
}

#[laravel::test]
async fn ie_skill_immutability_pending_vs_verified_smv_versioning_and_production_sync(
    _app: Application,
) -> laravel::Result<()> {
    let assessor = User::factory().create().await?;
    let verifier = User::factory().create().await?;
    seed_core_org().await?;
    seed_employee(301, "YHS40301", "3204000000000301", "Sari IE", 1, Some(1)).await?;

    let tech_cat = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: None,
            code: "IE-MCH-SN".into(),
            name: "Single Needle Mastery".into(),
            skill_type: "machine".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;

    let opr_cat = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: None,
            code: "IE-OPR-HEM".into(),
            name: "Bottom Hemming".into(),
            skill_type: "operation".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let d08 = NaiveDate::from_ymd_opt(2026, 11, 8).unwrap();

    // Pending assessment MUST NOT enter score!
    let pend_id = ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 301,
            skill_category_id: tech_cat,
            assessment_date: d08,
            new_level: 3, // L3 = 75
            evidence_notes: Some("Time study 5 siklus L3".into()),
            verification_notes: None,
            notes: None,
            auto_verify: false,
            evidence: Some((b"%PDF-1.4\nIE proof\n%%EOF".to_vec(), "time-study.pdf".into())),
        },
        assessor.id,
        None,
    )
    .await?;

    let pending_ev = ie::evaluate(301, start, end).await?;
    assert!(!pending_ev.is_complete);
    assert_eq!(pending_ev.status, "PENDING ASSESSMENT");

    // Verify assessment -> becomes active in scoring & updates employee_skills
    ie::verify_skill_assessment(pend_id, "verified", "Tervalidasi supervisor IE", verifier.id, None).await?;

    // PostgreSQL immutability trigger MUST block DELETE, core UPDATE, and re-decision!
    assert!(
        db::query!("DELETE FROM skill_assessments WHERE id = {pend_id}")
            .delete()
            .await
            .is_err()
    );
    assert!(
        db::query!("UPDATE skill_assessments SET new_level = 4 WHERE id = {pend_id}")
            .update()
            .await
            .is_err()
    );
    assert!(
        ie::verify_skill_assessment(pend_id, "rejected", "Ubah ulang", verifier.id, None)
            .await
            .is_err()
    );

    // Technical skill only (no verified operational yet): IE-OPR falls back to IE-SKL = 75.00!
    let ev_fallback = ie::evaluate(301, start, end).await?;
    assert!(ev_fallback.is_complete);
    assert_eq!(ev_fallback.indicators[0].code, "IE-SKL");
    assert_eq!(ev_fallback.indicators[0].score.as_deref(), Some("75.00"));
    assert_eq!(ev_fallback.indicators[1].code, "IE-MCH");
    assert_eq!(ev_fallback.indicators[1].score.as_deref(), Some("75.00"));
    assert_eq!(ev_fallback.indicators[2].code, "IE-OPR");
    assert_eq!(ev_fallback.indicators[2].score.as_deref(), Some("75.00"));
    assert_eq!(ev_fallback.total_score.as_deref(), Some("75.00"));

    // Add verified operation L4 = 100.00 -> avg all = (75+100)/2 = 87.50, tech/machine = 75.00, opr = 100.00
    // Weighted = 87.50*0.40 (35.00) + 75.00*0.30 (22.50) + 100.00*0.30 (30.00) = 87.50
    ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 301,
            skill_category_id: opr_cat,
            assessment_date: d08,
            new_level: 4,
            evidence_notes: Some("Uji kecepatan hemming L4".into()),
            verification_notes: None,
            notes: None,
            auto_verify: true,
            evidence: None,
        },
        assessor.id,
        None,
    )
    .await?;

    let ev_both = ie::evaluate(301, start, end).await?;
    assert_eq!(ev_both.indicators[0].score.as_deref(), Some("87.50"));
    assert_eq!(ev_both.indicators[1].score.as_deref(), Some("75.00"));
    assert_eq!(ev_both.indicators[2].score.as_deref(), Some("100.00"));
    assert_eq!(ev_both.total_score.as_deref(), Some("87.50"));

    // SMV versioning v1 -> v2 + sync to operation
    let op_id = production::save_operation(
        ProductionOperationPayload {
            id: None,
            department_id: 1,
            section_id: Some(1),
            operation_code: "OP-IE-01".into(),
            operation_name: "Hemming".into(),
            machine_type: None,
            standard_smv: "1.2000".into(),
            difficulty_level: "easy".into(),
            difficulty_multiplier: None,
            is_active: true,
        },
        assessor.id,
        None,
    )
    .await?;

    let (v1_id, v1) = ie::publish_smv_standard(
        PublishSmvStandardPayload {
            operation_id: op_id,
            style_code: "ST-IE".into(),
            smv_minutes: "1.3500".into(),
            effective_date: NaiveDate::from_ymd_opt(2026, 11, 1).unwrap(),
            sync_to_operation: false,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;
    let (_v2_id, v2) = ie::publish_smv_standard(
        PublishSmvStandardPayload {
            operation_id: op_id,
            style_code: "ST-IE".into(),
            smv_minutes: "1.5000".into(),
            effective_date: NaiveDate::from_ymd_opt(2026, 11, 10).unwrap(),
            sync_to_operation: true,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;
    assert_eq!((v1, v2), (1, 2));
    let v1_cur: bool = db::query!("SELECT is_current FROM smv_standards WHERE id = {v1_id}")
        .scalar()
        .await?
        .expect("v1");
    assert!(!v1_cur);

    // Sync efficiency from production_records + working_hours
    let ord_id = production::save_order(
        ProductionOrderPayload {
            id: None,
            order_number: "PO-IE-SYNC".into(),
            buyer_name: "Buyer IE".into(),
            style_code: "ST-IE".into(),
            style_name: "Tee IE".into(),
            order_qty: 400,
            completed_qty: None,
            difficulty_factor: None,
            start_date: start,
            due_date: end,
            completed_date: None,
            status: None,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;
    production::record_working_hour(
        RecordWorkingHourPayload {
            employee_id: 301,
            work_date: d08,
            scheduled_minutes: 480,
            effective_working_minutes: 480,
            overtime_minutes: 0,
            idle_non_operator_minutes: 0,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;
    production::record_production_output(
        RecordProductionOutputPayload {
            employee_id: 301,
            production_order_id: ord_id,
            operation_id: op_id,
            record_date: d08,
            actual_output: 300,
            rework_qty: 0,
            smv_applied: Some("1.5000".into()),
            effective_working_minutes: Some(480),
            adjusted_target_qty: Some("300.00".into()),
            sop_compliance_flag: true,
            order_completed_on_time: true,
            notes: None,
        },
        assessor.id,
        None,
    )
    .await?;
    let synced = ie::sync_efficiency_from_production(start, end, assessor.id, None).await?;
    assert_eq!(synced, 1);

    Ok(())
}

#[laravel::test]
async fn hse_strict_individual_6_item_checklist_duplicate_guard_and_verified_violations(
    _app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    seed_employee(401, "YHS40401", "3204000000000401", "Budi HSE", 1, Some(1)).await?;

    let d11 = NaiveDate::from_ymd_opt(2026, 11, 11).unwrap();
    let d12 = NaiveDate::from_ymd_opt(2026, 11, 12).unwrap();
    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    // Incomplete checklist rejected
    let incomplete = hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d11,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(401),
            attribution_scope: "individual".into(),
            ppe_compliant_explicit: None,
            safety_sop_compliant_explicit: None,
            hazard_reported_count: 0,
            checklist: json!({ "ppe_worn": true }),
            findings: None,
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await;
    assert!(incomplete.is_err());

    // area_only inspection (ppe false, sop false) MUST NOT enter employee 401 score!
    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d11,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: None,
            attribution_scope: "area_only".into(),
            ppe_compliant_explicit: None,
            safety_sop_compliant_explicit: None,
            hazard_reported_count: 1,
            checklist: hse_checklist_all(false),
            findings: Some("APAR area lorong terhalang".into()),
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    // Before individual inspection -> PENDING ASSESSMENT
    let before = hse::evaluate(401, start, end).await?;
    assert!(!before.is_complete);
    assert_eq!(before.status, "PENDING ASSESSMENT");

    // Individual inspection with 5/6 passed (only machine_guard false -> 83.33% checklist, PPE true, SOP true)
    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d11,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(401),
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
            evidence: Some((b"%PDF-1.4\nHSE inspect\n%%EOF".to_vec(), "hse-1.pdf".into())),
        },
        actor.id,
        None,
    )
    .await?;

    // Duplicate same-employee-same-day individual inspection rejected!
    let dup = hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: d11,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(401),
            attribution_scope: "individual".into(),
            ppe_compliant_explicit: None,
            safety_sop_compliant_explicit: None,
            hazard_reported_count: 0,
            checklist: hse_checklist_all(true),
            findings: None,
            corrective_action: None,
            status: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await;
    assert!(dup.is_err());

    // Violations: reported (ignored), verified 20.00 (counted), dismissed 50.00 (ignored)
    let v_reported = hse::record_violation(
        RecordViolationPayload {
            employee_id: 401,
            violation_date: d12,
            violation_type: "ppe".into(),
            severity: "minor".into(),
            penalty_points: Some("10.00".into()),
            description: "Masker belum terpasang rapat".into(),
            corrective_action: None,
            verification_notes: None,
            auto_verify: false,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    hse::record_violation(
        RecordViolationPayload {
            employee_id: 401,
            violation_date: d12,
            violation_type: "safety_sop".into(),
            severity: "major".into(),
            penalty_points: Some("20.00".into()),
            description: "Guard jarum dilepas saat jalan".into(),
            corrective_action: Some("Pasang ulang guard".into()),
            verification_notes: Some("Temuan foto sah".into()),
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    let v_dismissed = hse::record_violation(
        RecordViolationPayload {
            employee_id: 401,
            violation_date: d12,
            violation_type: "unsafe_act".into(),
            severity: "critical".into(),
            penalty_points: Some("50.00".into()),
            description: "Salah identifikasi operator".into(),
            corrective_action: None,
            verification_notes: None,
            auto_verify: false,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    hse::review_violation(
        v_dismissed,
        "dismissed",
        "Salah orang setelah verifikasi CCTV",
        actor.id,
        None,
    )
    .await?;
    assert!(v_reported > 0);

    let ev = hse::evaluate(401, start, end).await?;
    assert!(ev.is_complete);
    // PPE=100 (30%=30), SOP=100 (25%=25), CHK=83.33 (25%=20.8325), VIO=100-20=80 (20%=16) -> 91.8325 => 91.83
    assert_eq!(ev.indicators[0].score.as_deref(), Some("100.00"));
    assert_eq!(ev.indicators[1].score.as_deref(), Some("100.00"));
    assert_eq!(ev.indicators[2].score.as_deref(), Some("83.33"));
    assert_eq!(ev.indicators[3].score.as_deref(), Some("80.00"));
    assert_eq!(ev.total_score.as_deref(), Some("91.83"));

    Ok(())
}

#[laravel::test]
async fn five_s_strict_20_item_checklist_area_exclusion_and_findings_zero_penalty(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    seed_employee(501, "YHS40501", "3204000000000501", "Lina 5R", 1, Some(1)).await?;

    let d14 = NaiveDate::from_ymd_opt(2026, 11, 14).unwrap();
    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    // Incomplete (< 20 items) rejected
    let bad = five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d14,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(501),
            attribution_scope: "individual".into(),
            checklist: json!({ "seiri": { "no_unused_items": true } }),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await;
    assert!(bad.is_err());

    // area_only audit ignored for individual score
    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d14,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: None,
            attribution_scope: "area_only".into(),
            checklist: five_s_checklist(
                [false, false, false, false],
                [false, false, false, false],
                [false, false, false, false],
                [false, false, false, false],
                [false, false, false, false],
            ),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;

    // Individual audit: Seiri 4/4 (100), Seiton 3/4 (75), Seiso 4/4 (100), Seiketsu 2/4 (50), Shitsuke 4/4 (100)
    // Plus an open AuditFinding -> 0% score deduction!
    let audit_id = five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: d14,
            work_location_id: Some(1),
            department_id: Some(1),
            section_id: Some(1),
            employee_id: Some(501),
            attribution_scope: "individual".into(),
            checklist: five_s_checklist(
                [true, true, true, true],
                [true, true, true, false],
                [true, true, true, true],
                [true, true, false, false],
                [true, true, true, true],
            ),
            findings: vec![AuditFindingInput {
                pillar: "seiton".into(),
                finding_description: "Meteran belum dikembalikan ke slot bertanda".into(),
                corrective_action: Some("Pasang gantungan khusus meteran".into()),
                due_date: Some(NaiveDate::from_ymd_opt(2026, 11, 21).unwrap()),
            }],
            findings_summary: Some("Catatan pembinaan penataan alat".into()),
            corrective_action: Some("Beri stiker posisi alat".into()),
            evidence: Some((b"%PDF-1.4\n5S proof\n%%EOF".to_vec(), "5s-1.pdf".into())),
        },
        actor.id,
        None,
    )
    .await?;
    assert!(audit_id > 0);

    let ev = five_s::evaluate(501, start, end).await?;
    assert!(ev.is_complete);
    // Average across 5 equal pillars (20% each): (100 + 75 + 100 + 50 + 100) / 5 = 425 / 5 = 85.00
    assert_eq!(ev.indicators[0].score.as_deref(), Some("100.00"));
    assert_eq!(ev.indicators[1].score.as_deref(), Some("75.00"));
    assert_eq!(ev.indicators[2].score.as_deref(), Some("100.00"));
    assert_eq!(ev.indicators[3].score.as_deref(), Some("50.00"));
    assert_eq!(ev.indicators[4].score.as_deref(), Some("100.00"));
    assert_eq!(ev.total_score.as_deref(), Some("85.00"));

    // Transition finding open -> closed
    let fid: i64 = db::query!("SELECT id FROM audit_findings WHERE five_s_audit_id = {audit_id} LIMIT 1")
        .scalar()
        .await?
        .expect("finding id");
    five_s::update_finding_status(fid, "closed", "Meteran sudah rapi di slot", actor.id, None).await?;
    app.assert_database_has("audit_findings", json!({ "id": fid, "status": "closed" }))
        .await;

    Ok(())
}

#[laravel::test]
async fn operations_http_rbac_inertia_pages_and_private_evidence_downloads(app: Application) -> laravel::Result<()> {
    let outsider = User::factory().create().await?;
    let op_admin = User::factory().create().await?;
    grant_permissions(
        &op_admin,
        &[
            "production.view",
            "production.manage",
            "qc.view",
            "qc.manage",
            "qc.investigate",
            "ie.view",
            "ie.manage",
            "ie.verify",
            "hse.view",
            "hse.manage",
            "five-s.view",
            "five-s.manage",
        ],
    )
    .await?;

    seed_core_org().await?;
    seed_employee(601, "YHS40601", "3204000000000601", "Nina Web", 1, Some(1)).await?;

    // Outsider gets 403 on all 5 Wave 4 modules
    for path in ["/production", "/qc", "/ie", "/hse", "/five-s"] {
        app.get(path).acting_as(&outsider).await.assert_forbidden();
    }

    // Authorized user receives expected Inertia pages
    app.get("/production?month=2026-11")
        .acting_as(&op_admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Production");

    app.get("/qc?month=2026-11")
        .acting_as(&op_admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Qc");

    app.get("/ie?month=2026-11")
        .acting_as(&op_admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Ie");

    app.get("/hse?month=2026-11")
        .acting_as(&op_admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Hse");

    app.get("/five-s?month=2026-11")
        .acting_as(&op_admin)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/FiveS");

    // Upload private HSE inspection evidence via HTTP multipart & test RBAC on download
    let pdf_bytes = b"%PDF-1.4\nBukti K3 HTTP\n%%EOF".to_vec();
    app.post("/hse/inspections")
        .attach(
            "evidence_file",
            Attachment::from_data(pdf_bytes.clone(), "hse-proof.pdf"),
        )
        .form([
            ("inspection_date", "2026-11-18"),
            ("attribution_scope", "individual"),
            ("employee_id", "601"),
            ("hazard_reported_count", "0"),
            ("checklist_json", &hse_checklist_all(true).to_string()),
        ])
        .acting_as(&op_admin)
        .await
        .assert_redirect();

    let hse_id: i64 = db::query!("SELECT id FROM safety_inspections ORDER BY id DESC LIMIT 1")
        .scalar()
        .await?
        .expect("hse inspection id");

    app.get(format!("/hse/inspections/{hse_id}/evidence"))
        .acting_as(&outsider)
        .await
        .assert_forbidden();

    let dl = app
        .get(format!("/hse/inspections/{hse_id}/evidence"))
        .acting_as(&op_admin)
        .await;
    dl.assert_ok().assert_download("hse-proof.pdf");
    assert_eq!(dl.text().as_bytes(), pdf_bytes.as_slice());

    // Upload private 5S audit evidence via HTTP multipart & verify download RBAC
    app.post("/five-s/audits")
        .attach(
            "evidence_file",
            Attachment::from_data(pdf_bytes.clone(), "5s-proof.pdf"),
        )
        .form([
            ("audit_date", "2026-11-19"),
            ("attribution_scope", "individual"),
            ("employee_id", "601"),
            (
                "checklist_json",
                &five_s_checklist(
                    [true, true, true, true],
                    [true, true, true, true],
                    [true, true, true, true],
                    [true, true, true, true],
                    [true, true, true, true],
                )
                .to_string(),
            ),
        ])
        .acting_as(&op_admin)
        .await
        .assert_redirect();

    let audit_id: i64 = db::query!("SELECT id FROM five_s_audits ORDER BY id DESC LIMIT 1")
        .scalar()
        .await?
        .expect("5s audit id");

    app.get(format!("/five-s/audits/{audit_id}/evidence"))
        .acting_as(&outsider)
        .await
        .assert_forbidden();

    app.get(format!("/five-s/audits/{audit_id}/evidence"))
        .acting_as(&op_admin)
        .await
        .assert_ok()
        .assert_download("5s-proof.pdf");

    Ok(())
}

#[laravel::test]
async fn php_fractional_parity_across_all_5_modules(_app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, job_family, is_active)
         VALUES (2, 1, 'PAR-SEW', 'Parity Sewing Op', 1, 'parity_canonical', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO employees
            (id, employee_code, nik, full_name, gender, join_date, department_id, section_id,
             position_id, employment_type, work_location_id, employment_status)
         VALUES
            (999, 'YHSPAR999', '3299990000000999', 'Parity Employee', 'P', '2024-01-01', 2, 2,
             2, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO employee_movements
            (employee_id, movement_type, effective_date, end_date, to_department_id, to_position_id, reason)
         VALUES
            (999, 'hire', '2024-01-01', '2026-11-15', 1, 2, 'Initial'),
            (999, 'transfer', '2026-11-16', NULL, 2, 2, 'Mutasi')"
    )
    .insert()
    .await?;

    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES
            (999, '2026-11-02', 'present', 0, 450),
            (999, '2026-11-03', 'alpha', 0, 0),
            (999, '2026-11-12', 'present', 0, 480),
            (999, '2026-11-23', 'late', 10, 510)"
    )
    .insert()
    .await?;

    // --- 1. Production Line Non-SMV ---
    let d02 = NaiveDate::from_ymd_opt(2026, 11, 2).unwrap();
    let d03 = NaiveDate::from_ymd_opt(2026, 11, 3).unwrap();
    let d12 = NaiveDate::from_ymd_opt(2026, 11, 12).unwrap();
    let d23 = NaiveDate::from_ymd_opt(2026, 11, 23).unwrap();
    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    for (dept, date, tgt, act, smp, amp, smin, amin, rwk) in [
        (1, d02, 1137, 1089, 23, 24, 480, 450, 4),
        (1, d03, 999, 100, 20, 20, 480, 480, 0),
        (1, d12, 983, 1041, 21, 21, 480, 480, 2),
        (2, d23, 1211, 1150, 19, 22, 480, 510, 5),
    ] {
        production::record_line_production(
            RecordLineProductionPayload {
                department_id: dept,
                section_id: None,
                production_order_id: None,
                style_code: None,
                record_date: date,
                target_output: tgt,
                actual_output: act,
                standard_manpower: smp,
                actual_manpower: amp,
                standard_working_minutes: smin,
                actual_working_minutes: amin,
                rework_qty: rwk,
                notes: None,
            },
            actor.id,
            None,
        )
        .await?;
    }

    // --- 2. QC Line Non-SMV ---
    for (dept, date, stage, iqty, dqty, rqty) in [
        (1, d02, "endline", 413, 11, 17),
        (1, d03, "endline", 500, 250, 250),
        (1, d12, "inline", 389, 7, 9),
        (2, d23, "endline", 277, 9, 14),
    ] {
        qc::record_line_qc_inspection(
            RecordLineQcPayload {
                department_id: dept,
                section_id: None,
                production_order_id: None,
                style_code: None,
                inspection_date: date,
                stage: stage.into(),
                inspection_qty: iqty,
                defect_qty: dqty,
                rework_qty: rqty,
                defect_category_id: None,
                notes: None,
            },
            actor.id,
            None,
        )
        .await?;
    }

    let prod_line = production::evaluate(999, start, end).await?;
    assert_eq!(prod_line.total_score.as_deref(), Some("90.43"));
    assert_eq!(prod_line.indicators[0].score.as_deref(), Some("98.47"));
    assert_eq!(prod_line.indicators[0].weighted_score.as_deref(), Some("44.31"));
    assert_eq!(prod_line.indicators[1].score.as_deref(), Some("93.67"));
    assert_eq!(prod_line.indicators[1].weighted_score.as_deref(), Some("32.78"));
    assert_eq!(prod_line.indicators[2].score.as_deref(), Some("66.67"));
    assert_eq!(prod_line.indicators[2].weighted_score.as_deref(), Some("13.33"));

    let line1_sum = production::evaluate_line_summary(1, start, end).await?;
    assert_eq!(line1_sum.target_achievement_score.as_deref(), Some("71.50"));
    assert_eq!(line1_sum.manpower_productivity_score.as_deref(), Some("71.27"));
    assert_eq!(line1_sum.target_consistency_score.as_deref(), Some("66.67"));
    assert_eq!(line1_sum.total_score.as_deref(), Some("70.45"));

    let qc_line = qc::evaluate(999, start, end).await?;
    assert_eq!(qc_line.total_score.as_deref(), Some("76.82"));
    assert_eq!(qc_line.indicators[0].score.as_deref(), Some("69.97"));
    assert_eq!(qc_line.indicators[0].weighted_score.as_deref(), Some("34.99"));
    assert_eq!(qc_line.indicators[1].score.as_deref(), Some("97.50"));
    assert_eq!(qc_line.indicators[1].weighted_score.as_deref(), Some("29.25"));
    assert_eq!(qc_line.indicators[2].score.as_deref(), Some("62.93"));
    assert_eq!(qc_line.indicators[2].weighted_score.as_deref(), Some("12.59"));

    let qc1_sum = qc::evaluate_line_summary(1, start, end).await?;
    assert_eq!(qc1_sum.defect_score.as_deref(), Some("0.00"));
    assert_eq!(qc1_sum.fpy_score.as_deref(), Some("79.42"));
    assert_eq!(qc1_sum.rework_score.as_deref(), Some("0.00"));
    assert_eq!(qc1_sum.total_score.as_deref(), Some("23.83"));

    // --- 3. SMV Mode ON ---
    update_settings(
        &SystemSettingsValues {
            enable_smv_module: true,
            ..Default::default()
        },
        "Parity SMV ON",
        Some(actor.id),
        None,
    )
    .await?;

    let ord_id = production::save_order(
        ProductionOrderPayload {
            id: None,
            order_number: "PAR-PO-01".into(),
            buyer_name: "Buyer Parity".into(),
            style_code: "ST-PAR".into(),
            style_name: "Style Parity".into(),
            order_qty: 1000,
            completed_qty: Some(0),
            difficulty_factor: Some("1.0000".into()),
            start_date: start,
            due_date: end,
            completed_date: None,
            status: Some("in_progress".into()),
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    let op_id = production::save_operation(
        ProductionOperationPayload {
            id: None,
            department_id: 1,
            section_id: None,
            operation_code: "PAR-OP-01".into(),
            operation_name: "Parity Seam".into(),
            machine_type: None,
            standard_smv: "1.3750".into(),
            difficulty_level: "medium".into(),
            difficulty_multiplier: Some("1.0500".into()),
            is_active: true,
        },
        actor.id,
        None,
    )
    .await?;

    production::record_working_hour(
        RecordWorkingHourPayload {
            employee_id: 999,
            work_date: d02,
            scheduled_minutes: 480,
            effective_working_minutes: 455,
            overtime_minutes: 65,
            idle_non_operator_minutes: 25,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    production::record_working_hour(
        RecordWorkingHourPayload {
            employee_id: 999,
            work_date: d12,
            scheduled_minutes: 480,
            effective_working_minutes: 480,
            overtime_minutes: 0,
            idle_non_operator_minutes: 0,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    production::record_production_output(
        RecordProductionOutputPayload {
            employee_id: 999,
            production_order_id: ord_id,
            operation_id: op_id,
            record_date: d02,
            actual_output: 313,
            rework_qty: 17,
            smv_applied: Some("1.3750".into()),
            effective_working_minutes: Some(455),
            adjusted_target_qty: Some("287.45".into()),
            sop_compliance_flag: true,
            order_completed_on_time: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    production::record_production_output(
        RecordProductionOutputPayload {
            employee_id: 999,
            production_order_id: ord_id,
            operation_id: op_id,
            record_date: d12,
            actual_output: 291,
            rework_qty: 9,
            smv_applied: Some("1.3750".into()),
            effective_working_minutes: Some(480),
            adjusted_target_qty: Some("349.09".into()),
            sop_compliance_flag: true,
            order_completed_on_time: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    production::record_downtime(
        RecordDowntimePayload {
            employee_id: Some(999),
            section_id: None,
            production_order_id: None,
            record_date: d02,
            downtime_minutes: 45,
            category: "operator_caused".into(),
            attributable_to_operator: Some(true),
            reason: "Downtime parity check".into(),
        },
        actor.id,
        None,
    )
    .await?;

    db::query!(
        "INSERT INTO defect_categories (id, code, name, severity, weight_multiplier, is_active)
         VALUES (1, 'DEF-SKP', 'Skip Stitch', 'major', 1.0, true),
                (2, 'DEF-BRK', 'Broken', 'minor', 1.0, true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;
    db::query!(
        "INSERT INTO defect_root_causes (id, code, name, cause_group, affects_operator_score, is_active)
         VALUES (1, 'RCA-OP', 'Operator', 'operator', true, true),
                (2, 'RCA-MCH', 'Machine', 'machine', false, true)
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    qc::record_inspection(
        RecordQcInspectionPayload {
            employee_id: 999,
            production_order_id: ord_id,
            operation_id: op_id,
            inspection_date: d02,
            inspection_qty: 379,
            passed_first_pass_qty: Some(361),
            direct_defect_qty: None,
            self_detected_qty: Some(0),
            quality_compliance_flag: true,
            notes: None,
            defects: vec![
                DefectLineInput {
                    defect_category_id: Some(1),
                    root_cause_id: Some(2),
                    defect_qty: 13,
                    rework_qty: 19,
                    is_repeated_defect: false,
                    investigation_status: Some("verified".into()),
                    investigation_notes: None,
                },
                DefectLineInput {
                    defect_category_id: Some(2),
                    root_cause_id: Some(1),
                    defect_qty: 5,
                    rework_qty: 0,
                    is_repeated_defect: false,
                    investigation_status: Some("dismissed".into()),
                    investigation_notes: None,
                },
            ],
        },
        actor.id,
        None,
    )
    .await?;

    let prod_smv = production::evaluate(999, start, end).await?;
    assert_eq!(prod_smv.total_score.as_deref(), Some("84.88"));
    assert_eq!(prod_smv.indicators[0].score.as_deref(), Some("94.89"));
    assert_eq!(prod_smv.indicators[0].weighted_score.as_deref(), Some("42.70"));
    assert_eq!(prod_smv.indicators[1].score.as_deref(), Some("83.05"));
    assert_eq!(prod_smv.indicators[1].weighted_score.as_deref(), Some("29.07"));
    assert_eq!(prod_smv.indicators[2].score.as_deref(), Some("65.56"));
    assert_eq!(prod_smv.indicators[2].weighted_score.as_deref(), Some("13.11"));

    let qc_smv = qc::evaluate(999, start, end).await?;
    assert_eq!(qc_smv.total_score.as_deref(), Some("68.36"));
    assert_eq!(qc_smv.indicators[0].score.as_deref(), Some("58.84"));
    assert_eq!(qc_smv.indicators[0].weighted_score.as_deref(), Some("29.42"));
    assert_eq!(qc_smv.indicators[1].score.as_deref(), Some("96.57"));
    assert_eq!(qc_smv.indicators[1].weighted_score.as_deref(), Some("28.97"));
    assert_eq!(qc_smv.indicators[2].score.as_deref(), Some("49.87"));
    assert_eq!(qc_smv.indicators[2].weighted_score.as_deref(), Some("9.97"));

    // --- 4. IE ---
    let c_m1 = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: None,
            code: "PAR-M1".into(),
            name: "Machine 1".into(),
            skill_type: "machine".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    let c_m2 = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: None,
            code: "PAR-M2".into(),
            name: "Machine 2".into(),
            skill_type: "machine".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    let c_o1 = ie::save_skill_category(
        SkillCategoryPayload {
            id: None,
            department_id: Some(1),
            section_id: None,
            code: "PAR-O1".into(),
            name: "Op 1".into(),
            skill_type: "operation".into(),
            description: None,
            is_active: true,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    let d05 = NaiveDate::from_ymd_opt(2026, 11, 5).unwrap();
    for (cat, lvl) in [(c_m1, 1), (c_m2, 2), (c_o1, 4)] {
        ie::record_skill_assessment(
            RecordSkillAssessmentPayload {
                employee_id: 999,
                skill_category_id: cat,
                assessment_date: d05,
                new_level: lvl,
                evidence_notes: Some("Parity".into()),
                verification_notes: None,
                notes: None,
                auto_verify: true,
                evidence: None,
            },
            actor.id,
            None,
        )
        .await?;
    }
    let ie_ev = ie::evaluate(999, start, end).await?;
    assert_eq!(ie_ev.total_score.as_deref(), Some("64.58"));
    assert_eq!(ie_ev.indicators[0].score.as_deref(), Some("58.33"));
    assert_eq!(ie_ev.indicators[0].weighted_score.as_deref(), Some("23.33"));
    assert_eq!(ie_ev.indicators[1].score.as_deref(), Some("37.50"));
    assert_eq!(ie_ev.indicators[1].weighted_score.as_deref(), Some("11.25"));
    assert_eq!(ie_ev.indicators[2].score.as_deref(), Some("100.00"));
    assert_eq!(ie_ev.indicators[2].weighted_score.as_deref(), Some("30.00"));

    // --- 5. HSE ---
    for (date, dept, ppe, guard, sop) in [
        (NaiveDate::from_ymd_opt(2026, 11, 4).unwrap(), 2, true, false, true),
        (NaiveDate::from_ymd_opt(2026, 11, 11).unwrap(), 2, false, false, true),
        (NaiveDate::from_ymd_opt(2026, 11, 18).unwrap(), 2, true, true, false),
    ] {
        hse::record_inspection(
            RecordSafetyInspectionPayload {
                inspection_date: date,
                work_location_id: Some(1),
                department_id: Some(dept),
                section_id: None,
                employee_id: Some(999),
                attribution_scope: "individual".into(),
                ppe_compliant_explicit: None,
                safety_sop_compliant_explicit: None,
                hazard_reported_count: 0,
                checklist: json!({
                    "ppe_worn": ppe, "machine_guard": guard, "safety_sop": sop,
                    "cable_electrical": true, "ergonomic_posture": true, "emergency_access": true,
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
    }
    hse::record_violation(
        RecordViolationPayload {
            employee_id: 999,
            violation_date: NaiveDate::from_ymd_opt(2026, 11, 11).unwrap(),
            violation_type: "ppe".into(),
            severity: "minor".into(),
            penalty_points: Some("7.50".into()),
            description: "Masker parity 1".into(),
            corrective_action: None,
            verification_notes: None,
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    hse::record_violation(
        RecordViolationPayload {
            employee_id: 999,
            violation_date: NaiveDate::from_ymd_opt(2026, 11, 18).unwrap(),
            violation_type: "safety_sop".into(),
            severity: "major".into(),
            penalty_points: Some("12.25".into()),
            description: "SOP parity 2".into(),
            corrective_action: None,
            verification_notes: None,
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    let hse_ev = hse::evaluate(999, start, end).await?;
    assert_eq!(hse_ev.total_score.as_deref(), Some("72.16"));
    assert_eq!(hse_ev.indicators[0].score.as_deref(), Some("66.67"));
    assert_eq!(hse_ev.indicators[0].weighted_score.as_deref(), Some("20.00"));
    assert_eq!(hse_ev.indicators[1].score.as_deref(), Some("66.67"));
    assert_eq!(hse_ev.indicators[1].weighted_score.as_deref(), Some("16.67"));
    assert_eq!(hse_ev.indicators[2].score.as_deref(), Some("77.78"));
    assert_eq!(hse_ev.indicators[2].weighted_score.as_deref(), Some("19.44"));
    assert_eq!(hse_ev.indicators[3].score.as_deref(), Some("80.25"));
    assert_eq!(hse_ev.indicators[3].weighted_score.as_deref(), Some("16.05"));

    // --- 6. 5R / FiveS ---
    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date: NaiveDate::from_ymd_opt(2026, 11, 7).unwrap(),
            work_location_id: Some(1),
            department_id: Some(2),
            section_id: None,
            employee_id: Some(999),
            attribution_scope: "individual".into(),
            checklist: five_s_checklist(
                [true, true, true, false],
                [true, true, false, false],
                [true, true, true, true],
                [true, false, false, false],
                [true, true, true, false],
            ),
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
            audit_date: NaiveDate::from_ymd_opt(2026, 11, 21).unwrap(),
            work_location_id: Some(1),
            department_id: Some(2),
            section_id: None,
            employee_id: Some(999),
            attribution_scope: "individual".into(),
            checklist: five_s_checklist(
                [true, true, true, true],
                [true, true, true, false],
                [true, true, false, false],
                [true, true, true, false],
                [true, true, false, false],
            ),
            findings: vec![],
            findings_summary: None,
            corrective_action: None,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    let fs_ev = five_s::evaluate(999, start, end).await?;
    assert_eq!(fs_ev.total_score.as_deref(), Some("67.50"));
    assert_eq!(fs_ev.indicators[0].score.as_deref(), Some("87.50"));
    assert_eq!(fs_ev.indicators[0].weighted_score.as_deref(), Some("17.50"));
    assert_eq!(fs_ev.indicators[1].score.as_deref(), Some("62.50"));
    assert_eq!(fs_ev.indicators[1].weighted_score.as_deref(), Some("12.50"));
    assert_eq!(fs_ev.indicators[2].score.as_deref(), Some("75.00"));
    assert_eq!(fs_ev.indicators[2].weighted_score.as_deref(), Some("15.00"));
    assert_eq!(fs_ev.indicators[3].score.as_deref(), Some("50.00"));
    assert_eq!(fs_ev.indicators[3].weighted_score.as_deref(), Some("10.00"));
    assert_eq!(fs_ev.indicators[4].score.as_deref(), Some("62.50"));
    assert_eq!(fs_ev.indicators[4].weighted_score.as_deref(), Some("12.50"));

    Ok(())
}
