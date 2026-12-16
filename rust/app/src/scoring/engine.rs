use std::collections::{BTreeMap, HashMap, HashSet};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Mutex, OnceLock};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{
    self as hrd_scoring, HrdEvaluation, format_e2, format_e4, parse_e2, parse_e4, round2_from_e4,
};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{ResolvedProfile, resolve_employee_profiles_at_batch, resolve_profile_for_employee};
use crate::operations::{self, ModuleEvaluation, five_s, hse, ie, production, qc};
use crate::scoring::{compute_snapshot_hash, format_opt_e2};

const AUDITABLE_PERIOD: &str = r"App\Modules\Scoring\Models\AssessmentPeriod";
const AUDITABLE_RESULT: &str = r"App\Modules\Scoring\Models\AssessmentResult";
const AUDITABLE_PROFILE: &str = r"App\Modules\Kpi\Models\AssessmentProfile";
const RECALC_BATCH_SIZE: usize = 25;

static TOKEN_SEQ: AtomicU64 = AtomicU64::new(1);
static IN_FLIGHT_RECALC_KEYS: OnceLock<Mutex<HashSet<String>>> = OnceLock::new();
static IN_FLIGHT_RECALC_PROFILES: OnceLock<Mutex<HashSet<String>>> = OnceLock::new();
static SCORING_PROGRESS: OnceLock<Mutex<HashMap<String, ScoringProgressSnapshot>>> = OnceLock::new();
static RUNNING_PERIOD_SCORING: OnceLock<Mutex<HashMap<i64, String>>> = OnceLock::new();

#[derive(Clone, Debug, Serialize)]
pub struct ScoringProgressSnapshot {
    pub progress_key: String,
    pub total: usize,
    pub processed: usize,
    pub complete: usize,
    pub pending: usize,
    pub percent: u8,
    pub current_employee: Option<String>,
    pub status: String,
    pub message: String,
    #[serde(skip_serializing)]
    updated_at_epoch: i64,
}

fn progress_store() -> &'static Mutex<HashMap<String, ScoringProgressSnapshot>> {
    SCORING_PROGRESS.get_or_init(|| Mutex::new(HashMap::new()))
}

fn running_periods_store() -> &'static Mutex<HashMap<i64, String>> {
    RUNNING_PERIOD_SCORING.get_or_init(|| Mutex::new(HashMap::new()))
}

struct PeriodScoringGuard {
    period_id: i64,
    progress_key: String,
}

impl Drop for PeriodScoringGuard {
    fn drop(&mut self) {
        let mut guard = running_periods_store().lock().unwrap_or_else(|e| e.into_inner());
        if guard
            .get(&self.period_id)
            .map(|k| k == &self.progress_key)
            .unwrap_or(false)
        {
            guard.remove(&self.period_id);
        }
    }
}

pub fn get_active_period_progress_key(period_id: i64) -> Option<String> {
    let guard = running_periods_store().lock().unwrap_or_else(|e| e.into_inner());
    guard.get(&period_id).cloned()
}

fn update_scoring_progress(snap: ScoringProgressSnapshot) {
    let now = chrono::Utc::now().timestamp();
    let mut guard = progress_store().lock().unwrap_or_else(|e| e.into_inner());
    guard.retain(|_, v| now - v.updated_at_epoch <= 300);
    guard.insert(snap.progress_key.clone(), snap);
}

pub fn get_scoring_progress(key: &str) -> Option<ScoringProgressSnapshot> {
    let guard = progress_store().lock().unwrap_or_else(|e| e.into_inner());
    guard.get(key).cloned()
}

pub fn report_job_progress(
    progress_key: Option<&str>,
    percent: u8,
    processed: usize,
    total: usize,
    current_item: Option<String>,
    status: &str,
    message: impl Into<String>,
) {
    let Some(pkey) = progress_key.map(str::trim).filter(|k| !k.is_empty()) else {
        return;
    };
    update_scoring_progress(ScoringProgressSnapshot {
        progress_key: pkey.to_string(),
        total,
        processed,
        complete: 0,
        pending: 0,
        percent: percent.min(100),
        current_employee: current_item,
        status: status.to_string(),
        message: message.into(),
        updated_at_epoch: chrono::Utc::now().timestamp(),
    });
}

/// Validate period status synchronously and spawn batch scoring in a detached Tokio task so the
/// HTTP request returns immediately (never hits the 30-second HTTP timeout -> never 503).
/// Returns `(progress_key, already_running)`.
pub async fn start_period_calculation_async(
    period_id: i64,
    actor_id: Option<i64>,
    reason: String,
    progress_key: String,
) -> laravel::Result<(String, bool)> {
    let period = load_period(period_id).await?;
    if !matches!(period.status.as_str(), "open" | "reopened") {
        invalid!(
            period => format!(
                "Periode {} berstatus {} dan tidak dapat dikalkulasi ulang sebelum dibuka kembali secara resmi.",
                period.code, period.status
            )
        );
    }

    let key = if progress_key.trim().is_empty() {
        generate_run_id("PROG")
    } else {
        progress_key.trim().to_string()
    };

    {
        let mut running = running_periods_store().lock().unwrap_or_else(|e| e.into_inner());
        if let Some(existing_key) = running.get(&period_id) {
            return Ok((existing_key.clone(), true));
        }
        running.insert(period_id, key.clone());
    }

    update_scoring_progress(ScoringProgressSnapshot {
        progress_key: key.clone(),
        total: 0,
        processed: 0,
        complete: 0,
        pending: 0,
        percent: 0,
        current_employee: None,
        status: "running".to_string(),
        message: format!("Menyiapkan data batch periode {}...", period.code),
        updated_at_epoch: chrono::Utc::now().timestamp(),
    });

    let spawned_key = key.clone();
    laravel::task::spawn(async move {
        let _guard = PeriodScoringGuard {
            period_id,
            progress_key: spawned_key.clone(),
        };
        if let Err(err) = calculate_period_with_progress(period_id, actor_id, &reason, None, Some(&spawned_key)).await {
            let prev = get_scoring_progress(&spawned_key);
            update_scoring_progress(ScoringProgressSnapshot {
                progress_key: spawned_key,
                total: prev.as_ref().map(|p| p.total).unwrap_or(0),
                processed: prev.as_ref().map(|p| p.processed).unwrap_or(0),
                complete: prev.as_ref().map(|p| p.complete).unwrap_or(0),
                pending: prev.as_ref().map(|p| p.pending).unwrap_or(0),
                percent: prev.as_ref().map(|p| p.percent).unwrap_or(0),
                current_employee: prev.and_then(|p| p.current_employee),
                status: "error".to_string(),
                message: format!("Kalkulasi gagal: {err}"),
                updated_at_epoch: chrono::Utc::now().timestamp(),
            });
        }
    });

    Ok((key, false))
}

fn in_flight_keys() -> &'static Mutex<HashSet<String>> {
    IN_FLIGHT_RECALC_KEYS.get_or_init(|| Mutex::new(HashSet::new()))
}

fn in_flight_profiles() -> &'static Mutex<HashSet<String>> {
    IN_FLIGHT_RECALC_PROFILES.get_or_init(|| Mutex::new(HashSet::new()))
}

async fn scoped_profile_lock_key(profile_id: i64) -> String {
    let db_name: String = db::query!("SELECT current_database()")
        .scalar()
        .await
        .ok()
        .flatten()
        .unwrap_or_default();
    format!("{db_name}:{profile_id}")
}

struct RecalcExecutionGuard {
    flight_key: String,
    profile_key: String,
}

impl Drop for RecalcExecutionGuard {
    fn drop(&mut self) {
        let mut p_guard = in_flight_profiles().lock().unwrap_or_else(|e| e.into_inner());
        p_guard.remove(&self.profile_key);
        drop(p_guard);
        let mut k_guard = in_flight_keys().lock().unwrap_or_else(|e| e.into_inner());
        k_guard.remove(&self.flight_key);
    }
}

#[derive(Clone, Debug, Serialize)]
pub struct PeriodCalculationSummary {
    pub run_id: String,
    pub total_processed: usize,
    pub complete_count: usize,
    pub pending_count: usize,
}

#[derive(Clone, Debug, Serialize)]
pub struct CalculatedResultSummary {
    pub result_id: i64,
    pub employee_id: i64,
    pub assessment_period_id: i64,
    pub completeness_status: String,
    pub final_score: Option<String>,
    pub snapshot_version: i32,
    pub snapshot_hash: String,
}

#[derive(Clone)]
struct ResolvedWeightRow {
    weight_e2: i128,
    weight_pct: String,
    is_required: bool,
    version: i32,
}

struct PeriodInfo {
    id: i64,
    code: String,
    start_date: NaiveDate,
    end_date: NaiveDate,
    status: String,
}

async fn load_period(period_id: i64) -> laravel::Result<PeriodInfo> {
    let row = db::query!(
        "SELECT id, code, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str, status
         FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let s_str: String = row.try_get("s_str")?;
    let e_str: String = row.try_get("e_str")?;
    Ok(PeriodInfo {
        id: row.try_get("id")?,
        code: row.try_get("code")?,
        start_date: NaiveDate::parse_from_str(&s_str, "%Y-%m-%d").unwrap_or_default(),
        end_date: NaiveDate::parse_from_str(&e_str, "%Y-%m-%d").unwrap_or_default(),
        status: row.try_get("status")?,
    })
}

/// Resolve the single winning weight version for `(profile_id, target_date)` strictly by
/// `ORDER BY effective_date DESC, version DESC LIMIT 1`.
/// Never uses `MAX(version)` because a newer backdated version must NOT override a later effective_date.
pub async fn resolve_effective_weight_version(profile_id: i64, target_date: NaiveDate) -> laravel::Result<Option<i32>> {
    let d_str = target_date.format("%Y-%m-%d").to_string();
    let ver: Option<i32> = db::query!(
        "SELECT version
         FROM assessment_weights
         WHERE assessment_profile_id = {profile_id}
           AND effective_date <= CAST({d_str} AS date)
         ORDER BY effective_date DESC, version DESC
         LIMIT 1"
    )
    .scalar()
    .await?;
    Ok(ver)
}

async fn resolve_weights_map(
    profile: Option<&ResolvedProfile>,
    target_date: NaiveDate,
) -> laravel::Result<HashMap<&'static str, ResolvedWeightRow>> {
    let default_map = || {
        let mut map = HashMap::new();
        for src in AssessmentSource::ALL {
            let def_str = src.default_weight().to_string();
            map.insert(
                src.as_str(),
                ResolvedWeightRow {
                    weight_e2: parse_e2(&def_str),
                    weight_pct: def_str,
                    is_required: true,
                    version: 1,
                },
            );
        }
        map
    };

    let Some(prof) = profile else {
        return Ok(default_map());
    };

    let pid = prof.id;
    let Some(ver) = resolve_effective_weight_version(pid, target_date).await? else {
        return Ok(default_map());
    };

    let rows = db::query!(
        "SELECT source_module, CAST(weight_pct AS text) AS wp_str, is_required, version
         FROM assessment_weights
         WHERE assessment_profile_id = {pid} AND version = {ver}
         ORDER BY source_module ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        return Ok(default_map());
    }

    // Strict single-version map: never mix rows from different versions or default fallbacks.
    let mut map = HashMap::with_capacity(AssessmentSource::ALL.len());
    for src in AssessmentSource::ALL {
        map.insert(
            src.as_str(),
            ResolvedWeightRow {
                weight_e2: 0,
                weight_pct: "0.00".to_string(),
                is_required: false,
                version: ver,
            },
        );
    }

    for r in rows {
        let src_raw: String = r.try_get("source_module")?;
        if let Some(src) = AssessmentSource::from_db(&src_raw) {
            let wp_raw: String = r.try_get("wp_str")?;
            let w_e2 = parse_e2(&wp_raw);
            map.insert(
                src.as_str(),
                ResolvedWeightRow {
                    weight_e2: w_e2,
                    weight_pct: format_e2(w_e2),
                    is_required: r.try_get("is_required")?,
                    version: r.try_get("version")?,
                },
            );
        }
    }

    Ok(map)
}

async fn resolve_assignment_at(
    employee_id: i64,
    target_date: NaiveDate,
    fallback_dept: i64,
    fallback_sec: Option<i64>,
    fallback_pos: i64,
) -> laravel::Result<(i64, Option<i64>, i64)> {
    let d_str = target_date.format("%Y-%m-%d").to_string();
    let row = db::query!(
        "SELECT to_department_id, to_section_id, to_position_id
         FROM employee_movements
         WHERE employee_id = {employee_id}
           AND effective_date <= CAST({d_str} AS date)
           AND (end_date IS NULL OR end_date >= CAST({d_str} AS date))
         ORDER BY effective_date DESC, id DESC
         LIMIT 1"
    )
    .select_one()
    .await?;

    match row {
        Some(r) => Ok((
            r.try_get::<i64>("to_department_id")?,
            r.try_get::<Option<i64>>("to_section_id")?,
            r.try_get::<i64>("to_position_id")?,
        )),
        None => Ok((fallback_dept, fallback_sec, fallback_pos)),
    }
}

fn generate_run_id(prefix: &str) -> String {
    let now = chrono::Local::now();
    let seq = TOKEN_SEQ.fetch_add(1, Ordering::Relaxed) & 0xFFFF;
    let uniq = (now.timestamp_subsec_nanos() as u64 ^ (seq << 8)) & 0xFF_FFFF;
    format!("{prefix}-{}-{uniq:06X}", now.format("%Y%m%d%H%M%S"))
}

