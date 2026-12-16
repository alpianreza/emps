use std::collections::{BTreeMap, HashMap};

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::audit;
use crate::hrd::scoring::{format_e2, normalize_job_family_alias, parse_e2, try_parse_e2};

pub mod runtime;

const AUDITABLE_PROFILE: &str = r"App\Modules\Kpi\Models\AssessmentProfile";
const AUDITABLE_INDICATOR: &str = r"App\Modules\Kpi\Models\AssessmentIndicator";
const AUDITABLE_FORMULA: &str = r"App\Modules\Kpi\Models\AssessmentFormula";

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AssessmentSource {
    Hrd,
    Production,
    Qc,
    Ie,
    Hse,
    FiveS,
}

impl AssessmentSource {
    pub const ALL: [Self; 6] = [Self::Hrd, Self::Production, Self::Qc, Self::Ie, Self::Hse, Self::FiveS];

    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Hrd => "hrd",
            Self::Production => "production",
            Self::Qc => "qc",
            Self::Ie => "ie",
            Self::Hse => "hse",
            Self::FiveS => "five_s",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim() {
            "hrd" => Some(Self::Hrd),
            "production" => Some(Self::Production),
            "qc" => Some(Self::Qc),
            "ie" => Some(Self::Ie),
            "hse" => Some(Self::Hse),
            "five_s" => Some(Self::FiveS),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Hrd => "HRD (Absensi, Disiplin, Pelatihan)",
            Self::Production => "Production / Operasional & SPV",
            Self::Qc => "Quality Control (QC)",
            Self::Ie => "Industrial Engineering & Skill Matrix",
            Self::Hse => "Keselamatan & Kesehatan Kerja (HSE)",
            Self::FiveS => "Audit 5R (Ringkas–Rajin)",
        }
    }

    pub const fn short_label(self) -> &'static str {
        match self {
            Self::Hrd => "HRD",
            Self::Production => "Kinerja / Produksi",
            Self::Qc => "Kualitas / QC",
            Self::Ie => "IE & Skill",
            Self::Hse => "K3 / HSE",
            Self::FiveS => "Audit 5R",
        }
    }

    pub const fn default_weight(self) -> &'static str {
        match self {
            Self::Hrd => "20.00",
            Self::Production => "25.00",
            Self::Qc => "20.00",
            Self::Ie => "15.00",
            Self::Hse => "10.00",
            Self::FiveS => "10.00",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum FormulaType {
    Percentage,
    TargetAchievement,
    DefectRate,
    Productivity,
    SkillBased,
    Threshold,
    WeightedAverage,
    HistoricalWeighted,
}

impl FormulaType {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Percentage => "percentage",
            Self::TargetAchievement => "target_achievement",
            Self::DefectRate => "defect_rate",
            Self::Productivity => "productivity",
            Self::SkillBased => "skill_based",
            Self::Threshold => "threshold",
            Self::WeightedAverage => "weighted_average",
            Self::HistoricalWeighted => "historical_weighted",
        }
    }

    pub fn from_db(v: &str) -> Option<Self> {
        match v.trim() {
            "percentage" => Some(Self::Percentage),
            "target_achievement" => Some(Self::TargetAchievement),
            "defect_rate" => Some(Self::DefectRate),
            "productivity" => Some(Self::Productivity),
            "skill_based" => Some(Self::SkillBased),
            "threshold" => Some(Self::Threshold),
            "weighted_average" => Some(Self::WeightedAverage),
            "historical_weighted" => Some(Self::HistoricalWeighted),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Percentage => "Persentase Capaian",
            Self::TargetAchievement => "Pencapaian Target",
            Self::DefectRate => "Pengurangan Poin Cacat / Defect",
            Self::Productivity => "Produktivitas Kerja (SMV)",
            Self::SkillBased => "Penilaian Keahlian (Grade A–D)",
            Self::Threshold => "Batas Standar / Penalti Bertingkat",
            Self::WeightedAverage => "Rata-rata Berbobot",
            Self::HistoricalWeighted => "Skor Historis Berbobot",
        }
    }
}

pub struct ProfilePayload {
    pub id: Option<i64>,
    pub code: String,
    pub name: String,
    pub department_id: Option<i64>,
    pub section_id: Option<i64>,
    pub position_id: Option<i64>,
    pub job_family: String,
    pub description: Option<String>,
    pub effective_date: NaiveDate,
    pub is_active: bool,
}

#[derive(Clone)]
pub struct SourceWeightInput {
    pub weight_pct: String,
    pub is_required: bool,
}

pub struct CreateIndicatorPayload {
    pub profile_id: i64,
    pub source_module: AssessmentSource,
    pub code: String,
    pub name: String,
    pub description: Option<String>,
    pub data_source: String,
    pub weight_pct: String,
    pub min_score: String,
    pub max_score: String,
    pub applicable_position_id: Option<i64>,
    pub effective_date: NaiveDate,
    pub is_active: bool,
    pub formula_type: FormulaType,
    pub formula_expression: String,
    pub parameters_json: Value,
    pub change_notes: String,
}

pub struct UpdateIndicatorPayload {
    pub name: String,
    pub description: Option<String>,
    pub data_source: String,
    pub weight_pct: String,
    pub min_score: String,
    pub max_score: String,
    pub applicable_position_id: Option<i64>,
    pub is_active: bool,
}

pub struct PublishFormulaPayload {
    pub formula_type: FormulaType,
    pub formula_expression: String,
    pub parameters_json: Value,
    pub effective_date: NaiveDate,
    pub change_notes: String,
}

#[derive(Debug, Serialize)]
pub struct ProfileSyncDetail {
    pub profile_code: String,
    pub status: &'static str,
    pub version_before: i32,
    pub version_after: i32,
    pub deactivated: Vec<String>,
    pub created: Vec<String>,
    pub updated: Vec<String>,
    pub formulas_published: Vec<String>,
}

#[derive(Debug, Serialize)]
pub struct ProfileSyncSummary {
    pub smv_enabled: bool,
    pub profiles_scanned: usize,
    pub profiles_updated: usize,
    pub profiles_skipped: usize,
    pub indicators_deactivated: usize,
    pub indicators_created: usize,
    pub indicators_updated: usize,
    pub formulas_published: usize,
    pub details: Vec<ProfileSyncDetail>,
}

const PRODUCTION_FLOOR_FAMILIES: [&str; 9] = [
    "cutting",
    "sewing",
    "finishing",
    "packing",
    "embroidery",
    "printing",
    "laundry",
    "sample_room",
    "ironing",
];

pub(crate) struct CanonicalSpec {
    pub(crate) source: AssessmentSource,
    pub(crate) code: &'static str,
    pub(crate) name: &'static str,
    pub(crate) weight_e2: i128,
    pub(crate) formula_type: FormulaType,
    pub(crate) formula_expression: &'static str,
    pub(crate) parameters_json: &'static str,
    pub(crate) description: &'static str,
    pub(crate) data_source: &'static str,
}

