use chrono::{Datelike, NaiveDate};
use laravel::auth::Authenticated;
use laravel::db;
use laravel::inertia::{self, Page, props};
use laravel::prelude::*;
use laravel::validation::invalid;
use serde::Serialize;

use crate::audit;
use crate::governance;
use crate::hrd::holiday;
use crate::models::User;

#[laravel::query]
pub struct HolidaysQuery {
    month: Option<String>,
}

#[laravel::input]
#[validate(authenticated)]
pub struct SaveHolidayInput {
    #[validate(required)]
    holiday_date: String,
    #[validate(required, max_length(160))]
    name: String,
    #[validate(max_length(500))]
    notes: Option<String>,
}

#[derive(Serialize)]
struct HolidayItem {
    id: i64,
    holiday_date: String,
    name: String,
    notes: Option<String>,
}

fn parse_month(raw: Option<&str>) -> (String, i32, u32) {
    let fallback = chrono::Local::now().date_naive();
    let (year, month) = raw
        .and_then(|s| NaiveDate::parse_from_str(&format!("{s}-01"), "%Y-%m-%d").ok())
        .map(|d| (d.year(), d.month()))
        .unwrap_or((fallback.year(), fallback.month()));
    (format!("{year:04}-{month:02}"), year, month)
}

pub async fn index(
    Authenticated(user): Authenticated<User>,
    Query(query): Query<HolidaysQuery>,
) -> laravel::Result<Page> {
    user.require_permission("hrd.view").await?;
    let can_manage = user.can("hrd.manage").await?;
    let (month, year, month_num) = parse_month(query.month.as_deref());
    let rows = holiday::list_for_year(year).await?;
    let holidays: Vec<HolidayItem> = rows
        .into_iter()
        .map(|h| HolidayItem {
            id: h.id,
            holiday_date: h.holiday_date,
            name: h.name,
            notes: h.notes,
        })
        .collect();

    Ok(inertia::render(
        "Hrd/Holidays",
        props! {
            canManage => can_manage,
            month => month,
            year => year,
            monthNumber => month_num,
            holidays => holidays,
        },
    ))
}

pub async fn store(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: SaveHolidayInput = request.validate().await?;
    let date = parse_date(&form.holiday_date)?;
    governance::assert_date_not_locked(date, "holiday_date").await?;
    if holiday::exists_on(date, None).await? {
        invalid!(holiday_date => "Tanggal tersebut sudah terdaftar sebagai hari libur.");
    }
    let name = form.name.trim().to_string();
    if name.is_empty() {
        invalid!(name => "Nama hari libur wajib diisi.");
    }
    let notes = form.notes.as_deref().map(str::trim).filter(|s| !s.is_empty()).map(str::to_string);
    let date_s = date.format("%Y-%m-%d").to_string();
    let actor_id = user.id;

    let id: i64 = db::query!(
        "INSERT INTO holidays (holiday_date, name, notes, created_by, created_at, updated_at)
         VALUES (CAST({date_s} AS date), {name}, {notes}, {actor_id}, NOW(), NOW())
         RETURNING id"
    )
    .scalar()
    .await?
    .expect("holiday id");

    audit::record(
        Some(user.id),
        "holiday_created",
        r"App\Modules\Hrd\Models\Holiday",
        Some(id),
        None,
        Some(&serde_json::json!({ "holiday_date": date_s, "name": name })),
        Some("Penambahan hari libur nasional"),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", format!("Hari libur {name} ({date_s}) berhasil ditambahkan."))?;
    Ok(Redirect::back())
}

pub async fn update(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let form: SaveHolidayInput = request.validate().await?;
    let date = parse_date(&form.holiday_date)?;
    governance::assert_date_not_locked(date, "holiday_date").await?;
    if holiday::exists_on(date, Some(id)).await? {
        invalid!(holiday_date => "Tanggal tersebut sudah terdaftar sebagai hari libur lain.");
    }
    let existing = db::query!(
        "SELECT TO_CHAR(holiday_date, 'YYYY-MM-DD') AS d, name FROM holidays WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let old_date: String = existing.try_get("d")?;
    let old_name: String = existing.try_get("name")?;
    if let Ok(old_dt) = NaiveDate::parse_from_str(&old_date, "%Y-%m-%d") {
        governance::assert_date_not_locked(old_dt, "holiday_date").await?;
    }

    let name = form.name.trim().to_string();
    if name.is_empty() {
        invalid!(name => "Nama hari libur wajib diisi.");
    }
    let notes = form.notes.as_deref().map(str::trim).filter(|s| !s.is_empty()).map(str::to_string);
    let date_s = date.format("%Y-%m-%d").to_string();

    db::query!(
        "UPDATE holidays
         SET holiday_date = CAST({date_s} AS date), name = {name}, notes = {notes}, updated_at = NOW()
         WHERE id = {id}"
    )
    .update()
    .await?;

    audit::record(
        Some(user.id),
        "holiday_updated",
        r"App\Modules\Hrd\Models\Holiday",
        Some(id),
        Some(&serde_json::json!({ "holiday_date": old_date, "name": old_name })),
        Some(&serde_json::json!({ "holiday_date": date_s, "name": name })),
        Some("Perubahan hari libur nasional"),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", format!("Hari libur {name} berhasil diperbarui."))?;
    Ok(Redirect::back())
}

pub async fn destroy(
    Params(id): Params<i64>,
    Authenticated(user): Authenticated<User>,
    request: Request,
) -> laravel::Result<Redirect> {
    user.require_permission("hrd.manage").await?;
    let existing = db::query!(
        "SELECT TO_CHAR(holiday_date, 'YYYY-MM-DD') AS d, name FROM holidays WHERE id = {id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;
    let old_date: String = existing.try_get("d")?;
    let old_name: String = existing.try_get("name")?;
    if let Ok(old_dt) = NaiveDate::parse_from_str(&old_date, "%Y-%m-%d") {
        governance::assert_date_not_locked(old_dt, "holiday_date").await?;
    }

    db::query!("DELETE FROM holidays WHERE id = {id}")
        .delete()
        .await?;

    audit::record(
        Some(user.id),
        "holiday_deleted",
        r"App\Modules\Hrd\Models\Holiday",
        Some(id),
        Some(&serde_json::json!({ "holiday_date": old_date, "name": old_name })),
        None,
        Some("Penghapusan hari libur nasional"),
        None,
        Some(&request),
    )
    .await?;

    inertia::flash("toast", format!("Hari libur {old_name} berhasil dihapus."))?;
    Ok(Redirect::back())
}

fn parse_date(raw: &str) -> laravel::Result<NaiveDate> {
    match NaiveDate::parse_from_str(raw.trim(), "%Y-%m-%d") {
        Ok(d) => Ok(d),
        Err(_) => invalid!(holiday_date => "Format tanggal harus YYYY-MM-DD."),
    }
}
