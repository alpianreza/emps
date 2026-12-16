use laravel::db::{AnyTransaction, Driver};

/// Creates `office_performance_reviews` table for structured monthly supervisor reviews
/// of non-production / office / support employees (SLA Timeliness 35%, Work Quality 35%,
/// Initiative & Teamwork 30%).
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    if matches!(tx.driver(), Driver::Postgres) {
        let statements = [
            "CREATE TABLE IF NOT EXISTS office_performance_reviews (
                id BIGSERIAL PRIMARY KEY,
                employee_id BIGINT NOT NULL REFERENCES employees(id) ON DELETE CASCADE,
                review_month VARCHAR(7) NOT NULL,
                review_date DATE NOT NULL,
                task_timeliness_score NUMERIC(5,2) NOT NULL,
                work_quality_score NUMERIC(5,2) NOT NULL,
                initiative_teamwork_score NUMERIC(5,2) NOT NULL,
                total_score NUMERIC(6,2) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'verified',
                notes TEXT NULL,
                reviewer_id BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
                created_at TIMESTAMP NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_office_reviews_emp_month UNIQUE (employee_id, review_month)
            )",
            "CREATE INDEX IF NOT EXISTS idx_office_reviews_month_emp
             ON office_performance_reviews (review_month, employee_id)",
            "CREATE INDEX IF NOT EXISTS idx_office_reviews_date
             ON office_performance_reviews (review_date)",
        ];
        for sql in statements {
            tx.query(sql).statement().await?;
        }
    }

    Ok(())
}