pub(crate) fn canonical_specs(source: AssessmentSource, smv_enabled: bool) -> Vec<CanonicalSpec> {
    match (source, smv_enabled) {
        (AssessmentSource::Production, false) => vec![
            CanonicalSpec {
                source,
                code: "PROD-TGT",
                name: "Pencapaian Target Produksi Line",
                weight_e2: 4500,
                formula_type: FormulaType::TargetAchievement,
                formula_expression: "min(cap_max, (total_line_actual_output / total_line_target_output) * 100)",
                parameters_json: r#"{"cap_max":100}"#,
                description: "Pencapaian output aktual Line (pcs) terhadap target harian Line pada hari hadir operator.",
                data_source: "line_production_records + attendance_records",
            },
            CanonicalSpec {
                source,
                code: "PROD-PRD",
                name: "Produktivitas Manpower Line",
                weight_e2: 3500,
                formula_type: FormulaType::Productivity,
                formula_expression: "min(cap_max, avg_daily_manpower_productivity_pct)",
                parameters_json: r#"{"cap_max":100}"#,
                description: "Produktivitas manpower Line (output per orang-jam aktual dibanding standar target Line pada hari hadir).",
                data_source: "line_production_records + attendance_records",
            },
            CanonicalSpec {
                source,
                code: "PROD-CST",
                name: "Konsistensi Pencapaian Target Line",
                weight_e2: 2000,
                formula_type: FormulaType::Percentage,
                formula_expression: "(achieved_target_days / active_attended_line_days) * 100",
                parameters_json: r#"{"consistency_threshold_pct":95}"#,
                description: "Konsistensi pencapaian target harian Line (persentase hari hadir saat Line mencapai >= 95% target harian).",
                data_source: "line_production_records + attendance_records",
            },
        ],
        (AssessmentSource::Production, true) => vec![
            CanonicalSpec {
                source,
                code: "PROD-TGT",
                name: "Pencapaian Target Produksi",
                weight_e2: 4500,
                formula_type: FormulaType::TargetAchievement,
                formula_expression: "min(cap_max, (earned_standard_minutes / target_standard_minutes) * 100)",
                parameters_json: r#"{"cap_max":100}"#,
                description: "Pencapaian output aktual (Earned SMV) terhadap target jam kerja aktual tanpa pengurangan downtime manual.",
                data_source: "production_records + working_hours",
            },
            CanonicalSpec {
                source,
                code: "PROD-PRD",
                name: "Produktivitas Kerja Aktual (SMV)",
                weight_e2: 3500,
                formula_type: FormulaType::Productivity,
                formula_expression: "min(cap_max, (earned_standard_minutes / actual_working_minutes) * 100)",
                parameters_json: r#"{"cap_max":100}"#,
                description: "Produktivitas kerja aktual (Earned SMV dibagi Actual Working Minutes efektif + lembur).",
                data_source: "production_records + working_hours",
            },
            CanonicalSpec {
                source,
                code: "PROD-RWK",
                name: "Kualitas Output / Rework Produksi",
                weight_e2: 2000,
                formula_type: FormulaType::DefectRate,
                formula_expression: "max(0, 100 - ((rework_qty / actual_output) * 100 * penalty_multiplier))",
                parameters_json: r#"{"penalty_multiplier":8}"#,
                description: "Kualitas output produksi berdasarkan rasio rework terhadap output aktual.",
                data_source: "production_records",
            },
        ],
        (AssessmentSource::Qc, false) => vec![
            CanonicalSpec {
                source,
                code: "QC-DEF",
                name: "Persentase Defect Aktual Line",
                weight_e2: 5000,
                formula_type: FormulaType::DefectRate,
                formula_expression: "max(0, 100 - ((line_actual_defect_qty / line_total_inspected_qty) * 100 * penalty_multiplier))",
                parameters_json: r#"{"penalty_multiplier":12}"#,
                description: "Persentase defect aktual Line murni dari inspeksi Tim QC pada hari hadir operator (tanpa atribusi dugaan).",
                data_source: "line_qc_inspections + attendance_records",
            },
            CanonicalSpec {
                source,
                code: "QC-FPY",
                name: "First Pass Yield Aktual Line",
                weight_e2: 3000,
                formula_type: FormulaType::Percentage,
                formula_expression: "((line_total_inspected_qty - line_actual_defect_qty) / line_total_inspected_qty) * 100",
                parameters_json: "[]",
                description: "Persentase produk Line lolos inspeksi QC pertama kali (First Pass Yield) pada hari hadir operator.",
                data_source: "line_qc_inspections + attendance_records",
            },
            CanonicalSpec {
                source,
                code: "QC-RWK",
                name: "Persentase Rework Aktual Line",
                weight_e2: 2000,
                formula_type: FormulaType::DefectRate,
                formula_expression: "max(0, 100 - ((line_actual_rework_qty / line_total_inspected_qty) * 100 * penalty_multiplier))",
                parameters_json: r#"{"penalty_multiplier":10}"#,
                description: "Persentase rework aktual Line dari total produk diperiksa Tim QC pada hari hadir operator.",
                data_source: "line_qc_inspections + attendance_records",
            },
        ],
        (AssessmentSource::Qc, true) => vec![
            CanonicalSpec {
                source,
                code: "QC-DEF",
                name: "Persentase Defect Aktual",
                weight_e2: 5000,
                formula_type: FormulaType::DefectRate,
                formula_expression: "max(0, 100 - ((actual_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))",
                parameters_json: r#"{"penalty_multiplier":12}"#,
                description: "Persentase defect aktual berdasarkan hasil inspeksi QC tanpa atribusi dugaan penyebab.",
                data_source: "qc_inspections + defect_records",
            },
            CanonicalSpec {
                source,
                code: "QC-FPY",
                name: "First Pass Yield Aktual",
                weight_e2: 3000,
                formula_type: FormulaType::Percentage,
                formula_expression: "((total_inspected_qty - actual_defect_qty) / total_inspected_qty) * 100",
                parameters_json: "[]",
                description: "Persentase produk lolos inspeksi QC pertama kali berdasarkan hasil inspeksi aktual.",
                data_source: "qc_inspections",
            },
            CanonicalSpec {
                source,
                code: "QC-RWK",
                name: "Persentase Rework Aktual",
                weight_e2: 2000,
                formula_type: FormulaType::DefectRate,
                formula_expression: "max(0, 100 - ((actual_rework_qty / total_inspected_qty) * 100 * penalty_multiplier))",
                parameters_json: r#"{"penalty_multiplier":10}"#,
                description: "Persentase rework aktual dari total produk terinspeksi QC.",
                data_source: "rework_records + qc_inspections",
            },
        ],
        (AssessmentSource::Ie, _) => vec![
            CanonicalSpec {
                source,
                code: "IE-SKL",
                name: "Standar Kompetensi (Skill Matrix A–D)",
                weight_e2: 4000,
                formula_type: FormulaType::SkillBased,
                formula_expression: "avg(verified_skill_scores_A_to_D)",
                parameters_json: r#"{"scale":{"A":100,"B":75,"C":50,"D":25}}"#,
                description: "Rata-rata kompetensi terverifikasi berkala skala baku A (100), B (75), C (50), D (25) pada tanggal akhir periode.",
                data_source: "employee_skills + skill_assessments",
            },
            CanonicalSpec {
                source,
                code: "IE-MCH",
                name: "Penguasaan Mesin",
                weight_e2: 3000,
                formula_type: FormulaType::SkillBased,
                formula_expression: "avg(verified_machine_skill_scores)",
                parameters_json: "[]",
                description: "Rata-rata kompetensi penguasaan mesin terverifikasi (fallback ke IE-SKL bila belum ada kategori mesin khusus).",
                data_source: "employee_skills + skill_assessments",
            },
            CanonicalSpec {
                source,
                code: "IE-OPR",
                name: "Penguasaan Operasi / Pekerjaan",
                weight_e2: 3000,
                formula_type: FormulaType::SkillBased,
                formula_expression: "avg(verified_operation_skill_scores)",
                parameters_json: "[]",
                description: "Rata-rata kompetensi penguasaan operasi pekerjaan terverifikasi (fallback ke IE-SKL bila belum ada kategori operasi khusus).",
                data_source: "employee_skills + skill_assessments",
            },
        ],
        (AssessmentSource::Hse, _) => vec![
            CanonicalSpec {
                source,
                code: "HSE-PPE",
                name: "Penggunaan APD (PPE)",
                weight_e2: 3000,
                formula_type: FormulaType::Percentage,
                formula_expression: "(ppe_compliant_checks / total_individual_checks) * 100",
                parameters_json: "[]",
                description: "Kepatuhan penggunaan APD wajib sesuai risiko area kerja pada inspeksi K3 individu.",
                data_source: "safety_inspections (individual)",
            },
            CanonicalSpec {
                source,
                code: "HSE-SOP",
                name: "Kepatuhan SOP Keselamatan",
                weight_e2: 2500,
                formula_type: FormulaType::Percentage,
                formula_expression: "(safety_sop_compliant_checks / total_individual_checks) * 100",
                parameters_json: "[]",
                description: "Kepatuhan prosedur keselamatan kerja operasional mesin & alat pada inspeksi K3 individu.",
                data_source: "safety_inspections (individual)",
            },
            CanonicalSpec {
                source,
                code: "HSE-CHK",
                name: "Checklist Keselamatan Kerja (6 Item)",
                weight_e2: 2500,
                formula_type: FormulaType::Percentage,
                formula_expression: "avg(six_item_checklist_compliance_score)",
                parameters_json: "[]",
                description: "Rata-rata pemenuhan seluruh 6 item checklist keselamatan kerja terverifikasi.",
                data_source: "safety_inspections.checklist_results (6 items)",
            },
            CanonicalSpec {
                source,
                code: "HSE-VIO",
                name: "Pelanggaran K3 Terverifikasi",
                weight_e2: 2000,
                formula_type: FormulaType::Threshold,
                formula_expression: "max(0, 100 - sum(verified_safety_violation_penalties))",
                parameters_json: r#"{"minor":10,"major":25,"critical":50}"#,
                description: "Catatan pelanggaran keselamatan kerja terverifikasi pada periode berjalan.",
                data_source: "safety_violations (status=verified)",
            },
        ],
        (AssessmentSource::FiveS, _) => vec![
            CanonicalSpec {
                source,
                code: "5R-RINGKAS",
                name: "Ringkas (Seiri)",
                weight_e2: 2000,
                formula_type: FormulaType::Percentage,
                formula_expression: "avg(seiri_score)",
                parameters_json: "[]",
                description: "Pemilahan barang perlu dan tidak perlu di area kerja individu (4 item checklist objektif).",
                data_source: "five_s_audits (attribution=individual)",
            },
            CanonicalSpec {
                source,
                code: "5R-RAPI",
                name: "Rapi (Seiton)",
                weight_e2: 2000,
                formula_type: FormulaType::Percentage,
                formula_expression: "avg(seiton_score)",
                parameters_json: "[]",
                description: "Penataan alat kerja & komponen sesuai tempat dan label standar (4 item checklist objektif).",
                data_source: "five_s_audits (attribution=individual)",
            },
            CanonicalSpec {
                source,
                code: "5R-RESIK",
                name: "Resik (Seiso)",
                weight_e2: 2000,
                formula_type: FormulaType::Percentage,
                formula_expression: "avg(seiso_score)",
                parameters_json: "[]",
                description: "Kebersihan mesin, meja kerja, dan lingkungan stasiun kerja (4 item checklist objektif).",
                data_source: "five_s_audits (attribution=individual)",
            },
            CanonicalSpec {
                source,
                code: "5R-RAWAT",
                name: "Rawat (Seiketsu)",
                weight_e2: 2000,
                formula_type: FormulaType::Percentage,
                formula_expression: "avg(seiketsu_score)",
                parameters_json: "[]",
                description: "Konsistensi standar visual 5R dan pemeliharaan kebersihan harian (4 item checklist objektif).",
                data_source: "five_s_audits (attribution=individual)",
            },
            CanonicalSpec {
                source,
                code: "5R-RAJIN",
                name: "Rajin (Shitsuke)",
                weight_e2: 2000,
                formula_type: FormulaType::Percentage,
                formula_expression: "avg(shitsuke_score)",
                parameters_json: "[]",
                description: "Kedisiplinan menjalankan budaya 5R sesuai checklist audit (4 item checklist objektif).",
                data_source: "five_s_audits (attribution=individual)",
            },
        ],
        (AssessmentSource::Hrd, _) => Vec::new(),
    }
}

