use laravel::db::{AnyTransaction, Driver};

/// Creates `qc_operator_monthly_records` for monthly QC Operator (100% quality)
/// defect consolidation across Endline + Finishing + Ukur, strictly keyed by `employee_id`.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    if matches!(tx.driver(), Driver::Postgres) {
        let statements = [
            "CREATE TABLE IF NOT EXISTS qc_operator_monthly_records (
                id BIGSERIAL PRIMARY KEY,
                employee_id BIGINT NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
                review_month VARCHAR(7) NOT NULL,
                endline_defect INTEGER NOT NULL DEFAULT 0,
                finishing_defect INTEGER NOT NULL DEFAULT 0,
                ukur_defect INTEGER NOT NULL DEFAULT 0,
                total_defect INTEGER NOT NULL DEFAULT 0,
                weekly_breakdown_json JSONB NULL,
                source_label VARCHAR(120) NULL,
                notes TEXT NULL,
                recorded_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                created_at TIMESTAMP NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_qc_operator_monthly_emp_month UNIQUE (employee_id, review_month)
            )",
            "CREATE INDEX IF NOT EXISTS idx_qc_operator_monthly_month_emp
             ON qc_operator_monthly_records (review_month, employee_id)",
        ];
        for sql in statements {
            tx.query(sql).statement().await?;
        }
    }

    Ok(())
}
