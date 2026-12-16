use std::collections::HashMap;

use chrono::Months;
use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::{IntoResponse, Response};
use laravel::inertia::{self, props};
use laravel::prelude::*;
use serde::Serialize;

use crate::governance;
use crate::hrd::scoring::{format_e2, parse_e4, round2_from_e4};
use crate::models::User;
use crate::scoring::{ScoreCategory, format_opt_e2};

#[laravel::query]
pub struct DashboardQuery {
    pub period_id: Option<i64>,
}

#[derive(Serialize)]
struct PeriodOption {
    id: i64,
    code: String,
    name: String,
    period_type: String,
    start_date: String,
    end_date: String,
    status: String,
}

#[derive(Serialize)]
struct SourceCompletenessCard {
    key: &'static str,
    label: &'static str,
    covered_count: i64,
    denominator: i64,
}

#[derive(Serialize)]
struct ScoreBandBucket {
    code: &'static str,
    label: &'static str,
    color: &'static str,
    count: usize,
}

#[derive(Serialize)]
struct DeptScoreBar {
    department_name: String,
    average_score: String,
    complete_count: usize,
}

#[derive(Serialize)]
struct YearTrendPoint {
    year: String,
    average_score: String,
    employees_count: usize,
}

#[derive(Serialize)]
struct ExpiringContractItem {
    id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    contract_end: String,
}

#[derive(Serialize)]
struct TopCandidateItem {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
    position_name: String,
    tenure_months: i32,
    cumulative_score: Option<String>,
    management_decision: String,
}

#[derive(Serialize)]
struct PendingSampleItem {
    id: i64,
    employee_id: i64,
    employee_code: String,
    full_name: String,
    department_name: String,
}

#[derive(Serialize)]
struct RecentMovementItem {
    id: i64,
    employee_code: String,
    full_name: String,
    movement_type: String,
    effective_date: String,
    to_department: String,
    to_position: String,
}

