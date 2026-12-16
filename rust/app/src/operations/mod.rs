use std::collections::{BTreeMap, HashMap};

use chrono::NaiveDate;
use laravel::db;
use laravel::storage;
use serde::Serialize;
use serde_json::Value;

use crate::hrd::scoring::{format_e2, round2_from_e6};
use crate::kpi::runtime::{ResolvedIndicatorDef, ResolvedModuleConfig};

pub mod excel_importers;
pub mod five_s;
pub mod hse;
pub mod ie;
pub mod office_review;
pub mod production;
pub mod qc;
pub mod qc_operator;

#[derive(Clone, Debug, Serialize)]
pub struct ModuleIndicatorScore {
    pub code: String,
    pub name: String,
    pub weight_pct: String,
    pub score: Option<String>,
    pub weighted_score: Option<String>,
    pub detail: String,
}

#[derive(Clone, Debug, Serialize)]
pub struct ModuleEvaluation {
    pub is_complete: bool,
    pub status: &'static str,
    pub total_score: Option<String>,
    pub missing_reasons: Vec<String>,
    pub indicators: Vec<ModuleIndicatorScore>,
    pub metrics: Value,
    pub profile_code: Option<String>,
    pub profile_version: Option<i32>,
    pub executed_formulas: BTreeMap<String, Value>,
}

pub struct IndicatorRawInput {
    pub code: &'static str,
    pub raw_e6: i128,
    pub detail: String,
}

pub fn invalid_config_evaluation(cfg: &ResolvedModuleConfig, fallback_msg: &str, metrics: Value) -> ModuleEvaluation {
    ModuleEvaluation {
        is_complete: false,
        status: "INVALID KPI CONFIGURATION",
        total_score: None,
        missing_reasons: vec![cfg.error.clone().unwrap_or_else(|| fallback_msg.to_string())],
        indicators: Vec::new(),
        metrics,
        profile_code: cfg.profile_code.clone(),
        profile_version: cfg.profile_version,
        executed_formulas: BTreeMap::new(),
    }
}

pub fn pending_evaluation(cfg: &ResolvedModuleConfig, reason: impl Into<String>, metrics: Value) -> ModuleEvaluation {
    let msg = reason.into();
    let indicators = cfg
        .indicators
        .iter()
        .map(|def| ModuleIndicatorScore {
            code: def.code.clone(),
            name: def.name.clone(),
            weight_pct: format_e2(def.weight_e2),
            score: None,
            weighted_score: None,
            detail: msg.clone(),
        })
        .collect();

    ModuleEvaluation {
        is_complete: false,
        status: "PENDING ASSESSMENT",
        total_score: None,
        missing_reasons: vec![msg],
        indicators,
        metrics,
        profile_code: cfg.profile_code.clone(),
        profile_version: cfg.profile_version,
        executed_formulas: cfg.executed_formulas.clone(),
    }
}

/// Finalize exact weighted sum and per-indicator score/weighted_score strings matching PHP `bcmath`:
/// - `raw_e6` holds 6 decimal places (e.g. `85.250000` => `85_250_000`)
/// - `contribution_e4 = (raw_e6 * weight_e2) / 1_000_000` (exact 4-decimal truncation)
pub fn finalize_evaluation(
    cfg: &ResolvedModuleConfig,
    raw_inputs: &[IndicatorRawInput],
    metrics: Value,
) -> ModuleEvaluation {
    let mut weighted_sum_e4: i128 = 0;
    let mut indicators = Vec::with_capacity(cfg.indicators.len());

    for def in &cfg.indicators {
        let entry = raw_inputs.iter().find(|r| r.code == def.code);
        let raw_e6 = entry.map_or(0, |r| r.raw_e6);
        let detail = entry.map_or_else(String::new, |r| r.detail.clone());

        let contribution_e4 = (raw_e6 * def.weight_e2) / 1_000_000;
        weighted_sum_e4 += contribution_e4;

        indicators.push(ModuleIndicatorScore {
            code: def.code.clone(),
            name: def.name.clone(),
            weight_pct: format_e2(def.weight_e2),
            score: Some(format_e2(round2_from_e6(raw_e6))),
            weighted_score: Some(format_e2(round2_from_e4_local(contribution_e4))),
            detail,
        });
    }

    let clamped_e4 = weighted_sum_e4.clamp(0, 1_000_000);
    ModuleEvaluation {
        is_complete: true,
        status: "COMPLETE",
        total_score: Some(format_e2(round2_from_e4_local(clamped_e4))),
        missing_reasons: Vec::new(),
        indicators,
        metrics,
        profile_code: cfg.profile_code.clone(),
        profile_version: cfg.profile_version,
        executed_formulas: cfg.executed_formulas.clone(),
    }
}