pub async fn calculate_period(
    period_id: i64,
    actor_id: Option<i64>,
    reason: &str,
    request: Option<&Request>,
) -> laravel::Result<PeriodCalculationSummary> {
    calculate_period_with_progress(period_id, actor_id, reason, request, None).await
}

struct BatchEvalCache {
    smv_enabled: bool,
    assignments: HashMap<i64, (i64, Option<i64>, i64)>,
    profiles: HashMap<i64, Option<ResolvedProfile>>,
    weights_by_profile: HashMap<Option<i64>, HashMap<&'static str, ResolvedWeightRow>>,
    hrd_evals: HashMap<i64, HrdEvaluation>,
    hrd_formulas_by_profile: HashMap<i64, Vec<(String, Value)>>,
}

async fn load_hrd_formulas_for_profile(profile_id: i64, end_str: &str) -> laravel::Result<Vec<(String, Value)>> {
    let hrd_inds = db::query!(
        "SELECT id, code, name FROM assessment_indicators
         WHERE assessment_profile_id = {profile_id} AND source_module = 'hrd' AND is_active = true
         ORDER BY id ASC"
    )
    .select()
    .await?;
    let mut out = Vec::with_capacity(hrd_inds.len());
    for r in hrd_inds {
        let ind_id: i64 = r.try_get("id")?;
        let code: String = r.try_get("code")?;
        let ind_name: String = r.try_get("name")?;
        let f_row = db::query!(
            "SELECT version, formula_type, formula_expression,
                    TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_str
             FROM assessment_formulas
             WHERE assessment_indicator_id = {ind_id}
               AND effective_date <= CAST({end_str} AS date)
             ORDER BY effective_date DESC, version DESC, id DESC
             LIMIT 1"
        )
        .select_one()
        .await?;
        if let Some(fr) = f_row {
            out.push((
                code,
                json!({
                    "indicator_name": ind_name,
                    "source_module": "hrd",
                    "version": fr.try_get::<i32>("version")?,
                    "formula_type": fr.try_get::<String>("formula_type")?,
                    "formula_expression": fr.try_get::<String>("formula_expression")?,
                    "effective_date": fr.try_get::<String>("eff_str")?,
                }),
            ));
        }
    }
    Ok(out)
}

pub async fn calculate_period_with_progress(
    period_id: i64,
    actor_id: Option<i64>,
    reason: &str,
    request: Option<&Request>,
    progress_key: Option<&str>,
) -> laravel::Result<PeriodCalculationSummary> {
    let period = load_period(period_id).await?;
    if !matches!(period.status.as_str(), "open" | "reopened") {
        invalid!(
            period => format!(
                "Periode {} berstatus {} dan tidak dapat dikalkulasi ulang sebelum dibuka kembali secara resmi.",
                period.code, period.status
            )
        );
    }

    let run_id = generate_run_id("RUN");
    let existing_count: i64 =
        db::query!("SELECT COUNT(*) FROM assessment_results WHERE assessment_period_id = {period_id}")
            .scalar()
            .await?
            .unwrap_or(0);
    let is_recalc = existing_count > 0;

    let end_str = period.end_date.format("%Y-%m-%d").to_string();
    let emp_rows = db::query!(
        "SELECT id, employee_code, full_name, department_id, section_id, position_id
         FROM employees
         WHERE deleted_at IS NULL
           AND employment_status IN ('active', 'probation')
           AND join_date <= CAST({end_str} AS date)
         ORDER BY employee_code ASC"
    )
    .select()
    .await?;

    let total_emps = emp_rows.len();
    if let Some(pkey) = progress_key.filter(|k| !k.trim().is_empty()) {
        update_scoring_progress(ScoringProgressSnapshot {
            progress_key: pkey.to_string(),
            total: total_emps,
            processed: 0,
            complete: 0,
            pending: 0,
            percent: 0,
            current_employee: None,
            status: "running".to_string(),
            message: format!(
                "Menyiapkan data HRD, penugasan & profil KPI untuk {total_emps} karyawan periode {}...",
                period.code
            ),
            updated_at_epoch: chrono::Utc::now().timestamp(),
        });
    }

    // Batch pre-load: eliminates ~25,000+ redundant per-employee SQL queries across 1,000+ staff.
    let mut emp_ids = Vec::with_capacity(total_emps);
    let mut assignments: HashMap<i64, (i64, Option<i64>, i64)> = HashMap::with_capacity(total_emps);
    for er in &emp_rows {
        let eid: i64 = er.try_get("id")?;
        emp_ids.push(eid);
        assignments.insert(
            eid,
            (
                er.try_get("department_id")?,
                er.try_get("section_id")?,
                er.try_get("position_id")?,
            ),
        );
    }

    if !emp_ids.is_empty() {
        let ids_json = serde_json::to_string(&emp_ids)?;
        let mov_rows = db::query!(
            "SELECT DISTINCT ON (employee_id)
                    employee_id, to_department_id, to_section_id, to_position_id
             FROM employee_movements
             WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
               AND effective_date <= CAST({end_str} AS date)
               AND (end_date IS NULL OR end_date >= CAST({end_str} AS date))
             ORDER BY employee_id, effective_date DESC, id DESC"
        )
        .select()
        .await?;
        for mr in mov_rows {
            let eid: i64 = mr.try_get("employee_id")?;
            assignments.insert(
                eid,
                (
                    mr.try_get("to_department_id")?,
                    mr.try_get("to_section_id")?,
                    mr.try_get("to_position_id")?,
                ),
            );
        }
    }

    let (smv_enabled, profiles, hrd_evals) = tokio::try_join!(
        governance::is_smv_enabled(),
        resolve_employee_profiles_at_batch(&emp_ids, period.end_date),
        hrd_scoring::evaluate_employees_batch(&emp_ids, period.start_date, period.end_date),
    )?;

    let mut weights_by_profile: HashMap<Option<i64>, HashMap<&'static str, ResolvedWeightRow>> = HashMap::new();
    let mut hrd_formulas_by_profile: HashMap<i64, Vec<(String, Value)>> = HashMap::new();
    let mut unique_profiles: HashMap<Option<i64>, Option<ResolvedProfile>> = HashMap::new();
    for prof_opt in profiles.values() {
        let pid_opt = prof_opt.as_ref().map(|p| p.id);
        unique_profiles.entry(pid_opt).or_insert_with(|| prof_opt.clone());
    }
    for (pid_opt, prof_opt) in unique_profiles {
        let w_map = resolve_weights_map(prof_opt.as_ref(), period.end_date).await?;
        weights_by_profile.insert(pid_opt, w_map);
        if let Some(pid) = pid_opt {
            let formulas = load_hrd_formulas_for_profile(pid, &end_str).await?;
            hrd_formulas_by_profile.insert(pid, formulas);
        }
    }

    let batch_cache = BatchEvalCache {
        smv_enabled,
        assignments,
        profiles,
        weights_by_profile,
        hrd_evals,
        hrd_formulas_by_profile,
    };

    let mut complete_count = 0usize;
    let mut pending_count = 0usize;

    for (idx, er) in emp_rows.iter().enumerate() {
        let eid: i64 = er.try_get("id")?;
        let ecode: String = er.try_get("employee_code")?;
        let ename: String = er.try_get("full_name")?;

        let step = calculate_employee_with_period(
            eid,
            &period,
            &run_id,
            actor_id,
            false,
            "Kalkulasi otomatis batch periode EPMS",
            None,
            Some(&batch_cache),
        )
        .await;

        let res = match step {
            Ok(r) => r,
            Err(err) => {
                if let Some(pkey) = progress_key.filter(|k| !k.trim().is_empty()) {
                    let processed = idx;
                    let pct = (processed * 100).checked_div(total_emps).map_or(0, |p| p.min(99) as u8);
                    update_scoring_progress(ScoringProgressSnapshot {
                        progress_key: pkey.to_string(),
                        total: total_emps,
                        processed,
                        complete: complete_count,
                        pending: pending_count,
                        percent: pct,
                        current_employee: Some(format!("{ename} ({ecode})")),
                        status: "error".to_string(),
                        message: format!("Kalkulasi terhenti pada {ename} ({ecode})."),
                        updated_at_epoch: chrono::Utc::now().timestamp(),
                    });
                }
                return Err(err);
            }
        };

        if res.completeness_status == "complete" {
            complete_count += 1;
        } else {
            pending_count += 1;
        }

        if let Some(pkey) = progress_key.filter(|k| !k.trim().is_empty()) {
            let processed = idx + 1;
            let pct = (processed * 100)
                .checked_div(total_emps)
                .map_or(99, |p| p.min(99) as u8);
            update_scoring_progress(ScoringProgressSnapshot {
                progress_key: pkey.to_string(),
                total: total_emps,
                processed,
                complete: complete_count,
                pending: pending_count,
                percent: pct,
                current_employee: Some(format!("{ename} ({ecode})")),
                status: "running".to_string(),
                message: format!("Memproses {processed} / {total_emps} karyawan..."),
                updated_at_epoch: chrono::Utc::now().timestamp(),
            });
        }
    }

    let new_v = json!({
        "calculation_run_id": run_id,
        "total_processed": emp_rows.len(),
        "complete_count": complete_count,
        "pending_count": pending_count,
    });
    audit::record(
        actor_id,
        if is_recalc {
            "scoring_period_recalculated"
        } else {
            "scoring_period_calculated"
        },
        AUDITABLE_PERIOD,
        Some(period_id),
        None,
        Some(&new_v),
        Some(reason),
        None,
        request,
    )
    .await?;

    if let Some(pkey) = progress_key.filter(|k| !k.trim().is_empty()) {
        update_scoring_progress(ScoringProgressSnapshot {
            progress_key: pkey.to_string(),
            total: total_emps,
            processed: total_emps,
            complete: complete_count,
            pending: pending_count,
            percent: 100,
            current_employee: None,
            status: "done".to_string(),
            message: format!(
                "Kalkulasi selesai ({complete_count} Complete, {pending_count} Pending Assessment · Run {run_id})."
            ),
            updated_at_epoch: chrono::Utc::now().timestamp(),
        });
    }

    Ok(PeriodCalculationSummary {
        run_id,
        total_processed: emp_rows.len(),
        complete_count,
        pending_count,
    })
}

pub async fn calculate_employee_for_period(
    employee_id: i64,
    period_id: i64,
    actor_id: Option<i64>,
    write_audit: bool,
    reason: &str,
    request: Option<&Request>,
) -> laravel::Result<CalculatedResultSummary> {
    let period = load_period(period_id).await?;
    if !matches!(period.status.as_str(), "open" | "reopened") {
        invalid!(
            period => format!(
                "Periode {} sudah terkunci; tidak dapat menjalankan kalkulasi ulang.",
                period.code
            )
        );
    }
    let run_id = generate_run_id("RUN");
    calculate_employee_with_period(
        employee_id,
        &period,
        &run_id,
        actor_id,
        write_audit,
        reason,
        request,
        None,
    )
    .await
}

struct NormalizedModuleEval {
    is_complete: bool,
    total_score_4dp: Option<String>,
    missing_reasons: Vec<String>,
    metrics: Value,
    indicators: Value,
    executed_formulas: BTreeMap<String, Value>,
}

