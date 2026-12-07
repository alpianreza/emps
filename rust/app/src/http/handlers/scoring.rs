use std::collections::HashMap;

use laravel::auth::Authenticated;
use laravel::db;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::governance;
use crate::hrd::scoring::{format_e2, parse_e2, parse_e4, round2_from_e4};
use crate::http::handlers::op_common::{OP_PER_PAGE, fetch_org_options, parse_ymd};
use crate::models::User;
use crate::scoring::engine::{
    ScoringProgressSnapshot, calculate_employee_for_period, calculate_period_with_progress,
    get_active_period_progress_key, get_scoring_progress, start_period_calculation_async, verify_snapshot_row,
};
use crate::scoring::permanent::{
    PermanentRecSummary, RankFilters, evaluate_employee_for_period, generate_for_period, load_recommendation_by_id,
    rank_peers, record_management_decision,
};
use crate::scoring::{ManagementDecision, ScoreCategory, SystemRecommendation, format_opt_e2, historical};

#[laravel::query]
pub struct ScoringQuery {
    pub period_id: Option<i64>,
    pub department_id: Option<i64>,
    pub completeness: Option<String>,
    pub search: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    pub page: i64,
    pub detail: Option<i64>,
    pub snapshot_id: Option<i64>,
}

#[laravel::query]
pub struct HistoricalQuery {
    pub department_id: Option<i64>,
    pub trend: Option<String>,
    pub search: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    pub page: i64,
    pub detail: Option<i64>,
}

#[laravel::query]
pub struct PermanentRecQuery {
    pub period_id: Option<i64>,
    pub department_id: Option<i64>,
    pub system_rec: Option<String>,
    pub decision: Option<String>,
    pub search: Option<String>,
    #[default = 1]
    #[validate(min_value(1))]
    pub page: i64,
    pub detail: Option<i64>,
}

