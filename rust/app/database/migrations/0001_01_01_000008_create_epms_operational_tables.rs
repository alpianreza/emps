use laravel::db::{AnyTransaction, Driver};

/// Mirrors the 18 operational non-HRD tables (Production, QC, IE, HSE, 5R)
/// and `skill_assessments` immutability trigger for isolated `cargo test` slots.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    // --- Production & Working Hours ---
    tx.schema()
        .create("production_orders", |table| {
            table.id();
            table.string("order_number").length(60).unique();
            table.string("buyer_name").length(120);
            table.string("style_code").length(60);
            table.string("style_name").length(160);
            table.integer("order_qty");
            table.integer("completed_qty").default(0);
            table.decimal("difficulty_factor", 6, 4).default(1.0);
            table.date("start_date");
            table.date("due_date");
            table.date("completed_date").nullable();
            table.string("status").length(30).default("in_progress");
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.index(["status", "due_date"]);
            table.index("style_code");
        })
        .await?;

    tx.schema()
        .create("production_operations", |table| {
            table.id();
            table.big_integer("department_id");
            table.big_integer("section_id").nullable();
            table.string("operation_code").length(50).unique();
            table.string("operation_name").length(160);
            table.string("machine_type").length(100).nullable();
            table.decimal("standard_smv", 10, 4);
            table.string("difficulty_level").length(30).default("medium");
            table.decimal("difficulty_multiplier", 6, 4).default(1.0);
            table.boolean("is_active").default(true);
            table.timestamps();
            table.index(["department_id", "section_id", "is_active"]);
        })
        .await?;

    tx.schema()
        .create("production_targets", |table| {
            table.id();
            table.big_integer("production_order_id");
            table.big_integer("operation_id");
            table.big_integer("employee_id").nullable();
            table.big_integer("section_id").nullable();
            table.date("target_date");
            table.integer("base_target_qty");
            table.decimal("adjusted_target_qty", 10, 2);
            table.decimal("smv_used", 10, 4);
            table.small_integer("working_minutes_planned").default(480);
            table.integer("version").default(1);
            table.text("change_reason").nullable();
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.index(["employee_id", "target_date"]);
        })
        .await?;

    tx.schema()
        .create("production_records", |table| {
            table.id();
            table.big_integer("employee_id");
            table.big_integer("production_order_id");
            table.big_integer("operation_id");
            table.big_integer("production_target_id").nullable();
            table.date("record_date");
            table.integer("actual_output");
            table.integer("rework_qty").default(0);
            table.decimal("smv_applied", 10, 4);
            table.decimal("earned_standard_minutes", 12, 4);
            table.decimal("adjusted_target_snapshot", 10, 2);
            table.boolean("sop_compliance_flag").default(true);
            table.boolean("order_completed_on_time").default(true);
            table.boolean("is_locked").default(false);
            table.text("notes").nullable();
            table.big_integer("recorded_by").nullable();
            table.timestamps();
            table.index(["employee_id", "record_date"]);
        })
        .await?;

    tx.schema()
        .create("working_hours", |table| {
            table.id();
            table.big_integer("employee_id");
            table.date("work_date");
            table.small_integer("scheduled_minutes").default(480);
            table.small_integer("effective_working_minutes").default(480);
            table.small_integer("overtime_minutes").default(0);
            table.small_integer("idle_non_operator_minutes").default(0);
            table.text("notes").nullable();
            table.big_integer("recorded_by").nullable();
            table.timestamps();
            table.unique(["employee_id", "work_date"]);
        })
        .await?;

    tx.schema()
        .create("downtime_records", |table| {
            table.id();
            table.big_integer("employee_id").nullable();
            table.big_integer("section_id").nullable();
            table.big_integer("production_order_id").nullable();
            table.date("record_date");
            table.small_integer("downtime_minutes");
            table.string("category").length(40);
            table.boolean("attributable_to_operator").default(false);
            table.text("reason");
            table.big_integer("verified_by").nullable();
            table.timestamps();
            table.index(["employee_id", "record_date", "attributable_to_operator"]);
        })
        .await?;

    tx.schema()
        .create("line_production_records", |table| {
            table.id();
            table.big_integer("department_id");
            table.big_integer("section_id").nullable();
            table.big_integer("production_order_id").nullable();
            table.string("style_code").length(60).nullable();
            table.date("record_date");
            table.integer("target_output");
            table.integer("actual_output");
            table.small_integer("standard_manpower");
            table.small_integer("actual_manpower");
            table.small_integer("standard_working_minutes").default(480);
            table.small_integer("actual_working_minutes").default(480);
            table.integer("rework_qty").default(0);
            table.text("notes").nullable();
            table.big_integer("recorded_by").nullable();
            table.timestamps();
            table.index(["department_id", "record_date"]);
        })
        .await?;

    // --- Quality Control (QC) ---
    tx.schema()
        .create("defect_categories", |table| {
            table.id();
            table.string("code").length(40).unique();
            table.string("name").length(140);
            table.string("severity").length(20).default("major");
            table.decimal("weight_multiplier", 6, 4).default(1.0);
            table.text("description").nullable();
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("defect_root_causes", |table| {
            table.id();
            table.string("code").length(40).unique();
            table.string("name").length(140);
            table.string("cause_group").length(30);
            table.boolean("affects_operator_score").default(false);
            table.text("description").nullable();
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("qc_inspections", |table| {
            table.id();
            table.big_integer("employee_id");
            table.big_integer("production_order_id");
            table.big_integer("operation_id");
            table.date("inspection_date");
            table.integer("inspection_qty");
            table.integer("passed_first_pass_qty");
            table.integer("defect_qty").default(0);
            table.integer("self_detected_qty").default(0);
            table.boolean("quality_compliance_flag").default(true);
            table.big_integer("inspector_id").nullable();
            table.boolean("is_locked").default(false);
            table.text("notes").nullable();
            table.timestamps();
            table.index(["employee_id", "inspection_date"]);
        })
        .await?;

    tx.schema()
        .create("defect_records", |table| {
            table.id();
            table.big_integer("qc_inspection_id");
            table.big_integer("employee_id");
            table.big_integer("defect_category_id");
            table.big_integer("root_cause_id");
            table.integer("defect_qty");
            table.boolean("is_repeated_defect").default(false);
            table.string("investigation_status").length(30).default("verified");
            table.text("investigation_notes").nullable();
            table.big_integer("investigated_by").nullable();
            table.timestamp("investigated_at").nullable();
            table.string("evidence_path").length(255).nullable();
            table.boolean("affects_operator_score").default(false);
            table.timestamps();
            table.index(["employee_id", "affects_operator_score"]);
        })
        .await?;

    tx.schema()
        .create("rework_records", |table| {
            table.id();
            table.big_integer("qc_inspection_id").nullable();
            table.big_integer("defect_record_id").nullable();
            table.big_integer("employee_id");
            table.big_integer("root_cause_id");
            table.integer("rework_qty");
            table.integer("completed_qty").default(0);
            table.date("rework_date");
            table.boolean("affects_operator_score").default(false);
            table.text("notes").nullable();
            table.big_integer("verified_by").nullable();
            table.timestamps();
            table.index(["employee_id", "rework_date"]);
        })
        .await?;

    tx.schema()
        .create("line_qc_inspections", |table| {
            table.id();
            table.big_integer("department_id");
            table.big_integer("section_id").nullable();
            table.big_integer("production_order_id").nullable();
            table.string("style_code").length(60).nullable();
            table.date("inspection_date");
            table.string("stage").length(20).default("endline");
            table.integer("inspection_qty");
            table.integer("defect_qty").default(0);
            table.integer("rework_qty").default(0);
            table.big_integer("defect_category_id").nullable();
            table.big_integer("inspector_id").nullable();
            table.text("notes").nullable();
            table.timestamps();
            table.index(["department_id", "inspection_date"]);
        })
        .await?;

    // --- Industrial Engineering (IE) ---
    tx.schema()
        .create("skill_categories", |table| {
            table.id();
            table.big_integer("department_id").nullable();
            table.big_integer("section_id").nullable();
            table.string("code").length(40).unique();
            table.string("name").length(150);
            table.string("skill_type").length(30);
            table.text("description").nullable();
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("smv_standards", |table| {
            table.id();
            table.big_integer("operation_id");
            table.string("style_code").length(60);
            table.decimal("smv_minutes", 10, 4);
            table.date("effective_date");
            table.integer("version").default(1);
            table.boolean("is_current").default(true);
            table.big_integer("approved_by").nullable();
            table.text("notes").nullable();
            table.timestamps();
            table.unique(["operation_id", "style_code", "version"]);
        })
        .await?;

    tx.schema()
        .create("skill_assessments", |table| {
            table.id();
            table.big_integer("employee_id");
            table.big_integer("skill_category_id");
            table.big_integer("assessor_id");
            table.date("assessment_date");
            table.small_integer("previous_level").default(0);
            table.small_integer("new_level");
            table.decimal("previous_score", 6, 2).default(0.0);
            table.decimal("new_score", 6, 2);
            table.string("evidence_path").length(255).nullable();
            table.string("evidence_original_name").length(255).nullable();
            table.text("evidence_notes").nullable();
            table.string("verification_status").length(20).default("pending");
            table.big_integer("verified_by").nullable();
            table.timestamp("verified_at").nullable();
            table.text("verification_notes").nullable();
            table.text("notes").nullable();
            table.timestamps();
            table.index(["employee_id", "assessment_date"]);
            table.index("verification_status");
        })
        .await?;

    tx.schema()
        .create("employee_skills", |table| {
            table.id();
            table.big_integer("employee_id");
            table.big_integer("skill_category_id");
            table.small_integer("current_level").default(0);
            table.decimal("current_score", 6, 2).default(0.0);
            table.big_integer("last_assessment_id");
            table.date("last_assessed_at");
            table.big_integer("verified_by").nullable();
            table.timestamps();
            table.unique(["employee_id", "skill_category_id"]);
        })
        .await?;

    tx.schema()
        .create("efficiency_records", |table| {
            table.id();
            table.big_integer("employee_id");
            table.date("period_date");
            table.decimal("earned_minutes", 12, 4);
            table.decimal("available_minutes", 12, 4);
            table.decimal("efficiency_pct", 8, 4);
            table.string("source_reference").length(120).default("ie_time_study");
            table.big_integer("recorded_by").nullable();
            table.boolean("is_locked").default(false);
            table.text("notes").nullable();
            table.timestamps();
            table.unique(["employee_id", "period_date", "source_reference"]);
        })
        .await?;

    // --- HSE & 5R ---
    tx.schema()
        .create("safety_inspections", |table| {
            table.id();
            table.big_integer("inspector_id");
            table.date("inspection_date");
            table.big_integer("work_location_id");
            table.big_integer("department_id");
            table.big_integer("section_id").nullable();
            table.big_integer("employee_id").nullable();
            table.string("attribution_scope").length(20).default("area_only");
            table.boolean("ppe_compliant").default(true);
            table.boolean("safety_sop_compliant").default(true);
            table.small_integer("hazard_reported_count").default(0);
            table.json("checklist_results");
            table.decimal("compliance_score", 6, 2).default(100.0);
            table.string("evidence_path").length(255).nullable();
            table.string("evidence_original_name").length(255).nullable();
            table.text("findings").nullable();
            table.text("corrective_action").nullable();
            table.string("status").length(20).default("closed");
            table.boolean("is_locked").default(false);
            table.timestamps();
            table.index(["employee_id", "inspection_date", "attribution_scope"]);
        })
        .await?;

    tx.schema()
        .create("safety_violations", |table| {
            table.id();
            table.big_integer("employee_id");
            table.date("violation_date");
            table.string("violation_type").length(30);
            table.string("severity").length(20).default("minor");
            table.decimal("penalty_points", 6, 2).default(10.0);
            table.text("description");
            table.text("corrective_action").nullable();
            table.string("evidence_path").length(255).nullable();
            table.string("evidence_original_name").length(255).nullable();
            table.big_integer("reported_by");
            table.big_integer("verified_by").nullable();
            table.timestamp("verified_at").nullable();
            table.string("status").length(20).default("reported");
            table.text("verification_notes").nullable();
            table.boolean("is_locked").default(false);
            table.timestamps();
            table.index(["employee_id", "violation_date", "status"]);
        })
        .await?;

    tx.schema()
        .create("five_s_audits", |table| {
            table.id();
            table.big_integer("auditor_id");
            table.date("audit_date");
            table.big_integer("work_location_id");
            table.big_integer("department_id");
            table.big_integer("section_id").nullable();
            table.big_integer("employee_id").nullable();
            table.string("attribution_scope").length(20).default("area_only");
            table.decimal("seiri_score", 6, 2);
            table.decimal("seiton_score", 6, 2);
            table.decimal("seiso_score", 6, 2);
            table.decimal("seiketsu_score", 6, 2);
            table.decimal("shitsuke_score", 6, 2);
            table.decimal("total_score", 6, 2);
            table.json("checklist_json");
            table.string("evidence_path").length(255).nullable();
            table.string("evidence_original_name").length(255).nullable();
            table.text("findings_summary").nullable();
            table.text("corrective_action").nullable();
            table.string("status").length(20).default("closed");
            table.boolean("is_locked").default(false);
            table.timestamps();
            table.index(["employee_id", "audit_date", "attribution_scope"]);
        })
        .await?;

    tx.schema()
        .create("audit_findings", |table| {
            table.id();
            table.big_integer("five_s_audit_id");
            table.big_integer("employee_id").nullable();
            table.string("pillar").length(20);
            table.text("finding_description");
            table.text("corrective_action");
            table.date("due_date").nullable();
            table.timestamp("closed_at").nullable();
            table.big_integer("closed_by").nullable();
            table.string("evidence_path").length(255).nullable();
            table.string("evidence_original_name").length(255).nullable();
            table.string("status").length(20).default("open");
            table.timestamps();
            table.index(["employee_id", "status"]);
        })
        .await?;

    if matches!(tx.driver(), Driver::Postgres) {
        let statements = [
            "CREATE OR REPLACE FUNCTION guard_skill_assessments_immutability()
             RETURNS trigger AS $$
             BEGIN
                 IF TG_OP = 'DELETE' THEN
                     RAISE EXCEPTION 'skill_assessments records are immutable and cannot be deleted';
                 END IF;
                 IF TG_OP = 'UPDATE' THEN
                     IF OLD.employee_id IS DISTINCT FROM NEW.employee_id
                        OR OLD.skill_category_id IS DISTINCT FROM NEW.skill_category_id
                        OR OLD.assessor_id IS DISTINCT FROM NEW.assessor_id
                        OR OLD.assessment_date IS DISTINCT FROM NEW.assessment_date
                        OR OLD.previous_level IS DISTINCT FROM NEW.previous_level
                        OR OLD.new_level IS DISTINCT FROM NEW.new_level
                        OR OLD.previous_score IS DISTINCT FROM NEW.previous_score
                        OR OLD.new_score IS DISTINCT FROM NEW.new_score THEN
                         RAISE EXCEPTION 'skill_assessments core history columns are immutable';
                     END IF;
                     IF OLD.verification_status <> 'pending' AND OLD.verification_status IS DISTINCT FROM NEW.verification_status THEN
                         RAISE EXCEPTION 'skill_assessments verification_status cannot be altered after decision';
                     END IF;
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_skill_assessments ON skill_assessments",
            "CREATE TRIGGER trg_guard_skill_assessments
             BEFORE UPDATE OR DELETE ON skill_assessments
             FOR EACH ROW EXECUTE FUNCTION guard_skill_assessments_immutability()",
        ];

        for sql in statements {
            tx.query(sql).statement().await?;
        }
    }

    Ok(())
}
