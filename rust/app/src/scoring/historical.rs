use std::collections::{BTreeMap, HashMap};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use serde::Serialize;
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, format_e4, parse_e2, parse_e4, round2_from_e4};
use crate::kpi::runtime::resolve_profile_for_employee;
use crate::scoring::TrendDirection;

const AUDITABLE_EMPLOYEE: &str = r"App\Modules\Employee\Models\Employee";
const AUDITABLE_HISTORY: &str = r"App\Modules\Historical\Models\EmployeePerformanceHistory";

#[derive(Clone, Debug, Serialize)]
pub struct HistoricalBatchSyncSummary {
    pub employees_synced: usize,
    pub with_history_count: usize,
    pub multi_year_count: usize,
}

#[derive(Clone, Debug, Serialize)]
pub struct HistoricalTimelineEntry {
    pub year_index: i16,
    pub assessment_year: i16,
    pub period_start: String,
    pub period_end: String,
    pub periods_count: i16,
    pub average_score: String,
    pub applied_weight_pct: String,
    pub weighted_contribution: String,
    pub positions_held: Value,
    pub source_breakdown: Value,
}

#[derive(Clone, Debug, Serialize)]
pub struct HistoricalSummary {
    pub has_history: bool,
    pub years_count: usize,
    pub cumulative_score: Option<String>,
    pub trend_direction: TrendDirection,
    pub trend_delta: Option<String>,
    pub weighting_scheme_label: String,
    pub timeline: Vec<HistoricalTimelineEntry>,
}

/// Compute exact normalized chronological year weights summing to 100.00% (`10_000` e2).
/// Input order: chronological (`[oldest, ..., latest]`).
pub fn compute_normalized_year_weights_e2(
    year_count: usize,
    w_latest_e2: i128,
    w_prev_e2: i128,
    w_earlier_e2: i128,
) -> Vec<i128> {
    if year_count <= 1 {
        return vec![10_000];
    }
    if year_count == 2 {
        let sum_e2 = (w_latest_e2 + w_prev_e2).max(1);
        let norm_latest_e2 = round2_from_e4((w_latest_e2 * 1_000_000) / sum_e2);
        let norm_prev_e2 = 10_000 - norm_latest_e2;
        return vec![norm_prev_e2, norm_latest_e2];
    }

    let earlier_count = year_count - 2;
    let mut weights = Vec::with_capacity(year_count);
    let mut allocated_earlier = 0i128;
    for i in 0..earlier_count {
        if i == earlier_count - 1 {
            weights.push(w_earlier_e2 - allocated_earlier);
        } else {
            let w_e4 = (w_earlier_e2 * 100) / (earlier_count as i128);
            let w = round2_from_e4(w_e4);
            allocated_earlier += w;
            weights.push(w);
        }
    }
    weights.push(w_prev_e2);
    weights.push(w_latest_e2);
    weights
}

