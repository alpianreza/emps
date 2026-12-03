use laravel::db::{AnyTransaction, Driver};

/// Mirrors remaining KPI versioning, System Settings, Performance Periods,
/// and Correction/Evidence tables (plus PostgreSQL immutability triggers) for
/// isolated `cargo test` slots.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("assessment_profiles", |table| {
            table.text("description").nullable();
            table.big_integer("created_by").nullable();
            table.big_integer("updated_by").nullable();
        })
        .await?;

    tx.schema()
        .alter("assessment_indicators", |table| {
            table.text("description").nullable();
            table.big_integer("applicable_position_id").nullable();
            table.big_integer("created_by").nullable();
            table.big_integer("updated_by").nullable();
        })
        .await?;

    tx.schema()
        .create("assessment_weights", |table| {
            table.id();
            table.big_integer("assessment_profile_id");
            table.string("source_module").length(30);
            table.decimal("weight_pct", 6, 2);
            table.boolean("is_required").default(true);
            table.integer("version").default(1);
            table.date("effective_date");
            table.boolean("is_active").default(true);
            table.text("change_notes").nullable();
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.unique(["assessment_profile_id", "source_module", "version"]);
            table.index(["assessment_profile_id", "is_active"]);
        })
        .await?;

    tx.schema()
        .create("assessment_formulas", |table| {
            table.id();
            table.big_integer("assessment_indicator_id");
            table.string("formula_type").length(40);
            table.text("formula_expression");
            table.json("parameters_json").nullable();
            table.integer("version").default(1);
            table.date("effective_date");
            table.boolean("is_current").default(true);
            table.text("change_notes");
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.unique(["assessment_indicator_id", "version"]);
            table.index(["assessment_indicator_id", "is_current", "effective_date"]);
        })
        .await?;

    tx.schema()
        .create("system_settings", |table| {
            table.id();
            table.string("group").length(60).default("general");
            table.string("key").length(100).unique();
            table.text("value").nullable();
            table.string("value_type").length(30).default("string");
            table.text("description").nullable();
            table.big_integer("updated_by").nullable();
            table.timestamps();
            table.index("group");
        })
        .await?;

    tx.schema()
        .create("assessment_periods", |table| {
            table.id();
            table.string("code").length(40).unique();
            table.string("name").length(140);
            table.string("period_type").length(20).default("monthly");
            table.date("start_date");
            table.date("end_date");
            table.string("status").length(20).default("open");
            table.timestamp("locked_at").nullable();
            table.big_integer("locked_by").nullable();
            table.text("lock_reason").nullable();
            table.timestamp("reopened_at").nullable();
            table.big_integer("reopened_by").nullable();
            table.text("reopen_reason").nullable();
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.index(["start_date", "end_date"]);
            table.index("status");
        })
        .await?;

    tx.schema()
        .create("assessment_results", |table| {
            table.id();
            table.big_integer("employee_id");
            table.big_integer("assessment_period_id");
            table.big_integer("assessment_profile_id").nullable();
            table.big_integer("department_id_at_period");
            table.big_integer("section_id_at_period").nullable();
            table.big_integer("position_id_at_period");
            table.decimal("hrd_score", 8, 4).nullable();
            table.decimal("production_score", 8, 4).nullable();
            table.decimal("qc_score", 8, 4).nullable();
            table.decimal("ie_score", 8, 4).nullable();
            table.decimal("hse_score", 8, 4).nullable();
            table.decimal("five_s_score", 8, 4).nullable();
            table.decimal("final_score", 8, 4).nullable();
            table
                .string("completeness_status")
                .length(30)
                .default("pending_assessment");
            table.timestamp("calculated_at");
            table.string("calculation_run_id").length(64);
            table.big_integer("calculated_by").nullable();
            table.timestamps();
            table.unique(["employee_id", "assessment_period_id"]);
        })
        .await?;

    tx.schema()
        .create("correction_requests", |table| {
            table.id();
            table.string("request_number").length(40).unique();
            table.big_integer("requested_by");
            table.big_integer("employee_id");
            table.big_integer("assessment_period_id").nullable();
            table.string("target_table").length(60);
            table.big_integer("target_record_id");
            table.json("proposed_changes");
            table.text("reason");
            table.string("status").length(30).default("pending_l1");
            table.timestamp("applied_at").nullable();
            table.string("recalculated_snapshot_hash").length(64).nullable();
            table.text("decision_notes").nullable();
            table.timestamps();
            table.index(["status", "created_at"]);
            table.index(["employee_id", "assessment_period_id"]);
        })
        .await?;

    tx.schema()
        .create("approval_workflows", |table| {
            table.id();
            table.string("approvable_type").length(160);
            table.big_integer("approvable_id");
            table.small_integer("step_order");
            table.string("required_role").length(60);
            table.big_integer("approver_id").nullable();
            table.string("status").length(25).default("waiting");
            table.text("notes").nullable();
            table.timestamp("acted_at").nullable();
            table.timestamps();
            table.unique(["approvable_type", "approvable_id", "step_order"]);
            table.index(["required_role", "status"]);
        })
        .await?;

    tx.schema()
        .create("evidence_attachments", |table| {
            table.id();
            table.string("attachable_type").length(160);
            table.big_integer("attachable_id");
            table.string("file_path").length(500);
            table.string("original_filename").length(255);
            table.string("mime_type").length(120);
            table.big_integer("file_size");
            table.string("sha256_hash").length(64);
            table.big_integer("uploaded_by");
            table.timestamp("created_at").nullable();
            table.index(["attachable_type", "attachable_id"]);
        })
        .await?;

    if matches!(tx.driver(), Driver::Postgres) {
        let statements = [
            "CREATE OR REPLACE FUNCTION epms_guard_assessment_weights()
             RETURNS trigger AS $$
             BEGIN
                 IF TG_OP = 'DELETE' THEN
                     RAISE EXCEPTION 'assessment_weights bersifat immutable (histori bobot tidak boleh dihapus).';
                 END IF;
                 IF TG_OP = 'UPDATE' THEN
                     IF OLD.is_active = TRUE AND NEW.is_active = FALSE
                        AND NEW.assessment_profile_id = OLD.assessment_profile_id
                        AND NEW.source_module = OLD.source_module
                        AND NEW.weight_pct = OLD.weight_pct
                        AND NEW.is_required = OLD.is_required
                        AND NEW.version = OLD.version
                        AND NEW.effective_date = OLD.effective_date
                     THEN
                         RETURN NEW;
                     END IF;
                     RAISE EXCEPTION 'assessment_weights bersifat immutable; buat versi bobot baru agar histori penilaian lama tidak berubah.';
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_assessment_weights ON assessment_weights",
            "CREATE TRIGGER trg_guard_assessment_weights
             BEFORE UPDATE OR DELETE ON assessment_weights
             FOR EACH ROW EXECUTE FUNCTION epms_guard_assessment_weights()",
            "CREATE OR REPLACE FUNCTION epms_guard_assessment_formulas()
             RETURNS trigger AS $$
             BEGIN
                 IF TG_OP = 'DELETE' THEN
                     RAISE EXCEPTION 'assessment_formulas bersifat immutable (version history tidak boleh dihapus).';
                 END IF;
                 IF TG_OP = 'UPDATE' THEN
                     IF OLD.is_current = TRUE AND NEW.is_current = FALSE
                        AND NEW.assessment_indicator_id = OLD.assessment_indicator_id
                        AND NEW.formula_type = OLD.formula_type
                        AND NEW.formula_expression = OLD.formula_expression
                        AND NEW.parameters_json::text IS NOT DISTINCT FROM OLD.parameters_json::text
                        AND NEW.version = OLD.version
                        AND NEW.effective_date = OLD.effective_date
                        AND NEW.change_notes = OLD.change_notes
                     THEN
                         RETURN NEW;
                     END IF;
                     RAISE EXCEPTION 'assessment_formulas bersifat immutable; buat versi formula baru alih-alih mengubah versi lama.';
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_assessment_formulas ON assessment_formulas",
            "CREATE TRIGGER trg_guard_assessment_formulas
             BEFORE UPDATE OR DELETE ON assessment_formulas
             FOR EACH ROW EXECUTE FUNCTION epms_guard_assessment_formulas()",
            "CREATE OR REPLACE FUNCTION epms_guard_audit_logs()
             RETURNS trigger AS $$
             BEGIN
                 RAISE EXCEPTION 'audit_logs bersifat immutable dan tidak dapat diubah atau dihapus.';
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_audit_logs ON audit_logs",
            "CREATE TRIGGER trg_guard_audit_logs
             BEFORE UPDATE OR DELETE ON audit_logs
             FOR EACH ROW EXECUTE FUNCTION epms_guard_audit_logs()",
            "CREATE OR REPLACE FUNCTION epms_guard_evidence_attachments()
             RETURNS trigger AS $$
             BEGIN
                 RAISE EXCEPTION 'evidence_attachments bersifat immutable (SHA-256 bukti audit tidak dapat diubah atau dihapus).';
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_evidence_attachments ON evidence_attachments",
            "CREATE TRIGGER trg_guard_evidence_attachments
             BEFORE UPDATE OR DELETE ON evidence_attachments
             FOR EACH ROW EXECUTE FUNCTION epms_guard_evidence_attachments()",
        ];

        for sql in statements {
            tx.query(sql).statement().await?;
        }
    }

    Ok(())
}
