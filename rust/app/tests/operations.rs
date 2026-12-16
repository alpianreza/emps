use chrono::{Datelike, NaiveDate};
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
use app::operations::qc_operator::{self, SaveQcOperatorRecordPayload};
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
    // 2970 / 3000 = 99.00% (70% = 69.3000), consistent 2/3 = 66.67% (30% = 20.0010)
    // Weighted: 69.3000 + 20.0010 = 89.3010 -> 89.30 (PROD-PRD manpower productivity removed)
    assert_eq!(ev.total_score.as_deref(), Some("89.30"));
    assert_eq!(ev.indicators.len(), 2);
    assert_eq!(ev.indicators[0].code, "PROD-TGT");
    assert_eq!(ev.indicators[0].score.as_deref(), Some("99.00"));
    assert_eq!(ev.indicators[1].code, "PROD-CST");
    assert_eq!(ev.indicators[1].score.as_deref(), Some("66.67"));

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
    assert_eq!(switched_back.indicators.len(), 2);
    assert_eq!(switched_back.indicators[1].code, "PROD-CST");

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
    assert_eq!(prod_line.total_score.as_deref(), Some("88.93"));
    assert_eq!(prod_line.indicators.len(), 2);
    assert_eq!(prod_line.indicators[0].score.as_deref(), Some("98.47"));
    assert_eq!(prod_line.indicators[0].weighted_score.as_deref(), Some("68.93"));
    assert_eq!(prod_line.indicators[1].score.as_deref(), Some("66.67"));
    assert_eq!(prod_line.indicators[1].weighted_score.as_deref(), Some("20.00"));

    let line1_sum = production::evaluate_line_summary(1, start, end).await?;
    assert_eq!(line1_sum.target_achievement_score.as_deref(), Some("71.50"));
    assert_eq!(line1_sum.manpower_productivity_score, None);
    assert_eq!(line1_sum.target_consistency_score.as_deref(), Some("66.67"));
    assert_eq!(line1_sum.total_score.as_deref(), Some("70.05"));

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

#[laravel::test]
async fn line_manpower_hrd_attendance_sync_and_style_edit(_app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    // Three active operators on Line 1 (department_id = 1)
    seed_employee(501, "YHS50501", "3204000000000501", "Op Hadir 1", 1, Some(1)).await?;
    seed_employee(502, "YHS50502", "3204000000000502", "Op Telat 2", 1, Some(1)).await?;
    seed_employee(503, "YHS50503", "3204000000000503", "Op Alpha 3", 1, Some(1)).await?;

    let d10 = NaiveDate::from_ymd_opt(2026, 11, 10).unwrap();
    // Before HRD attendance is recorded on Nov 10 -> has_attendance_data = false
    let before = production::resolve_line_manpower(1, d10).await?;
    assert_eq!(before.standard_manpower, 3);
    assert_eq!(before.attended_manpower, 0);
    assert!(!before.has_attendance_data);

    // Record HRD attendance: 501 present, 502 late, 503 unexcused_absent
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES
            (501, '2026-11-10', 'present', 0, 480),
            (502, '2026-11-10', 'late', 10, 470),
            (503, '2026-11-10', 'unexcused_absent', 0, 0)"
    )
    .insert()
    .await?;

    let snap = production::resolve_line_manpower(1, d10).await?;
    assert!(snap.has_attendance_data);
    assert_eq!(snap.standard_manpower, 3);
    assert_eq!(snap.present_count, 1);
    assert_eq!(snap.late_count, 1);
    assert_eq!(snap.attended_manpower, 2);
    assert_eq!(snap.absent_or_leave_count, 1);

    // Record line output and then update its Style & actual output
    let rec_id = production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-OLD".into()),
            record_date: d10,
            target_output: 300,
            actual_output: 280,
            standard_manpower: 3,
            actual_manpower: i16::try_from(snap.attended_manpower).unwrap(),
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: Some("Awal".into()),
        },
        actor.id,
        None,
    )
    .await?;

    production::update_line_production(
        rec_id,
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-REV-02".into()),
            record_date: d10,
            target_output: 300,
            actual_output: 310,
            standard_manpower: 3,
            actual_manpower: i16::try_from(snap.attended_manpower).unwrap(),
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 2,
            notes: Some("Revisi style".into()),
        },
        actor.id,
        None,
    )
    .await?;

    let updated_style: Option<String> =
        db::query!("SELECT style_code FROM line_production_records WHERE id = {rec_id}")
            .scalar()
            .await?;
    assert_eq!(updated_style.as_deref(), Some("STY-REV-02"));

    // Record & edit QC line inspection style
    let qc_id = qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-OLD".into()),
            inspection_date: d10,
            stage: "endline".into(),
            inspection_qty: 200,
            defect_qty: 4,
            rework_qty: 4,
            defect_category_id: None,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    qc::update_line_qc_inspection(
        qc_id,
        RecordLineQcPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("STY-REV-02".into()),
            inspection_date: d10,
            stage: "endline".into(),
            inspection_qty: 200,
            defect_qty: 2,
            rework_qty: 2,
            defect_category_id: None,
            notes: Some("Style diperbarui".into()),
        },
        actor.id,
        None,
    )
    .await?;

    let qc_style: Option<String> = db::query!("SELECT style_code FROM line_qc_inspections WHERE id = {qc_id}")
        .scalar()
        .await?;
    assert_eq!(qc_style.as_deref(), Some("STY-REV-02"));

    Ok(())
}

#[laravel::test]
async fn qc_inline_per_employee_daily_output_sync_and_saved_styles(app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    grant_permissions(&actor, &["qc.view", "qc.manage", "production.manage"]).await?;
    seed_core_org().await?;
    seed_employee(301, "YHS301", "3200000000000301", "Ani Inline", 1, Some(1)).await?;
    seed_employee(302, "YHS302", "3200000000000302", "Budi Inline", 1, Some(1)).await?;

    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
         VALUES
            (301, '2026-11-12', 'present', 0, 480),
            (302, '2026-11-12', 'present', 0, 480)"
    )
    .insert()
    .await?;

    update_settings(
        &SystemSettingsValues {
            enable_smv_module: false,
            ..Default::default()
        },
        "Non-SMV Inline Test",
        Some(actor.id),
        None,
    )
    .await?;

    let d12 = NaiveDate::from_ymd_opt(2026, 11, 12).unwrap();
    let nov_start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let nov_end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    // Recording daily line output auto-saves style_code into `styles` table and provides daily qty to QC inline context.
    production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: Some(1),
            production_order_id: None,
            style_code: Some("sty-auto-99".into()),
            record_date: d12,
            target_output: 400,
            actual_output: 350,
            standard_manpower: 2,
            actual_manpower: 2,
            standard_working_minutes: 480,
            actual_working_minutes: 480,
            rework_qty: 0,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;

    let styles_after_prod = app::operations::list_saved_styles().await?;
    assert!(styles_after_prod.iter().any(|s| s == "STY-AUTO-99"));

    // HTTP /qc/inline-context shows 350 pcs line output, STY-AUTO-99, and both pending operators.
    app.get("/qc/inline-context?department_id=1&date=2026-11-12")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_json_path("line_daily_output", 350)
        .assert_json_path("line_style_code", "STY-AUTO-99")
        .assert_json_path("total_line_employees", 2)
        .assert_json_path("completed_count", 0);

    // Inline inspection via HTTP requires employee_id.
    app.post("/qc/line-inspections")
        .acting_as(&actor)
        .form([
            ("department_id", "1"),
            ("inspection_date", "2026-11-12"),
            ("stage", "inline"),
            ("style_code", "STY-QC-88"),
            ("inspection_qty", "350"),
            ("defect_qty", "7"),
            ("rework_qty", "7"),
        ])
        .await
        .assert_invalid(&["employee_id"]);

    // Submit Inline inspection for Ani (301) with custom style STY-QC-88.
    app.post("/qc/line-inspections")
        .acting_as(&actor)
        .form([
            ("department_id", "1"),
            ("employee_id", "301"),
            ("inspection_date", "2026-11-12"),
            ("stage", "inline"),
            ("style_code", "sty-qc-88"),
            ("inspection_qty", "350"),
            ("defect_qty", "7"),
            ("rework_qty", "7"),
        ])
        .await
        .assert_redirect();

    // Ani (301) automatically disappears from pending_employees for that day, leaving Budi (302).
    let ctx_after = qc::resolve_qc_inline_context(1, d12).await?;
    assert_eq!(ctx_after.completed_count, 1);
    assert_eq!(ctx_after.pending_employees.len(), 1);
    assert_eq!(ctx_after.pending_employees[0].id, 302);
    assert_eq!(
        ctx_after.pending_employees[0].attendance_status.as_deref(),
        Some("present")
    );

    let styles_after_qc = app::operations::list_saved_styles().await?;
    assert!(styles_after_qc.iter().any(|s| s == "STY-AUTO-99"));
    assert!(styles_after_qc.iter().any(|s| s == "STY-QC-88"));

    // Per-employee Inline score applies to Ani (301), without leaking onto uninspected Budi (302).
    let ev_ani = qc::evaluate(301, nov_start, nov_end).await?;
    assert!(ev_ani.is_complete);
    assert!(ev_ani.total_score.is_some());
    let ev_budi = qc::evaluate(302, nov_start, nov_end).await?;
    assert!(!ev_budi.is_complete);
    assert!(ev_budi.total_score.is_none());

    Ok(())
}

