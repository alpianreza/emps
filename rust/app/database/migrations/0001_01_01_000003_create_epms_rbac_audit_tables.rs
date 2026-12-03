use laravel::db::AnyTransaction;

/// Mirrors the live EPMS PostgreSQL tables for Spatie RBAC, Audit Logs, and Employees
/// so isolated `cargo test` slots match the exact production `epms` schema.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("roles", |table| {
            table.id();
            table.string("name");
            table.string("guard_name").default("web");
            table.timestamps();
            table.unique(["name", "guard_name"]);
        })
        .await?;

    tx.schema()
        .create("permissions", |table| {
            table.id();
            table.string("name");
            table.string("guard_name").default("web");
            table.timestamps();
            table.unique(["name", "guard_name"]);
        })
        .await?;

    tx.schema()
        .create("model_has_roles", |table| {
            table.big_integer("role_id");
            table.string("model_type");
            table.big_integer("model_id");
            table.index(["model_id", "model_type"]);
        })
        .await?;

    tx.schema()
        .create("model_has_permissions", |table| {
            table.big_integer("permission_id");
            table.string("model_type");
            table.big_integer("model_id");
            table.index(["model_id", "model_type"]);
        })
        .await?;

    tx.schema()
        .create("role_has_permissions", |table| {
            table.big_integer("permission_id");
            table.big_integer("role_id");
            table.index(["role_id", "permission_id"]);
        })
        .await?;

    tx.schema()
        .create("audit_logs", |table| {
            table.id();
            table.big_integer("user_id").nullable().index();
            table.string("auditable_type");
            table.big_integer("auditable_id").nullable();
            table.string("action").index();
            table.json("old_values").nullable();
            table.json("new_values").nullable();
            table.text("reason").nullable();
            table.string("approval_reference").nullable();
            table.string("ip_address").length(45).nullable();
            table.string("user_agent").length(500).nullable();
            table.timestamp("created_at").nullable();
        })
        .await?;

    tx.schema()
        .create("employees", |table| {
            table.id();
            table.string("employee_code").unique();
            table.string("nik");
            table.string("full_name");
            table.string("gender").length(10).default("L");
            table.date("join_date");
            table.big_integer("department_id").default(1);
            table.big_integer("section_id").nullable();
            table.big_integer("position_id").default(1);
            table.string("employment_type").length(20).default("pkwt");
            table.big_integer("work_location_id").default(1);
            table.string("employment_status").length(30).default("active");
            table.string("email").nullable();
            table.timestamps();
            table.timestamp("deleted_at").nullable();
        })
        .await
}
