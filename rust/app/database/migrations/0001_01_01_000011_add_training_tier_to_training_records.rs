use laravel::db::{self, AnyTransaction};

pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("training_records", |table| {
            table.string("training_tier").length(30).default("mandatory");
        })
        .await?;

    // Backfill existing training records cleanly into the 3 tiers:
    // 1. Records with post-test score or certificate -> certification (high value)
    // 2. Non-mandatory records without score/certificate -> routine (low value)
    // 3. Remaining mandatory records -> mandatory (medium value: drills & mandatory SOP/K3)
    db::query!(
        tx,
        "UPDATE training_records
         SET training_tier = 'certification'
         WHERE training_tier = 'mandatory'
           AND (score IS NOT NULL OR certificate_path IS NOT NULL)"
    )
    .update()
    .await?;

    db::query!(
        tx,
        "UPDATE training_records
         SET training_tier = 'routine'
         WHERE training_tier = 'mandatory'
           AND is_mandatory = false
           AND score IS NULL
           AND certificate_path IS NULL"
    )
    .update()
    .await?;

    Ok(())
}
