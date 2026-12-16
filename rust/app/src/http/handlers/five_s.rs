use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::{Response, UploadedFile};
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use serde::Serialize;
use serde_json::{Map, Value};

use crate::http::handlers::op_common::{
    OpFilterQuery, evaluate_employee_board, fetch_org_options, parse_ymd, resolve_month, serve_op_evidence,
};
use crate::models::User;
use crate::operations::five_s::{self, AuditFindingInput, PILLARS, RecordFiveSAuditPayload};

#[laravel::input]
#[validate(authenticated)]
pub struct StoreFiveSAuditInput {
    #[validate(required)]
    audit_date: String,
    work_location_id: Option<i64>,
    department_id: Option<i64>,
    section_id: Option<i64>,
    employee_id: Option<i64>,
    #[validate(required)]
    attribution_scope: String,
    #[validate(required)]
    checklist_json: String,
    finding_pillar: Option<String>,
    finding_description: Option<String>,
    finding_corrective_action: Option<String>,
    finding_due_date: Option<String>,
    findings_summary: Option<String>,
    corrective_action: Option<String>,
    #[validate(extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    evidence_file: Option<UploadedFile>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct UpdateFindingStatusInput {
    #[validate(required)]
    status: String,
    notes: Option<String>,
}

#[derive(Serialize)]
struct FiveSAuditRow {
    id: i64,
    audit_date: String,
    attribution_scope: String,
    employee_code: Option<String>,
    employee_name: Option<String>,
    department_name: String,
    location_name: String,
    seiri_score: String,
    seiton_score: String,
    seiso_score: String,
    seiketsu_score: String,
    shitsuke_score: String,
    total_score: String,
    status: String,
    has_evidence: bool,
}

#[derive(Serialize)]
struct AuditFindingRow {
    id: i64,
    audit_date: String,
    employee_code: Option<String>,
    employee_name: Option<String>,
    pillar: String,
    finding_description: String,
    corrective_action: String,
    due_date: Option<String>,
    status: String,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OpFilterQuery>,
) -> laravel::Result<Page> {
    user.require_permission("five-s.view").await?;
    let can_manage = user.can("five-s.manage").await?;

    let (ym, start, end, month_label) = resolve_month(query.month.as_deref());
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let active_tab = match query.tab.as_deref() {
        Some(t @ ("scores" | "audits" | "findings")) => t.to_string(),
        _ => "scores".to_string(),
    };
    let search = query.search.unwrap_or_default().trim().to_string();
    let scope_filter = query.scope.filter(|s| matches!(s.as_str(), "individual" | "area_only"));
    let finding_status_filter = query
        .status
        .filter(|s| matches!(s.as_str(), "open" | "in_progress" | "closed" | "dismissed"));

    let (departments, sections, locations) = fetch_org_options().await?;

    let board = evaluate_employee_board(
        start,
        end,
        &search,
        query.department_id,
        query.section_id,
        query.page,
        query.detail,
        five_s::evaluate,
    )
    .await?;

    let sc_filter = scope_filter.clone();
    let audit_rows = db::query!(
        "SELECT a.id, TO_CHAR(a.audit_date, 'YYYY-MM-DD') AS d,
                a.attribution_scope, e.employee_code, e.full_name,
                d.name AS dept_name, l.name AS loc_name,
                CAST(a.seiri_score AS text) AS s1,
                CAST(a.seiton_score AS text) AS s2,
                CAST(a.seiso_score AS text) AS s3,
                CAST(a.seiketsu_score AS text) AS s4,
                CAST(a.shitsuke_score AS text) AS s5,
                CAST(a.total_score AS text) AS tot,
                a.status, (a.evidence_path IS NOT NULL) AS has_ev
         FROM five_s_audits a
         INNER JOIN departments d ON d.id = a.department_id
         INNER JOIN work_locations l ON l.id = a.work_location_id
         LEFT JOIN employees e ON e.id = a.employee_id
         WHERE a.audit_date >= CAST({start_str} AS date)
           AND a.audit_date <= CAST({end_str} AS date)
           AND (CAST({sc_filter} AS text) IS NULL OR a.attribution_scope = CAST({sc_filter} AS text))
         ORDER BY a.audit_date DESC, a.id DESC
         LIMIT 40"
    )
    .select()
    .await?;

    let mut audits = Vec::with_capacity(audit_rows.len());
    for r in audit_rows {
        audits.push(FiveSAuditRow {
            id: r.try_get("id")?,
            audit_date: r.try_get("d")?,
            attribution_scope: r.try_get("attribution_scope")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            department_name: r.try_get("dept_name")?,
            location_name: r.try_get("loc_name")?,
            seiri_score: r.try_get("s1")?,
            seiton_score: r.try_get("s2")?,
            seiso_score: r.try_get("s3")?,
            seiketsu_score: r.try_get("s4")?,
            shitsuke_score: r.try_get("s5")?,
            total_score: r.try_get("tot")?,
            status: r.try_get("status")?,
            has_evidence: r.try_get("has_ev")?,
        });
    }

    let fst = finding_status_filter.clone();
    let f_rows = db::query!(
        "SELECT f.id, TO_CHAR(a.audit_date, 'YYYY-MM-DD') AS d,
                e.employee_code, e.full_name, f.pillar, f.finding_description,
                f.corrective_action, TO_CHAR(f.due_date, 'YYYY-MM-DD') AS due_str, f.status
         FROM audit_findings f
         INNER JOIN five_s_audits a ON a.id = f.five_s_audit_id
         LEFT JOIN employees e ON e.id = f.employee_id
         WHERE CAST({fst} AS text) IS NULL OR f.status = CAST({fst} AS text)
         ORDER BY f.id DESC
         LIMIT 40"
    )
    .select()
    .await?;

    let mut findings = Vec::with_capacity(f_rows.len());
    for r in f_rows {
        findings.push(AuditFindingRow {
            id: r.try_get("id")?,
            audit_date: r.try_get("d")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            pillar: r.try_get("pillar")?,
            finding_description: r.try_get("finding_description")?,
            corrective_action: r.try_get("corrective_action")?,
            due_date: r.try_get("due_str")?,
            status: r.try_get("status")?,
        });
    }

    let pillars_meta: Vec<Value> = PILLARS
        .iter()
        .map(|p| {
            serde_json::json!({
                "key": p.key,
                "label": p.label,
                "items": p.items.iter().map(|&(ik, il)| serde_json::json!({ "key": ik, "label": il })).collect::<Vec<_>>()
            })
        })
        .collect();

    Ok(inertia::render(
        "Operations/FiveS",
        props! {
            canManage => can_manage,
            month => ym,
            monthLabel => month_label,
            activeTab => active_tab,
            filters => props! {
                search => search,
                departmentId => query.department_id,
                sectionId => query.section_id,
                scope => scope_filter,
                status => finding_status_filter,
            },
            board => board,
            audits => audits,
            findings => findings,
            pillarsMeta => pillars_meta,
            departments => departments,
            sections => sections,
            locations => locations,
        },
    ))
}

