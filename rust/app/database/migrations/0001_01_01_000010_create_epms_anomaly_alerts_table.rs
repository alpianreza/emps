use laravel::db::AnyTransaction;

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("employee_documents", |table| {
            table.string("document_number").length(80).nullable();
            table.date("issued_date").nullable();
            table.date("expiry_date").nullable();
            table.big_integer("uploaded_by").nullable();
            table.text("notes").nullable();
        })
        .await?;

    tx.schema()
        .create("anomaly_alerts", |table| {
            table.id();
            table.big_integer("assessment_period_id");
            table.big_integer("employee_id");
            table.string("anomaly_type").length(50);
            table.string("severity").length(20).default("medium");
            table.string("fingerprint_key").length(120).unique();
            table.string("summary").length(255);
            table.json("details_json");
            table.string("status").length(25).default("open");
            table.big_integer("resolved_by").nullable();
            table.timestamp("resolved_at").nullable();
            table.text("resolution_notes").nullable();
            table.timestamps();
            table.index(["assessment_period_id", "status"]);
            table.index(["severity", "status"]);
        })
        .await
}
