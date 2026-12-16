use std::collections::{BTreeMap, HashMap};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use rust_xlsxwriter::{Color, Format, FormatAlign, FormatBorder, Workbook};
use serde_json::{Value, json};

use crate::audit;
use crate::governance;
use crate::hrd::scoring::{self as hrd_scoring, format_e2, parse_e2, parse_e4, round2_from_e4, round2_from_e6};
use crate::operations::{five_s, hse, ie, production, qc};
use crate::scoring::engine::verify_snapshot_row;
use crate::scoring::pdf::{PaperOrientation, PdfBuilder};
use crate::scoring::permanent::{RankFilters, rank_peers};
use crate::scoring::{
    ManagementDecision, ScoreCategory, SystemRecommendation, format_opt_e2, historical, tenure_description,
};

#[derive(Clone, Debug)]
pub struct ReportMetadata {
    pub company_name: String,
    pub report_title: String,
    pub report_code: String,
    pub period_label: String,
    pub data_sources: String,
    pub snapshot_reference: String,
    pub formula_versions: String,
    pub generated_at: String,
    pub generated_by: String,
}

#[derive(Clone, Debug)]
pub struct PeriodHeader {
    pub id: i64,
    pub code: String,
    pub name: String,
    pub start_date: NaiveDate,
    pub end_date: NaiveDate,
}

pub async fn resolve_period_header(period_id: Option<i64>) -> laravel::Result<Option<PeriodHeader>> {
    let row = if let Some(pid) = period_id {
        db::query!(
            "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                    TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str
             FROM assessment_periods WHERE id = {pid} LIMIT 1"
        )
        .select_one()
        .await?
    } else {
        db::query!(
            "SELECT id, code, name, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_str,
                    TO_CHAR(end_date, 'YYYY-MM-DD') AS e_str
             FROM assessment_periods ORDER BY end_date DESC, id DESC LIMIT 1"
        )
        .select_one()
        .await?
    };

    let Some(r) = row else {
        return Ok(None);
    };
    let s_str: String = r.try_get("s_str")?;
    let e_str: String = r.try_get("e_str")?;
    Ok(Some(PeriodHeader {
        id: r.try_get("id")?,
        code: r.try_get("code")?,
        name: r.try_get("name")?,
        start_date: NaiveDate::parse_from_str(&s_str, "%Y-%m-%d").unwrap_or_default(),
        end_date: NaiveDate::parse_from_str(&e_str, "%Y-%m-%d").unwrap_or_default(),
    }))
}

async fn build_metadata(
    report_code: &str,
    report_title: &str,
    data_sources: &str,
    period: Option<&PeriodHeader>,
    custom_snapshot_ref: Option<&str>,
    custom_formula_summary: Option<&str>,
    generated_by: &str,
) -> laravel::Result<ReportMetadata> {
    let settings = governance::load_settings().await?;
    let period_label = match period {
        Some(p) => format!(
            "{} — {} ({} s/d {})",
            p.code,
            p.name,
            p.start_date.format("%d %b %Y"),
            p.end_date.format("%d %b %Y")
        ),
        None => "Seluruh Periode Tercatat".to_string(),
    };

    let snapshot_reference = match custom_snapshot_ref {
        Some(s) => s.to_string(),
        None => match period {
            None => "Snapshot multi-periode (SHA-256 terverifikasi per hasil COMPLETE)".to_string(),
            Some(p) => {
                let pid = p.id;
                let cnt: i64 =
                    db::query!("SELECT COUNT(*) FROM assessment_snapshots WHERE assessment_period_id = {pid}")
                        .scalar()
                        .await?
                        .unwrap_or(0);
                let latest_hash: Option<String> = db::query!(
                    "SELECT snapshot_hash FROM assessment_snapshots
                     WHERE assessment_period_id = {pid}
                     ORDER BY version_number DESC, id DESC LIMIT 1"
                )
                .scalar()
                .await?;
                match latest_hash {
                    Some(h) if cnt > 0 => {
                        let short: String = h.chars().take(16).collect();
                        format!("{cnt} snapshot immutable SHA-256 (terbaru: {short}...)")
                    }
                    _ => format!("Belum ada snapshot SHA-256 pada periode {}", p.code),
                }
            }
        },
    };

    let formula_versions = match custom_formula_summary {
        Some(f) => f.to_string(),
        None => {
            let active_cnt: i64 = db::query!("SELECT COUNT(*) FROM assessment_formulas WHERE is_current = true")
                .scalar()
                .await?
                .unwrap_or(0);
            let max_ver: i32 =
                db::query!("SELECT COALESCE(MAX(version), 1) FROM assessment_formulas WHERE is_current = true")
                    .scalar()
                    .await?
                    .unwrap_or(1);
            let mv = max_ver;
            format!("{active_cnt} rumus aktif (versi terkini hingga v{mv}, exact decimal)")
        }
    };

    Ok(ReportMetadata {
        company_name: settings.company_name,
        report_title: report_title.to_string(),
        report_code: report_code.to_string(),
        period_label,
        data_sources: data_sources.to_string(),
        snapshot_reference,
        formula_versions,
        generated_at: format!("{} WIB", chrono::Local::now().format("%d %b %Y, %H:%M:%S")),
        generated_by: generated_by.to_string(),
    })
}

/// Neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, tab, CR) on exported text cells
/// while leaving pure numeric values (e.g. `-12.34`) intact.
fn sanitize_xlsx_cell(raw: &str) -> std::borrow::Cow<'_, str> {
    let Some(first) = raw.chars().next() else {
        return std::borrow::Cow::Borrowed(raw);
    };
    let risky = matches!(first, '=' | '+' | '@' | '\t' | '\r')
        || (first == '-' && raw.trim().parse::<f64>().is_err());
    if risky {
        std::borrow::Cow::Owned(format!("'{raw}"))
    } else {
        std::borrow::Cow::Borrowed(raw)
    }
}

pub fn build_styled_excel(
    sheet_title: &str,
    meta: &ReportMetadata,
    headings: &[&str],
    rows: &[Vec<String>],
) -> laravel::Result<Vec<u8>> {
    let mut wb = Workbook::new();
    let sheet = wb.add_worksheet();

    let clean_title: String = sheet_title
        .chars()
        .map(|c| match c {
            '\\' | '/' | '?' | '*' | '[' | ']' | ':' => '-',
            _ => c,
        })
        .take(31)
        .collect();
    sheet
        .set_name(if clean_title.is_empty() {
            "Laporan"
        } else {
            &clean_title
        })
        .map_err(|e| laravel::Error::msg(e.to_string()))?;

    let last_col = (headings.len().max(4) - 1) as u16;
    let fmt_title = Format::new()
        .set_bold()
        .set_font_size(13)
        .set_font_color(Color::RGB(0x0F172A));
    let fmt_sub = Format::new()
        .set_bold()
        .set_font_size(11)
        .set_font_color(Color::RGB(0x1E3A8A));
    let fmt_meta_lbl = Format::new()
        .set_bold()
        .set_font_size(9)
        .set_font_color(Color::RGB(0x334155))
        .set_background_color(Color::RGB(0xF8FAFC))
        .set_border(FormatBorder::Thin)
        .set_border_color(Color::RGB(0xCBD5E1));
    let fmt_meta_val = Format::new()
        .set_font_size(9)
        .set_font_color(Color::RGB(0x334155))
        .set_background_color(Color::RGB(0xF8FAFC))
        .set_border(FormatBorder::Thin)
        .set_border_color(Color::RGB(0xCBD5E1));
    let fmt_head = Format::new()
        .set_bold()
        .set_font_size(10)
        .set_font_color(Color::White)
        .set_background_color(Color::RGB(0x0F172A))
        .set_align(FormatAlign::VerticalCenter)
        .set_border(FormatBorder::Thin)
        .set_border_color(Color::RGB(0xE2E8F0));
    let fmt_cell = Format::new()
        .set_font_size(9)
        .set_border(FormatBorder::Thin)
        .set_border_color(Color::RGB(0xE2E8F0));

    sheet
        .merge_range(
            0,
            0,
            0,
            last_col,
            &format!("{} — EPMS (Employee Performance Management System)", meta.company_name),
            &fmt_title,
        )
        .map_err(|e| laravel::Error::msg(e.to_string()))?;
    sheet
        .merge_range(
            1,
            0,
            1,
            last_col,
            &format!("{} [{}]", meta.report_title, meta.report_code),
            &fmt_sub,
        )
        .map_err(|e| laravel::Error::msg(e.to_string()))?;

    let meta_grid: [(&str, &str, &str, &str); 3] = [
        (
            "Periode Kalkulasi",
            &meta.period_label,
            "Dicetak Pada",
            &meta.generated_at,
        ),
        ("Sumber Data", &meta.data_sources, "Dicetak Oleh", &meta.generated_by),
        (
            "Referensi Snapshot SHA-256",
            &meta.snapshot_reference,
            "Versi Rumus",
            &meta.formula_versions,
        ),
    ];
    for (idx, (l1, v1, l2, v2)) in meta_grid.iter().enumerate() {
        let r = (idx + 2) as u32;
        sheet
            .write_string_with_format(r, 0, *l1, &fmt_meta_lbl)
            .map_err(|e| laravel::Error::msg(e.to_string()))?;
        sheet
            .write_string_with_format(r, 1, *v1, &fmt_meta_val)
            .map_err(|e| laravel::Error::msg(e.to_string()))?;
        sheet
            .write_string_with_format(r, 2, *l2, &fmt_meta_lbl)
            .map_err(|e| laravel::Error::msg(e.to_string()))?;
        sheet
            .write_string_with_format(r, 3, *v2, &fmt_meta_val)
            .map_err(|e| laravel::Error::msg(e.to_string()))?;
        for c in 4..=last_col {
            sheet
                .write_string_with_format(r, c, "", &fmt_meta_val)
                .map_err(|e| laravel::Error::msg(e.to_string()))?;
        }
    }

    sheet
        .write_string_with_format(5, 0, "Prinsip Tata Kelola", &fmt_meta_lbl)
        .map_err(|e| laravel::Error::msg(e.to_string()))?;
    sheet
        .merge_range(
            5,
            1,
            5,
            last_col,
            "THE SYSTEM MEASURES. DATA PROVES. MANAGEMENT DECIDES. (Data belum lengkap berstatus PENDING ASSESSMENT, bukan 0)",
            &fmt_meta_val,
        )
        .map_err(|e| laravel::Error::msg(e.to_string()))?;

    let header_row = 7u32;
    sheet
        .set_row_height(header_row, 24.0)
        .map_err(|e| laravel::Error::msg(e.to_string()))?;
    for (c_idx, heading) in headings.iter().enumerate() {
        sheet
            .write_string_with_format(header_row, c_idx as u16, *heading, &fmt_head)
            .map_err(|e| laravel::Error::msg(e.to_string()))?;
    }

    for (r_offset, row) in rows.iter().enumerate() {
        let r_idx = header_row + 1 + (r_offset as u32);
        for c_idx in 0..headings.len() {
            let val = row.get(c_idx).map(String::as_str).unwrap_or("");
            let safe_val = sanitize_xlsx_cell(val);
            sheet
                .write_string_with_format(r_idx, c_idx as u16, safe_val.as_ref(), &fmt_cell)
                .map_err(|e| laravel::Error::msg(e.to_string()))?;
        }
    }

    sheet
        .set_freeze_panes(header_row + 1, 0)
        .map_err(|e| laravel::Error::msg(e.to_string()))?;
    sheet.autofit();

    wb.save_to_buffer().map_err(|e| laravel::Error::msg(e.to_string()))
}

