use chrono::NaiveDate;
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::{Response, UploadedFile};
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::Value;

use crate::governance::anomalies::{self, AnomalyStatus};
use crate::governance::{self, ALLOWED_ROLES, SubmitCorrectionPayload, SystemSettingsValues};
use crate::models::{ROLE_SUPER_ADMIN, SPATIE_USER_MODEL_TYPE, User};
use crate::storage_compat;

const PER_PAGE_AUDIT: i64 = 20;
const AUDITABLE_CORRECTION: &str = r"App\Modules\Governance\Models\CorrectionRequest";

#[laravel::query]
pub struct SettingsQuery {
    tab: Option<String>,
    user_search: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveSettingsInput {
    #[validate(required, min_length(3), max_length(120))]
    company_name: String,
    #[validate(required, min_length(2), max_length(10))]
    company_code: String,
    #[validate(required, min_length(4), max_length(60))]
    company_email_domain: String,
    #[validate(required, min_value(10), max_value(100))]
    historical_weight_latest_12m: i32,
    #[validate(required, min_value(0), max_value(90))]
    historical_weight_prev_12m: i32,
    #[validate(required, min_value(0), max_value(90))]
    historical_weight_earlier: i32,
    #[validate(required, min_value(1), max_value(120))]
    min_tenure_months_for_kartap: i32,
    #[validate(required, min_value(7), max_value(180))]
    contract_expiry_warning_days: i32,
    #[serde(default)]
    require_complete_data_for_kartap: bool,
    #[serde(default)]
    enable_smv_module: bool,
    #[validate(required, min_length(5), max_length(300))]
    settings_reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct UpdateUserAccessInput {
    #[validate(required)]
    role_name: String,
    #[serde(default)]
    is_active: bool,
    #[validate(required, min_length(5), max_length(300))]
    reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct CreatePeriodInput {
    #[validate(required, max_length(40))]
    code: String,
    #[validate(required, max_length(140))]
    name: String,
    #[validate(required)]
    period_type: String,
    #[validate(required)]
    start_date: String,
    #[validate(required)]
    end_date: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct UpdatePeriodInput {
    #[validate(required, max_length(140))]
    name: String,
    #[validate(required)]
    period_type: String,
    #[validate(required)]
    start_date: String,
    #[validate(required)]
    end_date: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct PeriodReasonInput {
    #[validate(required, min_length(5), max_length(500))]
    reason: String,
}

#[laravel::query]
pub struct AuditLogQuery {
    search: Option<String>,
    action: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    page: i64,
    detail: Option<i64>,
}

#[laravel::query]
pub struct CorrectionsQuery {
    status: Option<String>,
    search: Option<String>,
    detail: Option<i64>,
}

#[laravel::query]
pub struct CorrectionSourcesQuery {
    employee_id: i64,
    target_table: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SubmitCorrectionInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    assessment_period_id: Option<i64>,
    #[validate(required)]
    target_table: String,
    #[validate(required, min_value(1))]
    target_record_id: i64,
    #[validate(required)]
    field_name: String,
    #[validate(required, max_length(255))]
    field_value: String,
    #[validate(required, min_length(10), max_length(1000))]
    reason: String,
    #[validate(required, extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    evidence_file: UploadedFile,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ReviewCorrectionInput {
    #[validate(required, min_length(5), max_length(500))]
    notes: String,
}

#[derive(Serialize)]
struct UserAccessRow {
    id: i64,
    name: String,
    email: Option<String>,
    username: Option<String>,
    role: String,
    is_active: bool,
    last_login_at: Option<String>,
}

#[derive(Serialize)]
struct PeriodRow {
    id: i64,
    code: String,
    name: String,
    period_type: String,
    start_date: String,
    end_date: String,
    status: String,
    results_count: i64,
    locked_at: Option<String>,
    lock_reason: Option<String>,
    reopened_at: Option<String>,
    reopen_reason: Option<String>,
}

#[derive(Serialize)]
struct AuditLogRow {
    id: i64,
    actor_name: Option<String>,
    actor_email: Option<String>,
    action: String,
    auditable_type: String,
    auditable_id: Option<i64>,
    reason: Option<String>,
    approval_reference: Option<String>,
    ip_address: Option<String>,
    user_agent: Option<String>,
    old_values: Option<Value>,
    new_values: Option<Value>,
    created_at: String,
}

#[derive(Serialize)]
struct WorkflowStepView {
    step_order: i16,
    required_role: String,
    status: String,
    approver_name: Option<String>,
    notes: Option<String>,
    acted_at: Option<String>,
}

#[derive(Serialize)]
struct EvidenceView {
    id: i64,
    original_filename: String,
    sha256_hash: String,
    file_size: i64,
}

#[derive(Serialize)]
struct CorrectionRow {
    id: i64,
    request_number: String,
    employee_id: i64,
    employee_code: String,
    employee_name: String,
    department_name: String,
    requester_id: i64,
    requester_name: String,
    period_code: Option<String>,
    target_table: String,
    target_record_id: i64,
    proposed_changes: Value,
    reason: String,
    status: String,
    applied_at: Option<String>,
    recalculated_snapshot_hash: Option<String>,
    decision_notes: Option<String>,
    created_at: String,
    steps: Vec<WorkflowStepView>,
    evidence: Vec<EvidenceView>,
}

#[derive(Serialize)]
pub struct SourceRecordOption {
    id: i64,
    label: String,
}

// =========================================================================
// System Settings, User RBAC & Performance Periods
// =========================================================================

pub async fn settings_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<SettingsQuery>,
) -> laravel::Result<Page> {
    render_settings_or_periods(&user, query, None).await
}

pub async fn periods_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<SettingsQuery>,
) -> laravel::Result<Page> {
    render_settings_or_periods(&user, query, Some("periods")).await
}

async fn render_settings_or_periods(
    user: &User,
    query: SettingsQuery,
    forced_tab: Option<&str>,
) -> laravel::Result<Page> {
    let can_settings = user.can("settings.manage").await?;
    let can_users = user.can("users.manage").await?;
    let can_periods_manage = user.can("periods.manage").await?;
    let can_periods_lock = user.can("periods.lock").await?;
    let can_periods_unlock = user.can("periods.unlock").await?;

    if !can_settings && !can_users && !can_periods_manage && !can_periods_lock && !can_periods_unlock {
        return Err(laravel::abort(403));
    }

    let default_tab = if can_settings {
        "settings"
    } else if can_users {
        "users"
    } else {
        "periods"
    };
    let active_tab = match forced_tab.or(query.tab.as_deref()).unwrap_or(default_tab) {
        t @ ("settings" | "users" | "periods") => t.to_string(),
        _ => default_tab.to_string(),
    };

    let settings = governance::load_settings().await?;

    let user_search = query.user_search.unwrap_or_default().trim().to_string();
    let search_like = if user_search.is_empty() {
        None
    } else {
        Some(format!("%{user_search}%"))
    };

    let mut users: Vec<UserAccessRow> = Vec::new();
    if can_users {
        let model_type = SPATIE_USER_MODEL_TYPE;
        let u_rows = db::query!(
            "SELECT u.id, u.name, u.email, u.username, u.is_active,
                    TO_CHAR(u.last_login_at, 'YYYY-MM-DD HH24:MI') AS login_at,
                    COALESCE((
                        SELECT r.name FROM roles r
                        INNER JOIN model_has_roles mhr ON mhr.role_id = r.id
                        WHERE mhr.model_id = u.id AND mhr.model_type = {model_type}
                        ORDER BY r.id ASC LIMIT 1
                    ), 'Employee') AS role_name
             FROM users u
             WHERE CAST({search_like} AS text) IS NULL
                OR u.name ILIKE {search_like}
                OR COALESCE(u.email, '') ILIKE {search_like}
                OR COALESCE(u.username, '') ILIKE {search_like}
             ORDER BY u.id ASC
             LIMIT 100"
        )
        .select()
        .await?;

        for row in u_rows {
            users.push(UserAccessRow {
                id: row.try_get("id")?,
                name: row.try_get("name")?,
                email: row.try_get("email")?,
                username: row.try_get("username")?,
                role: row.try_get("role_name")?,
                is_active: row.try_get("is_active")?,
                last_login_at: row.try_get("login_at")?,
            });
        }
    }

    let p_rows = db::query!(
        "SELECT p.id, p.code, p.name, p.period_type,
                TO_CHAR(p.start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(p.end_date, 'YYYY-MM-DD') AS e_date,
                p.status,
                (SELECT COUNT(*) FROM assessment_results r WHERE r.assessment_period_id = p.id) AS res_cnt,
                TO_CHAR(p.locked_at, 'YYYY-MM-DD HH24:MI') AS locked_at,
                p.lock_reason,
                TO_CHAR(p.reopened_at, 'YYYY-MM-DD HH24:MI') AS reopened_at,
                p.reopen_reason
         FROM assessment_periods p
         ORDER BY p.end_date DESC, p.id DESC"
    )
    .select()
    .await?;

    let mut periods = Vec::with_capacity(p_rows.len());
    for row in p_rows {
        periods.push(PeriodRow {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            period_type: row.try_get("period_type")?,
            start_date: row.try_get("s_date")?,
            end_date: row.try_get("e_date")?,
            status: row.try_get("status")?,
            results_count: row.try_get("res_cnt")?,
            locked_at: row.try_get("locked_at")?,
            lock_reason: row.try_get("lock_reason")?,
            reopened_at: row.try_get("reopened_at")?,
            reopen_reason: row.try_get("reopen_reason")?,
        });
    }

    Ok(inertia::render(
        "Governance/Settings",
        props! {
            activeTab => active_tab,
            userSearch => user_search,
            capabilities => props! {
                canSettings => can_settings,
                canUsers => can_users,
                canPeriodsManage => can_periods_manage,
                canPeriodsLock => can_periods_lock,
                canPeriodsUnlock => can_periods_unlock,
            },
            settings => settings,
            users => users,
            roles => ALLOWED_ROLES,
            periods => periods,
        },
    ))
}

pub async fn save_settings(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("settings.manage").await?;
    let form: SaveSettingsInput = request.validate().await?;

    let prev_smv = governance::is_smv_enabled().await?;
    let next = SystemSettingsValues {
        company_name: form.company_name,
        company_code: form.company_code,
        company_email_domain: form.company_email_domain,
        historical_weight_latest_12m: form.historical_weight_latest_12m,
        historical_weight_prev_12m: form.historical_weight_prev_12m,
        historical_weight_earlier: form.historical_weight_earlier,
        min_tenure_months_for_kartap: form.min_tenure_months_for_kartap,
        contract_expiry_warning_days: form.contract_expiry_warning_days,
        require_complete_data_for_kartap: form.require_complete_data_for_kartap,
        enable_smv_module: form.enable_smv_module,
    };

    governance::update_settings(&next, &form.settings_reason, Some(user.id), Some(&request)).await?;

    let msg = if prev_smv != form.enable_smv_module {
        "Pengaturan sistem disimpan, Jejak Audit tercatat, & profil KPI disinkronkan otomatis."
    } else {
        "Pengaturan sistem berhasil diperbarui dan tercatat di Jejak Audit."
    };
    inertia::flash("toast", msg)?;
    Ok(Redirect::back())
}

pub async fn update_user_access(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("users.manage").await?;
    let form: UpdateUserAccessInput = request.validate().await?;

    governance::update_user_access(
        id,
        &form.role_name,
        form.is_active,
        &form.reason,
        user.id,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Akses RBAC pengguna berhasil diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn create_period(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("periods.manage").await?;
    let form: CreatePeriodInput = request.validate().await?;

    let Ok(start_date) = NaiveDate::parse_from_str(form.start_date.trim(), "%Y-%m-%d") else {
        invalid!(start_date => "Format tanggal mulai harus YYYY-MM-DD.");
    };
    let Ok(end_date) = NaiveDate::parse_from_str(form.end_date.trim(), "%Y-%m-%d") else {
        invalid!(end_date => "Format tanggal selesai harus YYYY-MM-DD.");
    };

    governance::create_period(
        &form.code,
        &form.name,
        &form.period_type,
        start_date,
        end_date,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Periode penilaian baru berhasil dibuat.")?;
    Ok(Redirect::back())
}

pub async fn update_period(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.manage").await?;
    let form: UpdatePeriodInput = request.validate().await?;

    let Ok(start_date) = NaiveDate::parse_from_str(form.start_date.trim(), "%Y-%m-%d") else {
        invalid!(start_date => "Format tanggal mulai harus YYYY-MM-DD.");
    };
    let Ok(end_date) = NaiveDate::parse_from_str(form.end_date.trim(), "%Y-%m-%d") else {
        invalid!(end_date => "Format tanggal selesai harus YYYY-MM-DD.");
    };

    governance::update_period(
        id,
        &form.name,
        &form.period_type,
        start_date,
        end_date,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Data periode penilaian berhasil diperbarui.")?;
    Ok(Redirect::back())
}

pub async fn delete_period(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.manage").await?;
    governance::delete_period(id, Some(user.id), Some(&request)).await?;
    inertia::flash("toast", "Periode penilaian kosong berhasil dihapus.")?;
    Ok(Redirect::back())
}

pub async fn lock_period(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.lock").await?;
    let form: PeriodReasonInput = request.validate().await?;
    governance::lock_period(id, &form.reason, Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        "Periode berhasil dikunci & seluruh data operasional dalam rentang tanggal dibekukan.",
    )?;
    Ok(Redirect::back())
}

pub async fn unlock_period(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.unlock").await?;
    let form: PeriodReasonInput = request.validate().await?;
    governance::unlock_period(id, &form.reason, Some(user.id), Some(&request)).await?;
    inertia::flash("toast", "Kunci periode dibuka kembali dan alasan audit telah dicatat.")?;
    Ok(Redirect::back())
}

// =========================================================================
// Audit Logs Viewer
// =========================================================================

pub async fn audit_logs_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<AuditLogQuery>,
) -> laravel::Result<Page> {
    user.require_permission("audit-logs.view").await?;

    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let action_filter = query.action.filter(|a| !a.trim().is_empty());
    let page = query.page.max(1);
    let offset = (page - 1) * PER_PAGE_AUDIT;

    let total: i64 = db::query!(
        "SELECT COUNT(*)
         FROM audit_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE (CAST({action_filter} AS text) IS NULL OR l.action = CAST({action_filter} AS text))
           AND (
               CAST({search_like} AS text) IS NULL
               OR l.action ILIKE {search_like}
               OR COALESCE(l.reason, '') ILIKE {search_like}
               OR l.auditable_type ILIKE {search_like}
               OR COALESCE(l.approval_reference, '') ILIKE {search_like}
               OR COALESCE(u.name, '') ILIKE {search_like}
               OR COALESCE(u.email, '') ILIKE {search_like}
           )"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let log_rows = db::query!(
        "SELECT l.id, u.name AS actor_name, u.email AS actor_email,
                l.action, l.auditable_type, l.auditable_id,
                l.reason, l.approval_reference, l.ip_address, l.user_agent,
                l.old_values, l.new_values,
                TO_CHAR(l.created_at, 'YYYY-MM-DD HH24:MI:SS') AS created_str
         FROM audit_logs l
         LEFT JOIN users u ON u.id = l.user_id
         WHERE (CAST({action_filter} AS text) IS NULL OR l.action = CAST({action_filter} AS text))
           AND (
               CAST({search_like} AS text) IS NULL
               OR l.action ILIKE {search_like}
               OR COALESCE(l.reason, '') ILIKE {search_like}
               OR l.auditable_type ILIKE {search_like}
               OR COALESCE(l.approval_reference, '') ILIKE {search_like}
               OR COALESCE(u.name, '') ILIKE {search_like}
               OR COALESCE(u.email, '') ILIKE {search_like}
           )
         ORDER BY l.created_at DESC, l.id DESC
         LIMIT {PER_PAGE_AUDIT} OFFSET {offset}"
    )
    .select()
    .await?;

    let mut rows = Vec::with_capacity(log_rows.len());
    for row in log_rows {
        rows.push(AuditLogRow {
            id: row.try_get("id")?,
            actor_name: row.try_get("actor_name")?,
            actor_email: row.try_get("actor_email")?,
            action: row.try_get("action")?,
            auditable_type: row.try_get("auditable_type")?,
            auditable_id: row.try_get("auditable_id")?,
            reason: row.try_get("reason")?,
            approval_reference: row.try_get("approval_reference")?,
            ip_address: row.try_get("ip_address")?,
            user_agent: row.try_get("user_agent")?,
            old_values: row.try_get("old_values")?,
            new_values: row.try_get("new_values")?,
            created_at: row.try_get("created_str")?,
        });
    }

    let action_rows = db::query!("SELECT DISTINCT action FROM audit_logs ORDER BY action ASC")
        .select()
        .await?;
    let mut actions: Vec<String> = Vec::with_capacity(action_rows.len());
    for row in action_rows {
        actions.push(row.try_get("action")?);
    }

    let mut selected_log: Option<AuditLogRow> = None;
    if let Some(detail_id) = query.detail {
        let d_opt = db::query!(
            "SELECT l.id, u.name AS actor_name, u.email AS actor_email,
                    l.action, l.auditable_type, l.auditable_id,
                    l.reason, l.approval_reference, l.ip_address, l.user_agent,
                    l.old_values, l.new_values,
                    TO_CHAR(l.created_at, 'YYYY-MM-DD HH24:MI:SS') AS created_str
             FROM audit_logs l
             LEFT JOIN users u ON u.id = l.user_id
             WHERE l.id = {detail_id} LIMIT 1"
        )
        .select_one()
        .await?;
        if let Some(row) = d_opt {
            selected_log = Some(AuditLogRow {
                id: row.try_get("id")?,
                actor_name: row.try_get("actor_name")?,
                actor_email: row.try_get("actor_email")?,
                action: row.try_get("action")?,
                auditable_type: row.try_get("auditable_type")?,
                auditable_id: row.try_get("auditable_id")?,
                reason: row.try_get("reason")?,
                approval_reference: row.try_get("approval_reference")?,
                ip_address: row.try_get("ip_address")?,
                user_agent: row.try_get("user_agent")?,
                old_values: row.try_get("old_values")?,
                new_values: row.try_get("new_values")?,
                created_at: row.try_get("created_str")?,
            });
        }
    }

    let last_page = ((total + PER_PAGE_AUDIT - 1) / PER_PAGE_AUDIT).max(1);

    Ok(inertia::render(
        "Governance/AuditLogs",
        props! {
            filters => props! {
                search => search,
                action => action_filter,
                page => page,
            },
            logs => props! {
                rows => rows,
                page => page,
                last_page => last_page,
                total => total,
            },
            actions => actions,
            selectedLog => selected_log,
        },
    ))
}

// =========================================================================
// Correction Requests & SHA-256 Evidence Download
// =========================================================================

pub async fn corrections_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<CorrectionsQuery>,
) -> laravel::Result<Page> {
    let can_submit = user.can("corrections.submit").await?;
    let can_view_any = user.can("corrections.view-any").await?;
    let can_approve = user.can("corrections.approve").await?;

    if !can_submit && !can_view_any && !can_approve {
        return Err(laravel::abort(403));
    }

    let scope_view_all = can_view_any || can_approve;
    let uid = user.id;
    let status_filter = query.status.filter(|s| {
        matches!(
            s.as_str(),
            "pending_l1" | "pending_l2" | "approved_applied" | "rejected"
        )
    });
    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };

    let stat_row = db::query!(
        "SELECT
            COUNT(*) FILTER (WHERE status = 'pending_l1') AS l1,
            COUNT(*) FILTER (WHERE status = 'pending_l2') AS l2,
            COUNT(*) FILTER (WHERE status = 'approved_applied') AS app,
            COUNT(*) FILTER (WHERE status = 'rejected') AS rej
         FROM correction_requests
         WHERE ({scope_view_all} OR requested_by = {uid})"
    )
    .select_one()
    .await?
    .expect("stats row");

    let stats = serde_json::json!({
        "pending_l1": stat_row.try_get::<i64>("l1")?,
        "pending_l2": stat_row.try_get::<i64>("l2")?,
        "approved_applied": stat_row.try_get::<i64>("app")?,
        "rejected": stat_row.try_get::<i64>("rej")?,
    });

    let c_rows = db::query!(
        "SELECT c.id, c.request_number, c.employee_id, e.employee_code, e.full_name,
                COALESCE(d.name, '-') AS dept_name,
                c.requested_by, u.name AS req_name,
                p.code AS period_code,
                c.target_table, c.target_record_id, c.proposed_changes,
                c.reason, c.status,
                TO_CHAR(c.applied_at, 'YYYY-MM-DD HH24:MI') AS app_at,
                c.recalculated_snapshot_hash, c.decision_notes,
                TO_CHAR(c.created_at, 'YYYY-MM-DD HH24:MI') AS created_str
         FROM correction_requests c
         INNER JOIN employees e ON e.id = c.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN users u ON u.id = c.requested_by
         LEFT JOIN assessment_periods p ON p.id = c.assessment_period_id
         WHERE ({scope_view_all} OR c.requested_by = {uid})
           AND (CAST({status_filter} AS text) IS NULL OR c.status = CAST({status_filter} AS text))
           AND (CAST({search_like} AS text) IS NULL OR c.request_number ILIKE {search_like} OR e.full_name ILIKE {search_like} OR e.employee_code ILIKE {search_like})
         ORDER BY c.created_at DESC, c.id DESC
         LIMIT 50"
    )
    .select()
    .await?;

    let mut cids: Vec<i64> = Vec::with_capacity(c_rows.len());
    for row in &c_rows {
        cids.push(row.try_get("id")?);
    }

    let mut steps_by_cid: std::collections::HashMap<i64, Vec<WorkflowStepView>> = std::collections::HashMap::new();
    let mut evidence_by_cid: std::collections::HashMap<i64, Vec<EvidenceView>> = std::collections::HashMap::new();
    if !cids.is_empty() {
        let cids_json = serde_json::to_string(&cids)?;
        let s_rows = db::query!(
            "SELECT aw.approvable_id, aw.step_order, aw.required_role, aw.status, u.name AS approver_name,
                    aw.notes, TO_CHAR(aw.acted_at, 'YYYY-MM-DD HH24:MI') AS acted_str
             FROM approval_workflows aw
             LEFT JOIN users u ON u.id = aw.approver_id
             WHERE aw.approvable_type = {AUDITABLE_CORRECTION}
               AND aw.approvable_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({cids_json} AS jsonb)))
             ORDER BY aw.approvable_id ASC, aw.step_order ASC"
        )
        .select()
        .await?;
        for sr in s_rows {
            let cid: i64 = sr.try_get("approvable_id")?;
            steps_by_cid.entry(cid).or_default().push(WorkflowStepView {
                step_order: sr.try_get("step_order")?,
                required_role: sr.try_get("required_role")?,
                status: sr.try_get("status")?,
                approver_name: sr.try_get("approver_name")?,
                notes: sr.try_get("notes")?,
                acted_at: sr.try_get("acted_str")?,
            });
        }

        let e_rows = db::query!(
            "SELECT attachable_id, id, original_filename, sha256_hash, file_size
             FROM evidence_attachments
             WHERE attachable_type = {AUDITABLE_CORRECTION}
               AND attachable_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({cids_json} AS jsonb)))
             ORDER BY attachable_id ASC, id ASC"
        )
        .select()
        .await?;
        for er in e_rows {
            let cid: i64 = er.try_get("attachable_id")?;
            evidence_by_cid.entry(cid).or_default().push(EvidenceView {
                id: er.try_get("id")?,
                original_filename: er.try_get("original_filename")?,
                sha256_hash: er.try_get("sha256_hash")?,
                file_size: er.try_get("file_size")?,
            });
        }
    }

    let mut requests = Vec::with_capacity(c_rows.len());
    for row in c_rows {
        let cid: i64 = row.try_get("id")?;
        let steps = steps_by_cid.remove(&cid).unwrap_or_default();
        let evidence = evidence_by_cid.remove(&cid).unwrap_or_default();

        requests.push(CorrectionRow {
            id: cid,
            request_number: row.try_get("request_number")?,
            employee_id: row.try_get("employee_id")?,
            employee_code: row.try_get("employee_code")?,
            employee_name: row.try_get("full_name")?,
            department_name: row.try_get("dept_name")?,
            requester_id: row.try_get("requested_by")?,
            requester_name: row.try_get("req_name")?,
            period_code: row.try_get("period_code")?,
            target_table: row.try_get("target_table")?,
            target_record_id: row.try_get("target_record_id")?,
            proposed_changes: row.try_get("proposed_changes")?,
            reason: row.try_get("reason")?,
            status: row.try_get("status")?,
            applied_at: row.try_get("app_at")?,
            recalculated_snapshot_hash: row.try_get("recalculated_snapshot_hash")?,
            decision_notes: row.try_get("decision_notes")?,
            created_at: row.try_get("created_str")?,
            steps,
            evidence,
        });
    }

    let p_rows = db::query!("SELECT id, code, name FROM assessment_periods ORDER BY end_date DESC, id DESC LIMIT 12")
        .select()
        .await?;
    let mut periods = Vec::with_capacity(p_rows.len());
    for row in p_rows {
        periods.push(serde_json::json!({
            "id": row.try_get::<i64>("id")?,
            "code": row.try_get::<String>("code")?,
            "name": row.try_get::<String>("name")?,
        }));
    }

    let self_employee_label: Option<String> = if let Some(eid) = user.employee_id {
        db::query!("SELECT full_name || ' (' || employee_code || ')' FROM employees WHERE id = {eid} LIMIT 1")
            .scalar()
            .await?
    } else {
        None
    };

    Ok(inertia::render(
        "Governance/Corrections",
        props! {
            capabilities => props! {
                canSubmit => can_submit,
                canViewAny => scope_view_all,
                canApprove => can_approve,
                selfEmployeeId => user.employee_id,
                selfEmployeeLabel => self_employee_label,
                currentUserId => user.id,
            },
            filters => props! {
                status => status_filter,
                search => search,
                detailId => query.detail,
            },
            stats => stats,
            requests => requests,
            periods => periods,
        },
    ))
}

pub async fn correction_sources(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<CorrectionSourcesQuery>,
) -> laravel::Result<Json<Vec<SourceRecordOption>>> {
    user.require_permission("corrections.submit").await?;
    let scope_view_all = user.can("corrections.view-any").await? || user.can("corrections.approve").await?;
    let target_emp_id = if scope_view_all {
        query.employee_id
    } else if let Some(self_id) = user.employee_id {
        self_id
    } else {
        return Err(laravel::abort(403));
    };

    let tbl = query.target_table.trim();
    let exists: i64 = db::query!(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = current_schema() AND table_name = {tbl}"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    if exists == 0 {
        return Ok(Json(Vec::new()));
    }

    let mut out: Vec<SourceRecordOption> = Vec::new();
    match tbl {
        "attendance_records" => {
            let rows = db::query!(
                "SELECT id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS d, status, late_minutes
                 FROM attendance_records WHERE employee_id = {target_emp_id}
                 ORDER BY attendance_date DESC LIMIT 15"
            )
            .select()
            .await?;
            for r in rows {
                let id: i64 = r.try_get("id")?;
                let d: String = r.try_get("d")?;
                let st: String = r.try_get("status")?;
                let late: i16 = r.try_get("late_minutes")?;
                out.push(SourceRecordOption {
                    id,
                    label: format!("#{id} · {d} · {st} (Telat: {late} mnt)"),
                });
            }
        }
        "production_records" => {
            let rows = db::query!(
                "SELECT id, TO_CHAR(record_date, 'YYYY-MM-DD') AS d, actual_output, rework_qty
                 FROM production_records WHERE employee_id = {target_emp_id}
                 ORDER BY record_date DESC LIMIT 15"
            )
            .select()
            .await?;
            for r in rows {
                let id: i64 = r.try_get("id")?;
                let d: String = r.try_get("d")?;
                let qty: i32 = r.try_get("actual_output")?;
                let rwk: i32 = r.try_get("rework_qty")?;
                out.push(SourceRecordOption {
                    id,
                    label: format!("#{id} · {d} · Output: {qty} pcs (Rework: {rwk})"),
                });
            }
        }
        "qc_inspections" => {
            let rows = db::query!(
                "SELECT id, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS d, inspection_qty, passed_first_pass_qty
                 FROM qc_inspections WHERE employee_id = {target_emp_id}
                 ORDER BY inspection_date DESC LIMIT 15"
            )
            .select()
            .await?;
            for r in rows {
                let id: i64 = r.try_get("id")?;
                let d: String = r.try_get("d")?;
                let qty: i32 = r.try_get("inspection_qty")?;
                let fpy: i32 = r.try_get("passed_first_pass_qty")?;
                out.push(SourceRecordOption {
                    id,
                    label: format!("#{id} · {d} · Qty: {qty} (FPY: {fpy})"),
                });
            }
        }
        "safety_violations" => {
            let rows = db::query!(
                "SELECT id, TO_CHAR(violation_date, 'YYYY-MM-DD') AS d, severity, status
                 FROM safety_violations WHERE employee_id = {target_emp_id}
                 ORDER BY violation_date DESC LIMIT 15"
            )
            .select()
            .await?;
            for r in rows {
                let id: i64 = r.try_get("id")?;
                let d: String = r.try_get("d")?;
                let sev: String = r.try_get("severity")?;
                let st: String = r.try_get("status")?;
                out.push(SourceRecordOption {
                    id,
                    label: format!("#{id} · {d} · {sev} ({st})"),
                });
            }
        }
        _ => {}
    }

    Ok(Json(out))
}

pub async fn submit_correction(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("corrections.submit").await?;
    let form: SubmitCorrectionInput = request.validate().await?;

    let scope_view_all = user.can("corrections.view-any").await? || user.can("corrections.approve").await?;
    let employee_id = if !scope_view_all {
        match user.employee_id {
            Some(eid) => eid,
            None => invalid!(employee_id => "Akun Anda belum tertaut ke profil karyawan."),
        }
    } else {
        form.employee_id
    };

    let bytes = form.evidence_file.bytes().await?;
    let filename = form.evidence_file.client_name().to_string();
    let mime = form
        .evidence_file
        .content_type()
        .unwrap_or("application/octet-stream")
        .to_string();

    let (_cid, req_num) = governance::submit_correction(
        SubmitCorrectionPayload {
            requested_by: user.id,
            employee_id,
            assessment_period_id: form.assessment_period_id,
            target_table: &form.target_table,
            target_record_id: form.target_record_id,
            field_name: &form.field_name,
            field_value: &form.field_value,
            reason: &form.reason,
            evidence_bytes: &bytes,
            evidence_filename: &filename,
            evidence_mime: &mime,
        },
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        format!("Permintaan koreksi {req_num} berhasil diajukan ke Tahap 1 (HRD Manager)."),
    )?;
    Ok(Redirect::back())
}

pub async fn approve_correction(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    let form: ReviewCorrectionInput = request.validate().await?;
    let outcome = governance::approve_correction_step(id, &form.notes, &user, Some(&request)).await?;

    let msg = if outcome.status == "approved_applied" {
        format!(
            "Koreksi {} disetujui final dan diterapkan ke transaksi sumber.",
            outcome.request_number
        )
    } else {
        format!(
            "Tahap 1 koreksi {} disetujui dan diteruskan ke Tahap 2 (Manajemen).",
            outcome.request_number
        )
    };
    inertia::flash("toast", msg)?;
    Ok(Redirect::back())
}

pub async fn reject_correction(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    let form: ReviewCorrectionInput = request.validate().await?;
    let req_num = governance::reject_correction_step(id, &form.notes, &user, Some(&request)).await?;
    inertia::flash(
        "toast",
        format!("Permintaan koreksi {req_num} ditolak dan dicatat di Jejak Audit."),
    )?;
    Ok(Redirect::back())
}

pub async fn download_evidence(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Response> {
    let row = db::query!(
        "SELECT ea.attachable_type, ea.attachable_id, ea.file_path, ea.original_filename
         FROM evidence_attachments ea WHERE ea.id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let can_view_any = user.can("corrections.view-any").await?
        || user.can("corrections.approve").await?
        || user.has_role(ROLE_SUPER_ADMIN).await?;
    let mut is_owner = false;

    let att_type: String = row.try_get("attachable_type")?;
    let att_id: i64 = row.try_get("attachable_id")?;
    if att_type == AUDITABLE_CORRECTION {
        let req_by: Option<i64> =
            db::query!("SELECT requested_by FROM correction_requests WHERE id = {att_id} LIMIT 1")
                .scalar()
                .await?;
        is_owner = req_by == Some(user.id);
    }

    if !can_view_any && !is_owner {
        return Err(laravel::abort(403));
    }

    let file_path: String = row.try_get("file_path")?;
    let original_filename: String = row.try_get("original_filename")?;

    storage_compat::download_private_response(&file_path, &original_filename).await
}

#[laravel::query]
pub struct AnomalyQuery {
    pub period_id: Option<i64>,
    pub status: Option<String>,
    pub severity: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ScanAnomaliesInput {
    #[validate(required, min_value(1))]
    period_id: i64,
}

#[laravel::input]
#[validate(authenticated)]
pub struct ResolveAnomalyInput {
    #[validate(required)]
    new_status: String,
    #[validate(required, min_length(5), max_length(500))]
    resolution_notes: String,
}

#[derive(Serialize)]
struct AnomalyPeriodOption {
    id: i64,
    code: String,
    name: String,
    start_date: String,
    end_date: String,
}

#[derive(Serialize)]
struct AnomalyAlertRow {
    id: i64,
    assessment_period_id: i64,
    period_code: String,
    employee_id: i64,
    employee_code: String,
    employee_name: String,
    department_name: String,
    anomaly_type: String,
    severity: String,
    summary: String,
    details: Value,
    status: String,
    resolution_notes: Option<String>,
    resolved_by_name: Option<String>,
    resolved_at: Option<String>,
    created_at: String,
}

pub async fn anomalies_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<AnomalyQuery>,
) -> laravel::Result<Page> {
    user.require_permission("anomalies.view").await?;
    let can_resolve = user.can("anomalies.resolve").await?;

    let p_rows = db::query!(
        "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str
         FROM assessment_periods
         ORDER BY end_date DESC, id DESC"
    )
    .select()
    .await?;
    let mut periods = Vec::with_capacity(p_rows.len());
    for r in p_rows {
        periods.push(AnomalyPeriodOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            start_date: r.try_get("s_str")?,
            end_date: r.try_get("e_str")?,
        });
    }

    let selected_period_id = query
        .period_id
        .and_then(|id| periods.iter().any(|p| p.id == id).then_some(id))
        .or_else(|| periods.first().map(|p| p.id));

    let status_f = query
        .status
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);
    let sev_f = query
        .severity
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_string);

