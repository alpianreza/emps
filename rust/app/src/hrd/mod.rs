pub mod absence_excel_import;
pub mod fingerprint_import;
pub mod holiday;
pub mod scoring;

use chrono::{Datelike, NaiveDate};
use serde::Serialize;

pub const REGULAR_START: &str = "07:30:00";
pub const REGULAR_END: &str = "16:30:00";
pub const FRIDAY_END: &str = "17:00:00";
pub const REGULAR_BREAK_MINUTES: i16 = 60;
pub const FRIDAY_BREAK_MINUTES: i16 = 90;
pub const REGULAR_NET_MINUTES: i16 = 480;
pub const MORNING_OVERTIME_CUTOFF: &str = "06:30:00";
pub const GRACE_MINUTES: i64 = 5;
pub const DEDUP_WINDOW_SECONDS: i64 = 600;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum AttendanceStatus {
    Present,
    Late,
    ExcusedLeave,
    SickVerified,
    UnexcusedAbsent,
    Holiday,
}

impl AttendanceStatus {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Present => "present",
            Self::Late => "late",
            Self::ExcusedLeave => "excused_leave",
            Self::SickVerified => "sick_verified",
            Self::UnexcusedAbsent => "unexcused_absent",
            Self::Holiday => "holiday",
        }
    }

    pub fn from_db(value: &str) -> Option<Self> {
        match value {
            "present" => Some(Self::Present),
            "late" => Some(Self::Late),
            "excused_leave" => Some(Self::ExcusedLeave),
            "sick_verified" => Some(Self::SickVerified),
            "unexcused_absent" => Some(Self::UnexcusedAbsent),
            "holiday" => Some(Self::Holiday),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Present => "Hadir Tepat Waktu",
            Self::Late => "Terlambat",
            Self::ExcusedLeave => "Cuti / Izin Resmi",
            Self::SickVerified => "Sakit (Surat Dokter)",
            Self::UnexcusedAbsent => "Mangkir (Alpha)",
            Self::Holiday => "Hari Libur",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum LeaveType {
    Annual,
    SickDoctor,
    Maternity,
    Paternity,
    OfficialDuty,
    Bereavement,
    Unpaid,
    Other,
}

impl LeaveType {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Annual => "annual",
            Self::SickDoctor => "sick_doctor",
            Self::Maternity => "maternity",
            Self::Paternity => "paternity",
            Self::OfficialDuty => "official_duty",
            Self::Bereavement => "bereavement",
            Self::Unpaid => "unpaid",
            Self::Other => "other",
        }
    }

    pub fn from_db(value: &str) -> Option<Self> {
        match value {
            "annual" => Some(Self::Annual),
            "sick_doctor" => Some(Self::SickDoctor),
            "maternity" => Some(Self::Maternity),
            "paternity" => Some(Self::Paternity),
            "official_duty" => Some(Self::OfficialDuty),
            "bereavement" => Some(Self::Bereavement),
            "unpaid" => Some(Self::Unpaid),
            "other" => Some(Self::Other),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Annual => "Cuti Tahunan",
            Self::SickDoctor => "Sakit (Surat Dokter)",
            Self::Maternity => "Cuti Melahirkan",
            Self::Paternity => "Izin Istri Melahirkan",
            Self::OfficialDuty => "Tugas / Dinas Resmi",
            Self::Bereavement => "Izin Duka Keluarga",
            Self::Unpaid => "Izin Tidak Dibayar (Resmi)",
            Self::Other => "Izin Resmi Lainnya",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum DisciplinaryLetterType {
    Coaching,
    Sp1,
    Sp2,
    Sp3,
    RegulationViolation,
    Suspension,
}

impl DisciplinaryLetterType {
    pub fn from_db(value: &str) -> Option<Self> {
        match value {
            "coaching" => Some(Self::Coaching),
            "sp1" => Some(Self::Sp1),
            "sp2" => Some(Self::Sp2),
            "sp3" => Some(Self::Sp3),
            "regulation_violation" => Some(Self::RegulationViolation),
            "suspension" => Some(Self::Suspension),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Coaching => "Teguran Lisan / Coaching",
            Self::Sp1 => "Surat Peringatan 1 (SP 1)",
            Self::Sp2 => "Surat Peringatan 2 (SP 2)",
            Self::Sp3 => "Surat Peringatan 3 (SP 3)",
            Self::RegulationViolation => "Pelanggaran Peraturan Perusahaan",
            Self::Suspension => "Skorsing Resmi",
        }
    }

    /// Penalty in scale-2 fixed-point cents (e.g. 1500 = 15.00) for HRD-DSP.
    pub const fn disciplinary_penalty_e2(self) -> i128 {
        match self {
            Self::Coaching => 500,
            Self::Sp1 => 1500,
            Self::Sp2 => 3000,
            Self::Sp3 => 5000,
            Self::Suspension => 6000,
            Self::RegulationViolation => 0,
        }
    }

    /// Penalty in scale-2 fixed-point cents (e.g. 500 = 5.00) for HRD-REG.
    pub const fn regulation_penalty_e2(self) -> i128 {
        match self {
            Self::RegulationViolation => 1500,
            Self::Sp1 => 500,
            Self::Sp2 => 1000,
            Self::Sp3 | Self::Suspension => 2000,
            Self::Coaching => 0,
        }
    }
}

/// 3-tier training classification for HRD-TRN scoring:
/// - `Certification`: Sertifikasi / berpenilaian / post-test -> Nilai Tinggi (default max 100, bobot 3)
/// - `Mandatory`: Training wajib / drill wajib (K3/APAR/evakuasi/SOP wajib) -> Nilai Sedang (default 80, bobot 2)
/// - `Routine`: Training rutin internal perusahaan -> Nilai Kecil (default 60, bobot 1)
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum TrainingTier {
    Certification,
    Mandatory,
    Routine,
}

impl TrainingTier {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Certification => "certification",
            Self::Mandatory => "mandatory",
            Self::Routine => "routine",
        }
    }

    pub fn from_db(value: &str) -> Option<Self> {
        match value.trim().to_ascii_lowercase().as_str() {
            "certification" | "sertifikasi" | "post_test" => Some(Self::Certification),
            "mandatory" | "drill" | "wajib" => Some(Self::Mandatory),
            "routine" | "rutin" => Some(Self::Routine),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Certification => "Sertifikasi / Post-Test (Nilai Tinggi)",
            Self::Mandatory => "Training / Drill Wajib (Nilai Sedang)",
            Self::Routine => "Training Rutin Perusahaan (Nilai Kecil)",
        }
    }

    pub const fn short_label(self) -> &'static str {
        match self {
            Self::Certification => "Sertifikasi (Tinggi)",
            Self::Mandatory => "Wajib / Drill (Sedang)",
            Self::Routine => "Rutin (Kecil)",
        }
    }

    pub const fn default_is_mandatory(self) -> bool {
        matches!(self, Self::Certification | Self::Mandatory)
    }

    pub const fn default_weight(self) -> i128 {
        match self {
            Self::Certification => 3,
            Self::Mandatory => 2,
            Self::Routine => 1,
        }
    }

    pub const fn default_score_e2(self) -> i128 {
        match self {
            Self::Certification => 10_000,
            Self::Mandatory => 8_000,
            Self::Routine => 6_000,
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum TrainingCategory {
    Hrd,
    Sop,
    Hse,
    Technical,
    FiveS,
}

impl TrainingCategory {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Hrd => "hrd",
            Self::Sop => "sop",
            Self::Hse => "hse",
            Self::Technical => "technical",
            Self::FiveS => "five_s",
        }
    }

    pub fn from_db(value: &str) -> Option<Self> {
        match value {
            "hrd" => Some(Self::Hrd),
            "sop" => Some(Self::Sop),
            "hse" => Some(Self::Hse),
            "technical" => Some(Self::Technical),
            "five_s" => Some(Self::FiveS),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Hrd => "Orientasi & HRD",
            Self::Sop => "SOP Operasional",
            Self::Hse => "Keselamatan Kerja (K3 / HSE)",
            Self::Technical => "Teknis & Mesin Garmen",
            Self::FiveS => "Budaya Kerja 5R",
        }
    }

    pub fn format_label(code: &str) -> String {
        if let Some(builtin) = Self::from_db(code.trim()) {
            return builtin.label().to_string();
        }
        code.trim()
            .split(['_', '-'])
            .filter(|w| !w.is_empty())
            .map(|w| {
                let mut ch = w.chars();
                match ch.next() {
                    Some(first) => format!("{}{}", first.to_uppercase(), ch.as_str().to_lowercase()),
                    None => String::new(),
                }
            })
            .collect::<Vec<_>>()
            .join(" ")
    }

    pub fn normalize_code(raw: &str) -> String {
        let trimmed = raw.trim();
        if let Some(builtin) = Self::from_db(trimmed) {
            return builtin.as_str().to_string();
        }
        let mut slug = String::new();
        let mut last_underscore = false;
        for c in trimmed.chars() {
            if c.is_ascii_alphanumeric() {
                slug.push(c.to_ascii_lowercase());
                last_underscore = false;
            } else if !last_underscore && !slug.is_empty() {
                slug.push('_');
                last_underscore = true;
            }
            if slug.len() >= 30 {
                break;
            }
        }
        slug.trim_matches('_').to_string()
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum TrainingCompletionStatus {
    Assigned,
    InProgress,
    Completed,
    Failed,
    Excused,
}

impl TrainingCompletionStatus {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Assigned => "assigned",
            Self::InProgress => "in_progress",
            Self::Completed => "completed",
            Self::Failed => "failed",
            Self::Excused => "excused",
        }
    }

    pub fn from_db(value: &str) -> Option<Self> {
        match value {
            "assigned" => Some(Self::Assigned),
            "in_progress" => Some(Self::InProgress),
            "completed" => Some(Self::Completed),
            "failed" => Some(Self::Failed),
            "excused" => Some(Self::Excused),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Assigned => "Ditugaskan",
            Self::InProgress => "Sedang Berlangsung",
            Self::Completed => "Selesai (Lulus)",
            Self::Failed => "Tidak Lulus / Tidak Hadir",
            Self::Excused => "Dibebaskan (Resmi)",
        }
    }
}

pub fn is_weekend(date: NaiveDate) -> bool {
    matches!(date.weekday(), chrono::Weekday::Sat | chrono::Weekday::Sun)
}

pub fn is_friday(date: NaiveDate) -> bool {
    date.weekday() == chrono::Weekday::Fri
}

pub fn indonesian_weekday_name(date: NaiveDate) -> &'static str {
    match date.weekday() {
        chrono::Weekday::Mon => "Senin",
        chrono::Weekday::Tue => "Selasa",
        chrono::Weekday::Wed => "Rabu",
        chrono::Weekday::Thu => "Kamis",
        chrono::Weekday::Fri => "Jumat",
        chrono::Weekday::Sat => "Sabtu",
        chrono::Weekday::Sun => "Minggu",
    }
}