#[allow(clippy::too_many_arguments)]
async fn calculate_employee_with_period(
    employee_id: i64,
    period: &PeriodInfo,
    run_id: &str,
    actor_id: Option<i64>,
    write_audit: bool,
    reason: &str,
    request: Option<&Request>,
    batch_cache: Option<&BatchEvalCache>,
) -> laravel::Result<CalculatedResultSummary> {
    let (dept_at_period, sec_at_period, pos_at_period) = if let Some(cached) =
        batch_cache.and_then(|c| c.assignments.get(&employee_id).copied())
    {
        cached
    } else {
        let emp_row =
            db::query!("SELECT department_id, section_id, position_id FROM employees WHERE id = {employee_id} LIMIT 1")
                .select_one()
                .await?
                .ok_or_else(|| laravel::abort(404))?;
        resolve_assignment_at(
            employee_id,
            period.end_date,
            emp_row.try_get("department_id")?,
            emp_row.try_get("section_id")?,
            emp_row.try_get("position_id")?,
        )
        .await?
    };

    let profile: Option<ResolvedProfile> = if let Some(cached) = batch_cache.and_then(|c| c.profiles.get(&employee_id))
    {
        cached.clone()
    } else {
        resolve_profile_for_employee(employee_id, period.end_date).await?
    };

    let weights_map =
        if let Some(cached) = batch_cache.and_then(|c| c.weights_by_profile.get(&profile.as_ref().map(|p| p.id))) {
            cached.clone()
        } else {
            resolve_weights_map(profile.as_ref(), period.end_date).await?
        };

    // Skip HRD evaluation when HRD weight is 0% and not required (mirroring the 5 operational modules).
    let hrd_eval = if weights_map["hrd"].weight_e2 > 0 || weights_map["hrd"].is_required {
        let hrd_opt = if let Some(cached) = batch_cache.and_then(|c| c.hrd_evals.get(&employee_id)) {
            cached.clone()
        } else {
            hrd_scoring::evaluate_employee(employee_id, period.start_date, period.end_date)
                .await?
                .ok_or_else(|| laravel::abort(404))?
        };
        NormalizedModuleEval {
            is_complete: hrd_opt.is_complete,
            total_score_4dp: if hrd_opt.is_complete {
                hrd_opt.total_score.as_deref().map(|s| format_e4(parse_e4(s)))
            } else {
                None
            },
            missing_reasons: hrd_opt.missing_reasons,
            metrics: serde_json::to_value(&hrd_opt.metrics).unwrap_or_else(|_| json!({})),
            indicators: serde_json::to_value(&hrd_opt.indicators).unwrap_or_else(|_| json!([])),
            executed_formulas: BTreeMap::new(),
        }
    } else {
        NormalizedModuleEval {
            is_complete: true,
            total_score_4dp: None,
            missing_reasons: Vec::new(),
            metrics: json!({ "not_evaluated": true }),
            indicators: json!([]),
            executed_formulas: BTreeMap::new(),
        }
    };

    let not_evaluated_op = || ModuleEvaluation {
        is_complete: true,
        status: "TIDAK DINILAI (0%)",
        total_score: None,
        missing_reasons: Vec::new(),
        indicators: Vec::new(),
        metrics: json!({ "not_evaluated": true }),
        profile_code: profile.as_ref().map(|p| p.code.clone()),
        profile_version: None,
        executed_formulas: BTreeMap::new(),
    };

    let (prod_ev, qc_ev, ie_ev, hse_ev, five_s_ev) = tokio::try_join!(
        async {
            if weights_map["production"].weight_e2 > 0 {
                production::evaluate(employee_id, period.start_date, period.end_date).await
            } else {
                Ok(not_evaluated_op())
            }
        },
        async {
            if weights_map["qc"].weight_e2 > 0 {
                qc::evaluate(employee_id, period.start_date, period.end_date).await
            } else {
                Ok(not_evaluated_op())
            }
        },
        async {
            if weights_map["ie"].weight_e2 > 0 {
                ie::evaluate(employee_id, period.start_date, period.end_date).await
            } else {
                Ok(not_evaluated_op())
            }
        },
        async {
            if weights_map["hse"].weight_e2 > 0 {
                hse::evaluate(employee_id, period.start_date, period.end_date).await
            } else {
                Ok(not_evaluated_op())
            }
        },
        async {
            if weights_map["five_s"].weight_e2 > 0 {
                five_s::evaluate(employee_id, period.start_date, period.end_date).await
            } else {
                Ok(not_evaluated_op())
            }
        },
    )?;

    let mut evals: HashMap<&'static str, NormalizedModuleEval> = HashMap::new();
    evals.insert("hrd", hrd_eval);

    let insert_op_eval =
        |map: &mut HashMap<&'static str, NormalizedModuleEval>, key: &'static str, ev: ModuleEvaluation| {
            map.insert(
                key,
                NormalizedModuleEval {
                    is_complete: ev.is_complete,
                    total_score_4dp: if ev.is_complete {
                        ev.total_score.as_deref().map(|s| format_e4(parse_e4(s)))
                    } else {
                        None
                    },
                    missing_reasons: ev.missing_reasons,
                    metrics: ev.metrics,
                    indicators: serde_json::to_value(&ev.indicators).unwrap_or_else(|_| json!([])),
                    executed_formulas: ev.executed_formulas,
                },
            );
        };

    insert_op_eval(&mut evals, "production", prod_ev);
    insert_op_eval(&mut evals, "qc", qc_ev);
    insert_op_eval(&mut evals, "ie", ie_ev);
    insert_op_eval(&mut evals, "hse", hse_ev);
    insert_op_eval(&mut evals, "five_s", five_s_ev);

    // 4. Strict Data Completeness & Weight Configuration Gate
    let mut missing_sources: Vec<Value> = Vec::new();
    let mut weighted_final_sum_e4: i128 = 0;
    let mut weights_snapshot = serde_json::Map::new();
    let mut source_metrics = serde_json::Map::new();
    let mut indicator_breakdown = serde_json::Map::new();

    if profile.is_none() {
        missing_sources.push(json!({
            "source": "kpi_profile",
            "label": "Profil KPI",
            "weight_pct": "0.00",
            "reasons": ["Profil KPI aktif tidak ditemukan untuk jabatan/departemen karyawan pada tanggal akhir periode; penilaian tidak menggunakan fallback diam-diam."],
        }));
    }

    let total_weight_e2: i128 = AssessmentSource::ALL
        .iter()
        .map(|s| weights_map[s.as_str()].weight_e2)
        .sum();
    let total_source_weight = format_e2(total_weight_e2);
    if total_weight_e2 != 10_000 {
        missing_sources.push(json!({
            "source": "weight_configuration",
            "label": "Konfigurasi Bobot Sumber",
            "weight_pct": total_source_weight,
            "reasons": [format!("Total bobot seluruh sumber penilaian adalah {total_source_weight}% (harus tepat 100.00%).")],
        }));
    }

    for src in AssessmentSource::ALL {
        let key = src.as_str();
        let w = &weights_map[key];
        let ev = &evals[key];
        let has_positive_weight = w.weight_e2 > 0;

        let contribution_str: Option<String> = if let Some(ref sc_str) = ev.total_score_4dp
            && has_positive_weight
        {
            let sc_e4 = parse_e4(sc_str);
            // Exact bcdiv(bcmul(score, weight_pct, 6), '100', 4) => truncation at 4 decimals!
            let contrib_e4 = (sc_e4 * w.weight_e2) / 10_000;
            weighted_final_sum_e4 += contrib_e4;
            Some(format_e4(contrib_e4))
        } else {
            None
        };

        if w.is_required && has_positive_weight && !ev.is_complete {
            missing_sources.push(json!({
                "source": key,
                "label": src.label(),
                "weight_pct": w.weight_pct,
                "reasons": ev.missing_reasons,
            }));
        } else if !w.is_required && has_positive_weight && !ev.is_complete {
            let mut reasons = vec![format!(
                "Konfigurasi opsional berbobot positif: sumber {} bertanda is_required=false namun berbobot {}% (>0%) dan data belum lengkap. Tanpa renormalisasi diam-diam, penilaian ditahan hingga data dilengkapi atau bobot opsional disetel 0%.",
                src.short_label(),
                w.weight_pct
            )];
            reasons.extend(ev.missing_reasons.clone());
            missing_sources.push(json!({
                "source": key,
                "label": src.label(),
                "weight_pct": w.weight_pct,
                "reasons": reasons,
            }));
        }

        weights_snapshot.insert(
            key.to_string(),
            json!({
                "label": src.label(),
                "weight_pct": w.weight_pct,
                "is_required": w.is_required,
                "version": w.version,
                "source_score": if has_positive_weight { ev.total_score_4dp.clone() } else { None },
                "weighted_contribution": contribution_str,
                "is_complete": if has_positive_weight { ev.is_complete } else { true },
                "not_evaluated": !has_positive_weight,
            }),
        );
        source_metrics.insert(key.to_string(), ev.metrics.clone());
        indicator_breakdown.insert(key.to_string(), ev.indicators.clone());
    }

    let is_complete = missing_sources.is_empty();
    let completeness_status = if is_complete {
        "complete".to_string()
    } else {
        "pending_assessment".to_string()
    };
    let final_score_str: Option<String> = if is_complete {
        let clamped_e4 = weighted_final_sum_e4.clamp(0, 1_000_000);
        let rounded_e2 = round2_from_e4(clamped_e4);
        Some(format_e4(rounded_e2 * 100))
    } else {
        None
    };

    // 5. Capture exact EXECUTED formula versions & HRD indicator formulas
    let smv_enabled = match batch_cache {
        Some(c) => c.smv_enabled,
        None => governance::is_smv_enabled().await?,
    };
    let mut formula_versions = serde_json::Map::new();
    formula_versions.insert(
        "_meta".to_string(),
        json!({
            "scoring_mode": if smv_enabled { "individual_smv" } else { "line_non_smv" },
            "profile_code": profile.as_ref().map(|p| p.code.clone()),
            "profile_version": profile.as_ref().map(|p| p.version),
            "period_code": period.code,
            "period_start": period.start_date.format("%Y-%m-%d").to_string(),
            "period_end": period.end_date.format("%Y-%m-%d").to_string(),
            "calculated_at": chrono::Local::now().to_rfc3339(),
            "source_weight_sum": total_source_weight,
        }),
    );

    for src_key in ["production", "qc", "ie", "hse", "five_s"] {
        for (ind_code, f_meta) in &evals[src_key].executed_formulas {
            let mut merged = f_meta.clone();
            if let Some(obj) = merged.as_object_mut() {
                obj.insert("source_module".to_string(), Value::String(src_key.to_string()));
            }
            formula_versions.insert(ind_code.clone(), merged);
        }
    }

    if let Some(ref prof) = profile {
        let pid = prof.id;
        if let Some(cached_formulas) = batch_cache.and_then(|c| c.hrd_formulas_by_profile.get(&pid)) {
            for (code, val) in cached_formulas {
                formula_versions.insert(code.clone(), val.clone());
            }
        } else {
            let end_str = period.end_date.format("%Y-%m-%d").to_string();
            for (code, val) in load_hrd_formulas_for_profile(pid, &end_str).await? {
                formula_versions.insert(code, val);
            }
        }
    }

    let weights_snap_val = Value::Object(weights_snapshot);
    let formula_val = Value::Object(formula_versions);
    let metrics_val = Value::Object(source_metrics);
    let breakdown_val = Value::Object(indicator_breakdown);

    persist_result_and_snapshot(PersistSnapshotInput {
        employee_id,
        period_id: period.id,
        profile_id: profile.as_ref().map(|p| p.id),
        dept_at_period,
        sec_at_period,
        pos_at_period,
        hrd_score: evals["hrd"].total_score_4dp.clone(),
        production_score: evals["production"].total_score_4dp.clone(),
        qc_score: evals["qc"].total_score_4dp.clone(),
        ie_score: evals["ie"].total_score_4dp.clone(),
        hse_score: evals["hse"].total_score_4dp.clone(),
        five_s_score: evals["five_s"].total_score_4dp.clone(),
        final_score: final_score_str,
        completeness_status,
        missing_sources: Value::Array(missing_sources),
        weights_snapshot: weights_snap_val,
        formula_versions: formula_val,
        source_metrics: metrics_val,
        indicator_breakdown: breakdown_val,
        calculated_at_str: None,
        run_id: run_id.to_string(),
        actor_id,
        write_audit,
        reason: reason.to_string(),
        request,
    })
    .await
}

struct PersistSnapshotInput<'a> {
    employee_id: i64,
    period_id: i64,
    profile_id: Option<i64>,
    dept_at_period: i64,
    sec_at_period: Option<i64>,
    pos_at_period: i64,
    hrd_score: Option<String>,
    production_score: Option<String>,
    qc_score: Option<String>,
    ie_score: Option<String>,
    hse_score: Option<String>,
    five_s_score: Option<String>,
    final_score: Option<String>,
    completeness_status: String,
    missing_sources: Value,
    weights_snapshot: Value,
    formula_versions: Value,
    source_metrics: Value,
    indicator_breakdown: Value,
    calculated_at_str: Option<String>,
    run_id: String,
    actor_id: Option<i64>,
    write_audit: bool,
    reason: String,
    request: Option<&'a Request>,
}