    let alert_rows = db::query!(
        "SELECT aa.id, aa.assessment_period_id, ap.code AS period_code,
                aa.employee_id, e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name,
                aa.anomaly_type, aa.severity, aa.summary,
                CAST(aa.details_json AS text) AS details_str,
                aa.status, aa.resolution_notes, u.name AS resolver_name,
                TO_CHAR(aa.resolved_at, 'YYYY-MM-DD HH24:MI') AS res_at,
                TO_CHAR(aa.created_at, 'YYYY-MM-DD HH24:MI') AS cr_at
         FROM anomaly_alerts aa
         INNER JOIN assessment_periods ap ON ap.id = aa.assessment_period_id
         INNER JOIN employees e ON e.id = aa.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN users u ON u.id = aa.resolved_by
         WHERE (CAST({selected_period_id} AS bigint) IS NULL OR aa.assessment_period_id = CAST({selected_period_id} AS bigint))
           AND (CAST({status_f} AS text) IS NULL OR aa.status = CAST({status_f} AS text))
           AND (CAST({sev_f} AS text) IS NULL OR aa.severity = CAST({sev_f} AS text))
         ORDER BY CASE aa.severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END,
                  aa.created_at DESC, aa.id DESC
         LIMIT 100"
    )
    .select()
    .await?;