pub(crate) fn canonical_hrd_specs() -> Vec<CanonicalSpec> {
    let source = AssessmentSource::Hrd;
    vec![
        CanonicalSpec {
            source,
            code: "HRD-ATT",
            name: "Kehadiran",
            weight_e2: 4000,
            formula_type: FormulaType::Percentage,
            formula_expression: "min(progressive_alpha_score, (non_alpha_days / scheduled_working_days) * 100)",
            parameters_json: r#"{"cap_max":100}"#,
            description: "Tingkat kehadiran kerja dari absensi fingerprint & izin/cuti sah, dengan penalti progresif untuk hari mangkir (Alpha).",
            data_source: "attendance_records + leave_records",
        },
        CanonicalSpec {
            source,
            code: "HRD-PNC",
            name: "Ketepatan Waktu",
            weight_e2: 2000,
            formula_type: FormulaType::Percentage,
            formula_expression: "(on_time_days / required_non_excused_days) * 100",
            parameters_json: r#"{"grace_minutes":5}"#,
            description: "Persentase hari hadir tepat waktu sesuai jadwal shift berdasarkan jam scan masuk fingerprint.",
            data_source: "attendance_records + attendance_schedules",
        },
        CanonicalSpec {
            source,
            code: "HRD-DSP",
            name: "Catatan Disiplin (SP)",
            weight_e2: 2000,
            formula_type: FormulaType::Threshold,
            formula_expression: "max(0, 100 - sum(disciplinary_penalties))",
            parameters_json: r#"{"sp1_penalty":15,"sp2_penalty":30,"sp3_penalty":50}"#,
            description: "Skor kedisiplinan berdasarkan catatan Surat Peringatan (SP1/SP2/SP3) atau pembinaan resmi yang tercatat.",
            data_source: "disciplinary_records (status=active)",
        },
        CanonicalSpec {
            source,
            code: "HRD-WHC",
            name: "Kepatuhan Jam Kerja",
            weight_e2: 1000,
            formula_type: FormulaType::Percentage,
            formula_expression: "(compliant_worked_minutes / expected_attended_minutes) * 100",
            parameters_json: r#"{"cap_max":100}"#,
            description: "Kepatuhan pemenuhan total jam kerja efektif harian sesuai jadwal shift (pengurangan hanya dari keterlambatan masuk, tanpa penalti pulang cepat).",
            data_source: "attendance_records + working_hours",
        },
        CanonicalSpec {
            source,
            code: "HRD-TRN",
            name: "Pelatihan (Tambahan)",
            weight_e2: 1000,
            formula_type: FormulaType::Percentage,
            formula_expression: "weighted_training_tier_score (baseline 0 if no training)",
            parameters_json: r#"{"certification_score":100,"mandatory_score":80,"routine_score":60,"certification_weight":3,"mandatory_weight":2,"routine_weight":1}"#,
            description: "Nilai tambahan dari keikutsertaan & kelulusan pelatihan karyawan (dimulai dari 0 jika belum pernah mengikuti pelatihan).",
            data_source: "training_records",
        },
    ]
}

pub fn assert_formula_expression_safe(expr: &str) -> laravel::Result<String> {
    let trimmed = expr.trim();
    if trimmed.is_empty() {
        invalid!(formula_expression => "Ekspresi formula wajib diisi.");
    }
    let lower = trimmed.to_lowercase();
    let forbidden_tokens = ["<?", "$", ";", "`"];
    if forbidden_tokens.iter().any(|t| lower.contains(t)) {
        invalid!(formula_expression => "Ekspresi formula mengandung token atau perintah yang tidak diizinkan demi keamanan.");
    }
    let forbidden_words = [
        "eval",
        "exec",
        "system",
        "shell_exec",
        "passthru",
        "popen",
        "proc_open",
        "phpinfo",
        "unlink",
        "file_get_contents",
    ];
    for word in forbidden_words {
        if contains_word(&lower, word) {
            invalid!(formula_expression => "Ekspresi formula mengandung token atau perintah yang tidak diizinkan demi keamanan.");
        }
    }
    Ok(trimmed.to_string())
}

