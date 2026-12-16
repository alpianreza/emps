use std::collections::HashMap;

use laravel::db;
use laravel::prelude::Request;
use serde::Serialize;
use serde_json::{Value, json};

use crate::audit;
use crate::hrd::scoring::{format_e2, parse_e2};
use crate::scoring::engine::verify_snapshots_for_period;

const AUDITABLE_PERIOD: &str = r"App\Modules\Scoring\Models\AssessmentPeriod";
const AUDITABLE_ANOMALY: &str = r"App\Modules\Governance\Models\AnomalyAlert";

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum AnomalyStatus {
    Open,
    Investigating,
    Resolved,
    Dismissed,
}

impl AnomalyStatus {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Open => "open",
            Self::Investigating => "investigating",
            Self::Resolved => "resolved",
            Self::Dismissed => "dismissed",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim() {
            "open" => Some(Self::Open),
            "investigating" => Some(Self::Investigating),
            "resolved" => Some(Self::Resolved),
            "dismissed" => Some(Self::Dismissed),
            _ => None,
        }
    }
}

#[derive(Clone, Debug, Serialize)]
pub struct ReconciliationScanSummary {
    pub alerts_created: usize,
    pub alerts_existing: usize,
    pub snapshots_checked: usize,
    pub snapshots_intact: usize,
    pub snapshots_corrupted: usize,
}

struct ScanRecorder {
    period_id: i64,
    created: usize,
    existing: usize,
}

impl ScanRecorder {
    async fn push(
        &mut self,
        employee_id: i64,
        anomaly_type: &str,
        severity: &str,
        suffix: &str,
        summary: &str,
        details: &Value,
    ) -> laravel::Result<()> {
        let pid = self.period_id;
        let fp = format!("P{pid}:E{employee_id}:{anomaly_type}:{suffix}");
        let exists: Option<i64> = db::query!("SELECT id FROM anomaly_alerts WHERE fingerprint_key = {fp} LIMIT 1")
            .scalar()
            .await?;

        if exists.is_some() {
            self.existing += 1;
            return Ok(());
        }

        let details_str = details.to_string();
        db::query!(
            "INSERT INTO anomaly_alerts
                (assessment_period_id, employee_id, anomaly_type, severity, fingerprint_key,
                 summary, details_json, status, created_at, updated_at)
             VALUES
                ({pid}, {employee_id}, {anomaly_type}, {severity}, {fp},
                 {summary}, CAST({details_str} AS jsonb), 'open', NOW(), NOW())
             ON CONFLICT (fingerprint_key) DO NOTHING"
        )
        .insert()
        .await?;
        self.created += 1;
        Ok(())
    }
}

