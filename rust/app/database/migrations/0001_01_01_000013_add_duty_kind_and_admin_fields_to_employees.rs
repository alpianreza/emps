use laravel::db::AnyTransaction;

/// Adds `duty_kind` (overtime payroll scheme: `contract` vs `all_in`) plus Masterlist
/// administrative verification metadata (`kk_number`, `education_level`) on `employees`,
/// keeping `employment_type` (`PKWT` / `PKWTT` / `Probation` / `Daily`) distinct.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("employees", |table| {
            table.string("duty_kind").length(30).default("contract");
            table.string("kk_number").length(32).nullable();
            table.string("education_level").length(40).nullable();
        })
        .await
}
