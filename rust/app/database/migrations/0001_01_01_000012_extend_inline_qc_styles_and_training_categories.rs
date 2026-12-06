use laravel::db::{self, AnyTransaction};

/// Adds:
/// 1. `styles` master table (backfilled from existing Production & QC records)
/// 2. `training_categories` master table (with seeded defaults + custom categories)
/// 3. `employee_id` nullable column on `line_qc_inspections` for per-employee Inline QC
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("styles", |table| {
            table.id();
            table.string("style_code").length(60).unique();
            table.string("style_name").length(160).nullable();
            table.boolean("is_active").default(true);
            table.big_integer("created_by").nullable();
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("training_categories", |table| {
            table.id();
            table.string("code").length(60).unique();
            table.string("name").length(120);
            table.big_integer("created_by").nullable();
            table.timestamps();
        })
        .await?;

    tx.schema()
        .alter("line_qc_inspections", |table| {
            table.big_integer("employee_id").nullable().index();
        })
        .await?;

    // Seed standard training categories
    for (code, name) in [
        ("hrd", "Orientasi & HRD"),
        ("sop", "SOP Operasional"),
        ("hse", "Keselamatan Kerja (K3 / HSE)"),
        ("technical", "Teknis & Mesin Garmen"),
        ("five_s", "Budaya Kerja 5R"),
    ] {
        db::query!(
            tx,
            "INSERT INTO training_categories (code, name, created_at, updated_at)
             VALUES ({code}, {name}, NOW(), NOW())
             ON CONFLICT (code) DO NOTHING"
        )
        .insert()
        .await?;
    }

    Ok(())
}