pub async fn sync_all_employees(
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<HistoricalBatchSyncSummary> {
    let rows = db::query!(
        "SELECT id FROM employees
         WHERE deleted_at IS NULL
           AND employment_status IN ('active', 'probation')
         ORDER BY employee_code ASC"
    )
    .select()
    .await?;

    let settings = governance::load_settings().await?;
    let mut with_history = 0usize;
    let mut multi_year = 0usize;
    for r in &rows {
        let eid: i64 = r.try_get("id")?;
        let summary = sync_employee_history_with_settings(eid, &settings, actor_id, false, None).await?;
        if summary.has_history {
            with_history += 1;
        }
        if summary.years_count >= 2 {
            multi_year += 1;
        }
    }

    let w_lbl = format!(
        "{}%/{}%/{}%",
        settings.historical_weight_latest_12m, settings.historical_weight_prev_12m, settings.historical_weight_earlier
    );
    let new_v = json!({
        "employees_synced": rows.len(),
        "with_history_count": with_history,
        "multi_year_count": multi_year,
    });
    audit::record(
        actor_id,
        "historical_performance_batch_synced",
        AUDITABLE_HISTORY,
        None,
        None,
        Some(&new_v),
        Some(&format!(
            "Sinkronisasi histori performa multi-tahun seluruh karyawan aktif (pembobotan {w_lbl})"
        )),
        None,
        request,
    )
    .await?;

    Ok(HistoricalBatchSyncSummary {
        employees_synced: rows.len(),
        with_history_count: with_history,
        multi_year_count: multi_year,
    })
}

async fn resolve_positions_held_during_year(
    employee_id: i64,
    year: i32,
    period_start: &str,
    period_end: &str,
) -> laravel::Result<Value> {
    let y_start = format!("{year:04}-01-01");
    let y_end = format!("{year:04}-12-31");

    let mov_rows = db::query!(
        "SELECT COALESCE(d.name, '—') AS dept_name,
                s.name AS sec_name,
                COALESCE(p.name, '—') AS pos_name,
                TO_CHAR(m.effective_date, 'YYYY-MM-DD') AS eff_str,
                TO_CHAR(m.end_date, 'YYYY-MM-DD') AS end_str
         FROM employee_movements m
         LEFT JOIN departments d ON d.id = m.to_department_id
         LEFT JOIN sections s ON s.id = m.to_section_id
         LEFT JOIN positions p ON p.id = m.to_position_id
         WHERE m.employee_id = {employee_id}
           AND m.effective_date <= CAST({y_end} AS date)
           AND (m.end_date IS NULL OR m.end_date >= CAST({y_start} AS date))
         ORDER BY m.effective_date ASC, m.id ASC"
    )
    .select()
    .await?;

    if mov_rows.is_empty() {
        let erow = db::query!(
            "SELECT COALESCE(d.name, '—') AS dept_name,
                    s.name AS sec_name,
                    COALESCE(p.name, '—') AS pos_name
             FROM employees e
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN sections s ON s.id = e.section_id
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE e.id = {employee_id}
             LIMIT 1"
        )
        .select_one()
        .await?;

        let pe_date =
            NaiveDate::parse_from_str(period_end, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());
        let profile = resolve_profile_for_employee(employee_id, pe_date).await?;
        let (d_name, s_name, p_name) = match erow {
            Some(r) => (
                r.try_get::<String>("dept_name")?,
                r.try_get::<Option<String>>("sec_name")?,
                r.try_get::<String>("pos_name")?,
            ),
            None => ("—".into(), None, "—".into()),
        };

        return Ok(json!([{
            "department": d_name,
            "section": s_name,
            "position": p_name,
            "kpi_profile": profile.map(|p| p.code),
            "from": period_start,
            "to": period_end,
        }]));
    }

    let y_start_date = NaiveDate::from_ymd_opt(year, 1, 1).unwrap_or_else(|| chrono::Local::now().date_naive());
    let y_end_date = NaiveDate::from_ymd_opt(year, 12, 31).unwrap_or(y_start_date);
    let mut list = Vec::with_capacity(mov_rows.len());
    for mr in mov_rows {
        let eff_str: String = mr.try_get("eff_str")?;
        let eff_d = NaiveDate::parse_from_str(&eff_str, "%Y-%m-%d").unwrap_or(y_start_date);
        // Clamp probe date into the evaluated year so prior-year movements resolve that year's active KPI profile.
        let probe = eff_d.max(y_start_date).min(y_end_date);
        let profile = resolve_profile_for_employee(employee_id, probe).await?;
        list.push(json!({
            "department": mr.try_get::<String>("dept_name")?,
            "section": mr.try_get::<Option<String>>("sec_name")?,
            "position": mr.try_get::<String>("pos_name")?,
            "kpi_profile": profile.map(|p| p.code),
            "from": eff_str,
            "to": mr.try_get::<Option<String>>("end_str")?,
        }));
    }

    Ok(Value::Array(list))
}

pub async fn sync_employee_history(
    employee_id: i64,
    actor_id: Option<i64>,
    write_audit: bool,
    request: Option<&Request>,
) -> laravel::Result<HistoricalSummary> {
    let settings = governance::load_settings().await?;
    sync_employee_history_with_settings(employee_id, &settings, actor_id, write_audit, request).await
}

async fn sync_employee_history_with_settings(
    employee_id: i64,
    settings: &governance::SystemSettingsValues,
    actor_id: Option<i64>,
    write_audit: bool,
    request: Option<&Request>,
) -> laravel::Result<HistoricalSummary> {
    let rows = db::query!(
        "SELECT TO_CHAR(p.start_date, 'YYYY-MM-DD') AS p_start,
                TO_CHAR(p.end_date, 'YYYY-MM-DD') AS p_end,
                EXTRACT(YEAR FROM p.end_date)::int AS p_year,
                CAST(r.final_score AS text) AS fs,
                CAST(r.hrd_score AS text) AS s_hrd,
                CAST(r.production_score AS text) AS s_prod,
                CAST(r.qc_score AS text) AS s_qc,
                CAST(r.ie_score AS text) AS s_ie,
                CAST(r.hse_score AS text) AS s_hse,
                CAST(r.five_s_score AS text) AS s_5s
         FROM assessment_results r
         INNER JOIN assessment_periods p ON p.id = r.assessment_period_id
         WHERE r.employee_id = {employee_id}
           AND r.completeness_status = 'complete'
           AND r.final_score IS NOT NULL
         ORDER BY p.end_date ASC, r.id ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        db::query!("DELETE FROM employee_performance_history WHERE employee_id = {employee_id}")
            .delete()
            .await?;
        return Ok(HistoricalSummary {
            has_history: false,
            years_count: 0,
            cumulative_score: None,
            trend_direction: TrendDirection::InsufficientData,
            trend_delta: None,
            weighting_scheme_label: "Belum Ada Data Lengkap".to_string(),
            timeline: Vec::new(),
        });
    }

    struct PeriodResultRow {
        p_start: String,
        p_end: String,
        final_e4: i128,
        sources_e4: [Option<i128>; 6],
    }

    let mut by_year: BTreeMap<i32, Vec<PeriodResultRow>> = BTreeMap::new();
    for r in rows {
        let year: i32 = r.try_get("p_year")?;
        let fs: String = r.try_get("fs")?;
        let cols = ["s_hrd", "s_prod", "s_qc", "s_ie", "s_hse", "s_5s"];
        let mut sources_e4 = [None; 6];
        for (idx, col) in cols.iter().enumerate() {
            if let Some(val) = r.try_get::<Option<String>>(*col)? {
                sources_e4[idx] = Some(parse_e4(&val));
            }
        }
        by_year.entry(year).or_default().push(PeriodResultRow {
            p_start: r.try_get("p_start")?,
            p_end: r.try_get("p_end")?,
            final_e4: parse_e4(&fs),
            sources_e4,
        });
    }

    let w_latest_e2 = i128::from(settings.historical_weight_latest_12m) * 100;
    let w_prev_e2 = i128::from(settings.historical_weight_prev_12m) * 100;
    let w_earlier_e2 = i128::from(settings.historical_weight_earlier) * 100;

    let year_count = by_year.len();
    let norm_weights_e2 = compute_normalized_year_weights_e2(year_count, w_latest_e2, w_prev_e2, w_earlier_e2);

    struct YearDraft {
        year_index: i16,
        assessment_year: i16,
        period_start: String,
        period_end: String,
        periods_count: i16,
        avg_e2: i128,
        applied_w_e2: i128,
        weighted_contrib_e4: i128,
        positions_held_json: String,
        source_breakdown_json: String,
    }

    let src_keys = ["hrd", "production", "qc", "ie", "hse", "five_s"];
    let mut drafts = Vec::with_capacity(year_count);
    let mut cumulative_sum_e4 = 0i128;

    for (idx, (&year, group)) in by_year.iter().enumerate() {
        let count = group.len() as i128;
        let mut sum_final_e4 = 0i128;
        let mut src_sums_e4 = [0i128; 6];
        let mut src_counts = [0i128; 6];

        let mut min_start = group[0].p_start.clone();
        let mut max_end = group[0].p_end.clone();

        for item in group {
            sum_final_e4 += item.final_e4;
            if item.p_start < min_start {
                min_start = item.p_start.clone();
            }
            if item.p_end > max_end {
                max_end = item.p_end.clone();
            }
            for i in 0..6 {
                if let Some(v) = item.sources_e4[i] {
                    src_sums_e4[i] += v;
                    src_counts[i] += 1;
                }
            }
        }

        let avg_e2 = round2_from_e4(sum_final_e4 / count);
        let applied_w_e2 = norm_weights_e2[idx];
        let weighted_contrib_e4 = ((avg_e2 * 100) * applied_w_e2) / 10_000;
        cumulative_sum_e4 += weighted_contrib_e4;

        let mut src_avgs = serde_json::Map::new();
        for i in 0..6 {
            let v = if src_counts[i] > 0 {
                Value::String(format_e2(round2_from_e4(src_sums_e4[i] / src_counts[i])))
            } else {
                Value::Null
            };
            src_avgs.insert(src_keys[i].to_string(), v);
        }

        let positions = resolve_positions_held_during_year(employee_id, year, &min_start, &max_end).await?;

        drafts.push(YearDraft {
            year_index: (idx + 1) as i16,
            assessment_year: year as i16,
            period_start: min_start,
            period_end: max_end,
            periods_count: group.len() as i16,
            avg_e2,
            applied_w_e2,
            weighted_contrib_e4,
            positions_held_json: positions.to_string(),
            source_breakdown_json: Value::Object(src_avgs).to_string(),
        });
    }

    let cumulative_score_e2 = round2_from_e4(cumulative_sum_e4);
    let cumulative_4dp = format_e4(cumulative_score_e2 * 100);
    let cumulative_2dp = format_e2(cumulative_score_e2);

    let trend_dir = if year_count >= 2 {
        let first_e2 = drafts[0].avg_e2;
        let latest_e2 = drafts[year_count - 1].avg_e2;
        let delta_e2 = latest_e2 - first_e2;
        if delta_e2 >= 200 {
            TrendDirection::Improving
        } else if delta_e2 <= -200 {
            TrendDirection::Declining
        } else {
            TrendDirection::Stable
        }
    } else {
        TrendDirection::InsufficientData
    };
    let trend_str = trend_dir.as_str().to_string();

    let keep_years_json = serde_json::to_string(&drafts.iter().map(|d| d.assessment_year).collect::<Vec<_>>())?;

    db::transaction(async move |tx| {
        db::query!(
            tx,
            "DELETE FROM employee_performance_history
             WHERE employee_id = {employee_id}
               AND assessment_year NOT IN (
                   SELECT value::smallint FROM jsonb_array_elements_text(CAST({keep_years_json} AS jsonb))
               )"
        )
        .delete()
        .await?;

        for d in drafts {
            let y_idx = d.year_index;
            let a_yr = d.assessment_year;
            let p_start = d.period_start;
            let p_end = d.period_end;
            let p_cnt = d.periods_count;
            let avg_4dp = format_e4(d.avg_e2 * 100);
            let w_2dp = format_e2(d.applied_w_e2);
            let wc_4dp = format_e4(d.weighted_contrib_e4);
            let cum_4 = cumulative_4dp.clone();
            let tr = trend_str.clone();
            let pos_j = d.positions_held_json;
            let src_j = d.source_breakdown_json;

            db::query!(
                tx,
                "INSERT INTO employee_performance_history
                    (employee_id, year_index, assessment_year, period_start, period_end,
                     periods_count, average_score, applied_weight_pct, weighted_contribution,
                     cumulative_score, trend_direction, positions_held_json, source_breakdown_json,
                     synced_at, created_at, updated_at)
                 VALUES
                    ({employee_id}, {y_idx}, {a_yr}, CAST({p_start} AS date), CAST({p_end} AS date),
                     {p_cnt}, CAST({avg_4dp} AS numeric(8,4)), CAST({w_2dp} AS numeric(6,2)),
                     CAST({wc_4dp} AS numeric(8,4)), CAST({cum_4} AS numeric(8,4)),
                     {tr}, CAST({pos_j} AS json), CAST({src_j} AS json),
                     NOW(), NOW(), NOW())
                 ON CONFLICT (employee_id, assessment_year) DO UPDATE SET
                    year_index = EXCLUDED.year_index,
                    period_start = EXCLUDED.period_start,
                    period_end = EXCLUDED.period_end,
                    periods_count = EXCLUDED.periods_count,
                    average_score = EXCLUDED.average_score,
                    applied_weight_pct = EXCLUDED.applied_weight_pct,
                    weighted_contribution = EXCLUDED.weighted_contribution,
                    cumulative_score = EXCLUDED.cumulative_score,
                    trend_direction = EXCLUDED.trend_direction,
                    positions_held_json = EXCLUDED.positions_held_json,
                    source_breakdown_json = EXCLUDED.source_breakdown_json,
                    synced_at = NOW(),
                    updated_at = NOW()"
            )
            .insert()
            .await?;
        }
        Ok(())
    })
    .await?;

    if write_audit {
        let new_v = json!({
            "years_count": year_count,
            "cumulative_score": cumulative_2dp,
            "trend_direction": trend_dir.as_str(),
        });
        audit::record(
            actor_id,
            "historical_performance_synced",
            AUDITABLE_EMPLOYEE,
            Some(employee_id),
            None,
            Some(&new_v),
            Some("Sinkronisasi histori performa multi-tahun karyawan"),
            None,
            request,
        )
        .await?;
    }

    get_employee_historical_summary(employee_id).await
}

pub async fn get_employee_historical_summary(employee_id: i64) -> laravel::Result<HistoricalSummary> {
    let rows = db::query!(
        "SELECT year_index, assessment_year,
                TO_CHAR(period_start, 'YYYY-MM-DD') AS p_start,
                TO_CHAR(period_end, 'YYYY-MM-DD') AS p_end,
                periods_count,
                CAST(average_score AS text) AS avg_str,
                CAST(applied_weight_pct AS text) AS w_str,
                CAST(weighted_contribution AS text) AS wc_str,
                CAST(cumulative_score AS text) AS cum_str,
                trend_direction,
                COALESCE(CAST(positions_held_json AS text), '[]') AS pos_json,
                CAST(source_breakdown_json AS text) AS src_json
         FROM employee_performance_history
         WHERE employee_id = {employee_id}
         ORDER BY assessment_year ASC"
    )
    .select()
    .await?;

    if rows.is_empty() {
        return Ok(HistoricalSummary {
            has_history: false,
            years_count: 0,
            cumulative_score: None,
            trend_direction: TrendDirection::InsufficientData,
            trend_delta: None,
            weighting_scheme_label: "Belum Ada Histori".to_string(),
            timeline: Vec::new(),
        });
    }

    let years_count = rows.len();
    let mut timeline = Vec::with_capacity(years_count);
    let mut latest_cum = None;
    let mut latest_trend = TrendDirection::InsufficientData;
    let mut first_avg_e2 = 0i128;
    let mut latest_avg_e2 = 0i128;

    for (idx, r) in rows.iter().enumerate() {
        let avg_raw: String = r.try_get("avg_str")?;
        let w_raw: String = r.try_get("w_str")?;
        let wc_raw: String = r.try_get("wc_str")?;
        let cum_raw: String = r.try_get("cum_str")?;
        let tr_raw: String = r.try_get("trend_direction")?;

        let avg_e2 = parse_e2(&avg_raw);
        if idx == 0 {
            first_avg_e2 = avg_e2;
        }
        latest_avg_e2 = avg_e2;
        latest_cum = Some(format_e2(parse_e2(&cum_raw)));
        latest_trend = TrendDirection::from_db(&tr_raw);

        let pos_v: Value = serde_json::from_str(&r.try_get::<String>("pos_json")?).unwrap_or_else(|_| json!([]));
        let src_v: Value = r
            .try_get::<Option<String>>("src_json")?
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!({}));

        timeline.push(HistoricalTimelineEntry {
            year_index: r.try_get("year_index")?,
            assessment_year: r.try_get("assessment_year")?,
            period_start: r.try_get("p_start")?,
            period_end: r.try_get("p_end")?,
            periods_count: r.try_get("periods_count")?,
            average_score: format_e2(avg_e2),
            applied_weight_pct: format_e2(parse_e2(&w_raw)),
            weighted_contribution: format_e2(round2_from_e4(parse_e4(&wc_raw))),
            positions_held: pos_v,
            source_breakdown: src_v,
        });
    }

    let trend_delta = if years_count >= 2 {
        Some(format_e2(latest_avg_e2 - first_avg_e2))
    } else {
        None
    };

    let weighting_scheme_label = if years_count >= 3 {
        let w_latest = timeline
            .last()
            .map(|t| t.applied_weight_pct.as_str())
            .unwrap_or("50.00");
        let w_prev = timeline
            .get(years_count - 2)
            .map(|t| t.applied_weight_pct.as_str())
            .unwrap_or("30.00");
        let earlier_e2: i128 = timeline[..years_count - 2]
            .iter()
            .map(|t| parse_e2(&t.applied_weight_pct))
            .sum();
        format!(
            "Standar 3+ Thn ({}% / {}% / {}%)",
            w_latest.trim_end_matches(".00"),
            w_prev.trim_end_matches(".00"),
            format_e2(earlier_e2).trim_end_matches(".00")
        )
    } else if years_count == 2 {
        let w_latest = timeline
            .last()
            .map(|t| t.applied_weight_pct.as_str())
            .unwrap_or("62.50");
        let w_prev = timeline
            .first()
            .map(|t| t.applied_weight_pct.as_str())
            .unwrap_or("37.50");
        format!(
            "Normalisasi 2 Thn ({}% / {}%)",
            w_latest.trim_end_matches('0').trim_end_matches('.'),
            w_prev.trim_end_matches('0').trim_end_matches('.')
        )
    } else {
        "Normalisasi 1 Thn (100%)".to_string()
    };

    Ok(HistoricalSummary {
        has_history: true,
        years_count,
        cumulative_score: latest_cum,
        trend_direction: latest_trend,
        trend_delta,
        weighting_scheme_label,
        timeline,
    })
}

