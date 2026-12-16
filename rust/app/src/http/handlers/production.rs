use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::UploadedFile;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde::Serialize;

use crate::governance;
use crate::http::handlers::op_common::{
    OpFilterQuery, available_years_for, evaluate_employee_board_scoped, fetch_line_supervisors_map, fetch_org_options,
    fetch_prod_lines, parse_ymd, render_line_profile, resolve_period,
};
use crate::models::User;
use crate::operations::production::{
    self, LineProductionSummary, ProductionOperationPayload, ProductionOrderPayload, RecordDowntimePayload,
    RecordLineProductionPayload, RecordProductionOutputPayload, RecordWorkingHourPayload,
};

#[laravel::query]
pub struct LineManpowerQuery {
    #[validate(required, min_value(1))]
    department_id: i64,
    #[validate(required)]
    date: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreLineOutputInput {
    #[validate(required, min_value(1))]
    department_id: i64,
    section_id: Option<i64>,
    production_order_id: Option<i64>,
    style_code: Option<String>,
    #[validate(required)]
    record_date: String,
    #[validate(required, min_value(1))]
    target_output: i32,
    #[validate(required, min_value(0))]
    actual_output: i32,
    #[validate(required, min_value(1))]
    standard_manpower: i16,
    #[validate(required, min_value(1))]
    actual_manpower: i16,
    #[serde(default)]
    manual_manpower_override: bool,
    #[serde(default = "default_480")]
    standard_working_minutes: i16,
    #[serde(default = "default_480")]
    actual_working_minutes: i16,
    #[serde(default)]
    rework_qty: i32,
    notes: Option<String>,
}

fn default_480() -> i16 {
    480
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreProductionOutputInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required, min_value(1))]
    production_order_id: i64,
    #[validate(required, min_value(1))]
    operation_id: i64,
    #[validate(required)]
    record_date: String,
    #[validate(required, min_value(0))]
    actual_output: i32,
    #[serde(default)]
    rework_qty: i32,
    smv_applied: Option<String>,
    effective_working_minutes: Option<i16>,
    adjusted_target_qty: Option<String>,
    #[serde(default = "default_true")]
    sop_compliance_flag: bool,
    #[serde(default = "default_true")]
    order_completed_on_time: bool,
    notes: Option<String>,
}

