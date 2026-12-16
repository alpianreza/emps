use std::collections::{BTreeMap, HashMap};

use chrono::NaiveDate;
use laravel::db;
use serde_json::{Value, json};

use crate::hrd::scoring::{format_e2, normalize_job_family_alias, parse_e2, try_parse_e4};
use crate::kpi::{AssessmentSource, canonical_specs};

#[derive(Clone, Debug)]
pub struct ResolvedProfile {
    pub id: i64,
    pub code: String,
    pub version: i32,
    pub effective_date: String,
}

#[derive(Clone, Debug)]
pub struct HistoricalAssignment {
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub position_id: i64,
    pub job_family: Option<String>,
}

#[derive(Clone, Debug)]
pub struct ProfileCandidate {
    pub id: i64,
    pub code: String,
    pub version: i32,
    pub eff_date: String,
    pub dept_id: Option<i64>,
    pub sec_id: Option<i64>,
    pub pos_id: Option<i64>,
    pub job_family: String,
}

#[derive(Clone, Debug)]
pub struct ResolvedIndicatorDef {
    pub code: String,
    pub name: String,
    pub weight_e2: i128,
    pub min_score_e2: i128,
    pub max_score_e2: i128,
    pub formula_version: i32,
    pub formula_type: String,
    pub formula_expression: String,
    pub effective_date: String,
    pub parameters: Value,
    pub source_indicator_code: String,
    pub config_source: String,
}

#[derive(Clone, Debug)]
pub struct ResolvedModuleConfig {
    pub is_valid: bool,
    pub error: Option<String>,
    pub profile_code: Option<String>,
    pub profile_version: Option<i32>,
    pub indicators: Vec<ResolvedIndicatorDef>,
    pub executed_formulas: BTreeMap<String, Value>,
}

impl ResolvedModuleConfig {
    pub fn find(&self, code: &str) -> Option<&ResolvedIndicatorDef> {
        self.indicators.iter().find(|i| i.code == code)
    }
}

pub async fn resolve_assignment_for_employee(
    employee_id: i64,
    as_of_date: NaiveDate,
) -> laravel::Result<Option<HistoricalAssignment>> {
    let emp_row = db::query!(
        "SELECT e.department_id, e.section_id, e.position_id, p.job_family
         FROM employees e
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.id = {employee_id}
         LIMIT 1"
    )
    .select_one()
    .await?;

    let Some(emp) = emp_row else {
        return Ok(None);
    };

    let mut dept_id: i64 = emp.try_get("department_id")?;
    let mut sec_id: Option<i64> = emp.try_get("section_id")?;
    let mut pos_id: i64 = emp.try_get("position_id")?;
    let mut job_family: Option<String> = emp.try_get("job_family")?;

    let date_str = as_of_date.format("%Y-%m-%d").to_string();
    let mov_row = db::query!(
        "SELECT m.to_department_id, m.to_section_id, m.to_position_id, p.job_family
         FROM employee_movements m
         LEFT JOIN positions p ON p.id = m.to_position_id
         WHERE m.employee_id = {employee_id}
           AND m.effective_date <= CAST({date_str} AS date)
           AND (m.end_date IS NULL OR m.end_date >= CAST({date_str} AS date))
         ORDER BY m.effective_date DESC, m.id DESC
         LIMIT 1"
    )
    .select_one()
    .await?;

    if let Some(m) = mov_row {
        dept_id = m.try_get("to_department_id")?;
        sec_id = m.try_get("to_section_id")?;
        pos_id = m.try_get("to_position_id")?;
        let mov_jf: Option<String> = m.try_get("job_family")?;
        if mov_jf.is_some() {
            job_family = mov_jf;
        }
    }

    Ok(Some(HistoricalAssignment {
        department_id: dept_id,
        section_id: sec_id,
        position_id: pos_id,
        job_family,
    }))
}