    let mut alerts = Vec::with_capacity(alert_rows.len());
    for r in alert_rows {
        let details_str: String = r.try_get("details_str")?;
        let details: Value = serde_json::from_str(&details_str).unwrap_or_else(|_| serde_json::json!({}));
        alerts.push(AnomalyAlertRow {
            id: r.try_get("id")?,
            assessment_period_id: r.try_get("assessment_period_id")?,
            period_code: r.try_get("period_code")?,
            employee_id: r.try_get("employee_id")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            department_name: r.try_get("dept_name")?,
            anomaly_type: r.try_get("anomaly_type")?,
            severity: r.try_get("severity")?,
            summary: r.try_get("summary")?,
            details,
            status: r.try_get("status")?,
            resolution_notes: r.try_get("resolution_notes")?,
            resolved_by_name: r.try_get("resolver_name")?,
            resolved_at: r.try_get("res_at")?,
            created_at: r.try_get("cr_at")?,
        });
    }

    let base_rows = db::query!(
        "SELECT status, severity FROM anomaly_alerts
         WHERE (CAST({selected_period_id} AS bigint) IS NULL OR assessment_period_id = CAST({selected_period_id} AS bigint))"
    )
    .select()
    .await?;
    let (mut open_cnt, mut inv_cnt, mut res_cnt, mut hc_cnt) = (0usize, 0usize, 0usize, 0usize);
    for r in base_rows {
        let st: String = r.try_get("status")?;
        let sv: String = r.try_get("severity")?;
        match st.as_str() {
            "open" => {
                open_cnt += 1;
                if matches!(sv.as_str(), "high" | "critical") {
                    hc_cnt += 1;
                }
            }
            "investigating" => inv_cnt += 1,
            "resolved" | "dismissed" => res_cnt += 1,
            _ => {}
        }
    }

