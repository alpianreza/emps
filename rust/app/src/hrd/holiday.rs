use std::collections::HashSet;

use chrono::{Datelike, NaiveDate};
use laravel::db;
use serde::Serialize;

use crate::hrd::is_weekend;

pub const SECURITY_DEPT_CODE: &str = "SEC";

#[derive(Clone, Debug, Serialize)]
pub struct HolidayRow {
    pub id: i64,
    pub holiday_date: String,
    pub name: String,
    pub notes: Option<String>,
}

pub async fn holiday_dates_in_range(start: NaiveDate, end: NaiveDate) -> laravel::Result<HashSet<NaiveDate>> {
    let start_s = start.format("%Y-%m-%d").to_string();
    let end_s = end.format("%Y-%m-%d").to_string();
    let rows = db::query!(
        "SELECT TO_CHAR(holiday_date, 'YYYY-MM-DD') AS d
         FROM holidays
         WHERE holiday_date >= CAST({start_s} AS date)
           AND holiday_date <= CAST({end_s} AS date)"
    )
    .select()
    .await?;

    let mut out = HashSet::new();
    for row in rows {
        let d: String = row.try_get("d")?;
        if let Ok(date) = NaiveDate::parse_from_str(&d, "%Y-%m-%d") {
            out.insert(date);
        }
    }
    Ok(out)
}

pub async fn list_for_year(year: i32) -> laravel::Result<Vec<HolidayRow>> {
    let year_s = format!("{year:04}-01-01");
    let end_s = format!("{year:04}-12-31");
    let rows = db::query!(
        "SELECT id, TO_CHAR(holiday_date, 'YYYY-MM-DD') AS d, name, notes
         FROM holidays
         WHERE holiday_date >= CAST({year_s} AS date)
           AND holiday_date <= CAST({end_s} AS date)
         ORDER BY holiday_date ASC"
    )
    .select()
    .await?;

    let mut out = Vec::with_capacity(rows.len());
    for row in rows {
        out.push(HolidayRow {
            id: row.try_get("id")?,
            holiday_date: row.try_get("d")?,
            name: row.try_get("name")?,
            notes: row.try_get("notes")?,
        });
    }
    Ok(out)
}

pub async fn exists_on(date: NaiveDate, exclude_id: Option<i64>) -> laravel::Result<bool> {
    let d = date.format("%Y-%m-%d").to_string();
    let cnt: i64 = db::query!(
        "SELECT COUNT(*) FROM holidays
         WHERE holiday_date = CAST({d} AS date)
           AND (CAST({exclude_id} AS bigint) IS NULL OR id <> CAST({exclude_id} AS bigint))"
    )
    .scalar()
    .await?
    .unwrap_or(0);
    Ok(cnt > 0)
}

/// Regular employees are off on Saturday/Sunday and national holidays.
/// Security works 24/7 in shifts, so weekend/holiday is never an automatic off-day for SEC.
pub fn is_off_day(date: NaiveDate, dept_code: &str, holidays: &HashSet<NaiveDate>) -> bool {
    let is_security = dept_code.trim().eq_ignore_ascii_case(SECURITY_DEPT_CODE);
    if is_security {
        return false;
    }
    is_weekend(date) || holidays.contains(&date)
}

pub fn is_holiday_or_weekend(date: NaiveDate, holidays: &HashSet<NaiveDate>) -> bool {
    is_weekend(date) || holidays.contains(&date)
}

pub fn year_of(date: NaiveDate) -> i32 {
    date.year()
}
