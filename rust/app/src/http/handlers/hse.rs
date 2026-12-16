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
use crate::operations::hse::{self, RecordSafetyInspectionPayload, RecordViolationPayload, STANDARD_CHECKLIST};

#[laravel::input]
#[validate(authenticated)]
pub struct StoreSafetyInspectionInput {
    #[validate(required)]
    inspection_date: String,
    work_location_id: Option<i64>,
    department_id: Option<i64>,
    section_id: Option<i64>,
    employee_id: Option<i64>,
    #[validate(required)]
    attribution_scope: String,
    #[serde(default)]
    hazard_reported_count: i32,
    #[validate(required)]
    checklist_json: String,
    findings: Option<String>,
    corrective_action: Option<String>,
    status: Option<String>,
    #[validate(extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    evidence_file: Option<UploadedFile>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreViolationInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    violation_date: String,
    #[validate(required)]
    violation_type: String,
    #[validate(required)]
    severity: String,
    penalty_points: Option<String>,
    #[validate(required, min_length(5), max_length(1000))]
    description: String,
    corrective_action: Option<String>,
    #[serde(default = "default_true")]
    auto_verify: bool,
    verification_notes: Option<String>,
    #[validate(extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    evidence_file: Option<UploadedFile>,
}

fn default_true() -> bool {
    true
}

#[laravel::input]
#[validate(authenticated)]
pub struct ReviewViolationInput {
    #[validate(required)]
    status: String,
    #[validate(required, min_length(5), max_length(500))]
    notes: String,
}

#[derive(Serialize)]
struct SafetyInspectionRow {
    id: i64,
    inspection_date: String,
    attribution_scope: String,
    employee_code: Option<String>,
    employee_name: Option<String>,
    department_name: String,
    location_name: String,
    ppe_compliant: bool,
    safety_sop_compliant: bool,
    compliance_score: String,
    status: String,
    findings: Option<String>,
    has_evidence: bool,
}