fn contains_word(haystack: &str, needle: &str) -> bool {
    let mut start = 0;
    while let Some(pos) = haystack[start..].find(needle) {
        let abs = start + pos;
        let before_ok = abs == 0
            || !haystack[..abs]
                .chars()
                .next_back()
                .is_some_and(|c| c.is_ascii_alphanumeric() || c == '_');
        let after_idx = abs + needle.len();
        let after_ok = after_idx >= haystack.len()
            || !haystack[after_idx..]
                .chars()
                .next()
                .is_some_and(|c| c.is_ascii_alphanumeric() || c == '_');
        if before_ok && after_ok {
            return true;
        }
        start = abs + needle.len();
    }
    false
}

/// Validate that all 6 source weights are in `[0.00, 100.00]` and sum to EXACTLY `100.00%`.
fn validate_weight_sum(
    weights: &HashMap<AssessmentSource, SourceWeightInput>,
) -> laravel::Result<Vec<(AssessmentSource, i128, bool)>> {
    let mut sum_e2: i128 = 0;
    let mut normalized = Vec::with_capacity(6);

    for src in AssessmentSource::ALL {
        let raw_str = weights.get(&src).map(|w| w.weight_pct.trim()).unwrap_or("0.00");
        let Some(val_e2) = try_parse_e2(raw_str) else {
            invalid!(weights => format!("Bobot sumber {} harus berupa angka desimal valid.", src.short_label()));
        };
        if !(0..=10_000).contains(&val_e2) {
            invalid!(weights => format!("Bobot sumber {} harus antara 0% sampai 100%.", src.short_label()));
        }
        let is_req = val_e2 > 0 && weights.get(&src).map(|w| w.is_required).unwrap_or(true);
        sum_e2 += val_e2;
        normalized.push((src, val_e2, is_req));
    }

    if sum_e2 != 10_000 {
        let sum_str = format_e2(sum_e2);
        invalid!(weights => format!("Total bobot seluruh sumber penilaian harus tepat 100.00% (saat ini: {sum_str}%)."));
    }

    Ok(normalized)
}

async fn validate_profile_org_fks(
    department_id: Option<i64>,
    section_id: Option<i64>,
    position_id: Option<i64>,
) -> laravel::Result<()> {
    if let Some(did) = department_id {
        let ok: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {did}")
            .scalar()
            .await?
            .unwrap_or(0);
        if ok == 0 {
            invalid!(department_id => "Departemen yang dipilih tidak ditemukan.");
        }
    }
    if let Some(sid) = section_id {
        let ok: i64 = db::query!("SELECT COUNT(*) FROM sections WHERE id = {sid}")
            .scalar()
            .await?
            .unwrap_or(0);
        if ok == 0 {
            invalid!(section_id => "Seksi yang dipilih tidak ditemukan.");
        }
    }
    if let Some(pos_id) = position_id {
        let ok: i64 = db::query!("SELECT COUNT(*) FROM positions WHERE id = {pos_id}")
            .scalar()
            .await?
            .unwrap_or(0);
        if ok == 0 {
            invalid!(position_id => "Jabatan yang dipilih tidak ditemukan.");
        }
    }
    Ok(())
}