pub async fn load_active_profiles_at(as_of_date: NaiveDate) -> laravel::Result<Vec<ProfileCandidate>> {
    let date_str = as_of_date.format("%Y-%m-%d").to_string();
    let prof_rows = db::query!(
        "SELECT id, code, version, TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_date,
                department_id, section_id, position_id, job_family
         FROM assessment_profiles
         WHERE is_active = true AND effective_date <= CAST({date_str} AS date)
         ORDER BY effective_date DESC, id ASC"
    )
    .select()
    .await?;

    let mut candidates = Vec::with_capacity(prof_rows.len());
    for r in prof_rows {
        candidates.push(ProfileCandidate {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            version: r.try_get("version")?,
            eff_date: r.try_get("eff_date")?,
            dept_id: r.try_get("department_id")?,
            sec_id: r.try_get("section_id")?,
            pos_id: r.try_get("position_id")?,
            job_family: r.try_get("job_family")?,
        });
    }
    Ok(candidates)
}

pub fn match_profile(
    candidates: &[ProfileCandidate],
    dept_id: i64,
    sec_id: Option<i64>,
    pos_id: i64,
    job_family: Option<&str>,
) -> Option<ResolvedProfile> {
    let picked = candidates
        .iter()
        .find(|p| p.pos_id == Some(pos_id))
        .or_else(|| sec_id.and_then(|sid| candidates.iter().find(|p| p.sec_id == Some(sid) && p.pos_id.is_none())))
        .or_else(|| {
            candidates
                .iter()
                .find(|p| p.dept_id == Some(dept_id) && p.sec_id.is_none() && p.pos_id.is_none())
        })
        .or_else(|| {
            job_family.and_then(|jf| {
                let alias = normalize_job_family_alias(jf);
                let matches_jf = |p: &&ProfileCandidate| {
                    p.pos_id.is_none()
                        && (p.job_family.eq_ignore_ascii_case(jf)
                            || alias.is_some_and(|a| p.job_family.eq_ignore_ascii_case(a)))
                };
                candidates
                    .iter()
                    .find(|p| p.dept_id.is_none() && p.sec_id.is_none() && matches_jf(p))
                    .or_else(|| candidates.iter().find(matches_jf))
            })
        });

    picked.map(|p| ResolvedProfile {
        id: p.id,
        code: p.code.clone(),
        version: p.version,
        effective_date: p.eff_date.clone(),
    })
}

pub async fn resolve_profile_for_employee(
    employee_id: i64,
    as_of_date: NaiveDate,
) -> laravel::Result<Option<ResolvedProfile>> {
    let Some(assign) = resolve_assignment_for_employee(employee_id, as_of_date).await? else {
        return Ok(None);
    };
    let candidates = load_active_profiles_at(as_of_date).await?;
    Ok(match_profile(
        &candidates,
        assign.department_id,
        assign.section_id,
        assign.position_id,
        assign.job_family.as_deref(),
    ))
}

fn infer_job_family_from_dept_code(code: &str) -> Option<&'static str> {
    let upper = code.trim().to_uppercase();
    if upper.starts_with("SEW") {
        Some("sewing")
    } else if upper.starts_with("CUT") {
        Some("cutting")
    } else if upper == "WSH" || upper == "AWSH" || upper.starts_with("LND") {
        Some("laundry")
    } else if upper.starts_with("FIN") || upper.starts_with("IRN") {
        Some("finishing")
    } else if upper.starts_with("PCK") || upper.starts_with("PACK") {
        Some("packing")
    } else if upper.starts_with("EMB") {
        Some("embroidery")
    } else if upper.starts_with("PRT") || upper.starts_with("PRINT") {
        Some("printing")
    } else if upper.starts_with("SMP") || upper.starts_with("SAMPLE") {
        Some("sample_room")
    } else if upper.starts_with("QC") {
        Some("qc")
    } else if upper.starts_with("IE") {
        Some("ie")
    } else {
        None
    }
}