fn default_true() -> bool {
    true
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreOrderInput {
    id: Option<i64>,
    #[validate(required, max_length(60))]
    order_number: String,
    #[validate(required, max_length(120))]
    buyer_name: String,
    #[validate(required, max_length(60))]
    style_code: String,
    #[validate(required, max_length(160))]
    style_name: String,
    #[validate(required, min_value(1))]
    order_qty: i32,
    completed_qty: Option<i32>,
    difficulty_factor: Option<String>,
    #[validate(required)]
    start_date: String,
    #[validate(required)]
    due_date: String,
    completed_date: Option<String>,
    status: Option<String>,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreOperationInput {
    id: Option<i64>,
    #[validate(required, min_value(1))]
    department_id: i64,
    section_id: Option<i64>,
    #[validate(required, max_length(50))]
    operation_code: String,
    #[validate(required, max_length(160))]
    operation_name: String,
    machine_type: Option<String>,
    #[validate(required)]
    standard_smv: String,
    #[validate(required)]
    difficulty_level: String,
    difficulty_multiplier: Option<String>,
    #[serde(default = "default_true")]
    is_active: bool,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreDowntimeInput {
    employee_id: Option<i64>,
    section_id: Option<i64>,
    production_order_id: Option<i64>,
    #[validate(required)]
    record_date: String,
    #[validate(required, min_value(1), max_value(1440))]
    downtime_minutes: i16,
    #[validate(required)]
    category: String,
    attributable_to_operator: Option<bool>,
    #[validate(required, min_length(3), max_length(500))]
    reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreWorkingHourInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    work_date: String,
    #[serde(default = "default_480")]
    scheduled_minutes: i16,
    #[serde(default = "default_480")]
    effective_working_minutes: i16,
    #[serde(default)]
    overtime_minutes: i16,
    #[serde(default)]
    idle_non_operator_minutes: i16,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ImportWeeklyTargetInput {
    #[validate(required, extensions("xlsx", "xls"), max_kilobytes(20480))]
    target_file: UploadedFile,
    filter_month: Option<String>,
    progress_key: Option<String>,
}

#[derive(Serialize)]
struct LineSummaryRow {
    department_id: i64,
    department_code: String,
    department_name: String,
    active_employees_count: i64,
    supervisor_name: Option<String>,
    summary: LineProductionSummary,
}

#[derive(Serialize)]
struct LineOutputLogRow {
    id: i64,
    department_id: i64,
    record_date: String,
    department_name: String,
    style_code: Option<String>,
    target_output: i32,
    actual_output: i32,
    target_per_slot: Option<i32>,
    time_slots: Option<i16>,
    output_source: Option<String>,
    standard_manpower: i16,
    actual_manpower: i16,
    standard_working_minutes: i16,
    actual_working_minutes: i16,
    rework_qty: i32,
    notes: Option<String>,
}

#[derive(Serialize)]
struct OutputLogRow {
    id: i64,
    record_date: String,
    employee_code: String,
    employee_name: String,
    order_number: String,
    operation_code: String,
    actual_output: i32,
    rework_qty: i32,
    smv_applied: String,
    earned_standard_minutes: String,
}

#[derive(Serialize)]
struct OrderRow {
    id: i64,
    order_number: String,
    buyer_name: String,
    style_code: String,
    style_name: String,
    order_qty: i32,
    completed_qty: i32,
    difficulty_factor: String,
    start_date: String,
    due_date: String,
    status: String,
}

#[derive(Serialize)]
struct OperationRow {
    id: i64,
    department_id: i64,
    department_name: String,
    operation_code: String,
    operation_name: String,
    machine_type: Option<String>,
    standard_smv: String,
    difficulty_level: String,
    difficulty_multiplier: String,
    is_active: bool,
}

#[derive(Serialize)]
struct DowntimeRow {
    id: i64,
    record_date: String,
    employee_name: Option<String>,
    section_name: Option<String>,
    downtime_minutes: i16,
    category: String,
    attributable_to_operator: bool,
    reason: String,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OpFilterQuery>,
) -> laravel::Result<Page> {
    user.require_permission("production.view").await?;
    let can_manage = user.can("production.manage").await?;
    let smv_enabled = governance::is_smv_enabled().await?;

    let period = resolve_period(query.scope.as_deref(), query.month.as_deref(), query.year);
    let ym = period.month;
    let start = period.start;
    let end = period.end;
    let month_label = period.label;
    let period_scope = period.scope;
    let selected_year = period.year;
    let available_years = available_years_for(selected_year);
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let active_tab = match (query.tab.as_deref(), smv_enabled) {
        (Some("lines"), false) => "lines",
        (Some("scores"), _) => "scores",
        (Some("outputs"), _) => "outputs",
        (Some("orders"), _) => "orders",
        (Some("downtime"), _) => "downtime",
        _ => {
            if smv_enabled {
                "scores"
            } else {
                "lines"
            }
        }
    };
    let search = query.search.unwrap_or_default().trim().to_string();

    let (departments, sections, _) = fetch_org_options().await?;
    let prod_lines = fetch_prod_lines().await?;

    let mut line_summaries = Vec::new();
    if !smv_enabled {
        let supervisors = fetch_line_supervisors_map().await?;
        let mut included_ids = std::collections::HashSet::new();
        for line in &prod_lines {
            included_ids.insert(line.id);
            let sum = production::evaluate_line_summary(line.id, start, end).await?;
            line_summaries.push(LineSummaryRow {
                department_id: line.id,
                department_code: line.code.clone(),
                department_name: line.name.clone(),
                active_employees_count: line.active_employees_count,
                supervisor_name: supervisors.get(&line.id).cloned(),
                summary: sum,
            });
        }
        // Include any non-standard or historical department that already has records in this period so history is never hidden.
        let extra_dept_rows = db::query!(
            "SELECT DISTINCT l.department_id, d.code, d.name
             FROM line_production_records l
             INNER JOIN departments d ON d.id = l.department_id
             WHERE l.record_date >= CAST({start_str} AS date)
               AND l.record_date <= CAST({end_str} AS date)"
        )
        .select()
        .await?;
        for er in extra_dept_rows {
            let did: i64 = er.try_get("department_id")?;
            if included_ids.insert(did) {
                let dcode: String = er.try_get("code")?;
                let dname: String = er.try_get("name")?;
                let sum = production::evaluate_line_summary(did, start, end).await?;
                line_summaries.push(LineSummaryRow {
                    department_id: did,
                    department_code: dcode,
                    department_name: dname,
                    active_employees_count: 0,
                    supervisor_name: supervisors.get(&did).cloned(),
                    summary: sum,
                });
            }
        }
        line_summaries.sort_by(|a, b| {
            (
                !a.summary.has_data,
                !a.department_code.starts_with("SEW-"),
                &a.department_code,
            )
                .cmp(&(
                    !b.summary.has_data,
                    !b.department_code.starts_with("SEW-"),
                    &b.department_code,
                ))
        });
    }

    let l_rows = db::query!(
        "SELECT l.id, l.department_id, TO_CHAR(l.record_date, 'YYYY-MM-DD') AS d, d.name AS dept_name,
                l.style_code, l.target_output, l.actual_output,
                l.target_per_slot, l.time_slots, l.output_source,
                l.standard_manpower, l.actual_manpower,
                l.standard_working_minutes, l.actual_working_minutes,
                l.rework_qty, l.notes
         FROM line_production_records l
         INNER JOIN departments d ON d.id = l.department_id
         WHERE l.record_date >= CAST({start_str} AS date)
           AND l.record_date <= CAST({end_str} AS date)
         ORDER BY l.record_date DESC, l.id DESC
         LIMIT 1500"
    )
    .select()
    .await?;
    let mut line_logs = Vec::with_capacity(l_rows.len());
    for r in l_rows {
        line_logs.push(LineOutputLogRow {
            id: r.try_get("id")?,
            department_id: r.try_get("department_id")?,
            record_date: r.try_get("d")?,
            department_name: r.try_get("dept_name")?,
            style_code: r.try_get("style_code")?,
            target_output: r.try_get("target_output")?,
            actual_output: r.try_get("actual_output")?,
            target_per_slot: r.try_get("target_per_slot")?,
            time_slots: r.try_get("time_slots")?,
            output_source: r.try_get("output_source")?,
            standard_manpower: r.try_get("standard_manpower")?,
            actual_manpower: r.try_get("actual_manpower")?,
            standard_working_minutes: r.try_get("standard_working_minutes")?,
            actual_working_minutes: r.try_get("actual_working_minutes")?,
            rework_qty: r.try_get("rework_qty")?,
            notes: r.try_get("notes")?,
        });
    }

    let mut prod_dept_id_set: std::collections::HashSet<i64> = prod_lines.iter().map(|l| l.id).collect();
    for ls in &line_summaries {
        prod_dept_id_set.insert(ls.department_id);
    }
    let prod_dept_ids: Vec<i64> = prod_dept_id_set.iter().copied().collect();
    let scoped_departments: Vec<_> = departments
        .into_iter()
        .filter(|d| prod_dept_id_set.contains(&d.id))
        .collect();

    let board = evaluate_employee_board_scoped(
        start,
        end,
        &search,
        query.department_id,
        query.section_id,
        if prod_dept_ids.is_empty() {
            None
        } else {
            Some(&prod_dept_ids)
        },
        query.page,
        query.detail,
        production::evaluate,
    )
    .await?;

    let o_rows = db::query!(
        "SELECT pr.id, TO_CHAR(pr.record_date, 'YYYY-MM-DD') AS d,
                e.employee_code, e.full_name, o.order_number, op.operation_code,
                pr.actual_output, pr.rework_qty,
                CAST(pr.smv_applied AS text) AS smv_a,
                CAST(pr.earned_standard_minutes AS text) AS earned_m
         FROM production_records pr
         INNER JOIN employees e ON e.id = pr.employee_id
         INNER JOIN production_orders o ON o.id = pr.production_order_id
         INNER JOIN production_operations op ON op.id = pr.operation_id
         WHERE pr.record_date >= CAST({start_str} AS date)
           AND pr.record_date <= CAST({end_str} AS date)
         ORDER BY pr.record_date DESC, pr.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut outputs = Vec::with_capacity(o_rows.len());
    for r in o_rows {
        outputs.push(OutputLogRow {
            id: r.try_get("id")?,
            record_date: r.try_get("d")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            order_number: r.try_get("order_number")?,
            operation_code: r.try_get("operation_code")?,
            actual_output: r.try_get("actual_output")?,
            rework_qty: r.try_get("rework_qty")?,
            smv_applied: r.try_get("smv_a")?,
            earned_standard_minutes: r.try_get("earned_m")?,
        });
    }

    let ord_rows = db::query!(
        "SELECT id, order_number, buyer_name, style_code, style_name, order_qty, completed_qty,
                CAST(difficulty_factor AS text) AS df,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(due_date, 'YYYY-MM-DD') AS d_date,
                status
         FROM production_orders
         ORDER BY id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut orders = Vec::with_capacity(ord_rows.len());
    for r in ord_rows {
        orders.push(OrderRow {
            id: r.try_get("id")?,
            order_number: r.try_get("order_number")?,
            buyer_name: r.try_get("buyer_name")?,
            style_code: r.try_get("style_code")?,
            style_name: r.try_get("style_name")?,
            order_qty: r.try_get("order_qty")?,
            completed_qty: r.try_get("completed_qty")?,
            difficulty_factor: r.try_get("df")?,
            start_date: r.try_get("s_date")?,
            due_date: r.try_get("d_date")?,
            status: r.try_get("status")?,
        });
    }

    let op_rows = db::query!(
        "SELECT o.id, o.department_id, d.name AS dept_name, o.operation_code, o.operation_name,
                o.machine_type, CAST(o.standard_smv AS text) AS smv, o.difficulty_level,
                CAST(o.difficulty_multiplier AS text) AS mult, o.is_active
         FROM production_operations o
         INNER JOIN departments d ON d.id = o.department_id
         ORDER BY o.operation_code ASC
         LIMIT 60"
    )
    .select()
    .await?;
    let mut operations = Vec::with_capacity(op_rows.len());
    for r in op_rows {
        operations.push(OperationRow {
            id: r.try_get("id")?,
            department_id: r.try_get("department_id")?,
            department_name: r.try_get("dept_name")?,
            operation_code: r.try_get("operation_code")?,
            operation_name: r.try_get("operation_name")?,
            machine_type: r.try_get("machine_type")?,
            standard_smv: r.try_get("smv")?,
            difficulty_level: r.try_get("difficulty_level")?,
            difficulty_multiplier: r.try_get("mult")?,
            is_active: r.try_get("is_active")?,
        });
    }

    let dwn_rows = db::query!(
        "SELECT dr.id, TO_CHAR(dr.record_date, 'YYYY-MM-DD') AS d,
                e.full_name AS emp_name, s.name AS sec_name,
                dr.downtime_minutes, dr.category, dr.attributable_to_operator, dr.reason
         FROM downtime_records dr
         LEFT JOIN employees e ON e.id = dr.employee_id
         LEFT JOIN sections s ON s.id = dr.section_id
         WHERE dr.record_date >= CAST({start_str} AS date)
           AND dr.record_date <= CAST({end_str} AS date)
         ORDER BY dr.record_date DESC, dr.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut downtimes = Vec::with_capacity(dwn_rows.len());
    for r in dwn_rows {
        downtimes.push(DowntimeRow {
            id: r.try_get("id")?,
            record_date: r.try_get("d")?,
            employee_name: r.try_get("emp_name")?,
            section_name: r.try_get("sec_name")?,
            downtime_minutes: r.try_get("downtime_minutes")?,
            category: r.try_get("category")?,
            attributable_to_operator: r.try_get("attributable_to_operator")?,
            reason: r.try_get("reason")?,
        });
    }

    Ok(inertia::render(
        "Operations/Production",
        props! {
            canManage => can_manage,
            smvEnabled => smv_enabled,
            month => ym,
            monthLabel => month_label,
            periodScope => period_scope,
            year => selected_year,
            availableYears => available_years,
            activeTab => active_tab,
            filters => props! {
                search => search,
                departmentId => query.department_id,
                sectionId => query.section_id,
            },
            board => board,
            lineSummaries => line_summaries,
            lineLogs => line_logs,
            outputs => outputs,
            orders => orders,
            operations => operations,
            downtimes => downtimes,
            departments => scoped_departments,
            prodLines => prod_lines,
            sections => sections,
            styles => crate::operations::list_saved_styles().await?,
        },
    ))
}

pub async fn show_line(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OpFilterQuery>,
) -> laravel::Result<Page> {
    render_line_profile("production", id, &user, query).await
}

pub async fn line_manpower(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<LineManpowerQuery>,
) -> laravel::Result<Json<production::LineManpowerSnapshot>> {
    user.require_permission("production.view").await?;
    let d = parse_ymd(&query.date, "record_date")?;
    let snap = production::resolve_line_manpower(query.department_id, d).await?;
    Ok(Json(snap))
}

pub async fn store_line_output(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreLineOutputInput = request.validate().await?;
    let d = parse_ymd(&form.record_date, "record_date")?;

    // Sync actual manpower automatically with HRD daily attendance (`present` + `late`)
    // unless SPV explicitly sets manual override (e.g. borrowed cross-line operator).
    let snap = production::resolve_line_manpower(form.department_id, d).await?;
    let resolved_actual_mp = if snap.has_attendance_data && snap.attended_manpower > 0 && !form.manual_manpower_override
    {
        snap.attended_manpower.min(i64::from(i16::MAX)) as i16
    } else {
        form.actual_manpower
    };

    production::record_line_production(
        RecordLineProductionPayload {
            department_id: form.department_id,
            section_id: form.section_id,
            production_order_id: form.production_order_id,
            style_code: form.style_code,
            record_date: d,
            target_output: form.target_output,
            actual_output: form.actual_output,
            standard_manpower: form.standard_manpower,
            actual_manpower: resolved_actual_mp,
            standard_working_minutes: form.standard_working_minutes,
            actual_working_minutes: form.actual_working_minutes,
            rework_qty: form.rework_qty,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Output produksi harian line (Non-SMV) berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn update_line_output(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreLineOutputInput = request.validate().await?;
    let d = parse_ymd(&form.record_date, "record_date")?;

    let snap = production::resolve_line_manpower(form.department_id, d).await?;
    let resolved_actual_mp = if snap.has_attendance_data && snap.attended_manpower > 0 && !form.manual_manpower_override
    {
        snap.attended_manpower.min(i64::from(i16::MAX)) as i16
    } else {
        form.actual_manpower
    };

    production::update_line_production(
        id,
        RecordLineProductionPayload {
            department_id: form.department_id,
            section_id: form.section_id,
            production_order_id: form.production_order_id,
            style_code: form.style_code,
            record_date: d,
            target_output: form.target_output,
            actual_output: form.actual_output,
            standard_manpower: form.standard_manpower,
            actual_manpower: resolved_actual_mp,
            standard_working_minutes: form.standard_working_minutes,
            actual_working_minutes: form.actual_working_minutes,
            rework_qty: form.rework_qty,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Output & style harian line berhasil diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn store_output(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreProductionOutputInput = request.validate().await?;
    let d = parse_ymd(&form.record_date, "record_date")?;
    production::record_production_output(
        RecordProductionOutputPayload {
            employee_id: form.employee_id,
            production_order_id: form.production_order_id,
            operation_id: form.operation_id,
            record_date: d,
            actual_output: form.actual_output,
            rework_qty: form.rework_qty,
            smv_applied: form.smv_applied,
            effective_working_minutes: form.effective_working_minutes,
            adjusted_target_qty: form.adjusted_target_qty,
            sop_compliance_flag: form.sop_compliance_flag,
            order_completed_on_time: form.order_completed_on_time,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Output produksi individu SMV berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn store_order(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreOrderInput = request.validate().await?;
    let start_date = parse_ymd(&form.start_date, "start_date")?;
    let due_date = parse_ymd(&form.due_date, "due_date")?;
    let completed_date = match form.completed_date.as_deref().filter(|s| !s.trim().is_empty()) {
        Some(s) => Some(parse_ymd(s, "date")?),
        None => None,
    };
    production::save_order(
        ProductionOrderPayload {
            id: form.id,
            order_number: form.order_number,
            buyer_name: form.buyer_name,
            style_code: form.style_code,
            style_name: form.style_name,
            order_qty: form.order_qty,
            completed_qty: form.completed_qty,
            difficulty_factor: form.difficulty_factor,
            start_date,
            due_date,
            completed_date,
            status: form.status,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Production Order berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn store_operation(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreOperationInput = request.validate().await?;
    production::save_operation(
        ProductionOperationPayload {
            id: form.id,
            department_id: form.department_id,
            section_id: form.section_id,
            operation_code: form.operation_code,
            operation_name: form.operation_name,
            machine_type: form.machine_type,
            standard_smv: form.standard_smv,
            difficulty_level: form.difficulty_level,
            difficulty_multiplier: form.difficulty_multiplier,
            is_active: form.is_active,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Standar operasi & SMV produksi berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn store_downtime(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreDowntimeInput = request.validate().await?;
    let d = parse_ymd(&form.record_date, "record_date")?;
    production::record_downtime(
        RecordDowntimePayload {
            employee_id: form.employee_id,
            section_id: form.section_id,
            production_order_id: form.production_order_id,
            record_date: d,
            downtime_minutes: form.downtime_minutes,
            category: form.category,
            attributable_to_operator: form.attributable_to_operator,
            reason: form.reason,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash(
        "toast",
        "Catatan downtime produksi disimpan (laporan operasional, 0% penalti skor).",
    )?;
    Ok(Redirect::back())
}

pub async fn store_working_hour(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: StoreWorkingHourInput = request.validate().await?;
    let d = parse_ymd(&form.work_date, "work_date")?;
    production::record_working_hour(
        RecordWorkingHourPayload {
            employee_id: form.employee_id,
            work_date: d,
            scheduled_minutes: form.scheduled_minutes,
            effective_working_minutes: form.effective_working_minutes,
            overtime_minutes: form.overtime_minutes,
            idle_non_operator_minutes: form.idle_non_operator_minutes,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Jam kerja efektif produksi berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn import_weekly_target(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let form: ImportWeeklyTargetInput = request.validate().await?;
    let bytes = form.target_file.bytes().await?;
    let orig_name = form.target_file.client_name().to_string();

    let report = crate::operations::excel_importers::import_weekly_target_bytes_with_progress(
        &bytes,
        &orig_name,
        form.filter_month.as_deref(),
        user.id,
        Some(&request),
        form.progress_key.as_deref(),
    )
    .await?;

    let mut toast = format!(
        "Impor Weekly Target selesai: {} target harian ({} line) tersimpan",
        report.targets_saved,
        report.lines_imported.len()
    );
    let synced = report.production_records_updated + report.production_records_created_from_finishing;
    if synced > 0 {
        toast.push_str(&format!(", {synced} baris output produksi tersinkronisasi"));
    }
    if report.skipped_locked_dates > 0 {
        toast.push_str(&format!(", {} tanggal terkunci dilewati", report.skipped_locked_dates));
    }
    toast.push('.');

    inertia::flash("toast", toast)?;
    inertia::flash("weeklyTargetImportReport", &report)?;
    Ok(Redirect::back())
}

pub async fn delete_line_output(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let row = db::query!(
        "SELECT department_id, production_order_id, TO_CHAR(record_date, 'YYYY-MM-DD') AS d,
                style_code, target_output, actual_output
         FROM line_production_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "record_date").await?;
    }
    let order_id_opt: Option<i64> = row.try_get("production_order_id")?;
    let actual_out: i32 = row.try_get("actual_output")?;
    let old_v = serde_json::json!({
        "department_id": row.try_get::<i64>("department_id")?,
        "production_order_id": order_id_opt,
        "record_date": d_str,
        "style_code": row.try_get::<Option<String>>("style_code")?,
        "target_output": row.try_get::<i32>("target_output")?,
        "actual_output": actual_out,
    });
    db::transaction(async move |tx| {
        db::query!(tx, "DELETE FROM line_production_records WHERE id = {id}")
            .delete()
            .await?;
        if let Some(oid) = order_id_opt
            && actual_out > 0
        {
            db::query!(
                tx,
                "UPDATE production_orders
                 SET completed_qty = GREATEST(0, completed_qty - {actual_out}), updated_at = NOW()
                 WHERE id = {oid}"
            )
            .update()
            .await?;
        }
        Ok(())
    })
    .await?;
    crate::audit::record(
        Some(user.id),
        "line_production_deleted",
        r"App\Modules\Production\Models\LineProductionRecord",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data output harian line"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data output harian line berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_output(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let row = db::query!(
        "SELECT employee_id, production_order_id, TO_CHAR(record_date, 'YYYY-MM-DD') AS d, actual_output
         FROM production_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "record_date").await?;
    }
    let order_id: i64 = row.try_get("production_order_id")?;
    let actual_out: i32 = row.try_get("actual_output")?;
    let old_v = serde_json::json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "production_order_id": order_id,
        "record_date": d_str,
        "actual_output": actual_out,
    });
    db::transaction(async move |tx| {
        db::query!(tx, "DELETE FROM production_records WHERE id = {id}")
            .delete()
            .await?;
        db::query!(
            tx,
            "UPDATE production_orders
             SET completed_qty = GREATEST(0, completed_qty - {actual_out}), updated_at = NOW()
             WHERE id = {order_id}"
        )
        .update()
        .await?;
        Ok(())
    })
    .await?;
    crate::audit::record(
        Some(user.id),
        "production_output_deleted",
        r"App\Modules\Production\Models\ProductionRecord",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data output produksi individu"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Catatan output produksi individu berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_downtime(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("production.manage").await?;
    let row = db::query!(
        "SELECT TO_CHAR(record_date, 'YYYY-MM-DD') AS d, downtime_minutes, category, reason
         FROM downtime_records WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "record_date").await?;
    }
    let old_v = serde_json::json!({
        "record_date": d_str,
        "downtime_minutes": row.try_get::<i16>("downtime_minutes")?,
        "category": row.try_get::<String>("category")?,
        "reason": row.try_get::<String>("reason")?,
    });
    db::query!("DELETE FROM downtime_records WHERE id = {id}")
        .delete()
        .await?;
    crate::audit::record(
        Some(user.id),
        "production_downtime_deleted",
        r"App\Modules\Production\Models\DowntimeRecord",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan catatan downtime produksi"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Catatan downtime produksi berhasil dihapus.")?;
    Ok(Redirect::back())
}
