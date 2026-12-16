use std::cmp::Ordering;
use std::collections::HashMap;

use chrono::{Duration, Months, NaiveDate};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::audit;
use crate::employee::{EmploymentStatus, EmploymentType, MovementType};
use crate::governance;
use crate::hrd::scoring::{format_e2, format_e4, parse_e2, parse_e4, round2_from_e4, round2_from_e6};
use crate::scoring::{
    ManagementDecision, ScoreCategory, SystemRecommendation, TrendDirection, historical, tenure_description,
    tenure_months,
};

const AUDITABLE_PERIOD: &str = r"App\Modules\Scoring\Models\AssessmentPeriod";
const AUDITABLE_REC: &str = r"App\Modules\PermanentEmployment\Models\PermanentRecommendation";

#[derive(Clone, Debug, Serialize)]
pub struct PermanentGenerateSummary {
    pub total_evaluated: usize,
    pub eligible_count: usize,
    pub blocked_count: usize,
}

#[derive(Clone, Debug, Serialize)]
pub struct EligibilityCheckItem {
    pub code: String,
    pub label: String,
    pub passed: bool,
    pub detail: String,
}

#[derive(Clone, Debug, Serialize)]
pub struct PermanentRecSummary {
    pub id: i64,
    pub employee_id: i64,
    pub assessment_period_id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub department_name: String,
    pub section_name: Option<String>,
    pub position_name: String,
    pub employment_type: String,
    pub latest_period_score: Option<String>,
    pub cumulative_score: Option<String>,
    pub years_evaluated: i16,
    pub tenure_months: i32,
    pub score_category: ScoreCategory,
    pub score_category_label: &'static str,
    pub is_data_complete: bool,
    pub eligibility_passed: bool,
    pub eligibility_checks: Value,
    pub system_recommendation: SystemRecommendation,
    pub system_recommendation_label: &'static str,
    pub system_recommendation_short: &'static str,
    pub management_decision: ManagementDecision,
    pub management_decision_label: &'static str,
    pub management_decision_short: &'static str,
    pub decree_number: Option<String>,
    pub decision_notes: Option<String>,
}

async fn load_min_score_for_permanent_e2() -> laravel::Result<i128> {
    let raw: Option<String> =
        db::query!("SELECT value FROM system_settings WHERE key = 'min_score_for_permanent' LIMIT 1")
            .scalar()
            .await?;
    Ok(raw
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map_or(8500, parse_e2))
}