/// Resolve the department-level KPI profile (section/position unset) used by line-level summaries,
/// with automatic job-family fallback for multi-line departments (e.g. `SEW-L01`..`SEW-L13` -> `KPI-SEWING`).
pub async fn resolve_profile_for_department(
    department_id: i64,
    as_of_date: NaiveDate,
) -> laravel::Result<Option<ResolvedProfile>> {
    let candidates = load_active_profiles_at(as_of_date).await?;
    if let Some(p) = candidates
        .iter()
        .find(|p| p.dept_id == Some(department_id) && p.sec_id.is_none() && p.pos_id.is_none())
    {
        return Ok(Some(ResolvedProfile {
            id: p.id,
            code: p.code.clone(),
            version: p.version,
            effective_date: p.eff_date.clone(),
        }));
    }

    // Fallback 1: infer job_family from active positions in this department (most populated first)
    let pos_jf: Option<String> = db::query!(
        "SELECT p.job_family
         FROM positions p
         LEFT JOIN employees e
           ON e.position_id = p.id
          AND e.deleted_at IS NULL
          AND e.employment_status IN ('active', 'probation')
         WHERE p.department_id = {department_id}
           AND p.is_active = true
           AND NULLIF(TRIM(COALESCE(p.job_family, '')), '') IS NOT NULL
         GROUP BY p.job_family
         ORDER BY COUNT(e.id) DESC, p.job_family ASC
         LIMIT 1"
    )
    .scalar()
    .await?;

    // Fallback 2: infer from department code prefix (e.g. SEW-L01 -> sewing, CUT -> cutting)
    let dept_code: Option<String> = db::query!("SELECT code FROM departments WHERE id = {department_id} LIMIT 1")
        .scalar()
        .await?;

    let jf_candidates: Vec<String> = [
        pos_jf,
        dept_code
            .as_deref()
            .and_then(infer_job_family_from_dept_code)
            .map(str::to_string),
    ]
    .into_iter()
    .flatten()
    .collect();

    for jf in jf_candidates {
        let alias = normalize_job_family_alias(&jf);
        let picked = candidates
            .iter()
            .find(|p| {
                p.dept_id.is_none()
                    && p.sec_id.is_none()
                    && p.pos_id.is_none()
                    && (p.job_family.eq_ignore_ascii_case(&jf)
                        || alias.is_some_and(|a| p.job_family.eq_ignore_ascii_case(a)))
            })
            .or_else(|| {
                candidates.iter().find(|p| {
                    p.pos_id.is_none()
                        && (p.job_family.eq_ignore_ascii_case(&jf)
                            || alias.is_some_and(|a| p.job_family.eq_ignore_ascii_case(a)))
                })
            });
        if let Some(p) = picked {
            return Ok(Some(ResolvedProfile {
                id: p.id,
                code: p.code.clone(),
                version: p.version,
                effective_date: p.eff_date.clone(),
            }));
        }
    }

    Ok(None)
}

/// Batch-resolve historical KPI profiles at `as_of_date` for any number of employees in 3 queries,
/// consulting immutable `employee_movements` (department, section, position, job_family) as of `as_of_date`.
pub async fn resolve_employee_profiles_at_batch(
    employee_ids: &[i64],
    as_of_date: NaiveDate,
) -> laravel::Result<HashMap<i64, Option<ResolvedProfile>>> {
    if employee_ids.is_empty() {
        return Ok(HashMap::new());
    }

    let ids_json = serde_json::to_string(employee_ids)?;
    let date_str = as_of_date.format("%Y-%m-%d").to_string();

    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, e.section_id, e.position_id, p.job_family
         FROM employees e
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))"
    )
    .select()
    .await?;

    let mut assigns: HashMap<i64, HistoricalAssignment> = HashMap::with_capacity(emp_rows.len());
    for r in emp_rows {
        let eid: i64 = r.try_get("id")?;
        assigns.insert(
            eid,
            HistoricalAssignment {
                department_id: r.try_get("department_id")?,
                section_id: r.try_get("section_id")?,
                position_id: r.try_get("position_id")?,
                job_family: r.try_get("job_family")?,
            },
        );
    }

    let mov_rows = db::query!(
        "SELECT DISTINCT ON (m.employee_id)
                m.employee_id, m.to_department_id, m.to_section_id, m.to_position_id, p.job_family
         FROM employee_movements m
         LEFT JOIN positions p ON p.id = m.to_position_id
         WHERE m.employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND m.effective_date <= CAST({date_str} AS date)
           AND (m.end_date IS NULL OR m.end_date >= CAST({date_str} AS date))
         ORDER BY m.employee_id, m.effective_date DESC, m.id DESC"
    )
    .select()
    .await?;

    for r in mov_rows {
        let eid: i64 = r.try_get("employee_id")?;
        if let Some(a) = assigns.get_mut(&eid) {
            a.department_id = r.try_get("to_department_id")?;
            a.section_id = r.try_get("to_section_id")?;
            a.position_id = r.try_get("to_position_id")?;
            let jf: Option<String> = r.try_get("job_family")?;
            if jf.is_some() {
                a.job_family = jf;
            }
        }
    }

    let candidates = load_active_profiles_at(as_of_date).await?;
    let mut out = HashMap::with_capacity(assigns.len());
    for (eid, a) in assigns {
        let prof = match_profile(
            &candidates,
            a.department_id,
            a.section_id,
            a.position_id,
            a.job_family.as_deref(),
        );
        out.insert(eid, prof);
    }
    Ok(out)
}

