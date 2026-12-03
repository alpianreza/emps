use laravel::auth::Authenticated;
use laravel::db;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde::Serialize;

use crate::governance;
use crate::http::handlers::op_common::{
    OpFilterQuery, evaluate_employee_board, fetch_org_options, parse_ymd, resolve_month,
};
use crate::models::User;
use crate::operations::qc::{self, DefectLineInput, LineQcSummary, RecordLineQcPayload, RecordQcInspectionPayload};

#[laravel::input]
#[validate(authenticated)]
pub struct StoreLineQcInput {
    #[validate(required, min_value(1))]
    department_id: i64,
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
    #[validate(required, min_value(1))]
    production_order_id: i64,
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

#[derive(Serialize)]
struct LineQcSummaryRow {
    department_id: i64,
    department_code: String,
    department_name: String,
    summary: LineQcSummary,
}

#[derive(Serialize)]
struct LineQcLogRow {
    id: i64,
    inspection_date: String,
    department_name: String,
    stage: String,
    style_code: Option<String>,
    inspection_qty: i32,
    defect_qty: i32,
    rework_qty: i32,
    defect_category_name: Option<String>,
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

    let (ym, start, end, month_label) = resolve_month(query.month.as_deref());
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let active_tab = match (query.tab.as_deref(), smv_enabled) {
        (Some("lines"), false) => "lines",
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
    let inv_filter = query.status.filter(|s| {
        matches!(
            s.as_str(),
            "verified" | "under_investigation" | "reattributed" | "dismissed"
        )
    });

    let (departments, sections, _) = fetch_org_options().await?;

    let mut line_summaries = Vec::new();
    if !smv_enabled {
        for dept in &departments {
            let sum = qc::evaluate_line_summary(dept.id, start, end).await?;
            if sum.has_data || query.department_id == Some(dept.id) {
                line_summaries.push(LineQcSummaryRow {
                    department_id: dept.id,
                    department_code: dept.code.clone(),
                    department_name: dept.name.clone(),
                    summary: sum,
                });
            }
        }
    }

    let lqc_rows = db::query!(
        "SELECT l.id, TO_CHAR(l.inspection_date, 'YYYY-MM-DD') AS d,
                d.name AS dept_name, l.stage, l.style_code, l.inspection_qty,
                l.defect_qty, l.rework_qty, dc.name AS def_name, l.notes
         FROM line_qc_inspections l
         INNER JOIN departments d ON d.id = l.department_id
         LEFT JOIN defect_categories dc ON dc.id = l.defect_category_id
         WHERE l.inspection_date >= CAST({start_str} AS date)
           AND l.inspection_date <= CAST({end_str} AS date)
         ORDER BY l.inspection_date DESC, l.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut line_logs = Vec::with_capacity(lqc_rows.len());
    for r in lqc_rows {
        line_logs.push(LineQcLogRow {
            id: r.try_get("id")?,
            inspection_date: r.try_get("d")?,
            department_name: r.try_get("dept_name")?,
            stage: r.try_get("stage")?,
            style_code: r.try_get("style_code")?,
            inspection_qty: r.try_get("inspection_qty")?,
            defect_qty: r.try_get("defect_qty")?,
            rework_qty: r.try_get("rework_qty")?,
            defect_category_name: r.try_get("def_name")?,
            notes: r.try_get("notes")?,
        });
    }

    let board = evaluate_employee_board(
        start,
        end,
        &search,
        query.department_id,
        query.section_id,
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

    let ord_rows = db::query!("SELECT id, order_number, style_code FROM production_orders ORDER BY id DESC LIMIT 40")
        .select()
        .await?;
    let mut orders = Vec::with_capacity(ord_rows.len());
    for r in ord_rows {
        orders.push(SimpleOrderOption {
            id: r.try_get("id")?,
            order_number: r.try_get("order_number")?,
            style_code: r.try_get("style_code")?,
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
            activeTab => active_tab,
            filters => props! {
                search => search,
                departmentId => query.department_id,
                sectionId => query.section_id,
                status => inv_filter,
            },
            board => board,
            lineSummaries => line_summaries,
            lineLogs => line_logs,
            inspections => inspections,
            defects => defects,
            defectCategories => defect_categories,
            rootCauses => root_causes,
            orders => orders,
            operations => operations,
            departments => departments,
            sections => sections,
        },
    ))
}

pub async fn store_line_inspection(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: StoreLineQcInput = request.validate().await?;
    let d = parse_ymd(&form.inspection_date, "inspection_date")?;
    qc::record_line_qc_inspection(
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
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Inspeksi QC harian line berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn store_inspection(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("qc.manage").await?;
    let form: StoreQcInspectionInput = request.validate().await?;
    let d = parse_ymd(&form.inspection_date, "inspection_date")?;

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
            investigation_status: None,
            investigation_notes: None,
        });
    }

    qc::record_inspection(
        RecordQcInspectionPayload {
            employee_id: form.employee_id,
            production_order_id: form.production_order_id,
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