#[derive(Serialize)]
struct SafetyViolationRow {
    id: i64,
    violation_date: String,
    employee_code: String,
    employee_name: String,
    violation_type: String,
    severity: String,
    penalty_points: String,
    description: String,
    status: String,
    verification_notes: Option<String>,
    has_evidence: bool,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OpFilterQuery>,
) -> laravel::Result<Page> {
    user.require_permission("hse.view").await?;
    let can_manage = user.can("hse.manage").await?;

    let (ym, start, end, month_label) = resolve_month(query.month.as_deref());
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let active_tab = match query.tab.as_deref() {
        Some(t @ ("scores" | "inspections" | "violations")) => t.to_string(),
        _ => "scores".to_string(),
    };
    let search = query.search.unwrap_or_default().trim().to_string();
    let scope_filter = query.scope.filter(|s| matches!(s.as_str(), "individual" | "area_only"));
    let vio_status_filter = query
        .status
        .filter(|s| matches!(s.as_str(), "reported" | "verified" | "dismissed"));

    let (departments, sections, locations) = fetch_org_options().await?;

    let board = evaluate_employee_board(
        start,
        end,
        &search,
        query.department_id,
        query.section_id,
        query.page,
        query.detail,
        hse::evaluate,
    )
    .await?;

    let sc = scope_filter.clone();
    let insp_rows = db::query!(
        "SELECT i.id, TO_CHAR(i.inspection_date, 'YYYY-MM-DD') AS d,
                i.attribution_scope, e.employee_code, e.full_name,
                d.name AS dept_name, l.name AS loc_name,
                i.ppe_compliant, i.safety_sop_compliant,
                CAST(i.compliance_score AS text) AS cscore,
                i.status, i.findings, (i.evidence_path IS NOT NULL) AS has_ev
         FROM safety_inspections i
         INNER JOIN departments d ON d.id = i.department_id
         INNER JOIN work_locations l ON l.id = i.work_location_id
         LEFT JOIN employees e ON e.id = i.employee_id
         WHERE i.inspection_date >= CAST({start_str} AS date)
           AND i.inspection_date <= CAST({end_str} AS date)
           AND (CAST({sc} AS text) IS NULL OR i.attribution_scope = CAST({sc} AS text))
         ORDER BY i.inspection_date DESC, i.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut inspections = Vec::with_capacity(insp_rows.len());
    for r in insp_rows {
        inspections.push(SafetyInspectionRow {
            id: r.try_get("id")?,
            inspection_date: r.try_get("d")?,
            attribution_scope: r.try_get("attribution_scope")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            department_name: r.try_get("dept_name")?,
            location_name: r.try_get("loc_name")?,
            ppe_compliant: r.try_get("ppe_compliant")?,
            safety_sop_compliant: r.try_get("safety_sop_compliant")?,
            compliance_score: r.try_get("cscore")?,
            status: r.try_get("status")?,
            findings: r.try_get("findings")?,
            has_evidence: r.try_get("has_ev")?,
        });
    }

    let vst = vio_status_filter.clone();
    let vio_rows = db::query!(
        "SELECT v.id, TO_CHAR(v.violation_date, 'YYYY-MM-DD') AS d,
                e.employee_code, e.full_name, v.violation_type, v.severity,
                CAST(v.penalty_points AS text) AS pts, v.description,
                v.status, v.verification_notes, (v.evidence_path IS NOT NULL) AS has_ev
         FROM safety_violations v
         INNER JOIN employees e ON e.id = v.employee_id
         WHERE v.violation_date >= CAST({start_str} AS date)
           AND v.violation_date <= CAST({end_str} AS date)
           AND (CAST({vst} AS text) IS NULL OR v.status = CAST({vst} AS text))
         ORDER BY v.violation_date DESC, v.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut violations = Vec::with_capacity(vio_rows.len());
    for r in vio_rows {
        violations.push(SafetyViolationRow {
            id: r.try_get("id")?,
            violation_date: r.try_get("d")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            violation_type: r.try_get("violation_type")?,
            severity: r.try_get("severity")?,
            penalty_points: r.try_get("pts")?,
            description: r.try_get("description")?,
            status: r.try_get("status")?,
            verification_notes: r.try_get("verification_notes")?,
            has_evidence: r.try_get("has_ev")?,
        });
    }

    let checklist_items: Vec<serde_json::Value> = STANDARD_CHECKLIST
        .iter()
        .map(|&(k, l)| serde_json::json!({ "key": k, "label": l }))
        .collect();

    Ok(inertia::render(
        "Operations/Hse",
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
                status => vio_status_filter,
            },
            board => board,
            inspections => inspections,
            violations => violations,
            checklistItems => checklist_items,
            departments => departments,
            sections => sections,
            locations => locations,
        },
    ))
}

