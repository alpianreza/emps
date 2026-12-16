use laravel::db::AnyTransaction;

/// Stores national/company holidays. Weekends (Saturday/Sunday) are always off by default
/// for regular departments; this table adds explicit national holiday dates on top.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("holidays", |table| {
            table.id();
            table.date("holiday_date").unique();
            table.string("name").length(160);
            table.text("notes").nullable();
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.index("holiday_date");
        })
        .await?;

    Ok(())
}