pub async fn resolve_for_module(
    profile: Option<&ResolvedProfile>,
    source: AssessmentSource,
    as_of_date: NaiveDate,
    smv_enabled: bool,
) -> laravel::Result<ResolvedModuleConfig> {
    let specs = canonical_specs(source, smv_enabled);
    if specs.is_empty() {
        return Ok(ResolvedModuleConfig {
            is_valid: false,
            error: Some(format!(
                "Sumber penilaian {} tidak memiliki registri indikator kanonik.",
                source.as_str()
            )),
            profile_code: profile.map(|p| p.code.clone()),
            profile_version: profile.map(|p| p.version),
            indicators: Vec::new(),
            executed_formulas: BTreeMap::new(),
        });
    }

    let date_str = as_of_date.format("%Y-%m-%d").to_string();

    struct DbIndicator {
        id: i64,
        code: String,
        name: String,
        weight_e2: i128,
        min_e2: i128,
        max_e2: i128,
        eff_date: String,
    }

    struct DbFormula {
        version: i32,
        formula_type: String,
        formula_expression: String,
        parameters_json: Option<Value>,
        eff_date: String,
    }

    let mut ind_by_code: HashMap<String, DbIndicator> = HashMap::new();
    let mut formulas_by_ind: HashMap<i64, DbFormula> = HashMap::new();

    if let Some(prof) = profile {
        let pid = prof.id;
        let src_str = source.as_str();
        let rows = db::query!(
            "SELECT i.id, i.code, i.name, CAST(i.weight_pct AS text) AS w,
                    CAST(i.min_score AS text) AS min_s, CAST(i.max_score AS text) AS max_s,
                    TO_CHAR(i.effective_date, 'YYYY-MM-DD') AS eff_date,
                    f.version AS f_version,
                    f.formula_type AS f_type,
                    f.formula_expression AS f_expr,
                    f.parameters_json AS f_params,
                    TO_CHAR(f.effective_date, 'YYYY-MM-DD') AS f_eff_date
             FROM assessment_indicators i
             LEFT JOIN LATERAL (
                 SELECT version, formula_type, formula_expression, parameters_json, effective_date
                 FROM assessment_formulas
                 WHERE assessment_indicator_id = i.id
                   AND effective_date <= CAST({date_str} AS date)
                 ORDER BY effective_date DESC, version DESC
                 LIMIT 1
             ) f ON true
             WHERE i.assessment_profile_id = {pid}
               AND i.source_module = {src_str}
               AND i.is_active = true
               AND i.effective_date <= CAST({date_str} AS date)
             ORDER BY i.id ASC"
        )
        .select()
        .await?;

        for row in rows {
            let ind_id: i64 = row.try_get("id")?;
            let f_version: Option<i32> = row.try_get("f_version")?;
            if let Some(version) = f_version {
                formulas_by_ind.insert(
                    ind_id,
                    DbFormula {
                        version,
                        formula_type: row.try_get::<Option<String>>("f_type")?.unwrap_or_default(),
                        formula_expression: row.try_get::<Option<String>>("f_expr")?.unwrap_or_default(),
                        parameters_json: row.try_get("f_params")?,
                        eff_date: row.try_get::<Option<String>>("f_eff_date")?.unwrap_or_default(),
                    },
                );
            }

            let code: String = row.try_get("code")?;
            let w_str: String = row.try_get("w")?;
            let min_str: String = row.try_get("min_s")?;
            let max_str: String = row.try_get("max_s")?;
            ind_by_code.insert(
                code.clone(),
                DbIndicator {
                    id: ind_id,
                    code,
                    name: row.try_get("name")?,
                    weight_e2: parse_e2(&w_str),
                    min_e2: parse_e2(&min_str),
                    max_e2: parse_e2(&max_str),
                    eff_date: row.try_get("eff_date")?,
                },
            );
        }
    }

    let has_retired = retired_codes_for(source, smv_enabled)
        .iter()
        .any(|rc| ind_by_code.contains_key(*rc));

    let mut matched: HashMap<&'static str, &DbIndicator> = HashMap::new();
    for spec in &specs {
        if let Some(ind) = ind_by_code.get(spec.code) {
            matched.insert(spec.code, ind);
        } else if let Some(alias) = direct_five_s_alias(source, spec.code)
            && let Some(ind) = ind_by_code.get(alias)
        {
            matched.insert(spec.code, ind);
        }
    }

    let mut resolved = Vec::with_capacity(specs.len());

    if !matched.is_empty() && !has_retired {
        let weight_sum_e2: i128 = matched.values().map(|ind| ind.weight_e2).sum();
        if weight_sum_e2 != 10_000 {
            return Ok(ResolvedModuleConfig {
                is_valid: false,
                error: Some(format!(
                    "Konfigurasi KPI tidak valid: total bobot indikator modul {} pada profil {} adalah {}% (harus tepat 100.00%).",
                    source.short_label(),
                    profile.map_or("—", |p| p.code.as_str()),
                    format_e2(weight_sum_e2),
                )),
                profile_code: profile.map(|p| p.code.clone()),
                profile_version: profile.map(|p| p.version),
                indicators: Vec::new(),
                executed_formulas: BTreeMap::new(),
            });
        }

        for spec in &specs {
            let defaults_params = parse_json_object(spec.parameters_json);
            if let Some(ind) = matched.get(spec.code) {
                let formula = formulas_by_ind.get(&ind.id);
                let params = merge_params(defaults_params, formula.and_then(|f| f.parameters_json.as_ref()));
                resolved.push(ResolvedIndicatorDef {
                    code: spec.code.to_string(),
                    name: if source == AssessmentSource::FiveS {
                        spec.name.to_string()
                    } else {
                        ind.name.clone()
                    },
                    weight_e2: ind.weight_e2,
                    min_score_e2: ind.min_e2,
                    max_score_e2: ind.max_e2,
                    formula_version: formula.map_or(1, |f| f.version),
                    formula_type: formula
                        .map_or_else(|| spec.formula_type.as_str().to_string(), |f| f.formula_type.clone()),
                    formula_expression: formula
                        .map_or_else(|| spec.formula_expression.to_string(), |f| f.formula_expression.clone()),
                    effective_date: formula.map_or_else(|| ind.eff_date.clone(), |f| f.eff_date.clone()),
                    parameters: params,
                    source_indicator_code: ind.code.clone(),
                    config_source: "profile".to_string(),
                });
            } else {
                resolved.push(ResolvedIndicatorDef {
                    code: spec.code.to_string(),
                    name: spec.name.to_string(),
                    weight_e2: 0,
                    min_score_e2: 0,
                    max_score_e2: 10_000,
                    formula_version: 1,
                    formula_type: spec.formula_type.as_str().to_string(),
                    formula_expression: spec.formula_expression.to_string(),
                    effective_date: profile.map_or_else(|| "2023-01-01".to_string(), |p| p.effective_date.clone()),
                    parameters: defaults_params,
                    source_indicator_code: spec.code.to_string(),
                    config_source: "profile_excluded_zero_weight".to_string(),
                });
            }
        }
    } else {
        for spec in &specs {
            let defaults_params = parse_json_object(spec.parameters_json);
            let mut params = defaults_params.clone();
            let mut f_ver = 1;
            let mut f_type = spec.formula_type.as_str().to_string();
            let mut f_expr = spec.formula_expression.to_string();
            let mut f_eff = profile.map_or_else(|| "2023-01-01".to_string(), |p| p.effective_date.clone());
            let mut src_code = spec.code.to_string();
            let mut cfg_src = "default_canonical".to_string();
            let mut min_e2 = 0;
            let mut max_e2 = 10_000;

            let mut candidates = vec![spec.code];
            candidates.extend_from_slice(legacy_parameter_aliases(source, spec.code));

            for alias in candidates {
                let Some(ind) = ind_by_code.get(alias) else {
                    continue;
                };
                if let Some(formula) = formulas_by_ind.get(&ind.id)
                    && formula.version >= 2
                {
                    params = merge_params(defaults_params, formula.parameters_json.as_ref());
                    f_ver = formula.version;
                    f_type = formula.formula_type.clone();
                    f_expr = formula.formula_expression.clone();
                    f_eff = formula.eff_date.clone();
                    src_code = ind.code.clone();
                    cfg_src = "profile_alias_override".to_string();
                    min_e2 = ind.min_e2;
                    max_e2 = ind.max_e2;
                    break;
                }
            }

            resolved.push(ResolvedIndicatorDef {
                code: spec.code.to_string(),
                name: spec.name.to_string(),
                weight_e2: spec.weight_e2,
                min_score_e2: min_e2,
                max_score_e2: max_e2,
                formula_version: f_ver,
                formula_type: f_type,
                formula_expression: f_expr,
                effective_date: f_eff,
                parameters: params,
                source_indicator_code: src_code,
                config_source: cfg_src,
            });
        }
    }

    let mut executed = BTreeMap::new();
    for item in &resolved {
        executed.insert(
            item.code.clone(),
            json!({
                "indicator_name": item.name,
                "source_indicator_code": item.source_indicator_code,
                "weight_pct": format_e2(item.weight_e2),
                "version": item.formula_version,
                "formula_type": item.formula_type,
                "formula_expression": item.formula_expression,
                "parameters": item.parameters,
                "effective_date": item.effective_date,
                "config_source": item.config_source,
            }),
        );
    }

    Ok(ResolvedModuleConfig {
        is_valid: true,
        error: None,
        profile_code: profile.map(|p| p.code.clone()),
        profile_version: profile.map(|p| p.version),
        indicators: resolved,
        executed_formulas: executed,
    })
}