async fn build_styled_excel_async(
    sheet_title: String,
    meta: ReportMetadata,
    headings: Vec<String>,
    rows: Vec<Vec<String>>,
) -> laravel::Result<Vec<u8>> {
    tokio::task::spawn_blocking(move || {
        let heading_refs: Vec<&str> = headings.iter().map(String::as_str).collect();
        build_styled_excel(&sheet_title, &meta, &heading_refs, &rows)
    })
    .await
    .map_err(|e| laravel::Error::msg(format!("Gagal menghasilkan file Excel: {e}")))?
}

fn build_table_pdf(
    meta: &ReportMetadata,
    summary_line: &str,
    headers: &[&str],
    widths: &[f32],
    rows: &[Vec<String>],
) -> Vec<u8> {
    let mut pdf = PdfBuilder::new(PaperOrientation::Landscape);
    pdf.draw_header_box(
        &meta.company_name,
        &meta.report_title,
        &meta.report_code,
        &[
            ("Periode", &meta.period_label),
            ("Sumber Data", &meta.data_sources),
            ("Snapshot SHA-256", &meta.snapshot_reference),
            ("Rumus & Engine", &meta.formula_versions),
            (
                "Dicetak Oleh",
                &format!("{} pada {}", meta.generated_by, meta.generated_at),
            ),
            ("Ringkasan", summary_line),
        ],
    );
    pdf.draw_table(headers, widths, rows);
    pdf.finish(&format!("{} | {}", meta.company_name, meta.report_code))
}

async fn log_export(
    actor_id: Option<i64>,
    report_code: &str,
    format: &str,
    auditable: (&str, Option<i64>),
    period_code: Option<&str>,
    filters: Value,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let (auditable_type, auditable_id) = auditable;
    let new_v = json!({
        "report_code": report_code,
        "format": format,
        "period_code": period_code,
        "filters": filters,
    });
    audit::record(
        actor_id,
        "report.exported",
        auditable_type,
        auditable_id,
        None,
        Some(&new_v),
        Some(&format!("Ekspor laporan {report_code} ({format})")),
        None,
        request,
    )
    .await?;
    Ok(())
}

fn format_missing_sources(raw_json: &str) -> String {
    let Ok(Value::Array(items)) = serde_json::from_str::<Value>(raw_json) else {
        return String::new();
    };
    let mut parts = Vec::new();
    for item in items {
        let label = match &item {
            Value::Object(obj) => obj
                .get("source")
                .or_else(|| obj.get("label"))
                .and_then(Value::as_str)
                .unwrap_or("")
                .to_ascii_uppercase(),
            Value::String(s) => s.to_ascii_uppercase(),
            _ => String::new(),
        };
        if !label.is_empty() {
            parts.push(label);
        }
    }
    parts.join(", ")
}

