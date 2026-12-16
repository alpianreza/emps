use chrono::{Datelike, NaiveDate};
use serde::Serialize;
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

use crate::hrd::scoring::{format_e2, parse_e2};

pub mod engine;
pub mod historical;
pub mod pdf;
pub mod permanent;
pub mod reporting;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ScoreCategory {
    Outstanding,
    PriorityRecommended,
    Recommended,
    Consideration,
    FurtherEvaluation,
    NotRecommended,
    PendingData,
}

impl ScoreCategory {
    pub const ALL: [Self; 7] = [
        Self::Outstanding,
        Self::PriorityRecommended,
        Self::Recommended,
        Self::Consideration,
        Self::FurtherEvaluation,
        Self::NotRecommended,
        Self::PendingData,
    ];

    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Outstanding => "outstanding",
            Self::PriorityRecommended => "priority_recommended",
            Self::Recommended => "recommended",
            Self::Consideration => "consideration",
            Self::FurtherEvaluation => "further_evaluation",
            Self::NotRecommended => "not_recommended",
            Self::PendingData => "pending_data",
        }
    }

    pub fn from_db(raw: &str) -> Self {
        match raw.trim() {
            "outstanding" => Self::Outstanding,
            "priority_recommended" => Self::PriorityRecommended,
            "recommended" => Self::Recommended,
            "consideration" => Self::Consideration,
            "further_evaluation" => Self::FurtherEvaluation,
            "not_recommended" => Self::NotRecommended,
            _ => Self::PendingData,
        }
    }

    pub fn from_score(score: Option<&str>) -> Self {
        let Some(raw) = score.map(str::trim).filter(|s| !s.is_empty()) else {
            return Self::PendingData;
        };
        let e2 = parse_e2(raw);
        if e2 >= 9500 {
            Self::Outstanding
        } else if e2 >= 9000 {
            Self::PriorityRecommended
        } else if e2 >= 8500 {
            Self::Recommended
        } else if e2 >= 8000 {
            Self::Consideration
        } else if e2 >= 7000 {
            Self::FurtherEvaluation
        } else {
            Self::NotRecommended
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Outstanding => "Outstanding (95–100)",
            Self::PriorityRecommended => "Priority Recommended (90–94.99)",
            Self::Recommended => "Recommended (85–89.99)",
            Self::Consideration => "Consideration (80–84.99)",
            Self::FurtherEvaluation => "Further Evaluation (70–79.99)",
            Self::NotRecommended => "Not Recommended (< 70)",
            Self::PendingData => "Data Belum Lengkap",
        }
    }

    pub const fn short_label(self) -> &'static str {
        match self {
            Self::Outstanding => "Outstanding",
            Self::PriorityRecommended => "Priority Recommended",
            Self::Recommended => "Recommended",
            Self::Consideration => "Consideration",
            Self::FurtherEvaluation => "Further Evaluation",
            Self::NotRecommended => "Not Recommended",
            Self::PendingData => "Pending Data",
        }
    }

    pub const fn dist_label(self) -> &'static str {
        match self {
            Self::Outstanding => "Outstanding (95–100)",
            Self::PriorityRecommended => "Priority (90–94.99)",
            Self::Recommended => "Recommended (85–89.99)",
            Self::Consideration => "Consideration (80–84.99)",
            Self::FurtherEvaluation => "Further Eval (70–79.99)",
            Self::NotRecommended => "Not Rec (<70)",
            Self::PendingData => "Pending Data",
        }
    }

    pub const fn color(self) -> &'static str {
        match self {
            Self::Outstanding => "#047857",
            Self::PriorityRecommended => "#10b981",
            Self::Recommended => "#2563eb",
            Self::Consideration => "#0284c7",
            Self::FurtherEvaluation => "#d97706",
            Self::NotRecommended => "#dc2626",
            Self::PendingData => "#94a3b8",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SystemRecommendation {
    RecommendPermanent,
    RecommendWithReview,
    ExtendContract,
    NotRecommended,
    BlockedIncompleteData,
}

impl SystemRecommendation {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::RecommendPermanent => "recommend_permanent",
            Self::RecommendWithReview => "recommend_with_review",
            Self::ExtendContract => "extend_contract",
            Self::NotRecommended => "not_recommended",
            Self::BlockedIncompleteData => "blocked_incomplete_data",
        }
    }

    pub fn from_db(raw: &str) -> Self {
        match raw.trim() {
            "recommend_permanent" => Self::RecommendPermanent,
            "recommend_with_review" => Self::RecommendWithReview,
            "extend_contract" => Self::ExtendContract,
            "not_recommended" => Self::NotRecommended,
            _ => Self::BlockedIncompleteData,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::RecommendPermanent => "Direkomendasikan Karyawan Tetap (PKWTT)",
            Self::RecommendWithReview => "Pertimbangan Khusus Manajemen",
            Self::ExtendContract => "Disarankan Perpanjang Kontrak (PKWT)",
            Self::NotRecommended => "Belum Direkomendasikan",
            Self::BlockedIncompleteData => "Diblokir — Data Belum Lengkap",
        }
    }

    pub const fn short_label(self) -> &'static str {
        match self {
            Self::RecommendPermanent => "Rekomendasi PKWTT",
            Self::RecommendWithReview => "Perlu Review",
            Self::ExtendContract => "Perpanjang PKWT",
            Self::NotRecommended => "Tidak Direkomendasi",
            Self::BlockedIncompleteData => "Diblokir (Pending)",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ManagementDecision {
    Pending,
    ApprovedPermanent,
    ExtendContract,
    Deferred,
    Rejected,
}

impl ManagementDecision {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Pending => "pending",
            Self::ApprovedPermanent => "approved_permanent",
            Self::ExtendContract => "extend_contract",
            Self::Deferred => "deferred",
            Self::Rejected => "rejected",
        }
    }

    pub fn from_db(raw: &str) -> Option<Self> {
        match raw.trim() {
            "pending" => Some(Self::Pending),
            "approved_permanent" => Some(Self::ApprovedPermanent),
            "extend_contract" => Some(Self::ExtendContract),
            "deferred" => Some(Self::Deferred),
            "rejected" => Some(Self::Rejected),
            _ => None,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Pending => "Menunggu Keputusan Manajemen",
            Self::ApprovedPermanent => "Disetujui — Karyawan Tetap (PKWTT)",
            Self::ExtendContract => "Perpanjang Kontrak (PKWT)",
            Self::Deferred => "Tunda Evaluasi",
            Self::Rejected => "Tidak Disetujui",
        }
    }

    pub const fn short_label(self) -> &'static str {
        match self {
            Self::Pending => "Menunggu",
            Self::ApprovedPermanent => "Disetujui PKWTT",
            Self::ExtendContract => "Perpanjang PKWT",
            Self::Deferred => "Ditunda",
            Self::Rejected => "Ditolak",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum TrendDirection {
    Improving,
    Stable,
    Declining,
    InsufficientData,
}

impl TrendDirection {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Improving => "improving",
            Self::Stable => "stable",
            Self::Declining => "declining",
            Self::InsufficientData => "insufficient_data",
        }
    }

    pub fn from_db(raw: &str) -> Self {
        match raw.trim() {
            "improving" => Self::Improving,
            "stable" => Self::Stable,
            "declining" => Self::Declining,
            _ => Self::InsufficientData,
        }
    }

    pub const fn label(self) -> &'static str {
        match self {
            Self::Improving => "Meningkat",
            Self::Stable => "Stabil",
            Self::Declining => "Menurun",
            Self::InsufficientData => "Data Tunggal / Belum Cukup",
        }
    }
}