/// Execute cross-module reconciliation & SHA-256 snapshot integrity scan for an assessment period.
pub async fn run_reconciliation_scan(
    period_id: i64,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<ReconciliationScanSummary> {
    let p_row = db::query!(
        "SELECT id, code, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str
         FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let p_code: String = p_row.try_get("code")?;
    let s_str: String = p_row.try_get("s_str")?;
    let e_str: String = p_row.try_get("e_str")?;

    let mut rec = ScanRecorder {
        period_id,
        created: 0,
        existing: 0,
    };

    // 1. Production Output logged on an Absent / Leave / Sick Day (SMV mode individual output)
    let absent_prod_rows = db::query!(
        "SELECT ar.id AS att_id, ar.employee_id, TO_CHAR(ar.attendance_date, 'YYYY-MM-DD') AS att_d,
                TO_CHAR(ar.attendance_date, 'YYYYMMDD') AS att_compact,
                TO_CHAR(ar.attendance_date, 'DD Mon YYYY') AS att_disp,
                ar.status AS att_status,
                pr.id AS prod_id, pr.actual_output
         FROM attendance_records ar
         INNER JOIN production_records pr
           ON pr.employee_id = ar.employee_id
          AND pr.record_date = ar.attendance_date
          AND pr.actual_output > 0
         WHERE ar.attendance_date >= CAST({s_str} AS date)
           AND ar.attendance_date <= CAST({e_str} AS date)
           AND ar.status IN ('unexcused_absent', 'excused_leave', 'sick_verified')
         ORDER BY ar.employee_id ASC, ar.attendance_date ASC"
    )
    .select()
    .await?;

    for r in absent_prod_rows {
        let emp_id: i64 = r.try_get("employee_id")?;
        let att_id: i64 = r.try_get("att_id")?;
        let att_d: String = r.try_get("att_d")?;
        let att_compact: String = r.try_get("att_compact")?;
        let att_disp: String = r.try_get("att_disp")?;
        let att_status: String = r.try_get("att_status")?;
        let prod_id: i64 = r.try_get("prod_id")?;
        let actual_output: i32 = r.try_get("actual_output")?;

        let status_label = match att_status.as_str() {
            "unexcused_absent" => "Mangkir / Alpa",
            "excused_leave" => "Cuti / Izin",
            "sick_verified" => "Sakit Terverifikasi",
            other => other,
        };
        let summary = format!(
            "Output produksi ({actual_output} pcs) tercatat pada tanggal {att_disp} dengan status absensi {status_label}."
        );
        let details = json!({
            "date": att_d,
            "attendance_record_id": att_id,
            "attendance_status": att_status,
            "production_record_id": prod_id,
            "actual_output": actual_output,
        });
        rec.push(emp_id, "output_on_absent_day", "high", &att_compact, &summary, &details)
            .await?;
    }

    // 2. Extreme SMV Output Spike (> 140.00% of Adjusted Target)
    let smv_rows = db::query!(
        "SELECT id, employee_id, TO_CHAR(record_date, 'YYYY-MM-DD') AS r_d,
                TO_CHAR(record_date, 'DD Mon YYYY') AS r_disp,
                actual_output, CAST(adjusted_target_snapshot AS text) AS tgt_str
         FROM production_records
         WHERE record_date >= CAST({s_str} AS date)
           AND record_date <= CAST({e_str} AS date)
           AND COALESCE(adjusted_target_snapshot, 0) > 0
         ORDER BY id ASC"
    )
    .select()
    .await?;

    for r in smv_rows {
        let rec_id: i64 = r.try_get("id")?;
        let emp_id: i64 = r.try_get("employee_id")?;
        let r_d: String = r.try_get("r_d")?;
        let r_disp: String = r.try_get("r_disp")?;
        let actual_output: i32 = r.try_get("actual_output")?;
        let tgt_str: String = r.try_get("tgt_str")?;
        let tgt_e2 = parse_e2(&tgt_str);
        if tgt_e2 <= 0 {
            continue;
        }
        // pct = actual * 100 / (tgt_e2 / 100) => scaled to e2 (1e2) = (actual * 1_000_000) / tgt_e2
        let pct_e2 = ((actual_output as i128) * 1_000_000) / tgt_e2;
        if pct_e2 > 14_000 {
            let pct_str = format_e2(pct_e2);
            let tgt_fmt = format_e2(tgt_e2);
            let summary =
                format!("Capaian output SMV ekstrem {pct_str}% ({actual_output} vs target {tgt_fmt}) pada {r_disp}.");
            let details = json!({
                "production_record_id": rec_id,
                "date": r_d,
                "actual_output": actual_output,
                "adjusted_target": tgt_fmt,
                "achievement_pct": pct_str,
            });
            rec.push(
                emp_id,
                "extreme_smv_output",
                "medium",
                &format!("PR{rec_id}"),
                &summary,
                &details,
            )
            .await?;
        }
    }

    // 3. Cross-Check: Total QC Inspected Qty Exceeds Total Production Output in Period
    let prod_tot_rows = db::query!(
        "SELECT employee_id, COALESCE(SUM(actual_output), 0)::bigint AS tot_out
         FROM production_records
         WHERE record_date >= CAST({s_str} AS date)
           AND record_date <= CAST({e_str} AS date)
         GROUP BY employee_id"
    )
    .select()
    .await?;
    let mut prod_totals: HashMap<i64, i64> = HashMap::new();
    for r in prod_tot_rows {
        prod_totals.insert(r.try_get("employee_id")?, r.try_get("tot_out")?);
    }

    let qc_tot_rows = db::query!(
        "SELECT employee_id, COALESCE(SUM(inspection_qty), 0)::bigint AS tot_qc
         FROM qc_inspections
         WHERE inspection_date >= CAST({s_str} AS date)
           AND inspection_date <= CAST({e_str} AS date)
         GROUP BY employee_id"
    )
    .select()
    .await?;
    for r in qc_tot_rows {
        let emp_id: i64 = r.try_get("employee_id")?;
        let qc_qty: i64 = r.try_get("tot_qc")?;
        let prod_qty = *prod_totals.get(&emp_id).unwrap_or(&0);
        if qc_qty > prod_qty {
            let excess = qc_qty - prod_qty;
            let summary = format!(
                "Total qty inspeksi QC ({qc_qty} pcs) melebihi total output produksi tercatat ({prod_qty} pcs) pada periode {p_code}."
            );
            let details = json!({
                "qc_inspected_qty": qc_qty,
                "production_output_qty": prod_qty,
                "excess_qty": excess,
            });
            rec.push(emp_id, "qc_exceeds_production", "high", "QCVSP", &summary, &details)
                .await?;
        }
    }

    // 3b. Cross-Check Line Production Output vs Line QC Inspected Qty per Department (single stage: finishing > endline > inline)
    let line_prod_tot_rows = db::query!(
        "SELECT department_id, COALESCE(SUM(actual_output), 0)::bigint AS tot_out
         FROM line_production_records
         WHERE record_date >= CAST({s_str} AS date)
           AND record_date <= CAST({e_str} AS date)
         GROUP BY department_id"
    )
    .select()
    .await?;
    let mut line_prod_totals: HashMap<i64, i64> = HashMap::new();
    for r in line_prod_tot_rows {
        line_prod_totals.insert(r.try_get("department_id")?, r.try_get("tot_out")?);
    }

    let line_qc_tot_rows = db::query!(
        "SELECT department_id,
                COALESCE(SUM(CASE WHEN stage = 'finishing' THEN inspection_qty ELSE 0 END), 0)::bigint AS fin_qc,
                COALESCE(SUM(CASE WHEN stage = 'endline' THEN inspection_qty ELSE 0 END), 0)::bigint AS end_qc,
                COALESCE(SUM(CASE WHEN stage NOT IN ('finishing', 'endline') THEN inspection_qty ELSE 0 END), 0)::bigint AS inl_qc
         FROM line_qc_inspections
         WHERE employee_id IS NULL
           AND inspection_date >= CAST({s_str} AS date)
           AND inspection_date <= CAST({e_str} AS date)
         GROUP BY department_id"
    )
    .select()
    .await?;
    for r in line_qc_tot_rows {
        let dept_id: i64 = r.try_get("department_id")?;
        let fin_qc: i64 = r.try_get("fin_qc")?;
        let end_qc: i64 = r.try_get("end_qc")?;
        let inl_qc: i64 = r.try_get("inl_qc")?;
        let qc_qty = if fin_qc > 0 {
            fin_qc
        } else if end_qc > 0 {
            end_qc
        } else {
            inl_qc
        };
        let prod_qty = *line_prod_totals.get(&dept_id).unwrap_or(&0);
        if qc_qty > prod_qty {
            let excess = qc_qty - prod_qty;
            let summary = format!(
                "Total qty inspeksi QC line ({qc_qty} pcs) melebihi total output produksi line ({prod_qty} pcs) pada periode {p_code}."
            );
            let details = json!({
                "department_id": dept_id,
                "qc_inspected_qty": qc_qty,
                "production_output_qty": prod_qty,
                "excess_qty": excess,
            });
            let emp_id: Option<i64> = db::query!(
                "SELECT id FROM employees
                 WHERE department_id = {dept_id}
                   AND deleted_at IS NULL
                   AND employment_status IN ('active', 'probation')
                 ORDER BY id ASC LIMIT 1"
            )
            .scalar()
            .await?;
            if let Some(emp_id) = emp_id {
                rec.push(
                    emp_id,
                    "line_qc_exceeds_production",
                    "high",
                    &format!("LQCVSP-{dept_id}"),
                    &summary,
                    &details,
                )
                .await?;
            }
        }
    }

    // 4 & 5. Score Volatility (> 20 pts vs previous COMPLETE period) & Missing Required Sources
    let res_rows = db::query!(
        "SELECT id, employee_id, completeness_status,
                CAST(final_score AS text) AS fs_str,
                CAST(missing_sources AS text) AS ms_str
         FROM assessment_results
         WHERE assessment_period_id = {period_id}
         ORDER BY id ASC"
    )
    .select()
    .await?;

    // Batch-load the latest prior complete period score per employee in ONE query (eliminates N+1!)
    let prev_rows = db::query!(
        "SELECT DISTINCT ON (ar.employee_id)
                ar.employee_id, ar.assessment_period_id,
                CAST(ar.final_score AS text) AS fs_str, ap.code
         FROM assessment_results ar
         INNER JOIN assessment_periods ap ON ap.id = ar.assessment_period_id
         WHERE ar.assessment_period_id <> {period_id}
           AND ar.completeness_status = 'complete'
           AND ar.final_score IS NOT NULL
           AND (ap.end_date < CAST({e_str} AS date)
                OR (ap.end_date = CAST({e_str} AS date) AND ap.id < {period_id}))
         ORDER BY ar.employee_id ASC, ap.end_date DESC, ap.id DESC"
    )
    .select()
    .await?;
    let mut prev_by_emp: HashMap<i64, (i64, String, String)> = HashMap::with_capacity(prev_rows.len());
    for pr in prev_rows {
        let eid: i64 = pr.try_get("employee_id")?;
        if let Some(fs_str) = pr.try_get::<Option<String>>("fs_str")? {
            prev_by_emp.insert(eid, (pr.try_get("assessment_period_id")?, fs_str, pr.try_get("code")?));
        }
    }

    for r in res_rows {
        let res_id: i64 = r.try_get("id")?;
        let emp_id: i64 = r.try_get("employee_id")?;
        let status: String = r.try_get("completeness_status")?;
        let fs_opt: Option<String> = r.try_get("fs_str")?;
        let ms_opt: Option<String> = r.try_get("ms_str")?;
        let missing_val: Value = ms_opt
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!([]));

        if status != "complete" || fs_opt.is_none() {
            let labels: Vec<String> = missing_val
                .as_array()
                .map(|arr| {
                    arr.iter()
                        .filter_map(|m| {
                            m.get("source")
                                .and_then(Value::as_str)
                                .or_else(|| m.as_str())
                                .map(|s| s.to_ascii_uppercase())
                        })
                        .filter(|s| !s.is_empty())
                        .collect()
                })
                .unwrap_or_default();
            let missing_label = labels.join(", ");
            let summary =
                format!("Penilaian berstatus PENDING ASSESSMENT — sumber data belum lengkap: {missing_label}.");
            let details = json!({
                "assessment_result_id": res_id,
                "missing_sources": missing_val,
            });
            rec.push(emp_id, "missing_required_sources", "low", "PENDING", &summary, &details)
                .await?;
            continue;
        }

        if let Some((prev_pid, prev_fs, prev_code)) = prev_by_emp.get(&emp_id)
            && let Some(curr_fs) = fs_opt
        {
            let curr_e2 = parse_e2(&curr_fs);
            let prev_e2 = parse_e2(prev_fs);
            let diff_e2 = curr_e2 - prev_e2;
            if diff_e2.abs() > 2000 {
                let curr_str = format_e2(curr_e2);
                let prev_str = format_e2(prev_e2);
                let diff_str = format_e2(diff_e2);
                let summary = format!(
                    "Perubahan skor drastis {diff_str} poin ({prev_str} -> {curr_str}) dibandingkan periode {prev_code}."
                );
                let details = json!({
                    "previous_period": prev_code,
                    "previous_score": prev_str,
                    "current_score": curr_str,
                    "delta": diff_str,
                });
                rec.push(
                    emp_id,
                    "sudden_score_spike",
                    "medium",
                    &format!("VOL-{prev_pid}"),
                    &summary,
                    &details,
                )
                .await?;
            }
        }
    }

    // 6. Mass SHA-256 Snapshot Integrity Verification (single batch query!)
    let snap_checks = verify_snapshots_for_period(period_id).await?;
    let mut intact = 0usize;
    let mut corrupted = 0usize;
    let total_snaps = snap_checks.len();
    for (snap_id, emp_id, ver, hash, is_intact) in snap_checks {
        if is_intact {
            intact += 1;
        } else {
            corrupted += 1;
            let summary = format!(
                "Ketidakcocokan hash SHA-256 pada Snapshot v{ver} (ID #{snap_id}) — indikasi manipulasi basis data!"
            );
            let details = json!({
                "snapshot_id": snap_id,
                "version_number": ver,
                "stored_hash": hash,
            });
            rec.push(
                emp_id,
                "snapshot_hash_mismatch",
                "critical",
                &format!("SNAP{snap_id}"),
                &summary,
                &details,
            )
            .await?;
        }
    }

    let summary = ReconciliationScanSummary {
        alerts_created: rec.created,
        alerts_existing: rec.existing,
        snapshots_checked: total_snaps,
        snapshots_intact: intact,
        snapshots_corrupted: corrupted,
    };

    let audit_val = serde_json::to_value(&summary).unwrap_or_else(|_| json!({}));
    audit::record(
        actor_id,
        "anomaly.scan_completed",
        AUDITABLE_PERIOD,
        Some(period_id),
        None,
        Some(&audit_val),
        Some(&format!(
            "Pemindaian rekonsiliasi lintas modul & integritas SHA-256 periode {p_code}"
        )),
        None,
        request,
    )
    .await?;

    Ok(summary)
}

pub async fn update_alert_status(
    alert_id: i64,
    status: AnomalyStatus,
    notes: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let row = db::query!("SELECT id, status, resolution_notes FROM anomaly_alerts WHERE id = {alert_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

    let old_status: String = row.try_get("status")?;
    let old_notes: Option<String> = row.try_get("resolution_notes")?;
    let st_str = status.as_str().to_string();
    let clean_notes = notes.trim().to_string();
    let is_terminal = matches!(status, AnomalyStatus::Resolved | AnomalyStatus::Dismissed);

    if is_terminal {
        db::query!(
            "UPDATE anomaly_alerts
             SET status = {st_str},
                 resolved_by = {actor_id},
                 resolved_at = NOW(),
                 resolution_notes = {clean_notes},
                 updated_at = NOW()
             WHERE id = {alert_id}"
        )
        .update()
        .await?;
    } else {
        db::query!(
            "UPDATE anomaly_alerts
             SET status = {st_str},
                 resolution_notes = {clean_notes},
                 updated_at = NOW()
             WHERE id = {alert_id}"
        )
        .update()
        .await?;
    }

    let old_v = json!({ "status": old_status, "resolution_notes": old_notes });
    let new_v = json!({ "status": st_str, "resolution_notes": clean_notes });
    audit::record(
        actor_id,
        "anomaly.status_updated",
        AUDITABLE_ANOMALY,
        Some(alert_id),
        Some(&old_v),
        Some(&new_v),
        Some(&clean_notes),
        None,
        request,
    )
    .await?;

    Ok(())
}
