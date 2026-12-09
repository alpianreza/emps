use laravel::db::AnyTransaction;

/// Adds:
/// 1. `defect_breakdown_json` on `line_qc_inspections` for per-code Excel QC defect details
///    (e.g., E01..H02 from Daily Defect Finishing & Endline reports).
/// 2. `target_per_slot`, `time_slots`, and `output_source` on `line_production_records` so
///    daily target (`target_per_slot * time_slots`, default 24 slots = 8h / 20min) and
///    authoritative actual output provenance (`qc_finishing` vs `manual`) are auditable.
/// 3. `line_production_targets` table storing imported Weekly Target daily schedules per line
///    so Weekly Target and QC Finishing imports work cleanly regardless of import order.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("line_qc_inspections", |table| {
            table.json("defect_breakdown_json").nullable();
        })
        .await?;

    tx.schema()
        .alter("line_production_records", |table| {
            table.integer("target_per_slot").nullable();
            table.small_integer("time_slots").nullable();
            table.string("output_source").length(30).nullable();
        })
        .await?;

    tx.schema()
        .create("line_production_targets", |table| {
            table.id();
            table.big_integer("department_id");
            table.date("target_date");
            table.integer("target_per_slot");
            table.small_integer("time_slots").default(24);
            table.integer("daily_target_output");
            table.string("style_note").length(120).nullable();
            table.string("source_filename").length(255).nullable();
            table.big_integer("imported_by").nullable();
            table.timestamps();
            table.unique(["department_id", "target_date"]);
            table.index("target_date");
        })
        .await?;

    Ok(())
}
