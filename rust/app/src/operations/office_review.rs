use std::collections::BTreeMap;

use chrono::{Datelike, NaiveDate};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{format_e2, parse_e2};
use crate::kpi::runtime::resolve_profile_for_employee;
use crate::operations::{ModuleEvaluation, ModuleIndicatorScore, round2_from_e4_local};

pub const WEIGHT_TIMELINESS_E2: i128 = 3500;
pub const WEIGHT_QUALITY_E2: i128 = 3500;
pub const WEIGHT_INITIATIVE_E2: i128 = 3000;

/// Returns true for non-production / office / support KPI profiles whose work output
/// is evaluated via `office_performance_reviews` instead of garment production line logs.
pub fn is_non_production_profile_code(code: &str) -> bool {
    matches!(
        code.trim().to_ascii_uppercase().as_str(),
        "KPI-ADMINISTRATION"
            | "KPI-HRD"
            | "KPI-HSE"
            | "KPI-WAREHOUSE"
            | "KPI-ENGINEERING"
            | "KPI-MAINTENANCE"
            | "KPI-PPIC"
            | "KPI-PURCHASING"
            | "KPI-UTILITY"
            | "KPI-QA"
            | "KPI-QC"
            | "KPI-IE"
            | "KPI-SECURITY"
            | "KPI-DRIVER"
    )
}