pub fn round2_from_e4_local(val_e4: i128) -> i128 {
    let neg = val_e4 < 0;
    let abs = val_e4.abs();
    let rounded = (abs + 50) / 100;
    if neg && rounded != 0 { -rounded } else { rounded }
}

pub fn clamp_e6_by_def(val_e6: i128, def: Option<&ResolvedIndicatorDef>) -> i128 {
    let min_e6 = def.map_or(0, |d| d.min_score_e2 * 10_000);
    let max_e6 = def.map_or(100_000_000, |d| d.max_score_e2 * 10_000);
    val_e6.clamp(min_e6, max_e6)
}

pub fn pct_i128_e2(numerator: i128, denominator: i128) -> i128 {
    if denominator <= 0 {
        return 0;
    }
    let raw_e6 = (numerator * 100_000_000) / denominator;
    round2_from_e6(raw_e6)
}

pub fn format_param_factor(e4: i128) -> String {
    let whole = e4 / 10_000;
    let frac = e4 % 10_000;
    if frac == 0 {
        return whole.to_string();
    }
    let s = format!("{whole}.{frac:04}");
    s.trim_end_matches('0').trim_end_matches('.').to_string()
}

pub async fn store_evidence_file(folder: &str, original_name: &str, bytes: Vec<u8>) -> laravel::Result<String> {
    let safe_orig: String = original_name
        .chars()
        .map(|c| {
            if c.is_ascii_alphanumeric() || matches!(c, '.' | '-' | '_') {
                c
            } else {
                '_'
            }
        })
        .collect();
    let stamp = chrono::Utc::now().timestamp_millis();
    let prefix = format!("{folder}/{stamp}-");
    let max_name_len = 255usize.saturating_sub(prefix.len()).max(8);
    let truncated_orig = if safe_orig.len() > max_name_len {
        if let Some(dot_idx) = safe_orig.rfind('.') {
            let ext = &safe_orig[dot_idx..];
            if ext.len() < max_name_len && ext.len() <= 12 {
                let stem_len = max_name_len - ext.len();
                format!("{}{}", &safe_orig[..stem_len], ext)
            } else {
                safe_orig[..max_name_len].to_string()
            }
        } else {
            safe_orig[..max_name_len].to_string()
        }
    } else if safe_orig.is_empty() {
        "evidence.bin".to_string()
    } else {
        safe_orig
    };
    let rel_path = format!("{prefix}{truncated_orig}");
    storage::disk("local")?.put(&rel_path, bytes).await?;
    Ok(rel_path)
}

#[derive(Clone, Debug)]
pub struct LineAttendanceResolution {
    pub has_attendance: bool,
    pub attended_days_count: usize,
    pub date_to_department: HashMap<String, i64>,
    pub department_ids: Vec<i64>,
    pub department_names: HashMap<i64, String>,
    pub missing_reason: Option<String>,
}

