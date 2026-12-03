pub mod absence_excel_import;
pub mod fingerprint_import;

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