pub async fn generate_for_period(
    period_id: i64,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<PermanentGenerateSummary> {
    let p_row = db::query!(
        "SELECT id, code, TO_CHAR(end_date, 'YYYY-MM-DD') AS end_str
         FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let p_code: String = p_row.try_get("code")?;
    let end_str: String = p_row.try_get("end_str")?;

    let emp_rows = db::query!(
        "SELECT DISTINCT e.id, e.employee_code
         FROM employees e
         LEFT JOIN kartap_recommendations kr
           ON kr.employee_id = e.id AND kr.assessment_period_id = {period_id}
         WHERE e.deleted_at IS NULL
           AND e.join_date <= CAST({end_str} AS date)
           AND (
               (e.employment_status = 'active' AND e.employment_type = 'pkwt')
               OR kr.id IS NOT NULL
           )
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    let mut eligible_count = 0usize;
    let mut blocked_count = 0usize;
    for r in &emp_rows {
        let eid: i64 = r.try_get("id")?;
        let rec = evaluate_employee_for_period(eid, period_id, actor_id).await?;
        if rec.eligibility_passed {
            eligible_count += 1;
        }
        if !rec.is_data_complete {
            blocked_count += 1;
        }
    }

    let new_v = json!({
        "total_evaluated": emp_rows.len(),
        "eligible_count": eligible_count,
        "blocked_count": blocked_count,
    });
    audit::record(
        actor_id,
        "permanent_recommendations_generated",
        AUDITABLE_PERIOD,
        Some(period_id),
        None,
        Some(&new_v),
        Some(&format!(
            "Evaluasi otomatis kelayakan & rekomendasi pengangkatan karyawan tetap (PKWTT) periode {p_code}"
        )),
        None,
        request,
    )
    .await?;

    Ok(PermanentGenerateSummary {
        total_evaluated: emp_rows.len(),
        eligible_count,
        blocked_count,
    })
}

pub async fn evaluate_employee_for_period(
    employee_id: i64,
    period_id: i64,
    actor_id: Option<i64>,
) -> laravel::Result<PermanentRecSummary> {
    let p_row = db::query!(
        "SELECT code, TO_CHAR(start_date, 'YYYY-MM-DD') AS start_str, TO_CHAR(end_date, 'YYYY-MM-DD') AS end_str
         FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let p_code: String = p_row.try_get("code")?;
    let start_str: String = p_row.try_get("start_str")?;
    let end_str: String = p_row.try_get("end_str")?;
    let ref_date =
        NaiveDate::parse_from_str(&end_str, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());

    let e_row = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, e.employment_status, e.employment_type,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS j_str,
                COALESCE(d.name, '—') AS dept_name,
                s.name AS sec_name,
                COALESCE(p.name, '—') AS pos_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.id = {employee_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let emp_status_raw: String = e_row.try_get("employment_status")?;
    let emp_type_raw: String = e_row.try_get("employment_type")?;
    let join_str: String = e_row.try_get("j_str")?;
    let join_date = NaiveDate::parse_from_str(&join_str, "%Y-%m-%d").unwrap_or(ref_date);

    let settings = governance::load_settings().await?;
    let min_tenure_months = settings.min_tenure_months_for_kartap;
    let min_score_e2 = load_min_score_for_permanent_e2().await?;
    let min_score_str = format_e2(min_score_e2);

    let res_row = db::query!(
        "SELECT CAST(final_score AS text) AS fs, completeness_status
         FROM assessment_results
         WHERE employee_id = {employee_id} AND assessment_period_id = {period_id}
         LIMIT 1"
    )
    .select_one()
    .await?;

    let (is_data_complete, latest_4dp) = match res_row {
        Some(r) => {
            let cs: String = r.try_get("completeness_status")?;
            let fs: Option<String> = r.try_get("fs")?;
            let ok = cs == "complete" && fs.is_some();
            (ok, if ok { fs } else { None })
        }
        None => (false, None),
    };

    let hist = if is_data_complete {
        historical::sync_employee_history(employee_id, actor_id, false, None).await?
    } else {
        historical::get_employee_historical_summary(employee_id).await?
    };

    let cum_2dp_opt = if is_data_complete && hist.has_history {
        hist.cumulative_score.clone()
    } else {
        None
    };
    let cum_4dp_opt = cum_2dp_opt.as_deref().map(|s| format_e4(parse_e4(s)));
    let years_evaluated = hist.years_count as i16;
    let t_months = tenure_months(join_date, ref_date);
    let t_desc = tenure_description(Some(join_date), ref_date);

    let score_cat = if is_data_complete {
        ScoreCategory::from_score(cum_2dp_opt.as_deref())
    } else {
        ScoreCategory::PendingData
    };

    let existing_row = db::query!(
        "SELECT id, management_decision, decree_number, decision_notes
         FROM kartap_recommendations
         WHERE employee_id = {employee_id} AND assessment_period_id = {period_id}
         LIMIT 1"
    )
    .select_one()
    .await?;

    let already_approved = existing_row
        .as_ref()
        .is_some_and(|r| r.try_get::<String>("management_decision").unwrap_or_default() == "approved_permanent");

    let emp_status_label = EmploymentStatus::from_db(&emp_status_raw).map_or("—", |s| s.label());
    let emp_type_label = EmploymentType::from_db(&emp_type_raw).map_or("—", |t| t.label());
    let is_active_pkwt = (emp_status_raw == "active" && emp_type_raw == "pkwt") || already_approved;
    let meets_tenure = t_months >= min_tenure_months;
    let meets_score = is_data_complete && cum_2dp_opt.as_deref().is_some_and(|c| parse_e2(c) >= min_score_e2);

    let active_severe_sp: i64 = db::query!(
        "SELECT COUNT(*) FROM disciplinary_records
         WHERE employee_id = {employee_id}
           AND status = 'active'
           AND letter_type IN ('sp2', 'sp3', 'suspension')
           AND issued_date <= CAST({end_str} AS date)
           AND (valid_until IS NULL OR valid_until >= CAST({start_str} AS date))"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    let no_severe_sp = active_severe_sp == 0;

    let one_year_ago = ref_date
        .checked_sub_months(Months::new(12))
        .unwrap_or_else(|| ref_date - Duration::days(365));
    let one_year_ago_str = one_year_ago.format("%Y-%m-%d").to_string();
    let critical_hse: i64 = db::query!(
        "SELECT COUNT(*) FROM safety_violations
         WHERE employee_id = {employee_id}
           AND status = 'verified'
           AND severity = 'critical'
           AND violation_date >= CAST({one_year_ago_str} AS date)
           AND violation_date <= CAST({end_str} AS date)"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    let no_critical_hse = critical_hse == 0;

    let checks = json!([
        {
            "code": "data_completeness",
            "label": "Kelengkapan 100% Data Penilaian Periode",
            "passed": is_data_complete,
            "detail": if is_data_complete {
                format!("Seluruh sumber wajib periode {p_code} lengkap (COMPLETE).")
            } else {
                "Diblokir — terdapat sumber data wajib berstatus PENDING ASSESSMENT.".to_string()
            },
        },
        {
            "code": "contract_status",
            "label": "Status Karyawan Kontrak (PKWT) Aktif",
            "passed": is_active_pkwt,
            "detail": if is_active_pkwt {
                format!("Memenuhi ({emp_type_label} — {emp_status_label}).")
            } else {
                format!("Bukan PKWT aktif ({emp_type_label} / {emp_status_label}).")
            },
        },
        {
            "code": "minimum_tenure",
            "label": format!("Masa Kerja Minimum ≥ {min_tenure_months} Bulan"),
            "passed": meets_tenure,
            "detail": format!("Masa kerja aktual {t_months} bulan ({t_desc})."),
        },
        {
            "code": "score_threshold",
            "label": format!("Skor Kumulatif Historis ≥ {min_score_str}"),
            "passed": meets_score,
            "detail": match cum_2dp_opt {
                Some(ref c) => format!("Skor kumulatif {c} ({}).", score_cat.short_label()),
                None => "Skor kumulatif belum tersedia karena data belum lengkap.".to_string(),
            },
        },
        {
            "code": "no_severe_sp",
            "label": "Bebas SP2 / SP3 / Skorsing Aktif",
            "passed": no_severe_sp,
            "detail": if no_severe_sp {
                "Nihil surat peringatan tingkat berat (SP2/SP3/Skorsing) aktif.".to_string()
            } else {
                format!("Terdapat {active_severe_sp} sanksi disiplin berat aktif.")
            },
        },
        {
            "code": "no_critical_hse",
            "label": "Bebas Pelanggaran K3 Kritis (12 Bln Terakhir)",
            "passed": no_critical_hse,
            "detail": if no_critical_hse {
                "Nihil pelanggaran K3 kritis terverifikasi dalam 12 bulan terakhir.".to_string()
            } else {
                format!("Terdapat {critical_hse} pelanggaran K3 kritis terverifikasi.")
            },
        }
    ]);

    let eligibility_passed =
        is_data_complete && is_active_pkwt && meets_tenure && meets_score && no_severe_sp && no_critical_hse;

    let sys_rec = if !is_data_complete {
        SystemRecommendation::BlockedIncompleteData
    } else if eligibility_passed {
        SystemRecommendation::RecommendPermanent
    } else if is_active_pkwt
        && cum_2dp_opt.as_deref().is_some_and(|c| parse_e2(c) >= 8000)
        && no_severe_sp
        && no_critical_hse
    {
        SystemRecommendation::RecommendWithReview
    } else if is_active_pkwt
        && cum_2dp_opt.as_deref().is_some_and(|c| parse_e2(c) >= 7000)
        && no_severe_sp
        && no_critical_hse
    {
        SystemRecommendation::ExtendContract
    } else {
        SystemRecommendation::NotRecommended
    };

    let cat_str = score_cat.as_str().to_string();
    let checks_str = checks.to_string();
    let rec_str = sys_rec.as_str().to_string();
    let lat_opt = latest_4dp.clone();
    let cum_opt = cum_4dp_opt.clone();

    let rec_id: i64 = db::query!(
        "INSERT INTO kartap_recommendations
            (employee_id, assessment_period_id, latest_period_score, cumulative_score,
             years_evaluated, tenure_months, score_category, is_data_complete, eligibility_passed,
             eligibility_checks_json, system_recommendation, management_decision,
             generated_by, generated_at, created_at, updated_at)
         VALUES
            ({employee_id}, {period_id}, CAST({lat_opt} AS numeric(8,4)), CAST({cum_opt} AS numeric(8,4)),
             {years_evaluated}, {t_months}, {cat_str}, {is_data_complete}, {eligibility_passed},
             CAST({checks_str} AS json), {rec_str}, 'pending',
             {actor_id}, NOW(), NOW(), NOW())
         ON CONFLICT (employee_id, assessment_period_id) DO UPDATE SET
            latest_period_score = EXCLUDED.latest_period_score,
            cumulative_score = EXCLUDED.cumulative_score,
            years_evaluated = EXCLUDED.years_evaluated,
            tenure_months = EXCLUDED.tenure_months,
            score_category = EXCLUDED.score_category,
            is_data_complete = EXCLUDED.is_data_complete,
            eligibility_passed = EXCLUDED.eligibility_passed,
            eligibility_checks_json = EXCLUDED.eligibility_checks_json,
            system_recommendation = EXCLUDED.system_recommendation,
            generated_by = EXCLUDED.generated_by,
            generated_at = NOW(),
            updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("recommendation id");

    load_recommendation_by_id(rec_id).await
}

pub async fn load_recommendation_by_id(rec_id: i64) -> laravel::Result<PermanentRecSummary> {
    let r = db::query!(
        "SELECT kr.id, kr.employee_id, kr.assessment_period_id,
                e.employee_code, e.full_name, e.employment_type,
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
         WHERE kr.id = {rec_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let score_cat = ScoreCategory::from_db(&r.try_get::<String>("score_category")?);
    let sys_rec = SystemRecommendation::from_db(&r.try_get::<String>("system_recommendation")?);
    let mgmt_dec = ManagementDecision::from_db(&r.try_get::<String>("management_decision")?)
        .unwrap_or(ManagementDecision::Pending);
    let checks: Value = serde_json::from_str(&r.try_get::<String>("checks_json")?).unwrap_or_else(|_| json!([]));

    Ok(PermanentRecSummary {
        id: r.try_get("id")?,
        employee_id: r.try_get("employee_id")?,
        assessment_period_id: r.try_get("assessment_period_id")?,
        employee_code: r.try_get("employee_code")?,
        full_name: r.try_get("full_name")?,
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
        is_data_complete: r.try_get("is_data_complete")?,
        eligibility_passed: r.try_get("eligibility_passed")?,
        eligibility_checks: checks,
        system_recommendation: sys_rec,
        system_recommendation_label: sys_rec.label(),
        system_recommendation_short: sys_rec.short_label(),
        management_decision: mgmt_dec,
        management_decision_label: mgmt_dec.label(),
        management_decision_short: mgmt_dec.short_label(),
        decree_number: r.try_get("decree_number")?,
        decision_notes: r.try_get("decision_notes")?,
    })
}

pub async fn record_management_decision(
    rec_id: i64,
    decision: ManagementDecision,
    decision_notes: &str,
    decree_number: Option<&str>,
    execute_pkwtt_conversion: bool,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<PermanentRecSummary> {
    if decision == ManagementDecision::Pending {
        invalid!(management_decision => "Silakan pilih keputusan manajemen resmi.");
    }

    let clean_notes = decision_notes.trim().to_string();
    let initial_decree = decree_number
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(str::to_ascii_uppercase);
    let dec_str = decision.as_str().to_string();
    let notes_tx = clean_notes.clone();
    let decree_tx = initial_decree.clone();
    let dec_str_tx = dec_str.clone();

    let (old_decision, final_decree, converted, mov_audit) = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "SELECT kr.employee_id, kr.is_data_complete, kr.management_decision,
                    e.employee_code, e.employment_type, e.employment_status, e.deleted_at,
                    e.department_id, e.section_id, e.position_id, e.work_location_id, e.supervisor_id
             FROM kartap_recommendations kr
             INNER JOIN employees e ON e.id = kr.employee_id
             WHERE kr.id = {rec_id}
             FOR UPDATE OF kr, e"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let is_data_complete: bool = row.try_get("is_data_complete")?;
        if decision == ManagementDecision::ApprovedPermanent && !is_data_complete {
            invalid!(
                management_decision => "Pengangkatan karyawan tetap (PKWTT) diblokir karena data penilaian karyawan belum lengkap (PENDING ASSESSMENT)."
            );
        }

        let emp_id: i64 = row.try_get("employee_id")?;
        let emp_code: String = row.try_get("employee_code")?;
        let cur_emp_type: String = row.try_get("employment_type")?;
        let cur_emp_status: String = row.try_get("employment_status")?;
        let deleted_at: Option<laravel::time::Timestamp> = row.try_get("deleted_at")?;
        let old_decision: String = row.try_get("management_decision")?;

        if decision == ManagementDecision::ApprovedPermanent && execute_pkwtt_conversion {
            if deleted_at.is_some() || cur_emp_status != "active" {
                invalid!(
                    management_decision => "Konversi PKWTT ditolak karena status karyawan tidak lagi aktif."
                );
            }
            if old_decision == "approved_permanent" && cur_emp_type == "pkwtt" {
                invalid!(
                    management_decision => "Pengangkatan PKWTT untuk rekomendasi ini sudah pernah diproses sebelumnya."
                );
            }
        }

        let mut clean_decree = decree_tx;
        let mut converted = false;
        let mut mov_audit_info: Option<(i64, String, String, Value, Value)> = None;

        if decision == ManagementDecision::ApprovedPermanent && execute_pkwtt_conversion && cur_emp_type != "pkwtt" {
            let today = chrono::Local::now().date_naive();
            let sk_number = clean_decree
                .clone()
                .unwrap_or_else(|| format!("SK-PKWTT-{}-{emp_code}", today.format("%Y")));
            let cur_dept: i64 = row.try_get("department_id")?;
            let cur_sec: Option<i64> = row.try_get("section_id")?;
            let cur_pos: i64 = row.try_get("position_id")?;
            let cur_loc: i64 = row.try_get("work_location_id")?;
            let cur_sup: Option<i64> = row.try_get("supervisor_id")?;

            let current_mov = db::query!(
                tx,
                "SELECT id, TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff
                 FROM employee_movements
                 WHERE employee_id = {emp_id} AND end_date IS NULL
                 ORDER BY effective_date DESC, id DESC
                 LIMIT 1
                 FOR UPDATE"
            )
            .select_one()
            .await?;

            let mut eff_date = today;
            if let Some(cm) = current_mov {
                let cm_id: i64 = cm.try_get("id")?;
                let cm_eff_s: String = cm.try_get("eff")?;
                if let Ok(cm_eff) = NaiveDate::parse_from_str(&cm_eff_s, "%Y-%m-%d") {
                    if eff_date < cm_eff {
                        eff_date = cm_eff;
                    }
                    let closing = (eff_date - Duration::days(1)).max(cm_eff);
                    let closing_str = closing.format("%Y-%m-%d").to_string();
                    db::query!(
                        tx,
                        "UPDATE employee_movements SET end_date = CAST({closing_str} AS date), updated_at = NOW() WHERE id = {cm_id}"
                    )
                    .update()
                    .await?;
                }
            }

            let eff_str = eff_date.format("%Y-%m-%d").to_string();
            let mov_type = MovementType::KartapConversion.as_str();
            let mov_reason = format!("Pengangkatan karyawan tetap (PKWTT) disetujui manajemen: {notes_tx}");
            let m_row = db::query!(
                tx,
                "INSERT INTO employee_movements (
                    employee_id, movement_type, effective_date, end_date,
                    from_department_id, to_department_id,
                    from_section_id, to_section_id,
                    from_position_id, to_position_id,
                    from_work_location_id, to_work_location_id,
                    from_employment_status, to_employment_status,
                    from_employment_type, to_employment_type,
                    from_supervisor_id, to_supervisor_id,
                    decree_number, reason, approved_by, created_by, created_at, updated_at
                 ) VALUES (
                    {emp_id}, {mov_type}, CAST({eff_str} AS date), NULL,
                    {cur_dept}, {cur_dept},
                    {cur_sec}, {cur_sec},
                    {cur_pos}, {cur_pos},
                    {cur_loc}, {cur_loc},
                    {cur_emp_status}, 'active',
                    {cur_emp_type}, 'pkwtt',
                    {cur_sup}, {cur_sup},
                    {sk_number}, {mov_reason}, {actor_id}, {actor_id}, NOW(), NOW()
                 ) RETURNING id"
            )
            .select_one()
            .await?
            .expect("movement id");
            let mov_id: i64 = m_row.try_get("id")?;

            // Update employee to PKWTT and clear contract_end (permanent has no expiry date!)
            db::query!(
                tx,
                "UPDATE employees
                 SET employment_type = 'pkwtt',
                     employment_status = 'active',
                     contract_start = CAST({eff_str} AS date),
                     contract_end = NULL,
                     updated_by = {actor_id},
                     updated_at = NOW()
                 WHERE id = {emp_id}"
            )
            .update()
            .await?;

            // Close prior active PKWT contracts cleanly as converted_kartap
            db::query!(
                tx,
                "UPDATE employee_contracts
                 SET status = 'converted_kartap', updated_at = NOW()
                 WHERE employee_id = {emp_id} AND status = 'active'"
            )
            .update()
            .await?;

            let base_cnum = format!("PKWTT-{emp_code}-{}", today.format("%Y%m"));
            let existing_cnt: i64 =
                db::query!(tx, "SELECT COUNT(*) FROM employee_contracts WHERE contract_number = {base_cnum}")
                    .scalar()
                    .await?
                    .unwrap_or(0);
            let c_num = if existing_cnt > 0 {
                format!("{base_cnum}-{}", chrono::Local::now().format("%H%M%S%3f"))
            } else {
                base_cnum
            };
            let c_notes = format!("Konversi resmi menjadi Karyawan Tetap (PKWTT) berdasarkan {sk_number}.");

            db::query!(
                tx,
                "INSERT INTO employee_contracts
                    (employee_id, contract_number, contract_type, start_date, end_date, status, notes, created_by, created_at, updated_at)
                 VALUES
                    ({emp_id}, {c_num}, 'pkwtt', CAST({eff_str} AS date), NULL, 'active', {c_notes}, {actor_id}, NOW(), NOW())"
            )
            .insert()
            .await?;

            if clean_decree.is_none() {
                clean_decree = Some(sk_number.clone());
            }
            mov_audit_info = Some((
                mov_id,
                sk_number,
                mov_reason,
                json!({ "employment_type": cur_emp_type, "employment_status": cur_emp_status }),
                json!({ "employment_type": "pkwtt", "employment_status": "active", "movement_type": mov_type, "effective_date": eff_str }),
            ));
            converted = true;
        }

        db::query!(
            tx,
            "UPDATE kartap_recommendations
             SET management_decision = {dec_str_tx},
                 decided_by = {actor_id},
                 decided_at = NOW(),
                 decision_notes = {notes_tx},
                 decree_number = {clean_decree},
                 updated_at = NOW()
             WHERE id = {rec_id}"
        )
        .update()
        .await?;

        Ok((old_decision, clean_decree, converted, mov_audit_info))
    })
    .await?;

    if let Some((mov_id, sk_num, mov_reason, mov_old, mov_new)) = mov_audit {
        audit::record(
            actor_id,
            "employee_movement_recorded",
            r"App\Modules\Employee\Models\EmployeeMovement",
            Some(mov_id),
            Some(&mov_old),
            Some(&mov_new),
            Some(&mov_reason),
            Some(&sk_num),
            request,
        )
        .await?;
    }

    let old_v = json!({ "management_decision": old_decision });
    let new_v = json!({
        "management_decision": decision.as_str(),
        "decree_number": final_decree,
        "executed_pkwtt_conversion": converted,
    });
    audit::record(
        actor_id,
        "permanent_recommendation_decided",
        AUDITABLE_REC,
        Some(rec_id),
        Some(&old_v),
        Some(&new_v),
        Some(&clean_notes),
        final_decree.as_deref(),
        request,
    )
    .await?;

    load_recommendation_by_id(rec_id).await
}

#[derive(Clone, Debug, Default)]
pub struct RankFilters {
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub position_id: Option<i64>,
    pub tenure_band: Option<String>,
    pub basis: String,
    pub search: String,
}

#[derive(Clone, Debug, Serialize)]
pub struct RankedEmployeeItem {
    pub rank: Option<usize>,
    pub employee_id: i64,
    pub employee_code: String,
    pub full_name: String,
    pub department_name: String,
    pub section_name: Option<String>,
    pub position_name: String,
    pub profile_code: String,
    pub tenure_months: i32,
    pub tenure_label: String,
    pub period_score: Option<String>,
    pub cumulative_score: Option<String>,
    pub ranking_score: Option<String>,
    pub years_count: usize,
    pub trend_direction: TrendDirection,
    pub score_category: ScoreCategory,
    pub score_category_short: &'static str,
    pub gap_to_average: Option<String>,
    pub percentile: Option<String>,
    pub missing_sources: Value,
}

#[derive(Clone, Debug, Serialize)]
pub struct PeerRankingResult {
    pub basis: String,
    pub peer_count: usize,
    pub pending_count: usize,
    pub peer_average: Option<String>,
    pub top_score: Option<String>,
    pub ranked: Vec<RankedEmployeeItem>,
    pub unranked_pending: Vec<RankedEmployeeItem>,
}

fn matches_tenure_band(months: i32, band: &str) -> bool {
    match band {
        "lt_1y" => months < 12,
        "1_2y" => (12..24).contains(&months),
        "2_3y" => (24..36).contains(&months),
        "gte_3y" => months >= 36,
        _ => true,
    }
}

pub async fn rank_peers(period_id: i64, filters: RankFilters) -> laravel::Result<PeerRankingResult> {
    let p_row = db::query!(
        "SELECT TO_CHAR(end_date, 'YYYY-MM-DD') AS end_str FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let end_str: String = p_row.try_get("end_str")?;
    let ref_date =
        NaiveDate::parse_from_str(&end_str, "%Y-%m-%d").unwrap_or_else(|_| chrono::Local::now().date_naive());

    let basis = if filters.basis == "period" {
        "period".to_string()
    } else {
        "cumulative".to_string()
    };

    let rows = db::query!(
        "SELECT r.employee_id, r.department_id_at_period, r.section_id_at_period, r.position_id_at_period,
                CAST(r.final_score AS text) AS fs, r.completeness_status,
                COALESCE(CAST(r.missing_sources AS text), '[]') AS missing_json,
                e.employee_code, e.full_name, TO_CHAR(e.join_date, 'YYYY-MM-DD') AS j_str,
                COALESCE(d.name, '—') AS dept_name, s.name AS sec_name,
                COALESCE(p.name, '—') AS pos_name, COALESCE(prof.code, '—') AS prof_code
         FROM assessment_results r
         INNER JOIN employees e ON e.id = r.employee_id AND e.deleted_at IS NULL
         LEFT JOIN departments d ON d.id = r.department_id_at_period
         LEFT JOIN sections s ON s.id = r.section_id_at_period
         LEFT JOIN positions p ON p.id = r.position_id_at_period
         LEFT JOIN assessment_profiles prof ON prof.id = r.assessment_profile_id
         WHERE r.assessment_period_id = {period_id}"
    )
    .select()
    .await?;

    let hist_lookup: HashMap<i64, (usize, Option<String>, TrendDirection)> =
        historical::load_historical_lookup().await?;

    let search_lower = filters.search.trim().to_ascii_lowercase();
    let tenure_filter = filters.tenure_band.as_deref().map(str::trim).filter(|s| !s.is_empty());

    struct DraftEntry {
        item: RankedEmployeeItem,
        ranking_e2: Option<i128>,
        period_e2: Option<i128>,
    }

    let mut ranked_pool: Vec<DraftEntry> = Vec::new();
    let mut pending_pool: Vec<RankedEmployeeItem> = Vec::new();

    for r in rows {
        let dept_at_p: i64 = r.try_get("department_id_at_period")?;
        let sec_at_p: Option<i64> = r.try_get("section_id_at_period")?;
        let pos_at_p: i64 = r.try_get("position_id_at_period")?;

        if let Some(d_filt) = filters.department_id
            && dept_at_p != d_filt
        {
            continue;
        }
        if let Some(s_filt) = filters.section_id
            && sec_at_p != Some(s_filt)
        {
            continue;
        }
        if let Some(p_filt) = filters.position_id
            && pos_at_p != p_filt
        {
            continue;
        }

        let emp_code: String = r.try_get("employee_code")?;
        let full_name: String = r.try_get("full_name")?;

        let j_str: String = r.try_get("j_str")?;
        let j_date = NaiveDate::parse_from_str(&j_str, "%Y-%m-%d").unwrap_or(ref_date);
        let t_months = tenure_months(j_date, ref_date);
        if let Some(band) = tenure_filter
            && !matches_tenure_band(t_months, band)
        {
            continue;
        }

        let eid: i64 = r.try_get("employee_id")?;
        let cs: String = r.try_get("completeness_status")?;
        let fs_opt: Option<String> = r.try_get("fs")?;
        let period_e2 = if cs == "complete" {
            fs_opt.as_deref().map(parse_e2)
        } else {
            None
        };
        let period_score = period_e2.map(format_e2);

        let (years_count, hist_cum_opt, trend_dir) =
            hist_lookup
                .get(&eid)
                .cloned()
                .unwrap_or((0, None, TrendDirection::InsufficientData));
        let cumulative_score = hist_cum_opt.clone().or_else(|| period_score.clone());
        let cum_e2 = cumulative_score.as_deref().map(parse_e2);

        let ranking_e2 = if basis == "period" {
            period_e2
        } else if period_e2.is_some() {
            cum_e2
        } else {
            None
        };
        let ranking_score = ranking_e2.map(format_e2);
        let score_cat = ScoreCategory::from_score(ranking_score.as_deref());
        let missing_v: Value =
            serde_json::from_str(&r.try_get::<String>("missing_json")?).unwrap_or_else(|_| json!([]));

        let item = RankedEmployeeItem {
            rank: None,
            employee_id: eid,
            employee_code: emp_code,
            full_name,
            department_name: r.try_get("dept_name")?,
            section_name: r.try_get("sec_name")?,
            position_name: r.try_get("pos_name")?,
            profile_code: r.try_get("prof_code")?,
            tenure_months: t_months,
            tenure_label: tenure_description(Some(j_date), ref_date),
            period_score,
            cumulative_score,
            ranking_score,
            years_count,
            trend_direction: trend_dir,
            score_category: score_cat,
            score_category_short: score_cat.short_label(),
            gap_to_average: None,
            percentile: None,
            missing_sources: missing_v,
        };

        if ranking_e2.is_some() {
            ranked_pool.push(DraftEntry {
                item,
                ranking_e2,
                period_e2,
            });
        } else {
            pending_pool.push(item);
        }
    }

    ranked_pool.sort_by(|a, b| {
        let ord_r = b.ranking_e2.unwrap_or(0).cmp(&a.ranking_e2.unwrap_or(0));
        if ord_r != Ordering::Equal {
            return ord_r;
        }
        if let (Some(pa), Some(pb)) = (a.period_e2, b.period_e2) {
            let ord_p = pb.cmp(&pa);
            if ord_p != Ordering::Equal {
                return ord_p;
            }
        }
        a.item.employee_code.cmp(&b.item.employee_code)
    });

    let peer_count = ranked_pool.len();
    let peer_sum_e2: i128 = ranked_pool.iter().filter_map(|d| d.ranking_e2).sum();
    let peer_average_e2 = if peer_count > 0 {
        Some(round2_from_e4((peer_sum_e2 * 100) / (peer_count as i128)))
    } else {
        None
    };
    let peer_average = peer_average_e2.map(format_e2);
    let top_score = ranked_pool.first().and_then(|d| d.item.ranking_score.clone());

    let mut current_rank = 0usize;
    let mut prev_e2: Option<i128> = None;
    let mut final_ranked = Vec::with_capacity(peer_count);

    for (idx, mut d) in ranked_pool.into_iter().enumerate() {
        let r_e2 = d.ranking_e2.unwrap_or(0);
        if prev_e2.is_none_or(|p| p != r_e2) {
            current_rank = idx + 1;
            prev_e2 = Some(r_e2);
        }
        d.item.rank = Some(current_rank);
        d.item.gap_to_average = peer_average_e2.map(|avg| format_e2(r_e2 - avg));
        d.item.percentile = Some(format_e2(round2_from_e6(
            (((peer_count - current_rank + 1) as i128) * 100_000_000) / (peer_count as i128),
        )));
        final_ranked.push(d.item);
    }

    pending_pool.sort_by(|a, b| a.employee_code.cmp(&b.employee_code));

    // Apply display search filter AFTER true peer ranks, averages & percentiles have been calculated!
    let (visible_ranked, visible_pending) = if search_lower.is_empty() {
        (final_ranked, pending_pool)
    } else {
        let r_filt = final_ranked
            .into_iter()
            .filter(|item| {
                item.employee_code.to_ascii_lowercase().contains(&search_lower)
                    || item.full_name.to_ascii_lowercase().contains(&search_lower)
            })
            .collect();
        let p_filt = pending_pool
            .into_iter()
            .filter(|item| {
                item.employee_code.to_ascii_lowercase().contains(&search_lower)
                    || item.full_name.to_ascii_lowercase().contains(&search_lower)
            })
            .collect();
        (r_filt, p_filt)
    };

    Ok(PeerRankingResult {
        basis,
        peer_count,
        pending_count: visible_pending.len(),
        peer_average,
        top_score,
        ranked: visible_ranked,
        unranked_pending: visible_pending,
    })
}
