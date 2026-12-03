use laravel::db::{AnyTransaction, Driver};

/// Mirrors Composite Scoring Snapshots, Multi-Year Historical Performance,
/// and Permanent Employment (PKWTT) Recommendation tables + snapshot immutability trigger
/// for isolated `cargo test` slots.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .alter("assessment_results", |table| {
            table.json("missing_sources").nullable();
            table.json("applied_weights_json").nullable();
        })
        .await?;

    tx.schema()
        .create("assessment_snapshots", |table| {
            table.id();
            table.big_integer("assessment_result_id");
            table.big_integer("employee_id");
            table.big_integer("assessment_period_id");
            table.string("calculation_run_id").length(64);
            table.integer("version_number").default(1);
            table.json("formula_versions_json");
            table.json("source_metrics_json");
            table.json("indicator_breakdown_json");
            table.json("weights_snapshot_json");
            table.decimal("final_score_snapshot", 8, 4).nullable();
            table.string("completeness_status").length(30);
            table.string("snapshot_hash").length(64);
            table.big_integer("created_by").nullable();
            table.timestamp("created_at").nullable();
            table.unique(["assessment_result_id", "version_number"]);
            table.index(["employee_id", "assessment_period_id"]);
            table.index("snapshot_hash");
        })
        .await?;

    tx.schema()
        .create("employee_performance_history", |table| {
            table.id();
            table.big_integer("employee_id");
            table.small_integer("year_index");
            table.small_integer("assessment_year");
            table.date("period_start");
            table.date("period_end");
            table.small_integer("periods_count").default(1);
            table.decimal("average_score", 8, 4);
            table.decimal("applied_weight_pct", 6, 2);
            table.decimal("weighted_contribution", 8, 4);
            table.decimal("cumulative_score", 8, 4);
            table.string("trend_direction").length(25).default("insufficient_data");
            table.json("positions_held_json");
            table.json("source_breakdown_json");
            table.timestamp("synced_at");
            table.timestamps();
            table.unique(["employee_id", "assessment_year"]);
            table.index(["employee_id", "year_index"]);
            table.index("trend_direction");
        })
        .await?;

    tx.schema()
        .create("kartap_recommendations", |table| {
            table.id();
            table.big_integer("employee_id");
            table.big_integer("assessment_period_id");
            table.decimal("latest_period_score", 8, 4).nullable();
            table.decimal("cumulative_score", 8, 4).nullable();
            table.small_integer("years_evaluated").default(0);
            table.integer("tenure_months").default(0);
            table.string("score_category").length(40).default("pending_data");
            table.boolean("is_data_complete").default(false);
            table.boolean("eligibility_passed").default(false);
            table.json("eligibility_checks_json");
            table
                .string("system_recommendation")
                .length(40)
                .default("blocked_incomplete_data");
            table.string("management_decision").length(40).default("pending");
            table.big_integer("decided_by").nullable();
            table.timestamp("decided_at").nullable();
            table.text("decision_notes").nullable();
            table.string("decree_number").length(80).nullable();
            table.big_integer("generated_by").nullable();
            table.timestamp("generated_at").nullable();
            table.timestamps();
            table.unique(["employee_id", "assessment_period_id"]);
            table.index(["assessment_period_id", "system_recommendation"]);
            table.index(["assessment_period_id", "management_decision"]);
        })
        .await?;

    if matches!(tx.driver(), Driver::Postgres) {
        let statements = [
            "CREATE OR REPLACE FUNCTION guard_assessment_snapshots_immutability()
             RETURNS trigger AS $$
             BEGIN
                 RAISE EXCEPTION 'assessment_snapshots records are strictly immutable and cannot be updated or deleted';
             END;
             $$ LANGUAGE plpgsql",
            "DROP TRIGGER IF EXISTS trg_guard_assessment_snapshots ON assessment_snapshots",
            "CREATE TRIGGER trg_guard_assessment_snapshots
             BEFORE UPDATE OR DELETE ON assessment_snapshots
             FOR EACH ROW EXECUTE FUNCTION guard_assessment_snapshots_immutability()",
        ];
        for sql in statements {
            tx.query(sql).statement().await?;
        }
    }

    Ok(())
}