async fn persist_result_and_snapshot(input: PersistSnapshotInput<'_>) -> laravel::Result<CalculatedResultSummary> {
    let emp_id = input.employee_id;
    let period_id = input.period_id;

    let existing = db::query!(
        "SELECT id, CAST(final_score AS text) AS fs, completeness_status, calculation_run_id
         FROM assessment_results
         WHERE employee_id = {emp_id} AND assessment_period_id = {period_id}
         LIMIT 1"
    )
    .select_one()
    .await?;

    let is_existing = existing.is_some();
    let old_snap = match existing {
        Some(r) => Some(json!({
            "final_score": r.try_get::<Option<String>>("fs")?,
            "completeness_status": r.try_get::<String>("completeness_status")?,
            "calculation_run_id": r.try_get::<String>("calculation_run_id")?,
        })),
        None => None,
    };

    let prof_id = input.profile_id;
    let dept_id = input.dept_at_period;
    let sec_id = input.sec_at_period;
    let pos_id = input.pos_at_period;
    let s_hrd = input.hrd_score.clone();
    let s_prod = input.production_score.clone();
    let s_qc = input.qc_score.clone();
    let s_ie = input.ie_score.clone();
    let s_hse = input.hse_score.clone();
    let s_5s = input.five_s_score.clone();
    let s_final = input.final_score.clone();
    let comp_status = input.completeness_status.clone();
    let missing_str = input.missing_sources.to_string();
    let weights_str = input.weights_snapshot.to_string();
    let run_id_c = input.run_id.clone();
    let actor_id = input.actor_id;

    let formula_str = input.formula_versions.to_string();
    let metrics_str = input.source_metrics.to_string();
    let breakdown_str = input.indicator_breakdown.to_string();
    let final_snap_opt = input.final_score.clone();
    let custom_ts = input.calculated_at_str;

    let result_summary = db::transaction(async move |tx| {
        // Re-verify period is still unlocked under FOR SHARE so concurrent `lock_period` (FOR UPDATE)
        // cannot interleave and allow writes into a newly locked period.
        let p_status: Option<String> = db::query!(
            tx,
            "SELECT status FROM assessment_periods WHERE id = {period_id} FOR SHARE"
        )
        .scalar()
        .await?;
        if !matches!(p_status.as_deref(), Some("open" | "reopened")) {
            invalid!(period => "Periode penilaian sedang terkunci (LOCKED); hasil penilaian tidak dapat ditulis.");
        }

        let res_id: i64 = if let Some(ref cts) = custom_ts {
            db::query!(
                tx,
                "INSERT INTO assessment_results
                    (employee_id, assessment_period_id, assessment_profile_id,
                     department_id_at_period, section_id_at_period, position_id_at_period,
                     hrd_score, production_score, qc_score, ie_score, hse_score, five_s_score,
                     final_score, completeness_status, missing_sources, applied_weights_json,
                     calculated_at, calculation_run_id, calculated_by, created_at, updated_at)
                 VALUES
                    ({emp_id}, {period_id}, {prof_id}, {dept_id}, {sec_id}, {pos_id},
                     CAST({s_hrd} AS numeric(8,4)), CAST({s_prod} AS numeric(8,4)),
                     CAST({s_qc} AS numeric(8,4)), CAST({s_ie} AS numeric(8,4)),
                     CAST({s_hse} AS numeric(8,4)), CAST({s_5s} AS numeric(8,4)),
                     CAST({s_final} AS numeric(8,4)), {comp_status},
                     CAST({missing_str} AS json), CAST({weights_str} AS json),
                     CAST({cts} AS timestamp), {run_id_c}, {actor_id}, NOW(), NOW())
                 ON CONFLICT (employee_id, assessment_period_id) DO UPDATE SET
                    assessment_profile_id = EXCLUDED.assessment_profile_id,
                    department_id_at_period = EXCLUDED.department_id_at_period,
                    section_id_at_period = EXCLUDED.section_id_at_period,
                    position_id_at_period = EXCLUDED.position_id_at_period,
                    hrd_score = EXCLUDED.hrd_score,
                    production_score = EXCLUDED.production_score,
                    qc_score = EXCLUDED.qc_score,
                    ie_score = EXCLUDED.ie_score,
                    hse_score = EXCLUDED.hse_score,
                    five_s_score = EXCLUDED.five_s_score,
                    final_score = EXCLUDED.final_score,
                    completeness_status = EXCLUDED.completeness_status,
                    missing_sources = EXCLUDED.missing_sources,
                    applied_weights_json = EXCLUDED.applied_weights_json,
                    calculated_at = EXCLUDED.calculated_at,
                    calculation_run_id = EXCLUDED.calculation_run_id,
                    calculated_by = EXCLUDED.calculated_by,
                    updated_at = NOW()
                 RETURNING id"
            )
            .scalar()
            .await?
            .expect("assessment_result id")
        } else {
            db::query!(
                tx,
                "INSERT INTO assessment_results
                    (employee_id, assessment_period_id, assessment_profile_id,
                     department_id_at_period, section_id_at_period, position_id_at_period,
                     hrd_score, production_score, qc_score, ie_score, hse_score, five_s_score,
                     final_score, completeness_status, missing_sources, applied_weights_json,
                     calculated_at, calculation_run_id, calculated_by, created_at, updated_at)
                 VALUES
                    ({emp_id}, {period_id}, {prof_id}, {dept_id}, {sec_id}, {pos_id},
                     CAST({s_hrd} AS numeric(8,4)), CAST({s_prod} AS numeric(8,4)),
                     CAST({s_qc} AS numeric(8,4)), CAST({s_ie} AS numeric(8,4)),
                     CAST({s_hse} AS numeric(8,4)), CAST({s_5s} AS numeric(8,4)),
                     CAST({s_final} AS numeric(8,4)), {comp_status},
                     CAST({missing_str} AS json), CAST({weights_str} AS json),
                     NOW(), {run_id_c}, {actor_id}, NOW(), NOW())
                 ON CONFLICT (employee_id, assessment_period_id) DO UPDATE SET
                    assessment_profile_id = EXCLUDED.assessment_profile_id,
                    department_id_at_period = EXCLUDED.department_id_at_period,
                    section_id_at_period = EXCLUDED.section_id_at_period,
                    position_id_at_period = EXCLUDED.position_id_at_period,
                    hrd_score = EXCLUDED.hrd_score,
                    production_score = EXCLUDED.production_score,
                    qc_score = EXCLUDED.qc_score,
                    ie_score = EXCLUDED.ie_score,
                    hse_score = EXCLUDED.hse_score,
                    five_s_score = EXCLUDED.five_s_score,
                    final_score = EXCLUDED.final_score,
                    completeness_status = EXCLUDED.completeness_status,
                    missing_sources = EXCLUDED.missing_sources,
                    applied_weights_json = EXCLUDED.applied_weights_json,
                    calculated_at = EXCLUDED.calculated_at,
                    calculation_run_id = EXCLUDED.calculation_run_id,
                    calculated_by = EXCLUDED.calculated_by,
                    updated_at = NOW()
                 RETURNING id"
            )
            .scalar()
            .await?
            .expect("assessment_result id")
        };

        let max_ver: i32 = db::query!(
            tx,
            "SELECT COALESCE(MAX(version_number), 0) FROM assessment_snapshots WHERE assessment_result_id = {res_id}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        let next_ver = max_ver + 1;

        let hash_payload = json!({
            "employee_id": emp_id,
            "assessment_period_id": period_id,
            "calculation_run_id": run_id_c,
            "version_number": next_ver,
            "completeness_status": comp_status,
            "final_score_snapshot": final_snap_opt,
            "weights_snapshot_json": input.weights_snapshot,
            "formula_versions_json": input.formula_versions,
            "source_metrics_json": input.source_metrics,
            "indicator_breakdown_json": input.indicator_breakdown,
        });
        let snap_hash = compute_snapshot_hash(&hash_payload);

        db::query!(
            tx,
            "INSERT INTO assessment_snapshots
                (assessment_result_id, employee_id, assessment_period_id, calculation_run_id,
                 version_number, formula_versions_json, source_metrics_json, indicator_breakdown_json,
                 weights_snapshot_json, final_score_snapshot, completeness_status, snapshot_hash,
                 created_by, created_at)
             VALUES
                ({res_id}, {emp_id}, {period_id}, {run_id_c}, {next_ver},
                 CAST({formula_str} AS json), CAST({metrics_str} AS json),
                 CAST({breakdown_str} AS json), CAST({weights_str} AS json),
                 CAST({final_snap_opt} AS numeric(8,4)), {comp_status}, {snap_hash},
                 {actor_id}, NOW())"
        )
        .insert()
        .await?;

        Ok(CalculatedResultSummary {
            result_id: res_id,
            employee_id: emp_id,
            assessment_period_id: period_id,
            completeness_status: comp_status,
            final_score: format_opt_e2(final_snap_opt.as_deref()),
            snapshot_version: next_ver,
            snapshot_hash: snap_hash,
        })
    })
    .await?;

    if input.write_audit {
        let new_v = json!({
            "final_score": input.final_score,
            "completeness_status": result_summary.completeness_status,
            "snapshot_version": result_summary.snapshot_version,
            "snapshot_hash": result_summary.snapshot_hash,
        });
        audit::record(
            input.actor_id,
            if is_existing {
                "scoring_employee_recalculated"
            } else {
                "scoring_employee_calculated"
            },
            AUDITABLE_RESULT,
            Some(result_summary.result_id),
            old_snap.as_ref(),
            Some(&new_v),
            Some(&input.reason),
            None,
            input.request,
        )
        .await?;
    }

    Ok(result_summary)
}

pub async fn archive_verified_historical_result(
    employee_id: i64,
    period_id: i64,
    source_scores: &HashMap<&str, &str>,
    reason: &str,
    actor_id: Option<i64>,
) -> laravel::Result<CalculatedResultSummary> {
    let period = load_period(period_id).await?;
    if !matches!(period.status.as_str(), "open" | "reopened") {
        invalid!(
            period => format!(
                "Periode {} berstatus {}; hasil arsip historis tidak dapat ditimpa.",
                period.code, period.status
            )
        );
    }
    let emp_row =
        db::query!("SELECT department_id, section_id, position_id FROM employees WHERE id = {employee_id} LIMIT 1")
            .select_one()
            .await?
            .ok_or_else(|| laravel::abort(404))?;

    let (dept_at_period, sec_at_period, pos_at_period) = resolve_assignment_at(
        employee_id,
        period.end_date,
        emp_row.try_get("department_id")?,
        emp_row.try_get("section_id")?,
        emp_row.try_get("position_id")?,
    )
    .await?;

    let profile = resolve_profile_for_employee(employee_id, period.end_date).await?;
    let weights_map = resolve_weights_map(profile.as_ref(), period.end_date).await?;

    let total_weight_e2: i128 = AssessmentSource::ALL
        .iter()
        .filter(|src| {
            let w = &weights_map[src.as_str()];
            w.weight_e2 > 0 || w.is_required
        })
        .map(|src| weights_map[src.as_str()].weight_e2 as i128)
        .sum();
    if total_weight_e2 != 10_000 {
        invalid!(
            source_scores => format!(
                "Total bobot aktif harus 100.00% (saat ini {:.2}%). Perbaiki bobot sebelum mengarsipkan hasil.",
                total_weight_e2 as f64 / 100.0
            )
        );
    }

    let mut weighted_final_sum_e4: i128 = 0;
    let mut weights_snapshot = serde_json::Map::new();
    let mut src_4dp: HashMap<&'static str, Option<String>> = HashMap::new();
    let mut missing_sources: Vec<Value> = Vec::new();

    for src in AssessmentSource::ALL {
        let key = src.as_str();
        let w = &weights_map[key];
        let is_active = w.weight_e2 > 0 || w.is_required;
        let provided = source_scores.get(key).copied().map(str::trim).filter(|s| !s.is_empty());

        if is_active {
            if let Some(raw_s) = provided {
                let sc_e4 = parse_e4(raw_s).clamp(0, 1_000_000);
                let sc_str = format_e4(sc_e4);
                let contrib_e4 = (sc_e4 * w.weight_e2) / 10_000;
                weighted_final_sum_e4 += contrib_e4;
                src_4dp.insert(key, Some(sc_str.clone()));
                weights_snapshot.insert(
                    key.to_string(),
                    json!({
                        "label": src.label(),
                        "weight_pct": w.weight_pct,
                        "is_required": w.is_required,
                        "version": w.version,
                        "source_score": sc_str,
                        "weighted_contribution": format_e4(contrib_e4),
                        "is_complete": true,
                    }),
                );
            } else {
                src_4dp.insert(key, None);
                missing_sources.push(json!({
                    "source": key,
                    "label": src.label(),
                    "reasons": [format!("Skor arsip sumber {} tidak tersedia.", src.label())],
                }));
                weights_snapshot.insert(
                    key.to_string(),
                    json!({
                        "label": src.label(),
                        "weight_pct": w.weight_pct,
                        "is_required": w.is_required,
                        "version": w.version,
                        "source_score": Value::Null,
                        "weighted_contribution": Value::Null,
                        "is_complete": false,
                    }),
                );
            }
        } else {
            src_4dp.insert(key, None);
            weights_snapshot.insert(
                key.to_string(),
                json!({
                    "label": src.label(),
                    "weight_pct": w.weight_pct,
                    "is_required": w.is_required,
                    "version": w.version,
                    "source_score": Value::Null,
                    "weighted_contribution": "0.0000",
                    "is_complete": true,
                }),
            );
        }
    }

    let is_complete = missing_sources.is_empty();
    let final_score_4dp = if is_complete {
        Some(format_e4(round2_from_e4(weighted_final_sum_e4.clamp(0, 1_000_000)) * 100))
    } else {
        None
    };
    let end_ts = format!("{} 23:59:59", period.end_date.format("%Y-%m-%d"));

    persist_result_and_snapshot(PersistSnapshotInput {
        employee_id,
        period_id,
        profile_id: profile.as_ref().map(|p| p.id),
        dept_at_period,
        sec_at_period,
        pos_at_period,
        hrd_score: src_4dp["hrd"].clone(),
        production_score: src_4dp["production"].clone(),
        qc_score: src_4dp["qc"].clone(),
        ie_score: src_4dp["ie"].clone(),
        hse_score: src_4dp["hse"].clone(),
        five_s_score: src_4dp["five_s"].clone(),
        final_score: final_score_4dp,
        completeness_status: if is_complete {
            "complete".to_string()
        } else {
            "pending_assessment".to_string()
        },
        missing_sources: Value::Array(missing_sources),
        weights_snapshot: Value::Object(weights_snapshot),
        formula_versions: json!({
            "historical_archive": {
                "note": reason,
                "profile": profile.as_ref().map(|p| p.code.clone()),
            }
        }),
        source_metrics: json!({ "archived_period": period.code }),
        indicator_breakdown: json!({}),
        calculated_at_str: Some(end_ts),
        run_id: generate_run_id("HIST"),
        actor_id,
        write_audit: true,
        reason: reason.to_string(),
        request: None,
    })
    .await
}

pub struct SnapshotHashFields<'a> {
    pub employee_id: i64,
    pub period_id: i64,
    pub calculation_run_id: &'a str,
    pub version_number: i32,
    pub completeness_status: &'a str,
    pub final_score_4dp: Option<&'a str>,
    pub weights_snapshot: &'a Value,
    pub formula_versions: &'a Value,
    pub source_metrics: &'a Value,
    pub indicator_breakdown: &'a Value,
    pub stored_hash: &'a str,
}