#[derive(Debug, Clone)]
pub struct SaveOfficeReviewPayload {
    pub employee_id: i64,
    pub review_month: String,
    pub review_date: NaiveDate,
    pub task_timeliness_score: String,
    pub work_quality_score: String,
    pub initiative_teamwork_score: String,
    pub notes: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct OfficeReviewSaved {
    pub id: i64,
    pub total_score: String,
}

fn parse_score_0_100_e2(raw: &str, field: &str) -> laravel::Result<i128> {
    let trimmed = raw.trim().replace(',', ".");
    if trimmed.is_empty() {
        match field {
            "task_timeliness_score" => invalid!(task_timeliness_score => "Nilai Ketepatan Tugas / SLA wajib diisi (0–100)."),
            "work_quality_score" => invalid!(work_quality_score => "Nilai Kualitas & Akurasi Kerja wajib diisi (0–100)."),
            _ => invalid!(initiative_teamwork_score => "Nilai Inisiatif & Koordinasi wajib diisi (0–100)."),
        }
    }
    let val: f64 = match trimmed.parse::<f64>() {
        Ok(v) if v.is_finite() => v,
        _ => match field {
            "task_timeliness_score" => invalid!(task_timeliness_score => "Format nilai Ketepatan Tugas / SLA tidak valid."),
            "work_quality_score" => invalid!(work_quality_score => "Format nilai Kualitas & Akurasi Kerja tidak valid."),
            _ => invalid!(initiative_teamwork_score => "Format nilai Inisiatif & Koordinasi tidak valid."),
        },
    };
    if !(0.0..=100.0).contains(&val) {
        match field {
            "task_timeliness_score" => invalid!(task_timeliness_score => "Nilai Ketepatan Tugas / SLA harus antara 0 hingga 100."),
            "work_quality_score" => invalid!(work_quality_score => "Nilai Kualitas & Akurasi Kerja harus antara 0 hingga 100."),
            _ => invalid!(initiative_teamwork_score => "Nilai Inisiatif & Koordinasi harus antara 0 hingga 100."),
        }
    }
    Ok(parse_e2(&format!("{val:.2}")))
}

fn compute_weighted_e2(timeliness_e2: i128, quality_e2: i128, initiative_e2: i128) -> (i128, i128, i128, i128) {
    let w_t_e4 = (timeliness_e2 * WEIGHT_TIMELINESS_E2) / 100;
    let w_q_e4 = (quality_e2 * WEIGHT_QUALITY_E2) / 100;
    let w_i_e4 = (initiative_e2 * WEIGHT_INITIATIVE_E2) / 100;
    let total_e2 = round2_from_e4_local(w_t_e4 + w_q_e4 + w_i_e4).clamp(0, 10_000);
    (
        round2_from_e4_local(w_t_e4),
        round2_from_e4_local(w_q_e4),
        round2_from_e4_local(w_i_e4),
        total_e2,
    )
}

pub async fn save_office_review(
    payload: SaveOfficeReviewPayload,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<OfficeReviewSaved> {
    let month = payload.review_month.trim().to_string();
    if month.len() != 7 || NaiveDate::parse_from_str(&format!("{month}-01"), "%Y-%m-%d").is_err() {
        invalid!(review_month => "Format bulan penilaian harus YYYY-MM.");
    }
    let emp_id = payload.employee_id;
    let exists: i64 = db::query!(
        "SELECT COUNT(*) FROM employees WHERE id = {emp_id} AND deleted_at IS NULL"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if exists == 0 {
        invalid!(employee_id => "Karyawan tidak ditemukan atau sudah tidak aktif.");
    }

    let date_ym = format!("{:04}-{:02}", payload.review_date.year(), payload.review_date.month());
    if date_ym != month {
        invalid!(review_date => "Tanggal penilaian harus berada di dalam bulan yang dipilih.");
    }

    governance::assert_date_not_locked(payload.review_date, "review_date").await?;

    let t_e2 = parse_score_0_100_e2(&payload.task_timeliness_score, "task_timeliness_score")?;
    let q_e2 = parse_score_0_100_e2(&payload.work_quality_score, "work_quality_score")?;
    let i_e2 = parse_score_0_100_e2(&payload.initiative_teamwork_score, "initiative_teamwork_score")?;
    let (_, _, _, total_e2) = compute_weighted_e2(t_e2, q_e2, i_e2);

    let t_str = format_e2(t_e2);
    let q_str = format_e2(q_e2);
    let i_str = format_e2(i_e2);
    let total_str = format_e2(total_e2);
    let rdate_str = payload.review_date.format("%Y-%m-%d").to_string();
    let notes = payload
        .notes
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());

    let mut tx = db::begin().await?;
    let prev = db::query!(
        tx,
        "SELECT id, CAST(total_score AS text) AS prev_total
         FROM office_performance_reviews
         WHERE employee_id = {emp_id} AND review_month = {month}
         FOR UPDATE"
    )
    .select_one()
    .await?;

    let prev_total: Option<String> = prev
        .as_ref()
        .map(|r| r.try_get("prev_total"))
        .transpose()?;

    let id: i64 = db::query!(
        tx,
        "INSERT INTO office_performance_reviews
            (employee_id, review_month, review_date, task_timeliness_score, work_quality_score,
             initiative_teamwork_score, total_score, status, notes, reviewer_id, created_at, updated_at)
         VALUES
            ({emp_id}, {month}, CAST({rdate_str} AS date),
             CAST({t_str} AS numeric), CAST({q_str} AS numeric), CAST({i_str} AS numeric),
             CAST({total_str} AS numeric), 'verified', {notes}, {actor_id}, NOW(), NOW())
         ON CONFLICT (employee_id, review_month) DO UPDATE SET
            review_date = EXCLUDED.review_date,
            task_timeliness_score = EXCLUDED.task_timeliness_score,
            work_quality_score = EXCLUDED.work_quality_score,
            initiative_teamwork_score = EXCLUDED.initiative_teamwork_score,
            total_score = EXCLUDED.total_score,
            status = 'verified',
            notes = EXCLUDED.notes,
            reviewer_id = EXCLUDED.reviewer_id,
            updated_at = NOW()
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("office review id");

    tx.commit().await?;

    let action = if prev_total.is_some() {
        "office_review_updated"
    } else {
        "office_review_created"
    };
    let old_val = prev_total.map(|pt| json!({ "total_score": pt }));
    let new_val = json!({
        "employee_id": emp_id,
        "review_month": month,
        "review_date": rdate_str,
        "task_timeliness_score": t_str,
        "work_quality_score": q_str,
        "initiative_teamwork_score": i_str,
        "total_score": total_str,
    });
    let _ = audit::record(
        actor_id,
        action,
        "office_performance_reviews",
        Some(id),
        old_val.as_ref(),
        Some(&new_val),
        notes.as_deref(),
        None,
        request,
    )
    .await;

    Ok(OfficeReviewSaved {
        id,
        total_score: total_str,
    })
}

pub async fn delete_office_review(
    review_id: i64,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT id, employee_id, review_month, TO_CHAR(review_date, 'YYYY-MM-DD') AS rd,
                CAST(total_score AS text) AS ts
         FROM office_performance_reviews
         WHERE id = {review_id}
         LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let rd: String = row.try_get("rd")?;
    if let Ok(parsed_date) = NaiveDate::parse_from_str(&rd, "%Y-%m-%d") {
        governance::assert_date_not_locked(parsed_date, "review_date").await?;
    }

    let emp_id: i64 = row.try_get("employee_id")?;
    let month: String = row.try_get("review_month")?;
    let prev_total: String = row.try_get("ts")?;

    db::query!("DELETE FROM office_performance_reviews WHERE id = {review_id}")
        .delete()
        .await?;

    let old_val = json!({
        "employee_id": emp_id,
        "review_month": month,
        "total_score": prev_total,
    });
    let _ = audit::record(
        actor_id,
        "office_review_deleted",
        "office_performance_reviews",
        Some(review_id),
        Some(&old_val),
        None,
        Some("Penghapusan penilaian kinerja Office/Non-Produksi"),
        None,
        request,
    )
    .await;

    Ok(())
}

pub async fn evaluate(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<ModuleEvaluation> {
    let profile = resolve_profile_for_employee(employee_id, period_end).await?;
    let start_ym = format!("{:04}-{:02}", period_start.year(), period_start.month());
    let end_ym = format!("{:04}-{:02}", period_end.year(), period_end.month());

    let rows = db::query!(
        "SELECT review_month,
                CAST(task_timeliness_score AS text) AS t_s,
                CAST(work_quality_score AS text) AS q_s,
                CAST(initiative_teamwork_score AS text) AS i_s
         FROM office_performance_reviews
         WHERE employee_id = {employee_id}
           AND status = 'verified'
           AND review_month >= {start_ym}
           AND review_month <= {end_ym}
         ORDER BY review_month ASC"
    )
    .select()
    .await?;

    let mut executed = BTreeMap::new();
    executed.insert(
        "OFF-SLA".to_string(),
        json!({
            "indicator_name": "Ketepatan Waktu Tugas / SLA",
            "weight_pct": "35.00",
            "formula_type": "percentage",
            "formula_expression": "avg(task_timeliness_score)",
        }),
    );
    executed.insert(
        "OFF-QLT".to_string(),
        json!({
            "indicator_name": "Kualitas & Akurasi Kerja",
            "weight_pct": "35.00",
            "formula_type": "percentage",
            "formula_expression": "avg(work_quality_score)",
        }),
    );
    executed.insert(
        "OFF-INI".to_string(),
        json!({
            "indicator_name": "Inisiatif & Koordinasi Tim",
            "weight_pct": "30.00",
            "formula_type": "percentage",
            "formula_expression": "avg(initiative_teamwork_score)",
        }),
    );

    if rows.is_empty() {
        let reason = "Belum ada penilaian kinerja atasan (Office / Non-Produksi) pada periode ini.".to_string();
        return Ok(ModuleEvaluation {
            is_complete: false,
            status: "PENDING ASSESSMENT",
            total_score: None,
            missing_reasons: vec![reason.clone()],
            indicators: vec![
                ModuleIndicatorScore {
                    code: "OFF-SLA".into(),
                    name: "Ketepatan Waktu Tugas / SLA".into(),
                    weight_pct: "35.00".into(),
                    score: None,
                    weighted_score: None,
                    detail: reason.clone(),
                },
                ModuleIndicatorScore {
                    code: "OFF-QLT".into(),
                    name: "Kualitas & Akurasi Kerja".into(),
                    weight_pct: "35.00".into(),
                    score: None,
                    weighted_score: None,
                    detail: reason.clone(),
                },
                ModuleIndicatorScore {
                    code: "OFF-INI".into(),
                    name: "Inisiatif & Koordinasi Tim".into(),
                    weight_pct: "30.00".into(),
                    score: None,
                    weighted_score: None,
                    detail: reason,
                },
            ],
            metrics: json!({
                "scoring_mode": "office_review",
                "reviews_count": 0,
            }),
            profile_code: profile.as_ref().map(|p| p.code.clone()),
            profile_version: profile.as_ref().map(|p| p.version),
            executed_formulas: executed,
        });
    }

    let cnt = rows.len() as i128;
    let mut sum_t: i128 = 0;
    let mut sum_q: i128 = 0;
    let mut sum_i: i128 = 0;
    let mut months_covered = Vec::with_capacity(rows.len());
    for r in rows {
        months_covered.push(r.try_get::<String>("review_month")?);
        sum_t += parse_e2(&r.try_get::<String>("t_s")?);
        sum_q += parse_e2(&r.try_get::<String>("q_s")?);
        sum_i += parse_e2(&r.try_get::<String>("i_s")?);
    }

    let avg_t_e2 = (sum_t + (cnt / 2)) / cnt;
    let avg_q_e2 = (sum_q + (cnt / 2)) / cnt;
    let avg_i_e2 = (sum_i + (cnt / 2)) / cnt;
    let (wt_t, wt_q, wt_i, total_e2) = compute_weighted_e2(avg_t_e2, avg_q_e2, avg_i_e2);
    let period_note = if months_covered.len() == 1 {
        format!("Penilaian atasan bulan {}", months_covered[0])
    } else {
        format!("Rata-rata {} bulan penilaian atasan ({})", months_covered.len(), months_covered.join(", "))
    };

    Ok(ModuleEvaluation {
        is_complete: true,
        status: "COMPLETE",
        total_score: Some(format_e2(total_e2)),
        missing_reasons: Vec::new(),
        indicators: vec![
            ModuleIndicatorScore {
                code: "OFF-SLA".into(),
                name: "Ketepatan Waktu Tugas / SLA".into(),
                weight_pct: "35.00".into(),
                score: Some(format_e2(avg_t_e2)),
                weighted_score: Some(format_e2(wt_t)),
                detail: format!("Skor {} · {period_note}", format_e2(avg_t_e2)),
            },
            ModuleIndicatorScore {
                code: "OFF-QLT".into(),
                name: "Kualitas & Akurasi Kerja".into(),
                weight_pct: "35.00".into(),
                score: Some(format_e2(avg_q_e2)),
                weighted_score: Some(format_e2(wt_q)),
                detail: format!("Skor {} · {period_note}", format_e2(avg_q_e2)),
            },
            ModuleIndicatorScore {
                code: "OFF-INI".into(),
                name: "Inisiatif & Koordinasi Tim".into(),
                weight_pct: "30.00".into(),
                score: Some(format_e2(avg_i_e2)),
                weighted_score: Some(format_e2(wt_i)),
                detail: format!("Skor {} · {period_note}", format_e2(avg_i_e2)),
            },
        ],
        metrics: json!({
            "scoring_mode": "office_review",
            "reviews_count": months_covered.len(),
            "months": months_covered,
        }),
        profile_code: profile.as_ref().map(|p| p.code.clone()),
        profile_version: profile.as_ref().map(|p| p.version),
        executed_formulas: executed,
    })
}