/// Shared resolver mapping an employee's attended dates (`present` / `late`) to their
/// historical `department_id` via immutable `employee_movements`.
/// Keeps all actual attended dates (including Saturday/holiday overtime shifts) so operators
/// working overtime on a running production line are properly credited.
pub async fn resolve_line_attendance(
    employee_id: i64,
    start: NaiveDate,
    end: NaiveDate,
) -> laravel::Result<LineAttendanceResolution> {
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();

    let att_rows = db::query!(
        "SELECT DISTINCT TO_CHAR(attendance_date, 'YYYY-MM-DD') AS att_date
         FROM attendance_records
         WHERE employee_id = {employee_id}
           AND attendance_date >= CAST({start_str} AS date)
           AND attendance_date <= CAST({end_str} AS date)
           AND status IN ('present', 'late')
         ORDER BY att_date ASC"
    )
    .select()
    .await?;

    if att_rows.is_empty() {
        return Ok(LineAttendanceResolution {
            has_attendance: false,
            attended_days_count: 0,
            date_to_department: HashMap::new(),
            department_ids: Vec::new(),
            department_names: HashMap::new(),
            missing_reason: Some(
                "Catatan kehadiran aktif (Hadir/Terlambat pada absensi HRD) periode ini belum tersedia sehingga hari kerja di line tidak dapat dipetakan.".to_string(),
            ),
        });
    }

    let emp_dept_opt: Option<i64> = db::query!("SELECT department_id FROM employees WHERE id = {employee_id} LIMIT 1")
        .scalar()
        .await?;

    let mov_rows = db::query!(
        "SELECT TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_date,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS end_date_str,
                to_department_id
         FROM employee_movements
         WHERE employee_id = {employee_id}
         ORDER BY effective_date DESC, id DESC"
    )
    .select()
    .await?;

    struct MovSpan {
        effective_date: String,
        end_date: Option<String>,
        to_department_id: Option<i64>,
    }
    let mut spans = Vec::with_capacity(mov_rows.len());
    for mr in mov_rows {
        spans.push(MovSpan {
            effective_date: mr.try_get("eff_date")?,
            end_date: mr.try_get("end_date_str")?,
            to_department_id: mr.try_get("to_department_id")?,
        });
    }

    let mut date_to_department = HashMap::new();
    let mut dept_set = Vec::new();
    for ar in att_rows {
        let d: String = ar.try_get("att_date")?;
        let mut resolved_dept = None;
        for sp in &spans {
            if sp.effective_date <= d && sp.end_date.as_ref().is_none_or(|e| e >= &d) {
                resolved_dept = sp.to_department_id.or(emp_dept_opt);
                break;
            }
        }
        let dept_opt = resolved_dept.or(emp_dept_opt);
        if let Some(dept_id) = dept_opt {
            date_to_department.insert(d, dept_id);
            if !dept_set.contains(&dept_id) {
                dept_set.push(dept_id);
            }
        }
    }

    if date_to_department.is_empty() {
        return Ok(LineAttendanceResolution {
            has_attendance: false,
            attended_days_count: 0,
            date_to_department: HashMap::new(),
            department_ids: Vec::new(),
            department_names: HashMap::new(),
            missing_reason: Some(
                "Departemen / line penempatan karyawan belum ditentukan pada periode penilaian.".to_string(),
            ),
        });
    }

    let mut department_names = HashMap::new();
    for &did in &dept_set {
        let name: Option<String> = db::query!("SELECT name FROM departments WHERE id = {did} LIMIT 1")
            .scalar()
            .await?;
        department_names.insert(did, name.unwrap_or_else(|| format!("Line #{did}")));
    }

    Ok(LineAttendanceResolution {
        has_attendance: true,
        attended_days_count: date_to_department.len(),
        date_to_department,
        department_ids: dept_set,
        department_names,
        missing_reason: None,
    })
}

/// Automatically persist any typed `style_code` into the `styles` master table
/// so Production and QC forms immediately remember and suggest saved styles.
pub async fn upsert_style_code(raw_code: Option<&str>, actor_id: i64) -> laravel::Result<Option<String>> {
    let Some(clean) = raw_code
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(|s| s.to_ascii_uppercase().chars().take(60).collect::<String>())
    else {
        return Ok(None);
    };

    db::query!(
        "INSERT INTO styles (style_code, is_active, created_by, created_at, updated_at)
         VALUES ({clean}, true, {actor_id}, NOW(), NOW())
         ON CONFLICT (style_code) DO UPDATE SET
             is_active = true,
             updated_at = NOW()"
    )
    .insert()
    .await?;

    Ok(Some(clean))
}

/// List all saved active style codes ordered by most recently used first.
pub async fn list_saved_styles() -> laravel::Result<Vec<String>> {
    let rows = db::query!(
        "SELECT style_code
         FROM styles
         WHERE is_active = true
         ORDER BY updated_at DESC NULLS LAST, style_code ASC
         LIMIT 200"
    )
    .select()
    .await?;

    let mut out = Vec::with_capacity(rows.len());
    for r in rows {
        out.push(r.try_get("style_code")?);
    }
    Ok(out)
}