/// Resolve the active module weight `(weight_e2, is_required)` for a KPI profile as of `as_of_date`.
/// Returns `Ok(None)` when no profile or no versioned weight rows exist (allowing default fallback).
pub async fn resolve_profile_module_weights(
    profile: Option<&ResolvedProfile>,
    as_of_date: NaiveDate,
) -> laravel::Result<Option<HashMap<&'static str, (i128, bool)>>> {
    let Some(prof) = profile else {
        return Ok(None);
    };
    let pid = prof.id;
    let d_str = as_of_date.format("%Y-%m-%d").to_string();
    let ver: Option<i32> = db::query!(
        "SELECT version
         FROM assessment_weights
         WHERE assessment_profile_id = {pid}
           AND effective_date <= CAST({d_str} AS date)
         ORDER BY effective_date DESC, version DESC
         LIMIT 1"
    )
    .scalar()
    .await?;

    let Some(ver) = ver else {
        return Ok(None);
    };

    let rows = db::query!(
        "SELECT source_module, CAST(weight_pct AS text) AS wp_str, is_required
         FROM assessment_weights
         WHERE assessment_profile_id = {pid} AND version = {ver}"
    )
    .select()
    .await?;
    if rows.is_empty() {
        return Ok(None);
    }

    let mut map = HashMap::with_capacity(AssessmentSource::ALL.len());
    for src in AssessmentSource::ALL {
        map.insert(src.as_str(), (0i128, false));
    }
    for r in rows {
        let raw: String = r.try_get("source_module")?;
        if let Some(src) = AssessmentSource::from_db(&raw) {
            let w_str: String = r.try_get("wp_str")?;
            let req: bool = r.try_get("is_required")?;
            map.insert(src.as_str(), (parse_e2(&w_str), req));
        }
    }
    Ok(Some(map))
}

