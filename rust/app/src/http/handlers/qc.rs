use chrono::Duration;
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::UploadedFile;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;

use crate::governance;
use crate::http::handlers::op_common::{
    OpFilterQuery, available_years_for, evaluate_employee_board_scoped, fetch_line_supervisors_map, fetch_org_options,
    fetch_prod_lines, parse_ymd, render_line_profile, resolve_period,
};
use crate::models::User;
use crate::operations::qc::{self, DefectLineInput, LineQcSummary, RecordLineQcPayload, RecordQcInspectionPayload};
use crate::operations::qc_operator::{self, SaveQcOperatorRecordPayload};

#[laravel::query]
pub struct QcInlineContextQuery {
    #[validate(required, min_value(1))]
    department_id: i64,
    #[validate(required)]
    date: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreLineQcInput {
    #[validate(required, min_value(1))]
    department_id: i64,
    employee_id: Option<i64>,
    section_id: Option<i64>,
    production_order_id: Option<i64>,
    style_code: Option<String>,
    #[validate(required)]
    inspection_date: String,
    #[validate(required)]
    stage: String,
    #[validate(required, min_value(1))]
    inspection_qty: i32,
    #[serde(default)]
    defect_qty: i32,
    #[serde(default)]
    rework_qty: i32,
    defect_category_id: Option<i64>,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreQcInspectionInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    production_order_id: Option<i64>,
    new_style_code: Option<String>,
    new_style_name: Option<String>,
    new_style_buyer: Option<String>,
    #[validate(required, min_value(1))]
    operation_id: i64,
    #[validate(required)]
    inspection_date: String,
    #[validate(required, min_value(1))]
    inspection_qty: i32,
    passed_first_pass_qty: Option<i32>,
    direct_defect_qty: Option<i32>,
    defect_category_id: Option<i64>,
    root_cause_id: Option<i64>,
    defect_qty: Option<i32>,
    rework_qty: Option<i32>,
    investigation_status: Option<String>,
    #[serde(default)]
    is_repeated_defect: bool,
    #[serde(default = "default_true")]
    quality_compliance_flag: bool,
    notes: Option<String>,
}

fn default_true() -> bool {
    true
}

#[laravel::input]
#[validate(authenticated)]
pub struct InvestigateDefectInput {
    #[validate(required, min_value(1))]
    root_cause_id: i64,
    #[validate(required)]
    investigation_status: String,
    #[validate(required, min_length(5), max_length(500))]
    investigation_notes: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ImportQcDefectInput {
    #[validate(required, extensions("xlsx", "xls"), max_kilobytes(25600))]
    qc_file: UploadedFile,
    stage_override: Option<String>,
    filter_month: Option<String>,
    progress_key: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreQcOperatorRecordInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    review_month: String,
    #[serde(default)]
    endline_defect: i32,
    #[serde(default)]
    finishing_defect: i32,
    #[serde(default)]
    ukur_defect: i32,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ImportQcOperatorDhuInput {
    #[validate(required, extensions("xlsx", "xls"), max_kilobytes(25600))]
    dhu_file: UploadedFile,
    filter_month: Option<String>,
    year: Option<i32>,
}

#[derive(Serialize)]
struct LineQcSummaryRow {
    department_id: i64,
    department_code: String,
    department_name: String,
    active_employees_count: i64,
    supervisor_name: Option<String>,
    summary: LineQcSummary,
}

#[derive(Serialize)]
struct LineQcLogRow {
    id: i64,
    department_id: i64,
    employee_id: Option<i64>,
    employee_code: Option<String>,
    employee_name: Option<String>,
    inspection_date: String,
    department_name: String,
    stage: String,
    style_code: Option<String>,
    inspection_qty: i32,
    defect_qty: i32,
    rework_qty: i32,
    defect_category_id: Option<i64>,
    defect_category_name: Option<String>,
    defect_breakdown_json: Option<serde_json::Value>,
    notes: Option<String>,
}

#[derive(Serialize)]
struct QcInspectionLogRow {
    id: i64,
    inspection_date: String,
    employee_code: String,
    employee_name: String,
    order_number: String,
    operation_code: String,
    inspection_qty: i32,
    passed_first_pass_qty: i32,
    defect_qty: i32,
}

#[derive(Serialize)]
struct DefectRow {
    id: i64,
    inspection_date: String,
    employee_code: String,
    employee_name: String,
    category_name: String,
    root_cause_name: String,
    cause_group: String,
    defect_qty: i32,
    investigation_status: String,
    investigation_notes: Option<String>,
}

#[derive(Serialize)]
struct DefectCategoryOption {
    id: i64,
    code: String,
    name: String,
    severity: String,
}

#[derive(Serialize)]
struct RootCauseOption {
    id: i64,
    code: String,
    name: String,
    cause_group: String,
    affects_operator_score: bool,
}

#[derive(Serialize)]
struct SimpleOrderOption {
    id: i64,
    order_number: String,
    style_code: String,
    style_name: String,
}

#[derive(Serialize)]
struct SimpleOpOption {
    id: i64,
    operation_code: String,
    operation_name: String,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OpFilterQuery>,
) -> laravel::Result<Page> {
    user.require_permission("qc.view").await?;
    let can_manage = user.can("qc.manage").await?;
    let can_investigate = user.can("qc.investigate").await?;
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
        (Some("operators"), _) => "operators",
        (Some("scores"), _) => "scores",
        (Some("inspections"), _) => "inspections",
        (Some("defects"), true) => "defects",
        (Some("reference"), _) => "reference",
        _ => {
            if smv_enabled {
                "scores"
            } else {
                "lines"
            }
        }
    };
    let search = query.search.unwrap_or_default().trim().to_string();
    let operator_filter = query.status.clone().filter(|s| {
        matches!(
            s.as_str(),
            "A" | "B" | "C" | "D" | "check_att" | "low_sample" | "new_hire" | "recorded" | "unrecorded"
        )
    });
    let inv_filter = query.status.filter(|s| {
        matches!(
            s.as_str(),
            "verified" | "under_investigation" | "reattributed" | "dismissed"
        )
    });

    let operator_board = qc_operator::build_monthly_board(&ym, &search, operator_filter.as_deref()).await?;

    let (departments, sections, _) = fetch_org_options().await?;
    let prod_lines = fetch_prod_lines().await?;

    let mut line_summaries = Vec::new();
    if !smv_enabled {
        let supervisors = fetch_line_supervisors_map().await?;
        let mut included_ids = std::collections::HashSet::new();
        for line in &prod_lines {
            included_ids.insert(line.id);
            let sum = qc::evaluate_line_summary(line.id, start, end).await?;
            line_summaries.push(LineQcSummaryRow {
                department_id: line.id,
                department_code: line.code.clone(),
                department_name: line.name.clone(),
                active_employees_count: line.active_employees_count,
                supervisor_name: supervisors.get(&line.id).cloned(),
                summary: sum,
            });
        }
        // Include any non-standard or historical department that already has QC inspections in this period so history is never hidden.
        let extra_dept_rows = db::query!(
            "SELECT DISTINCT l.department_id, d.code, d.name
             FROM line_qc_inspections l
             INNER JOIN departments d ON d.id = l.department_id
             WHERE l.inspection_date >= CAST({start_str} AS date)
               AND l.inspection_date <= CAST({end_str} AS date)"
        )
        .select()
        .await?;
        for er in extra_dept_rows {
            let did: i64 = er.try_get("department_id")?;
            if included_ids.insert(did) {
                let dcode: String = er.try_get("code")?;
                let dname: String = er.try_get("name")?;
                let sum = qc::evaluate_line_summary(did, start, end).await?;
                line_summaries.push(LineQcSummaryRow {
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

    let lqc_rows = db::query!(
        "SELECT l.id, l.department_id, l.employee_id, e.employee_code, e.full_name AS emp_name,
                TO_CHAR(l.inspection_date, 'YYYY-MM-DD') AS d,
                d.name AS dept_name, l.stage, l.style_code, l.inspection_qty,
                l.defect_qty, l.rework_qty, l.defect_category_id, dc.name AS def_name,
                l.defect_breakdown_json, l.notes
         FROM line_qc_inspections l
         INNER JOIN departments d ON d.id = l.department_id
         LEFT JOIN employees e ON e.id = l.employee_id
         LEFT JOIN defect_categories dc ON dc.id = l.defect_category_id
         WHERE l.inspection_date >= CAST({start_str} AS date)
           AND l.inspection_date <= CAST({end_str} AS date)
         ORDER BY l.inspection_date DESC, l.id DESC
         LIMIT 1500"
    )
    .select()
    .await?;
    let mut line_logs = Vec::with_capacity(lqc_rows.len());
    for r in lqc_rows {
        line_logs.push(LineQcLogRow {
            id: r.try_get("id")?,
            department_id: r.try_get("department_id")?,
            employee_id: r.try_get("employee_id")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("emp_name")?,
            inspection_date: r.try_get("d")?,
            department_name: r.try_get("dept_name")?,
            stage: r.try_get("stage")?,
            style_code: r.try_get("style_code")?,
            inspection_qty: r.try_get("inspection_qty")?,
            defect_qty: r.try_get("defect_qty")?,
            rework_qty: r.try_get("rework_qty")?,
            defect_category_id: r.try_get("defect_category_id")?,
            defect_category_name: r.try_get("def_name")?,
            defect_breakdown_json: r.try_get("defect_breakdown_json")?,
            notes: r.try_get("notes")?,
        });
    }

    let mut qc_dept_id_set: std::collections::HashSet<i64> = prod_lines.iter().map(|l| l.id).collect();
    for ls in &line_summaries {
        qc_dept_id_set.insert(ls.department_id);
    }
    let qc_dept_ids: Vec<i64> = qc_dept_id_set.iter().copied().collect();
    let scoped_departments: Vec<_> = departments
        .into_iter()
        .filter(|d| qc_dept_id_set.contains(&d.id))
        .collect();

    let board = evaluate_employee_board_scoped(
        start,
        end,
        &search,
        query.department_id,
        query.section_id,
        if qc_dept_ids.is_empty() {
            None
        } else {
            Some(&qc_dept_ids)
        },
        query.page,
        query.detail,
        qc::evaluate,
    )
    .await?;

    let i_rows = db::query!(
        "SELECT q.id, TO_CHAR(q.inspection_date, 'YYYY-MM-DD') AS d,
                e.employee_code, e.full_name, o.order_number, op.operation_code,
                q.inspection_qty, q.passed_first_pass_qty, q.defect_qty
         FROM qc_inspections q
         INNER JOIN employees e ON e.id = q.employee_id
         INNER JOIN production_orders o ON o.id = q.production_order_id
         INNER JOIN production_operations op ON op.id = q.operation_id
         WHERE q.inspection_date >= CAST({start_str} AS date)
           AND q.inspection_date <= CAST({end_str} AS date)
         ORDER BY q.inspection_date DESC, q.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut inspections = Vec::with_capacity(i_rows.len());
    for r in i_rows {
        inspections.push(QcInspectionLogRow {
            id: r.try_get("id")?,
            inspection_date: r.try_get("d")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            order_number: r.try_get("order_number")?,
            operation_code: r.try_get("operation_code")?,
            inspection_qty: r.try_get("inspection_qty")?,
            passed_first_pass_qty: r.try_get("passed_first_pass_qty")?,
            defect_qty: r.try_get("defect_qty")?,
        });
    }

    let inv_f = inv_filter.clone();
    let d_rows = db::query!(
        "SELECT d.id, TO_CHAR(i.inspection_date, 'YYYY-MM-DD') AS idate,
                e.employee_code, e.full_name, dc.name AS cat_name,
                rc.name AS rca_name, rc.cause_group, d.defect_qty,
                d.investigation_status, d.investigation_notes
         FROM defect_records d
         INNER JOIN qc_inspections i ON i.id = d.qc_inspection_id
         INNER JOIN employees e ON e.id = d.employee_id
         INNER JOIN defect_categories dc ON dc.id = d.defect_category_id
         INNER JOIN defect_root_causes rc ON rc.id = d.root_cause_id
         WHERE CAST({inv_f} AS text) IS NULL OR d.investigation_status = CAST({inv_f} AS text)
         ORDER BY d.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut defects = Vec::with_capacity(d_rows.len());
    for r in d_rows {
        defects.push(DefectRow {
            id: r.try_get("id")?,
            inspection_date: r.try_get("idate")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            category_name: r.try_get("cat_name")?,
            root_cause_name: r.try_get("rca_name")?,
            cause_group: r.try_get("cause_group")?,
            defect_qty: r.try_get("defect_qty")?,
            investigation_status: r.try_get("investigation_status")?,
            investigation_notes: r.try_get("investigation_notes")?,
        });
    }

    let cat_rows =
        db::query!("SELECT id, code, name, severity FROM defect_categories WHERE is_active = true ORDER BY code ASC")
            .select()
            .await?;
    let mut defect_categories = Vec::with_capacity(cat_rows.len());
    for r in cat_rows {
        defect_categories.push(DefectCategoryOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            severity: r.try_get("severity")?,
        });
    }

    let rc_rows = db::query!(
        "SELECT id, code, name, cause_group, affects_operator_score
         FROM defect_root_causes WHERE is_active = true ORDER BY id ASC"
    )
    .select()
    .await?;
    let mut root_causes = Vec::with_capacity(rc_rows.len());
    for r in rc_rows {
        root_causes.push(RootCauseOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            cause_group: r.try_get("cause_group")?,
            affects_operator_score: r.try_get("affects_operator_score")?,
        });
    }

    let ord_rows =
        db::query!("SELECT id, order_number, style_code, style_name FROM production_orders ORDER BY id DESC LIMIT 40")
            .select()
            .await?;
    let mut orders = Vec::with_capacity(ord_rows.len());
    for r in ord_rows {
        orders.push(SimpleOrderOption {
            id: r.try_get("id")?,
            order_number: r.try_get("order_number")?,
            style_code: r.try_get("style_code")?,
            style_name: r.try_get("style_name")?,
        });
    }

    let op_rows = db::query!(
        "SELECT id, operation_code, operation_name FROM production_operations WHERE is_active = true ORDER BY operation_code ASC"
    )
    .select()
    .await?;
    let mut operations = Vec::with_capacity(op_rows.len());
    for r in op_rows {
        operations.push(SimpleOpOption {
            id: r.try_get("id")?,
            operation_code: r.try_get("operation_code")?,
            operation_name: r.try_get("operation_name")?,
        });
    }

    Ok(inertia::render(
        "Operations/Qc",
        props! {
            canManage => can_manage,
            canInvestigate => can_investigate,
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
                status => inv_filter,
                operatorStatus => operator_filter,
            },
            board => board,
            operatorBoard => operator_board,
            lineSummaries => line_summaries,
            lineLogs => line_logs,
            inspections => inspections,
            defects => defects,
            defectCategories => defect_categories,
            rootCauses => root_causes,
            orders => orders,
            operations => operations,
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
    render_line_profile("qc", id, &user, query).await
}

pub async fn inline_context(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<QcInlineContextQuery>,
) -> laravel::Result<Json<qc::QcInlineContext>> {
    user.require_permission("qc.view").await?;
    let d = parse_ymd(&query.date, "inspection_date")?;
    let ctx = qc::resolve_qc_inline_context(query.department_id, d).await?;
    Ok(Json(ctx))
}

pub async fn store_line_inspection(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: StoreLineQcInput = request.validate().await?;
    let d = parse_ymd(&form.inspection_date, "inspection_date")?;
    let emp_id = form.employee_id.filter(|&id| id > 0);
    if form.stage == "inline" && emp_id.is_none() {
        invalid!(employee_id => "Pilih karyawan line untuk inspeksi QC Inline per orang.");
    }
    qc::record_line_qc_inspection_with_employee(
        RecordLineQcPayload {
            department_id: form.department_id,
            section_id: form.section_id,
            production_order_id: form.production_order_id,
            style_code: form.style_code,
            inspection_date: d,
            stage: form.stage,
            inspection_qty: form.inspection_qty,
            defect_qty: form.defect_qty,
            rework_qty: form.rework_qty,
            defect_category_id: form.defect_category_id,
            notes: form.notes,
        },
        emp_id,
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Inspeksi QC harian line berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn update_line_inspection(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: StoreLineQcInput = request.validate().await?;
    let d = parse_ymd(&form.inspection_date, "inspection_date")?;
    let emp_id = form.employee_id.filter(|&eid| eid > 0);
    qc::update_line_qc_inspection_with_employee(
        id,
        RecordLineQcPayload {
            department_id: form.department_id,
            section_id: form.section_id,
            production_order_id: form.production_order_id,
            style_code: form.style_code,
            inspection_date: d,
            stage: form.stage,
            inspection_qty: form.inspection_qty,
            defect_qty: form.defect_qty,
            rework_qty: form.rework_qty,
            defect_category_id: form.defect_category_id,
            notes: form.notes,
        },
        emp_id,
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Inspeksi & style QC harian line berhasil diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn store_inspection(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: StoreQcInspectionInput = request.validate().await?;
    let d = parse_ymd(&form.inspection_date, "inspection_date")?;
    governance::assert_date_not_locked(d, "inspection_date").await?;

    if form.rework_qty.unwrap_or(0) > 0 && form.defect_category_id.is_none() {
        invalid!(defect_category_id => "Pilih kategori defect terlebih dahulu saat mencatat kuantitas rework.");
    }

    // Resolve existing production order or inline-create one from new_style_code (matching Blade)
    let order_id = if let Some(oid) = form.production_order_id.filter(|&id| id > 0) {
        oid
    } else if let Some(raw_code) = form.new_style_code.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
        let clean_code = raw_code.to_ascii_uppercase();
        if let Some(existing_id) =
            db::query!("SELECT id FROM production_orders WHERE UPPER(style_code) = {clean_code} LIMIT 1")
                .scalar::<i64>()
                .await?
        {
            existing_id
        } else {
            let clean_name = form
                .new_style_name
                .as_deref()
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .map(ToString::to_string)
                .unwrap_or_else(|| format!("Style {clean_code}"));
            let clean_buyer = form
                .new_style_buyer
                .as_deref()
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .unwrap_or("PT YoungHyun Star")
                .to_string();
            let slug: String = clean_code
                .chars()
                .filter(|c| c.is_ascii_alphanumeric() || *c == '-')
                .collect();
            let base_no = format!("ORD-{slug}");
            let mut order_no: String = base_no.chars().take(50).collect();
            let dup: i64 = db::query!("SELECT COUNT(*) FROM production_orders WHERE order_number = {order_no}")
                .scalar()
                .await?
                .unwrap_or(0);
            if dup > 0 {
                let prefix: String = base_no.chars().take(42).collect();
                order_no = format!("{prefix}-{}", chrono::Local::now().format("%H%M%S"));
            }
            let start_s = d.format("%Y-%m-%d").to_string();
            let due_s = (d + Duration::days(30)).format("%Y-%m-%d").to_string();
            let actor_id = user.id;
            db::query!(
                "INSERT INTO production_orders
                    (order_number, buyer_name, style_code, style_name, order_qty, completed_qty,
                     difficulty_factor, start_date, due_date, status, created_by, created_at, updated_at)
                 VALUES
                    ({order_no}, {clean_buyer}, {clean_code}, {clean_name}, 1000, 0,
                     1.0000, CAST({start_s} AS date), CAST({due_s} AS date), 'in_progress', {actor_id}, NOW(), NOW())
                 RETURNING id"
            )
            .scalar::<i64>()
            .await?
            .expect("created order id")
        }
    } else {
        invalid!(production_order_id => "Pilih Production Order / Style atau masukkan Kode Style baru.");
    };

    let mut defects = Vec::new();
    if let Some(dqty) = form.defect_qty
        && dqty > 0
        && form.defect_category_id.is_some()
    {
        defects.push(DefectLineInput {
            defect_category_id: form.defect_category_id,
            root_cause_id: form.root_cause_id,
            defect_qty: dqty,
            rework_qty: form.rework_qty.unwrap_or(0),
            is_repeated_defect: form.is_repeated_defect,
            investigation_status: form.investigation_status,
            investigation_notes: None,
        });
    }

    qc::record_inspection(
        RecordQcInspectionPayload {
            employee_id: form.employee_id,
            production_order_id: order_id,
            operation_id: form.operation_id,
            inspection_date: d,
            inspection_qty: form.inspection_qty,
            passed_first_pass_qty: form.passed_first_pass_qty,
            direct_defect_qty: form.direct_defect_qty.or(form.defect_qty),
            self_detected_qty: Some(0),
            quality_compliance_flag: form.quality_compliance_flag,
            notes: form.notes,
            defects,
        },
        user.id,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Hasil inspeksi QC individu berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn investigate_defect(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.investigate").await?;
    let form: InvestigateDefectInput = request.validate().await?;
    qc::investigate_defect(
        id,
        form.root_cause_id,
        &form.investigation_status,
        &form.investigation_notes,
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Hasil investigasi RCA defect berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn import_daily_defect(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: ImportQcDefectInput = request.validate().await?;
    let bytes = form.qc_file.bytes().await?;
    let orig_name = form.qc_file.client_name().to_string();

    let stage_ov = form
        .stage_override
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty() && !s.eq_ignore_ascii_case("auto"));

    let report = crate::operations::excel_importers::import_qc_defect_bytes_with_progress(
        &bytes,
        &orig_name,
        stage_ov,
        form.filter_month.as_deref(),
        user.id,
        Some(&request),
        form.progress_key.as_deref(),
    )
    .await?;

    let stage_label = if report.stage == "finishing" {
        "QC Finishing"
    } else {
        "QC Endline"
    };
    let mut toast = format!(
        "Impor {stage_label} selesai: {} inspeksi ({} sheet harian, {} line) tersimpan",
        report.inspections_saved,
        report.daily_sheets_imported,
        report.lines_imported.len()
    );
    if report.production_synced > 0 {
        toast.push_str(&format!(
            ", {} output produksi tersinkronisasi",
            report.production_synced
        ));
    }
    if report.skipped_locked_dates > 0 {
        toast.push_str(&format!(", {} tanggal terkunci dilewati", report.skipped_locked_dates));
    }
    toast.push('.');

    inertia::flash("toast", toast)?;
    inertia::flash("qcDefectImportReport", &report)?;
    Ok(Redirect::back())
}

pub async fn delete_line_inspection(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let row = db::query!(
        "SELECT department_id, employee_id, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS d,
                stage, style_code, inspection_qty, defect_qty, rework_qty
         FROM line_qc_inspections WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "inspection_date").await?;
    }
    let old_v = serde_json::json!({
        "department_id": row.try_get::<i64>("department_id")?,
        "employee_id": row.try_get::<Option<i64>>("employee_id")?,
        "inspection_date": d_str,
        "stage": row.try_get::<String>("stage")?,
        "style_code": row.try_get::<Option<String>>("style_code")?,
        "inspection_qty": row.try_get::<i32>("inspection_qty")?,
        "defect_qty": row.try_get::<i32>("defect_qty")?,
        "rework_qty": row.try_get::<i32>("rework_qty")?,
    });
    db::query!("DELETE FROM line_qc_inspections WHERE id = {id}")
        .delete()
        .await?;
    crate::audit::record(
        Some(user.id),
        "line_qc_inspection_deleted",
        r"App\Modules\Qc\Models\LineQcInspection",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data inspeksi QC line"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data inspeksi QC line berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_inspection(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let row = db::query!(
        "SELECT employee_id, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS d, inspection_qty, defect_qty, is_locked
         FROM qc_inspections WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    if row.try_get::<bool>("is_locked")? {
        invalid!(inspection_date => "Inspeksi QC pada periode terkunci tidak dapat dihapus.");
    }
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        governance::assert_date_not_locked(dt, "inspection_date").await?;
    }
    let old_v = serde_json::json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "inspection_date": d_str,
        "inspection_qty": row.try_get::<i32>("inspection_qty")?,
        "defect_qty": row.try_get::<i32>("defect_qty")?,
    });
    db::transaction(async move |tx| {
        db::query!(
            tx,
            "DELETE FROM rework_records
             WHERE qc_inspection_id = {id}
                OR defect_record_id IN (SELECT id FROM defect_records WHERE qc_inspection_id = {id})"
        )
        .delete()
        .await?;
        db::query!(tx, "DELETE FROM defect_records WHERE qc_inspection_id = {id}")
            .delete()
            .await?;
        db::query!(tx, "DELETE FROM qc_inspections WHERE id = {id}")
            .delete()
            .await?;
        Ok(())
    })
    .await?;
    crate::audit::record(
        Some(user.id),
        "qc_inspection_deleted",
        r"App\Modules\Qc\Models\QcInspection",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data inspeksi QC individu"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data inspeksi QC individu berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn store_operator_record(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: StoreQcOperatorRecordInput = request.validate().await?;
    qc_operator::save_record(
        SaveQcOperatorRecordPayload {
            employee_id: form.employee_id,
            review_month: form.review_month,
            endline_defect: form.endline_defect,
            finishing_defect: form.finishing_defect,
            ukur_defect: form.ukur_defect,
            notes: form.notes,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data temuan bulanan Operator QC berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn delete_operator_record(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    qc_operator::delete_record(id, Some(user.id), Some(&request)).await?;
    inertia::flash("toast", "Data temuan bulanan Operator QC berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn import_operator_dhu(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: ImportQcOperatorDhuInput = request.validate().await?;
    let bytes = form.dhu_file.bytes().await?;
    let orig_name = form.dhu_file.client_name().to_string();

    let filter_m = form
        .filter_month
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty());

    let report = qc_operator::import_dhu_excel_bytes(
        &bytes,
        &orig_name,
        filter_m,
        form.year,
        Some(user.id),
        Some(&request),
    )
    .await?;

    let mut toast = format!(
        "Impor DHU Operator QC selesai: {} operator ({} bulan) tersimpan dari {} baris mingguan",
        report.operators_saved,
        report.months_imported.len(),
        report.rows_parsed
    );
    if report.broken_totals_corrected > 0 {
        toast.push_str(&format!(
            ", {} rumus TOTAL Excel terpotong dikoreksi otomatis",
            report.broken_totals_corrected
        ));
    }
    if !report.unmatched_names.is_empty() {
        toast.push_str(&format!(", {} nama belum cocok", report.unmatched_names.len()));
    }
    toast.push('.');

    inertia::flash("toast", toast)?;
    inertia::flash("qcOperatorDhuImportReport", &report)?;
    Ok(Redirect::back())
}
