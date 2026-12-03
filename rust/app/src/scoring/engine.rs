use std::collections::{BTreeMap, HashMap};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{self as hrd_scoring, format_e2, format_e4, parse_e2, parse_e4, round2_from_e4};
use crate::kpi::AssessmentSource;
use crate::kpi::runtime::{ResolvedProfile, resolve_profile_for_employee};
use crate::operations::{self, ModuleEvaluation, five_s, hse, ie, production, qc};
use crate::scoring::{compute_snapshot_hash, format_opt_e2};

const AUDITABLE_PERIOD: &str = r"App\Modules\Scoring\Models\AssessmentPeriod";
const AUDITABLE_RESULT: &str = r"App\Modules\Scoring\Models\AssessmentResult";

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

async fn resolve_weights_map(
    profile: Option<&ResolvedProfile>,
    target_date: NaiveDate,
) -> laravel::Result<HashMap<&'static str, ResolvedWeightRow>> {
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

    let Some(prof) = profile else {
        return Ok(map);
    };

    let pid = prof.id;
    let d_str = target_date.format("%Y-%m-%d").to_string();
    let latest_ver: i32 = db::query!(
        "SELECT COALESCE(MAX(version), 0) FROM assessment_weights
         WHERE assessment_profile_id = {pid}
           AND effective_date <= CAST({d_str} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    if latest_ver <= 0 {
        return Ok(map);
    }
    let ver = latest_ver;

    let rows = db::query!(
        "SELECT source_module, CAST(weight_pct AS text) AS wp_str, is_required, version
         FROM assessment_weights
         WHERE assessment_profile_id = {pid} AND version = {ver}
         ORDER BY source_module ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        return Ok(map);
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
    let uniq = now.timestamp_subsec_nanos() % 0xFF_FFFF;
    format!("{prefix}-{}-{uniq:06X}", now.format("%Y%m%d%H%M%S"))
}

pub async fn calculate_period(
    period_id: i64,
    actor_id: Option<i64>,
    reason: &str,
    request: Option<&Request>,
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
        "SELECT id FROM employees
         WHERE deleted_at IS NULL
           AND employment_status IN ('active', 'probation')
           AND join_date <= CAST({end_str} AS date)
         ORDER BY employee_code ASC"
    )
    .select()
    .await?;

    let mut complete_count = 0usize;
    let mut pending_count = 0usize;

    for er in &emp_rows {
        let eid: i64 = er.try_get("id")?;
        let res = calculate_employee_with_period(
            eid,
            &period,
            &run_id,
            actor_id,
            false,
            "Kalkulasi otomatis batch periode EPMS",
            None,
        )
        .await?;
        if res.completeness_status == "complete" {
            complete_count += 1;
        } else {
            pending_count += 1;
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
    calculate_employee_with_period(employee_id, &period, &run_id, actor_id, write_audit, reason, request).await
}

struct NormalizedModuleEval {
    is_complete: bool,
    total_score_4dp: Option<String>,
    missing_reasons: Vec<String>,
    metrics: Value,
    indicators: Value,
    executed_formulas: BTreeMap<String, Value>,
}

async fn calculate_employee_with_period(
    employee_id: i64,
    period: &PeriodInfo,
    run_id: &str,
    actor_id: Option<i64>,
    write_audit: bool,
    reason: &str,
    request: Option<&Request>,
) -> laravel::Result<CalculatedResultSummary> {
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

    // Evaluate all 6 operational sources concurrently within the module logic
    let hrd_opt = hrd_scoring::evaluate_employee(employee_id, period.start_date, period.end_date)
        .await?
        .ok_or_else(|| laravel::abort(404))?;

    let mut evals: HashMap<&'static str, NormalizedModuleEval> = HashMap::new();
    evals.insert(
        "hrd",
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
        },
    );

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

    insert_op_eval(
        &mut evals,
        "production",
        production::evaluate(employee_id, period.start_date, period.end_date).await?,
    );
    insert_op_eval(
        &mut evals,
        "qc",
        qc::evaluate(employee_id, period.start_date, period.end_date).await?,
    );
    insert_op_eval(
        &mut evals,
        "ie",
        ie::evaluate(employee_id, period.start_date, period.end_date).await?,
    );
    insert_op_eval(
        &mut evals,
        "hse",
        hse::evaluate(employee_id, period.start_date, period.end_date).await?,
    );
    insert_op_eval(
        &mut evals,
        "five_s",
        five_s::evaluate(employee_id, period.start_date, period.end_date).await?,
    );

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

        if w.is_required && !ev.is_complete {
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
                "source_score": ev.total_score_4dp,
                "weighted_contribution": contribution_str,
                "is_complete": ev.is_complete,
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
    let smv_enabled = governance::is_smv_enabled().await?;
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
        let end_str = period.end_date.format("%Y-%m-%d").to_string();
        let hrd_inds = db::query!(
            "SELECT id, code, name FROM assessment_indicators
             WHERE assessment_profile_id = {pid} AND source_module = 'hrd' AND is_active = true
             ORDER BY id ASC"
        )
        .select()
        .await?;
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
                formula_versions.insert(
                    code,
                    json!({
                        "indicator_name": ind_name,
                        "source_module": "hrd",
                        "version": fr.try_get::<i32>("version")?,
                        "formula_type": fr.try_get::<String>("formula_type")?,
                        "formula_expression": fr.try_get::<String>("formula_expression")?,
                        "effective_date": fr.try_get::<String>("eff_str")?,
                    }),
                );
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

    let mut weighted_final_sum_e4: i128 = 0;
    let mut weights_snapshot = serde_json::Map::new();
    let mut src_4dp: HashMap<&'static str, Option<String>> = HashMap::new();

    for src in AssessmentSource::ALL {
        let key = src.as_str();
        let w = &weights_map[key];
        let raw_s = source_scores.get(key).copied().unwrap_or("0.00");
        let sc_e4 = parse_e4(raw_s);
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
    }

    let final_score_4dp = format_e4(round2_from_e4(weighted_final_sum_e4.clamp(0, 1_000_000)) * 100);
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
        final_score: Some(final_score_4dp),
        completeness_status: "complete".to_string(),
        missing_sources: json!([]),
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
        write_audit: false,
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

#[allow(dead_code)]
pub fn unused_helper_guard() {
    let _ = operations::round2_from_e4_local(0);
}