fn is_last_day_of_month(d: NaiveDate) -> bool {
    d.succ_opt().is_none_or(|next| next.month() != d.month())
}

/// Floor calendar months elapsed from `join_date` to `ref_date`, handling month-end / leap-day boundaries
/// cleanly (e.g. `2024-02-29` -> `2026-02-28` = 24 full months).
pub fn tenure_months(join_date: NaiveDate, ref_date: NaiveDate) -> i32 {
    if join_date > ref_date {
        return 0;
    }
    let total_months = (ref_date.year() - join_date.year()) * 12 + (ref_date.month() as i32 - join_date.month() as i32);
    if ref_date.day() < join_date.day() && !(is_last_day_of_month(ref_date) && is_last_day_of_month(join_date)) {
        (total_months - 1).max(0)
    } else {
        total_months.max(0)
    }
}

/// Human-readable tenure description matching `Employee::tenureDescription`.
pub fn tenure_description(join_date: Option<NaiveDate>, ref_date: NaiveDate) -> String {
    let Some(jd) = join_date else {
        return "-".to_string();
    };
    if jd > ref_date {
        return "Belum mulai".to_string();
    }
    let total_m = tenure_months(jd, ref_date);
    let y = total_m / 12;
    let m = total_m % 12;
    let mut parts = Vec::new();
    if y > 0 {
        parts.push(format!("{y} tahun"));
    }
    if m > 0 {
        parts.push(format!("{m} bulan"));
    }
    if parts.is_empty() {
        let days = (ref_date - jd).num_days().max(0);
        parts.push(format!("{days} hari"));
    }
    parts.join(" ")
}

/// Format an optional decimal string (`"87.5300"` or `"87.53"`) to 2 decimal places (`"87.53"`).
pub fn format_opt_e2(raw: Option<&str>) -> Option<String> {
    raw.map(str::trim)
        .filter(|s| !s.is_empty())
        .map(|s| format_e2(parse_e2(s)))
}

/// Recursively sort JSON object keys alphabetically (`ksort` parity for SHA-256 snapshot hashing).
pub fn sort_value_recursive(v: &Value) -> Value {
    match v {
        Value::Object(map) => {
            let mut keys: Vec<&String> = map.keys().collect();
            keys.sort();
            let mut sorted = Map::new();
            for k in keys {
                if let Some(child) = map.get(k) {
                    sorted.insert(k.clone(), sort_value_recursive(child));
                }
            }
            Value::Object(sorted)
        }
        Value::Array(arr) => Value::Array(arr.iter().map(sort_value_recursive).collect()),
        other => other.clone(),
    }
}

/// Canonical deterministic SHA-256 snapshot integrity digest matching PHP `AssessmentSnapshot::computeHash`.
pub fn compute_snapshot_hash(payload: &Value) -> String {
    let normalized = sort_value_recursive(payload);
    let json_bytes = serde_json::to_string(&normalized).unwrap_or_default();
    let digest = Sha256::digest(json_bytes.as_bytes());
    let mut hex = String::with_capacity(64);
    for b in digest {
        use std::fmt::Write as _;
        let _ = write!(&mut hex, "{b:02x}");
    }
    hex
}