pub fn verify_snapshot_hash_fields(fields: SnapshotHashFields<'_>) -> bool {
    let payload = json!({
        "employee_id": fields.employee_id,
        "assessment_period_id": fields.period_id,
        "calculation_run_id": fields.calculation_run_id,
        "version_number": fields.version_number,
        "completeness_status": fields.completeness_status,
        "final_score_snapshot": fields.final_score_4dp.map(|s| format_e4(parse_e4(s))),
        "weights_snapshot_json": fields.weights_snapshot,
        "formula_versions_json": fields.formula_versions,
        "source_metrics_json": fields.source_metrics,
        "indicator_breakdown_json": fields.indicator_breakdown,
    });
    let expected = compute_snapshot_hash(&payload);
    expected == fields.stored_hash
}

pub async fn verify_snapshot_row(snapshot_id: i64) -> laravel::Result<bool> {
    let row = db::query!(
        "SELECT employee_id, assessment_period_id, calculation_run_id, version_number,
                completeness_status, CAST(final_score_snapshot AS text) AS fs,
                CAST(weights_snapshot_json AS text) AS w_json,
                CAST(formula_versions_json AS text) AS f_json,
                CAST(source_metrics_json AS text) AS m_json,
                CAST(indicator_breakdown_json AS text) AS i_json,
                snapshot_hash
         FROM assessment_snapshots WHERE id = {snapshot_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let w: Value = serde_json::from_str(&row.try_get::<String>("w_json")?).unwrap_or_else(|_| json!({}));
    let f: Value = serde_json::from_str(&row.try_get::<String>("f_json")?).unwrap_or_else(|_| json!({}));
    let m: Value = serde_json::from_str(&row.try_get::<String>("m_json")?).unwrap_or_else(|_| json!({}));
    let i: Value = serde_json::from_str(&row.try_get::<String>("i_json")?).unwrap_or_else(|_| json!({}));
    let run_id: String = row.try_get("calculation_run_id")?;
    let comp_status: String = row.try_get("completeness_status")?;
    let fs: Option<String> = row.try_get("fs")?;
    let stored_hash: String = row.try_get("snapshot_hash")?;

    Ok(verify_snapshot_hash_fields(SnapshotHashFields {
        employee_id: row.try_get("employee_id")?,
        period_id: row.try_get("assessment_period_id")?,
        calculation_run_id: &run_id,
        version_number: row.try_get("version_number")?,
        completeness_status: &comp_status,
        final_score_4dp: fs.as_deref(),
        weights_snapshot: &w,
        formula_versions: &f,
        source_metrics: &m,
        indicator_breakdown: &i,
        stored_hash: &stored_hash,
    }))
}

/// Batch-verify SHA-256 integrity of all snapshots in an assessment period using ONE SQL query.
/// Returns `(snapshot_id, employee_id, version_number, stored_hash, is_intact)` ordered by `id ASC`.
pub async fn verify_snapshots_for_period(period_id: i64) -> laravel::Result<Vec<(i64, i64, i32, String, bool)>> {
    let rows = db::query!(
        "SELECT id, employee_id, assessment_period_id, calculation_run_id, version_number,
                completeness_status, CAST(final_score_snapshot AS text) AS fs,
                CAST(weights_snapshot_json AS text) AS w_json,
                CAST(formula_versions_json AS text) AS f_json,
                CAST(source_metrics_json AS text) AS m_json,
                CAST(indicator_breakdown_json AS text) AS i_json,
                snapshot_hash
         FROM assessment_snapshots
         WHERE assessment_period_id = {period_id}
         ORDER BY id ASC"
    )
    .select()
    .await?;

    let mut out = Vec::with_capacity(rows.len());
    for row in rows {
        let id: i64 = row.try_get("id")?;
        let emp_id: i64 = row.try_get("employee_id")?;
        let ver: i32 = row.try_get("version_number")?;
        let w: Value = serde_json::from_str(&row.try_get::<String>("w_json")?).unwrap_or_else(|_| json!({}));
        let f: Value = serde_json::from_str(&row.try_get::<String>("f_json")?).unwrap_or_else(|_| json!({}));
        let m: Value = serde_json::from_str(&row.try_get::<String>("m_json")?).unwrap_or_else(|_| json!({}));
        let i: Value = serde_json::from_str(&row.try_get::<String>("i_json")?).unwrap_or_else(|_| json!({}));
        let run_id: String = row.try_get("calculation_run_id")?;
        let comp_status: String = row.try_get("completeness_status")?;
        let fs: Option<String> = row.try_get("fs")?;
        let stored_hash: String = row.try_get("snapshot_hash")?;

        let intact = verify_snapshot_hash_fields(SnapshotHashFields {
            employee_id: emp_id,
            period_id: row.try_get("assessment_period_id")?,
            calculation_run_id: &run_id,
            version_number: ver,
            completeness_status: &comp_status,
            final_score_4dp: fs.as_deref(),
            weights_snapshot: &w,
            formula_versions: &f,
            source_metrics: &m,
            indicator_breakdown: &i,
            stored_hash: &stored_hash,
        });
        out.push((id, emp_id, ver, stored_hash, intact));
    }

    Ok(out)
}

#[derive(Clone, Debug, Serialize)]
pub struct WeightSnapshotItem {
    pub source_module: String,
    pub source_label: String,
    pub weight_pct: String,
    pub is_required: bool,
}

#[derive(Clone, Debug, Serialize)]
pub struct AffectedPeriodPreview {
    pub period_id: i64,
    pub code: String,
    pub name: String,
    pub start_date: String,
    pub end_date: String,
    pub status: String,
    pub affected_employees_count: usize,
    pub eligible_profile_employees_count: usize,
    pub has_existing_results: bool,
    pub can_recalculate: bool,
    pub requires_reopen: bool,
    pub reason: String,
}

#[derive(Clone, Debug, Serialize)]
pub struct WeightRecalcPreview {
    pub profile_id: i64,
    pub profile_code: String,
    pub profile_name: String,
    pub weight_version: i32,
    pub latest_version: i32,
    pub is_stale: bool,
    pub effective_date: String,
    pub change_notes: String,
    pub weights: Vec<WeightSnapshotItem>,
    pub confirmation_token: String,
    pub total_affected_employees: usize,
    pub recalculable_periods_count: usize,
    pub locked_periods_count: usize,
    pub unaffected_before_effective_count: usize,
    pub periods: Vec<AffectedPeriodPreview>,
}

#[derive(Clone, Debug, Serialize)]
pub struct PeriodRecalcOutcome {
    pub period_id: i64,
    pub period_code: String,
    pub period_name: String,
    pub period_status: String,
    pub run_id: String,
    pub status: &'static str,
    pub total_processed: usize,
    pub complete_count: usize,
    pub pending_count: usize,
    pub error: Option<String>,
}

#[derive(Clone, Debug, Serialize)]
pub struct ProfileWeightRecalcReport {
    pub profile_id: i64,
    pub profile_code: String,
    pub profile_name: String,
    pub weight_version: i32,
    pub effective_date: String,
    pub confirmation_token: String,
    pub succeeded_periods: usize,
    pub failed_periods: usize,
    pub total_employees_recalculated: usize,
    pub outcomes: Vec<PeriodRecalcOutcome>,
}

fn generate_confirmation_token(profile_id: i64, version: i32) -> String {
    let seq = TOKEN_SEQ.fetch_add(1, Ordering::Relaxed);
    let nanos = chrono::Utc::now().timestamp_nanos_opt().unwrap_or(0) as u64;
    format!("WRC-{profile_id}-V{version}-{nanos:016X}-{seq:04X}")
}

/// Analyze which assessment periods and employees are affected by publishing `expected_version`
/// of source weights on `profile_id`. Strictly read-only (never mutates results or snapshots).
pub async fn preview_profile_weight_recalculation(
    profile_id: i64,
    expected_version: i32,
) -> laravel::Result<WeightRecalcPreview> {
    let prof_row = db::query!("SELECT id, code, name FROM assessment_profiles WHERE id = {profile_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let profile_code: String = prof_row.try_get("code")?;
    let profile_name: String = prof_row.try_get("name")?;

    let latest_version: i32 = db::query!(
        "SELECT COALESCE(MAX(version), 0) FROM assessment_weights WHERE assessment_profile_id = {profile_id}"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let w_rows = db::query!(
        "SELECT source_module, CAST(weight_pct AS text) AS wp_str, is_required,
                TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_str,
                COALESCE(change_notes, '') AS notes
         FROM assessment_weights
         WHERE assessment_profile_id = {profile_id} AND version = {expected_version}
         ORDER BY source_module ASC"
    )
    .select()
    .await?;

    if w_rows.is_empty() {
        invalid!(weight_version => format!("Versi bobot v{expected_version} tidak ditemukan untuk profil ini."));
    }

    let eff_str: String = w_rows[0].try_get("eff_str")?;
    let change_notes: String = w_rows[0].try_get("notes")?;
    let weight_eff_date = NaiveDate::parse_from_str(&eff_str, "%Y-%m-%d").unwrap_or_default();

    let mut weights = Vec::with_capacity(w_rows.len());
    for r in &w_rows {
        let src_raw: String = r.try_get("source_module")?;
        let label = AssessmentSource::from_db(&src_raw)
            .map(|s| s.short_label().to_string())
            .unwrap_or_else(|| src_raw.clone());
        weights.push(WeightSnapshotItem {
            source_module: src_raw,
            source_label: label,
            weight_pct: format_e2(parse_e2(&r.try_get::<String>("wp_str")?)),
            is_required: r.try_get("is_required")?,
        });
    }
    weights.sort_by_key(|w| match w.source_module.as_str() {
        "hrd" => 0_u8,
        "production" => 1,
        "qc" => 2,
        "ie" => 3,
        "hse" => 4,
        "five_s" => 5,
        _ => 99,
    });

    let period_rows = db::query!(
        "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str, status
         FROM assessment_periods
         ORDER BY end_date DESC, id DESC"
    )
    .select()
    .await?;

    let mut periods = Vec::new();
    let mut unaffected_before_effective_count = 0usize;
    let mut recalculable_periods_count = 0usize;
    let mut locked_periods_count = 0usize;
    let mut total_affected_employees = 0usize;

    for pr in period_rows {
        let pid: i64 = pr.try_get("id")?;
        let p_code: String = pr.try_get("code")?;
        let p_name: String = pr.try_get("name")?;
        let s_str: String = pr.try_get("s_str")?;
        let e_str: String = pr.try_get("e_str")?;
        let p_status: String = pr.try_get("status")?;
        let p_end = NaiveDate::parse_from_str(&e_str, "%Y-%m-%d").unwrap_or_default();

        if p_end < weight_eff_date {
            unaffected_before_effective_count += 1;
            continue;
        }

        // Only periods where `expected_version` is actually the winning effective version on `p_end`
        // (prevents backdated versions from falsely claiming later periods already governed by a newer effective_date).
        let winning_ver = resolve_effective_weight_version(profile_id, p_end).await?;
        if winning_ver != Some(expected_version) {
            continue;
        }

        // Existing assessment_results in this period
        let res_emp_rows = db::query!("SELECT employee_id FROM assessment_results WHERE assessment_period_id = {pid}")
            .select()
            .await?;
        let res_emp_ids: Vec<i64> = res_emp_rows
            .iter()
            .filter_map(|r| r.try_get::<i64>("employee_id").ok())
            .collect();

        // Active/probation employees eligible for this period
        let active_emp_rows = db::query!(
            "SELECT id FROM employees
             WHERE deleted_at IS NULL
               AND employment_status IN ('active', 'probation')
               AND join_date <= CAST({e_str} AS date)"
        )
        .select()
        .await?;
        let active_emp_ids: Vec<i64> = active_emp_rows
            .iter()
            .filter_map(|r| r.try_get::<i64>("id").ok())
            .collect();

        let mut union_ids: Vec<i64> = Vec::with_capacity(res_emp_ids.len() + active_emp_ids.len());
        let mut seen = HashSet::new();
        for id in res_emp_ids.iter().chain(active_emp_ids.iter()) {
            if seen.insert(*id) {
                union_ids.push(*id);
            }
        }
        let prof_map = resolve_employee_profiles_at_batch(&union_ids, p_end).await?;

        let affected_employees_count = res_emp_ids
            .iter()
            .filter(|eid| prof_map.get(eid).and_then(|p| p.as_ref()).map(|p| p.id) == Some(profile_id))
            .count();
        let eligible_profile_employees_count = active_emp_ids
            .iter()
            .filter(|eid| prof_map.get(eid).and_then(|p| p.as_ref()).map(|p| p.id) == Some(profile_id))
            .count();

        let has_existing_results = affected_employees_count > 0;
        let is_open_or_reopened = matches!(p_status.as_str(), "open" | "reopened");
        let can_recalculate = is_open_or_reopened && has_existing_results;
        let requires_reopen = p_status == "locked" && has_existing_results;

        if can_recalculate {
            recalculable_periods_count += 1;
            total_affected_employees += affected_employees_count;
        }
        if requires_reopen {
            locked_periods_count += 1;
        }

        let reason = if can_recalculate {
            format!("Siap direkalkulasi ({affected_employees_count} hasil karyawan terdampak pada profil ini).")
        } else if requires_reopen {
            format!(
                "Periode terkunci ({affected_employees_count} karyawan terdampak) — wajib reopen resmi di menu Periode sebelum rekalkulasi."
            )
        } else if p_status == "locked" {
            "Periode terkunci (0 hasil terdampak pada profil ini).".to_string()
        } else {
            format!(
                "Belum ada hasil kalkulasi untuk profil ini ({eligible_profile_employees_count} karyawan akan otomatis memakai versi v{expected_version} saat kalkulasi pertama)."
            )
        };

        periods.push(AffectedPeriodPreview {
            period_id: pid,
            code: p_code,
            name: p_name,
            start_date: s_str,
            end_date: e_str,
            status: p_status,
            affected_employees_count,
            eligible_profile_employees_count,
            has_existing_results,
            can_recalculate,
            requires_reopen,
            reason,
        });
    }

    Ok(WeightRecalcPreview {
        profile_id,
        profile_code,
        profile_name,
        weight_version: expected_version,
        latest_version,
        is_stale: latest_version != expected_version,
        effective_date: eff_str,
        change_notes,
        weights,
        confirmation_token: generate_confirmation_token(profile_id, expected_version),
        total_affected_employees,
        recalculable_periods_count,
        locked_periods_count,
        unaffected_before_effective_count,
        periods,
    })
}

/// Re-apply updated source weights onto an archived historical `assessment_results` row
/// (preserving its exact verified source scores while enforcing the 100% weight gate & appending a new snapshot).
async fn reweight_archived_result_with_period(
    employee_id: i64,
    period: &PeriodInfo,
    profile: Option<&ResolvedProfile>,
    weights_map: &HashMap<&'static str, ResolvedWeightRow>,
    run_id: &str,
    actor_id: Option<i64>,
    reason: &str,
) -> laravel::Result<CalculatedResultSummary> {
    let pid = period.id;
    let res_row = db::query!(
        "SELECT department_id_at_period, section_id_at_period, position_id_at_period,
                CAST(hrd_score AS text) AS s_hrd,
                CAST(production_score AS text) AS s_prod,
                CAST(qc_score AS text) AS s_qc,
                CAST(ie_score AS text) AS s_ie,
                CAST(hse_score AS text) AS s_hse,
                CAST(five_s_score AS text) AS s_5s
         FROM assessment_results
         WHERE employee_id = {employee_id} AND assessment_period_id = {pid}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let dept_at_period: i64 = res_row.try_get("department_id_at_period")?;
    let sec_at_period: Option<i64> = res_row.try_get("section_id_at_period")?;
    let pos_at_period: i64 = res_row.try_get("position_id_at_period")?;

    let mut stored_scores: HashMap<&'static str, Option<String>> = HashMap::new();
    stored_scores.insert("hrd", res_row.try_get("s_hrd")?);
    stored_scores.insert("production", res_row.try_get("s_prod")?);
    stored_scores.insert("qc", res_row.try_get("s_qc")?);
    stored_scores.insert("ie", res_row.try_get("s_ie")?);
    stored_scores.insert("hse", res_row.try_get("s_hse")?);
    stored_scores.insert("five_s", res_row.try_get("s_5s")?);

    let mut missing_sources: Vec<Value> = Vec::new();
    let total_weight_e2: i128 = AssessmentSource::ALL
        .iter()
        .map(|s| weights_map[s.as_str()].weight_e2)
        .sum();
    if total_weight_e2 != 10_000 {
        missing_sources.push(json!({
            "source": "weight_configuration",
            "label": "Konfigurasi Bobot Sumber",
            "weight_pct": format_e2(total_weight_e2),
            "reasons": [format!("Total bobot seluruh sumber penilaian adalah {}% (harus tepat 100.00%).", format_e2(total_weight_e2))],
        }));
    }

    let mut weighted_final_sum_e4: i128 = 0;
    let mut weights_snapshot = serde_json::Map::new();
    let mut src_4dp: HashMap<&'static str, Option<String>> = HashMap::new();

    for src in AssessmentSource::ALL {
        let key = src.as_str();
        let w = &weights_map[key];
        let has_positive_weight = w.weight_e2 > 0;
        let raw_opt = if has_positive_weight {
            stored_scores.get(key).cloned().flatten()
        } else {
            None
        };
        let sc_opt_4dp = raw_opt.as_deref().map(|s| format_e4(parse_e4(s)));
        let is_src_complete = if has_positive_weight {
            sc_opt_4dp.is_some()
        } else {
            true
        };

        let contrib_str = if let Some(ref sc_str) = sc_opt_4dp
            && has_positive_weight
        {
            let sc_e4 = parse_e4(sc_str);
            let contrib_e4 = (sc_e4 * w.weight_e2) / 10_000;
            weighted_final_sum_e4 += contrib_e4;
            Some(format_e4(contrib_e4))
        } else {
            None
        };

        if w.is_required && has_positive_weight && !is_src_complete {
            missing_sources.push(json!({
                "source": key,
                "label": src.label(),
                "weight_pct": w.weight_pct,
                "reasons": [format!("Skor sumber {} belum tersedia pada arsip periode.", src.short_label())],
            }));
        } else if !w.is_required && has_positive_weight && !is_src_complete {
            missing_sources.push(json!({
                "source": key,
                "label": src.label(),
                "weight_pct": w.weight_pct,
                "reasons": [format!("Sumber opsional {} berbobot {}% namun skor belum tersedia.", src.short_label(), w.weight_pct)],
            }));
        }

        src_4dp.insert(key, sc_opt_4dp.clone());
        weights_snapshot.insert(
            key.to_string(),
            json!({
                "label": src.label(),
                "weight_pct": w.weight_pct,
                "is_required": w.is_required,
                "version": w.version,
                "source_score": sc_opt_4dp,
                "weighted_contribution": contrib_str,
                "is_complete": is_src_complete,
                "not_evaluated": !has_positive_weight,
            }),
        );
    }

    let is_complete = missing_sources.is_empty();
    let completeness_status = if is_complete {
        "complete".to_string()
    } else {
        "pending_assessment".to_string()
    };
    let final_score = if is_complete {
        Some(format_e4(
            round2_from_e4(weighted_final_sum_e4.clamp(0, 1_000_000)) * 100,
        ))
    } else {
        None
    };

    persist_result_and_snapshot(PersistSnapshotInput {
        employee_id,
        period_id: period.id,
        profile_id: profile.map(|p| p.id),
        dept_at_period,
        sec_at_period,
        pos_at_period,
        hrd_score: src_4dp["hrd"].clone(),
        production_score: src_4dp["production"].clone(),
        qc_score: src_4dp["qc"].clone(),
        ie_score: src_4dp["ie"].clone(),
        hse_score: src_4dp["hse"].clone(),
        five_s_score: src_4dp["five_s"].clone(),
        final_score,
        completeness_status,
        missing_sources: Value::Array(missing_sources),
        weights_snapshot: Value::Object(weights_snapshot),
        formula_versions: json!({
            "historical_archive": {
                "note": reason,
                "profile": profile.map(|p| p.code.clone()),
                "reweighted": true,
            }
        }),
        source_metrics: json!({ "archived_period": period.code, "reweighted": true }),
        indicator_breakdown: json!({}),
        calculated_at_str: None,
        run_id: run_id.to_string(),
        actor_id,
        write_audit: false,
        reason: reason.to_string(),
        request: None,
    })
    .await
}

/// Targeted recalculation for employees belonging to a single KPI profile after admin confirms
/// a newly published source-weight version.
///
/// Enforces:
/// - Stale version check (`expected_version == latest_version`)
/// - Double-submission & concurrent-run protection (`confirmation_token` + PostgreSQL advisory lock)
/// - Period governance (`open`/`reopened` only; `locked` periods rejected; `end_date >= effective_date`)
/// - Targeted scope (NEVER touches employees of other KPI profiles)
/// - Immutable snapshot append + full audit trail (approval + outcome; never records success on failure)
#[allow(clippy::too_many_arguments)]
pub async fn recalculate_profile_weights(
    profile_id: i64,
    expected_version: i32,
    selected_period_ids: &[i64],
    confirmation_token: &str,
    actor_id: Option<i64>,
    reason: &str,
    request: Option<&Request>,
) -> laravel::Result<ProfileWeightRecalcReport> {
    let token = confirmation_token.trim().to_string();
    if token.is_empty() {
        invalid!(confirmation_token => "Token konfirmasi rekalkulasi wajib disertakan.");
    }
    if selected_period_ids.is_empty() {
        invalid!(period_ids => "Pilih minimal satu periode terbuka/dibuka kembali untuk direkalkulasi.");
    }

    let prof_row = db::query!("SELECT id, code, name FROM assessment_profiles WHERE id = {profile_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let profile_code: String = prof_row.try_get("code")?;
    let profile_name: String = prof_row.try_get("name")?;

    // 1. Stale version guard (Requirement 5.1 #17)
    let latest_ver: i32 = db::query!(
        "SELECT COALESCE(MAX(version), 0) FROM assessment_weights WHERE assessment_profile_id = {profile_id}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if latest_ver != expected_version {
        invalid!(
            expected_version => format!(
                "Versi bobot profil {} telah berubah menjadi v{} setelah dialog dibuka (dialog ini untuk v{}). Muat ulang pratinjau sebelum menyetujui rekalkulasi.",
                profile_code, latest_ver, expected_version
            )
        );
    }

    let eff_str_opt: Option<String> = db::query!(
        "SELECT TO_CHAR(effective_date, 'YYYY-MM-DD')
         FROM assessment_weights
         WHERE assessment_profile_id = {profile_id} AND version = {expected_version}
         LIMIT 1"
    )
    .scalar()
    .await?;
    let Some(eff_str) = eff_str_opt else {
        invalid!(expected_version => format!("Versi bobot v{expected_version} tidak ditemukan."));
    };
    let weight_eff_date = NaiveDate::parse_from_str(&eff_str, "%Y-%m-%d").unwrap_or_default();

    // 2. Idempotency & double-submission check (only block replay once completed; failed runs stay retryable)
    let already_done: i64 = db::query!(
        "SELECT COUNT(*) FROM audit_logs
         WHERE action = 'kpi_weight_recalculation_completed'
           AND auditable_id = {profile_id}
           AND CAST(new_values AS jsonb)->>'confirmation_token' = {token}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if already_done > 0 {
        invalid!(confirmation_token => "Konfirmasi rekalkulasi dengan token ini sudah diproses (pengiriman ganda dicegah).");
    }

    let profile_key = scoped_profile_lock_key(profile_id).await;
    let flight_key = format!("{profile_key}:{expected_version}:{token}");
    {
        let mut k_guard = in_flight_keys().lock().unwrap_or_else(|e| e.into_inner());
        if !k_guard.insert(flight_key.clone()) {
            invalid!(confirmation_token => "Proses rekalkulasi untuk konfirmasi ini sedang berjalan.");
        }
        let mut p_guard = in_flight_profiles().lock().unwrap_or_else(|e| e.into_inner());
        if !p_guard.insert(profile_key.clone()) {
            k_guard.remove(&flight_key);
            invalid!(confirmation_token => "Rekalkulasi lain sedang aktif pada profil KPI ini. Tunggu hingga selesai.");
        }
    }
    let _exec_guard = RecalcExecutionGuard { flight_key, profile_key };

    execute_targeted_weight_recalculation(
        profile_id,
        &profile_code,
        &profile_name,
        expected_version,
        weight_eff_date,
        &eff_str,
        selected_period_ids,
        &token,
        actor_id,
        reason,
        request,
    )
    .await
}

#[allow(clippy::too_many_arguments)]
async fn execute_targeted_weight_recalculation(
    profile_id: i64,
    profile_code: &str,
    profile_name: &str,
    expected_version: i32,
    weight_eff_date: NaiveDate,
    eff_str: &str,
    selected_period_ids: &[i64],
    token: &str,
    actor_id: Option<i64>,
    reason: &str,
    request: Option<&Request>,
) -> laravel::Result<ProfileWeightRecalcReport> {
    // Deduplicate & validate every selected period strictly against DB
    let mut unique_pids: Vec<i64> = Vec::new();
    let mut seen_p = HashSet::new();
    for &pid in selected_period_ids {
        if seen_p.insert(pid) {
            unique_pids.push(pid);
        }
    }

    let mut validated_periods: Vec<PeriodInfo> = Vec::with_capacity(unique_pids.len());
    let mut period_names: HashMap<i64, String> = HashMap::new();
    for pid in unique_pids {
        let row = db::query!(
            "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                    TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str, status
             FROM assessment_periods WHERE id = {pid} LIMIT 1"
        )
        .select_one()
        .await?;
        let Some(r) = row else {
            invalid!(period_ids => format!("Periode ID #{pid} tidak ditemukan."));
        };
        let p_code: String = r.try_get("code")?;
        let p_name: String = r.try_get("name")?;
        let s_str: String = r.try_get("s_str")?;
        let e_str: String = r.try_get("e_str")?;
        let p_status: String = r.try_get("status")?;
        let p_start = NaiveDate::parse_from_str(&s_str, "%Y-%m-%d").unwrap_or_default();
        let p_end = NaiveDate::parse_from_str(&e_str, "%Y-%m-%d").unwrap_or_default();

        if !matches!(p_status.as_str(), "open" | "reopened") {
            invalid!(
                period_ids => format!(
                    "Periode {} berstatus '{}' (terkunci) dan tidak boleh direkalkulasi sebelum reopen resmi.",
                    p_code, p_status
                )
            );
        }
        if p_end < weight_eff_date {
            invalid!(
                period_ids => format!(
                    "Periode {} berakhir pada {} (sebelum tanggal efektif bobot v{} yaitu {}).",
                    p_code, e_str, expected_version, eff_str
                )
            );
        }
        let winning_ver = resolve_effective_weight_version(profile_id, p_end).await?;
        if winning_ver != Some(expected_version) {
            invalid!(
                period_ids => format!(
                    "Periode {} tidak dikendalikan oleh bobot versi v{} pada tanggal akhir {}.",
                    p_code, expected_version, e_str
                )
            );
        }

        period_names.insert(pid, p_name);
        validated_periods.push(PeriodInfo {
            id: pid,
            code: p_code,
            start_date: p_start,
            end_date: p_end,
            status: p_status,
        });
    }
    // Keep result ordering consistent with confirmation preview (newest period first)
    validated_periods.sort_by(|a, b| b.end_date.cmp(&a.end_date).then_with(|| b.id.cmp(&a.id)));

    let approved_period_ids: Vec<i64> = validated_periods.iter().map(|p| p.id).collect();
    let approval_reason = if reason.trim().is_empty() {
        format!("Persetujuan admin rekalkulasi bobot profil {profile_code} v{expected_version}")
    } else {
        reason.trim().to_string()
    };

    // Audit Event #2: Admin approval before executing recalculation
    let approval_payload = json!({
        "profile_id": profile_id,
        "profile_code": profile_code,
        "weight_version": expected_version,
        "effective_date": eff_str,
        "period_ids": approved_period_ids,
        "confirmation_token": token,
    });
    audit::record(
        actor_id,
        "kpi_weight_recalculation_approved",
        AUDITABLE_PROFILE,
        Some(profile_id),
        None,
        Some(&approval_payload),
        Some(&approval_reason),
        None,
        request,
    )
    .await?;

    let mut outcomes = Vec::with_capacity(validated_periods.len());
    let mut succeeded_periods = 0usize;
    let mut failed_periods = 0usize;
    let mut total_employees_recalculated = 0usize;

    let mut updated_emp_ids: HashSet<i64> = HashSet::new();
    let mut succeeded_period_ids: Vec<i64> = Vec::new();

    for period in &validated_periods {
        let p_id = period.id;
        let p_name = period_names.get(&p_id).cloned().unwrap_or_else(|| period.code.clone());
        let run_id = generate_run_id("WGT");

        let res_emp_rows = db::query!(
            "SELECT r.employee_id, e.department_id, e.section_id, e.position_id
             FROM assessment_results r
             INNER JOIN employees e ON e.id = r.employee_id
             WHERE r.assessment_period_id = {p_id}
             ORDER BY r.employee_id ASC"
        )
        .select()
        .await?;
        let mut candidate_emp_ids: Vec<i64> = Vec::with_capacity(res_emp_rows.len());
        let mut base_assignments: HashMap<i64, (i64, Option<i64>, i64)> = HashMap::with_capacity(res_emp_rows.len());
        for r in &res_emp_rows {
            if let Ok(eid) = r.try_get::<i64>("employee_id") {
                candidate_emp_ids.push(eid);
                base_assignments.insert(
                    eid,
                    (
                        r.try_get("department_id")?,
                        r.try_get("section_id")?,
                        r.try_get("position_id")?,
                    ),
                );
            }
        }

        let prof_map = resolve_employee_profiles_at_batch(&candidate_emp_ids, period.end_date).await?;
        let target_emp_ids: Vec<i64> = candidate_emp_ids
            .into_iter()
            .filter(|eid| prof_map.get(eid).and_then(|p| p.as_ref()).map(|p| p.id) == Some(profile_id))
            .collect();

        // Detect which affected rows were historical archives (preserve verified source scores)
        let mut archived_emp_ids: HashSet<i64> = HashSet::new();
        let mut non_archived_emp_ids: Vec<i64> = Vec::new();
        if !target_emp_ids.is_empty() {
            let ids_json = serde_json::to_string(&target_emp_ids)?;
            let arch_rows = db::query!(
                "SELECT DISTINCT ON (employee_id) employee_id,
                        (CAST(formula_versions_json AS jsonb)->'historical_archive' IS NOT NULL) AS is_arch
                 FROM assessment_snapshots
                 WHERE assessment_period_id = {p_id}
                   AND employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
                 ORDER BY employee_id, version_number DESC"
            )
            .select()
            .await?;
            for ar in arch_rows {
                if ar.try_get::<bool>("is_arch").unwrap_or(false)
                    && let Ok(eid) = ar.try_get::<i64>("employee_id")
                {
                    archived_emp_ids.insert(eid);
                }
            }
            for &eid in &target_emp_ids {
                if !archived_emp_ids.contains(&eid) {
                    non_archived_emp_ids.push(eid);
                }
            }
        }

        let mut complete_count = 0usize;
        let mut pending_count = 0usize;
        let mut processed = 0usize;
        let mut period_error: Option<String> = None;

        let target_prof = prof_map.values().flatten().find(|p| p.id == profile_id).cloned();
        let target_weights_map = resolve_weights_map(target_prof.as_ref(), period.end_date).await?;

        // Build BatchEvalCache once per period for live non-archived employees (eliminates N+1 HRD & movement queries)
        let batch_cache_opt = if !non_archived_emp_ids.is_empty() {
            let end_str_p = period.end_date.format("%Y-%m-%d").to_string();
            let ids_json = serde_json::to_string(&non_archived_emp_ids)?;
            let mut assignments = base_assignments;
            let mov_rows = db::query!(
                "SELECT DISTINCT ON (employee_id)
                        employee_id, to_department_id, to_section_id, to_position_id
                 FROM employee_movements
                 WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
                   AND effective_date <= CAST({end_str_p} AS date)
                   AND (end_date IS NULL OR end_date >= CAST({end_str_p} AS date))
                 ORDER BY employee_id, effective_date DESC, id DESC"
            )
            .select()
            .await?;
            for mr in mov_rows {
                let eid: i64 = mr.try_get("employee_id")?;
                assignments.insert(
                    eid,
                    (
                        mr.try_get("to_department_id")?,
                        mr.try_get("to_section_id")?,
                        mr.try_get("to_position_id")?,
                    ),
                );
            }
            let (smv_enabled, hrd_evals) = tokio::try_join!(
                governance::is_smv_enabled(),
                async {
                    if target_weights_map["hrd"].weight_e2 > 0 || target_weights_map["hrd"].is_required {
                        hrd_scoring::evaluate_employees_batch(&non_archived_emp_ids, period.start_date, period.end_date)
                            .await
                    } else {
                        Ok(HashMap::new())
                    }
                },
            )?;
            let mut weights_by_profile = HashMap::new();
            weights_by_profile.insert(Some(profile_id), target_weights_map.clone());
            let mut hrd_formulas_by_profile = HashMap::new();
            hrd_formulas_by_profile.insert(profile_id, load_hrd_formulas_for_profile(profile_id, &end_str_p).await?);
            Some(BatchEvalCache {
                smv_enabled,
                assignments,
                profiles: prof_map,
                weights_by_profile,
                hrd_evals,
                hrd_formulas_by_profile,
            })
        } else {
            None
        };

        for chunk in target_emp_ids.chunks(RECALC_BATCH_SIZE) {
            for &eid in chunk {
                let step = if archived_emp_ids.contains(&eid) {
                    reweight_archived_result_with_period(
                        eid,
                        period,
                        target_prof.as_ref(),
                        &target_weights_map,
                        &run_id,
                        actor_id,
                        &approval_reason,
                    )
                    .await
                } else {
                    calculate_employee_with_period(
                        eid,
                        period,
                        &run_id,
                        actor_id,
                        false,
                        &approval_reason,
                        None,
                        batch_cache_opt.as_ref(),
                    )
                    .await
                };

                match step {
                    Ok(summary) => {
                        processed += 1;
                        updated_emp_ids.insert(eid);
                        if summary.completeness_status == "complete" {
                            complete_count += 1;
                        } else {
                            pending_count += 1;
                        }
                    }
                    Err(err) => {
                        period_error = Some(format!("Gagal menghitung ulang karyawan #{eid}: {err}"));
                        break;
                    }
                }
            }
            if period_error.is_some() {
                break;
            }
        }

        if let Some(err_msg) = period_error {
            failed_periods += 1;
            outcomes.push(PeriodRecalcOutcome {
                period_id: p_id,
                period_code: period.code.clone(),
                period_name: p_name,
                period_status: period.status.clone(),
                run_id,
                status: "failed",
                total_processed: processed,
                complete_count,
                pending_count,
                error: Some(err_msg),
            });
        } else {
            succeeded_periods += 1;
            succeeded_period_ids.push(p_id);
            total_employees_recalculated += processed;
            outcomes.push(PeriodRecalcOutcome {
                period_id: p_id,
                period_code: period.code.clone(),
                period_name: p_name,
                period_status: period.status.clone(),
                run_id,
                status: "success",
                total_processed: processed,
                complete_count,
                pending_count,
                error: None,
            });
        }
    }

    // Refresh downstream multi-year history & existing PKWTT recommendations for recalculated employees
    for &eid in &updated_emp_ids {
        let _ = crate::scoring::historical::sync_employee_history(eid, actor_id, false, None).await;
    }
    if !updated_emp_ids.is_empty() && !succeeded_period_ids.is_empty() {
        let pids_json = serde_json::to_string(&succeeded_period_ids)?;
        let eids_vec: Vec<i64> = updated_emp_ids.iter().copied().collect();
        let eids_json = serde_json::to_string(&eids_vec)?;
        let existing_recs = db::query!(
            "SELECT employee_id, assessment_period_id
             FROM kartap_recommendations
             WHERE assessment_period_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({pids_json} AS jsonb)))
               AND employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({eids_json} AS jsonb)))"
        )
        .select()
        .await?;
        for kr in existing_recs {
            if let (Ok(eid), Ok(pid)) = (kr.try_get::<i64>("employee_id"), kr.try_get::<i64>("assessment_period_id")) {
                let _ = crate::scoring::permanent::evaluate_employee_for_period(eid, pid, actor_id).await;
            }
        }
    }

    // Audit Event #3: Outcome audit (NEVER claim success when any period failed!)
    let outcome_action = if failed_periods == 0 {
        "kpi_weight_recalculation_completed"
    } else {
        "kpi_weight_recalculation_failed"
    };
    let outcome_payload = json!({
        "profile_id": profile_id,
        "profile_code": profile_code,
        "weight_version": expected_version,
        "effective_date": eff_str,
        "confirmation_token": token,
        "succeeded_periods": succeeded_periods,
        "failed_periods": failed_periods,
        "total_employees_recalculated": total_employees_recalculated,
        "outcomes": outcomes,
    });
    audit::record(
        actor_id,
        outcome_action,
        AUDITABLE_PROFILE,
        Some(profile_id),
        None,
        Some(&outcome_payload),
        Some(&approval_reason),
        None,
        request,
    )
    .await?;

    Ok(ProfileWeightRecalcReport {
        profile_id,
        profile_code: profile_code.to_string(),
        profile_name: profile_name.to_string(),
        weight_version: expected_version,
        effective_date: eff_str.to_string(),
        confirmation_token: token.to_string(),
        succeeded_periods,
        failed_periods,
        total_employees_recalculated,
        outcomes,
    })
}

/// Dynamic background synchronization triggered whenever KPI weights, indicators, or formulas
/// are modified in `/kpi`. Recalculates all affected open/reopened periods (`end_date >= effective_date`),
/// updates `assessment_results` + immutable `assessment_snapshots`, and automatically refreshes
/// downstream `employee_historical_performances` and existing `kartap_recommendations`.
pub async fn start_kpi_dynamic_recalc_async(
    profile_id: Option<i64>,
    effective_date: NaiveDate,
    actor_id: Option<i64>,
    reason: String,
    progress_key: String,
) -> laravel::Result<String> {
    let key = if progress_key.trim().is_empty() {
        format!("KPI-{}", generate_run_id("SYNC"))
    } else {
        progress_key.trim().to_string()
    };

    update_scoring_progress(ScoringProgressSnapshot {
        progress_key: key.clone(),
        total: 0,
        processed: 0,
        complete: 0,
        pending: 0,
        percent: 2,
        current_employee: None,
        status: "running".to_string(),
        message: "Memeriksa periode terbuka & karyawan terdampak perubahan KPI...".to_string(),
        updated_at_epoch: chrono::Utc::now().timestamp(),
    });

    let key_task = key.clone();
    laravel::task::spawn(async move {
        if let Err(err) = run_kpi_dynamic_recalc(profile_id, effective_date, actor_id, &reason, &key_task).await {
            update_scoring_progress(ScoringProgressSnapshot {
                progress_key: key_task.clone(),
                total: 0,
                processed: 0,
                complete: 0,
                pending: 0,
                percent: 0,
                current_employee: None,
                status: "error".to_string(),
                message: format!("Sinkronisasi dinamis gagal: {err}"),
                updated_at_epoch: chrono::Utc::now().timestamp(),
            });
        }
    });

    Ok(key)
}

async fn run_kpi_dynamic_recalc(
    profile_id: Option<i64>,
    effective_date: NaiveDate,
    actor_id: Option<i64>,
    reason: &str,
    progress_key: &str,
) -> laravel::Result<()> {
    // Deduplicate concurrent dynamic recalcs for the same profile using the DB-scoped in-flight profile set
    struct DynProfileGuard(String);
    impl Drop for DynProfileGuard {
        fn drop(&mut self) {
            let mut p_guard = in_flight_profiles().lock().unwrap_or_else(|e| e.into_inner());
            p_guard.remove(&self.0);
        }
    }
    let _profile_guard = if let Some(pid_lock) = profile_id {
        let p_key = scoped_profile_lock_key(pid_lock).await;
        let mut p_guard = in_flight_profiles().lock().unwrap_or_else(|e| e.into_inner());
        if !p_guard.insert(p_key.clone()) {
            update_scoring_progress(ScoringProgressSnapshot {
                progress_key: progress_key.to_string(),
                total: 0,
                processed: 0,
                complete: 0,
                pending: 0,
                percent: 100,
                current_employee: None,
                status: "done".to_string(),
                message: "Sinkronisasi KPI untuk profil ini sedang berjalan pada proses lain.".to_string(),
                updated_at_epoch: chrono::Utc::now().timestamp(),
            });
            return Ok(());
        }
        Some(DynProfileGuard(p_key))
    } else {
        None
    };

    let eff_str = effective_date.format("%Y-%m-%d").to_string();
    let p_rows = db::query!(
        "SELECT id, code, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str, status
         FROM assessment_periods
         WHERE status IN ('open', 'reopened')
           AND end_date >= CAST({eff_str} AS date)
         ORDER BY end_date DESC, id DESC"
    )
    .select()
    .await?;

    if p_rows.is_empty() {
        update_scoring_progress(ScoringProgressSnapshot {
            progress_key: progress_key.to_string(),
            total: 0,
            processed: 0,
            complete: 0,
            pending: 0,
            percent: 100,
            current_employee: None,
            status: "done".to_string(),
            message: "Konfigurasi KPI tersimpan. Belum ada periode terbuka yang terdampak.".to_string(),
            updated_at_epoch: chrono::Utc::now().timestamp(),
        });
        return Ok(());
    }

    let mut periods = Vec::with_capacity(p_rows.len());
    for pr in p_rows {
        let s_str: String = pr.try_get("s_str")?;
        let e_str: String = pr.try_get("e_str")?;
        periods.push(PeriodInfo {
            id: pr.try_get("id")?,
            code: pr.try_get("code")?,
            start_date: NaiveDate::parse_from_str(&s_str, "%Y-%m-%d").unwrap_or_default(),
            end_date: NaiveDate::parse_from_str(&e_str, "%Y-%m-%d").unwrap_or_default(),
            status: pr.try_get("status")?,
        });
    }

    let n_periods = periods.len();
    let mut updated_emp_ids: HashSet<i64> = HashSet::new();
    let mut affected_period_ids: Vec<i64> = Vec::new();
    let mut total_processed = 0usize;
    let mut total_complete = 0usize;
    let mut total_pending = 0usize;

    for (p_idx, period) in periods.iter().enumerate() {
        let end_str = period.end_date.format("%Y-%m-%d").to_string();
        let pid = period.id;

        update_scoring_progress(ScoringProgressSnapshot {
            progress_key: progress_key.to_string(),
            total: 0,
            processed: 0,
            complete: total_complete,
            pending: total_pending,
            percent: (5 + (p_idx * 75) / n_periods.max(1)).min(80) as u8,
            current_employee: None,
            status: "running".to_string(),
            message: format!(
                "Menyiapkan data periode {} ({}/{})...",
                period.code,
                p_idx + 1,
                n_periods
            ),
            updated_at_epoch: chrono::Utc::now().timestamp(),
        });

        let emp_rows = db::query!(
            "SELECT DISTINCT e.id, e.employee_code, e.full_name, e.department_id, e.section_id, e.position_id
             FROM employees e
             LEFT JOIN assessment_results r
               ON r.employee_id = e.id AND r.assessment_period_id = {pid}
             WHERE (
                 e.deleted_at IS NULL
                 AND e.employment_status IN ('active', 'probation')
                 AND e.join_date <= CAST({end_str} AS date)
             ) OR r.id IS NOT NULL
             ORDER BY e.employee_code ASC"
        )
        .select()
        .await?;

        let mut all_emp_ids = Vec::with_capacity(emp_rows.len());
        let mut emp_meta: HashMap<i64, (String, String)> = HashMap::with_capacity(emp_rows.len());
        let mut assignments: HashMap<i64, (i64, Option<i64>, i64)> = HashMap::with_capacity(emp_rows.len());
        for er in &emp_rows {
            let eid: i64 = er.try_get("id")?;
            all_emp_ids.push(eid);
            emp_meta.insert(eid, (er.try_get("employee_code")?, er.try_get("full_name")?));
            assignments.insert(
                eid,
                (
                    er.try_get("department_id")?,
                    er.try_get("section_id")?,
                    er.try_get("position_id")?,
                ),
            );
        }

        if all_emp_ids.is_empty() {
            continue;
        }

        let ids_json = serde_json::to_string(&all_emp_ids)?;
        let mov_rows = db::query!(
            "SELECT DISTINCT ON (employee_id)
                    employee_id, to_department_id, to_section_id, to_position_id
             FROM employee_movements
             WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
               AND effective_date <= CAST({end_str} AS date)
               AND (end_date IS NULL OR end_date >= CAST({end_str} AS date))
             ORDER BY employee_id, effective_date DESC, id DESC"
        )
        .select()
        .await?;
        for mr in mov_rows {
            let eid: i64 = mr.try_get("employee_id")?;
            assignments.insert(
                eid,
                (
                    mr.try_get("to_department_id")?,
                    mr.try_get("to_section_id")?,
                    mr.try_get("to_position_id")?,
                ),
            );
        }

        let profiles = resolve_employee_profiles_at_batch(&all_emp_ids, period.end_date).await?;

        // Filter strictly to target profile when `profile_id` is specified.
        let target_emp_ids: Vec<i64> = if let Some(t_pid) = profile_id {
            let existing_prof_emps: HashSet<i64> = db::query!(
                "SELECT employee_id FROM assessment_results
                 WHERE assessment_period_id = {pid} AND assessment_profile_id = {t_pid}"
            )
            .select()
            .await?
            .into_iter()
            .filter_map(|r| r.try_get::<i64>("employee_id").ok())
            .collect();

            all_emp_ids
                .iter()
                .copied()
                .filter(|eid| {
                    profiles.get(eid).and_then(|p| p.as_ref()).map(|p| p.id) == Some(t_pid)
                        || existing_prof_emps.contains(eid)
                })
                .collect()
        } else {
            all_emp_ids.clone()
        };

        if target_emp_ids.is_empty() {
            continue;
        }

        let (smv_enabled, hrd_evals) = tokio::try_join!(
            governance::is_smv_enabled(),
            hrd_scoring::evaluate_employees_batch(&target_emp_ids, period.start_date, period.end_date),
        )?;

        let mut weights_by_profile: HashMap<Option<i64>, HashMap<&'static str, ResolvedWeightRow>> = HashMap::new();
        let mut hrd_formulas_by_profile: HashMap<i64, Vec<(String, Value)>> = HashMap::new();
        let mut unique_profiles: HashMap<Option<i64>, Option<ResolvedProfile>> = HashMap::new();
        for eid in &target_emp_ids {
            let prof_opt = profiles.get(eid).cloned().flatten();
            let pid_opt = prof_opt.as_ref().map(|p| p.id);
            unique_profiles.entry(pid_opt).or_insert(prof_opt);
        }
        for (pid_opt, prof_opt) in unique_profiles {
            let w_map = resolve_weights_map(prof_opt.as_ref(), period.end_date).await?;
            weights_by_profile.insert(pid_opt, w_map);
            if let Some(p_id) = pid_opt {
                let formulas = load_hrd_formulas_for_profile(p_id, &end_str).await?;
                hrd_formulas_by_profile.insert(p_id, formulas);
            }
        }

        let batch_cache = BatchEvalCache {
            smv_enabled,
            assignments,
            profiles,
            weights_by_profile,
            hrd_evals,
            hrd_formulas_by_profile,
        };

        // Preserve verified historical archives during dynamic KPI sync (reweight stored source scores!)
        let target_ids_json = serde_json::to_string(&target_emp_ids)?;
        let mut archived_emp_ids: HashSet<i64> = HashSet::new();
        let arch_rows = db::query!(
            "SELECT DISTINCT ON (employee_id) employee_id,
                    (CAST(formula_versions_json AS jsonb)->'historical_archive' IS NOT NULL) AS is_arch
             FROM assessment_snapshots
             WHERE assessment_period_id = {pid}
               AND employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({target_ids_json} AS jsonb)))
             ORDER BY employee_id, version_number DESC"
        )
        .select()
        .await?;
        for ar in arch_rows {
            if ar.try_get::<bool>("is_arch").unwrap_or(false)
                && let Ok(eid) = ar.try_get::<i64>("employee_id")
            {
                archived_emp_ids.insert(eid);
            }
        }

        let run_id = generate_run_id("DYN");
        let p_total = target_emp_ids.len();
        let mut p_complete = 0usize;
        let mut p_pending = 0usize;

        for (idx, eid) in target_emp_ids.iter().copied().enumerate() {
            let res = if archived_emp_ids.contains(&eid) {
                let prof_opt = batch_cache.profiles.get(&eid).cloned().flatten();
                let w_map = batch_cache
                    .weights_by_profile
                    .get(&prof_opt.as_ref().map(|p| p.id))
                    .cloned()
                    .unwrap_or_default();
                reweight_archived_result_with_period(eid, period, prof_opt.as_ref(), &w_map, &run_id, actor_id, reason)
                    .await?
            } else {
                calculate_employee_with_period(eid, period, &run_id, actor_id, false, reason, None, Some(&batch_cache))
                    .await?
            };

            if res.completeness_status == "complete" {
                p_complete += 1;
                total_complete += 1;
            } else {
                p_pending += 1;
                total_pending += 1;
            }
            total_processed += 1;
            updated_emp_ids.insert(eid);

            let done = idx + 1;
            if done % 10 == 0 || done == p_total {
                let slice_start = 5 + (p_idx * 75) / n_periods.max(1);
                let slice_span = (75 / n_periods.max(1)).max(1);
                let pct = (slice_start + (done * slice_span) / p_total.max(1)).min(82) as u8;
                let emp_label = emp_meta.get(&eid).map(|(c, n)| format!("{n} ({c})"));
                update_scoring_progress(ScoringProgressSnapshot {
                    progress_key: progress_key.to_string(),
                    total: p_total,
                    processed: done,
                    complete: p_complete,
                    pending: p_pending,
                    percent: pct,
                    current_employee: emp_label,
                    status: "running".to_string(),
                    message: format!(
                        "Periode {} ({}/{}): memperbarui {done} / {p_total} karyawan...",
                        period.code,
                        p_idx + 1,
                        n_periods
                    ),
                    updated_at_epoch: chrono::Utc::now().timestamp(),
                });
            }
        }

        affected_period_ids.push(pid);

        let audit_v = json!({
            "calculation_run_id": run_id,
            "period_id": pid,
            "period_code": period.code,
            "profile_id": profile_id,
            "total_processed": p_total,
            "complete_count": p_complete,
            "pending_count": p_pending,
        });
        audit::record(
            actor_id,
            "kpi_dynamic_recalculation_completed",
            if profile_id.is_some() {
                AUDITABLE_PROFILE
            } else {
                AUDITABLE_PERIOD
            },
            profile_id.or(Some(pid)),
            None,
            Some(&audit_v),
            Some(reason),
            None,
            None,
        )
        .await?;
    }

    // Sync downstream Historical Performance for all recalculated employees
    let emp_vec: Vec<i64> = updated_emp_ids.into_iter().collect();
    let hist_total = emp_vec.len();
    for (idx, eid) in emp_vec.iter().copied().enumerate() {
        let _ = crate::scoring::historical::sync_employee_history(eid, actor_id, false, None).await;
        let done = idx + 1;
        if done % 25 == 0 || done == hist_total {
            let pct = (83 + (done * 12) / hist_total.max(1)).min(95) as u8;
            update_scoring_progress(ScoringProgressSnapshot {
                progress_key: progress_key.to_string(),
                total: hist_total,
                processed: done,
                complete: total_complete,
                pending: total_pending,
                percent: pct,
                current_employee: None,
                status: "running".to_string(),
                message: format!("Menyelaraskan Histori Performa ({done} / {hist_total} karyawan)..."),
                updated_at_epoch: chrono::Utc::now().timestamp(),
            });
        }
    }

    // Refresh existing PKWTT recommendations on affected open periods (only where already generated)
    for pid in &affected_period_ids {
        let has_recs: i64 =
            db::query!("SELECT COUNT(*) FROM kartap_recommendations WHERE assessment_period_id = {pid}")
                .scalar()
                .await?
                .unwrap_or(0);
        if has_recs > 0 {
            update_scoring_progress(ScoringProgressSnapshot {
                progress_key: progress_key.to_string(),
                total: total_processed,
                processed: total_processed,
                complete: total_complete,
                pending: total_pending,
                percent: 97,
                current_employee: None,
                status: "running".to_string(),
                message: "Menyelaraskan Rekomendasi PKWTT & Peringkat...".to_string(),
                updated_at_epoch: chrono::Utc::now().timestamp(),
            });
            let _ = crate::scoring::permanent::generate_for_period(*pid, actor_id, None).await;
        }
    }

    update_scoring_progress(ScoringProgressSnapshot {
        progress_key: progress_key.to_string(),
        total: total_processed,
        processed: total_processed,
        complete: total_complete,
        pending: total_pending,
        percent: 100,
        current_employee: None,
        status: "done".to_string(),
        message: format!(
            "Sinkronisasi dinamis selesai: {} periode terbuka, {} hasil karyawan ({} Complete, {} Pending), Histori Performa & Peringkat otomatis diperbarui.",
            affected_period_ids.len(),
            total_processed,
            total_complete,
            total_pending
        ),
        updated_at_epoch: chrono::Utc::now().timestamp(),
    });

    Ok(())
}

#[allow(dead_code)]
pub fn unused_helper_guard() {
    let _ = operations::round2_from_e4_local(0);
}