pub fn numeric_param_e4(params: &Value, key: &str, default_e4: i128, min_e4: i128, max_e4: i128) -> i128 {
    let Some(obj) = params.as_object() else {
        return default_e4;
    };
    let Some(raw) = obj.get(key) else {
        return default_e4;
    };
    let val_e4 = if let Some(n) = raw.as_f64() {
        if !n.is_finite() {
            return default_e4;
        }
        match try_parse_e4(&format!("{n:.4}")) {
            Some(v) => v,
            None => return default_e4,
        }
    } else if let Some(s) = raw.as_str() {
        match try_parse_e4(s) {
            Some(v) => v,
            None => return default_e4,
        }
    } else {
        return default_e4;
    };
    if val_e4 < min_e4 || val_e4 > max_e4 {
        default_e4
    } else {
        val_e4
    }
}

fn parse_json_object(raw: &str) -> Value {
    let v: Value = serde_json::from_str(raw).unwrap_or_else(|_| json!({}));
    if v.is_object() { v } else { json!({}) }
}

fn merge_params(defaults: Value, override_val: Option<&Value>) -> Value {
    let mut map = defaults.as_object().cloned().unwrap_or_default();
    if let Some(obj) = override_val.and_then(|v| v.as_object()) {
        for (k, v) in obj {
            map.insert(k.clone(), v.clone());
        }
    }
    Value::Object(map)
}

