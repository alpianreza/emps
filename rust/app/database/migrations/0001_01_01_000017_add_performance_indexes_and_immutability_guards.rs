use laravel::db::{AnyTransaction, Driver};

/// Adds missing B-tree performance indexes across hot foreign-key & date-range columns,
/// drops the redundant `holidays_holiday_date_index`, restores the `trg_guard_employee_movements`
/// immutability trigger, tightens weight/formula update triggers, and adds `BEFORE TRUNCATE`
/// guards on immutable governance/audit/snapshot tables.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    if matches!(tx.driver(), Driver::Postgres) {
        let statements = [
            // Performance indexes on hot foreign keys & reporting/scoring filter predicates
            "CREATE INDEX IF NOT EXISTS idx_employees_dept_status_active
             ON employees (department_id, employment_status) WHERE deleted_at IS NULL",
            "CREATE INDEX IF NOT EXISTS idx_employees_position_id ON employees (position_id)",
            "CREATE INDEX IF NOT EXISTS idx_employees_section_id ON employees (section_id)",
            "CREATE INDEX IF NOT EXISTS idx_employees_work_location_id ON employees (work_location_id)",
            "CREATE INDEX IF NOT EXISTS idx_employees_employee_code ON employees (employee_code)",
            "CREATE INDEX IF NOT EXISTS idx_assessment_results_period_status
             ON assessment_results (assessment_period_id, completeness_status)",
            "CREATE INDEX IF NOT EXISTS idx_assessment_snapshots_period_emp
             ON assessment_snapshots (assessment_period_id, employee_id)",
            "CREATE INDEX IF NOT EXISTS idx_assessment_weights_profile_eff_ver
             ON assessment_weights (assessment_profile_id, effective_date DESC, version DESC)",
            "CREATE INDEX IF NOT EXISTS idx_assessment_formulas_ind_eff_ver
             ON assessment_formulas (assessment_indicator_id, effective_date DESC, version DESC)",
            "CREATE INDEX IF NOT EXISTS idx_defect_records_qc_inspection_id ON defect_records (qc_inspection_id)",
            "CREATE INDEX IF NOT EXISTS idx_defect_records_employee_id ON defect_records (employee_id)",
            "CREATE INDEX IF NOT EXISTS idx_attendance_records_date ON attendance_records (attendance_date)",
            "CREATE INDEX IF NOT EXISTS idx_line_production_records_date ON line_production_records (record_date)",
            "CREATE INDEX IF NOT EXISTS idx_line_qc_inspections_date ON line_qc_inspections (inspection_date)",
            "CREATE INDEX IF NOT EXISTS idx_audit_logs_created_at_desc ON audit_logs (created_at DESC)",
            "CREATE INDEX IF NOT EXISTS idx_positions_department_id ON positions (department_id)",
            "CREATE INDEX IF NOT EXISTS idx_sections_department_id ON sections (department_id)",
            "CREATE INDEX IF NOT EXISTS idx_employee_movements_emp_eff_desc
             ON employee_movements (employee_id, effective_date DESC, id DESC)",
            // Drop redundant non-unique index on holidays.holiday_date (already UNIQUE)
            "DROP INDEX IF EXISTS holidays_holiday_date_index",
            // Restore immutability guard on employee_movements (only allow closing end_date NULL -> date)
            "CREATE OR REPLACE FUNCTION epms_guard_employee_movements()
             RETURNS trigger AS $$
             BEGIN
                 IF TG_OP = 'DELETE' THEN
                     RAISE EXCEPTION 'employee_movements bersifat immutable (histori mutasi karyawan tidak boleh dihapus).';
                 END IF;
                 IF TG_OP = 'UPDATE' THEN
                     IF OLD.end_date IS NULL AND NEW.end_date IS NOT NULL
                        AND NEW.employee_id = OLD.employee_id
                        AND NEW.movement_type = OLD.movement_type
                        AND NEW.effective_date = OLD.effective_date
                        AND NEW.to_department_id = OLD.to_department_id
                        AND NEW.to_section_id IS NOT DISTINCT FROM OLD.to_section_id
                        AND NEW.to_position_id = OLD.to_position_id
                        AND NEW.to_work_location_id = OLD.to_work_location_id
                        AND NEW.to_employment_status = OLD.to_employment_status
                        AND NEW.to_employment_type = OLD.to_employment_type
                        AND NEW.reason IS NOT DISTINCT FROM OLD.reason
                        AND NEW.decree_number IS NOT DISTINCT FROM OLD.decree_number
                     THEN
                         RETURN NEW;
                     END IF;
                     RAISE EXCEPTION 'employee_movements bersifat immutable; hanya penutupan end_date (NULL -> tanggal) yang diizinkan.';
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_employee_movements ON employee_movements",
            "CREATE TRIGGER trg_guard_employee_movements
             BEFORE UPDATE OR DELETE ON employee_movements
             FOR EACH ROW EXECUTE FUNCTION epms_guard_employee_movements()",
            // Tighten assessment_weights & assessment_formulas immutability guards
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
                        AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                        AND NEW.created_at IS NOT DISTINCT FROM OLD.created_at
                     THEN
                         RETURN NEW;
                     END IF;
                     RAISE EXCEPTION 'assessment_weights bersifat immutable; buat versi bobot baru agar histori penilaian lama tidak berubah.';
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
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
                        AND NEW.change_notes IS NOT DISTINCT FROM OLD.change_notes
                        AND NEW.created_by IS NOT DISTINCT FROM OLD.created_by
                        AND NEW.created_at IS NOT DISTINCT FROM OLD.created_at
                     THEN
                         RETURN NEW;
                     END IF;
                     RAISE EXCEPTION 'assessment_formulas bersifat immutable; buat versi formula baru alih-alih mengubah versi lama.';
                 END IF;
                 RETURN NEW;
             END;
             $$ LANGUAGE plpgsql",
            // Prevent TRUNCATE bypass on all immutable audit/snapshot/governance tables
            "CREATE OR REPLACE FUNCTION epms_block_immutable_truncate()
             RETURNS trigger AS $$
             BEGIN
                 RAISE EXCEPTION 'Operasi TRUNCATE diblokir pada tabel immutable %.', TG_TABLE_NAME;
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_block_truncate_audit_logs ON audit_logs",
            "CREATE TRIGGER trg_block_truncate_audit_logs
             BEFORE TRUNCATE ON audit_logs
             FOR EACH STATEMENT EXECUTE FUNCTION epms_block_immutable_truncate()",
            "DROP TRIGGER IF EXISTS trg_block_truncate_assessment_snapshots ON assessment_snapshots",
            "CREATE TRIGGER trg_block_truncate_assessment_snapshots
             BEFORE TRUNCATE ON assessment_snapshots
             FOR EACH STATEMENT EXECUTE FUNCTION epms_block_immutable_truncate()",
            "DROP TRIGGER IF EXISTS trg_block_truncate_employee_movements ON employee_movements",
            "CREATE TRIGGER trg_block_truncate_employee_movements
             BEFORE TRUNCATE ON employee_movements
             FOR EACH STATEMENT EXECUTE FUNCTION epms_block_immutable_truncate()",
            "DROP TRIGGER IF EXISTS trg_block_truncate_assessment_weights ON assessment_weights",
            "CREATE TRIGGER trg_block_truncate_assessment_weights
             BEFORE TRUNCATE ON assessment_weights
             FOR EACH STATEMENT EXECUTE FUNCTION epms_block_immutable_truncate()",
            "DROP TRIGGER IF EXISTS trg_block_truncate_assessment_formulas ON assessment_formulas",
            "CREATE TRIGGER trg_block_truncate_assessment_formulas
             BEFORE TRUNCATE ON assessment_formulas
             FOR EACH STATEMENT EXECUTE FUNCTION epms_block_immutable_truncate()",
            "DROP TRIGGER IF EXISTS trg_block_truncate_evidence_attachments ON evidence_attachments",
            "CREATE TRIGGER trg_block_truncate_evidence_attachments
             BEFORE TRUNCATE ON evidence_attachments
             FOR EACH STATEMENT EXECUTE FUNCTION epms_block_immutable_truncate()",
        ];

        for sql in statements {
            tx.query(sql).statement().await?;
        }
    }

    Ok(())
}