/// Bulk lookup historical cumulative scores, year counts, and trends indexed by `employee_id`.
/// Uses `DISTINCT ON (employee_id) ... ORDER BY assessment_year DESC` so trend & cumulative score
/// always come from the latest synced year rather than alphabetical `MAX()`.
pub async fn load_historical_lookup() -> laravel::Result<HashMap<i64, (usize, Option<String>, TrendDirection)>> {
    let rows = db::query!(
        "SELECT DISTINCT ON (employee_id)
                employee_id,
                COUNT(*) OVER (PARTITION BY employee_id)::bigint AS ycnt,
                CAST(cumulative_score AS text) AS cum_str,
                trend_direction AS tr_str
         FROM employee_performance_history
         ORDER BY employee_id ASC, assessment_year DESC, id DESC"
    )
    .select()
    .await?;

    let mut map = HashMap::with_capacity(rows.len());
    for r in rows {
        let eid: i64 = r.try_get("employee_id")?;
        let ycnt: i64 = r.try_get("ycnt")?;
        let cum = r.try_get::<Option<String>>("cum_str")?.map(|s| format_e2(parse_e2(&s)));
        let tr = TrendDirection::from_db(&r.try_get::<Option<String>>("tr_str")?.unwrap_or_default());
        map.insert(eid, (ycnt as usize, cum, tr));
    }
    Ok(map)
}