fn retired_codes_for(source: AssessmentSource, smv_enabled: bool) -> Vec<&'static str> {
    let mut list = match source {
        AssessmentSource::Production => vec!["PROD-UTL", "PROD-CMP", "PROD-SOP", "PROD-FLX"],
        AssessmentSource::Qc => vec!["QC-RPT", "QC-CMP", "QC-SLF"],
        AssessmentSource::Ie => vec!["IE-EFF", "IE-MSK", "IE-IMP"],
        AssessmentSource::Hse => vec!["HSE-TRN", "HSE-HZD", "HSE-HZR"],
        AssessmentSource::FiveS | AssessmentSource::Hrd => Vec::new(),
    };
    if source == AssessmentSource::Production {
        if smv_enabled {
            list.push("PROD-CST");
        } else {
            list.push("PROD-RWK");
            list.push("PROD-PRD");
        }
    }
    list
}

fn direct_five_s_alias(source: AssessmentSource, code: &str) -> Option<&'static str> {
    if source != AssessmentSource::FiveS {
        return None;
    }
    match code {
        "5R-RINGKAS" => Some("5S-SEIRI"),
        "5R-RAPI" => Some("5S-SEITON"),
        "5R-RESIK" => Some("5S-SEISO"),
        "5R-RAWAT" => Some("5S-SEIKETSU"),
        "5R-RAJIN" => Some("5S-SHITSUKE"),
        _ => None,
    }
}

fn legacy_parameter_aliases(source: AssessmentSource, code: &str) -> &'static [&'static str] {
    match (source, code) {
        (AssessmentSource::Production, "PROD-TGT") => {
            &["SEW-TGT", "CUT-OUT", "PCK-PRD", "EMB-PRD", "PRT-PRD", "LND-PRD"]
        }
        (AssessmentSource::Production, "PROD-PRD") => &["SEW-EFF", "FIN-PRD"],
        (AssessmentSource::Production, "PROD-RWK") => &["SEW-PRW"],
        (AssessmentSource::Qc, "QC-DEF") => &["SEW-DEF", "CUT-DEF", "FIN-DEF", "EMB-DEF", "PRT-DEF"],
        (AssessmentSource::Qc, "QC-RWK") => &["SEW-RWK", "FIN-RWK", "LND-RWK"],
        (AssessmentSource::Qc, "QC-FPY") => &["SEW-FPY", "FIN-QLT", "EMB-QLT", "PRT-QLT"],
        (AssessmentSource::Ie, "IE-SKL") => &["SEW-SKL", "MTC-TEC"],
        (AssessmentSource::Ie, "IE-MCH") => &["SEW-MCH", "EMB-MCH"],
        (AssessmentSource::Ie, "IE-OPR") => &["SEW-OPR"],
        (AssessmentSource::FiveS, "5R-RINGKAS") => &["5S-SEIRI"],
        (AssessmentSource::FiveS, "5R-RAPI") => &["5S-SEITON"],
        (AssessmentSource::FiveS, "5R-RESIK") => &["5S-SEISO"],
        (AssessmentSource::FiveS, "5R-RAWAT") => &["5S-SEIKETSU"],
        (AssessmentSource::FiveS, "5R-RAJIN") => &["5S-SHITSUKE"],
        _ => &[],
    }
}
