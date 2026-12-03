use laravel::auth::Authenticated;
use laravel::db;
use laravel::http::UploadedFile;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::storage::FileResponse;
use serde::Serialize;

use crate::governance;
use crate::http::handlers::op_common::{
    OpFilterQuery, evaluate_employee_board, fetch_org_options, parse_ymd, resolve_month, serve_op_evidence,
};
use crate::models::User;
use crate::operations::ie::{
    self, PublishSmvStandardPayload, RecordEfficiencyPayload, RecordSkillAssessmentPayload, SkillCategoryPayload,
};

#[laravel::input]
#[validate(authenticated)]
pub struct StoreSkillAssessmentInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required, min_value(1))]
    skill_category_id: i64,
    #[validate(required)]
    assessment_date: String,
    #[validate(required, min_value(0), max_value(4))]
    new_level: i16,
    evidence_notes: Option<String>,
    verification_notes: Option<String>,
    notes: Option<String>,
    #[serde(default)]
    auto_verify: bool,
    #[validate(extensions("pdf", "jpg", "jpeg", "png"), max_kilobytes(5120))]
    evidence_file: Option<UploadedFile>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct VerifyAssessmentInput {
    #[validate(required)]
    decision: String,
    #[validate(required, min_length(5), max_length(500))]
    notes: String,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreEfficiencyInput {
    #[validate(required, min_value(1))]
    employee_id: i64,
    #[validate(required)]
    period_date: String,
    #[validate(required)]
    earned_minutes: String,
    #[validate(required)]
    available_minutes: String,
    source_reference: Option<String>,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SyncEfficiencyInput {
    month: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreSmvStandardInput {
    #[validate(required, min_value(1))]
    operation_id: i64,
    #[validate(required, max_length(60))]
    style_code: String,
    #[validate(required)]
    smv_minutes: String,
    #[validate(required)]
    effective_date: String,
    #[serde(default)]
    sync_to_operation: bool,
    notes: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct StoreSkillCategoryInput {
    id: Option<i64>,
    department_id: Option<i64>,
    section_id: Option<i64>,
    #[validate(required, max_length(40))]
    code: String,
    #[validate(required, max_length(150))]
    name: String,
    #[validate(required)]
    skill_type: String,
    description: Option<String>,
    #[serde(default = "default_true")]
    is_active: bool,
    notes: Option<String>,
}

fn default_true() -> bool {
    true
}

#[derive(Serialize)]
struct SkillCategoryOption {
    id: i64,
    code: String,
    name: String,
    skill_type: String,
}

#[derive(Serialize)]
struct OperationOption {
    id: i64,
    operation_code: String,
    operation_name: String,
    standard_smv: String,
}

#[derive(Serialize)]
struct SkillMatrixRow {
    id: i64,
    employee_code: String,
    employee_name: String,
    category_code: String,
    category_name: String,
    skill_type: String,
    current_level: i16,
    current_score: String,
    last_assessed_at: String,
}

#[derive(Serialize)]
struct SkillAssessmentRow {
    id: i64,
    assessment_date: String,
    employee_code: String,
    employee_name: String,
    category_code: String,
    category_name: String,
    previous_level: i16,
    new_level: i16,
    new_score: String,
    verification_status: String,
    evidence_notes: Option<String>,
    has_evidence: bool,
}

#[derive(Serialize)]
struct EfficiencyRow {
    id: i64,
    period_date: String,
    employee_code: String,
    employee_name: String,
    earned_minutes: String,
    available_minutes: String,
    efficiency_pct: String,
    source_reference: String,
}

#[derive(Serialize)]
struct SmvStandardRow {
    id: i64,
    operation_code: String,
    operation_name: String,
    style_code: String,
    smv_minutes: String,
    effective_date: String,
    version: i32,
    is_current: bool,
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<OpFilterQuery>,
) -> laravel::Result<Page> {
    user.require_permission("ie.view").await?;
    let can_manage = user.can("ie.manage").await?;
    let can_verify = user.can("ie.verify").await?;
    let smv_enabled = governance::is_smv_enabled().await?;

    let (ym, start, end, month_label) = resolve_month(query.month.as_deref());
    let start_str = start.format("%Y-%m-%d").to_string();
    let end_str = end.format("%Y-%m-%d").to_string();
    let active_tab = match (query.tab.as_deref(), smv_enabled) {
        (Some("matrix"), _) => "matrix",
        (Some("assessments"), _) => "assessments",
        (Some("efficiency"), true) => "efficiency",
        (Some("standards"), _) => "standards",
        _ => "scores",
    };
    let search = query.search.unwrap_or_default().trim().to_string();
    let ver_filter = query
        .status
        .filter(|s| matches!(s.as_str(), "pending" | "verified" | "rejected"));

    let (departments, sections, _) = fetch_org_options().await?;

    let board = evaluate_employee_board(
        start,
        end,
        &search,
        query.department_id,
        query.section_id,
        query.page,
        query.detail,
        ie::evaluate,
    )
    .await?;

    let cat_rows =
        db::query!("SELECT id, code, name, skill_type FROM skill_categories WHERE is_active = true ORDER BY name ASC")
            .select()
            .await?;
    let mut skill_categories = Vec::with_capacity(cat_rows.len());
    for r in cat_rows {
        skill_categories.push(SkillCategoryOption {
            id: r.try_get("id")?,
            code: r.try_get("code")?,
            name: r.try_get("name")?,
            skill_type: r.try_get("skill_type")?,
        });
    }

    let op_rows = db::query!(
        "SELECT id, operation_code, operation_name, CAST(standard_smv AS text) AS smv
         FROM production_operations WHERE is_active = true ORDER BY operation_code ASC"
    )
    .select()
    .await?;
    let mut operations = Vec::with_capacity(op_rows.len());
    for r in op_rows {
        operations.push(OperationOption {
            id: r.try_get("id")?,
            operation_code: r.try_get("operation_code")?,
            operation_name: r.try_get("operation_name")?,
            standard_smv: r.try_get("smv")?,
        });
    }

    let mat_rows = db::query!(
        "SELECT es.id, e.employee_code, e.full_name, sc.code AS cat_code, sc.name AS cat_name,
                sc.skill_type, es.current_level, CAST(es.current_score AS text) AS cur_score,
                TO_CHAR(es.last_assessed_at, 'YYYY-MM-DD') AS assessed_at
         FROM employee_skills es
         INNER JOIN employees e ON e.id = es.employee_id
         INNER JOIN skill_categories sc ON sc.id = es.skill_category_id
         ORDER BY e.employee_code ASC, sc.code ASC
         LIMIT 60"
    )
    .select()
    .await?;
    let mut matrix = Vec::with_capacity(mat_rows.len());
    for r in mat_rows {
        matrix.push(SkillMatrixRow {
            id: r.try_get("id")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            category_code: r.try_get("cat_code")?,
            category_name: r.try_get("cat_name")?,
            skill_type: r.try_get("skill_type")?,
            current_level: r.try_get("current_level")?,
            current_score: r.try_get("cur_score")?,
            last_assessed_at: r.try_get("assessed_at")?,
        });
    }

    let vf = ver_filter.clone();
    let asm_rows = db::query!(
        "SELECT sa.id, TO_CHAR(sa.assessment_date, 'YYYY-MM-DD') AS d,
                e.employee_code, e.full_name, sc.code AS cat_code, sc.name AS cat_name,
                sa.previous_level, sa.new_level, CAST(sa.new_score AS text) AS ns,
                sa.verification_status, sa.evidence_notes, (sa.evidence_path IS NOT NULL) AS has_ev
         FROM skill_assessments sa
         INNER JOIN employees e ON e.id = sa.employee_id
         INNER JOIN skill_categories sc ON sc.id = sa.skill_category_id
         WHERE CAST({vf} AS text) IS NULL OR sa.verification_status = CAST({vf} AS text)
         ORDER BY sa.assessment_date DESC, sa.id DESC
         LIMIT 50"
    )
    .select()
    .await?;
    let mut assessments = Vec::with_capacity(asm_rows.len());
    for r in asm_rows {
        assessments.push(SkillAssessmentRow {
            id: r.try_get("id")?,
            assessment_date: r.try_get("d")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            category_code: r.try_get("cat_code")?,
            category_name: r.try_get("cat_name")?,
            previous_level: r.try_get("previous_level")?,
            new_level: r.try_get("new_level")?,
            new_score: r.try_get("ns")?,
            verification_status: r.try_get("verification_status")?,
            evidence_notes: r.try_get("evidence_notes")?,
            has_evidence: r.try_get("has_ev")?,
        });
    }

    let eff_rows = db::query!(
        "SELECT er.id, TO_CHAR(er.period_date, 'YYYY-MM-DD') AS d,
                e.employee_code, e.full_name,
                CAST(er.earned_minutes AS text) AS em,
                CAST(er.available_minutes AS text) AS am,
                CAST(er.efficiency_pct AS text) AS ep,
                er.source_reference
         FROM efficiency_records er
         INNER JOIN employees e ON e.id = er.employee_id
         WHERE er.period_date >= CAST({start_str} AS date)
           AND er.period_date <= CAST({end_str} AS date)
         ORDER BY er.period_date DESC, er.id DESC
         LIMIT 50"
    )
    .select()
    .await?;
    let mut efficiencies = Vec::with_capacity(eff_rows.len());
    for r in eff_rows {
        efficiencies.push(EfficiencyRow {
            id: r.try_get("id")?,
            period_date: r.try_get("d")?,
            employee_code: r.try_get("employee_code")?,
            employee_name: r.try_get("full_name")?,
            earned_minutes: r.try_get("em")?,
            available_minutes: r.try_get("am")?,
            efficiency_pct: r.try_get("ep")?,
            source_reference: r.try_get("source_reference")?,
        });
    }

    let smv_rows = db::query!(
        "SELECT s.id, o.operation_code, o.operation_name, s.style_code,
                CAST(s.smv_minutes AS text) AS smv_m,
                TO_CHAR(s.effective_date, 'YYYY-MM-DD') AS eff_d,
                s.version, s.is_current
         FROM smv_standards s
         INNER JOIN production_operations o ON o.id = s.operation_id
         ORDER BY s.is_current DESC, s.effective_date DESC, s.id DESC
         LIMIT 40"
    )
    .select()
    .await?;
    let mut smv_standards = Vec::with_capacity(smv_rows.len());
    for r in smv_rows {
        smv_standards.push(SmvStandardRow {
            id: r.try_get("id")?,
            operation_code: r.try_get("operation_code")?,
            operation_name: r.try_get("operation_name")?,
            style_code: r.try_get("style_code")?,
            smv_minutes: r.try_get("smv_m")?,
            effective_date: r.try_get("eff_d")?,
            version: r.try_get("version")?,
            is_current: r.try_get("is_current")?,
        });
    }

    Ok(inertia::render(
        "Operations/Ie",
        props! {
            canManage => can_manage,
            canVerify => can_verify,
            smvEnabled => smv_enabled,
            month => ym,
            monthLabel => month_label,
            activeTab => active_tab,
            filters => props! {
                search => search,
                departmentId => query.department_id,
                sectionId => query.section_id,
                status => ver_filter,
            },
            board => board,
            matrix => matrix,
            assessments => assessments,
            efficiencies => efficiencies,
            smvStandards => smv_standards,
            skillCategories => skill_categories,
            operations => operations,
            departments => departments,
            sections => sections,
        },
    ))
}

pub async fn store_assessment(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("ie.manage").await?;
    let form: StoreSkillAssessmentInput = request.validate().await?;
    let asm_date = parse_ymd(&form.assessment_date, "assessment_date")?;
    let can_verify = user.can("ie.verify").await?;

    let evidence = match form.evidence_file {
        Some(file) => {
            let bytes = file.bytes().await?;
            let orig = file.client_name().to_string();
            Some((bytes, orig))
        }
        None => None,
    };

    ie::record_skill_assessment(
        RecordSkillAssessmentPayload {
            employee_id: form.employee_id,
            skill_category_id: form.skill_category_id,
            assessment_date: asm_date,
            new_level: form.new_level,
            evidence_notes: form.evidence_notes,
            verification_notes: form.verification_notes,
            notes: form.notes,
            auto_verify: form.auto_verify && can_verify,
            evidence,
        },
        user.id,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Asesmen kompetensi skill berhasil dicatat secara immutable.")?;
    Ok(Redirect::back())
}

pub async fn verify_assessment(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("ie.verify").await?;
    let form: VerifyAssessmentInput = request.validate().await?;
    ie::verify_skill_assessment(id, &form.decision, &form.notes, user.id, Some(&request)).await?;
    inertia::flash("toast", "Keputusan verifikasi asesmen skill disimpan.")?;
    Ok(Redirect::back())
}

pub async fn store_efficiency(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("ie.manage").await?;
    let form: StoreEfficiencyInput = request.validate().await?;
    let p_date = parse_ymd(&form.period_date, "period_date")?;
    ie::record_efficiency(
        RecordEfficiencyPayload {
            employee_id: form.employee_id,
            period_date: p_date,
            earned_minutes: form.earned_minutes,
            available_minutes: form.available_minutes,
            source_reference: form.source_reference,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Catatan efisiensi SMV berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn sync_production_efficiency(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("ie.manage").await?;
    let form: SyncEfficiencyInput = request.validate().await?;
    let (_ym, start, end, label) = resolve_month(form.month.as_deref());
    let cnt = ie::sync_efficiency_from_production(start, end, user.id, Some(&request)).await?;
    inertia::flash(
        "toast",
        format!("Sinkronisasi efisiensi SMV dari Produksi ({label}) selesai: {cnt} karyawan diperbarui."),
    )?;
    Ok(Redirect::back())
}

pub async fn store_smv_standard(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("ie.manage").await?;
    let form: StoreSmvStandardInput = request.validate().await?;
    let eff = parse_ymd(&form.effective_date, "effective_date")?;
    let (_id, ver) = ie::publish_smv_standard(
        PublishSmvStandardPayload {
            operation_id: form.operation_id,
            style_code: form.style_code,
            smv_minutes: form.smv_minutes,
            effective_date: eff,
            sync_to_operation: form.sync_to_operation,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", format!("Standar SMV versi {ver} berhasil dipublikasikan."))?;
    Ok(Redirect::back())
}

pub async fn store_skill_category(
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("ie.manage").await?;
    let form: StoreSkillCategoryInput = request.validate().await?;
    ie::save_skill_category(
        SkillCategoryPayload {
            id: form.id,
            department_id: form.department_id,
            section_id: form.section_id,
            code: form.code,
            name: form.name,
            skill_type: form.skill_type,
            description: form.description,
            is_active: form.is_active,
            notes: form.notes,
        },
        user.id,
        Some(&request),
    )
    .await?;
    inertia::flash("toast", "Master kategori skill IE berhasil disimpan.")?;
    Ok(Redirect::back())
}

pub async fn download_assessment_evidence(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
) -> laravel::Result<FileResponse> {
    let row = db::query!(
        "SELECT employee_id, evidence_path, evidence_original_name
         FROM skill_assessments WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    serve_op_evidence(
        &user,
        "ie.view",
        row.try_get("employee_id")?,
        row.try_get("evidence_path")?,
        row.try_get("evidence_original_name")?,
    )
    .await
}
