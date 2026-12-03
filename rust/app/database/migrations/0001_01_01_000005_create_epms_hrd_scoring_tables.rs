use laravel::db::AnyTransaction;

/// Mirrors live EPMS organization, employee metadata, KPI profile/indicator,
/// disciplinary, and training tables needed by the HRD 7-indicator scoring engine
/// in isolated `cargo test` slots.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("sections", |table| {
            table.id();
            table.big_integer("department_id");
            table.string("code").length(30).unique();
            table.string("name").length(120);
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("positions", |table| {
            table.id();
            table.big_integer("department_id");
            table.big_integer("section_id").nullable();
            table.string("code").length(40).unique();
            table.string("name").length(120);
            table.small_integer("level").default(1);
            table.string("job_family").length(40).default("general");
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("employee_contracts", |table| {
            table.id();
            table.big_integer("employee_id").index();
            table.string("contract_number").length(60).unique();
            table.string("contract_type").length(30);
            table.date("start_date");
            table.date("end_date").nullable();
            table.string("status").length(30).default("active");
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("employee_movements", |table| {
            table.id();
            table.big_integer("employee_id");
            table.string("movement_type").length(40);
            table.date("effective_date");
            table.date("end_date").nullable();
            table.big_integer("to_department_id");
            table.big_integer("to_section_id").nullable();
            table.big_integer("to_position_id");
            table.big_integer("to_work_location_id").default(1);
            table.string("to_employment_status").length(30).default("active");
            table.string("to_employment_type").length(30).default("pkwt");
            table.text("reason").default("Migrasi data");
            table.timestamps();
            table.index(["employee_id", "effective_date", "end_date"]);
        })
        .await?;

    tx.schema()
        .create("employee_documents", |table| {
            table.id();
            table.big_integer("employee_id");
            table.string("document_type").length(40);
            table.string("title").length(150);
            table.string("file_path").default("");
            table.string("original_filename").default("");
            table.string("mime_type").length(100).default("application/pdf");
            table.big_integer("file_size").default(0);
            table.timestamps();
            table.index(["employee_id", "document_type"]);
        })
        .await?;

    tx.schema()
        .create("assessment_profiles", |table| {
            table.id();
            table.string("code").length(50).unique();
            table.string("name").length(150);
            table.big_integer("department_id").nullable();
            table.big_integer("section_id").nullable();
            table.big_integer("position_id").nullable();
            table.string("job_family").length(40);
            table.date("effective_date");
            table.integer("version").default(1);
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("assessment_indicators", |table| {
            table.id();
            table.big_integer("assessment_profile_id");
            table.string("source_module").length(30);
            table.string("code").length(60);
            table.string("name").length(150);
            table.string("data_source").length(150).default("hrd");
            table.decimal("weight_pct", 6, 2);
            table.decimal("min_score", 6, 2).default(0);
            table.decimal("max_score", 6, 2).default(100);
            table.date("effective_date");
            table.integer("version").default(1);
            table.boolean("is_active").default(true);
            table.timestamps();
            table.index(["assessment_profile_id", "source_module", "is_active"]);
        })
        .await?;

    tx.schema()
        .create("disciplinary_records", |table| {
            table.id();
            table.big_integer("employee_id");
            table.string("letter_type").length(30);
            table.string("letter_number").length(80).unique();
            table.date("issued_date");
            table.date("valid_until").nullable();
            table.string("violation_category").length(100);
            table.text("description");
            table.string("document_path").nullable();
            table.string("status").length(30).default("active");
            table.text("revocation_reason").nullable();
            table.big_integer("issued_by").nullable();
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.index(["employee_id", "status", "issued_date"]);
        })
        .await?;

    tx.schema()
        .create("training_records", |table| {
            table.id();
            table.big_integer("employee_id");
            table.string("training_code").length(50);
            table.string("training_name").length(160);
            table.string("category").length(30).default("hrd");
            table.date("scheduled_date");
            table.date("completed_date").nullable();
            table.boolean("is_mandatory").default(true);
            table.string("completion_status").length(30).default("assigned");
            table.decimal("score", 6, 2).nullable();
            table.string("certificate_path").nullable();
            table.text("notes").nullable();
            table.big_integer("recorded_by").nullable();
            table.timestamps();
            table.index(["employee_id", "scheduled_date", "is_mandatory"]);
        })
        .await
}
