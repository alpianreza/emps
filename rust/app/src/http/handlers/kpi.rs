use std::collections::HashMap;

use chrono::NaiveDate;
use laravel::auth::Authenticated;
use laravel::db;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};

use crate::governance;
use crate::hrd::scoring::{format_e2, parse_e2};
use crate::kpi::{
    self, AssessmentSource, CreateIndicatorPayload, FormulaType, ProfilePayload, PublishFormulaPayload,
    SourceWeightInput, UpdateIndicatorPayload,
};
use crate::models::User;
use crate::scoring::engine::{
    WeightRecalcPreview, preview_profile_weight_recalculation, recalculate_profile_weights,
    start_kpi_dynamic_recalc_async,
};

#[laravel::input]
#[validate(authenticated)]
pub struct RecalculateProfileWeightsInput {
    #[validate(required, min_value(1))]
    expected_version: i32,
    #[validate(required)]
    period_ids_json: String,
    #[validate(required, max_length(120))]
    confirmation_token: String,
    reason: Option<String>,
}

#[laravel::query]
pub struct KpiIndexQuery {
    profile_id: Option<i64>,
    search: Option<String>,
    source: Option<String>,
    #[serde(default)]
    show_archived: bool,
    history_indicator_id: Option<i64>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveProfileInput {
    id: Option<i64>,
    #[validate(required, max_length(50))]
    code: String,
    #[validate(required, max_length(150))]
    name: String,
    department_id: Option<i64>,
    section_id: Option<i64>,
    position_id: Option<i64>,
    #[validate(required, max_length(40))]
    job_family: String,
    description: Option<String>,
    effective_date: Option<String>,
    #[serde(default)]
    is_active: bool,
    reason: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveWeightsInput {
    #[validate(required)]
    effective_date: String,
    #[validate(required, min_length(5), max_length(500))]
    change_notes: String,
    #[validate(required)]
    hrd_weight: String,
    #[serde(default)]
    hrd_required: bool,
    #[validate(required)]
    production_weight: String,
    #[serde(default)]
    production_required: bool,
    #[validate(required)]
    qc_weight: String,
    #[serde(default)]
    qc_required: bool,
    #[validate(required)]
    ie_weight: String,
    #[serde(default)]
    ie_required: bool,
    #[validate(required)]
    hse_weight: String,
    #[serde(default)]
    hse_required: bool,
    #[validate(required)]
    five_s_weight: String,
    #[serde(default)]
    five_s_required: bool,
    #[serde(default)]
    auto_recalculate: bool,
    progress_key: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct CreateIndicatorInput {
    #[validate(required)]
    source_module: String,
    #[validate(required, max_length(60))]
    code: String,
    #[validate(required, max_length(150))]
    name: String,
    description: Option<String>,
    #[validate(required, max_length(150))]
    data_source: String,
    #[validate(required)]
    weight_pct: String,
    min_score: Option<String>,
    max_score: Option<String>,
    applicable_position_id: Option<i64>,
    effective_date: Option<String>,
    #[serde(default)]
    is_active: bool,
    #[validate(required)]
    formula_type: String,
    #[validate(required, max_length(2000))]
    formula_expression: String,
    #[validate(max_length(8000))]
    parameters_json: Option<String>,
    change_notes: Option<String>,
    #[serde(default)]
    auto_recalculate: bool,
    progress_key: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct UpdateIndicatorInput {
    #[validate(required, max_length(150))]
    name: String,
    description: Option<String>,
    #[validate(required, max_length(150))]
    data_source: String,
    #[validate(required)]
    weight_pct: String,
    min_score: Option<String>,
    max_score: Option<String>,
    applicable_position_id: Option<i64>,
    #[serde(default)]
    is_active: bool,
    #[validate(required, min_length(5), max_length(500))]
    reason: String,
    #[serde(default)]
    auto_recalculate: bool,
    progress_key: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct PublishFormulaInput {
    #[validate(required)]
    formula_type: String,
    #[validate(required, max_length(2000))]
    formula_expression: String,
    #[validate(max_length(8000))]
    parameters_json: Option<String>,
    #[validate(required)]
    effective_date: String,
    #[validate(required, min_length(5), max_length(500))]
    change_notes: String,
    #[serde(default)]
    auto_recalculate: bool,
    progress_key: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SyncSimplifiedInput {
    #[serde(default)]
    auto_recalculate: bool,
    progress_key: Option<String>,
}

#[derive(Serialize)]
struct ProfileSummary {
    id: i64,
    code: String,
    name: String,
    display_name: String,
    department_id: Option<i64>,
    department_name: Option<String>,
    section_id: Option<i64>,
    position_id: Option<i64>,
    job_family: String,
    description: Option<String>,
    effective_date: String,
    version: i32,
    is_active: bool,
    covered_employees_count: i64,
    indicators_count: i64,
}

#[derive(Serialize, Clone)]
struct WeightRow {
    source_module: String,
    source_label: String,
    weight_pct: String,
    is_required: bool,
    is_active: bool,
    version: i32,
    effective_date: String,
    change_notes: Option<String>,
    created_by_name: Option<String>,
    created_at: Option<String>,
}

#[derive(Serialize)]
struct IndicatorRow {
    id: i64,
    source_module: String,
    source_label: String,
    code: String,
    name: String,
    description: Option<String>,
    data_source: String,
    weight_pct: String,
    min_score: String,
    max_score: String,
    applicable_position_id: Option<i64>,
    applicable_position_name: Option<String>,
    effective_date: String,
    version: i32,
    is_active: bool,
    formulas_count: i64,
    formula_version: Option<i32>,
    formula_type: Option<String>,
    formula_type_label: Option<String>,
    formula_expression: Option<String>,
    parameters_json: Option<String>,
    formula_effective_date: Option<String>,
}

#[derive(Serialize)]
struct FormulaVersionRow {
    id: i64,
    version: i32,
    formula_type: String,
    formula_type_label: String,
    formula_expression: String,
    parameters_json: String,
    effective_date: String,
    is_current: bool,
    change_notes: String,
    created_by_name: Option<String>,
    created_at: Option<String>,
}

#[derive(Serialize)]
struct SimpleOrgOption {
    id: i64,
    code: String,
    name: String,
    department_id: Option<i64>,
}

fn strip_template_prefix(name: &str) -> String {
    let trimmed = name.trim();
    if let Some(rest) = trimmed.strip_prefix("Template KPI") {
        let rest = rest.trim_start();
        for sep in ['—', '–', '-'] {
            if let Some(after) = rest.strip_prefix(sep) {
                return after.trim().to_string();
            }
        }
    }
    trimmed.to_string()
}

fn module_sort_rank(src: &str) -> u8 {
    match src {
        "hrd" => 1,
        "production" => 2,
        "qc" => 3,
        "ie" => 4,
        "hse" => 5,
        "five_s" => 6,
        _ => 99,
    }
}

fn five_r_sort_rank(code: &str) -> u8 {
    match code.to_uppercase().as_str() {
        "5R-RINGKAS" => 1,
        "5R-RAPI" => 2,
        "5R-RESIK" => 3,
        "5R-RAWAT" => 4,
        "5R-RAJIN" => 5,
        "5S-SEIRI" => 6,
        "5S-SEITON" => 7,
        "5S-SEISO" => 8,
        "5S-SEIKETSU" => 9,
        "5S-SHITSUKE" => 10,
        _ => 99,
    }
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<KpiIndexQuery>,
) -> laravel::Result<Page> {
    user.require_permission("kpi.view").await?;
    let can_manage = user.can("kpi.manage").await?;
    let can_run_scoring = user.can("scoring.run").await?;
    let smv_enabled = governance::is_smv_enabled().await?;

    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let source_filter = query.source.filter(|s| AssessmentSource::from_db(s).is_some());
    let show_archived = query.show_archived;

    // Compute real covered employee counts per profile using the exact runtime `match_profile` resolver.
    let today = chrono::Local::now().date_naive();
    let profile_candidates = kpi::runtime::load_active_profiles_at(today).await?;
    let active_emp_rows = db::query!(
        "SELECT e.department_id, e.section_id, e.position_id, p.job_family
         FROM employees e
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL
           AND e.employment_status IN ('active', 'probation')"
    )
    .select()
    .await?;

    let mut covered_by_profile: HashMap<i64, i64> = HashMap::new();
    for er in active_emp_rows {
        let did: i64 = er.try_get("department_id")?;
        let sid: Option<i64> = er.try_get("section_id")?;
        let pid: i64 = er.try_get("position_id")?;
        let jf: Option<String> = er.try_get("job_family")?;
        if let Some(matched) = kpi::runtime::match_profile(&profile_candidates, did, sid, pid, jf.as_deref()) {
            *covered_by_profile.entry(matched.id).or_insert(0) += 1;
        }
    }

    let prof_rows = db::query!(
        "SELECT p.id, p.code, p.name, p.department_id, d.name AS dept_name,
                p.section_id, p.position_id, p.job_family, p.description,
                TO_CHAR(p.effective_date, 'YYYY-MM-DD') AS eff_date,
                p.version, p.is_active,
                COALESCE(ic.ind_cnt, 0) AS indicators_count
         FROM assessment_profiles p
         LEFT JOIN departments d ON d.id = p.department_id
         LEFT JOIN (
             SELECT assessment_profile_id, COUNT(*) AS ind_cnt
             FROM assessment_indicators
             WHERE is_active = true
             GROUP BY assessment_profile_id
         ) ic ON ic.assessment_profile_id = p.id
         WHERE CAST({search_like} AS text) IS NULL
            OR p.code ILIKE {search_like}
            OR p.name ILIKE {search_like}
            OR p.job_family ILIKE {search_like}
            OR COALESCE(d.name, '') ILIKE {search_like}"
    )
    .select()
    .await?;

    let mut profiles = Vec::with_capacity(prof_rows.len());
    for row in prof_rows {
        let prof_id: i64 = row.try_get("id")?;
        let code: String = row.try_get("code")?;
        let name: String = row.try_get("name")?;
        let department_id: Option<i64> = row.try_get("department_id")?;
        let covered_employees_count = covered_by_profile.get(&prof_id).copied().unwrap_or(0);
        let display_name = strip_template_prefix(&name);

        profiles.push(ProfileSummary {
            id: prof_id,
            code,
            name,
            display_name,
            department_id,
            department_name: row.try_get("dept_name")?,
            section_id: row.try_get("section_id")?,
            position_id: row.try_get("position_id")?,
            job_family: row.try_get("job_family")?,
            description: row.try_get("description")?,
            effective_date: row.try_get("eff_date")?,
            version: row.try_get("version")?,
            is_active: row.try_get("is_active")?,
            covered_employees_count,
            indicators_count: row.try_get("indicators_count")?,
        });
    }

    // Sort profiles exactly like Blade: covered employees DESC, then display_name ASC
    profiles.sort_by(|a, b| {
        b.covered_employees_count
            .cmp(&a.covered_employees_count)
            .then_with(|| a.display_name.to_lowercase().cmp(&b.display_name.to_lowercase()))
    });

    let selected_id = query
        .profile_id
        .filter(|id| profiles.iter().any(|p| p.id == *id))
        .or_else(|| profiles.iter().find(|p| p.code == "KPI-SEWING").map(|p| p.id))
        .or_else(|| profiles.first().map(|p| p.id));

    let mut active_weights: Vec<WeightRow> = Vec::new();
    let mut weight_history: Vec<WeightRow> = Vec::new();
    let mut all_weights: Vec<WeightRow> = Vec::new();
    let mut indicators: Vec<IndicatorRow> = Vec::new();
    let mut module_weight_sums: HashMap<String, i128> = HashMap::new();

    if let Some(pid) = selected_id {
        let w_rows = db::query!(
            "SELECT w.source_module, CAST(w.weight_pct AS text) AS w_text, w.is_required,
                    w.version, TO_CHAR(w.effective_date, 'YYYY-MM-DD') AS eff_date,
                    w.is_active, w.change_notes,
                    u.name AS created_by_name,
                    TO_CHAR(w.created_at AT TIME ZONE 'UTC' AT TIME ZONE 'Asia/Jakarta', 'YYYY-MM-DD HH24:MI') || ' WIB' AS created_at_str
             FROM assessment_weights w
             LEFT JOIN users u ON u.id = w.created_by
             WHERE w.assessment_profile_id = {pid}
             ORDER BY w.version DESC, w.source_module ASC"
        )
        .select()
        .await?;

        for row in w_rows {
            let src_str: String = row.try_get("source_module")?;
            let is_active: bool = row.try_get("is_active")?;
            let w_item = WeightRow {
                source_label: AssessmentSource::from_db(&src_str)
                    .map(|s| s.short_label().to_string())
                    .unwrap_or_else(|| src_str.clone()),
                source_module: src_str,
                weight_pct: format_e2(parse_e2(&row.try_get::<String>("w_text")?)),
                is_required: row.try_get("is_required")?,
                is_active,
                version: row.try_get("version")?,
                effective_date: row.try_get("eff_date")?,
                change_notes: row.try_get("change_notes")?,
                created_by_name: row.try_get("created_by_name")?,
                created_at: row.try_get("created_at_str")?,
            };
            all_weights.push(w_item.clone());
            if is_active {
                active_weights.push(w_item);
            } else {
                weight_history.push(w_item);
            }
        }

        // Load ALL indicators (active + archived) for the selected profile so client
        // can filter instantaneously by source pill & toggle Arsip Lama without round-trips.
        let ind_rows = db::query!(
            "SELECT i.id, i.source_module, i.code, i.name, i.description, i.data_source,
                    CAST(i.weight_pct AS text) AS w_text,
                    CAST(i.min_score AS text) AS min_s,
                    CAST(i.max_score AS text) AS max_s,
                    i.applicable_position_id, pos.name AS pos_name,
                    TO_CHAR(i.effective_date, 'YYYY-MM-DD') AS eff_date,
                    i.version, i.is_active,
                    COALESCE(fc.f_cnt, 0) AS formulas_count,
                    f.version AS f_version,
                    f.formula_type, f.formula_expression, f.parameters_json,
                    TO_CHAR(f.effective_date, 'YYYY-MM-DD') AS f_eff_date
             FROM assessment_indicators i
             LEFT JOIN positions pos ON pos.id = i.applicable_position_id
             LEFT JOIN assessment_formulas f ON f.assessment_indicator_id = i.id AND f.is_current = true
             LEFT JOIN (
                 SELECT assessment_indicator_id, COUNT(*) AS f_cnt
                 FROM assessment_formulas
                 GROUP BY assessment_indicator_id
             ) fc ON fc.assessment_indicator_id = i.id
             WHERE i.assessment_profile_id = {pid}"
        )
        .select()
        .await?;

        let mut raw_indicators: Vec<(i128, IndicatorRow)> = Vec::with_capacity(ind_rows.len());
        for row in ind_rows {
            let src_str: String = row.try_get("source_module")?;
            let w_e2 = parse_e2(&row.try_get::<String>("w_text")?);
            let is_active: bool = row.try_get("is_active")?;
            if is_active {
                *module_weight_sums.entry(src_str.clone()).or_insert(0) += w_e2;
            }
            let ftype: Option<String> = row.try_get("formula_type")?;
            let ftype_label = ftype
                .as_deref()
                .and_then(FormulaType::from_db)
                .map(|t| t.label().to_string());
            let pjson: Option<Value> = row.try_get("parameters_json")?;
            let pjson_str = pjson.map(|v| v.to_string());

            raw_indicators.push((
                w_e2,
                IndicatorRow {
                    id: row.try_get("id")?,
                    source_label: AssessmentSource::from_db(&src_str)
                        .map(|s| s.short_label().to_string())
                        .unwrap_or_else(|| src_str.clone()),
                    source_module: src_str,
                    code: row.try_get("code")?,
                    name: row.try_get("name")?,
                    description: row.try_get("description")?,
                    data_source: row.try_get("data_source")?,
                    weight_pct: format_e2(w_e2),
                    min_score: format_e2(parse_e2(&row.try_get::<String>("min_s")?)),
                    max_score: format_e2(parse_e2(&row.try_get::<String>("max_s")?)),
                    applicable_position_id: row.try_get("applicable_position_id")?,
                    applicable_position_name: row.try_get("pos_name")?,
                    effective_date: row.try_get("eff_date")?,
                    version: row.try_get("version")?,
                    is_active,
                    formulas_count: row.try_get("formulas_count")?,
                    formula_version: row.try_get("f_version")?,
                    formula_type: ftype,
                    formula_type_label: ftype_label,
                    formula_expression: row.try_get("formula_expression")?,
                    parameters_json: pjson_str,
                    formula_effective_date: row.try_get("f_eff_date")?,
                },
            ));
        }

        // Canonical sort matching KpiManager::sortIndicatorsCanonically
        raw_indicators.sort_by(|(wa, a), (wb, b)| {
            b.is_active
                .cmp(&a.is_active)
                .then_with(|| module_sort_rank(&a.source_module).cmp(&module_sort_rank(&b.source_module)))
                .then_with(|| {
                    if a.source_module == "five_s" {
                        five_r_sort_rank(&a.code).cmp(&five_r_sort_rank(&b.code))
                    } else {
                        std::cmp::Ordering::Equal
                    }
                })
                .then_with(|| wb.cmp(wa))
                .then_with(|| a.code.cmp(&b.code))
        });

        indicators = raw_indicators.into_iter().map(|(_, ind)| ind).collect();
    }

    let module_sums_fmt: HashMap<String, String> =
        module_weight_sums.into_iter().map(|(k, v)| (k, format_e2(v))).collect();

    let mut formula_history: Vec<FormulaVersionRow> = Vec::new();
    if let Some(hid) = query.history_indicator_id {
        let fh_rows = db::query!(
            "SELECT f.id, f.version, f.formula_type, f.formula_expression, f.parameters_json,
                    TO_CHAR(f.effective_date, 'YYYY-MM-DD') AS eff_date, f.is_current, f.change_notes,
                    u.name AS created_by_name,
                    TO_CHAR(f.created_at AT TIME ZONE 'UTC' AT TIME ZONE 'Asia/Jakarta', 'YYYY-MM-DD HH24:MI') || ' WIB' AS created_at_str
             FROM assessment_formulas f
             LEFT JOIN users u ON u.id = f.created_by
             WHERE f.assessment_indicator_id = {hid}
             ORDER BY f.version DESC"
        )
        .select()
        .await?;

        for row in fh_rows {
            let ft: String = row.try_get("formula_type")?;
            let ft_label = FormulaType::from_db(&ft)
                .map(|t| t.label().to_string())
                .unwrap_or_else(|| ft.clone());
            let pj: Option<Value> = row.try_get("parameters_json")?;
            formula_history.push(FormulaVersionRow {
                id: row.try_get("id")?,
                version: row.try_get("version")?,
                formula_type: ft,
                formula_type_label: ft_label,
                formula_expression: row.try_get("formula_expression")?,
                parameters_json: pj.map(|v| v.to_string()).unwrap_or_else(|| "{}".into()),
                effective_date: row.try_get("eff_date")?,
                is_current: row.try_get("is_current")?,
                change_notes: row.try_get("change_notes")?,
                created_by_name: row.try_get("created_by_name")?,
                created_at: row.try_get("created_at_str")?,
            });
        }
    }

    let dept_rows = db::query!(
        "SELECT d.id, d.code, d.name
         FROM departments d
         WHERE d.is_active = true
           AND EXISTS (
               SELECT 1 FROM employees e
               WHERE e.department_id = d.id
                 AND e.deleted_at IS NULL
                 AND e.employment_status IN ('active', 'probation')
           )
         ORDER BY d.name ASC"
    )
    .select()
    .await?;
    let mut departments = Vec::with_capacity(dept_rows.len());
    for r in dept_rows {
        departments.push(SimpleOrgOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            department_id: None,
        });
    }

    let pos_rows =
        db::query!("SELECT id, code, name, department_id FROM positions WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut positions = Vec::with_capacity(pos_rows.len());
    for r in pos_rows {
        positions.push(SimpleOrgOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            department_id: Some(r.try_get("department_id")?),
        });
    }

    let open_period_rows = db::query!(
        "SELECT id, code, name,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS start_date,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS end_date,
                status
         FROM assessment_periods
         WHERE status IN ('open', 'reopened')
         ORDER BY end_date DESC, id DESC
         LIMIT 5"
    )
    .select()
    .await?;
    let mut open_periods = Vec::with_capacity(open_period_rows.len());
    for r in open_period_rows {
        open_periods.push(serde_json::json!({
            "id": r.try_get::<i64>("id")?,
            "code": r.try_get::<String>("code")?,
            "name": r.try_get::<String>("name")?,
            "start_date": r.try_get::<String>("start_date")?,
            "end_date": r.try_get::<String>("end_date")?,
            "status": r.try_get::<String>("status")?,
        }));
    }

    Ok(inertia::render(
        "Kpi/Index",
        props! {
            canManage => can_manage,
            canRunScoring => can_run_scoring,
            smvEnabled => smv_enabled,
            filters => props! {
                profileId => selected_id,
                search => search,
                source => source_filter,
                showArchived => show_archived,
                historyIndicatorId => query.history_indicator_id,
            },
            profiles => profiles,
            activeWeights => active_weights,
            weightHistory => weight_history,
            allWeights => all_weights,
            indicators => indicators,
            moduleWeightSums => module_sums_fmt,
            formulaHistory => formula_history,
            departments => departments,
            positions => positions,
            openPeriods => open_periods,
        },
    ))
}

pub async fn save_profile(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: SaveProfileInput = request.validate().await?;
    let eff_date = match form.effective_date.as_deref().filter(|s| !s.is_empty()) {
        Some(s) => parse_ymd(s, "effective_date")?,
        None => chrono::Local::now().date_naive(),
    };
    let is_new = form.id.is_none();
    let reason = form
        .reason
        .unwrap_or_else(|| "Pengelolaan profil konfigurasi KPI".to_string());

    let pid = kpi::save_profile(
        ProfilePayload {
            id: form.id,
            code: form.code,
            name: form.name,
            department_id: form.department_id,
            section_id: form.section_id,
            position_id: form.position_id,
            job_family: form.job_family,
            description: form.description,
            effective_date: eff_date,
            is_active: form.is_active,
        },
        &reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    inertia::flash(
        "toast",
        if is_new {
            "Profil KPI baru berhasil dibuat."
        } else {
            "Profil KPI berhasil diperbarui."
        },
    )?;
    Ok(Redirect::to(format!("/kpi?profile_id={pid}")))
}

pub async fn save_weights(
    Params(profile_id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: SaveWeightsInput = request.validate().await?;
    let eff_date = parse_ymd(&form.effective_date, "effective_date")?;

    let mut weights: HashMap<AssessmentSource, SourceWeightInput> = HashMap::new();
    weights.insert(
        AssessmentSource::Hrd,
        SourceWeightInput {
            weight_pct: form.hrd_weight,
            is_required: form.hrd_required,
        },
    );
    weights.insert(
        AssessmentSource::Production,
        SourceWeightInput {
            weight_pct: form.production_weight,
            is_required: form.production_required,
        },
    );
    weights.insert(
        AssessmentSource::Qc,
        SourceWeightInput {
            weight_pct: form.qc_weight,
            is_required: form.qc_required,
        },
    );
    weights.insert(
        AssessmentSource::Ie,
        SourceWeightInput {
            weight_pct: form.ie_weight,
            is_required: form.ie_required,
        },
    );
    weights.insert(
        AssessmentSource::Hse,
        SourceWeightInput {
            weight_pct: form.hse_weight,
            is_required: form.hse_required,
        },
    );
    weights.insert(
        AssessmentSource::FiveS,
        SourceWeightInput {
            weight_pct: form.five_s_weight,
            is_required: form.five_s_required,
        },
    );

    let next_ver = kpi::update_source_weights(
        profile_id,
        &weights,
        eff_date,
        &form.change_notes,
        Some(user.id),
        Some(&request),
    )
    .await?;

    if form.auto_recalculate && user.can("scoring.run").await? {
        let job_key = start_kpi_dynamic_recalc_async(
            Some(profile_id),
            eff_date,
            Some(user.id),
            format!(
                "Sinkronisasi dinamis otomatis setelah perubahan bobot v{next_ver}: {}",
                form.change_notes.trim()
            ),
            form.progress_key.unwrap_or_default(),
        )
        .await?;
        inertia::flash("kpiRecalcJobKey", job_key)?;
        inertia::flash(
            "toast",
            format!(
                "Bobot sumber versi v{next_ver} disimpan. Skor periode terbuka & histori sedang diselaraskan otomatis."
            ),
        )?;
    } else {
        // Manual CONFIRM flow: compute read-only impact preview for admin approval without auto-recalculating.
        let preview = preview_profile_weight_recalculation(profile_id, next_ver).await?;
        inertia::flash("weightRecalcConfirm", &preview)?;
        inertia::flash(
            "toast",
            format!(
                "Bobot sumber versi v{next_ver} berhasil dipublikasikan (histori lama tetap utuh). Tinjau dialog konfirmasi untuk menjalankan rekalkulasi."
            ),
        )?;
    }
    Ok(Redirect::to(format!("/kpi?profile_id={profile_id}")))
}

pub async fn recalculate_weights_preview(
    Params(profile_id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<Json<WeightRecalcPreview>> {
    user.require_permission("kpi.manage").await?;
    let latest_ver: i32 = db::query!(
        "SELECT COALESCE(MAX(version), 0) FROM assessment_weights WHERE assessment_profile_id = {profile_id}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if latest_ver <= 0 {
        invalid!(weights => "Profil KPI ini belum memiliki versi bobot sumber.");
    }
    let preview = preview_profile_weight_recalculation(profile_id, latest_ver).await?;
    Ok(Json(preview))
}

pub async fn recalculate_weights(
    Params(profile_id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    user.require_permission("scoring.run").await?;

    let form: RecalculateProfileWeightsInput = request.validate().await?;
    let period_ids: Vec<i64> = match serde_json::from_str(&form.period_ids_json) {
        Ok(ids) => ids,
        Err(_) => invalid!(period_ids => "Daftar periode yang dipilih tidak valid."),
    };
    if period_ids.is_empty() {
        invalid!(period_ids => "Pilih minimal satu periode terbuka/dibuka kembali untuk direkalkulasi.");
    }

    let report = recalculate_profile_weights(
        profile_id,
        form.expected_version,
        &period_ids,
        &form.confirmation_token,
        Some(user.id),
        form.reason.as_deref().unwrap_or(""),
        Some(&request),
    )
    .await?;

    inertia::flash("weightRecalcResult", &report)?;
    if report.failed_periods == 0 {
        inertia::flash(
            "toast",
            format!(
                "Rekalkulasi bobot {} v{} selesai: {} periode berhasil ({} karyawan diperbarui, snapshot baru ditambahkan).",
                report.profile_code,
                report.weight_version,
                report.succeeded_periods,
                report.total_employees_recalculated
            ),
        )?;
    } else {
        inertia::flash(
            "error",
            format!(
                "Rekalkulasi bobot {} v{} selesai dengan kendala: {} periode berhasil, {} periode gagal. Tinjau detail per periode pada ringkasan hasil.",
                report.profile_code, report.weight_version, report.succeeded_periods, report.failed_periods
            ),
        )?;
    }

    Ok(Redirect::to(format!("/kpi?profile_id={profile_id}")))
}

pub async fn store_indicator(
    Params(profile_id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: CreateIndicatorInput = request.validate().await?;

    let Some(source_module) = AssessmentSource::from_db(&form.source_module) else {
        invalid!(source_module => "Sumber modul tidak valid.");
    };
    let Some(formula_type) = FormulaType::from_db(&form.formula_type) else {
        invalid!(formula_type => "Tipe formula tidak valid.");
    };
    let eff_date = match form.effective_date.as_deref().filter(|s| !s.is_empty()) {
        Some(s) => parse_ymd(s, "effective_date")?,
        None => chrono::Local::now().date_naive(),
    };
    let params_json: Value = match form.parameters_json.as_deref().filter(|s| !s.trim().is_empty()) {
        Some(raw) => match serde_json::from_str(raw) {
            Ok(v) => v,
            Err(_) => invalid!(parameters_json => "Parameter JSON formula tidak valid."),
        },
        None => json!({}),
    };

    let ind_code = form.code.clone();
    kpi::create_indicator(
        CreateIndicatorPayload {
            profile_id,
            source_module,
            code: form.code,
            name: form.name,
            description: form.description,
            data_source: form.data_source,
            weight_pct: form.weight_pct,
            min_score: form.min_score.unwrap_or_else(|| "0.00".to_string()),
            max_score: form.max_score.unwrap_or_else(|| "100.00".to_string()),
            applicable_position_id: form.applicable_position_id,
            effective_date: eff_date,
            is_active: form.is_active,
            formula_type,
            formula_expression: form.formula_expression,
            parameters_json: params_json,
            change_notes: form.change_notes.unwrap_or_default(),
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    if form.auto_recalculate && user.can("scoring.run").await? {
        let mod_sum_e2 = active_module_weight_sum_e2(profile_id, source_module.as_str()).await?;
        if mod_sum_e2 == 10_000 {
            let job_key = start_kpi_dynamic_recalc_async(
                Some(profile_id),
                eff_date,
                Some(user.id),
                format!("Sinkronisasi dinamis otomatis setelah menambah indikator KPI {ind_code}."),
                form.progress_key.unwrap_or_default(),
            )
            .await?;
            inertia::flash("kpiRecalcJobKey", job_key)?;
            inertia::flash(
                "toast",
                "Indikator KPI baru disimpan. Skor periode terbuka & histori sedang diselaraskan otomatis.",
            )?;
        } else {
            inertia::flash(
                "toast",
                format!(
                    "Indikator KPI baru disimpan. Rekalkulasi otomatis ditunda karena total bobot indikator aktif modul {} saat ini {}% (harus tepat 100.00%).",
                    source_module.short_label(),
                    format_e2(mod_sum_e2)
                ),
            )?;
        }
    } else {
        inertia::flash("toast", "Indikator KPI & formula v1 berhasil ditambahkan.")?;
    }
    Ok(Redirect::back())
}

pub async fn update_indicator(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: UpdateIndicatorInput = request.validate().await?;

    let ind_meta = db::query!(
        "SELECT assessment_profile_id, source_module FROM assessment_indicators WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?;
    let profile_id: Option<i64> = match &ind_meta {
        Some(r) => Some(r.try_get("assessment_profile_id")?),
        None => None,
    };
    let source_module_str: Option<String> = match &ind_meta {
        Some(r) => Some(r.try_get("source_module")?),
        None => None,
    };

    let reason_copy = form.reason.clone();
    kpi::update_indicator_metadata(
        id,
        UpdateIndicatorPayload {
            name: form.name,
            description: form.description,
            data_source: form.data_source,
            weight_pct: form.weight_pct,
            min_score: form.min_score.unwrap_or_else(|| "0.00".to_string()),
            max_score: form.max_score.unwrap_or_else(|| "100.00".to_string()),
            applicable_position_id: form.applicable_position_id,
            is_active: form.is_active,
        },
        &form.reason,
        Some(user.id),
        Some(&request),
    )
    .await?;

    if form.auto_recalculate
        && user.can("scoring.run").await?
        && let (Some(pid), Some(src_str)) = (profile_id, source_module_str.as_deref())
    {
        let mod_sum_e2 = active_module_weight_sum_e2(pid, src_str).await?;
        if mod_sum_e2 == 10_000 {
            let job_key = start_kpi_dynamic_recalc_async(
                Some(pid),
                NaiveDate::from_ymd_opt(2000, 1, 1).unwrap(),
                Some(user.id),
                format!(
                    "Sinkronisasi dinamis otomatis setelah pembaruan indikator KPI: {}",
                    reason_copy.trim()
                ),
                form.progress_key.unwrap_or_default(),
            )
            .await?;
            inertia::flash("kpiRecalcJobKey", job_key)?;
            inertia::flash(
                "toast",
                "Indikator KPI diperbarui. Skor periode terbuka & histori sedang diselaraskan otomatis.",
            )?;
        } else {
            let src_label = AssessmentSource::from_db(src_str)
                .map(|s| s.short_label())
                .unwrap_or(src_str);
            inertia::flash(
                "toast",
                format!(
                    "Indikator KPI diperbarui. Rekalkulasi otomatis ditunda karena total bobot indikator aktif modul {} saat ini {}% (harus tepat 100.00%).",
                    src_label,
                    format_e2(mod_sum_e2)
                ),
            )?;
        }
    } else {
        inertia::flash("toast", "Metadata indikator KPI berhasil diperbarui.")?;
    }
    Ok(Redirect::back())
}

pub async fn publish_formula(
    Params(indicator_id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: PublishFormulaInput = request.validate().await?;

    let Some(formula_type) = FormulaType::from_db(&form.formula_type) else {
        invalid!(formula_type => "Tipe formula tidak valid.");
    };
    let eff_date = parse_ymd(&form.effective_date, "effective_date")?;
    let params_json: Value = match form.parameters_json.as_deref().filter(|s| !s.trim().is_empty()) {
        Some(raw) => match serde_json::from_str(raw) {
            Ok(v) => v,
            Err(_) => invalid!(parameters_json => "Parameter JSON formula tidak valid."),
        },
        None => json!({}),
    };

    let profile_id: Option<i64> =
        db::query!("SELECT assessment_profile_id FROM assessment_indicators WHERE id = {indicator_id} LIMIT 1")
            .scalar()
            .await?;

    let notes_copy = form.change_notes.clone();
    let next_ver = kpi::publish_formula_version(
        indicator_id,
        PublishFormulaPayload {
            formula_type,
            formula_expression: form.formula_expression,
            parameters_json: params_json,
            effective_date: eff_date,
            change_notes: form.change_notes,
        },
        Some(user.id),
        Some(&request),
    )
    .await?;

    if form.auto_recalculate
        && user.can("scoring.run").await?
        && let Some(pid) = profile_id
    {
        let job_key = start_kpi_dynamic_recalc_async(
            Some(pid),
            eff_date,
            Some(user.id),
            format!(
                "Sinkronisasi dinamis otomatis setelah pembaruan aturan/formula KPI v{next_ver}: {}",
                notes_copy.trim()
            ),
            form.progress_key.unwrap_or_default(),
        )
        .await?;
        inertia::flash("kpiRecalcJobKey", job_key)?;
        inertia::flash(
            "toast",
            format!("Formula versi {next_ver} disimpan. Skor periode terbuka & histori sedang diselaraskan otomatis."),
        )?;
    } else {
        inertia::flash(
            "toast",
            format!("Formula versi {next_ver} dipublikasikan (versi lama tetap utuh untuk histori)."),
        )?;
    }
    Ok(Redirect::back())
}

pub async fn sync_simplified(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: SyncSimplifiedInput = request.validate().await.unwrap_or(SyncSimplifiedInput {
        auto_recalculate: false,
        progress_key: None,
    });
    let smv_enabled = governance::is_smv_enabled().await?;

    // Use earliest open period's start_date so synced KPI rules immediately cover all open periods
    let earliest_open_start: Option<String> = db::query!(
        "SELECT COALESCE(TO_CHAR(MIN(start_date), 'YYYY-MM-DD'), '') FROM assessment_periods WHERE status IN ('open', 'reopened')"
    )
    .scalar()
    .await?;
    let eff_date = earliest_open_start
        .as_deref()
        .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok())
        .unwrap_or_else(|| chrono::Local::now().date_naive());

    let summary = kpi::sync_simplified_profiles(smv_enabled, eff_date, Some(user.id), Some(&request)).await?;

    let toast = format!(
        "Sinkronisasi profil KPI ({}) selesai: {} profil diperbarui, {} dilewati.",
        if smv_enabled { "Mode SMV" } else { "Mode Line Non-SMV" },
        summary.profiles_updated,
        summary.profiles_skipped
    );
    inertia::flash("toast", toast)?;
    inertia::flash("syncSummary", &summary)?;

    if form.auto_recalculate && user.can("scoring.run").await? {
        let job_key = start_kpi_dynamic_recalc_async(
            None,
            eff_date,
            Some(user.id),
            "Sinkronisasi dinamis otomatis seluruh periode terbuka setelah sinkronisasi profil KPI.".to_string(),
            form.progress_key.unwrap_or_default(),
        )
        .await?;
        inertia::flash("kpiRecalcJobKey", job_key)?;
    }

    Ok(Redirect::back())
}

async fn active_module_weight_sum_e2(profile_id: i64, source_module: &str) -> laravel::Result<i128> {
    let sum_text: String = db::query!(
        "SELECT COALESCE(CAST(SUM(weight_pct) AS text), '0.00')
         FROM assessment_indicators
         WHERE assessment_profile_id = {profile_id}
           AND source_module = {source_module}
           AND is_active = true"
    )
    .scalar()
    .await?
    .unwrap_or_else(|| "0.00".to_string());
    Ok(parse_e2(&sum_text))
}

fn parse_ymd(raw: &str, field: &str) -> laravel::Result<NaiveDate> {
    match NaiveDate::parse_from_str(raw.trim(), "%Y-%m-%d") {
        Ok(d) => Ok(d),
        Err(_) => {
            if field == "effective_date" {
                invalid!(effective_date => "Format tanggal efektif harus YYYY-MM-DD.");
            } else {
                invalid!(date => "Format tanggal harus YYYY-MM-DD.");
            }
        }
    }
}