pub async fn save_profile(
    payload: ProfilePayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let code = payload.code.trim().to_uppercase();
    let name = payload.name.trim().to_string();
    let job_family = payload.job_family.trim().to_lowercase();
    let desc = payload
        .description
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let eff_str = payload.effective_date.format("%Y-%m-%d").to_string();
    let exclude_id = payload.id.unwrap_or(-1);

    validate_profile_org_fks(payload.department_id, payload.section_id, payload.position_id).await?;

    let dup: i64 =
        db::query!("SELECT COUNT(*) FROM assessment_profiles WHERE UPPER(code) = {code} AND id <> {exclude_id}")
            .scalar()
            .await?
            .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode profil KPI sudah terdaftar.");
    }

    let (old_vals, profile_id, action) = if let Some(pid) = payload.id {
        let existing = db::query!(
            "SELECT code, name, department_id, section_id, position_id, job_family, description,
                    TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_date, is_active
             FROM assessment_profiles WHERE id = {pid} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let old = json!({
            "code": existing.try_get::<String>("code")?,
            "name": existing.try_get::<String>("name")?,
            "department_id": existing.try_get::<Option<i64>>("department_id")?,
            "section_id": existing.try_get::<Option<i64>>("section_id")?,
            "position_id": existing.try_get::<Option<i64>>("position_id")?,
            "job_family": existing.try_get::<String>("job_family")?,
            "description": existing.try_get::<Option<String>>("description")?,
            "effective_date": existing.try_get::<String>("eff_date")?,
            "is_active": existing.try_get::<bool>("is_active")?,
        });

        let dept_id = payload.department_id;
        let sec_id = payload.section_id;
        let pos_id = payload.position_id;
        let is_active = payload.is_active;

        db::query!(
            "UPDATE assessment_profiles
             SET code = {code}, name = {name}, department_id = {dept_id}, section_id = {sec_id},
                 position_id = {pos_id}, job_family = {job_family}, description = {desc},
                 effective_date = CAST({eff_str} AS date),
                 is_active = {is_active}, updated_by = {actor_id}, updated_at = NOW()
             WHERE id = {pid}"
        )
        .update()
        .await?;

        (Some(old), pid, "kpi_profile_updated")
    } else {
        let dept_id = payload.department_id;
        let sec_id = payload.section_id;
        let pos_id = payload.position_id;
        let is_active = payload.is_active;

        let new_id = db::transaction(async move |tx| {
            let row = db::query!(
                tx,
                "INSERT INTO assessment_profiles
                    (code, name, department_id, section_id, position_id, job_family, description, effective_date, version, is_active, created_by, updated_by, created_at, updated_at)
                 VALUES
                    ({code}, {name}, {dept_id}, {sec_id}, {pos_id}, {job_family}, {desc}, CAST({eff_str} AS date), 1, {is_active}, {actor_id}, {actor_id}, NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("insert profile id");
            let pid: i64 = row.try_get("id")?;

            // Create initial default version 1 source weights summing to 100.00%
            for src in AssessmentSource::ALL {
                let s_str = src.as_str();
                let w_str = src.default_weight();
                db::query!(
                    tx,
                    "INSERT INTO assessment_weights
                        (assessment_profile_id, source_module, weight_pct, is_required, version, effective_date, is_active, change_notes, created_by, created_at, updated_at)
                     VALUES
                        ({pid}, {s_str}, CAST({w_str} AS numeric(6,2)), true, 1, CAST({eff_str} AS date), true, 'Konfigurasi bobot awal profil KPI.', {actor_id}, NOW(), NOW())"
                )
                .insert()
                .await?;
            }

            Ok(pid)
        })
        .await?;

        (None, new_id, "kpi_profile_created")
    };

    let new_vals = json!({
        "code": payload.code.trim().to_uppercase(),
        "name": payload.name.trim(),
        "department_id": payload.department_id,
        "section_id": payload.section_id,
        "position_id": payload.position_id,
        "job_family": payload.job_family.trim().to_lowercase(),
        "effective_date": payload.effective_date.format("%Y-%m-%d").to_string(),
        "is_active": payload.is_active,
    });

    audit::record(
        actor_id,
        action,
        AUDITABLE_PROFILE,
        Some(profile_id),
        old_vals.as_ref(),
        Some(&new_vals),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(profile_id)
}

/// Publish a new versioned set of Assessment Source Weights without mutating historical versions
/// (matches PostgreSQL `trg_guard_assessment_weights`).
pub async fn update_source_weights(
    profile_id: i64,
    weights: &HashMap<AssessmentSource, SourceWeightInput>,
    effective_date: NaiveDate,
    change_notes: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i32> {
    let normalized = validate_weight_sum(weights)?;
    let eff_str = effective_date.format("%Y-%m-%d").to_string();
    let notes = change_notes.trim().to_string();

    let (old_summary, new_summary, next_version) = db::transaction(async move |tx| {
        // Serialize concurrent weight publications on the parent profile row so READ COMMITTED
        // transactions can never leave two active versions (200% active weights).
        let locked_profile = db::query!(
            tx,
            "SELECT id FROM assessment_profiles WHERE id = {profile_id} FOR UPDATE"
        )
        .select_one()
        .await?;
        if locked_profile.is_none() {
            return Err(laravel::abort(404));
        }

        let active_rows = db::query!(
            tx,
            "SELECT id, source_module, CAST(weight_pct AS text) AS w_text, is_required, version
             FROM assessment_weights
             WHERE assessment_profile_id = {profile_id} AND is_active = true
             FOR UPDATE"
        )
        .select()
        .await?;

        let mut old_map = serde_json::Map::new();
        for row in &active_rows {
            let src: String = row.try_get("source_module")?;
            let w_text: String = row.try_get("w_text")?;
            let req: bool = row.try_get("is_required")?;
            let ver: i32 = row.try_get("version")?;
            old_map.insert(
                src,
                json!({
                    "weight_pct": format_e2(parse_e2(&w_text)),
                    "is_required": req,
                    "version": ver,
                }),
            );
        }

        let max_ver: i32 = db::query!(
            tx,
            "SELECT COALESCE(MAX(version), 0) FROM assessment_weights WHERE assessment_profile_id = {profile_id}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        let next_ver = max_ver + 1;

        // Unconditionally flip any active rows TRUE -> FALSE (never deletes or modifies historical weight values)
        db::query!(
            tx,
            "UPDATE assessment_weights
             SET is_active = false, updated_at = NOW()
             WHERE assessment_profile_id = {profile_id} AND is_active = true"
        )
        .update()
        .await?;

        let mut new_map = serde_json::Map::new();
        for (src, w_e2, is_req) in &normalized {
            let src_str = src.as_str();
            let w_str = format_e2(*w_e2);
            db::query!(
                tx,
                "INSERT INTO assessment_weights
                    (assessment_profile_id, source_module, weight_pct, is_required, version, effective_date, is_active, change_notes, created_by, created_at, updated_at)
                 VALUES
                    ({profile_id}, {src_str}, CAST({w_str} AS numeric(6,2)), {is_req}, {next_ver}, CAST({eff_str} AS date), true, {notes}, {actor_id}, NOW(), NOW())"
            )
            .insert()
            .await?;

            new_map.insert(
                src_str.to_string(),
                json!({
                    "weight_pct": w_str,
                    "is_required": *is_req,
                    "version": next_ver,
                }),
            );
        }

        db::query!(
            tx,
            "UPDATE assessment_profiles SET version = version + 1, updated_by = {actor_id}, updated_at = NOW() WHERE id = {profile_id}"
        )
        .update()
        .await?;

        Ok((Value::Object(old_map), Value::Object(new_map), next_ver))
    })
    .await?;

    let audit_new = json!({
        "effective_date": effective_date.format("%Y-%m-%d").to_string(),
        "version": next_version,
        "weights": new_summary,
    });

    audit::record(
        actor_id,
        "kpi_weights_version_published",
        AUDITABLE_PROFILE,
        Some(profile_id),
        Some(&old_summary),
        Some(&audit_new),
        Some(change_notes.trim()),
        None,
        request,
    )
    .await?;

    Ok(next_version)
}

pub async fn create_indicator(
    payload: CreateIndicatorPayload,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let Some(min_e2) = try_parse_e2(&payload.min_score) else {
        invalid!(min_score => "Skor minimum harus berupa angka desimal valid.");
    };
    let Some(max_e2) = try_parse_e2(&payload.max_score) else {
        invalid!(max_score => "Skor maksimum harus berupa angka desimal valid.");
    };
    let Some(weight_e2) = try_parse_e2(&payload.weight_pct) else {
        invalid!(weight_pct => "Bobot indikator harus berupa angka desimal valid.");
    };

    if !(0..=100_000).contains(&min_e2) {
        invalid!(min_score => "Skor minimum harus berada di antara 0.00 hingga 1000.00.");
    }
    if !(0..=100_000).contains(&max_e2) || min_e2 >= max_e2 {
        invalid!(max_score => "Skor maksimum harus lebih besar dari skor minimum dan maksimal 1000.00.");
    }
    if !(1..=10_000).contains(&weight_e2) {
        invalid!(weight_pct => "Bobot indikator harus berada di antara 0.01% hingga 100.00%.");
    }

    if let Some(pos_id) = payload.applicable_position_id {
        let ok: i64 = db::query!("SELECT COUNT(*) FROM positions WHERE id = {pos_id}")
            .scalar()
            .await?
            .unwrap_or(0);
        if ok == 0 {
            invalid!(applicable_position_id => "Jabatan berlaku yang dipilih tidak ditemukan.");
        }
    }

    let safe_expr = assert_formula_expression_safe(&payload.formula_expression)?;
    let code = payload.code.trim().to_uppercase();
    let profile_id = payload.profile_id;

    let dup: i64 = db::query!(
        "SELECT COUNT(*) FROM assessment_indicators WHERE assessment_profile_id = {profile_id} AND UPPER(code) = {code}"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode indikator sudah ada pada profil ini.");
    }

    let min_str = format_e2(min_e2);
    let max_str = format_e2(max_e2);
    let weight_str = format_e2(weight_e2);
    let src_str = payload.source_module.as_str();
    let name = payload.name.trim().to_string();
    let desc = payload
        .description
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let data_source = payload.data_source.trim().to_string();
    let app_pos_id = payload.applicable_position_id;
    let eff_str = payload.effective_date.format("%Y-%m-%d").to_string();
    let is_active = payload.is_active;
    let ftype_str = payload.formula_type.as_str();
    let params_str = payload.parameters_json.to_string();
    let change_notes = if payload.change_notes.trim().is_empty() {
        "Inisialisasi formula standar versi 1.".to_string()
    } else {
        payload.change_notes.trim().to_string()
    };

    let audit_snapshot = json!({
        "code": code,
        "name": name,
        "source_module": src_str,
        "data_source": data_source,
        "weight_pct": weight_str,
        "min_score": min_str,
        "max_score": max_str,
        "effective_date": eff_str,
        "formula_v1": {
            "formula_type": ftype_str,
            "formula_expression": safe_expr,
            "parameters_json": payload.parameters_json,
        }
    });

    let ind_id = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "INSERT INTO assessment_indicators
                (assessment_profile_id, source_module, code, name, description, data_source, weight_pct, min_score, max_score, applicable_position_id, effective_date, version, is_active, created_by, updated_by, created_at, updated_at)
             VALUES
                ({profile_id}, {src_str}, {code}, {name}, {desc}, {data_source}, CAST({weight_str} AS numeric(6,2)), CAST({min_str} AS numeric(6,2)), CAST({max_str} AS numeric(6,2)), {app_pos_id}, CAST({eff_str} AS date), 1, {is_active}, {actor_id}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert indicator id");
        let ind_id: i64 = row.try_get("id")?;

        db::query!(
            tx,
            "INSERT INTO assessment_formulas
                (assessment_indicator_id, formula_type, formula_expression, parameters_json, version, effective_date, is_current, change_notes, created_by, created_at, updated_at)
             VALUES
                ({ind_id}, {ftype_str}, {safe_expr}, CAST({params_str} AS jsonb), 1, CAST({eff_str} AS date), true, {change_notes}, {actor_id}, NOW(), NOW())"
        )
        .insert()
        .await?;

        Ok(ind_id)
    })
    .await?;

    audit::record(
        actor_id,
        "kpi_indicator_created",
        AUDITABLE_INDICATOR,
        Some(ind_id),
        None,
        Some(&audit_snapshot),
        Some("Penambahan indikator KPI dan formula awal v1"),
        None,
        request,
    )
    .await?;

    Ok(ind_id)
}

pub async fn update_indicator_metadata(
    indicator_id: i64,
    payload: UpdateIndicatorPayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let Some(min_e2) = try_parse_e2(&payload.min_score) else {
        invalid!(min_score => "Skor minimum harus berupa angka desimal valid.");
    };
    let Some(max_e2) = try_parse_e2(&payload.max_score) else {
        invalid!(max_score => "Skor maksimum harus berupa angka desimal valid.");
    };
    let Some(weight_e2) = try_parse_e2(&payload.weight_pct) else {
        invalid!(weight_pct => "Bobot indikator harus berupa angka desimal valid.");
    };

    if !(0..=100_000).contains(&min_e2) {
        invalid!(min_score => "Skor minimum harus berada di antara 0.00 hingga 1000.00.");
    }
    if !(0..=100_000).contains(&max_e2) || min_e2 >= max_e2 {
        invalid!(max_score => "Skor maksimum harus lebih besar dari skor minimum dan maksimal 1000.00.");
    }
    if !(1..=10_000).contains(&weight_e2) {
        invalid!(weight_pct => "Bobot indikator harus berada di antara 0.01% hingga 100.00%.");
    }

    if let Some(pos_id) = payload.applicable_position_id {
        let ok: i64 = db::query!("SELECT COUNT(*) FROM positions WHERE id = {pos_id}")
            .scalar()
            .await?
            .unwrap_or(0);
        if ok == 0 {
            invalid!(applicable_position_id => "Jabatan berlaku yang dipilih tidak ditemukan.");
        }
    }

    let existing = db::query!(
        "SELECT name, description, data_source, CAST(weight_pct AS text) AS w,
                CAST(min_score AS text) AS min_s, CAST(max_score AS text) AS max_s,
                applicable_position_id, is_active
         FROM assessment_indicators WHERE id = {indicator_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let old_vals = json!({
        "name": existing.try_get::<String>("name")?,
        "description": existing.try_get::<Option<String>>("description")?,
        "data_source": existing.try_get::<String>("data_source")?,
        "weight_pct": existing.try_get::<String>("w")?,
        "min_score": existing.try_get::<String>("min_s")?,
        "max_score": existing.try_get::<String>("max_s")?,
        "applicable_position_id": existing.try_get::<Option<i64>>("applicable_position_id")?,
        "is_active": existing.try_get::<bool>("is_active")?,
    });

    let min_str = format_e2(min_e2);
    let max_str = format_e2(max_e2);
    let weight_str = format_e2(weight_e2);
    let name = payload.name.trim().to_string();
    let desc = payload
        .description
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let data_source = payload.data_source.trim().to_string();
    let app_pos_id = payload.applicable_position_id;
    let is_active = payload.is_active;

    db::query!(
        "UPDATE assessment_indicators
         SET name = {name}, description = {desc}, data_source = {data_source},
             weight_pct = CAST({weight_str} AS numeric(6,2)),
             min_score = CAST({min_str} AS numeric(6,2)),
             max_score = CAST({max_str} AS numeric(6,2)),
             applicable_position_id = {app_pos_id},
             is_active = {is_active},
             updated_by = {actor_id},
             updated_at = NOW()
         WHERE id = {indicator_id}"
    )
    .update()
    .await?;

    let new_vals = json!({
        "name": name,
        "description": desc,
        "data_source": data_source,
        "weight_pct": weight_str,
        "min_score": min_str,
        "max_score": max_str,
        "applicable_position_id": app_pos_id,
        "is_active": is_active,
    });

    audit::record(
        actor_id,
        "kpi_indicator_updated",
        AUDITABLE_INDICATOR,
        Some(indicator_id),
        Some(&old_vals),
        Some(&new_vals),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(())
}

/// Publish a new immutable version of an indicator's formula (matches PostgreSQL `trg_guard_assessment_formulas`).
pub async fn publish_formula_version(
    indicator_id: i64,
    payload: PublishFormulaPayload,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i32> {
    let safe_expr = assert_formula_expression_safe(&payload.formula_expression)?;
    let eff_date = payload.effective_date;
    let eff_str = eff_date.format("%Y-%m-%d").to_string();
    let ftype_str = payload.formula_type.as_str();
    let params_str = payload.parameters_json.to_string();
    let params_clone = payload.parameters_json.clone();
    let change_notes = payload.change_notes.trim().to_string();

    let (formula_id, next_ver, old_snapshot) = db::transaction(async move |tx| {
        // Lock parent indicator row so concurrent formula publishes serialize cleanly.
        let locked_ind = db::query!(
            tx,
            "SELECT id FROM assessment_indicators WHERE id = {indicator_id} FOR UPDATE"
        )
        .select_one()
        .await?;
        if locked_ind.is_none() {
            return Err(laravel::abort(404));
        }

        let curr_row = db::query!(
            tx,
            "SELECT id, version, formula_type, formula_expression, parameters_json, TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff
             FROM assessment_formulas
             WHERE assessment_indicator_id = {indicator_id} AND is_current = true
             ORDER BY version DESC
             LIMIT 1
             FOR UPDATE"
        )
        .select_one()
        .await?;

        let old_snap = if let Some(ref cur) = curr_row {
            let cur_eff_str: String = cur.try_get("eff")?;
            if let Ok(cur_eff) = NaiveDate::parse_from_str(&cur_eff_str, "%Y-%m-%d")
                && eff_date < cur_eff
            {
                invalid!(
                    effective_date => format!(
                        "Tanggal efektif formula baru ({}) tidak boleh lebih awal dari versi aktif saat ini ({}) agar histori periode lalu tidak terganggu.",
                        eff_date.format("%d/%m/%Y"),
                        cur_eff.format("%d/%m/%Y")
                    )
                );
            }
            Some(json!({
                "version": cur.try_get::<i32>("version")?,
                "formula_type": cur.try_get::<String>("formula_type")?,
                "formula_expression": cur.try_get::<String>("formula_expression")?,
                "effective_date": cur_eff_str,
            }))
        } else {
            None
        };

        // Unconditionally flip any current formula TRUE -> FALSE (immutable trigger safe!)
        db::query!(
            tx,
            "UPDATE assessment_formulas
             SET is_current = false, updated_at = NOW()
             WHERE assessment_indicator_id = {indicator_id} AND is_current = true"
        )
        .update()
        .await?;

        let max_ver: i32 = db::query!(
            tx,
            "SELECT COALESCE(MAX(version), 0) FROM assessment_formulas WHERE assessment_indicator_id = {indicator_id}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        let next_ver = max_ver + 1;

        let inserted = db::query!(
            tx,
            "INSERT INTO assessment_formulas
                (assessment_indicator_id, formula_type, formula_expression, parameters_json, version, effective_date, is_current, change_notes, created_by, created_at, updated_at)
             VALUES
                ({indicator_id}, {ftype_str}, {safe_expr}, CAST({params_str} AS jsonb), {next_ver}, CAST({eff_str} AS date), true, {change_notes}, {actor_id}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert formula id");
        let formula_id: i64 = inserted.try_get("id")?;

        db::query!(
            tx,
            "UPDATE assessment_indicators SET version = {next_ver}, updated_by = {actor_id}, updated_at = NOW() WHERE id = {indicator_id}"
        )
        .update()
        .await?;

        Ok((formula_id, next_ver, old_snap))
    })
    .await?;

    let new_snap = json!({
        "assessment_indicator_id": indicator_id,
        "version": next_ver,
        "formula_type": ftype_str,
        "formula_expression": payload.formula_expression.trim(),
        "parameters_json": params_clone,
        "effective_date": payload.effective_date.format("%Y-%m-%d").to_string(),
    });

    audit::record(
        actor_id,
        "kpi_formula_version_published",
        AUDITABLE_FORMULA,
        Some(formula_id),
        old_snapshot.as_ref(),
        Some(&new_snap),
        Some(payload.change_notes.trim()),
        None,
        request,
    )
    .await?;

    Ok(next_ver)
}

/// Non-destructive, idempotent synchronization of active KPI profiles to the simplified
/// 18-indicator & 5R layout, respecting `enable_smv_module`.
/// NEVER touches `hrd` indicators, NEVER deletes rows, and preserves historical formulas.
pub async fn sync_simplified_profiles(
    smv_enabled: bool,
    effective_date: NaiveDate,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<ProfileSyncSummary> {
    let profile_rows = db::query!(
        "SELECT id, code, job_family, version FROM assessment_profiles WHERE is_active = true ORDER BY id ASC"
    )
    .select()
    .await?;

    let mut summary = ProfileSyncSummary {
        smv_enabled,
        profiles_scanned: profile_rows.len(),
        profiles_updated: 0,
        profiles_skipped: 0,
        indicators_deactivated: 0,
        indicators_created: 0,
        indicators_updated: 0,
        formulas_published: 0,
        details: Vec::with_capacity(profile_rows.len()),
    };

    let reason = "Sinkronisasi non-destruktif profil KPI ke 18 indikator Evidence-Based & standar 5R (versi historis v1 dipertahankan).";

    for prow in profile_rows {
        let pid: i64 = prow.try_get("id")?;
        let pcode: String = prow.try_get("code")?;
        let job_family: String = prow.try_get("job_family")?;
        let eff_str = effective_date.format("%Y-%m-%d").to_string();

        let normalized_jf = normalize_job_family_alias(&job_family).unwrap_or(job_family.as_str());
        let is_prod_floor = PRODUCTION_FLOOR_FAMILIES
            .iter()
            .any(|f| normalized_jf.eq_ignore_ascii_case(f) || job_family.eq_ignore_ascii_case(f));

        let target_sources: Vec<AssessmentSource> = if is_prod_floor {
            vec![
                AssessmentSource::Production,
                AssessmentSource::Qc,
                AssessmentSource::Ie,
                AssessmentSource::Hse,
                AssessmentSource::FiveS,
            ]
        } else {
            vec![AssessmentSource::Hse, AssessmentSource::FiveS]
        };

        let (ver_before, ver_after, deactivated, created, updated, formulas_published) =
            db::transaction(async move |tx| {
                let Some(locked_prof) = db::query!(
                    tx,
                    "SELECT version FROM assessment_profiles WHERE id = {pid} FOR UPDATE"
                )
                .select_one()
                .await?
                else {
                    return Ok((0i32, 0i32, Vec::new(), Vec::new(), Vec::new(), Vec::new()));
                };
                let ver_before: i32 = locked_prof.try_get("version")?;

                let mut deactivated: Vec<String> = Vec::new();
                let mut created: Vec<String> = Vec::new();
                let mut updated: Vec<String> = Vec::new();
                let mut formulas_published: Vec<String> = Vec::new();

                // Non-destructively seed the 5 canonical HRD indicators ONLY when a profile has zero active HRD indicators
                // (e.g. freshly migrated DB or newly created profile), while preserving any existing customized HRD indicators.
                let active_hrd_count: i64 = db::query!(
                    tx,
                    "SELECT COUNT(*) FROM assessment_indicators
                     WHERE assessment_profile_id = {pid} AND source_module = 'hrd' AND is_active = true"
                )
                .scalar::<i64>()
                .await?
                .unwrap_or(0);

                if active_hrd_count == 0 {
                    for spec in canonical_hrd_specs() {
                        let existing_hrd_id: Option<i64> = db::query!(
                            tx,
                            "SELECT id FROM assessment_indicators
                             WHERE assessment_profile_id = {pid} AND source_module = 'hrd' AND UPPER(code) = {spec.code}
                             LIMIT 1"
                        )
                        .scalar()
                        .await?;

                        let w_str = format_e2(spec.weight_e2);
                        let name_s = spec.name;
                        let desc_s = spec.description;
                        let ds_s = spec.data_source;
                        if let Some(ind_id) = existing_hrd_id {
                            updated.push(spec.code.to_string());
                            db::query!(
                                tx,
                                "UPDATE assessment_indicators
                                 SET name = {name_s}, description = {desc_s}, data_source = {ds_s},
                                     weight_pct = CAST({w_str} AS numeric(6,2)),
                                     min_score = 0.00, max_score = 100.00,
                                     applicable_position_id = NULL, is_active = true,
                                     updated_by = {actor_id}, updated_at = NOW()
                                 WHERE id = {ind_id}"
                            )
                            .update()
                            .await?;
                        } else {
                            created.push(spec.code.to_string());
                            let code_s = spec.code;
                            let ftype_s = spec.formula_type.as_str();
                            let fexpr_s = spec.formula_expression;
                            let params_s = spec.parameters_json;
                            let row = db::query!(
                                tx,
                                "INSERT INTO assessment_indicators
                                    (assessment_profile_id, source_module, code, name, description, data_source, weight_pct, min_score, max_score, applicable_position_id, effective_date, version, is_active, created_by, updated_by, created_at, updated_at)
                                 VALUES
                                    ({pid}, 'hrd', {code_s}, {name_s}, {desc_s}, {ds_s}, CAST({w_str} AS numeric(6,2)), 0.00, 100.00, NULL, CAST({eff_str} AS date), 1, true, {actor_id}, {actor_id}, NOW(), NOW())
                                 RETURNING id"
                            )
                            .select_one()
                            .await?
                            .expect("insert hrd indicator id");
                            let ind_id: i64 = row.try_get("id")?;
                            db::query!(
                                tx,
                                "INSERT INTO assessment_formulas
                                    (assessment_indicator_id, formula_type, formula_expression, parameters_json, version, effective_date, is_current, change_notes, created_by, created_at, updated_at)
                                 VALUES
                                    ({ind_id}, {ftype_s}, {fexpr_s}, CAST({params_s} AS jsonb), 1, CAST({eff_str} AS date), true, 'Standar 5 indikator HRD (sinkronisasi awal non-destruktif).', {actor_id}, NOW(), NOW())"
                            )
                            .insert()
                            .await?;
                        }
                    }
                }

                for &src in &target_sources {
                    let specs = canonical_specs(src, smv_enabled);
                    let canonical_codes: Vec<&'static str> = specs.iter().map(|s| s.code).collect();
                    let src_str = src.as_str();

                    let existing_rows = db::query!(
                        tx,
                        "SELECT i.id, i.code, i.name, i.description, i.data_source,
                                CAST(i.weight_pct AS text) AS w, CAST(i.min_score AS text) AS min_s,
                                CAST(i.max_score AS text) AS max_s, i.applicable_position_id, i.is_active,
                                f.formula_type, f.formula_expression, f.parameters_json,
                                TO_CHAR(f.effective_date, 'YYYY-MM-DD') AS f_eff
                         FROM assessment_indicators i
                         LEFT JOIN assessment_formulas f ON f.assessment_indicator_id = i.id AND f.is_current = true
                         WHERE i.assessment_profile_id = {pid} AND i.source_module = {src_str}
                         ORDER BY i.id ASC"
                    )
                    .select()
                    .await?;

                    struct ExistingInd {
                        id: i64,
                        code: String,
                        name: String,
                        description: String,
                        data_source: String,
                        weight_e2: i128,
                        is_active: bool,
                        formula_type: Option<String>,
                        formula_expression: Option<String>,
                        parameters_json: Option<Value>,
                        f_eff: Option<NaiveDate>,
                    }

                    let mut existing_map: HashMap<String, ExistingInd> = HashMap::new();
                    for er in existing_rows {
                        let f_eff_str: Option<String> = er.try_get("f_eff")?;
                        let ind = ExistingInd {
                            id: er.try_get("id")?,
                            code: er.try_get::<String>("code")?.to_uppercase(),
                            name: er.try_get("name")?,
                            description: er.try_get::<Option<String>>("description")?.unwrap_or_default(),
                            data_source: er.try_get("data_source")?,
                            weight_e2: parse_e2(&er.try_get::<String>("w")?),
                            is_active: er.try_get("is_active")?,
                            formula_type: er.try_get("formula_type")?,
                            formula_expression: er.try_get("formula_expression")?,
                            parameters_json: er.try_get("parameters_json")?,
                            f_eff: f_eff_str
                                .as_deref()
                                .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok()),
                        };

                        if ind.is_active && !canonical_codes.contains(&ind.code.as_str()) {
                            deactivated.push(ind.code.clone());
                            let ind_id = ind.id;
                            db::query!(
                                tx,
                                "UPDATE assessment_indicators
                                 SET is_active = false, updated_by = {actor_id}, updated_at = NOW()
                                 WHERE id = {ind_id}"
                            )
                            .update()
                            .await?;
                        }

                        existing_map.insert(ind.code.clone(), ind);
                    }

                    for spec in specs {
                        let target_params: Value =
                            serde_json::from_str(spec.parameters_json).unwrap_or_else(|_| json!({}));
                        let w_str = format_e2(spec.weight_e2);
                        let code_s = spec.code;
                        let name_s = spec.name;
                        let desc_s = spec.description;
                        let ds_s = spec.data_source;
                        let ftype_s = spec.formula_type.as_str();
                        let fexpr_s = spec.formula_expression;
                        let params_s = target_params.to_string();

                        let Some(ex) = existing_map.get(spec.code) else {
                            created.push(spec.code.to_string());
                            let src_s = spec.source.as_str();
                            let row = db::query!(
                                tx,
                                "INSERT INTO assessment_indicators
                                    (assessment_profile_id, source_module, code, name, description, data_source, weight_pct, min_score, max_score, applicable_position_id, effective_date, version, is_active, created_by, updated_by, created_at, updated_at)
                                 VALUES
                                    ({pid}, {src_s}, {code_s}, {name_s}, {desc_s}, {ds_s}, CAST({w_str} AS numeric(6,2)), 0.00, 100.00, NULL, CAST({eff_str} AS date), 1, true, {actor_id}, {actor_id}, NOW(), NOW())
                                 RETURNING id"
                            )
                            .select_one()
                            .await?
                            .expect("insert canonical indicator id");
                            let ind_id: i64 = row.try_get("id")?;
                            db::query!(
                                tx,
                                "INSERT INTO assessment_formulas
                                    (assessment_indicator_id, formula_type, formula_expression, parameters_json, version, effective_date, is_current, change_notes, created_by, created_at, updated_at)
                                 VALUES
                                    ({ind_id}, {ftype_s}, {fexpr_s}, CAST({params_s} AS jsonb), 1, CAST({eff_str} AS date), true, 'Formula standar Evidence-Based & 5R (sinkronisasi non-destruktif).', {actor_id}, NOW(), NOW())"
                            )
                            .insert()
                            .await?;
                            continue;
                        };

                        let needs_meta = !ex.is_active
                            || ex.name != spec.name
                            || ex.description != spec.description
                            || ex.data_source != spec.data_source
                            || ex.weight_e2 != spec.weight_e2;

                        if needs_meta {
                            updated.push(spec.code.to_string());
                            let ind_id = ex.id;
                            db::query!(
                                tx,
                                "UPDATE assessment_indicators
                                 SET name = {name_s}, description = {desc_s}, data_source = {ds_s},
                                     weight_pct = CAST({w_str} AS numeric(6,2)),
                                     is_active = true, updated_by = {actor_id}, updated_at = NOW()
                                 WHERE id = {ind_id}"
                            )
                            .update()
                            .await?;
                        }

                        let needs_formula = ex.formula_type.as_deref() != Some(spec.formula_type.as_str())
                            || ex.formula_expression.as_deref().map(str::trim) != Some(spec.formula_expression.trim())
                            || !json_eq_loose(ex.parameters_json.as_ref(), &target_params);

                        if needs_formula {
                            formulas_published.push(spec.code.to_string());
                            let ind_id = ex.id;
                            let publish_date = match ex.f_eff {
                                Some(cur_eff) if effective_date < cur_eff => cur_eff,
                                _ => effective_date,
                            };
                            let pub_str = publish_date.format("%Y-%m-%d").to_string();

                            db::query!(
                                tx,
                                "UPDATE assessment_formulas
                                 SET is_current = false, updated_at = NOW()
                                 WHERE assessment_indicator_id = {ind_id} AND is_current = true"
                            )
                            .update()
                            .await?;

                            let max_ver: i32 = db::query!(
                                tx,
                                "SELECT COALESCE(MAX(version), 0) FROM assessment_formulas WHERE assessment_indicator_id = {ind_id}"
                            )
                            .scalar()
                            .await?
                            .unwrap_or(0);
                            let next_ver = max_ver + 1;

                            db::query!(
                                tx,
                                "INSERT INTO assessment_formulas
                                    (assessment_indicator_id, formula_type, formula_expression, parameters_json, version, effective_date, is_current, change_notes, created_by, created_at, updated_at)
                                 VALUES
                                    ({ind_id}, {ftype_s}, {fexpr_s}, CAST({params_s} AS jsonb), {next_ver}, CAST({pub_str} AS date), true, 'Penyelarasan formula ke standar Evidence-Based & 5R (versi historis tetap utuh).', {actor_id}, NOW(), NOW())"
                            )
                            .insert()
                            .await?;

                            db::query!(
                                tx,
                                "UPDATE assessment_indicators
                                 SET version = {next_ver}, updated_by = {actor_id}, updated_at = NOW()
                                 WHERE id = {ind_id}"
                            )
                            .update()
                            .await?;
                        }
                    }
                }

                let changed = !deactivated.is_empty()
                    || !created.is_empty()
                    || !updated.is_empty()
                    || !formulas_published.is_empty();

                let ver_after = if changed {
                    db::query!(
                        tx,
                        "UPDATE assessment_profiles SET version = version + 1, updated_by = {actor_id}, updated_at = NOW() WHERE id = {pid}"
                    )
                    .update()
                    .await?;
                    ver_before + 1
                } else {
                    ver_before
                };

                Ok((ver_before, ver_after, deactivated, created, updated, formulas_published))
            })
            .await?;

        let changed =
            !deactivated.is_empty() || !created.is_empty() || !updated.is_empty() || !formulas_published.is_empty();

        if !changed {
            summary.profiles_skipped += 1;
            summary.details.push(ProfileSyncDetail {
                profile_code: pcode,
                status: "up_to_date",
                version_before: ver_before,
                version_after: ver_before,
                deactivated,
                created,
                updated,
                formulas_published,
            });
            continue;
        }

        let audit_old = json!({
            "version": ver_before,
            "deactivated_indicators": deactivated,
        });
        let audit_new = json!({
            "version": ver_after,
            "created_indicators": created,
            "updated_indicators": updated,
            "formulas_published": formulas_published,
        });
        audit::record(
            actor_id,
            "kpi_profile_simplified_synced",
            AUDITABLE_PROFILE,
            Some(pid),
            Some(&audit_old),
            Some(&audit_new),
            Some(reason),
            None,
            request,
        )
        .await?;

        summary.profiles_updated += 1;
        summary.indicators_deactivated += deactivated.len();
        summary.indicators_created += created.len();
        summary.indicators_updated += updated.len();
        summary.formulas_published += formulas_published.len();

        summary.details.push(ProfileSyncDetail {
            profile_code: pcode,
            status: "updated",
            version_before: ver_before,
            version_after: ver_after,
            deactivated,
            created,
            updated,
            formulas_published,
        });
    }

    Ok(summary)
}

fn json_eq_loose(a: Option<&Value>, b: &Value) -> bool {
    match a {
        None => b == &json!({}) || b == &json!([]),
        Some(av) => canonical_json(av) == canonical_json(b),
    }
}

fn canonical_json(v: &Value) -> Value {
    match v {
        Value::Array(arr) if arr.is_empty() => Value::Object(serde_json::Map::new()),
        Value::Object(map) => {
            let sorted: BTreeMap<String, Value> = map.iter().map(|(k, val)| (k.clone(), canonical_json(val))).collect();
            Value::Object(sorted.into_iter().collect())
        }
        other => other.clone(),
    }
}
