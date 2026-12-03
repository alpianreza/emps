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
    #[validate(required)]
    formula_expression: String,
    parameters_json: Option<String>,
    change_notes: Option<String>,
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
}

#[laravel::input]
#[validate(authenticated)]
pub struct PublishFormulaInput {
    #[validate(required)]
    formula_type: String,
    #[validate(required)]
    formula_expression: String,
    parameters_json: Option<String>,
    #[validate(required)]
    effective_date: String,
    #[validate(required, min_length(5), max_length(500))]
    change_notes: String,
}

#[derive(Serialize)]
struct ProfileSummary {
    id: i64,
    code: String,
    name: String,
    department_id: Option<i64>,
    department_name: Option<String>,
    section_id: Option<i64>,
    position_id: Option<i64>,
    job_family: String,
    description: Option<String>,
    effective_date: String,
    version: i32,
    is_active: bool,
}

#[derive(Serialize)]
struct WeightRow {
    source_module: String,
    source_label: String,
    weight_pct: String,
    is_required: bool,
    version: i32,
    effective_date: String,
    change_notes: Option<String>,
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
}

#[derive(Serialize)]
struct SimpleOrgOption {
    id: i64,
    code: String,
    name: String,
    department_id: Option<i64>,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<KpiIndexQuery>,
) -> laravel::Result<Page> {
    user.require_permission("kpi.view").await?;
    let can_manage = user.can("kpi.manage").await?;
    let smv_enabled = governance::is_smv_enabled().await?;

    let search = query.search.unwrap_or_default().trim().to_string();
    let search_like = if search.is_empty() {
        None
    } else {
        Some(format!("%{search}%"))
    };
    let source_filter = query.source.filter(|s| AssessmentSource::from_db(s).is_some());
    let show_archived = query.show_archived;

    let prof_rows = db::query!(
        "SELECT p.id, p.code, p.name, p.department_id, d.name AS dept_name,
                p.section_id, p.position_id, p.job_family, p.description,
                TO_CHAR(p.effective_date, 'YYYY-MM-DD') AS eff_date,
                p.version, p.is_active
         FROM assessment_profiles p
         LEFT JOIN departments d ON d.id = p.department_id
         WHERE CAST({search_like} AS text) IS NULL OR p.code ILIKE {search_like} OR p.name ILIKE {search_like} OR p.job_family ILIKE {search_like}
         ORDER BY CASE WHEN p.code = 'KPI-SEWING' THEN 0 ELSE 1 END, p.code ASC"
    )
    .select()
    .await?;

    let mut profiles = Vec::with_capacity(prof_rows.len());
    for row in prof_rows {
        profiles.push(ProfileSummary {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            name: row.try_get("name")?,
            department_id: row.try_get("department_id")?,
            department_name: row.try_get("dept_name")?,
            section_id: row.try_get("section_id")?,
            position_id: row.try_get("position_id")?,
            job_family: row.try_get("job_family")?,
            description: row.try_get("description")?,
            effective_date: row.try_get("eff_date")?,
            version: row.try_get("version")?,
            is_active: row.try_get("is_active")?,
        });
    }

    let selected_id = query
        .profile_id
        .filter(|id| profiles.iter().any(|p| p.id == *id))
        .or_else(|| profiles.first().map(|p| p.id));

    let mut active_weights: Vec<WeightRow> = Vec::new();
    let mut weight_history: Vec<WeightRow> = Vec::new();
    let mut indicators: Vec<IndicatorRow> = Vec::new();
    let mut module_weight_sums: HashMap<String, i128> = HashMap::new();

    if let Some(pid) = selected_id {
        let w_rows = db::query!(
            "SELECT source_module, CAST(weight_pct AS text) AS w_text, is_required,
                    version, TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_date, is_active, change_notes
             FROM assessment_weights
             WHERE assessment_profile_id = {pid}
             ORDER BY is_active DESC, version DESC, source_module ASC"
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
                version: row.try_get("version")?,
                effective_date: row.try_get("eff_date")?,
                change_notes: row.try_get("change_notes")?,
            };
            if is_active {
                active_weights.push(w_item);
            } else {
                weight_history.push(w_item);
            }
        }

        let ind_rows = db::query!(
            "SELECT i.id, i.source_module, i.code, i.name, i.description, i.data_source,
                    CAST(i.weight_pct AS text) AS w_text,
                    CAST(i.min_score AS text) AS min_s,
                    CAST(i.max_score AS text) AS max_s,
                    i.applicable_position_id, pos.name AS pos_name,
                    TO_CHAR(i.effective_date, 'YYYY-MM-DD') AS eff_date,
                    i.version, i.is_active,
                    f.formula_type, f.formula_expression, f.parameters_json,
                    TO_CHAR(f.effective_date, 'YYYY-MM-DD') AS f_eff_date
             FROM assessment_indicators i
             LEFT JOIN positions pos ON pos.id = i.applicable_position_id
             LEFT JOIN assessment_formulas f ON f.assessment_indicator_id = i.id AND f.is_current = true
             WHERE i.assessment_profile_id = {pid}
               AND ({show_archived} OR i.is_active = true)
               AND (CAST({source_filter} AS text) IS NULL OR i.source_module = CAST({source_filter} AS text))
             ORDER BY i.is_active DESC, i.source_module ASC, i.code ASC"
        )
        .select()
        .await?;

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

            indicators.push(IndicatorRow {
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
                formula_type: ftype,
                formula_type_label: ftype_label,
                formula_expression: row.try_get("formula_expression")?,
                parameters_json: pjson_str,
                formula_effective_date: row.try_get("f_eff_date")?,
            });
        }
    }

    let module_sums_fmt: HashMap<String, String> =
        module_weight_sums.into_iter().map(|(k, v)| (k, format_e2(v))).collect();

    let mut formula_history: Vec<FormulaVersionRow> = Vec::new();
    if let Some(hid) = query.history_indicator_id {
        let fh_rows = db::query!(
            "SELECT id, version, formula_type, formula_expression, parameters_json,
                    TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_date, is_current, change_notes
             FROM assessment_formulas
             WHERE assessment_indicator_id = {hid}
             ORDER BY version DESC"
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
            });
        }
    }

    let dept_rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY name ASC")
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

    Ok(inertia::render(
        "Kpi/Index",
        props! {
            canManage => can_manage,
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
            indicators => indicators,
            moduleWeightSums => module_sums_fmt,
            formulaHistory => formula_history,
            departments => departments,
            positions => positions,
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

    inertia::flash(
        "toast",
        format!("Bobot sumber versi {next_ver} berhasil dipublikasikan (histori lama tetap utuh)."),
    )?;
    Ok(Redirect::back())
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

    inertia::flash("toast", "Indikator KPI & formula v1 berhasil ditambahkan.")?;
    Ok(Redirect::back())
}

pub async fn update_indicator(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let form: UpdateIndicatorInput = request.validate().await?;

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

    inertia::flash("toast", "Metadata indikator KPI berhasil diperbarui.")?;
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

    inertia::flash(
        "toast",
        format!("Formula versi {next_ver} dipublikasikan (versi lama tetap utuh untuk histori)."),
    )?;
    Ok(Redirect::back())
}

pub async fn sync_simplified(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("kpi.manage").await?;
    let smv_enabled = governance::is_smv_enabled().await?;
    let today = chrono::Local::now().date_naive();

    let summary = kpi::sync_simplified_profiles(smv_enabled, today, Some(user.id), Some(&request)).await?;

    let toast = format!(
        "Sinkronisasi profil KPI ({}) selesai: {} profil diperbarui, {} dilewati.",
        if smv_enabled { "Mode SMV" } else { "Mode Line Non-SMV" },
        summary.profiles_updated,
        summary.profiles_skipped
    );
    inertia::flash("toast", toast)?;
    inertia::flash("syncSummary", &summary)?;

    Ok(Redirect::back())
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