/// RPT-01-DOSSIER: Individual Employee Performance Dossier (PDF).
pub async fn export_employee_dossier_pdf(
    employee_id: i64,
    period_id: Option<i64>,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let emp = db::query!(
        "SELECT e.id, e.employee_code, e.full_name, e.gender,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS join_str,
                e.employment_type, e.employment_status,
                COALESCE(d.name, '—') AS dept_name,
                COALESCE(s.name, '—') AS sec_name,
                COALESCE(p.name, '—') AS pos_name,
                COALESCE(wl.name, '—') AS loc_name,
                e.department_id
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         LEFT JOIN positions p ON p.id = e.position_id
         LEFT JOIN work_locations wl ON wl.id = e.work_location_id
         WHERE e.id = {employee_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let emp_code: String = emp.try_get("employee_code")?;
    let full_name: String = emp.try_get("full_name")?;
    let join_str: String = emp.try_get("join_str")?;
    let join_date = NaiveDate::parse_from_str(&join_str, "%Y-%m-%d").ok();
    let period = resolve_period_header(period_id).await?;
    let p_start = period
        .as_ref()
        .map(|p| p.start_date)
        .unwrap_or_else(|| NaiveDate::from_ymd_opt(2026, 11, 1).unwrap());
    let p_end = period
        .as_ref()
        .map(|p| p.end_date)
        .unwrap_or_else(|| NaiveDate::from_ymd_opt(2026, 11, 30).unwrap());

    let res_row = if let Some(ref p) = period {
        let pid = p.id;
        db::query!(
            "SELECT r.id, CAST(r.final_score AS text) AS fs, r.completeness_status,
                    CAST(r.hrd_score AS text) AS s_hrd,
                    CAST(r.production_score AS text) AS s_prod,
                    CAST(r.qc_score AS text) AS s_qc,
                    CAST(r.ie_score AS text) AS s_ie,
                    CAST(r.hse_score AS text) AS s_hse,
                    CAST(r.five_s_score AS text) AS s_5s,
                    CAST(r.applied_weights_json AS text) AS w_json,
                    COALESCE(prof.code, '—') AS prof_code
             FROM assessment_results r
             LEFT JOIN assessment_profiles prof ON prof.id = r.assessment_profile_id
             WHERE r.employee_id = {employee_id} AND r.assessment_period_id = {pid}
             LIMIT 1"
        )
        .select_one()
        .await?
    } else {
        None
    };

    let snap_row = if let Some(ref rr) = res_row {
        let rid: i64 = rr.try_get("id")?;
        db::query!(
            "SELECT id, version_number, snapshot_hash
             FROM assessment_snapshots
             WHERE assessment_result_id = {rid}
             ORDER BY version_number DESC, id DESC LIMIT 1"
        )
        .select_one()
        .await?
    } else {
        None
    };

    let (snap_ref, snap_status_label) = match snap_row {
        Some(sr) => {
            let sid: i64 = sr.try_get("id")?;
            let ver: i32 = sr.try_get("version_number")?;
            let h: String = sr.try_get("snapshot_hash")?;
            let ok = verify_snapshot_row(sid).await.unwrap_or(false);
            let short_h: String = h.chars().take(24).collect();
            let status_txt = if ok { "TERVERIFIKASI UTUH" } else { "PERLU AUDIT" };
            (
                format!("Snapshot v{ver} | SHA-256: {short_h}... ({status_txt})"),
                status_txt,
            )
        }
        None => (
            "Belum ada snapshot COMPLETE untuk periode ini".to_string(),
            "BELUM TERSEDIA",
        ),
    };

    let meta = build_metadata(
        "RPT-01-DOSSIER",
        &format!("Dossier Kinerja & Rekomendasi Karyawan — {full_name}"),
        "Master Karyawan, HRD, Produksi, QC, IE Skill Matrix, HSE, Audit 5R, Snapshot Skor, Histori Multi-Tahun, Rekomendasi PKWTT",
        period.as_ref(),
        Some(&snap_ref),
        None,
        generated_by,
    )
    .await?;

    let mut applied_weights: Value = json!({});
    if let Some(ref rr) = res_row {
        applied_weights = rr
            .try_get::<Option<String>>("w_json")?
            .as_deref()
            .and_then(|s| serde_json::from_str(s).ok())
            .unwrap_or_else(|| json!({}));
    }

    // Use persisted assessment_results + snapshot weights whenever available so locked dossiers
    // match their SHA-256 snapshot; fall back to live evaluation only when no result exists yet.
    let src_entries: [(&str, &str, bool, Option<String>); 6] = if let Some(ref rr) = res_row {
        let persisted = |key: &'static str, col: &'static str| -> (bool, Option<String>) {
            let sc = rr
                .try_get::<Option<String>>(col)
                .ok()
                .flatten()
                .and_then(|s| format_opt_e2(Some(&s)));
            let w_complete = applied_weights
                .get(key)
                .and_then(|v| v.get("is_complete"))
                .and_then(Value::as_bool);
            let w_pct = applied_weights
                .get(key)
                .and_then(|v| v.get("weight_pct"))
                .and_then(Value::as_str)
                .map(parse_e2)
                .unwrap_or(0);
            if w_pct == 0 && sc.is_none() {
                (true, Some("N/A (0%)".into()))
            } else {
                (w_complete.unwrap_or(sc.is_some()), sc)
            }
        };
        let (h_ok, h_sc) = persisted("hrd", "s_hrd");
        let (p_ok, p_sc) = persisted("production", "s_prod");
        let (q_ok, q_sc) = persisted("qc", "s_qc");
        let (i_ok, i_sc) = persisted("ie", "s_ie");
        let (s_ok, s_sc) = persisted("hse", "s_hse");
        let (f_ok, f_sc) = persisted("five_s", "s_5s");
        [
            ("hrd", "HRD (Absensi, Disiplin, Pelatihan)", h_ok, h_sc),
            ("production", "Production / SPV", p_ok, p_sc),
            ("qc", "Quality Control (QC)", q_ok, q_sc),
            ("ie", "IE & Skill Matrix", i_ok, i_sc),
            ("hse", "K3 / HSE", s_ok, s_sc),
            ("five_s", "Audit 5R", f_ok, f_sc),
        ]
    } else {
        let (ev_hrd, ev_prod, ev_qc, ev_ie, ev_hse, ev_5s) = tokio::try_join!(
            hrd_scoring::evaluate_employee(employee_id, p_start, p_end),
            production::evaluate(employee_id, p_start, p_end),
            qc::evaluate(employee_id, p_start, p_end),
            ie::evaluate(employee_id, p_start, p_end),
            hse::evaluate(employee_id, p_start, p_end),
            five_s::evaluate(employee_id, p_start, p_end),
        )?;
        [
            (
                "hrd",
                "HRD (Absensi, Disiplin, Pelatihan)",
                ev_hrd.as_ref().is_some_and(|e| e.is_complete),
                ev_hrd.and_then(|e| e.total_score),
            ),
            ("production", "Production / SPV", ev_prod.is_complete, ev_prod.total_score),
            ("qc", "Quality Control (QC)", ev_qc.is_complete, ev_qc.total_score),
            ("ie", "IE & Skill Matrix", ev_ie.is_complete, ev_ie.total_score),
            ("hse", "K3 / HSE", ev_hse.is_complete, ev_hse.total_score),
            ("five_s", "Audit 5R", ev_5s.is_complete, ev_5s.total_score),
        ]
    };

    let hist = historical::get_employee_historical_summary(employee_id).await?;
    let rec_row = if let Some(ref p) = period {
        let pid = p.id;
        db::query!(
            "SELECT score_category, system_recommendation, management_decision, decree_number,
                    COALESCE(CAST(eligibility_checks_json AS text), '[]') AS checks_json
             FROM kartap_recommendations
             WHERE employee_id = {employee_id} AND assessment_period_id = {pid}
             LIMIT 1"
        )
        .select_one()
        .await?
    } else {
        None
    };

    let skills_rows = db::query!(
        "SELECT COALESCE(sc.code, 'SKL') AS code, COALESCE(sc.name, 'Skill') AS name,
                es.current_level, CAST(es.current_score AS text) AS sc_str
         FROM employee_skills es
         LEFT JOIN skill_categories sc ON sc.id = es.skill_category_id
         WHERE es.employee_id = {employee_id}
         ORDER BY es.current_level DESC"
    )
    .select()
    .await?;

    let p_code_opt = period.as_ref().map(|p| p.code.clone());
    let mut pdf = PdfBuilder::new(PaperOrientation::Portrait);
    pdf.draw_header_box(
        &meta.company_name,
        &meta.report_title,
        &meta.report_code,
        &[
            ("Periode", &meta.period_label),
            ("Snapshot Integrity", &format!("{snap_ref} [{snap_status_label}]")),
            (
                "Dicetak Oleh",
                &format!("{} ({})", meta.generated_by, meta.generated_at),
            ),
        ],
    );

    pdf.draw_section_banner("1. PROFIL KARYAWAN & RINGKASAN PERIODE");
    let final_disp = res_row
        .as_ref()
        .and_then(|r| {
            let cs: String = r.try_get("completeness_status").ok()?;
            if cs == "complete" {
                format_opt_e2(r.try_get::<Option<String>>("fs").ok().flatten().as_deref())
            } else {
                None
            }
        })
        .unwrap_or_else(|| "PENDING ASSESSMENT".to_string());

    pdf.draw_kv_rows(&[
        ("NIK Karyawan", emp_code.clone()),
        ("Nama Lengkap", full_name.clone()),
        (
            "Unit / Jabatan",
            format!(
                "{} / {} — {}",
                emp.try_get::<String>("dept_name")?,
                emp.try_get::<String>("sec_name")?,
                emp.try_get::<String>("pos_name")?
            ),
        ),
        ("Masa Kerja (s/d Akhir Periode)", tenure_description(join_date, p_end)),
        (
            "Status Hubungan Kerja",
            format!(
                "{} / {}",
                emp.try_get::<String>("employment_type")?.to_ascii_uppercase(),
                emp.try_get::<String>("employment_status")?.to_ascii_uppercase()
            ),
        ),
        (
            "Profil KPI & Final Score",
            format!(
                "{} | Final Score: {} ({})",
                res_row
                    .as_ref()
                    .and_then(|r| r.try_get::<String>("prof_code").ok())
                    .unwrap_or_else(|| "—".into()),
                final_disp,
                ScoreCategory::from_score((final_disp != "PENDING ASSESSMENT").then_some(final_disp.as_str())).label()
            ),
        ),
    ]);

    pdf.draw_section_banner("2. RINCIAN 6 SUMBER PENILAIAN TERINTEGRASI");

    let src_rows: Vec<Vec<String>> = src_entries
        .iter()
        .map(|(k, label, ok, score_opt)| {
            let w_obj = applied_weights.get(*k);
            let wp = w_obj
                .and_then(|v| v.get("weight_pct"))
                .and_then(Value::as_str)
                .unwrap_or("—");
            let contrib = w_obj
                .and_then(|v| v.get("weighted_contribution"))
                .and_then(Value::as_str)
                .map(|c| format_opt_e2(Some(c)).unwrap_or_else(|| "—".into()))
                .unwrap_or_else(|| "—".into());
            vec![
                (*label).to_string(),
                if *ok { "COMPLETE".into() } else { "PENDING".into() },
                format!("{wp}%"),
                score_opt.clone().unwrap_or_else(|| "PENDING".into()),
                contrib,
            ]
        })
        .collect();
    pdf.draw_table(
        &["Sumber Penilaian", "Status", "Bobot", "Skor", "Kontribusi"],
        &[0.42, 0.16, 0.12, 0.15, 0.15],
        &src_rows,
    );

    pdf.draw_section_banner("3. HISTORI MULTI-TAHUN & REKOMENDASI PKWTT");
    let hist_rows: Vec<Vec<String>> = hist
        .timeline
        .iter()
        .map(|t| {
            vec![
                t.assessment_year.to_string(),
                t.periods_count.to_string(),
                t.average_score.clone(),
                format!("{}%", t.applied_weight_pct),
                t.weighted_contribution.clone(),
            ]
        })
        .collect();
    pdf.draw_table(
        &["Tahun", "Periode", "Rata-rata", "Bobot", "Kontribusi"],
        &[0.16, 0.16, 0.22, 0.22, 0.24],
        &hist_rows,
    );

    if let Some(rr) = rec_row {
        let checks_v: Value = serde_json::from_str(&rr.try_get::<String>("checks_json")?).unwrap_or_else(|_| json!([]));
        let check_rows: Vec<Vec<String>> = checks_v
            .as_array()
            .into_iter()
            .flatten()
            .map(|c| {
                vec![
                    c.get("label").and_then(Value::as_str).unwrap_or("-").to_string(),
                    if c.get("passed").and_then(Value::as_bool) == Some(true) {
                        "LOLOS".into()
                    } else {
                        "TIDAK LOLOS".into()
                    },
                    c.get("detail").and_then(Value::as_str).unwrap_or("-").to_string(),
                ]
            })
            .collect();
        pdf.draw_table(
            &["Kriteria Kelayakan PKWTT", "Status", "Keterangan"],
            &[0.34, 0.16, 0.50],
            &check_rows,
        );
    }

    if !skills_rows.is_empty() {
        pdf.draw_section_banner("4. MATRIKS KOMPETENSI IE (GRADE A–D)");
        let sk_table: Vec<Vec<String>> = skills_rows
            .iter()
            .map(|r| {
                let lvl: i16 = r.try_get("current_level").unwrap_or(0);
                let sc: String = r.try_get("sc_str").unwrap_or_else(|_| "0.00".into());
                vec![
                    r.try_get("name").unwrap_or_default(),
                    crate::operations::ie::skill_grade_label(lvl).to_string(),
                    format_opt_e2(Some(&sc)).unwrap_or(sc),
                ]
            })
            .collect();
        pdf.draw_table(&["Kompetensi", "Grade", "Skor"], &[0.64, 0.16, 0.20], &sk_table);
    }

    if let Some(ref p) = period {
        let rank_res = rank_peers(
            p.id,
            RankFilters {
                department_id: Some(emp.try_get("department_id")?),
                basis: "cumulative".to_string(),
                ..Default::default()
            },
        )
        .await?;
        if let Some(me) = rank_res.ranked.iter().find(|r| r.employee_id == employee_id) {
            pdf.draw_section_banner("5. POSISI PERINGKAT SEJAWAT DEPARTEMEN");
            pdf.draw_kv_rows(&[
                (
                    "Peringkat Departemen",
                    format!(
                        "#{} dari {} karyawan (Persentil {}%)",
                        me.rank.unwrap_or(0),
                        rank_res.peer_count,
                        me.percentile.as_deref().unwrap_or("-")
                    ),
                ),
                (
                    "Selisih vs Rata-rata Unit",
                    me.gap_to_average.clone().unwrap_or_else(|| "-".into()),
                ),
            ]);
        }
    }

    let bytes = pdf.finish(&format!("{} | Dossier {}", meta.company_name, emp_code));
    let filename = format!(
        "YHS-EPMS-Dossier-{emp_code}-{}.pdf",
        p_code_opt.as_deref().unwrap_or("ALL")
    );

    log_export(
        actor_id,
        "RPT-01-DOSSIER",
        "pdf",
        (r"App\Modules\Employee\Models\Employee", Some(employee_id)),
        p_code_opt.as_deref(),
        json!({ "employee_id": employee_id, "period_id": period_id }),
        request,
    )
    .await?;

    Ok((filename, bytes))
}

/// RPT-02-SCORING: Period Scoring Summary (PDF or XLSX).
pub async fn export_period_scoring(
    period_id: i64,
    department_id: Option<i64>,
    format: &str,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let meta = build_metadata(
        "RPT-02-SCORING",
        &format!("Ringkasan Skor Penilaian Periode ({})", period.code),
        "assessment_results, assessment_snapshots (SHA-256), assessment_profiles, 6 sumber operasional",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;

    let rows_db = db::query!(
        "SELECT r.department_id_at_period,
                e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name,
                COALESCE(s.name, '—') AS sec_name,
                COALESCE(p.name, '—') AS pos_name,
                COALESCE(prof.code, '—') AS prof_code,
                CAST(r.hrd_score AS text) AS s_hrd,
                CAST(r.production_score AS text) AS s_prod,
                CAST(r.qc_score AS text) AS s_qc,
                CAST(r.ie_score AS text) AS s_ie,
                CAST(r.hse_score AS text) AS s_hse,
                CAST(r.five_s_score AS text) AS s_5s,
                CAST(r.final_score AS text) AS s_final,
                r.completeness_status,
                COALESCE(CAST(r.missing_sources AS text), '[]') AS missing_json,
                (SELECT snapshot_hash FROM assessment_snapshots sn
                 WHERE sn.assessment_result_id = r.id
                 ORDER BY sn.version_number DESC LIMIT 1) AS snap_hash
         FROM assessment_results r
         INNER JOIN employees e ON e.id = r.employee_id
         LEFT JOIN departments d ON d.id = r.department_id_at_period
         LEFT JOIN sections s ON s.id = r.section_id_at_period
         LEFT JOIN positions p ON p.id = r.position_id_at_period
         LEFT JOIN assessment_profiles prof ON prof.id = r.assessment_profile_id
         WHERE r.assessment_period_id = {period_id}
         ORDER BY CASE WHEN r.completeness_status = 'complete' THEN 0 ELSE 1 END ASC,
                  r.final_score DESC NULLS LAST,
                  e.employee_code ASC"
    )
    .select()
    .await?;

    let mut complete_cnt = 0i128;
    let mut pending_cnt = 0i128;
    let mut sum_e4 = 0i128;
    let mut out_rows = Vec::new();

    for r in rows_db {
        let dept_at_p: i64 = r.try_get("department_id_at_period")?;
        if let Some(df) = department_id
            && dept_at_p != df
        {
            continue;
        }
        let cs: String = r.try_get("completeness_status")?;
        let fs_opt: Option<String> = r.try_get("s_final")?;
        let is_complete = cs == "complete" && fs_opt.is_some();
        if is_complete {
            complete_cnt += 1;
            sum_e4 += parse_e4(fs_opt.as_deref().unwrap_or("0"));
        } else {
            pending_cnt += 1;
        }
        let final_2dp = if is_complete {
            format_opt_e2(fs_opt.as_deref())
        } else {
            None
        };
        let cat = ScoreCategory::from_score(final_2dp.as_deref());
        let missing_txt = format_missing_sources(&r.try_get::<String>("missing_json")?);
        let snap_short = r
            .try_get::<Option<String>>("snap_hash")?
            .map(|h| h.chars().take(16).collect::<String>())
            .unwrap_or_else(|| "—".into());

        let fmt_col = |col_opt: Option<String>| format_opt_e2(col_opt.as_deref()).unwrap_or_else(|| "—".into());

        out_rows.push(vec![
            r.try_get("employee_code")?,
            r.try_get("full_name")?,
            r.try_get("dept_name")?,
            r.try_get("sec_name")?,
            r.try_get("pos_name")?,
            r.try_get("prof_code")?,
            fmt_col(r.try_get("s_hrd")?),
            fmt_col(r.try_get("s_prod")?),
            fmt_col(r.try_get("s_qc")?),
            fmt_col(r.try_get("s_ie")?),
            fmt_col(r.try_get("s_hse")?),
            fmt_col(r.try_get("s_5s")?),
            final_2dp.unwrap_or_else(|| "PENDING".into()),
            cat.short_label().to_string(),
            if is_complete {
                "COMPLETE".into()
            } else {
                "PENDING ASSESSMENT".into()
            },
            missing_txt,
            snap_short,
        ]);
    }

    let avg_str = if complete_cnt > 0 {
        format_e2(round2_from_e4(sum_e4 / complete_cnt))
    } else {
        "—".into()
    };

    log_export(
        actor_id,
        "RPT-02-SCORING",
        format,
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let base_name = format!("YHS-EPMS-Skor-Periode-{}", period.code);
    if format == "pdf" {
        let pdf_rows: Vec<Vec<String>> = out_rows
            .iter()
            .map(|r| {
                vec![
                    r[0].clone(),
                    r[1].clone(),
                    r[2].clone(),
                    r[6].clone(),
                    r[7].clone(),
                    r[8].clone(),
                    r[9].clone(),
                    r[10].clone(),
                    r[11].clone(),
                    r[12].clone(),
                    r[14].clone(),
                    r[16].clone(),
                ]
            })
            .collect();
        let bytes = build_table_pdf(
            &meta,
            &format!(
                "Total: {} | Complete: {complete_cnt} | Pending: {pending_cnt} | Rata-rata: {avg_str}",
                out_rows.len()
            ),
            &[
                "NIK", "Nama", "Dept", "HRD", "Prod", "QC", "IE", "HSE", "5R", "Final", "Status", "SHA-256",
            ],
            &[0.08, 0.15, 0.10, 0.06, 0.06, 0.06, 0.06, 0.06, 0.06, 0.07, 0.12, 0.12],
            &pdf_rows,
        );
        Ok((format!("{base_name}.pdf"), bytes))
    } else {
        let headings = [
            "NIK",
            "Nama Karyawan",
            "Departemen",
            "Bagian",
            "Jabatan",
            "Profil KPI",
            "HRD",
            "Produksi",
            "QC",
            "IE",
            "HSE",
            "5R",
            "Final Score",
            "Kategori",
            "Status",
            "Sumber Kurang",
            "Snapshot SHA-256",
        ];
        let bytes = build_styled_excel(&format!("Skor Periode {}", period.code), &meta, &headings, &out_rows)?;
        Ok((format!("{base_name}.xlsx"), bytes))
    }
}

/// RPT-03-PKWTT: Permanent Recommendations Report (PDF or XLSX).
pub async fn export_permanent_recommendations(
    period_id: i64,
    department_id: Option<i64>,
    format: &str,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let meta = build_metadata(
        "RPT-03-PKWTT",
        "Paket Rekomendasi & Kelayakan Pengangkatan Karyawan Tetap (PKWTT)",
        "Rekomendasi Pengangkatan Tetap (PKWTT), Histori Multi-Tahun, Kontrak PKWT, Catatan SP & K3",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;

    let rows_db = db::query!(
        "SELECT e.department_id, e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name, COALESCE(s.name, '—') AS sec_name,
                COALESCE(p.name, '—') AS pos_name,
                kr.tenure_months, kr.years_evaluated,
                CAST(kr.latest_period_score AS text) AS lat_str,
                CAST(kr.cumulative_score AS text) AS cum_str,
                kr.score_category, kr.is_data_complete, kr.eligibility_passed,
                COALESCE(CAST(kr.eligibility_checks_json AS text), '[]') AS checks_json,
                kr.system_recommendation, kr.management_decision, kr.decree_number
         FROM kartap_recommendations kr
         INNER JOIN employees e ON e.id = kr.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE kr.assessment_period_id = {period_id}
         ORDER BY kr.eligibility_passed DESC, kr.cumulative_score DESC NULLS LAST, e.employee_code ASC"
    )
    .select()
    .await?;

    let mut out_rows = Vec::new();
    let mut eligible_cnt = 0usize;
    for r in rows_db {
        let dept_id: i64 = r.try_get("department_id")?;
        if let Some(df) = department_id
            && dept_id != df
        {
            continue;
        }
        let passed: bool = r.try_get("eligibility_passed")?;
        if passed {
            eligible_cnt += 1;
        }
        let checks_v: Value = serde_json::from_str(&r.try_get::<String>("checks_json")?).unwrap_or_else(|_| json!([]));
        let failed: Vec<&str> = checks_v
            .as_array()
            .into_iter()
            .flatten()
            .filter(|c| c.get("passed").and_then(Value::as_bool) != Some(true))
            .filter_map(|c| c.get("label").and_then(Value::as_str))
            .collect();

        let score_cat = ScoreCategory::from_db(&r.try_get::<String>("score_category")?);
        let sys_rec = SystemRecommendation::from_db(&r.try_get::<String>("system_recommendation")?);
        let mgmt_dec = ManagementDecision::from_db(&r.try_get::<String>("management_decision")?)
            .unwrap_or(ManagementDecision::Pending);

        out_rows.push(vec![
            r.try_get("employee_code")?,
            r.try_get("full_name")?,
            r.try_get("dept_name")?,
            r.try_get("sec_name")?,
            r.try_get("pos_name")?,
            r.try_get::<i32>("tenure_months")?.to_string(),
            r.try_get::<i16>("years_evaluated")?.to_string(),
            format_opt_e2(r.try_get::<Option<String>>("lat_str")?.as_deref()).unwrap_or_else(|| "PENDING".into()),
            format_opt_e2(r.try_get::<Option<String>>("cum_str")?.as_deref()).unwrap_or_else(|| "PENDING".into()),
            score_cat.label().to_string(),
            if passed {
                "LOLOS (6/6)".into()
            } else {
                "BELUM MEMENUHI".into()
            },
            if failed.is_empty() {
                "Semua 6 kriteria terpenuhi".into()
            } else {
                failed.join("; ")
            },
            sys_rec.label().to_string(),
            mgmt_dec.label().to_string(),
            r.try_get::<Option<String>>("decree_number")?
                .unwrap_or_else(|| "—".into()),
        ]);
    }

    log_export(
        actor_id,
        "RPT-03-PKWTT",
        format,
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let base_name = format!("YHS-EPMS-Rekomendasi-PKWTT-{}", period.code);
    if format == "pdf" {
        let pdf_rows: Vec<Vec<String>> = out_rows
            .iter()
            .map(|r| {
                vec![
                    r[0].clone(),
                    r[1].clone(),
                    r[2].clone(),
                    r[5].clone(),
                    r[8].clone(),
                    r[10].clone(),
                    r[12].clone(),
                    r[13].clone(),
                    r[14].clone(),
                ]
            })
            .collect();
        let bytes = build_table_pdf(
            &meta,
            &format!(
                "Total Dievaluasi: {} | Layak PKWTT (6/6): {eligible_cnt}",
                out_rows.len()
            ),
            &[
                "NIK",
                "Nama",
                "Dept",
                "Bln",
                "Kumulatif",
                "Kelayakan",
                "Rekomendasi Sistem",
                "Keputusan",
                "No. SK",
            ],
            &[0.08, 0.14, 0.10, 0.05, 0.08, 0.11, 0.17, 0.15, 0.12],
            &pdf_rows,
        );
        Ok((format!("{base_name}.pdf"), bytes))
    } else {
        let headings = [
            "NIK",
            "Nama Karyawan",
            "Departemen",
            "Bagian",
            "Jabatan",
            "Masa Kerja (Bln)",
            "Thn Dinilai",
            "Skor Periode",
            "Skor Kumulatif",
            "Kategori Skor",
            "Kelayakan 6 Kriteria",
            "Catatan Kelayakan",
            "Rekomendasi Sistem",
            "Keputusan Manajemen",
            "Nomor SK",
        ];
        let bytes = build_styled_excel("Rekomendasi PKWTT", &meta, &headings, &out_rows)?;
        Ok((format!("{base_name}.xlsx"), bytes))
    }
}

/// RPT-04-RANKING: Peer-Group Ranking Report (PDF or XLSX).
pub async fn export_employee_ranking(
    period_id: i64,
    department_id: Option<i64>,
    basis: &str,
    format: &str,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let ranking = rank_peers(
        period_id,
        RankFilters {
            department_id,
            basis: basis.to_string(),
            ..Default::default()
        },
    )
    .await?;

    let meta = build_metadata(
        "RPT-04-RANKING",
        &format!(
            "Laporan Peringkat Karyawan per Kelompok Sejawat (Basis: {})",
            if ranking.basis == "period" { "Skor Periode" } else { "Skor Kumulatif" }
        ),
        "assessment_results, employee_performance_history, employee_movements (kelompok sejawat adil tanpa PENDING sebagai 0)",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;

    let out_rows: Vec<Vec<String>> = ranking
        .ranked
        .iter()
        .map(|item| {
            let gap_txt = match item.gap_to_average.as_deref() {
                Some(g) if !g.starts_with('-') => format!("+{g}"),
                Some(g) => g.to_string(),
                None => "—".into(),
            };
            vec![
                format!("#{}", item.rank.unwrap_or(0)),
                item.employee_code.clone(),
                item.full_name.clone(),
                item.department_name.clone(),
                item.section_name.clone().unwrap_or_else(|| "—".into()),
                item.position_name.clone(),
                item.tenure_label.clone(),
                item.period_score.clone().unwrap_or_else(|| "—".into()),
                item.cumulative_score.clone().unwrap_or_else(|| "—".into()),
                item.ranking_score.clone().unwrap_or_else(|| "—".into()),
                gap_txt,
                item.percentile
                    .as_deref()
                    .map_or_else(|| "—".into(), |p| format!("{p}%")),
                item.score_category_short.to_string(),
            ]
        })
        .collect();

    log_export(
        actor_id,
        "RPT-04-RANKING",
        format,
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id, "basis": basis }),
        request,
    )
    .await?;

    let base_name = format!("YHS-EPMS-Peringkat-Sejawat-{}", period.code);
    if format == "pdf" {
        let bytes = build_table_pdf(
            &meta,
            &format!(
                "Ranked: {} | Unranked Pending: {} | Rata-rata: {} | Top: {}",
                ranking.peer_count,
                ranking.pending_count,
                ranking.peer_average.as_deref().unwrap_or("—"),
                ranking.top_score.as_deref().unwrap_or("—")
            ),
            &[
                "#",
                "NIK",
                "Nama",
                "Departemen",
                "Jabatan",
                "Masa Kerja",
                "Periode",
                "Kumulatif",
                "Acuan",
                "Selisih",
                "Persentil",
                "Kategori",
            ],
            &[0.04, 0.08, 0.14, 0.10, 0.11, 0.09, 0.07, 0.07, 0.07, 0.07, 0.07, 0.09],
            &out_rows
                .iter()
                .map(|r| {
                    vec![
                        r[0].clone(),
                        r[1].clone(),
                        r[2].clone(),
                        r[3].clone(),
                        r[5].clone(),
                        r[6].clone(),
                        r[7].clone(),
                        r[8].clone(),
                        r[9].clone(),
                        r[10].clone(),
                        r[11].clone(),
                        r[12].clone(),
                    ]
                })
                .collect::<Vec<_>>(),
        );
        Ok((format!("{base_name}.pdf"), bytes))
    } else {
        let headings = [
            "Peringkat",
            "NIK",
            "Nama Karyawan",
            "Departemen",
            "Bagian",
            "Jabatan",
            "Masa Kerja",
            "Skor Periode",
            "Skor Kumulatif",
            "Skor Acuan",
            "Selisih Rata-Rata",
            "Persentil",
            "Kategori",
        ];
        let bytes = build_styled_excel("Peringkat Sejawat", &meta, &headings, &out_rows)?;
        Ok((format!("{base_name}.xlsx"), bytes))
    }
}

/// RPT-05-HISTORICAL: Multi-Year Historical Performance Report (PDF or XLSX).
pub async fn export_historical_performance(
    department_id: Option<i64>,
    format: &str,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name, COALESCE(p.name, '—') AS pos_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.deleted_at IS NULL AND e.employment_status IN ('active', 'probation')
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    // Batch-load all employee_performance_history rows in ONE query (eliminates N+1!)
    let all_hist_rows = db::query!(
        "SELECT employee_id, assessment_year,
                CAST(average_score AS text) AS avg_str,
                CAST(applied_weight_pct AS text) AS w_str,
                CAST(cumulative_score AS text) AS cum_str,
                trend_direction
         FROM employee_performance_history
         ORDER BY employee_id ASC, assessment_year ASC"
    )
    .select()
    .await?;

    type HistYearTuple = (i16, String, String, String, String);
    let mut years_set: std::collections::BTreeSet<i16> = std::collections::BTreeSet::new();
    let mut hist_by_emp: HashMap<i64, Vec<HistYearTuple>> = HashMap::new();
    for hr in all_hist_rows {
        let eid: i64 = hr.try_get("employee_id")?;
        let yr: i16 = hr.try_get("assessment_year")?;
        years_set.insert(yr);
        hist_by_emp.entry(eid).or_default().push((
            yr,
            format_e2(parse_e2(&hr.try_get::<String>("avg_str")?)),
            format_e2(parse_e2(&hr.try_get::<String>("w_str")?)),
            format_e2(parse_e2(&hr.try_get::<String>("cum_str")?)),
            hr.try_get("trend_direction")?,
        ));
    }
    let years: Vec<i16> = years_set.into_iter().collect();

    struct HistOut {
        cum_e2: i128,
        cells: Vec<String>,
    }
    let mut entries = Vec::new();
    for er in emp_rows {
        let dept_id: i64 = er.try_get("department_id")?;
        if let Some(df) = department_id
            && dept_id != df
        {
            continue;
        }
        let eid: i64 = er.try_get("id")?;
        let Some(emp_hist) = hist_by_emp.get(&eid) else {
            continue;
        };
        if emp_hist.is_empty() {
            continue;
        }
        let years_count = emp_hist.len();
        let ymap: HashMap<i16, &str> = emp_hist.iter().map(|(y, avg, _, _, _)| (*y, avg.as_str())).collect();
        let last = emp_hist.last().unwrap();
        let scheme_label = if years_count >= 3 {
            let w_latest = last.2.trim_end_matches(".00");
            let w_prev = emp_hist[years_count - 2].2.trim_end_matches(".00");
            let earlier_e2: i128 = emp_hist[..years_count - 2].iter().map(|t| parse_e2(&t.2)).sum();
            format!(
                "Standar 3+ Thn ({w_latest}% / {w_prev}% / {}%)",
                format_e2(earlier_e2).trim_end_matches(".00")
            )
        } else if years_count == 2 {
            format!(
                "Normalisasi 2 Thn ({}% / {}%)",
                last.2.trim_end_matches('0').trim_end_matches('.'),
                emp_hist[0].2.trim_end_matches('0').trim_end_matches('.')
            )
        } else {
            "Normalisasi 1 Thn (100%)".to_string()
        };

        let mut cells = vec![
            er.try_get("employee_code")?,
            er.try_get("full_name")?,
            er.try_get("dept_name")?,
            er.try_get("pos_name")?,
            years_count.to_string(),
            scheme_label,
        ];
        for y in &years {
            cells.push(ymap.get(y).map(|s| (*s).to_string()).unwrap_or_else(|| "—".into()));
        }
        let cum_str = last.3.clone();
        let cum_e2 = parse_e2(&cum_str);
        let trend_dir = crate::scoring::TrendDirection::from_db(&last.4);
        cells.push(cum_str);
        cells.push(trend_dir.label().to_string());
        entries.push(HistOut { cum_e2, cells });
    }
    entries.sort_by_key(|a| std::cmp::Reverse(a.cum_e2));
    let out_rows: Vec<Vec<String>> = entries.into_iter().map(|e| e.cells).collect();

    let snap_desc = format!(
        "Tersinkron dari {} karyawan dengan arsip periode COMPLETE terverifikasi",
        out_rows.len()
    );
    let meta = build_metadata(
        "RPT-05-HISTORICAL",
        "Laporan Histori Kinerja Multi-Tahun (Pembobotan 50% / 30% / 20%)",
        "employee_performance_history, assessment_results (terverifikasi), employee_movements",
        None,
        Some(&snap_desc),
        None,
        generated_by,
    )
    .await?;

    log_export(
        actor_id,
        "RPT-05-HISTORICAL",
        format,
        (r"App\Modules\Scoring\Models\AssessmentPeriod", None),
        None,
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let mut headings: Vec<String> = vec![
        "NIK".into(),
        "Nama Karyawan".into(),
        "Departemen".into(),
        "Jabatan".into(),
        "Jml Tahun".into(),
        "Skema Bobot".into(),
    ];
    for y in &years {
        headings.push(format!("Skor {y}"));
    }
    headings.push("Skor Kumulatif".into());
    headings.push("Tren Kinerja".into());
    let heading_refs: Vec<&str> = headings.iter().map(String::as_str).collect();

    let base_name = format!("YHS-EPMS-Histori-Multi-Tahun-{}", chrono::Local::now().format("%Y%m%d"));
    if format == "pdf" {
        let col_count = heading_refs.len().max(1);
        let widths = vec![1.0 / (col_count as f32); col_count];
        let bytes = build_table_pdf(
            &meta,
            &format!("Jumlah Karyawan Memiliki Histori: {}", out_rows.len()),
            &heading_refs,
            &widths,
            &out_rows,
        );
        Ok((format!("{base_name}.pdf"), bytes))
    } else {
        let bytes = build_styled_excel_async("Histori Multi-Tahun".into(), meta, headings, out_rows).await?;
        Ok((format!("{base_name}.xlsx"), bytes))
    }
}

/// RPT-06-HRD: HRD Attendance, Leave & Disciplinary Summary (.xlsx).
pub async fn export_hrd_summary_xlsx(
    period_id: i64,
    department_id: Option<i64>,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let start_str = period.start_date.format("%Y-%m-%d").to_string();
    let end_str = period.end_date.format("%Y-%m-%d").to_string();

    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name, COALESCE(s.name, '—') AS sec_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         WHERE e.deleted_at IS NULL AND e.employment_status IN ('active', 'probation')
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    let att_rows = db::query!(
        "SELECT employee_id, status, late_minutes
         FROM attendance_records
         WHERE attendance_date >= CAST({start_str} AS date)
           AND attendance_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;
    let mut att_by_emp: HashMap<i64, (usize, usize, usize, i64, usize, usize)> = HashMap::new();
    for ar in att_rows {
        let eid: i64 = ar.try_get("employee_id")?;
        let st: String = ar.try_get("status")?;
        let late: i64 = i64::from(ar.try_get::<i16>("late_minutes")?);
        let entry = att_by_emp.entry(eid).or_insert((0, 0, 0, 0, 0, 0));
        entry.0 += 1;
        match st.as_str() {
            "present" => entry.1 += 1,
            "late" => {
                entry.2 += 1;
                entry.3 += late;
            }
            "unexcused_absent" | "alpha" => entry.4 += 1,
            "sick_verified" => entry.5 += 1,
            _ => {}
        }
    }

    let leave_rows = db::query!(
        "SELECT employee_id,
                COALESCE(SUM((LEAST(end_date, CAST({end_str} AS date)) - GREATEST(start_date, CAST({start_str} AS date)) + 1)), 0)::bigint AS days_sum
         FROM leave_records
         WHERE approval_status = 'approved'
           AND start_date <= CAST({end_str} AS date)
           AND end_date >= CAST({start_str} AS date)
         GROUP BY employee_id"
    )
    .select()
    .await?;
    let mut leave_by_emp: HashMap<i64, i64> = HashMap::new();
    for lr in leave_rows {
        leave_by_emp.insert(lr.try_get("employee_id")?, lr.try_get("days_sum")?);
    }

    let sp_rows = db::query!(
        "SELECT employee_id, letter_type, letter_number
         FROM disciplinary_records
         WHERE status = 'active'
           AND issued_date <= CAST({end_str} AS date)
           AND (valid_until IS NULL OR valid_until >= CAST({start_str} AS date))
         ORDER BY issued_date ASC, id ASC"
    )
    .select()
    .await?;
    let mut sp_by_emp: HashMap<i64, Vec<String>> = HashMap::new();
    for sr in sp_rows {
        let eid: i64 = sr.try_get("employee_id")?;
        let lt: String = sr.try_get("letter_type")?;
        let ln: String = sr.try_get("letter_number")?;
        sp_by_emp
            .entry(eid)
            .or_default()
            .push(format!("{} ({ln})", lt.to_ascii_uppercase()));
    }

    let mut out_rows = Vec::new();
    for er in emp_rows {
        let dept_id: i64 = er.try_get("department_id")?;
        if let Some(df) = department_id
            && dept_id != df
        {
            continue;
        }
        let eid: i64 = er.try_get("id")?;
        let (tot, pres, late, late_min, alpha, sick) = att_by_emp.get(&eid).copied().unwrap_or((0, 0, 0, 0, 0, 0));
        let leaves = leave_by_emp.get(&eid).copied().unwrap_or(0);
        let sp_str = sp_by_emp
            .get(&eid)
            .filter(|v| !v.is_empty())
            .map(|v| v.join("; "))
            .unwrap_or_else(|| "Bersih (Nihil SP)".into());

        out_rows.push(vec![
            er.try_get("employee_code")?,
            er.try_get("full_name")?,
            er.try_get("dept_name")?,
            er.try_get("sec_name")?,
            tot.to_string(),
            pres.to_string(),
            late.to_string(),
            late_min.to_string(),
            alpha.to_string(),
            sick.to_string(),
            leaves.to_string(),
            sp_str,
        ]);
    }

    let meta = build_metadata(
        "RPT-06-HRD",
        &format!("Rekap Absensi, Cuti & Surat Peringatan HRD ({})", period.code),
        "attendance_records, leave_records (cuti/sakit resmi dilindungi), disciplinary_records (SP aktif)",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;
    log_export(
        actor_id,
        "RPT-06-HRD",
        "xlsx",
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let headings = [
        "NIK",
        "Nama Karyawan",
        "Departemen",
        "Bagian",
        "Total Hari Tercatat",
        "Hadir Tepat Waktu",
        "Hari Terlambat",
        "Total Menit Terlambat",
        "Alpa / Mangkir",
        "Sakit Surat Dokter",
        "Cuti Disetujui (Hari)",
        "Status SP Aktif",
    ];
    let bytes = build_styled_excel_async(
        format!("Rekap HRD {}", period.code),
        meta,
        headings.into_iter().map(str::to_string).collect(),
        out_rows,
    )
    .await?;
    Ok((format!("YHS-EPMS-HRD-Rekap-{}.xlsx", period.code), bytes))
}

/// RPT-07-PRODUCTION: Production SMV Productivity & Downtime Report (.xlsx).
pub async fn export_production_smv_xlsx(
    period_id: i64,
    department_id: Option<i64>,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let start_str = period.start_date.format("%Y-%m-%d").to_string();
    let end_str = period.end_date.format("%Y-%m-%d").to_string();

    let prod_rows = db::query!(
        "SELECT pr.employee_id, e.employee_code, e.full_name, e.department_id,
                COALESCE(d.name, '—') AS dept_name, COALESCE(s.name, '—') AS sec_name,
                TO_CHAR(pr.record_date, 'YYYY-MM-DD') AS rec_date,
                pr.actual_output, pr.rework_qty,
                CAST(pr.adjusted_target_snapshot AS text) AS tgt_str,
                CAST(pr.earned_standard_minutes AS text) AS earned_str
         FROM production_records pr
         INNER JOIN employees e ON e.id = pr.employee_id AND e.deleted_at IS NULL
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         WHERE pr.record_date >= CAST({start_str} AS date)
           AND pr.record_date <= CAST({end_str} AS date)
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    let dt_rows = db::query!(
        "SELECT employee_id, downtime_minutes, attributable_to_operator
         FROM downtime_records
         WHERE employee_id IS NOT NULL
           AND record_date >= CAST({start_str} AS date)
           AND record_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;
    let mut dt_by_emp: HashMap<i64, (i64, i64)> = HashMap::new();
    for dr in dt_rows {
        let Some(eid) = dr.try_get::<Option<i64>>("employee_id")? else {
            continue;
        };
        let mins = i64::from(dr.try_get::<i16>("downtime_minutes")?);
        let attr: bool = dr.try_get("attributable_to_operator")?;
        let entry = dt_by_emp.entry(eid).or_insert((0, 0));
        if attr {
            entry.1 += mins;
        } else {
            entry.0 += mins;
        }
    }

    struct ProdAgg {
        code: String,
        name: String,
        dept: String,
        sec: String,
        dates: std::collections::HashSet<String>,
        out: i64,
        rwk: i64,
        tgt_e2: i128,
        earned_e4: i128,
    }
    let mut grouped: BTreeMap<i64, ProdAgg> = BTreeMap::new();
    for pr in prod_rows {
        let dept_id: i64 = pr.try_get("department_id")?;
        if let Some(df) = department_id
            && dept_id != df
        {
            continue;
        }
        let eid: i64 = pr.try_get("employee_id")?;
        let entry = grouped.entry(eid).or_insert(ProdAgg {
            code: pr.try_get("employee_code")?,
            name: pr.try_get("full_name")?,
            dept: pr.try_get("dept_name")?,
            sec: pr.try_get("sec_name")?,
            dates: std::collections::HashSet::new(),
            out: 0,
            rwk: 0,
            tgt_e2: 0,
            earned_e4: 0,
        });
        entry.dates.insert(pr.try_get::<String>("rec_date")?);
        entry.out += i64::from(pr.try_get::<i32>("actual_output")?);
        entry.rwk += i64::from(pr.try_get::<i32>("rework_qty")?);
        entry.tgt_e2 += parse_e2(&pr.try_get::<String>("tgt_str")?);
        entry.earned_e4 += parse_e4(&pr.try_get::<String>("earned_str")?);
    }

    let mut grouped_vec: Vec<(i64, ProdAgg)> = grouped.into_iter().collect();
    grouped_vec.sort_by(|a, b| a.1.code.cmp(&b.1.code));

    let mut out_rows = Vec::with_capacity(grouped_vec.len());
    for (eid, agg) in grouped_vec {
        let ach = if agg.tgt_e2 > 0 {
            format_e2(round2_from_e6((i128::from(agg.out) * 10_000_000_000) / agg.tgt_e2))
        } else {
            "0.00".into()
        };
        let rwk_pct = if agg.out > 0 {
            format_e2(round2_from_e6(
                (i128::from(agg.rwk) * 100_000_000) / i128::from(agg.out),
            ))
        } else {
            "0.00".into()
        };
        let (non_op_dt, op_dt) = dt_by_emp.get(&eid).copied().unwrap_or((0, 0));
        out_rows.push(vec![
            agg.code,
            agg.name,
            agg.dept,
            agg.sec,
            agg.dates.len().to_string(),
            agg.out.to_string(),
            format_e2(agg.tgt_e2),
            format!("{ach}%"),
            format_e2(round2_from_e4(agg.earned_e4)),
            agg.rwk.to_string(),
            format!("{rwk_pct}%"),
            non_op_dt.to_string(),
            op_dt.to_string(),
        ]);
    }

    let meta = build_metadata(
        "RPT-07-PRODUCTION",
        &format!("Laporan Produktivitas SMV, Target & Log Downtime Operasional ({})", period.code),
        "production_records (SMV terkalibrasi), production_targets, downtime_records (disimpan operasional; tidak memengaruhi skor operator)",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;
    log_export(
        actor_id,
        "RPT-07-PRODUCTION",
        "xlsx",
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let headings = [
        "NIK",
        "Nama Karyawan",
        "Departemen",
        "Bagian",
        "Hari Produksi",
        "Output Aktual (pcs)",
        "Target Terkalibrasi",
        "Capaian Target (%)",
        "Earned SMV (Menit)",
        "Qty Rework",
        "Rasio Rework (%)",
        "Downtime Non-Operator (Mnt)",
        "Downtime Operator (Mnt)",
    ];
    let bytes = build_styled_excel_async(
        "Produksi SMV".into(),
        meta,
        headings.into_iter().map(str::to_string).collect(),
        out_rows,
    )
    .await?;
    Ok((format!("YHS-EPMS-Produksi-SMV-{}.xlsx", period.code), bytes))
}

/// RPT-08-QC: QC Defect Root-Cause Attribution Report (.xlsx).
pub async fn export_qc_defect_xlsx(
    period_id: i64,
    department_id: Option<i64>,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let start_str = period.start_date.format("%Y-%m-%d").to_string();
    let end_str = period.end_date.format("%Y-%m-%d").to_string();

    let insp_rows = db::query!(
        "SELECT q.id, q.employee_id, e.employee_code, e.full_name, e.department_id,
                COALESCE(d.name, '—') AS dept_name, COALESCE(s.name, '—') AS sec_name,
                q.inspection_qty, q.passed_first_pass_qty, q.defect_qty
         FROM qc_inspections q
         INNER JOIN employees e ON e.id = q.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         WHERE q.inspection_date >= CAST({start_str} AS date)
           AND q.inspection_date <= CAST({end_str} AS date)
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    let def_rows = db::query!(
        "SELECT d.employee_id, d.defect_qty, d.affects_operator_score, d.is_repeated_defect
         FROM defect_records d
         INNER JOIN qc_inspections q ON q.id = d.qc_inspection_id
         WHERE q.inspection_date >= CAST({start_str} AS date)
           AND q.inspection_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;
    let mut def_by_emp: HashMap<i64, (i64, i64, usize)> = HashMap::new();
    for dr in def_rows {
        let eid: i64 = dr.try_get("employee_id")?;
        let dqty = i64::from(dr.try_get::<i32>("defect_qty")?);
        let aff: bool = dr.try_get("affects_operator_score")?;
        let rep: bool = dr.try_get("is_repeated_defect")?;
        let e = def_by_emp.entry(eid).or_insert((0, 0, 0));
        if aff {
            e.0 += dqty;
        } else {
            e.1 += dqty;
        }
        if rep {
            e.2 += 1;
        }
    }

    struct QcAgg {
        code: String,
        name: String,
        dept: String,
        sec: String,
        cnt: usize,
        iqty: i64,
        fpy: i64,
        dqty: i64,
    }
    let mut grouped: BTreeMap<i64, QcAgg> = BTreeMap::new();
    for ir in insp_rows {
        let dept_id: i64 = ir.try_get("department_id")?;
        if let Some(df) = department_id
            && dept_id != df
        {
            continue;
        }
        let eid: i64 = ir.try_get("employee_id")?;
        let entry = grouped.entry(eid).or_insert(QcAgg {
            code: ir.try_get("employee_code")?,
            name: ir.try_get("full_name")?,
            dept: ir.try_get("dept_name")?,
            sec: ir.try_get("sec_name")?,
            cnt: 0,
            iqty: 0,
            fpy: 0,
            dqty: 0,
        });
        entry.cnt += 1;
        entry.iqty += i64::from(ir.try_get::<i32>("inspection_qty")?);
        entry.fpy += i64::from(ir.try_get::<i32>("passed_first_pass_qty")?);
        entry.dqty += i64::from(ir.try_get::<i32>("defect_qty")?);
    }

    let mut grouped_vec: Vec<(i64, QcAgg)> = grouped.into_iter().collect();
    grouped_vec.sort_by(|a, b| a.1.code.cmp(&b.1.code));

    let mut out_rows = Vec::with_capacity(grouped_vec.len());
    for (eid, agg) in grouped_vec {
        let fpy_pct = if agg.iqty > 0 {
            format_e2(round2_from_e6(
                (i128::from(agg.fpy) * 100_000_000) / i128::from(agg.iqty),
            ))
        } else {
            "0.00".into()
        };
        let def_pct = if agg.iqty > 0 {
            format_e2(round2_from_e6(
                (i128::from(agg.dqty) * 100_000_000) / i128::from(agg.iqty),
            ))
        } else {
            "0.00".into()
        };
        let (op_d, ext_d, rep_cnt) = def_by_emp.get(&eid).copied().unwrap_or((0, 0, 0));
        out_rows.push(vec![
            agg.code,
            agg.name,
            agg.dept,
            agg.sec,
            agg.cnt.to_string(),
            agg.iqty.to_string(),
            agg.fpy.to_string(),
            format!("{fpy_pct}%"),
            agg.dqty.to_string(),
            format!("{def_pct}%"),
            op_d.to_string(),
            ext_d.to_string(),
            rep_cnt.to_string(),
        ]);
    }

    let meta = build_metadata(
        "RPT-08-QC",
        &format!("Laporan Hasil Inspeksi & Histori Analisis Defect QC ({})", period.code),
        "qc_inspections, defect_records, defect_root_causes (murni inspeksi QC aktual tanpa self-detection)",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;
    log_export(
        actor_id,
        "RPT-08-QC",
        "xlsx",
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let headings = [
        "NIK",
        "Nama Karyawan",
        "Departemen",
        "Bagian",
        "Jml Inspeksi",
        "Qty Diperiksa",
        "Lolos FPY",
        "FPY (%)",
        "Defect Aktual QC (pcs)",
        "Rasio Defect Aktual (%)",
        "Catatan Root Cause Op (Laporan)",
        "Catatan Root Cause Non-Op (Laporan)",
        "Kasus Repeated (Laporan)",
    ];
    let bytes = build_styled_excel_async(
        "Atribusi Cacat QC".into(),
        meta,
        headings.into_iter().map(str::to_string).collect(),
        out_rows,
    )
    .await?;
    Ok((format!("YHS-EPMS-QC-Atribusi-{}.xlsx", period.code), bytes))
}

/// RPT-09-IE-HSE-5R: IE Skill Matrix (L0–L4) & HSE/5R Compliance Report (.xlsx).
pub async fn export_ie_hse_five_s_xlsx(
    period_id: i64,
    department_id: Option<i64>,
    generated_by: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<(String, Vec<u8>)> {
    let period = resolve_period_header(Some(period_id))
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let start_str = period.start_date.format("%Y-%m-%d").to_string();
    let end_str = period.end_date.format("%Y-%m-%d").to_string();

    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, e.employee_code, e.full_name,
                COALESCE(d.name, '—') AS dept_name, COALESCE(s.name, '—') AS sec_name
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN sections s ON s.id = e.section_id
         WHERE e.deleted_at IS NULL AND e.employment_status IN ('active', 'probation')
         ORDER BY e.employee_code ASC"
    )
    .select()
    .await?;

    let skill_rows = db::query!(
        "SELECT es.employee_id, COALESCE(sc.code, 'SKL') AS code, es.current_level
         FROM employee_skills es
         LEFT JOIN skill_categories sc ON sc.id = es.skill_category_id
         ORDER BY es.current_level DESC"
    )
    .select()
    .await?;
    let mut skills_by_emp: HashMap<i64, Vec<(String, i16)>> = HashMap::new();
    for sr in skill_rows {
        skills_by_emp
            .entry(sr.try_get("employee_id")?)
            .or_default()
            .push((sr.try_get("code")?, sr.try_get("current_level")?));
    }

    let hse_rows = db::query!(
        "SELECT employee_id, ppe_compliant
         FROM safety_inspections
         WHERE attribution_scope = 'individual' AND employee_id IS NOT NULL
           AND inspection_date >= CAST({start_str} AS date)
           AND inspection_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;
    let mut hse_by_emp: HashMap<i64, (usize, usize)> = HashMap::new();
    for hr in hse_rows {
        let Some(eid) = hr.try_get::<Option<i64>>("employee_id")? else {
            continue;
        };
        let ppe: bool = hr.try_get("ppe_compliant")?;
        let e = hse_by_emp.entry(eid).or_insert((0, 0));
        e.0 += 1;
        if ppe {
            e.1 += 1;
        }
    }

    let vio_rows = db::query!(
        "SELECT employee_id, COUNT(*)::bigint AS cnt
         FROM safety_violations
         WHERE status = 'verified'
           AND violation_date >= CAST({start_str} AS date)
           AND violation_date <= CAST({end_str} AS date)
         GROUP BY employee_id"
    )
    .select()
    .await?;
    let mut vio_by_emp: HashMap<i64, i64> = HashMap::new();
    for vr in vio_rows {
        vio_by_emp.insert(vr.try_get("employee_id")?, vr.try_get("cnt")?);
    }

    let fs_rows = db::query!(
        "SELECT employee_id, CAST(total_score AS text) AS ts
         FROM five_s_audits
         WHERE attribution_scope = 'individual' AND employee_id IS NOT NULL
           AND audit_date >= CAST({start_str} AS date)
           AND audit_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;
    let mut fs_by_emp: HashMap<i64, (usize, i128)> = HashMap::new();
    for fr in fs_rows {
        let Some(eid) = fr.try_get::<Option<i64>>("employee_id")? else {
            continue;
        };
        let ts = parse_e4(&fr.try_get::<String>("ts")?);
        let e = fs_by_emp.entry(eid).or_insert((0, 0));
        e.0 += 1;
        e.1 += ts;
    }

    let mut out_rows = Vec::new();
    for er in emp_rows {
        let dept_id: i64 = er.try_get("department_id")?;
        if let Some(df) = department_id
            && dept_id != df
        {
            continue;
        }
        let eid: i64 = er.try_get("id")?;
        let sks = skills_by_emp.get(&eid);
        let (sk_cnt, max_lbl, sk_summary) = match sks {
            Some(list) if !list.is_empty() => {
                let top_l = list[0].1;
                let joined = list
                    .iter()
                    .map(|(c, l)| format!("{c}:{}", crate::operations::ie::skill_grade_label(*l)))
                    .collect::<Vec<_>>()
                    .join(", ");
                (
                    list.len(),
                    crate::operations::ie::skill_grade_label(top_l).to_string(),
                    joined,
                )
            }
            _ => (0, "—".into(), "Belum ada asesmen IE".into()),
        };
        let (hse_cnt, ppe_cnt) = hse_by_emp.get(&eid).copied().unwrap_or((0, 0));
        let v_cnt = vio_by_emp.get(&eid).copied().unwrap_or(0);
        let (fs_cnt, fs_sum_e4) = fs_by_emp.get(&eid).copied().unwrap_or((0, 0));
        let fs_avg = if fs_cnt > 0 {
            format_e2(round2_from_e4(fs_sum_e4 / (fs_cnt as i128)))
        } else {
            "PENDING".into()
        };

        out_rows.push(vec![
            er.try_get("employee_code")?,
            er.try_get("full_name")?,
            er.try_get("dept_name")?,
            er.try_get("sec_name")?,
            sk_cnt.to_string(),
            max_lbl,
            sk_summary,
            hse_cnt.to_string(),
            ppe_cnt.to_string(),
            v_cnt.to_string(),
            fs_cnt.to_string(),
            fs_avg,
        ]);
    }

    let meta = build_metadata(
        "RPT-09-IE-HSE-5R",
        &format!(
            "Laporan Matriks Keahlian IE (Grade A–D) & Kepatuhan K3 (HSE) / Audit 5R ({})",
            period.code
        ),
        "employee_skills, skill_assessments, safety_inspections, safety_violations, five_s_audits",
        Some(&period),
        None,
        None,
        generated_by,
    )
    .await?;
    log_export(
        actor_id,
        "RPT-09-IE-HSE-5R",
        "xlsx",
        (r"App\Modules\Scoring\Models\AssessmentPeriod", Some(period_id)),
        Some(&period.code),
        json!({ "department_id": department_id }),
        request,
    )
    .await?;

    let headings = [
        "NIK",
        "Nama Karyawan",
        "Departemen",
        "Bagian",
        "Jml Skill",
        "Grade Tertinggi",
        "Ringkasan Kompetensi (A–D)",
        "Inspeksi HSE Individu",
        "Patuh APD",
        "Pelanggaran K3 Terverifikasi",
        "Audit 5R Individu",
        "Rata-Rata Skor 5R",
    ];
    let bytes = build_styled_excel_async(
        "IE Skill HSE 5R".into(),
        meta,
        headings.into_iter().map(str::to_string).collect(),
        out_rows,
    )
    .await?;
    Ok((format!("YHS-EPMS-IE-HSE-5R-{}.xlsx", period.code), bytes))
}
