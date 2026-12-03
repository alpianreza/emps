use laravel::db::AnyTransaction;

/// Mirrors the remaining Organization & Employee columns and `work_locations` table
/// from live PostgreSQL `epms` for isolated `cargo test` slots.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("work_locations", |table| {
            table.id();
            table.string("code").length(30).unique();
            table.string("name").length(120);
            table.text("address").nullable();
            table.string("city").length(80).nullable();
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .alter("departments", |table| {
            table.big_integer("parent_id").nullable();
            table.text("description").nullable();
        })
        .await?;

    tx.schema()
        .alter("sections", |table| {
            table.text("description").nullable();
        })
        .await?;

    tx.schema()
        .alter("positions", |table| {
            table.text("description").nullable();
        })
        .await?;

    tx.schema()
        .alter("employees", |table| {
            table.date("contract_start").nullable();
            table.date("contract_end").nullable();
            table.big_integer("supervisor_id").nullable();
            table.string("photo_path").nullable();
            table.string("phone").length(30).nullable();
            table.text("notes").nullable();
            table.big_integer("created_by").nullable();
            table.big_integer("updated_by").nullable();
        })
        .await?;

    tx.schema()
        .alter("employee_movements", |table| {
            table.big_integer("from_department_id").nullable();
            table.big_integer("from_section_id").nullable();
            table.big_integer("from_position_id").nullable();
            table.big_integer("from_work_location_id").nullable();
            table.string("from_employment_status").length(30).nullable();
            table.string("from_employment_type").length(30).nullable();
            table.big_integer("from_supervisor_id").nullable();
            table.big_integer("to_supervisor_id").nullable();
            table.string("decree_number").length(80).nullable();
            table.big_integer("approved_by").nullable();
            table.big_integer("created_by").nullable();
        })
        .await?;

    tx.schema()
        .alter("employee_contracts", |table| {
            table.string("document_path").nullable();
            table.text("notes").nullable();
            table.big_integer("created_by").nullable();
        })
        .await
}