#[laravel::query]
pub struct RankingQuery {
    pub period_id: Option<i64>,
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub position_id: Option<i64>,
    pub tenure_band: Option<String>,
    pub basis: Option<String>,
    pub search: Option<String>,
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
pub struct CalculatePeriodInput {
    #[validate(required, min_value(1))]
    period_id: i64,
    #[validate(required, min_length(5), max_length(500))]
    reason: String,
    progress_key: Option<String>,
    async_mode: Option<bool>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct LockPeriodInput {
    #[validate(required, min_value(1))]
    period_id: i64,
    #[validate(required, min_length(8), max_length(1000))]
    reason: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct GeneratePermanentInput {
    #[validate(required, min_value(1))]
    period_id: i64,
}

#[laravel::input]
#[validate(authenticated)]
pub struct DecidePermanentInput {
    #[validate(required)]
    management_decision: String,
    decree_number: Option<String>,
    #[validate(required, min_length(8), max_length(1000))]
    decision_notes: String,
    #[serde(default)]
    execute_pkwtt_conversion: bool,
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
}

#[derive(Serialize)]
struct PositionOption {
    id: i64,
    department_id: i64,
    section_id: Option<i64>,
    name: String,
}

#[derive(Serialize)]
struct AssessmentResultListRow {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    section_name: Option<String>,
    position_name: String,
    profile_code: String,
    hrd_score: Option<String>,
    production_score: Option<String>,
    qc_score: Option<String>,
    ie_score: Option<String>,
    hse_score: Option<String>,
    five_s_score: Option<String>,
    final_score: Option<String>,
    completeness_status: String,
    score_category: &'static str,
    latest_snapshot_version: Option<i32>,
    latest_snapshot_hash: Option<String>,
    missing_sources: Value,
    source_weights: Value,
}

#[derive(Serialize)]
struct SnapshotDetailRow {
    id: i64,
    version_number: i32,
    calculation_run_id: String,
    completeness_status: String,
    final_score_snapshot: Option<String>,
    snapshot_hash: String,
    integrity_valid: bool,
    created_at: String,
    weights_snapshot_json: Value,
    formula_versions_json: Value,
    source_metrics_json: Value,
    indicator_breakdown_json: Value,
}

async fn load_periods() -> laravel::Result<Vec<PeriodRow>> {
    let rows = db::query!(
        "SELECT p.id, p.code, p.name, p.period_type,
                TO_CHAR(p.start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(p.end_date, 'YYYY-MM-DD') AS e_str,
                p.status,
                (SELECT COUNT(*) FROM assessment_results r WHERE r.assessment_period_id = p.id) AS res_cnt
         FROM assessment_periods p
         ORDER BY p.end_date DESC, p.id DESC"
    )
    .select()
    .await?;
    let mut out = Vec::with_capacity(rows.len());
    for r in rows {
        out.push(PeriodRow {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            period_type: r.try_get("period_type")?,
            start_date: r.try_get("s_str")?,
            end_date: r.try_get("e_str")?,
            status: r.try_get("status")?,
            results_count: r.try_get("res_cnt")?,
        });
    }
    Ok(out)
}

pub async fn scoring_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<ScoringQuery>,
) -> laravel::Result<Page> {
    user.require_permission("scoring.view").await?;
    let can_run = user.can("scoring.run").await?;
    let can_manage_periods = user.can("periods.manage").await?;
    let can_lock = user.can("periods.lock").await?;
    let can_unlock = user.can("periods.unlock").await?;

    let periods = load_periods().await?;
    let selected_idx = query.period_id.and_then(|pid| periods.iter().position(|p| p.id == pid));
    let selected_period_id = selected_idx
        .and_then(|i| periods.get(i).map(|p| p.id))
        .or_else(|| periods.first().map(|p| p.id));
    let selected_period_status =
        selected_period_id.and_then(|id| periods.iter().find(|p| p.id == id).map(|p| p.status.clone()));

    let (departments, _, _) = fetch_org_options().await?;
    let search_lower = query.search.as_deref().unwrap_or("").trim().to_ascii_lowercase();
    let comp_filter = query
        .completeness
        .as_deref()
        .filter(|s| matches!(*s, "complete" | "pending_assessment"));

    let mut filtered_rows: Vec<AssessmentResultListRow> = Vec::new();
    let mut complete_count = 0usize;
    let mut pending_count = 0usize;
    let mut sum_e4 = 0i128;
    let mut snapshots_count = 0i64;

    if let Some(sp_id) = selected_period_id {
        let dept_f = query.department_id;
        snapshots_count = db::query!(
            "SELECT COUNT(*)
             FROM assessment_snapshots sn
             INNER JOIN assessment_results r ON r.id = sn.assessment_result_id
             WHERE sn.assessment_period_id = {sp_id}
               AND (CAST({dept_f} AS bigint) IS NULL OR r.department_id_at_period = CAST({dept_f} AS bigint))"
        )
        .scalar()
        .await?
        .unwrap_or(0);

        let rows = db::query!(
            "SELECT r.id, r.employee_id, r.department_id_at_period,
                    e.employee_code, e.full_name,
                    COALESCE(d.name, '—') AS dept_name, s.name AS sec_name,
                    COALESCE(p.name, '—') AS pos_name, COALESCE(prof.code, '—') AS prof_code,
                    CAST(r.hrd_score AS text) AS s_hrd,
                    CAST(r.production_score AS text) AS s_prod,
                    CAST(r.qc_score AS text) AS s_qc,
                    CAST(r.ie_score AS text) AS s_ie,
                    CAST(r.hse_score AS text) AS s_hse,
                    CAST(r.five_s_score AS text) AS s_5s,
                    CAST(r.final_score AS text) AS s_final,
                    r.completeness_status,
                    COALESCE(CAST(r.missing_sources AS text), '[]') AS missing_json,
                    COALESCE(CAST(r.applied_weights_json AS text), '{{}}') AS weights_json,
                    (SELECT sn.version_number FROM assessment_snapshots sn
                     WHERE sn.assessment_result_id = r.id ORDER BY sn.version_number DESC LIMIT 1) AS snap_ver,
                    (SELECT sn.snapshot_hash FROM assessment_snapshots sn
                     WHERE sn.assessment_result_id = r.id ORDER BY sn.version_number DESC LIMIT 1) AS snap_hash
             FROM assessment_results r
             INNER JOIN employees e ON e.id = r.employee_id
             LEFT JOIN departments d ON d.id = r.department_id_at_period
             LEFT JOIN sections s ON s.id = r.section_id_at_period
             LEFT JOIN positions p ON p.id = r.position_id_at_period
             LEFT JOIN assessment_profiles prof ON prof.id = r.assessment_profile_id
             WHERE r.assessment_period_id = {sp_id}
             ORDER BY r.final_score DESC NULLS LAST, r.employee_id ASC"
        )
        .select()
        .await?;

        for r in rows {
            let dept_at_p: i64 = r.try_get("department_id_at_period")?;
            if let Some(df) = query.department_id
                && dept_at_p != df
            {
                continue;
            }

            let cs: String = r.try_get("completeness_status")?;
            let fs_opt: Option<String> = r.try_get("s_final")?;
            let is_comp = cs == "complete" && fs_opt.is_some();
            if is_comp {
                complete_count += 1;
                sum_e4 += parse_e4(fs_opt.as_deref().unwrap_or("0"));
            } else {
                pending_count += 1;
            }

            if let Some(cf) = comp_filter
                && cs != cf
            {
                continue;
            }
            let emp_code: String = r.try_get("employee_code")?;
            let full_name: String = r.try_get("full_name")?;
            if !search_lower.is_empty()
                && !emp_code.to_ascii_lowercase().contains(&search_lower)
                && !full_name.to_ascii_lowercase().contains(&search_lower)
            {
                continue;
            }

            let final_2dp = if is_comp {
                format_opt_e2(fs_opt.as_deref())
            } else {
                None
            };
            let cat = ScoreCategory::from_score(final_2dp.as_deref());
            let missing_v: Value =
                serde_json::from_str(&r.try_get::<String>("missing_json")?).unwrap_or_else(|_| json!([]));
            let weights_raw: Value =
                serde_json::from_str(&r.try_get::<String>("weights_json")?).unwrap_or_else(|_| json!({}));
            let mut source_weights_map = serde_json::Map::new();
            for k in ["hrd", "production", "qc", "ie", "hse", "five_s"] {
                if let Some(wp) = weights_raw
                    .get(k)
                    .and_then(|o| o.get("weight_pct"))
                    .and_then(|v| v.as_str())
                {
                    source_weights_map.insert(k.to_string(), Value::String(wp.to_string()));
                }
            }

            filtered_rows.push(AssessmentResultListRow {
                id: r.try_get("id")?,
                employee_id: r.try_get("employee_id")?,
                employee_code: emp_code,
                full_name,
                department_name: r.try_get("dept_name")?,
                section_name: r.try_get("sec_name")?,
                position_name: r.try_get("pos_name")?,
                profile_code: r.try_get("prof_code")?,
                hrd_score: format_opt_e2(r.try_get::<Option<String>>("s_hrd")?.as_deref()),
                production_score: format_opt_e2(r.try_get::<Option<String>>("s_prod")?.as_deref()),
                qc_score: format_opt_e2(r.try_get::<Option<String>>("s_qc")?.as_deref()),
                ie_score: format_opt_e2(r.try_get::<Option<String>>("s_ie")?.as_deref()),
                hse_score: format_opt_e2(r.try_get::<Option<String>>("s_hse")?.as_deref()),
                five_s_score: format_opt_e2(r.try_get::<Option<String>>("s_5s")?.as_deref()),
                final_score: final_2dp,
                completeness_status: cs,
                score_category: cat.short_label(),
                latest_snapshot_version: r.try_get("snap_ver")?,
                latest_snapshot_hash: r.try_get("snap_hash")?,
                missing_sources: missing_v,
                source_weights: Value::Object(source_weights_map),
            });
        }
    }

    let total = filtered_rows.len() as i64;
    let last_page = ((total + OP_PER_PAGE - 1) / OP_PER_PAGE).max(1);
    let cur_page = query.page.min(last_page).max(1);
    let offset = ((cur_page - 1) * OP_PER_PAGE) as usize;
    let paged_rows: Vec<AssessmentResultListRow> = filtered_rows
        .into_iter()
        .skip(offset)
        .take(OP_PER_PAGE as usize)
        .collect();

    let avg_final_score = if complete_count > 0 {
        Some(format_e2(round2_from_e4(sum_e4 / (complete_count as i128))))
    } else {
        None
    };

    let mut detail_snapshots: Vec<SnapshotDetailRow> = Vec::new();
    let mut detail_employee_name: Option<String> = None;
    let mut detail_missing_sources: Value = json!([]);
    if let Some(res_id) = query.detail {
        if let Some(meta_row) = db::query!(
            "SELECT CONCAT(e.full_name, ' (', e.employee_code, ')') AS emp_label,
                    COALESCE(CAST(r.missing_sources AS text), '[]') AS missing_json
             FROM assessment_results r INNER JOIN employees e ON e.id = r.employee_id
             WHERE r.id = {res_id} LIMIT 1"
        )
        .select_one()
        .await?
        {
            detail_employee_name = meta_row.try_get("emp_label")?;
            let m_raw: String = meta_row.try_get("missing_json")?;
            detail_missing_sources = serde_json::from_str(&m_raw).unwrap_or_else(|_| json!([]));
        }

        let snap_rows = db::query!(
            "SELECT id, version_number, calculation_run_id, completeness_status,
                    CAST(final_score_snapshot AS text) AS fs, snapshot_hash,
                    TO_CHAR(created_at AT TIME ZONE 'UTC' AT TIME ZONE 'Asia/Jakarta', 'YYYY-MM-DD HH24:MI:SS') || ' WIB' AS c_ts,
                    CAST(weights_snapshot_json AS text) AS w_json,
                    CAST(formula_versions_json AS text) AS f_json,
                    CAST(source_metrics_json AS text) AS m_json,
                    CAST(indicator_breakdown_json AS text) AS i_json
             FROM assessment_snapshots
             WHERE assessment_result_id = {res_id}
             ORDER BY version_number DESC, id DESC"
        )
        .select()
        .await?;

        for sr in snap_rows {
            let sid: i64 = sr.try_get("id")?;
            let ok = verify_snapshot_row(sid).await.unwrap_or(false);
            let parse_v = |col: &str, fallback: Value| -> Value {
                sr.try_get::<Option<String>>(col)
                    .ok()
                    .flatten()
                    .and_then(|s| serde_json::from_str(&s).ok())
                    .unwrap_or(fallback)
            };
            detail_snapshots.push(SnapshotDetailRow {
                id: sid,
                version_number: sr.try_get("version_number")?,
                calculation_run_id: sr.try_get("calculation_run_id")?,
                completeness_status: sr.try_get("completeness_status")?,
                final_score_snapshot: format_opt_e2(sr.try_get::<Option<String>>("fs")?.as_deref()),
                snapshot_hash: sr.try_get("snapshot_hash")?,
                integrity_valid: ok,
                created_at: sr.try_get::<Option<String>>("c_ts")?.unwrap_or_default(),
                weights_snapshot_json: parse_v("w_json", json!({})),
                formula_versions_json: parse_v("f_json", json!({})),
                source_metrics_json: parse_v("m_json", json!({})),
                indicator_breakdown_json: parse_v("i_json", json!({})),
            });
        }
    }

    Ok(inertia::render(
        "Scoring/Engine",
        props! {
            canRun => can_run,
            canManagePeriods => can_manage_periods,
            canLock => can_lock,
            canUnlock => can_unlock,
            periods => periods,
            selectedPeriodId => selected_period_id,
            selectedPeriodStatus => selected_period_status,
            departments => departments,
            filters => json!({
                "department_id": query.department_id,
                "completeness": query.completeness.unwrap_or_default(),
                "search": query.search.unwrap_or_default(),
            }),
            stats => json!({
                "complete_count": complete_count,
                "pending_count": pending_count,
                "avg_final_score": avg_final_score,
                "snapshots_count": snapshots_count,
            }),
            rows => paged_rows,
            page => cur_page,
            lastPage => last_page,
            total => total,
            detailResultId => query.detail,
            detailEmployeeName => detail_employee_name,
            detailMissingSources => detail_missing_sources,
            detailSnapshots => detail_snapshots,
            selectedSnapshotId => query.snapshot_id,
            activeProgressKey => selected_period_id.and_then(get_active_period_progress_key),
        },
    ))
}

pub async fn calculation_progress(
    Authenticated(user): Authenticated<User>,
    Params(key): Params<String>,
) -> laravel::Result<Json<Option<ScoringProgressSnapshot>>> {
    user.require_permission("scoring.view").await?;
    Ok(Json(get_scoring_progress(&key)))
}

pub async fn job_progress(
    Authenticated(_user): Authenticated<User>,
    Params(key): Params<String>,
) -> laravel::Result<Json<Option<ScoringProgressSnapshot>>> {
    Ok(Json(get_scoring_progress(&key)))
}

pub async fn create_period_action(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.manage").await?;
    let form: CreatePeriodInput = request.validate().await?;
    let s = parse_ymd(&form.start_date, "start_date")?;
    let e = parse_ymd(&form.end_date, "end_date")?;
    governance::create_period(
        &form.code,
        &form.name,
        &form.period_type,
        s,
        e,
        Some(user.id),
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Periode penilaian baru berhasil dibuat.")?;
    Ok(Redirect::back())
}

pub async fn calculate_period_action(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("scoring.run").await?;
    let form: CalculatePeriodInput = request.validate().await?;
    if form.async_mode.unwrap_or(false) {
        let (job_key, _already_running) = start_period_calculation_async(
            form.period_id,
            Some(user.id),
            form.reason,
            form.progress_key.unwrap_or_default(),
        )
        .await?;
        inertia::flash("scoringJobKey", job_key)?;
        return Ok(Redirect::back());
    }
    let summary = calculate_period_with_progress(
        form.period_id,
        Some(user.id),
        &form.reason,
        Some(&request),
        form.progress_key.as_deref(),
    )
    .await?;
    inertia::flash(
        "toast",
        format!(
            "Kalkulasi selesai ({} Complete, {} Pending Assessment · Run {}).",
            summary.complete_count, summary.pending_count, summary.run_id
        ),
    )?;
    Ok(Redirect::back())
}

pub async fn recalculate_result_action(
    Authenticated(user): Authenticated<User>,
    Params(result_id): Params<i64>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("scoring.run").await?;
    let row =
        db::query!("SELECT employee_id, assessment_period_id FROM assessment_results WHERE id = {result_id} LIMIT 1")
            .select_one()
            .await?
            .ok_or_else(|| laravel::abort(404))?;
    let eid: i64 = row.try_get("employee_id")?;
    let pid: i64 = row.try_get("assessment_period_id")?;
    let updated = calculate_employee_for_period(
        eid,
        pid,
        Some(user.id),
        true,
        "Rekalkulasi individu otomatis setelah pembaruan transaksi sumber.",
        Some(&request),
    )
    .await?;
    inertia::flash(
        "toast",
        format!(
            "Skor individu berhasil direkalkulasi (Snapshot v{}).",
            updated.snapshot_version
        ),
    )?;
    Ok(Redirect::back())
}

pub async fn lock_period_action(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.lock").await?;
    let form: LockPeriodInput = request.validate().await?;
    governance::lock_period(form.period_id, &form.reason, Some(user.id), Some(&request)).await?;
    inertia::flash("toast", "Periode dan seluruh transaksi operasionalnya resmi dikunci.")?;
    Ok(Redirect::back())
}

pub async fn unlock_period_action(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("periods.unlock").await?;
    let form: LockPeriodInput = request.validate().await?;
    governance::unlock_period(form.period_id, &form.reason, Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        "Periode dibuka kembali secara resmi dengan jejak audit Super Admin.",
    )?;
    Ok(Redirect::back())
}

#[derive(Serialize)]
struct HistoricalListRow {
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    position_name: String,
    years_count: usize,
    cumulative_score: Option<String>,
    trend_direction: String,
    trend_label: &'static str,
    weighting_scheme_label: String,
}

pub async fn historical_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<HistoricalQuery>,
) -> laravel::Result<Page> {
    user.require_permission("scoring.view").await?;
    let can_run = user.can("scoring.run").await?;
    let (departments, _, _) = fetch_org_options().await?;

    let hist_lookup = historical::load_historical_lookup().await?;
    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name, COALESCE(p.name, '—') AS pos_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL AND e.employment_status IN ('active', 'probation')
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    let search_lower = query.search.as_deref().unwrap_or("").trim().to_ascii_lowercase();
    let trend_filter = query
        .trend
        .as_deref()
        .filter(|s| matches!(*s, "improving" | "stable" | "declining" | "insufficient_data"));

    let settings = governance::load_settings().await?;
    let w_latest_e2 = i128::from(settings.historical_weight_latest_12m) * 100;
    let w_prev_e2 = i128::from(settings.historical_weight_prev_12m) * 100;
    let w_earlier_e2 = i128::from(settings.historical_weight_earlier) * 100;
    let norm2 = historical::compute_normalized_year_weights_e2(2, w_latest_e2, w_prev_e2, w_earlier_e2);
    let scheme_3plus = format!(
        "Standar 3+ Thn ({}% / {}% / {}%)",
        settings.historical_weight_latest_12m, settings.historical_weight_prev_12m, settings.historical_weight_earlier
    );
    let scheme_2yr = format!(
        "Normalisasi 2 Thn ({}% / {}%)",
        format_e2(norm2[1]),
        format_e2(norm2[0])
    );

    let mut with_history_count = 0usize;
    let mut multi_year_count = 0usize;
    let mut improving_count = 0usize;
    let mut cum_sum_e2 = 0i128;
    let mut cum_cnt = 0i128;
    let mut list: Vec<(i128, HistoricalListRow)> = Vec::new();

    for er in emp_rows {
        let dept_id: i64 = er.try_get("department_id")?;
        if let Some(df) = query.department_id
            && dept_id != df
        {
            continue;
        }
        let emp_code: String = er.try_get("employee_code")?;
        let full_name: String = er.try_get("full_name")?;
        if !search_lower.is_empty()
            && !emp_code.to_ascii_lowercase().contains(&search_lower)
            && !full_name.to_ascii_lowercase().contains(&search_lower)
        {
            continue;
        }

        let eid: i64 = er.try_get("id")?;
        let Some((ycnt, cum_opt, tr)) = hist_lookup.get(&eid).cloned() else {
            continue;
        };
        if ycnt == 0 {
            continue;
        }

        with_history_count += 1;
        if ycnt >= 3 {
            multi_year_count += 1;
        }
        if tr.as_str() == "improving" {
            improving_count += 1;
        }
        if let Some(ref c) = cum_opt {
            cum_sum_e2 += parse_e2(c);
            cum_cnt += 1;
        }

        if let Some(tf) = trend_filter
            && tr.as_str() != tf
        {
            continue;
        }

        let sort_e2 = cum_opt.as_deref().map_or(0, parse_e2);
        let scheme = if ycnt >= 3 {
            scheme_3plus.clone()
        } else if ycnt == 2 {
            scheme_2yr.clone()
        } else {
            "Normalisasi 1 Thn (100%)".to_string()
        };

        list.push((
            sort_e2,
            HistoricalListRow {
                employee_id: eid,
                employee_code: emp_code,
                full_name,
                department_name: er.try_get("dept_name")?,
                position_name: er.try_get("pos_name")?,
                years_count: ycnt,
                cumulative_score: cum_opt,
                trend_direction: tr.as_str().to_string(),
                trend_label: tr.label(),
                weighting_scheme_label: scheme,
            },
        ));
    }
    list.sort_by_key(|(s, _)| std::cmp::Reverse(*s));

    let total = list.len() as i64;
    let last_page = ((total + OP_PER_PAGE - 1) / OP_PER_PAGE).max(1);
    let cur_page = query.page.min(last_page).max(1);
    let offset = ((cur_page - 1) * OP_PER_PAGE) as usize;
    let paged: Vec<HistoricalListRow> = list
        .into_iter()
        .map(|(_, row)| row)
        .skip(offset)
        .take(OP_PER_PAGE as usize)
        .collect();

    let avg_cumulative = if cum_cnt > 0 {
        Some(format_e2(round2_from_e4((cum_sum_e2 * 100) / cum_cnt)))
    } else {
        None
    };

    let (detail_summary, detail_employee_name) = if let Some(eid) = query.detail {
        let name_opt: Option<String> =
            db::query!("SELECT CONCAT(full_name, ' (', employee_code, ')') FROM employees WHERE id = {eid} LIMIT 1")
                .scalar()
                .await?;
        (Some(historical::get_employee_historical_summary(eid).await?), name_opt)
    } else {
        (None, None)
    };

    Ok(inertia::render(
        "Scoring/Historical",
        props! {
            canRun => can_run,
            departments => departments,
            filters => json!({
                "department_id": query.department_id,
                "trend": query.trend.unwrap_or_default(),
                "search": query.search.unwrap_or_default(),
            }),
            stats => json!({
                "with_history_count": with_history_count,
                "multi_year_3plus": multi_year_count,
                "improving_count": improving_count,
                "avg_cumulative": avg_cumulative,
            }),
            rows => paged,
            page => cur_page,
            lastPage => last_page,
            total => total,
            detailEmployeeId => query.detail,
            detailEmployeeName => detail_employee_name,
            detailSummary => detail_summary,
        },
    ))
}

pub async fn sync_historical_action(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("scoring.run").await?;
    let summary = historical::sync_all_employees(Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        format!(
            "Histori multi-tahun disinkronkan ({} karyawan memiliki data historis, {} multi-tahun).",
            summary.with_history_count, summary.multi_year_count
        ),
    )?;
    Ok(Redirect::back())
}

pub async fn permanent_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<PermanentRecQuery>,
) -> laravel::Result<Page> {
    user.require_permission("kartap.view").await?;
    let can_review = user.can("kartap.review").await?;
    let can_decide = user.can("kartap.decide").await?;

    let periods = load_periods().await?;
    let selected_period_id = query
        .period_id
        .and_then(|id| periods.iter().any(|p| p.id == id).then_some(id))
        .or_else(|| periods.first().map(|p| p.id));
    let (departments, _, _) = fetch_org_options().await?;

    let search_lower = query.search.as_deref().unwrap_or("").trim().to_ascii_lowercase();

    let mut recs: Vec<PermanentRecSummary> = Vec::new();
    let mut eligible_cnt = 0usize;
    let mut blocked_cnt = 0usize;
    let mut approved_cnt = 0usize;

    if let Some(pid) = selected_period_id {
        let rows = db::query!(
            "SELECT kr.id, kr.employee_id, kr.assessment_period_id,
                    e.department_id, e.employee_code, e.full_name, e.employment_type,
                    COALESCE(d.name, '—') AS dept_name, s.name AS sec_name, COALESCE(p.name, '—') AS pos_name,
                    CAST(kr.latest_period_score AS text) AS lat_str,
                    CAST(kr.cumulative_score AS text) AS cum_str,
                    kr.years_evaluated, kr.tenure_months, kr.score_category,
                    kr.is_data_complete, kr.eligibility_passed,
                    COALESCE(CAST(kr.eligibility_checks_json AS text), '[]') AS checks_json,
                    kr.system_recommendation, kr.management_decision,
                    kr.decree_number, kr.decision_notes
             FROM kartap_recommendations kr
             INNER JOIN employees e ON e.id = kr.employee_id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN sections s ON s.id = e.section_id
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE kr.assessment_period_id = {pid}
             ORDER BY kr.eligibility_passed DESC, kr.cumulative_score DESC NULLS LAST, e.employee_code ASC"
        )
        .select()
        .await?;

        for r in rows {
            let dept_id: i64 = r.try_get("department_id")?;
            if let Some(df) = query.department_id
                && dept_id != df
            {
                continue;
            }
            let emp_code: String = r.try_get("employee_code")?;
            let full_name: String = r.try_get("full_name")?;
            if !search_lower.is_empty()
                && !emp_code.to_ascii_lowercase().contains(&search_lower)
                && !full_name.to_ascii_lowercase().contains(&search_lower)
            {
                continue;
            }
            let sys_r: String = r.try_get("system_recommendation")?;
            if let Some(ref sf) = query.system_rec
                && !sf.is_empty()
                && &sys_r != sf
            {
                continue;
            }
            let m_dec: String = r.try_get("management_decision")?;
            if let Some(ref mf) = query.decision
                && !mf.is_empty()
                && &m_dec != mf
            {
                continue;
            }

            let score_cat = ScoreCategory::from_db(&r.try_get::<String>("score_category")?);
            let sys_rec = SystemRecommendation::from_db(&sys_r);
            let mgmt_dec = ManagementDecision::from_db(&m_dec).unwrap_or(ManagementDecision::Pending);
            let checks: Value =
                serde_json::from_str(&r.try_get::<String>("checks_json")?).unwrap_or_else(|_| json!([]));
            let is_complete: bool = r.try_get("is_data_complete")?;
            let elig_passed: bool = r.try_get("eligibility_passed")?;

            if elig_passed {
                eligible_cnt += 1;
            }
            if !is_complete {
                blocked_cnt += 1;
            }
            if mgmt_dec == ManagementDecision::ApprovedPermanent {
                approved_cnt += 1;
            }

            recs.push(PermanentRecSummary {
                id: r.try_get("id")?,
                employee_id: r.try_get("employee_id")?,
                assessment_period_id: r.try_get("assessment_period_id")?,
                employee_code: emp_code,
                full_name,
                department_name: r.try_get("dept_name")?,
                section_name: r.try_get("sec_name")?,
                position_name: r.try_get("pos_name")?,
                employment_type: r.try_get("employment_type")?,
                latest_period_score: r.try_get::<Option<String>>("lat_str")?.map(|s| format_e2(parse_e2(&s))),
                cumulative_score: r.try_get::<Option<String>>("cum_str")?.map(|s| format_e2(parse_e2(&s))),
                years_evaluated: r.try_get("years_evaluated")?,
                tenure_months: r.try_get("tenure_months")?,
                score_category: score_cat,
                score_category_label: score_cat.label(),
                is_data_complete: is_complete,
                eligibility_passed: elig_passed,
                eligibility_checks: checks,
                system_recommendation: sys_rec,
                system_recommendation_label: sys_rec.label(),
                system_recommendation_short: sys_rec.short_label(),
                management_decision: mgmt_dec,
                management_decision_label: mgmt_dec.label(),
                management_decision_short: mgmt_dec.short_label(),
                decree_number: r.try_get("decree_number")?,
                decision_notes: r.try_get("decision_notes")?,
            });
        }
    }

    let total_filtered = recs.len() as i64;
    let last_page = ((total_filtered + OP_PER_PAGE - 1) / OP_PER_PAGE).max(1);
    let cur_page = query.page.min(last_page).max(1);
    let offset = ((cur_page - 1) * OP_PER_PAGE) as usize;
    let paged_recs: Vec<PermanentRecSummary> = recs.into_iter().skip(offset).take(OP_PER_PAGE as usize).collect();

    let detail_rec = if let Some(did) = query.detail {
        Some(load_recommendation_by_id(did).await?)
    } else {
        None
    };

    Ok(inertia::render(
        "Scoring/PermanentRecommendations",
        props! {
            canReview => can_review,
            canDecide => can_decide,
            periods => periods,
            selectedPeriodId => selected_period_id,
            departments => departments,
            filters => json!({
                "department_id": query.department_id,
                "system_rec": query.system_rec.unwrap_or_default(),
                "decision": query.decision.unwrap_or_default(),
                "search": query.search.unwrap_or_default(),
            }),
            stats => json!({
                "total": total_filtered,
                "eligible": eligible_cnt,
                "blocked": blocked_cnt,
                "approved": approved_cnt,
            }),
            rows => paged_recs,
            page => cur_page,
            lastPage => last_page,
            total => total_filtered,
            detailRec => detail_rec,
        },
    ))
}

pub async fn generate_permanent_action(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kartap.review").await?;
    let form: GeneratePermanentInput = request.validate().await?;
    let summary = generate_for_period(form.period_id, Some(user.id), Some(&request)).await?;
    inertia::flash(
        "toast",
        format!(
            "Evaluasi kelayakan selesai ({} layak PKWTT, {} diblokir data belum lengkap).",
            summary.eligible_count, summary.blocked_count
        ),
    )?;
    Ok(Redirect::back())
}

pub async fn decide_permanent_action(
    Authenticated(user): Authenticated<User>,
    Params(rec_id): Params<i64>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kartap.decide").await?;
    let form: DecidePermanentInput = request.validate().await?;
    let Some(decision) = ManagementDecision::from_db(&form.management_decision) else {
        invalid!(management_decision => "Pilihan keputusan manajemen tidak valid.");
    };
    let updated = record_management_decision(
        rec_id,
        decision,
        &form.decision_notes,
        form.decree_number.as_deref(),
        form.execute_pkwtt_conversion,
        Some(user.id),
        Some(&request),
    )
    .await?;
    inertia::flash(
        "toast",
        format!(
            "Keputusan resmi {} ({}) berhasil disimpan.",
            updated.full_name, updated.management_decision_short
        ),
    )?;
    Ok(Redirect::back())
}

pub async fn ranking_index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<RankingQuery>,
) -> laravel::Result<Page> {
    user.require_permission("ranking.view").await?;
    let periods = load_periods().await?;
    let selected_period_id = query
        .period_id
        .and_then(|id| periods.iter().any(|p| p.id == id).then_some(id))
        .or_else(|| periods.first().map(|p| p.id));

    let (departments, sections, _) = fetch_org_options().await?;
    let pos_rows = db::query!(
        "SELECT p.id, p.department_id, p.section_id, p.name
         FROM positions p
         INNER JOIN departments d ON d.id = p.department_id AND d.is_active = true
         WHERE p.is_active = true
           AND EXISTS (
               SELECT 1 FROM employees e
               WHERE e.department_id = d.id
                 AND e.deleted_at IS NULL
                 AND e.employment_status IN ('active', 'probation')
           )
         ORDER BY p.name ASC"
    )
    .select()
    .await?;
    let mut positions = Vec::with_capacity(pos_rows.len());
    for pr in pos_rows {
        positions.push(PositionOption {
            id: pr.try_get("id")?,
            department_id: pr.try_get("department_id")?,
            section_id: pr.try_get("section_id")?,
            name: pr.try_get("name")?,
        });
    }

    let basis = if query.basis.as_deref() == Some("period") {
        "period".to_string()
    } else {
        "cumulative".to_string()
    };

    let ranking = if let Some(pid) = selected_period_id {
        Some(
            rank_peers(
                pid,
                RankFilters {
                    department_id: query.department_id,
                    section_id: query.section_id,
                    position_id: query.position_id,
                    tenure_band: query.tenure_band.clone(),
                    basis: basis.clone(),
                    search: query.search.clone().unwrap_or_default(),
                },
            )
            .await?,
        )
    } else {
        None
    };

    Ok(inertia::render(
        "Scoring/Ranking",
        props! {
            periods => periods,
            selectedPeriodId => selected_period_id,
            departments => departments,
            sections => sections,
            positions => positions,
            filters => json!({
                "department_id": query.department_id,
                "section_id": query.section_id,
                "position_id": query.position_id,
                "tenure_band": query.tenure_band.unwrap_or_default(),
                "basis": basis,
                "search": query.search.unwrap_or_default(),
            }),
            ranking => ranking,
        },
    ))
}

#[allow(dead_code)]
fn _unused_score_helper() {
    let _ = HashMap::<i64, i64>::new();
    let _ = evaluate_employee_for_period;
}