pub async fn store_audit(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("five-s.manage").await?;
    let form: StoreFiveSAuditInput = request.validate().await?;
    let audit_date = parse_ymd(&form.audit_date, "audit_date")?;

    let checklist: Value = serde_json::from_str(&form.checklist_json).unwrap_or_else(|_| Value::Object(Map::new()));

    let mut findings = Vec::new();
    if let Some(desc) = form.finding_description.filter(|s| !s.trim().is_empty()) {
        let due_date = match form.finding_due_date.as_deref().filter(|s| !s.trim().is_empty()) {
            Some(s) => Some(parse_ymd(s, "due_date")?),
            None => None,
        };
        findings.push(AuditFindingInput {
            pillar: form.finding_pillar.unwrap_or_else(|| "seiri".to_string()),
            finding_description: desc,
            corrective_action: form.finding_corrective_action,
            due_date,
        });
    }

    let evidence = match form.evidence_file {
        Some(file) => {
            let bytes = file.bytes().await?;
            let orig = file.client_name().to_string();
            Some((bytes, orig))
        }
        None => None,
    };

    five_s::record_audit(
        RecordFiveSAuditPayload {
            audit_date,
            work_location_id: form.work_location_id,
            department_id: form.department_id,
            section_id: form.section_id,
            employee_id: form.employee_id,
            attribution_scope: form.attribution_scope,
            checklist,
            findings,
            findings_summary: form.findings_summary,
            corrective_action: form.corrective_action,
            evidence,
        },
        user.id,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Audit 5R 20-item checklist berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn update_finding_status(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("five-s.manage").await?;
    let form: UpdateFindingStatusInput = request.validate().await?;
    five_s::update_finding_status(
        id,
        &form.status,
        form.notes.as_deref().unwrap_or(""),
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Status tindak lanjut temuan 5R diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn download_audit_evidence(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    let row = db::query!(
        "SELECT employee_id, evidence_path, evidence_original_name
         FROM five_s_audits WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    serve_op_evidence(
        &user,
        "five-s.view",
        row.try_get("employee_id")?,
        row.try_get("evidence_path")?,
        row.try_get("evidence_original_name")?,
    )
    .await
}

pub async fn delete_audit(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("five-s.manage").await?;
    let row = db::query!(
        "SELECT employee_id, department_id, TO_CHAR(audit_date, 'YYYY-MM-DD') AS d,
                attribution_scope, is_locked, evidence_path
         FROM five_s_audits WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    if row.try_get::<bool>("is_locked")? {
        laravel::validation::invalid!(audit_date => "Audit 5R pada periode terkunci tidak dapat dihapus.");
    }
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        crate::governance::assert_date_not_locked(dt, "audit_date").await?;
    }
    let ev_path: Option<String> = row.try_get("evidence_path")?;
    let old_v = serde_json::json!({
        "employee_id": row.try_get::<Option<i64>>("employee_id")?,
        "department_id": row.try_get::<i64>("department_id")?,
        "audit_date": d_str,
        "attribution_scope": row.try_get::<String>("attribution_scope")?,
    });
    db::transaction(async move |tx| {
        db::query!(tx, "DELETE FROM audit_findings WHERE five_s_audit_id = {id}")
            .delete()
            .await?;
        db::query!(tx, "DELETE FROM five_s_audits WHERE id = {id}")
            .delete()
            .await?;
        Ok(())
    })
    .await?;
    if let Some(ref path) = ev_path {
        let _ = crate::storage_compat::delete_private_file(path).await;
    }
    crate::audit::record(
        Some(user.id),
        "five_s_audit_deleted",
        r"App\Modules\FiveS\Models\FiveSAudit",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data audit 5R"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data audit 5R berhasil dihapus.")?;
    Ok(Redirect::back())
}