    let (mut snap_total, mut snap_intact, mut snap_corrupted) = (0usize, 0usize, 0usize);
    if let Some(pid) = selected_period_id {
        let checks = crate::scoring::engine::verify_snapshots_for_period(pid).await?;
        snap_total = checks.len();
        for (_, _, _, _, is_intact) in checks {
            if is_intact {
                snap_intact += 1;
            } else {
                snap_corrupted += 1;
            }
        }
    }

    Ok(inertia::render(
        "Governance/Anomalies",
        props! {
            canResolve => can_resolve,
            periods => periods,
            selectedPeriodId => selected_period_id,
            filters => props! {
                status => status_f,
                severity => sev_f,
            },
            alerts => alerts,
            stats => props! {
                open => open_cnt,
                investigating => inv_cnt,
                resolved => res_cnt,
                high_critical => hc_cnt,
            },
            snapshotHealth => props! {
                total => snap_total,
                intact => snap_intact,
                corrupted => snap_corrupted,
            },
        },
    ))
}

pub async fn scan_anomalies(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("anomalies.resolve").await?;
    let form: ScanAnomaliesInput = request.validate().await?;
    let summary = anomalies::run_reconciliation_scan(form.period_id, Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        format!(
            "Pemindaian selesai: {} anomali baru, {}/{} Snapshot SHA-256 utuh.",
            summary.alerts_created, summary.snapshots_intact, summary.snapshots_checked
        ),
    )?;
    Ok(Redirect::back())
}

pub async fn resolve_anomaly(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("anomalies.resolve").await?;
    let form: ResolveAnomalyInput = request.validate().await?;
    let Some(status) = AnomalyStatus::from_db(&form.new_status) else {
        invalid!(new_status => "Status resolusi tidak valid.");
    };
    if matches!(status, AnomalyStatus::Open) {
        invalid!(new_status => "Pilih status investigating, resolved, atau dismissed.");
    }
    anomalies::update_alert_status(id, status, &form.resolution_notes, Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        "Status anomali berhasil diperbarui dan dicatat di Jejak Audit.",
    )?;
    Ok(Redirect::back())
}