#[laravel::test]
async fn prod_qc_zero_emp_lines_omitted_two_way_style_sync_ddmmyyyy_and_yearly_scope(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;

    // Grant production & qc permissions to actor via Super Admin role.
    let role_id: i64 = db::query!(
        "INSERT INTO roles (name, guard_name, created_at, updated_at)
         VALUES ('Super Admin', 'web', NOW(), NOW())
         ON CONFLICT (name, guard_name) DO UPDATE SET updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("super admin role id");
    let uid = actor.id;
    db::query!(
        "INSERT INTO model_has_roles (role_id, model_type, model_id)
         VALUES ({role_id}, 'App\\Models\\User', {uid})
         ON CONFLICT DO NOTHING"
    )
    .insert()
    .await?;

    // Seed 3 sewing lines: L04 (1 active emp), L05 (1 active emp, no logs), L99 (0 active emps).
    let l04_id: i64 = 104;
    let l05_id: i64 = 105;
    db::query!(
        "INSERT INTO departments (id, code, name, is_active, created_at, updated_at) VALUES
            (104, 'SEW-L04', 'Sewing L04', true, NOW(), NOW()),
            (105, 'SEW-L05', 'Sewing L05', true, NOW(), NOW()),
            (199, 'SEW-L99', 'Sewing L99 Kosong', true, NOW(), NOW())"
    )
    .insert()
    .await?;

    seed_employee(401, "YHS40401", "3204000000000401", "Operator L04", l04_id, None).await?;
    seed_employee(402, "YHS40402", "3204000000000402", "Operator L05", l05_id, None).await?;

    update_settings(
        &SystemSettingsValues {
            enable_smv_module: false,
            ..Default::default()
        },
        "Non-SMV Sync & Yearly Test",
        Some(actor.id),
        None,
    )
    .await?;

    // 1) QC fills endline on 04/12/2026 (dd/mm/yyyy format!) with style HQ272842 first.
    app.post("/qc/line-inspections")
        .acting_as(&actor)
        .form([
            ("department_id", l04_id.to_string().as_str()),
            ("inspection_date", "04/12/2026"),
            ("stage", "endline"),
            ("style_code", "hq272842"),
            ("inspection_qty", "200"),
            ("defect_qty", "2"),
            ("rework_qty", "1"),
        ])
        .await
        .assert_redirect();

    // Production manpower endpoint picks up QC's style on 04/12/2026 with source="qc".
    app.get(format!(
        "/production/line-manpower?department_id={l04_id}&date=04/12/2026"
    ))
    .acting_as(&actor)
    .await
    .assert_ok()
    .assert_json_path("line_style_code", "HQ272842")
    .assert_json_path("line_style_source", "qc");

    // Production submits daily output on 04/12/2026 WITHOUT re-entering style -> auto-inherits HQ272842!
    app.post("/production/line-outputs")
        .acting_as(&actor)
        .form([
            ("department_id", l04_id.to_string().as_str()),
            ("record_date", "04/12/2026"),
            ("target_output", "500"),
            ("actual_output", "500"),
            ("standard_manpower", "1"),
            ("actual_manpower", "1"),
            ("style_code", ""),
        ])
        .await
        .assert_redirect();

    let prod_dec_style: Option<String> = db::query!(
        "SELECT style_code FROM line_production_records
         WHERE department_id = {l04_id} AND record_date = DATE '2026-12-04' LIMIT 1"
    )
    .scalar()
    .await?;
    assert_eq!(prod_dec_style.as_deref(), Some("HQ272842"));

    // 2) Reverse direction + backfill: QC enters 15/11/2026 with empty style, then Production enters SN18615888981.
    app.post("/qc/line-inspections")
        .acting_as(&actor)
        .form([
            ("department_id", l04_id.to_string().as_str()),
            ("inspection_date", "15/11/2026"),
            ("stage", "endline"),
            ("style_code", ""),
            ("inspection_qty", "300"),
            ("defect_qty", "3"),
            ("rework_qty", "2"),
        ])
        .await
        .assert_redirect();

    app.post("/production/line-outputs")
        .acting_as(&actor)
        .form([
            ("department_id", l04_id.to_string().as_str()),
            ("record_date", "15/11/2026"),
            ("target_output", "400"),
            ("actual_output", "400"),
            ("standard_manpower", "1"),
            ("actual_manpower", "1"),
            ("style_code", "SN18615888981"),
        ])
        .await
        .assert_redirect();

    // QC's 15/11/2026 row is automatically backfilled with SN18615888981.
    let qc_nov_style: Option<String> = db::query!(
        "SELECT style_code FROM line_qc_inspections
         WHERE department_id = {l04_id} AND inspection_date = DATE '2026-11-15' LIMIT 1"
    )
    .scalar()
    .await?;
    assert_eq!(qc_nov_style.as_deref(), Some("SN18615888981"));

    // QC inline-context endpoint picks up Production's style with source="production".
    app.get(format!("/qc/inline-context?department_id={l04_id}&date=15/11/2026"))
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_json_path("line_style_code", "SN18615888981")
        .assert_json_path("line_style_source", "production");

    // 3) Zero-employee line SEW-L99 omitted; BOTH staffed lines (SEW-L04 & SEW-L05) shown in lineSummaries & prodLines.
    app.get("/production?scope=monthly&month=2026-12")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Production")
        .equals("periodScope", "monthly")
        .equals("monthLabel", "Desember 2026")
        .equals("prodLines.0.code", "SEW-L04")
        .equals("prodLines.1.code", "SEW-L05")
        .missing("prodLines.2")
        .equals("lineSummaries.0.department_code", "SEW-L04")
        .equals("lineSummaries.1.department_code", "SEW-L05")
        .missing("lineSummaries.2")
        .equals("lineLogs.0.record_date", "2026-12-04")
        .missing("lineLogs.1");

    // 4) Yearly scope aggregates BOTH Nov + Dec on /production and /qc.
    app.get("/production?scope=yearly&year=2026")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Production")
        .equals("periodScope", "yearly")
        .equals("monthLabel", "Tahun 2026")
        .equals("lineLogs.0.record_date", "2026-12-04")
        .equals("lineLogs.1.record_date", "2026-11-15")
        .missing("lineLogs.2");

    app.get("/qc?scope=yearly&year=2026")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Qc")
        .equals("periodScope", "yearly")
        .equals("monthLabel", "Tahun 2026")
        .equals("prodLines.0.code", "SEW-L04")
        .equals("prodLines.1.code", "SEW-L05")
        .missing("prodLines.2")
        .equals("lineLogs.0.inspection_date", "2026-12-04")
        .equals("lineLogs.1.inspection_date", "2026-11-15")
        .missing("lineLogs.2");

    // 5) Dedicated Line Profile page (`/production/lines/{id}` & `/qc/lines/{id}`) shows Spv, As. Spv, ADM,
    //    isolated per-line logs, scoped employee scoreboard, and 12-month yearly trend.
    db::query!(
        "INSERT INTO positions (id, department_id, code, name, level, is_active, created_at, updated_at) VALUES
            (501, 104, 'POS-SPV', 'Spv. Sewing', 3, true, NOW(), NOW()),
            (502, 104, 'POS-ASSPV', 'As. Spv Sewing', 2, true, NOW(), NOW()),
            (503, 104, 'POS-ADM', 'ADM', 2, true, NOW(), NOW())"
    )
    .insert()
    .await?;
    seed_employee(411, "YHS40411", "3204000000000411", "Ajat Sudrajat", l04_id, None).await?;
    seed_employee(412, "YHS40412", "3204000000000412", "Asep Herdi Maulana", l04_id, None).await?;
    seed_employee(413, "YHS40413", "3204000000000413", "Siti Rukmana", l04_id, None).await?;
    db::query!("UPDATE employees SET position_id = 501 WHERE id = 411")
        .update()
        .await?;
    db::query!("UPDATE employees SET position_id = 502 WHERE id = 412")
        .update()
        .await?;
    db::query!("UPDATE employees SET position_id = 503 WHERE id = 413")
        .update()
        .await?;

    // Record another line (L05) on Dec 4 to prove L04 profile logs never mix with L05.
    app.post("/production/line-outputs")
        .acting_as(&actor)
        .form([
            ("department_id", l05_id.to_string().as_str()),
            ("record_date", "04/12/2026"),
            ("target_output", "300"),
            ("actual_output", "300"),
            ("standard_manpower", "1"),
            ("actual_manpower", "1"),
        ])
        .await
        .assert_redirect();

    app.get(format!("/production/lines/{l04_id}?scope=monthly&month=2026-12"))
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/LineProfile")
        .equals("module", "production")
        .equals("profile.department_code", "SEW-L04")
        .equals("profile.total_members", 4)
        .equals("profile.leaders.0.role_group", "spv")
        .equals("profile.leaders.0.full_name", "Ajat Sudrajat")
        .equals("profile.leaders.1.role_group", "as_spv")
        .equals("profile.leaders.1.full_name", "Asep Herdi Maulana")
        .equals("profile.leaders.2.role_group", "adm")
        .equals("profile.leaders.2.full_name", "Siti Rukmana")
        .equals("prodLogs.0.record_date", "2026-12-04")
        .missing("prodLogs.1")
        .equals("board.total", 4);

    app.get(format!("/qc/lines/{l04_id}?scope=yearly&year=2026"))
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/LineProfile")
        .equals("module", "qc")
        .equals("periodScope", "yearly")
        .equals("profile.monthly_trend.11.ym", "2026-12")
        .equals("qcLogs.0.inspection_date", "2026-12-04")
        .equals("qcLogs.1.inspection_date", "2026-11-15")
        .missing("qcLogs.2")
        .equals("board.total", 4);

    app.get("/production/lines/999999")
        .acting_as(&actor)
        .await
        .assert_status(404);

    Ok(())
}

#[laravel::test]
async fn ie_skill_category_auto_code_kpi_departments_and_a_to_d_grading(app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;

    let role_id: i64 = db::query!(
        "INSERT INTO roles (name, guard_name, created_at, updated_at)
         VALUES ('Super Admin', 'web', NOW(), NOW())
         ON CONFLICT (name, guard_name) DO UPDATE SET updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("super admin role id");
    let uid = actor.id;
    db::query!(
        "INSERT INTO model_has_roles (role_id, model_type, model_id)
         VALUES ({role_id}, 'App\\Models\\User', {uid})
         ON CONFLICT DO NOTHING"
    )
    .insert()
    .await?;

    // Seed Sewing (via SEW-L04), Cutting, Finishing, and an empty SEW-A01 line + KPI profiles.
    db::query!(
        "INSERT INTO departments (id, code, name, is_active, created_at, updated_at) VALUES
            (201, 'SEW-L04', 'Sewing L04', true, NOW(), NOW()),
            (202, 'SEW-A01', 'Sewing A01', true, NOW(), NOW()),
            (203, 'CUT', 'Cutting', true, NOW(), NOW()),
            (204, 'FIN', 'Finishing', true, NOW(), NOW())"
    )
    .insert()
    .await?;
    seed_employee(501, "YHS40501", "3204000000000501", "Op Sewing", 201, None).await?;
    seed_employee(502, "YHS40502", "3204000000000502", "Op Cutting", 203, None).await?;
    seed_employee(503, "YHS40503", "3204000000000503", "Op Finishing", 204, None).await?;

    db::query!(
        "INSERT INTO assessment_profiles (id, code, name, department_id, job_family, effective_date, version, is_active, created_at, updated_at) VALUES
            (301, 'KPI-SEWING', 'Sewing (L02-L16)', 1, 'sewing', DATE '2026-01-01', 1, true, NOW(), NOW()),
            (302, 'KPI-CUTTING', 'Cutting', 203, 'cutting', DATE '2026-01-01', 1, true, NOW(), NOW()),
            (303, 'KPI-FINISHING', 'Finishing', 204, 'finishing', DATE '2026-01-01', 1, true, NOW(), NOW())"
    )
    .insert()
    .await?;

    // 1) Creating skill category WITHOUT code and WITHOUT section_id auto-generates unique codes.
    app.post("/ie/skill-categories")
        .acting_as(&actor)
        .form([
            ("name", "Jahit Single Needle"),
            ("skill_type", "machine"),
            ("department_id", "1"),
            ("description", "Standar Grade A-D"),
        ])
        .await
        .assert_redirect();

    app.post("/ie/skill-categories")
        .acting_as(&actor)
        .form([
            ("name", "Jahit Single Needle"),
            ("skill_type", "machine"),
            ("department_id", "1"),
        ])
        .await
        .assert_redirect();

    let generated_codes: Vec<String> =
        db::query!("SELECT code FROM skill_categories WHERE name = 'Jahit Single Needle' ORDER BY id ASC")
            .select()
            .await?
            .into_iter()
            .map(|r| r.try_get::<String>("code").unwrap())
            .collect();
    assert_eq!(generated_codes.len(), 2);
    assert!(generated_codes[0].starts_with("SKL-MCH-"));
    assert_ne!(generated_codes[0], generated_codes[1]);

    // 2) GET /ie returns clean KPI departments: Sewing, Cutting, Finishing (no Sewing L04 / Sewing A01).
    app.get("/ie")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Ie")
        .equals("kpiDepartments.0.name", "Sewing")
        .equals("kpiDepartments.1.name", "Cutting")
        .equals("kpiDepartments.2.name", "Finishing")
        .missing("kpiDepartments.3");

    // 3) Grade A-D mapping & numeric scores.
    assert_eq!(ie::skill_grade_label(4), "A");
    assert_eq!(ie::skill_grade_label(3), "B");
    assert_eq!(ie::skill_grade_label(2), "C");
    assert_eq!(ie::skill_grade_label(1), "D");
    assert_eq!(ie::skill_grade_label(0), "-");
    assert_eq!(ie::skill_level_score_e2(4), Some(10_000));
    assert_eq!(ie::skill_level_score_e2(3), Some(7500));
    assert_eq!(ie::skill_level_score_e2(2), Some(5000));
    assert_eq!(ie::skill_level_score_e2(1), Some(2500));

    Ok(())
}

#[laravel::test]
async fn ie_optional_photo_batch_matrix_import_and_audited_deletes(app: Application) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    seed_core_org().await?;
    let role_id: i64 = db::query!(
        "INSERT INTO roles (name, guard_name, created_at, updated_at)
         VALUES ('Super Admin', 'web', NOW(), NOW())
         ON CONFLICT (name, guard_name) DO UPDATE SET updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .unwrap();
    let uid = actor.id;
    db::query!(
        "INSERT INTO model_has_roles (role_id, model_type, model_id)
         VALUES ({role_id}, 'App\\Models\\User', {uid})
         ON CONFLICT DO NOTHING"
    )
    .insert()
    .await?;

    seed_employee(601, "YHS14265", "3204000000000601", "Agung Suherlan", 1, Some(1)).await?;
    seed_employee(602, "YHS14276", "3204000000000602", "Agus Hasanudin", 1, Some(1)).await?;

    // 1) Skill Matrix CSV import matching the factory Sewing 9-machine layout (with double-spaced "JARUM  2").
    let csv = "\
Skill Matrix Opperator Sewing 2026,,,,,,,,,,,,,,,,,,,,,,,,,\n\
,,,,,,,,,,,,Line,:,2 (Dua),,,,,,,,,,,,\n\
,,,,,,,,,,,,Update,:,2026-12-01,,,,,,,,,,,,\n\
,No,NIK,Nama,Dept,JENIS MESIN,,,,,,,,,RUMUS,12,,10,,8,,6,,Total Nilai,,Grade,Keterangan Hasil Training,Link Dokumentasi Training\n\
,,,,,JARUM 1,JARUM  2,OBRAS,OVERDECK,DACO,MAKE UP,BARTACK,PASANG KANCING,LUBANG KANCING,,A,,B,,C,,D,,,,,,\n\
,1,YHS14265,Agung Suherlan,Sewing Line 2,A,A,A,A,C,C,C,C,C,AAAACCCCC,4,48,0,0,5,40,0,0,88,,A,Lulus uji mesin,https://drive.example/doc1\n\
,2,YHS14276,Agus Hasanudin,Sewing Line 2,A,B,A,B,C,C,B,C,C,ABABCCBCC,2,24,3,30,4,32,0,0,86,,A,,\n\
,3,YHS99999,Tidak Terdaftar,Sewing Line 2,A,A,A,A,A,A,A,A,A,,,,,,,,,,,,,\n";

    let rep = ie::import_skill_matrix_bytes(
        csv.as_bytes(),
        "Skill_Matrik_Sewing_2026.csv",
        Some(1),
        NaiveDate::from_ymd_opt(2026, 12, 4).unwrap(),
        actor.id,
        None,
    )
    .await?;
    assert_eq!(rep.employees_matched, 2);
    assert_eq!(rep.categories_created, 9);
    assert_eq!(rep.skills_saved, 18);
    assert_eq!(rep.unmatched_niks, vec!["YHS99999".to_string()]);

    // Re-importing the identical file skips all 18 unchanged skills (idempotent).
    let rep2 = ie::import_skill_matrix_bytes(
        csv.as_bytes(),
        "Skill_Matrik_Sewing_2026.csv",
        Some(1),
        NaiveDate::from_ymd_opt(2026, 12, 4).unwrap(),
        actor.id,
        None,
    )
    .await?;
    assert_eq!(rep2.skills_saved, 0);
    assert_eq!(rep2.skills_unchanged, 18);

    // 2) Assessment succeeds with NO photo AND NO evidence notes!
    let jarum1_id: i64 = db::query!("SELECT id FROM skill_categories WHERE name = 'Jarum 1' LIMIT 1")
        .scalar()
        .await?
        .unwrap();
    let d04 = NaiveDate::from_ymd_opt(2026, 12, 4).unwrap();
    let no_photo_asm_id = ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: 601,
            skill_category_id: jarum1_id,
            assessment_date: d04,
            new_level: 3, // downgrade A -> B on 2026-12-04
            evidence_notes: None,
            verification_notes: None,
            notes: None,
            auto_verify: true,
            evidence: None,
        },
        actor.id,
        None,
    )
    .await?;
    let cur_lvl: i16 = db::query!(
        "SELECT current_level FROM employee_skills WHERE employee_id = 601 AND skill_category_id = {jarum1_id}"
    )
    .scalar()
    .await?
    .unwrap();
    assert_eq!(cur_lvl, 3);

    // 3) Raw SQL DELETE on skill_assessments MUST STILL FAIL (trigger immutability intact!).
    let raw_del = db::query!("DELETE FROM skill_assessments WHERE id = {no_photo_asm_id}")
        .delete()
        .await;
    assert!(raw_del.is_err());

    // 4) Audited endpoint POST /ie/assessments/{id}/delete succeeds & recomputes employee_skills back to A (4)!
    app.post(format!("/ie/assessments/{no_photo_asm_id}/delete"))
        .acting_as(&actor)
        .await
        .assert_redirect();
    let restored_lvl: i16 = db::query!(
        "SELECT current_level FROM employee_skills WHERE employee_id = 601 AND skill_category_id = {jarum1_id}"
    )
    .scalar()
    .await?
    .unwrap();
    assert_eq!(restored_lvl, 4);

    // 5) Audited delete on line_production_records & line_qc_inspections.
    let lp_id = production::record_line_production(
        RecordLineProductionPayload {
            department_id: 1,
            section_id: None,
            production_order_id: None,
            style_code: Some("ST-DEL-01".into()),
            record_date: d04,
            target_output: 500,
            actual_output: 480,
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
    app.post(format!("/production/line-outputs/{lp_id}/delete"))
        .acting_as(&actor)
        .await
        .assert_redirect();
    let lp_left: i64 = db::query!("SELECT COUNT(*) FROM line_production_records WHERE id = {lp_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    assert_eq!(lp_left, 0);

    let lq_id = qc::record_line_qc_inspection(
        RecordLineQcPayload {
            department_id: 1,
            section_id: None,
            production_order_id: None,
            style_code: Some("ST-DEL-01".into()),
            inspection_date: d04,
            stage: "endline".into(),
            inspection_qty: 100,
            defect_qty: 2,
            rework_qty: 1,
            defect_category_id: None,
            notes: None,
        },
        actor.id,
        None,
    )
    .await?;
    app.post(format!("/qc/line-inspections/{lq_id}/delete"))
        .acting_as(&actor)
        .await
        .assert_redirect();
    let lq_left: i64 = db::query!("SELECT COUNT(*) FROM line_qc_inspections WHERE id = {lq_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    assert_eq!(lq_left, 0);

    Ok(())
}

#[laravel::test]
async fn ie_skill_matrix_excludes_inactive_categories_and_reports_import_progress(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    grant_permissions(&actor, &["ie.view", "ie.manage", "ie.verify"]).await?;
    seed_core_org().await?;
    seed_employee(611, "YHS40611", "3204000000000611", "Dewi Matrix", 1, Some(1)).await?;

    let csv = concat!(
        "NO,NIK,NAMA,TANGGAL,Jarum 1,Obras Lama\n",
        "1,YHS40611,Dewi Matrix,04-12-2026,A,D\n",
    );
    let progress_key = "test-ie-import-prog-01";
    let rep = ie::import_skill_matrix_bytes_with_progress(
        csv.as_bytes(),
        "Test_Matrix.csv",
        Some(1),
        NaiveDate::from_ymd_opt(2026, 12, 4).unwrap(),
        actor.id,
        None,
        Some(progress_key),
    )
    .await?;
    assert_eq!(rep.employees_matched, 1);
    assert_eq!(rep.skills_saved, 2);

    // Job progress endpoint reports 100% done for the import key
    let prog: serde_json::Value = app
        .get(format!("/jobs/progress/{progress_key}"))
        .acting_as(&actor)
        .await
        .assert_ok()
        .json();
    assert_eq!(prog["percent"], 100);
    assert_eq!(prog["status"], "done");
    assert_eq!(prog["total"], 2);
    assert_eq!(prog["processed"], 2);

    // Soft-delete "Obras Lama" (sets is_active = false while employee_skills row remains)
    let obras_id: i64 = db::query!("SELECT id FROM skill_categories WHERE name = 'Obras Lama' LIMIT 1")
        .scalar()
        .await?
        .expect("Obras Lama category");
    app.post(format!("/ie/skill-categories/{obras_id}/delete"))
        .acting_as(&actor)
        .await
        .assert_redirect();

    // GET /ie?tab=matrix must exclude inactive "Obras Lama" from matrix prop!
    app.get("/ie?tab=matrix")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Ie")
        .equals("matrix.0.category_name", "Jarum 1")
        .missing("matrix.1");

    // ie::evaluate() must also exclude inactive "Obras Lama" (Grade D = 25%) so score is pure Grade A = 100.00!
    let ev = ie::evaluate(
        611,
        NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 12, 31).unwrap(),
    )
    .await?;
    assert!(ev.is_complete);
    assert_eq!(ev.total_score.as_deref(), Some("100.00"));

    Ok(())
}

fn excel_serial(d: NaiveDate) -> f64 {
    let epoch = NaiveDate::from_ymd_opt(1899, 12, 30).unwrap();
    (d - epoch).num_days() as f64
}

fn build_synthetic_weekly_target_xlsx() -> Vec<u8> {
    let mut wb = rust_xlsxwriter::Workbook::new();
    let ws = wb.add_worksheet();
    ws.set_name("Sheet1").unwrap();

    let d_nov02 = NaiveDate::from_ymd_opt(2026, 11, 2).unwrap();
    let d_nov03 = NaiveDate::from_ymd_opt(2026, 11, 3).unwrap();
    let d_dec05 = NaiveDate::from_ymd_opt(2026, 12, 5).unwrap();
    let d_jan01_2027 = NaiveDate::from_ymd_opt(2027, 1, 1).unwrap();
    let d_jan02_typo = NaiveDate::from_ymd_opt(2026, 1, 2).unwrap();

    // Line 2 block (rows 8..12 -> 1-based R09..R13)
    ws.write_string(8, 0, "line").unwrap();
    ws.write_string(8, 1, "tgl").unwrap();
    ws.write_number(8, 2, excel_serial(d_nov02)).unwrap();
    ws.write_number(8, 3, excel_serial(d_nov03)).unwrap();
    ws.write_string(8, 4, "ttl").unwrap();
    ws.write_number(8, 5, excel_serial(d_dec05)).unwrap();
    ws.write_number(8, 6, excel_serial(d_jan01_2027)).unwrap();
    ws.write_number(8, 7, excel_serial(d_jan02_typo)).unwrap();

    ws.write_string(9, 1, "hari").unwrap();
    ws.write_string(9, 2, "senin").unwrap();
    ws.write_string(9, 3, "selasa").unwrap();

    ws.write_string(10, 0, "2").unwrap();
    ws.write_string(10, 1, "target ").unwrap();
    ws.write_number(10, 2, 50.0).unwrap();
    ws.write_number(10, 3, 60.0).unwrap();
    ws.write_number(10, 5, 55.0).unwrap();
    ws.write_number(10, 6, 70.0).unwrap();
    ws.write_number(10, 7, 70.0).unwrap();

    ws.write_string(11, 1, "jam (7)").unwrap();
    ws.write_number(11, 2, 24.0).unwrap();
    ws.write_number(11, 3, 24.0).unwrap();
    ws.write_number(11, 5, 24.0).unwrap();
    ws.write_number(11, 6, 24.0).unwrap();
    ws.write_number(11, 7, 24.0).unwrap();

    ws.write_string(12, 1, "hasil").unwrap();
    ws.write_number(12, 2, 1200.0).unwrap();
    ws.write_string(12, 3, "s#981").unwrap();
    ws.write_number(12, 5, 1320.0).unwrap();
    ws.write_number(12, 6, 1680.0).unwrap();
    ws.write_number(12, 7, 1680.0).unwrap();

    // Line 3 block (rows 14..18)
    ws.write_string(14, 0, "line").unwrap();
    ws.write_string(14, 1, "tgl").unwrap();
    ws.write_number(14, 2, excel_serial(d_nov02)).unwrap();
    ws.write_string(15, 1, "hari").unwrap();
    ws.write_string(16, 0, "3").unwrap();
    ws.write_string(16, 1, "target").unwrap();
    ws.write_number(16, 2, 75.0).unwrap();
    ws.write_string(17, 1, "jam (7)").unwrap();
    ws.write_number(17, 2, 24.0).unwrap();
    ws.write_string(18, 1, "hasil").unwrap();
    ws.write_number(18, 2, 1800.0).unwrap();

    wb.save_to_buffer().unwrap()
}

fn write_qc_sheet_header(ws: &mut rust_xlsxwriter::Worksheet, title: &str, b2_date: NaiveDate, with_wash_iron: bool) {
    ws.write_string(0, 0, title).unwrap();
    ws.write_string(1, 0, "DATE : 27-10-2025").unwrap();
    ws.write_number(1, 1, excel_serial(b2_date)).unwrap();
    ws.write_string(3, 0, "LINE").unwrap();
    ws.write_string(3, 1, "STYLE /\nBUYER").unwrap();
    ws.write_string(3, 2, "TOTAL\nCHECKED\nQ'TY").unwrap();

    let mut c = 3u16;
    if with_wash_iron {
        ws.write_string(3, c, "WASH/IRON").unwrap();
        ws.write_string(4, c, "E01").unwrap();
        ws.write_string(5, c, "BERUBAH WARNA").unwrap();
        ws.write_string(4, c + 1, "E02").unwrap();
        ws.write_string(5, c + 1, "WASHING TIDAK RATA").unwrap();
        c += 2;
    }
    ws.write_string(3, c, "FABRIC").unwrap();
    ws.write_string(4, c, "F01").unwrap();
    ws.write_string(5, c, "SLUB / KNOT").unwrap();
    ws.write_string(4, c + 1, "F05").unwrap();
    ws.write_string(5, c + 1, "OIL, KOTOR, NODA").unwrap();
    c += 2;
    ws.write_string(3, c, "THREAD").unwrap();
    ws.write_string(4, c, "H01").unwrap();
    ws.write_string(5, c, "BUANG BENANG TIDAK BERSIH").unwrap();
    c += 1;
    ws.write_string(3, c, "TOTAL DEFECT").unwrap();
}

fn build_synthetic_qc_finishing_xlsx(include_line3: bool) -> Vec<u8> {
    let mut wb = rust_xlsxwriter::Workbook::new();
    let d_nov02 = NaiveDate::from_ymd_opt(2026, 11, 2).unwrap();
    let d_nov27_typo = NaiveDate::from_ymd_opt(2026, 11, 27).unwrap();

    // Sheet 02: Line 2 (+ optionally Line 3)
    {
        let ws = wb.add_worksheet();
        ws.set_name("02").unwrap();
        write_qc_sheet_header(ws, "DAILY DEFECT QC FINISHING (ACTUAL)", d_nov02, true);
        // Cols: 0=LINE, 1=STYLE, 2=QTY, 3=E01, 4=E02, 5=F01, 6=F05, 7=H01, 8=TOTAL DEFECT
        ws.write_string(7, 0, "2").unwrap();
        ws.write_string(7, 1, "SN18078491412  (LAYOUT)").unwrap();
        ws.write_number(7, 2, 1100.0).unwrap();
        ws.write_number(7, 3, 12.0).unwrap(); // E01
        ws.write_number(7, 6, 8.0).unwrap(); // F05
        ws.write_number(7, 7, 15.0).unwrap(); // H01
        ws.write_number(7, 8, 35.0).unwrap(); // TOTAL DEFECT

        if include_line3 {
            ws.write_string(8, 0, "3").unwrap();
            ws.write_string(8, 1, "HQ272842").unwrap();
            ws.write_number(8, 2, 1600.0).unwrap();
            ws.write_number(8, 7, 32.0).unwrap();
            ws.write_number(8, 8, 32.0).unwrap();
        }
        ws.write_string(10, 0, "TOTAL CHECKING").unwrap();
        ws.write_number(10, 2, if include_line3 { 2700.0 } else { 1100.0 })
            .unwrap();
    }

    // Sheet 30: B2 has typo 2026-11-27 -> must auto-correct to 2026-11-30!
    {
        let ws = wb.add_worksheet();
        ws.set_name("30").unwrap();
        write_qc_sheet_header(ws, "DAILY DEFECT QC FINISHING (ACTUAL)", d_nov27_typo, true);
        ws.write_string(7, 0, "2").unwrap();
        ws.write_string(7, 1, "HQ271906").unwrap();
        ws.write_number(7, 2, 900.0).unwrap();
        ws.write_number(7, 4, 10.0).unwrap(); // E02
        ws.write_number(7, 8, 10.0).unwrap();
    }

    // Summary sheet WEEKLY 1 -> must be skipped
    {
        let ws = wb.add_worksheet();
        ws.set_name("WEEKLY 1").unwrap();
        write_qc_sheet_header(ws, "WEEKLY DEFECT QC FINISHING (ACTUAL)", d_nov02, true);
        ws.write_string(7, 0, "2").unwrap();
        ws.write_number(7, 2, 99999.0).unwrap();
        ws.write_number(7, 8, 999.0).unwrap();
    }

    // Empty template sheet 26bebas -> must be skipped
    {
        let ws = wb.add_worksheet();
        ws.set_name("26bebas").unwrap();
        write_qc_sheet_header(ws, "DAILY DEFECT QC FINISHING (ACTUAL)", d_nov02, true);
    }

    wb.save_to_buffer().unwrap()
}

fn build_synthetic_qc_endline_xlsx() -> Vec<u8> {
    let mut wb = rust_xlsxwriter::Workbook::new();
    let d_nov02 = NaiveDate::from_ymd_opt(2026, 11, 2).unwrap();
    let d_nov03_typo = NaiveDate::from_ymd_opt(2026, 11, 3).unwrap();

    // Sheet 02: Line 2 checked=1250, defect=50
    {
        let ws = wb.add_worksheet();
        ws.set_name("02").unwrap();
        write_qc_sheet_header(ws, "DAILY DEFECT QC ENDLINE (ACTUAL)", d_nov02, false);
        // Cols: 0=LINE, 1=STYLE, 2=QTY, 3=F01, 4=F05, 5=H01, 6=TOTAL DEFECT
        ws.write_string(7, 0, "2").unwrap();
        ws.write_string(7, 1, "SN18078491412 (LAYOUT)").unwrap();
        ws.write_number(7, 2, 1250.0).unwrap();
        ws.write_number(7, 3, 10.0).unwrap();
        ws.write_number(7, 5, 40.0).unwrap();
        ws.write_number(7, 6, 50.0).unwrap();
    }

    // Sheet 05: B2 typo 2026-11-03 -> must auto-correct to 2026-11-05!
    {
        let ws = wb.add_worksheet();
        ws.set_name("05").unwrap();
        write_qc_sheet_header(ws, "DAILY DEFECT QC ENDLINE (ACTUAL)", d_nov03_typo, false);
        ws.write_string(7, 0, "2").unwrap();
        ws.write_string(7, 1, "SN18078491412").unwrap();
        ws.write_number(7, 2, 1300.0).unwrap();
        ws.write_number(7, 5, 26.0).unwrap();
        ws.write_number(7, 6, 26.0).unwrap();
    }

    // WEEKLY 2 with stale DAILY title -> MUST STILL be skipped by sheet name
    {
        let ws = wb.add_worksheet();
        ws.set_name("WEEKLY 2").unwrap();
        write_qc_sheet_header(ws, "DAILY DEFECT QC ENDLINE (ACTUAL)", d_nov02, false);
        ws.write_string(7, 0, "2").unwrap();
        ws.write_number(7, 2, 88888.0).unwrap();
        ws.write_number(7, 6, 888.0).unwrap();
    }

    wb.save_to_buffer().unwrap()
}

#[laravel::test]
async fn weekly_target_qc_finishing_and_endline_excel_importers_bidirectional_sync_and_http(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    grant_permissions(
        &actor,
        &["production.view", "production.manage", "qc.view", "qc.manage"],
    )
    .await?;
    seed_core_org().await?;

    // Seed SEW-L02, SEW-L03, and SEW-A02 so we verify bare "2" resolves to SEW-L02 (never SEW-A02).
    db::query!(
        "INSERT INTO departments (id, code, name, is_active, created_at, updated_at) VALUES
            (20, 'SEW-L02', 'Sewing L02', true, NOW(), NOW()),
            (21, 'SEW-L03', 'Sewing L03', true, NOW(), NOW()),
            (22, 'SEW-A02', 'Sewing A02', true, NOW(), NOW())
         ON CONFLICT (id) DO NOTHING"
    )
    .insert()
    .await?;

    seed_employee(701, "YHS40701", "3204000000000701", "Siti L02 A", 20, None).await?;
    seed_employee(702, "YHS40702", "3204000000000702", "Rina L02 B", 20, None).await?;
    seed_employee(703, "YHS40703", "3204000000000703", "Budi L03", 21, None).await?;
    for (eid, dt) in [
        (701, "2026-11-02"),
        (702, "2026-11-02"),
        (701, "2026-11-05"),
        (701, "2026-11-30"),
        (703, "2026-11-02"),
    ] {
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, actual_work_minutes)
             VALUES ({eid}, CAST({dt} AS date), 'present', 0, 480)"
        )
        .insert()
        .await?;
    }

    // Lock Dec 2026 so Weekly Target's 2026-12-05 entry must be skipped cleanly!
    let dec_period_id = create_period(
        "PER-2026-12-LOCKED",
        "Desember 2026",
        "monthly",
        NaiveDate::from_ymd_opt(2026, 12, 1).unwrap(),
        NaiveDate::from_ymd_opt(2026, 12, 31).unwrap(),
        Some(actor.id),
        None,
    )
    .await?;
    db::query!("UPDATE assessment_periods SET status = 'locked', locked_at = NOW() WHERE id = {dec_period_id}")
        .update()
        .await?;

    // 1) ORDER A — Finishing FIRST (Line 2 only) via HTTP POST /qc/import-daily-defect
    let fin_bytes_1 = build_synthetic_qc_finishing_xlsx(false);
    let fin_prog_key = "test-qc-fin-prog-01";
    app.post("/qc/import-daily-defect")
        .acting_as(&actor)
        .form([("progress_key", fin_prog_key)])
        .attach(
            "qc_file",
            Attachment::from_data(fin_bytes_1, "Daily Defect Finishing (ACTUAL) QC November 2026.xlsx"),
        )
        .await
        .assert_redirect();

    let prog_fin: serde_json::Value = app
        .get(format!("/jobs/progress/{fin_prog_key}"))
        .acting_as(&actor)
        .await
        .assert_ok()
        .json();
    assert_eq!(prog_fin["percent"], 100);
    assert_eq!(prog_fin["status"], "done");

    // Verify Finishing rows saved on SEW-L02 (id=20), sheet 30 date auto-corrected to 2026-11-30,
    // normalized style SN18078491412, and defect_breakdown_json sorted by qty DESC (H01=15, E01=12, F05=8)
    let qc_fin_row = db::query!(
        "SELECT stage, style_code, inspection_qty, defect_qty, defect_breakdown_json
         FROM line_qc_inspections
         WHERE department_id = 20 AND inspection_date = DATE '2026-11-02' AND stage = 'finishing'
         LIMIT 1"
    )
    .select_one()
    .await?
    .expect("finishing row for 2026-11-02");
    assert_eq!(
        qc_fin_row.try_get::<Option<String>>("style_code")?.as_deref(),
        Some("SN18078491412")
    );
    assert_eq!(qc_fin_row.try_get::<i32>("inspection_qty")?, 1100);
    assert_eq!(qc_fin_row.try_get::<i32>("defect_qty")?, 35);
    let bd: serde_json::Value = qc_fin_row.try_get("defect_breakdown_json")?;
    assert_eq!(bd.as_array().unwrap().len(), 3);
    assert_eq!(bd[0]["code"], "H01");
    assert_eq!(bd[0]["qty"], 15);
    assert_eq!(bd[1]["code"], "E01");
    assert_eq!(bd[1]["group"], "WASH/IRON");
    assert_eq!(bd[2]["code"], "F05");

    let nov30_fin_qty: Option<i32> = db::query!(
        "SELECT inspection_qty FROM line_qc_inspections
         WHERE department_id = 20 AND inspection_date = DATE '2026-11-30' AND stage = 'finishing' LIMIT 1"
    )
    .scalar()
    .await?;
    assert_eq!(nov30_fin_qty, Some(900));

    // Verify Production row auto-created from Finishing with HRD-synced manpower (2 attended on 2026-11-02)
    let prod_before_wt = db::query!(
        "SELECT actual_output, target_output, output_source, standard_manpower, actual_manpower, style_code
         FROM line_production_records
         WHERE department_id = 20 AND record_date = DATE '2026-11-02' LIMIT 1"
    )
    .select_one()
    .await?
    .expect("auto-created production row");
    assert_eq!(prod_before_wt.try_get::<i32>("actual_output")?, 1100);
    assert_eq!(
        prod_before_wt.try_get::<Option<String>>("output_source")?.as_deref(),
        Some("qc_finishing")
    );
    assert_eq!(prod_before_wt.try_get::<i16>("standard_manpower")?, 2);
    assert_eq!(prod_before_wt.try_get::<i16>("actual_manpower")?, 2);
    assert_eq!(
        prod_before_wt.try_get::<Option<String>>("style_code")?.as_deref(),
        Some("SN18078491412")
    );

    // 2) Weekly Target SECOND via HTTP POST /production/import-weekly-target
    let wt_bytes = build_synthetic_weekly_target_xlsx();
    let wt_prog_key = "test-wt-prog-01";
    app.post("/production/import-weekly-target")
        .acting_as(&actor)
        .form([("progress_key", wt_prog_key)])
        .attach(
            "target_file",
            Attachment::from_data(wt_bytes.clone(), "weekly target sewing.xlsx"),
        )
        .await
        .assert_redirect();

    let prog_wt: serde_json::Value = app
        .get(format!("/jobs/progress/{wt_prog_key}"))
        .acting_as(&actor)
        .await
        .assert_ok()
        .json();
    assert_eq!(prog_wt["percent"], 100);
    assert_eq!(prog_wt["status"], "done");

    // Verify locked date 2026-12-05 was skipped, Jan drag-down 2026-01-02 fixed to 2027-01-02,
    // and changeover note "s#981" preserved with daily_target_output = 60 * 24 = 1440
    let locked_cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM line_production_targets WHERE department_id = 20 AND target_date = DATE '2026-12-05'"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    assert_eq!(locked_cnt, 0);

    let jan02_fixed: Option<i32> = db::query!(
        "SELECT daily_target_output FROM line_production_targets
         WHERE department_id = 20 AND target_date = DATE '2027-01-02' LIMIT 1"
    )
    .scalar()
    .await?;
    assert_eq!(jan02_fixed, Some(1680));

    let nov03_t = db::query!(
        "SELECT target_per_slot, time_slots, daily_target_output, style_note
         FROM line_production_targets
         WHERE department_id = 20 AND target_date = DATE '2026-11-03' LIMIT 1"
    )
    .select_one()
    .await?
    .expect("nov03 target");
    assert_eq!(nov03_t.try_get::<i32>("target_per_slot")?, 60);
    assert_eq!(nov03_t.try_get::<i16>("time_slots")?, 24);
    assert_eq!(nov03_t.try_get::<i32>("daily_target_output")?, 1440);
    assert_eq!(
        nov03_t.try_get::<Option<String>>("style_note")?.as_deref(),
        Some("s#981")
    );

    // Verify existing Line 2 2026-11-02 production row got synced to target=1200 (50x24) while keeping actual=1100!
    let prod_after_wt = db::query!(
        "SELECT actual_output, target_output, target_per_slot, time_slots, output_source
         FROM line_production_records
         WHERE department_id = 20 AND record_date = DATE '2026-11-02' LIMIT 1"
    )
    .select_one()
    .await?
    .expect("synced prod row");
    assert_eq!(prod_after_wt.try_get::<i32>("actual_output")?, 1100);
    assert_eq!(prod_after_wt.try_get::<i32>("target_output")?, 1200);
    assert_eq!(prod_after_wt.try_get::<Option<i32>>("target_per_slot")?, Some(50));
    assert_eq!(prod_after_wt.try_get::<Option<i16>>("time_slots")?, Some(24));
    assert_eq!(
        prod_after_wt.try_get::<Option<String>>("output_source")?.as_deref(),
        Some("qc_finishing")
    );

    // 3) ORDER B — Target FIRST (Line 3 already has 75x24=1800 in line_production_targets) -> Finishing SECOND!
    let fin_bytes_2 = build_synthetic_qc_finishing_xlsx(true);
    let rep_fin2 = app::operations::excel_importers::import_qc_defect_bytes_with_progress(
        &fin_bytes_2,
        "Daily Defect Finishing (ACTUAL) QC November 2026.xlsx",
        None,
        None,
        actor.id,
        None,
        None,
    )
    .await?;
    assert_eq!(rep_fin2.stage, "finishing");
    assert_eq!(rep_fin2.daily_sheets_imported, 2);
    assert_eq!(rep_fin2.inspections_saved, 3);

    let l3_prod = db::query!(
        "SELECT actual_output, target_output, target_per_slot, time_slots, style_code, output_source
         FROM line_production_records
         WHERE department_id = 21 AND record_date = DATE '2026-11-02' LIMIT 1"
    )
    .select_one()
    .await?
    .expect("line 3 synced prod row");
    assert_eq!(l3_prod.try_get::<i32>("actual_output")?, 1600);
    assert_eq!(l3_prod.try_get::<i32>("target_output")?, 1800);
    assert_eq!(l3_prod.try_get::<Option<i32>>("target_per_slot")?, Some(75));
    assert_eq!(l3_prod.try_get::<Option<i16>>("time_slots")?, Some(24));
    assert_eq!(
        l3_prod.try_get::<Option<String>>("style_code")?.as_deref(),
        Some("HQ272842")
    );
    assert_eq!(
        l3_prod.try_get::<Option<String>>("output_source")?.as_deref(),
        Some("qc_finishing")
    );

    // 4) QC Endline import — stores endline separately, corrects sheet 05 B2 typo -> 2026-11-05,
    //    NEVER overwrites line_production_records.actual_output, and computes WIP gap cleanly!
    let end_bytes = build_synthetic_qc_endline_xlsx();
    let rep_end = app::operations::excel_importers::import_qc_defect_bytes_with_progress(
        &end_bytes,
        "Daily Defect Endline (ACTUAL) QC November 2026.xlsx",
        None,
        None,
        actor.id,
        None,
        None,
    )
    .await?;
    assert_eq!(rep_end.stage, "endline");
    assert_eq!(rep_end.daily_sheets_imported, 2);
    assert_eq!(rep_end.inspections_saved, 2);
    assert_eq!(rep_end.production_synced, 0);
    assert!(rep_end.warnings.iter().any(|w| w.contains("2026-11-05")));

    // Line 2 actual_output on 2026-11-02 MUST remain 1100 (NOT 1250 from Endline!)
    let l2_act_still: i32 = db::query!(
        "SELECT actual_output FROM line_production_records WHERE department_id = 20 AND record_date = DATE '2026-11-02' LIMIT 1"
    )
    .scalar()
    .await?
    .unwrap();
    assert_eq!(l2_act_still, 1100);

    // Verify LineQcSummary uses Finishing as primary (no double-counting!) and exposes Endline + WIP gap
    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();
    let qc_sum = qc::evaluate_line_summary(20, start, end).await?;
    assert!(qc_sum.has_data);
    assert_eq!(qc_sum.primary_stage.as_deref(), Some("finishing"));
    assert_eq!(qc_sum.total_inspected_qty, 2000); // 1100 + 900 Finishing only!
    assert_eq!(qc_sum.actual_defect_qty, 45); // 35 + 10 Finishing only!
    assert_eq!(qc_sum.finishing_checked_qty, 2000);
    assert_eq!(qc_sum.finishing_defect_qty, 45);
    assert_eq!(qc_sum.endline_checked_qty, 2550); // 1250 + 1300
    assert_eq!(qc_sum.endline_defect_qty, 76); // 50 + 26
    assert_eq!(qc_sum.endline_finishing_gap_qty, 550); // 2550 - 2000

    // Verify LineProfile Inertia endpoints expose new target formula, output_source, defect_breakdown_json & gap
    app.get("/production/lines/20?month=2026-11")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/LineProfile")
        .equals("qcSummary.finishing_checked_qty", 2000)
        .equals("qcSummary.endline_checked_qty", 2550)
        .equals("qcSummary.endline_finishing_gap_qty", 550);

    app.get("/qc/lines/20?month=2026-11")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/LineProfile")
        .equals("qcSummary.primary_stage", "finishing")
        .equals("qcSummary.total_inspected_qty", 2000);

    // 5) Idempotency: re-importing Finishing produces exact same 2 rows on Line 2 (no duplicates)
    app::operations::excel_importers::import_qc_defect_bytes_with_progress(
        &fin_bytes_2,
        "Daily Defect Finishing (ACTUAL) QC November 2026.xlsx",
        None,
        None,
        actor.id,
        None,
        None,
    )
    .await?;
    let fin_cnt: i64 =
        db::query!("SELECT COUNT(*) FROM line_qc_inspections WHERE department_id = 20 AND stage = 'finishing'")
            .scalar()
            .await?
            .unwrap_or(0);
    assert_eq!(fin_cnt, 2);
    let end_cnt: i64 =
        db::query!("SELECT COUNT(*) FROM line_qc_inspections WHERE department_id = 20 AND stage = 'endline'")
            .scalar()
            .await?
            .unwrap_or(0);
    assert_eq!(end_cnt, 2);

    Ok(())
}

#[test]
fn real_downloads_excel_files_parse_cleanly_if_present() {
    let Ok(home) = std::env::var("USERPROFILE").or_else(|_| std::env::var("HOME")) else {
        return;
    };
    let dl = std::path::PathBuf::from(home).join("Downloads");
    let fin_path = dl.join("Daily Defect Finishing (ACTUAL) QC November 2026 (002).xlsx");
    let end_path = dl.join("Daily Defect Endline  (ACTUAL) QC November 2026_ (002).xlsx");
    let wt_path = dl.join("weekly target sewing (62) (004).xlsx");

    if fin_path.exists() {
        let bytes = std::fs::read(&fin_path).unwrap();
        let parsed = app::operations::excel_importers::parse_qc_defect_bytes(
            &bytes,
            fin_path.file_name().unwrap().to_str().unwrap(),
            None,
            None,
        )
        .expect("Finishing real xlsx should parse");
        assert_eq!(parsed.detected_stage, "finishing");
        assert_eq!(parsed.daily_sheets_imported, 20);
        assert_eq!(parsed.entries.len(), 258);
        assert!(
            parsed
                .entries
                .iter()
                .any(|e| e.sheet_name == "30" && e.inspection_date == NaiveDate::from_ymd_opt(2026, 11, 30).unwrap()),
            "Sheet 30 B2 date typo should be auto-corrected to 2026-11-30"
        );
    }

    if end_path.exists() {
        let bytes = std::fs::read(&end_path).unwrap();
        let parsed = app::operations::excel_importers::parse_qc_defect_bytes(
            &bytes,
            end_path.file_name().unwrap().to_str().unwrap(),
            None,
            None,
        )
        .expect("Endline real xlsx should parse");
        assert_eq!(parsed.detected_stage, "endline");
        assert_eq!(parsed.daily_sheets_imported, 20);
        assert_eq!(parsed.entries.len(), 258);
        assert!(
            parsed
                .entries
                .iter()
                .any(|e| e.sheet_name == "05" && e.inspection_date == NaiveDate::from_ymd_opt(2026, 11, 5).unwrap()),
            "Sheet 05 B2 date typo should be auto-corrected to 2026-11-05"
        );
    }

    if wt_path.exists() {
        let bytes = std::fs::read(&wt_path).unwrap();
        let parsed = app::operations::excel_importers::parse_weekly_target_bytes(
            &bytes,
            wt_path.file_name().unwrap().to_str().unwrap(),
            None,
        )
        .expect("Weekly target real xlsx should parse");
        let l2_nov02 = parsed
            .entries
            .iter()
            .find(|e| e.line_raw == "2" && e.target_date == NaiveDate::from_ymd_opt(2026, 11, 2).unwrap())
            .expect("Line 2 on 2026-11-02");
        assert_eq!(l2_nov02.target_per_slot, 50);
        assert_eq!(l2_nov02.time_slots, 24);
        assert_eq!(l2_nov02.daily_target_output, 1200);
        assert!(
            parsed.entries.iter().any(|e| e.style_note.as_deref() == Some("s#981")),
            "Changeover note s#981 should be captured"
        );
        assert!(
            parsed.entries.iter().any(|e| e.target_date.year() == 2027),
            "Jan 2026 drag-down typo should be auto-corrected to 2027"
        );
    }
}

#[test]
fn qc_operator_formula_boundaries_grades_and_flags() {
    // 1) Boundary A (Hijau): >= 85.0  (H=20, D=15 -> (1 - 15/100)*100 = 85.0)
    let a = qc_operator::compute_qc_operator_score(15, 20, false);
    assert_eq!(a.total_checks, 600);
    assert_eq!(a.max_defect_limit, 100);
    assert_eq!(a.score_1dp.as_deref(), Some("85.0"));
    assert_eq!(a.grade, Some("A"));
    assert_eq!(a.grade_color, Some("emerald"));
    assert!(a.flags.is_empty());

    // 2) Boundary B (Hijau): 75.0 - 84.9  (H=20, D=25 -> 75.0; H=200, D=151 -> 84.9)
    let b_low = qc_operator::compute_qc_operator_score(25, 20, false);
    assert_eq!(b_low.score_1dp.as_deref(), Some("75.0"));
    assert_eq!(b_low.grade, Some("B"));
    let b_high = qc_operator::compute_qc_operator_score(151, 200, false);
    assert_eq!(b_high.score_1dp.as_deref(), Some("84.9"));
    assert_eq!(b_high.grade, Some("B"));

    // 3) Boundary C (Kuning): 60.1 - 74.9  (H=200, D=251 -> 74.9; H=200, D=399 -> 60.1)
    let c_high = qc_operator::compute_qc_operator_score(251, 200, false);
    assert_eq!(c_high.score_1dp.as_deref(), Some("74.9"));
    assert_eq!(c_high.grade, Some("C"));
    assert_eq!(c_high.grade_color, Some("amber"));
    let c_low = qc_operator::compute_qc_operator_score(399, 200, false);
    assert_eq!(c_low.score_1dp.as_deref(), Some("60.1"));
    assert_eq!(c_low.grade, Some("C"));

    // 4) Boundary D (Merah): <= 60.0 (>= 2 pcs/hari)
    let d_edge = qc_operator::compute_qc_operator_score(40, 20, false);
    assert_eq!(d_edge.score_1dp.as_deref(), Some("60.0"));
    assert_eq!(d_edge.grade, Some("D"));
    assert_eq!(d_edge.grade_color, Some("red"));
    assert_eq!(d_edge.avg_defect_per_day.as_deref(), Some("2.00"));

    // 5) Clamped at 0.0 when D > H * 5 (never negative)
    let clamped = qc_operator::compute_qc_operator_score(130, 20, false);
    assert_eq!(clamped.score_1dp.as_deref(), Some("0.0"));
    assert_eq!(clamped.grade, Some("D"));

    // 6) Old employee with D > 0 and H = 0 -> "Perlu Cek Absen" (NO #DIV/0!, NO auto 0!)
    let check_att = qc_operator::compute_qc_operator_score(7, 0, false);
    assert!(check_att.needs_attendance_check);
    assert_eq!(check_att.score_1dp, None);
    assert_eq!(check_att.grade, None);
    assert!(check_att.flags.contains(&qc_operator::FLAG_CHECK_ATTENDANCE.to_string()));

    // 7) Low sample (0 < H < 5) -> score STILL displayed + "Sampel Belum Cukup"
    let low = qc_operator::compute_qc_operator_score(2, 4, false);
    assert!(low.low_sample);
    assert_eq!(low.total_checks, 120);
    assert_eq!(low.score_1dp.as_deref(), Some("90.0"));
    assert_eq!(low.grade, Some("A"));
    assert!(low.flags.contains(&qc_operator::FLAG_LOW_SAMPLE.to_string()));

    // 8) New hire (<= 30 days) with H = 3 -> BOTH new-hire tolerance AND low-sample flags
    let nh = qc_operator::compute_qc_operator_score(1, 3, true);
    assert!(nh.is_new_hire);
    assert!(nh.low_sample);
    assert!(nh.flags.contains(&qc_operator::FLAG_NEW_HIRE.to_string()));
    assert!(nh.flags.contains(&qc_operator::FLAG_LOW_SAMPLE.to_string()));
}

#[test]
fn real_dhu_spv_qc_xls_parses_weekly_sums_and_fixes_broken_totals_if_present() {
    let path = std::path::Path::new(
        r"C:\Users\REZA\.gemini\antigravity\brain\50a7ffb8-88f8-4f5b-9936-f47dcb3e33db\.user_uploaded\media_1797404323764_b44c18a0.xls",
    );
    if !path.exists() {
        return;
    }
    let bytes = std::fs::read(path).expect("read uploaded DHU xls");
    let parsed = qc_operator::parse_dhu_workbook_bytes(&bytes, None, 2026)
        .expect("parse uploaded DHU xls cleanly");

    assert!(parsed.sheets_scanned >= 6, "Should scan June..November/December monthly sheets");
    assert!(
        parsed.broken_totals_corrected >= 6,
        "Must detect and correct truncated Excel SUM formulas from WEEKLY 1-5 directly (found {})",
        parsed.broken_totals_corrected
    );

    // Verify specific truncated Excel SUM formulas were overridden with exact WEEKLY 1-5 sums!
    let wini_sep = parsed
        .rows
        .iter()
        .find(|r| r.review_month == "2026-09" && r.raw_name.to_ascii_lowercase().contains("wini septiani"))
        .expect("Wini Septiani September row");
    assert_eq!(wini_sep.weekly_sum, 40, "Wini Septiani Sep: 8+10+5+8+9 = 40 (not broken Excel 17)");

    let yuli_nov = parsed
        .rows
        .iter()
        .find(|r| r.review_month == "2026-11" && r.raw_name.to_ascii_lowercase().contains("yuli yuningsih"))
        .expect("Yuli Yuningsih November row");
    assert_eq!(yuli_nov.weekly_sum, 25, "Yuli Yuningsih Nov: 6+8+8+3 = 25 (not broken Excel 3)");

    let fauzan_nov = parsed
        .rows
        .iter()
        .find(|r| r.review_month == "2026-11" && r.raw_name.to_ascii_lowercase().contains("fauzan"))
        .expect("Fauzan Fathur November row");
    assert_eq!(fauzan_nov.weekly_sum, 5, "Fauzan Fathur Nov: 3+2 = 5 (not broken Excel 0)");
}

#[laravel::test]
async fn qc_operator_monthly_consolidation_new_hire_tolerance_and_kpi_qc_routing(
    app: Application,
) -> laravel::Result<()> {
    let actor = User::factory().create().await?;
    grant_permissions(&actor, &["qc.view", "qc.manage", "hrd.view"]).await?;
    seed_core_org().await?;

    // Seed QC Department + distinct positions: Operator QC vs Spv. QC (non-operator)
    db::query!(
        "INSERT INTO departments (id, code, name, is_active)
         VALUES (70, 'QC', 'Quality Control', true)
         ON CONFLICT (id) DO NOTHING"
    )
    .statement()
    .await?;

    db::query!(
        "INSERT INTO positions (id, department_id, code, name, job_family, is_active, created_at, updated_at)
         VALUES
           (701, 70, 'POS-QC-OPERATOR', 'Operator', 'qc_inspector', true, NOW(), NOW()),
           (702, 70, 'POS-QC-SPV-QC', 'Spv. QC', 'qc_inspector', true, NOW(), NOW())
         ON CONFLICT (id) DO NOTHING"
    )
    .statement()
    .await?;

    // Profile 1: KPI-QC-OPERATOR scoped strictly to position_id = 701 (POS-QC-OPERATOR)
    let op_prof_id: i64 = db::query!(
        "INSERT INTO assessment_profiles (code, name, job_family, department_id, position_id, version, effective_date, is_active, created_at, updated_at)
         VALUES ('KPI-QC-OPERATOR', 'Template KPI — Operator QC (DHU 100% Kualitas)', 'qc', 70, 701, 1, DATE '2023-01-01', true, NOW(), NOW())
         ON CONFLICT (code) DO UPDATE SET department_id = 70, position_id = 701, is_active = true
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("kpi-qc-operator profile");

    db::query!("DELETE FROM assessment_weights WHERE assessment_profile_id = {op_prof_id}")
        .delete()
        .await?;
    for (mod_name, wt, req) in [
        ("hrd", "40.00", true),
        ("production", "0.00", false),
        ("qc", "30.00", false),
        ("ie", "0.00", false),
        ("hse", "15.00", true),
        ("five_s", "15.00", true),
    ] {
        db::query!(
            "INSERT INTO assessment_weights
                (assessment_profile_id, source_module, weight_pct, is_required, version, effective_date, is_active, created_at, updated_at)
             VALUES ({op_prof_id}, {mod_name}, CAST({wt} AS numeric), {req}, 1, DATE '2023-01-01', true, NOW(), NOW())"
        )
        .statement()
        .await?;
    }

    // Profile 2: KPI-QC (department-level, position_id NULL) for non-operator QC staff (Spv/Mgr/Inhouse) -> Office Review
    let staff_prof_id: i64 = db::query!(
        "INSERT INTO assessment_profiles (code, name, job_family, department_id, position_id, version, effective_date, is_active, created_at, updated_at)
         VALUES ('KPI-QC', 'Template KPI — Staf & Pengawas QC (Non-Operator)', 'qc', 70, NULL, 1, DATE '2023-01-01', true, NOW(), NOW())
         ON CONFLICT (code) DO UPDATE SET department_id = 70, position_id = NULL, is_active = true
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("kpi-qc staff profile");

    db::query!("DELETE FROM assessment_weights WHERE assessment_profile_id = {staff_prof_id}")
        .delete()
        .await?;
    for (mod_name, wt, req) in [
        ("hrd", "40.00", true),
        ("production", "30.00", false),
        ("qc", "0.00", false),
        ("ie", "0.00", false),
        ("hse", "15.00", true),
        ("five_s", "15.00", true),
    ] {
        db::query!(
            "INSERT INTO assessment_weights
                (assessment_profile_id, source_module, weight_pct, is_required, version, effective_date, is_active, created_at, updated_at)
             VALUES ({staff_prof_id}, {mod_name}, CAST({wt} AS numeric), {req}, 1, DATE '2023-01-01', true, NOW(), NOW())"
        )
        .statement()
        .await?;
    }

    // 1) Old QC operator (>30 days, joined 2024-01-10): 20 fingerprint days, Endline 7 + Finishing 5 + Ukur 3 = D 15 -> 85.0 (A)
    seed_employee(701, "YHS70001", "3204000000000701", "Sari QC Lama", 70, None).await?;
    db::query!("UPDATE employees SET position_id = 701, join_date = DATE '2024-01-10' WHERE id = 701")
        .statement()
        .await?;
    for day in 2..=21 {
        let d = format!("2026-11-{day:02}");
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, early_leave_minutes, created_at, updated_at)
             VALUES (701, CAST({d} AS date), 'present', 0, 0, NOW(), NOW())"
        )
        .statement()
        .await?;
    }
    qc_operator::save_record(
        SaveQcOperatorRecordPayload {
            employee_id: 701,
            review_month: "2026-11".into(),
            endline_defect: 7,
            finishing_defect: 5,
            ukur_defect: 3,
            notes: Some("Konsolidasi 3 bagian".into()),
        },
        Some(actor.id),
        None,
    )
    .await?;

    // 2) Old QC operator with D = 9 but H = 0 -> "Perlu Cek Absen" (NO div-by-zero, NO auto 0!)
    seed_employee(702, "YHS70002", "3204000000000702", "Dini Tanpa Absen", 70, None).await?;
    db::query!("UPDATE employees SET position_id = 701, join_date = DATE '2023-05-01' WHERE id = 702")
        .statement()
        .await?;
    qc_operator::save_record(
        SaveQcOperatorRecordPayload {
            employee_id: 702,
            review_month: "2026-11".into(),
            endline_defect: 9,
            finishing_defect: 0,
            ukur_defect: 0,
            notes: None,
        },
        Some(actor.id),
        None,
    )
    .await?;

    // 3) New hire QC operator (joined 2026-11-16 -> tenure 14 days <= 30):
    //    Mon-Fri workdays in [2026-11-16..2026-11-30] = 11 weekdays; 1 manual sick day -> fallback = 10;
    //    fingerprint only has 2 days -> H = MAX(2, 11 - 1) = 10!
    //    D = 5 -> (1 - 5/(10*5))*100 = 90.0 (Grade A) + "Toleransi Karyawan Baru (<=30 hari)"
    seed_employee(703, "YHS70003", "3204000000000703", "Rani QC Baru", 70, None).await?;
    db::query!("UPDATE employees SET position_id = 701, join_date = DATE '2026-11-16' WHERE id = 703")
        .statement()
        .await?;
    for d in ["2026-11-16", "2026-11-17"] {
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, early_leave_minutes, created_at, updated_at)
             VALUES (703, CAST({d} AS date), 'present', 0, 0, NOW(), NOW())"
        )
        .statement()
        .await?;
    }
    db::query!(
        "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, early_leave_minutes, created_at, updated_at)
         VALUES (703, DATE '2026-11-19', 'sick_verified', 0, 0, NOW(), NOW())"
    )
    .statement()
    .await?;
    qc_operator::save_record(
        SaveQcOperatorRecordPayload {
            employee_id: 703,
            review_month: "2026-11".into(),
            endline_defect: 2,
            finishing_defect: 2,
            ukur_defect: 1,
            notes: None,
        },
        Some(actor.id),
        None,
    )
    .await?;

    // 4) Low sample operator (H = 3 < 5, D = 3): (1 - 3/15)*100 = 80.0 (Grade B) + "Sampel Belum Cukup"
    seed_employee(704, "YHS70004", "3204000000000704", "Nia Sampel Minim", 70, None).await?;
    db::query!("UPDATE employees SET position_id = 701, join_date = DATE '2022-03-01' WHERE id = 704")
        .statement()
        .await?;
    for d in ["2026-11-02", "2026-11-03", "2026-11-04"] {
        db::query!(
            "INSERT INTO attendance_records (employee_id, attendance_date, status, late_minutes, early_leave_minutes, created_at, updated_at)
             VALUES (704, CAST({d} AS date), 'present', 0, 0, NOW(), NOW())"
        )
        .statement()
        .await?;
    }
    qc_operator::save_record(
        SaveQcOperatorRecordPayload {
            employee_id: 704,
            review_month: "2026-11".into(),
            endline_defect: 3,
            finishing_defect: 0,
            ukur_defect: 0,
            notes: None,
        },
        Some(actor.id),
        None,
    )
    .await?;

    // 5) Non-operator QC supervisor (Spv. QC, pos 702): MUST be rejected from QC Operator DHU & excluded from `/qc?tab=operators`
    seed_employee(705, "YHS70005", "3204000000000705", "Rizal Spv QC", 70, None).await?;
    db::query!("UPDATE employees SET position_id = 702, join_date = DATE '2021-01-01' WHERE id = 705")
        .statement()
        .await?;
    let spv_err = qc_operator::save_record(
        SaveQcOperatorRecordPayload {
            employee_id: 705,
            review_month: "2026-11".into(),
            endline_defect: 1,
            finishing_defect: 0,
            ukur_defect: 0,
            notes: None,
        },
        Some(actor.id),
        None,
    )
    .await;
    assert!(spv_err.is_err(), "Spv. QC must NOT be allowed into Operator QC DHU");

    let start = NaiveDate::from_ymd_opt(2026, 11, 1).unwrap();
    let end = NaiveDate::from_ymd_opt(2026, 11, 30).unwrap();

    // Spv. QC resolves to KPI-QC (qc weight = 0 -> non-qc_operator) and uses Office Review on production module!
    let ev705_qc = qc::evaluate(705, start, end).await?;
    assert_eq!(ev705_qc.profile_code.as_deref(), Some("KPI-QC"));
    assert_eq!(ev705_qc.status, "TIDAK DINILAI (NON-QC)");
    let ev705_prod = production::evaluate(705, start, end).await?;
    assert_eq!(ev705_prod.metrics["scoring_mode"], "office_review");

    // Verify KPI-QC-OPERATOR routing through qc::evaluate (100% quality, single QC-OPR indicator)
    let ev701 = qc::evaluate(701, start, end).await?;
    assert_eq!(ev701.profile_code.as_deref(), Some("KPI-QC-OPERATOR"));
    assert!(ev701.is_complete);
    assert_eq!(ev701.total_score.as_deref(), Some("85.00"));
    assert_eq!(ev701.indicators.len(), 1);
    assert_eq!(ev701.indicators[0].code, "QC-OPR");
    assert_eq!(ev701.indicators[0].weight_pct, "100.00");
    assert_eq!(ev701.metrics["total_defect"], 15);
    assert_eq!(ev701.metrics["endline_defect"], 7);
    assert_eq!(ev701.metrics["finishing_defect"], 5);
    assert_eq!(ev701.metrics["ukur_defect"], 3);
    assert_eq!(ev701.metrics["total_checks"], 600);
    assert_eq!(ev701.metrics["grade"], "A");

    let ev702 = qc::evaluate(702, start, end).await?;
    assert!(!ev702.is_complete);
    assert_eq!(ev702.total_score, None);
    assert!(ev702.missing_reasons[0].contains("Perlu Cek Absen"));

    let ev703 = qc::evaluate(703, start, end).await?;
    assert!(ev703.is_complete);
    assert_eq!(ev703.metrics["fingerprint_days"], 2);
    assert_eq!(ev703.metrics["effective_days"], 10);
    assert_eq!(ev703.metrics["total_checks"], 300);
    assert_eq!(ev703.total_score.as_deref(), Some("90.00"));
    assert_eq!(ev703.metrics["grade"], "A");

    let ev704 = qc::evaluate(704, start, end).await?;
    assert!(ev704.is_complete);
    assert_eq!(ev704.total_score.as_deref(), Some("80.00"));
    assert_eq!(ev704.metrics["grade"], "B");
    assert!(
        ev704.metrics["flags"]
            .as_array()
            .unwrap()
            .iter()
            .any(|v| v.as_str() == Some(qc_operator::FLAG_LOW_SAMPLE))
    );

    // Verify Inertia HTTP endpoint `/qc?tab=operators&month=2026-11`:
    // ONLY the 4 Operator QC rows appear (Spv. QC 705 is excluded!)
    app.get("/qc?tab=operators&month=2026-11")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/Qc")
        .equals("activeTab", "operators")
        .equals("operatorBoard.summary.total_operators", 4)
        .equals("operatorBoard.summary.recorded_count", 4)
        .equals("operatorBoard.summary.scored_count", 3)
        .equals("operatorBoard.summary.needs_attendance_check_count", 1)
        .equals("operatorBoard.summary.low_sample_count", 1)
        .equals("operatorBoard.summary.new_hire_tolerance_count", 1);

    // Verify `/office-reviews`: ONLY Spv. QC (705) appears for dept 70 (all 4 Operator QC are excluded!)
    app.get("/office-reviews?month=2026-11&department_id=70")
        .acting_as(&actor)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Operations/OfficeReviews")
        .equals("stats.totalEmployees", 1);

    Ok(())
}
