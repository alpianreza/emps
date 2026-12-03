use laravel::db::AnyTransaction;

/// Mirrors live EPMS `departments`, `attendance_schedules`, `attendance_records`,
/// and `leave_records` tables for isolated `cargo test` slots.
pub async fn migrate(tx: &mut AnyTransaction<'_>) -> laravel::Result<()> {
    tx.schema()
        .create("departments", |table| {
            table.id();
            table.string("code").unique();
            table.string("name");
            table.boolean("is_active").default(true);
            table.timestamps();
        })
        .await?;

    tx.schema()
        .create("attendance_schedules", |table| {
            table.id();
            table.big_integer("employee_id");
            table.date("work_date");
            table.string("shift_code").length(30).default("SHIFT-1");
            table.time("scheduled_start").default("07:30:00");
            table.time("scheduled_end").default("16:30:00");
            table.small_integer("scheduled_minutes").default(480);
            table.small_integer("break_minutes").default(60);
            table.boolean("is_working_day").default(true);
            table.string("source").length(40).default("shift_generator");
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.unique(["employee_id", "work_date"]);
            table.index(["work_date", "is_working_day"]);
        })
        .await?;

    tx.schema()
        .create("attendance_records", |table| {
            table.id();
            table.big_integer("employee_id");
            table.date("attendance_date");
            table.time("clock_in").nullable();
            table.time("clock_out").nullable();
            table.small_integer("late_minutes").default(0);
            table.small_integer("early_leave_minutes").default(0);
            table.small_integer("actual_work_minutes").default(0);
            table.string("status").length(30);
            table.string("fingerprint_device_id").length(60).nullable();
            table.string("source").length(40).default("fingerprint_import");
            table.json("raw_payload").nullable();
            table.boolean("is_locked").default(false);
            table.text("notes").nullable();
            table.big_integer("recorded_by").nullable();
            table.timestamps();
            table.unique(["employee_id", "attendance_date"]);
            table.index(["attendance_date", "status"]);
            table.index(["employee_id", "status"]);
        })
        .await?;

    tx.schema()
        .create("leave_records", |table| {
            table.id();
            table.big_integer("employee_id");
            table.string("leave_type").length(30);
            table.date("start_date");
            table.date("end_date");
            table.small_integer("total_days");
            table.string("approval_status").length(30).default("pending");
            table.boolean("is_excused").default(true);
            table.string("document_path").nullable();
            table.text("reason");
            table.big_integer("approved_by").nullable();
            table.timestamp("approved_at").nullable();
            table.text("approval_notes").nullable();
            table.big_integer("created_by").nullable();
            table.timestamps();
            table.index(["employee_id", "start_date", "end_date"]);
            table.index("approval_status");
        })
        .await
}