pub async fn store_inspection(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("hse.manage").await?;
    let form: StoreSafetyInspectionInput = request.validate().await?;
    let insp_date = parse_ymd(&form.inspection_date, "inspection_date")?;

    let checklist: Value = serde_json::from_str(&form.checklist_json).unwrap_or_else(|_| Value::Object(Map::new()));

    let evidence = match form.evidence_file {
        Some(file) => {
            let bytes = file.bytes().await?;
            let orig = file.client_name().to_string();
            Some((bytes, orig))
        }
        None => None,
    };

    hse::record_inspection(
        RecordSafetyInspectionPayload {
            inspection_date: insp_date,
            work_location_id: form.work_location_id,
            department_id: form.department_id,
            section_id: form.section_id,
            employee_id: form.employee_id,
            attribution_scope: form.attribution_scope,
            ppe_compliant_explicit: None,
            safety_sop_compliant_explicit: None,
            hazard_reported_count: form.hazard_reported_count,
            checklist,
            findings: form.findings,
            corrective_action: form.corrective_action,
            status: form.status,
            evidence,
        },
        user.id,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Inspeksi K3 (HSE) 6-item checklist berhasil dicatat.")?;
    Ok(Redirect::back())
}

pub async fn store_violation(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("hse.manage").await?;
    let form: StoreViolationInput = request.validate().await?;
    let vdate = parse_ymd(&form.violation_date, "violation_date")?;

    let evidence = match form.evidence_file {
        Some(file) => {
            let bytes = file.bytes().await?;
            let orig = file.client_name().to_string();
            Some((bytes, orig))
        }
        None => None,
    };

    hse::record_violation(
        RecordViolationPayload {
            employee_id: form.employee_id,
            violation_date: vdate,
            violation_type: form.violation_type,
            severity: form.severity,
            penalty_points: form.penalty_points,
            description: form.description,
            corrective_action: form.corrective_action,
            verification_notes: form.verification_notes,
            auto_verify: form.auto_verify,
            evidence,
        },
        user.id,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Catatan pelanggaran K3 berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn review_violation(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hse.manage").await?;
    let form: ReviewViolationInput = request.validate().await?;
    hse::review_violation(id, &form.status, &form.notes, user.id, Some(&request)).await?;
    inertia::flash("toast", "Status verifikasi pelanggaran K3 berhasil diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn download_inspection_evidence(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    let row = db::query!(
        "SELECT employee_id, evidence_path, evidence_original_name
         FROM safety_inspections WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    serve_op_evidence(
        &user,
        "hse.view",
        row.try_get("employee_id")?,
        row.try_get("evidence_path")?,
        row.try_get("evidence_original_name")?,
    )
    .await
}

pub async fn download_violation_evidence(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    let row = db::query!(
        "SELECT employee_id, evidence_path, evidence_original_name
         FROM safety_violations WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    serve_op_evidence(
        &user,
        "hse.view",
        row.try_get("employee_id")?,
        row.try_get("evidence_path")?,
        row.try_get("evidence_original_name")?,
    )
    .await
}

pub async fn delete_inspection(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hse.manage").await?;
    let row = db::query!(
        "SELECT employee_id, department_id, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS d,
                attribution_scope, is_locked, evidence_path
         FROM safety_inspections WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    if row.try_get::<bool>("is_locked")? {
        laravel::validation::invalid!(inspection_date => "Inspeksi K3 pada periode terkunci tidak dapat dihapus.");
    }
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        crate::governance::assert_date_not_locked(dt, "inspection_date").await?;
    }
    let ev_path: Option<String> = row.try_get("evidence_path")?;
    let old_v = serde_json::json!({
        "employee_id": row.try_get::<Option<i64>>("employee_id")?,
        "department_id": row.try_get::<i64>("department_id")?,
        "inspection_date": d_str,
        "attribution_scope": row.try_get::<String>("attribution_scope")?,
    });
    db::query!("DELETE FROM safety_inspections WHERE id = {id}")
        .delete()
        .await?;
    if let Some(ref path) = ev_path {
        let _ = crate::storage_compat::delete_private_file(path).await;
    }
    crate::audit::record(
        Some(user.id),
        "hse_inspection_deleted",
        r"App\Modules\Hse\Models\SafetyInspection",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan data inspeksi K3"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Data inspeksi K3 berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn delete_violation(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hse.manage").await?;
    let row = db::query!(
        "SELECT employee_id, TO_CHAR(violation_date, 'YYYY-MM-DD') AS d,
                violation_type, severity, is_locked, evidence_path
         FROM safety_violations WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    if row.try_get::<bool>("is_locked")? {
        laravel::validation::invalid!(violation_date => "Catatan pelanggaran K3 pada periode terkunci tidak dapat dihapus.");
    }
    let d_str: String = row.try_get("d")?;
    if let Ok(dt) = chrono::NaiveDate::parse_from_str(&d_str, "%Y-%m-%d") {
        crate::governance::assert_date_not_locked(dt, "violation_date").await?;
    }
    let ev_path: Option<String> = row.try_get("evidence_path")?;
    let old_v = serde_json::json!({
        "employee_id": row.try_get::<i64>("employee_id")?,
        "violation_date": d_str,
        "violation_type": row.try_get::<String>("violation_type")?,
        "severity": row.try_get::<String>("severity")?,
    });
    db::query!("DELETE FROM safety_violations WHERE id = {id}")
        .delete()
        .await?;
    if let Some(ref path) = ev_path {
        let _ = crate::storage_compat::delete_private_file(path).await;
    }
    crate::audit::record(
        Some(user.id),
        "hse_violation_deleted",
        r"App\Modules\Hse\Models\SafetyViolation",
        Some(id),
        Some(&old_v),
        None,
        Some("Penghapusan catatan pelanggaran K3"),
        None,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Catatan pelanggaran K3 berhasil dihapus.")?;
    Ok(Redirect::back())
}