#[laravel::auth::page(home)]
pub async fn show(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<DashboardQuery>,
) -> laravel::Result<Response> {
    if user.is_self_service_only().await? {
        return Ok(Redirect::to("/my-profile").into_response());
    }
    let roles = user.roles().await?;
    let permissions = user.permissions().await?;
    let settings = governance::load_settings().await?;

    let period_rows = db::query!(
        "SELECT id, code, name, period_type,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str, status
         FROM assessment_periods
         ORDER BY end_date DESC, id DESC"
    )
    .select()
    .await?;

    let mut periods = Vec::with_capacity(period_rows.len());
    for r in period_rows {
        periods.push(PeriodOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            period_type: r.try_get("period_type")?,
            start_date: r.try_get("s_str")?,
            end_date: r.try_get("e_str")?,
            status: r.try_get("status")?,
        });
    }

    let selected_idx = query
        .period_id
        .and_then(|pid| periods.iter().position(|p| p.id == pid))
        .unwrap_or(0);
    let selected_period_id = periods.get(selected_idx).map(|p| p.id);
    let p_start = periods
        .get(selected_idx)
        .map(|p| p.start_date.clone())
        .unwrap_or_else(|| "2026-11-01".to_string());
    let p_end = periods
        .get(selected_idx)
        .map(|p| p.end_date.clone())
        .unwrap_or_else(|| "2026-11-30".to_string());

    let today = chrono::Local::now().date_naive();
    let today_str = today.format("%Y-%m-%d").to_string();
    let warn_end_str = (today + chrono::Duration::days(i64::from(settings.contract_expiry_warning_days)))
        .format("%Y-%m-%d")
        .to_string();
    let tenure_cutoff = today
        .checked_sub_months(Months::new(settings.min_tenure_months_for_kartap.max(0) as u32))
        .unwrap_or(today)
        .format("%Y-%m-%d")
        .to_string();

    let total_employees: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation')"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let contract_employees: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation') AND employment_type = 'pkwt'"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let permanent_employees: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation') AND employment_type = 'pkwtt'"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let probation_type_count: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation') AND employment_type = 'probation'"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let daily_type_count: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation') AND employment_type = 'daily'"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let potential_permanent_count: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status = 'active' AND employment_type = 'pkwt'
           AND join_date <= CAST({tenure_cutoff} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let expiring_count: i64 = db::query!(
        "SELECT COUNT(*) FROM employees
         WHERE deleted_at IS NULL AND employment_status IN ('active', 'probation')
           AND employment_type = 'pkwt'
           AND contract_end IS NOT NULL
           AND contract_end >= CAST({today_str} AS date)
           AND contract_end <= CAST({warn_end_str} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let exp_rows = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, COALESCE(d.name, '—') AS dept_name,
                TO_CHAR(e.contract_end, 'YYYY-MM-DD') AS c_end
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE e.deleted_at IS NULL AND e.employment_status IN ('active', 'probation')
           AND e.employment_type = 'pkwt'
           AND e.contract_end IS NOT NULL
           AND e.contract_end >= CAST({today_str} AS date)
           AND e.contract_end <= CAST({warn_end_str} AS date)
         ORDER BY e.contract_end ASC LIMIT 6"
    )
    .select()
    .await?;
    let mut expiring_contracts = Vec::with_capacity(exp_rows.len());
    for r in exp_rows {
        expiring_contracts.push(ExpiringContractItem {
            id: r.try_get("id")?,
            employee_code: r.try_get("employee_code")?,
            full_name: r.try_get("full_name")?,
            department_name: r.try_get("dept_name")?,
            contract_end: r.try_get("c_end")?,
        });
    }

    // 6-source operational completeness counts
    let hrd_cov: i64 = db::query!(
        "SELECT COUNT(DISTINCT employee_id) FROM attendance_records
         WHERE attendance_date >= CAST({p_start} AS date) AND attendance_date <= CAST({p_end} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    let prod_cov: i64 = if settings.enable_smv_module {
        db::query!(
            "SELECT COUNT(DISTINCT employee_id) FROM production_records
             WHERE record_date >= CAST({p_start} AS date) AND record_date <= CAST({p_end} AS date)"
        )
        .scalar()
        .await?
        .unwrap_or(0)
    } else {
        db::query!(
            "SELECT COUNT(DISTINCT department_id) FROM line_production_records
             WHERE record_date >= CAST({p_start} AS date) AND record_date <= CAST({p_end} AS date)"
        )
        .scalar()
        .await?
        .unwrap_or(0)
    };
    let qc_cov: i64 = if settings.enable_smv_module {
        db::query!(
            "SELECT COUNT(DISTINCT employee_id) FROM qc_inspections
             WHERE inspection_date >= CAST({p_start} AS date) AND inspection_date <= CAST({p_end} AS date)"
        )
        .scalar()
        .await?
        .unwrap_or(0)
    } else {
        db::query!(
            "SELECT COUNT(DISTINCT department_id) FROM line_qc_inspections
             WHERE inspection_date >= CAST({p_start} AS date) AND inspection_date <= CAST({p_end} AS date)"
        )
        .scalar()
        .await?
        .unwrap_or(0)
    };
    let ie_cov: i64 = db::query!("SELECT COUNT(DISTINCT employee_id) FROM employee_skills")
        .scalar()
        .await?
        .unwrap_or(0);
    let hse_cov: i64 = db::query!(
        "SELECT COUNT(DISTINCT employee_id) FROM safety_inspections
         WHERE attribution_scope = 'individual' AND employee_id IS NOT NULL
           AND inspection_date >= CAST({p_start} AS date) AND inspection_date <= CAST({p_end} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    let fs_cov: i64 = db::query!(
        "SELECT COUNT(DISTINCT employee_id) FROM five_s_audits
         WHERE attribution_scope = 'individual' AND employee_id IS NOT NULL
           AND audit_date >= CAST({p_start} AS date) AND audit_date <= CAST({p_end} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    let active_prod_lines: i64 = if settings.enable_smv_module {
        total_employees
    } else {
        db::query!(
            "SELECT COUNT(DISTINCT d.id)
             FROM departments d
             INNER JOIN employees e ON e.department_id = d.id
                AND e.deleted_at IS NULL
                AND e.employment_status IN ('active', 'probation')
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE d.is_active = true
               AND (
                   d.code ILIKE 'SEW-%'
                   OR LOWER(COALESCE(p.job_family, '')) IN (
                       'sewing', 'production', 'production_sewing', 'cutting', 'production_cutting',
                       'finishing', 'production_finishing', 'packing', 'laundry', 'sample_room'
                   )
               )"
        )
        .scalar()
        .await?
        .unwrap_or(0)
        .max(prod_cov)
        .max(qc_cov)
        .max(1)
    };

    let source_progress = vec![
        SourceCompletenessCard {
            key: "hrd",
            label: "HRD (Absensi & SP)",
            covered_count: hrd_cov,
            denominator: total_employees,
        },
        SourceCompletenessCard {
            key: "production",
            label: if settings.enable_smv_module {
                "Produksi (SMV Individu)"
            } else {
                "Produksi (Line Log)"
            },
            covered_count: prod_cov,
            denominator: active_prod_lines,
        },
        SourceCompletenessCard {
            key: "qc",
            label: if settings.enable_smv_module {
                "QC (Individu)"
            } else {
                "QC (Line Log)"
            },
            covered_count: qc_cov,
            denominator: active_prod_lines,
        },
        SourceCompletenessCard {
            key: "ie",
            label: "IE Skill Matrix",
            covered_count: ie_cov,
            denominator: total_employees,
        },
        SourceCompletenessCard {
            key: "hse",
            label: "HSE (K3 Individu)",
            covered_count: hse_cov,
            denominator: total_employees,
        },
        SourceCompletenessCard {
            key: "five_s",
            label: "Audit 5R (Individu)",
            covered_count: fs_cov,
            denominator: total_employees,
        },
    ];

    // Scoring breakdown & distribution for selected period
    let mut scoring_complete_count = 0usize;
    let mut scoring_pending_count = total_employees as usize;
    let mut company_average_score: Option<String> = None;
    let mut band_counts: [usize; 7] = [0; 7];
    let mut dept_buckets: HashMap<String, (i128, usize)> = HashMap::new();
    let mut pending_sample = Vec::new();
    let mut eligible_permanent_count = 0i64;
    let mut top_permanent_candidates = Vec::new();

    if let Some(sp_id) = selected_period_id {
        let res_rows = db::query!(
            "SELECT r.id, r.employee_id, e.employee_code, e.full_name,
                    COALESCE(d.name, 'Lainnya') AS dept_name,
                    CAST(r.final_score AS text) AS fs, r.completeness_status
             FROM assessment_results r
             INNER JOIN employees e ON e.id = r.employee_id AND e.deleted_at IS NULL
             LEFT JOIN departments d ON d.id = r.department_id_at_period
             WHERE r.assessment_period_id = {sp_id}"
        )
        .select()
        .await?;

        let has_results = !res_rows.is_empty();
        let mut comp_sum_e4 = 0i128;
        let mut comp_cnt = 0usize;
        let mut pend_cnt = 0usize;

        for r in res_rows {
            let cs: String = r.try_get("completeness_status")?;
            let fs_opt: Option<String> = r.try_get("fs")?;
            let is_comp = cs == "complete" && fs_opt.is_some();

            if is_comp {
                comp_cnt += 1;
                let fs_str = fs_opt.as_deref().unwrap_or("0");
                let fs_e4 = parse_e4(fs_str);
                comp_sum_e4 += fs_e4;
                let dname: String = r.try_get("dept_name")?;
                let bucket = dept_buckets.entry(dname).or_insert((0, 0));
                bucket.0 += fs_e4;
                bucket.1 += 1;

                let cat = ScoreCategory::from_score(format_opt_e2(Some(fs_str)).as_deref());
                if let Some(pos) = ScoreCategory::ALL.iter().position(|c| *c == cat) {
                    band_counts[pos] += 1;
                }
            } else {
                pend_cnt += 1;
                band_counts[6] += 1;
                if pending_sample.len() < 6 {
                    pending_sample.push(PendingSampleItem {
                        id: r.try_get("id")?,
                        employee_id: r.try_get("employee_id")?,
                        employee_code: r.try_get("employee_code")?,
                        full_name: r.try_get("full_name")?,
                        department_name: r.try_get("dept_name")?,
                    });
                }
            }
        }

        if has_results {
            scoring_complete_count = comp_cnt;
            scoring_pending_count = pend_cnt;
            if comp_cnt > 0 {
                company_average_score = Some(format_e2(round2_from_e4(comp_sum_e4 / (comp_cnt as i128))));
            }
        }

        eligible_permanent_count = db::query!(
            "SELECT COUNT(*) FROM kartap_recommendations kr
             INNER JOIN employees e ON e.id = kr.employee_id AND e.deleted_at IS NULL
             WHERE kr.assessment_period_id = {sp_id} AND kr.eligibility_passed = true"
        )
        .scalar()
        .await?
        .unwrap_or(0);

        let top_rows = db::query!(
            "SELECT kr.id, kr.employee_id, e.employee_code, e.full_name,
                    COALESCE(d.name, '—') AS dept_name, COALESCE(p.name, '—') AS pos_name,
                    kr.tenure_months, CAST(kr.cumulative_score AS text) AS cum_str,
                    kr.management_decision
             FROM kartap_recommendations kr
             INNER JOIN employees e ON e.id = kr.employee_id AND e.deleted_at IS NULL
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN positions p ON p.id = e.position_id
             WHERE kr.assessment_period_id = {sp_id} AND kr.eligibility_passed = true
             ORDER BY kr.cumulative_score DESC NULLS LAST
             LIMIT 6"
        )
        .select()
        .await?;
        for tr in top_rows {
            top_permanent_candidates.push(TopCandidateItem {
                id: tr.try_get("id")?,
                employee_id: tr.try_get("employee_id")?,
                employee_code: tr.try_get("employee_code")?,
                full_name: tr.try_get("full_name")?,
                department_name: tr.try_get("dept_name")?,
                position_name: tr.try_get("pos_name")?,
                tenure_months: tr.try_get("tenure_months")?,
                cumulative_score: format_opt_e2(tr.try_get::<Option<String>>("cum_str")?.as_deref()),
                management_decision: tr.try_get("management_decision")?,
            });
        }
    }

    let company_cat = ScoreCategory::from_score(company_average_score.as_deref());
    let score_distribution: Vec<ScoreBandBucket> = ScoreCategory::ALL
        .iter()
        .enumerate()
        .map(|(i, cat)| ScoreBandBucket {
            code: cat.as_str(),
            label: cat.dist_label(),
            color: cat.color(),
            count: band_counts[i],
        })
        .collect();

    let mut dept_scores: Vec<(i128, DeptScoreBar)> = dept_buckets
        .into_iter()
        .map(|(name, (sum_e4, cnt))| {
            let avg_e2 = round2_from_e4(sum_e4 / (cnt.max(1) as i128));
            (
                avg_e2,
                DeptScoreBar {
                    department_name: name,
                    average_score: format_e2(avg_e2),
                    complete_count: cnt,
                },
            )
        })
        .collect();
    dept_scores.sort_by_key(|(avg, _)| std::cmp::Reverse(*avg));
    let department_scores: Vec<DeptScoreBar> = dept_scores.into_iter().map(|(_, b)| b).collect();

    // Multi-year trend chart (aggregated directly in SQL)
    let hist_rows = db::query!(
        "SELECT h.assessment_year,
                COUNT(*)::bigint AS emp_cnt,
                CAST(ROUND(AVG(h.average_score), 2) AS text) AS avg_str
         FROM employee_performance_history h
         INNER JOIN employees e ON e.id = h.employee_id AND e.deleted_at IS NULL
         GROUP BY h.assessment_year
         ORDER BY h.assessment_year ASC"
    )
    .select()
    .await?;
    let mut multi_year_trend: Vec<YearTrendPoint> = Vec::with_capacity(hist_rows.len());
    for hr in hist_rows {
        let yr: i16 = hr.try_get("assessment_year")?;
        let cnt: i64 = hr.try_get("emp_cnt")?;
        let avg_opt: Option<String> = hr.try_get("avg_str")?;
        multi_year_trend.push(YearTrendPoint {
            year: yr.to_string(),
            average_score: format_opt_e2(avg_opt.as_deref()).unwrap_or_else(|| "0.00".to_string()),
            employees_count: cnt.max(0) as usize,
        });
    }

    // Recent movements
    let mov_rows = db::query!(
        "SELECT m.id, e.employee_code, e.full_name, m.movement_type,
                TO_CHAR(m.effective_date, 'YYYY-MM-DD') AS eff_str,
                COALESCE(d.name, '—') AS dept_name, COALESCE(p.name, '—') AS pos_name
         FROM employee_movements m
         INNER JOIN employees e ON e.id = m.employee_id AND e.deleted_at IS NULL
         LEFT JOIN departments d ON d.id = m.to_department_id
         LEFT JOIN positions p ON p.id = m.to_position_id
         ORDER BY m.effective_date DESC, m.id DESC
         LIMIT 6"
    )
    .select()
    .await?;
    let mut recent_movements = Vec::with_capacity(mov_rows.len());
    for mr in mov_rows {
        recent_movements.push(RecentMovementItem {
            id: mr.try_get("id")?,
            employee_code: mr.try_get("employee_code")?,
            full_name: mr.try_get("full_name")?,
            movement_type: mr.try_get("movement_type")?,
            effective_date: mr.try_get("eff_str")?,
            to_department: mr.try_get("dept_name")?,
            to_position: mr.try_get("pos_name")?,
        });
    }

    Ok(inertia::render(
        "Dashboard",
        props! {
            roles => roles,
            permissionsCount => permissions.len(),
            laravelVersion => laravel::VERSION,
            smvEnabled => settings.enable_smv_module,
            periods => periods,
            selectedPeriodId => selected_period_id,
            totalEmployees => total_employees,
            contractEmployees => contract_employees,
            permanentEmployees => permanent_employees,
            potentialPermanentCount => potential_permanent_count,
            eligiblePermanentCount => eligible_permanent_count,
            expiringCount => expiring_count,
            warningDays => settings.contract_expiry_warning_days,
            minTenureMonths => settings.min_tenure_months_for_kartap,
            scoringCompleteCount => scoring_complete_count,
            scoringPendingCount => scoring_pending_count,
            companyAverageScore => company_average_score,
            companyScoreCategoryLabel => company_cat.label(),
            companyScoreCategoryShort => company_cat.short_label(),
            sourceProgress => source_progress,
            scoreDistribution => score_distribution,
            departmentScores => department_scores,
            multiYearTrend => multi_year_trend,
            typeCounts => vec![
                ("PKWT", contract_employees),
                ("Tetap (PKWTT)", permanent_employees),
                ("Percobaan", probation_type_count),
                ("Harian Lepas", daily_type_count),
            ],
            expiringContracts => expiring_contracts,
            topPermanentCandidates => top_permanent_candidates,
            pendingSample => pending_sample,
            recentMovements => recent_movements,
        },
    )
    .into_response())
}
