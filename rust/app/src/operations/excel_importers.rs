use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::io::Cursor;

use calamine::Reader;
use chrono::{Datelike, Duration, NaiveDate};
use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::audit;
use crate::governance;
use crate::scoring::engine::report_job_progress;

const AUDITABLE_LINE_PROD: &str = r"App\Modules\Production\Models\LineProductionRecord";
const AUDITABLE_LINE_QC: &str = r"App\Modules\Qc\Models\LineQcInspection";
const DEFAULT_TIME_SLOTS: i16 = 24;

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct DefectBreakdownItem {
    pub code: String,
    pub group: String,
    pub label: String,
    pub qty: i32,
    pub pct: String,
}

#[derive(Clone, Debug)]
pub struct ParsedWeeklyTargetEntry {
    pub line_raw: String,
    pub target_date: NaiveDate,
    pub target_per_slot: i32,
    pub time_slots: i16,
    pub daily_target_output: i32,
    pub style_note: Option<String>,
    pub sheet_name: String,
}

#[derive(Clone, Debug)]
pub struct ParsedWeeklyTargetWorkbook {
    pub entries: Vec<ParsedWeeklyTargetEntry>,
    pub sheets_scanned: usize,
    pub warnings: Vec<String>,
}

#[derive(Clone, Debug, Serialize)]
pub struct WeeklyTargetImportReport {
    pub filename: String,
    pub sheets_scanned: usize,
    pub targets_saved: usize,
    pub production_records_updated: usize,
    pub production_records_created_from_finishing: usize,
    pub skipped_locked_dates: usize,
    pub unmatched_lines: Vec<String>,
    pub lines_imported: Vec<String>,
    pub date_min: Option<String>,
    pub date_max: Option<String>,
    pub warnings: Vec<String>,
}

#[derive(Clone, Debug)]
pub struct ParsedQcDefectEntry {
    pub sheet_name: String,
    pub inspection_date: NaiveDate,
    pub line_raw: String,
    pub style_code: Option<String>,
    pub style_tag: Option<String>,
    pub style_raw: Option<String>,
    pub checked_qty: i32,
    pub total_defect_qty: i32,
    pub defect_rate_pct: String,
    pub breakdown: Vec<DefectBreakdownItem>,
}

#[derive(Clone, Debug)]
pub struct ParsedQcDefectWorkbook {
    pub detected_stage: String,
    pub entries: Vec<ParsedQcDefectEntry>,
    pub sheets_scanned: usize,
    pub daily_sheets_imported: usize,
    pub skipped_sheets: Vec<String>,
    pub warnings: Vec<String>,
}

#[derive(Clone, Debug, Serialize)]
pub struct QcDefectImportReport {
    pub filename: String,
    pub stage: String,
    pub sheets_scanned: usize,
    pub daily_sheets_imported: usize,
    pub inspections_saved: usize,
    pub production_synced: usize,
    pub production_waiting_target: usize,
    pub styles_saved: usize,
    pub skipped_locked_dates: usize,
    pub total_checked_qty: i64,
    pub total_defect_qty: i64,
    pub overall_defect_pct: Option<String>,
    pub unmatched_lines: Vec<String>,
    pub lines_imported: Vec<String>,
    pub date_min: Option<String>,
    pub date_max: Option<String>,
    pub warnings: Vec<String>,
}

fn calamine_cell_to_string(cell: &calamine::Data) -> String {
    match cell {
        calamine::Data::Empty => String::new(),
        calamine::Data::String(s) => s.trim().to_string(),
        calamine::Data::Int(i) => i.to_string(),
        calamine::Data::Float(f) => {
            if f.fract().abs() < 1e-9 {
                format!("{}", *f as i64)
            } else {
                f.to_string()
            }
        }
        calamine::Data::Bool(b) => b.to_string(),
        calamine::Data::DateTime(dt) => format!("{}", dt.as_f64().trunc() as i64),
        calamine::Data::DateTimeIso(s) | calamine::Data::DurationIso(s) => s.trim().to_string(),
        calamine::Data::Error(_) => String::new(),
    }
}

type SheetGrid = Vec<Vec<String>>;

fn read_workbook_sheets(bytes: &[u8]) -> Result<Vec<(String, SheetGrid)>, String> {
    let cursor = Cursor::new(bytes.to_vec());
    let mut wb = calamine::open_workbook_auto_from_rs(cursor)
        .map_err(|e| format!("File Excel tidak dapat dibaca ({e}). Pastikan format .xlsx/.xls valid."))?;
    let sheet_names = wb.sheet_names();
    let mut out = Vec::with_capacity(sheet_names.len());
    for sname in sheet_names {
        if let Ok(range) = wb.worksheet_range(&sname) {
            if range.is_empty() {
                out.push((sname, Vec::new()));
                continue;
            }
            let (start_row, start_col) = range.start().unwrap_or((0, 0));
            let mut grid = Vec::with_capacity(start_row as usize + range.height());
            for _ in 0..start_row {
                grid.push(Vec::new());
            }
            for r in range.rows() {
                let mut row_vec = Vec::with_capacity(start_col as usize + r.len());
                for _ in 0..start_col {
                    row_vec.push(String::new());
                }
                for cell in r {
                    row_vec.push(calamine_cell_to_string(cell));
                }
                grid.push(row_vec);
            }
            out.push((sname, grid));
        }
    }
    Ok(out)
}

fn parse_excel_serial(raw: &str) -> Option<NaiveDate> {
    let t = raw.trim();
    if t.is_empty() {
        return None;
    }
    let val = t.parse::<f64>().ok()?;
    if !(30_000.0..=80_000.0).contains(&val) {
        return None;
    }
    let epoch = NaiveDate::from_ymd_opt(1899, 12, 30)?;
    epoch.checked_add_signed(Duration::days(val.trunc() as i64))
}

fn month_name_to_num(token: &str) -> Option<u32> {
    let clean: String = token
        .chars()
        .filter(|c| c.is_ascii_alphabetic())
        .collect::<String>()
        .to_ascii_lowercase();
    match clean.as_str() {
        "jan" | "januari" | "january" => Some(1),
        "feb" | "februari" | "february" | "peb" | "pebruari" => Some(2),
        "mar" | "maret" | "march" => Some(3),
        "apr" | "april" => Some(4),
        "mei" | "may" => Some(5),
        "jun" | "juni" | "june" => Some(6),
        "jul" | "juli" | "july" => Some(7),
        "agu" | "ags" | "agustus" | "aug" | "august" => Some(8),
        "sep" | "sept" | "september" => Some(9),
        "okt" | "oktober" | "oct" | "october" => Some(10),
        "nov" | "november" | "nop" | "nopember" => Some(11),
        "des" | "desember" | "dec" | "december" => Some(12),
        _ => None,
    }
}

fn parse_date_cell(raw: &str, default_year: Option<i32>) -> Option<NaiveDate> {
    let t = raw.trim();
    if t.is_empty() {
        return None;
    }
    if let Some(d) = parse_excel_serial(t) {
        return Some(d);
    }
    let iso_part = t.split('T').next().unwrap_or(t).trim();
    for fmt in ["%Y-%m-%d", "%d-%m-%Y", "%d/%m/%Y", "%Y/%m/%d", "%d.%m.%Y"] {
        if let Ok(d) = NaiveDate::parse_from_str(iso_part, fmt) {
            return Some(d);
        }
    }
    // Support DD-Mon-YYYY, DD Mon YYYY, DD-Mon
    let parts: Vec<&str> = iso_part
        .split(['-', '/', ' ', '.'])
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .collect();
    if parts.len() == 3
        && let Ok(day) = parts[0].parse::<u32>()
        && let Some(month) = month_name_to_num(parts[1])
        && let Ok(mut year) = parts[2].parse::<i32>()
    {
        if year < 100 {
            year += 2000;
        }
        if (2000..=2100).contains(&year) {
            return NaiveDate::from_ymd_opt(year, month, day);
        }
    }
    if parts.len() == 2
        && let Ok(day) = parts[0].parse::<u32>()
        && let Some(month) = month_name_to_num(parts[1])
        && let Some(year) = default_year
    {
        return NaiveDate::from_ymd_opt(year, month, day);
    }
    None
}

fn infer_year_month_from_text(text: &str) -> Option<(i32, u32)> {
    let tokens: Vec<String> = text
        .split(|c: char| !c.is_ascii_alphanumeric())
        .filter(|s| !s.is_empty())
        .map(|s| s.to_string())
        .collect();
    let mut found_year: Option<i32> = None;
    let mut found_month: Option<u32> = None;
    for tok in &tokens {
        if found_year.is_none()
            && tok.len() == 4
            && let Ok(y) = tok.parse::<i32>()
            && (2020..=2040).contains(&y)
        {
            found_year = Some(y);
        }
        if found_month.is_none()
            && let Some(m) = month_name_to_num(tok)
        {
            found_month = Some(m);
        }
    }
    match (found_year, found_month) {
        (Some(y), Some(m)) => Some((y, m)),
        _ => None,
    }
}

fn parse_positive_int(raw: &str) -> Option<i32> {
    let t = raw.trim().replace(',', "");
    if t.is_empty() {
        return None;
    }
    let val = t.parse::<f64>().ok()?;
    if !val.is_finite() {
        return None;
    }
    let rounded = val.round() as i64;
    if rounded > 0 && rounded <= i64::from(i32::MAX) {
        Some(rounded as i32)
    } else {
        None
    }
}

fn parse_nonneg_int(raw: &str) -> Option<i32> {
    let t = raw.trim().replace(',', "");
    if t.is_empty() {
        return None;
    }
    let val = t.parse::<f64>().ok()?;
    if !val.is_finite() {
        return None;
    }
    let rounded = val.round() as i64;
    if (0..=i64::from(i32::MAX)).contains(&rounded) {
        Some(rounded as i32)
    } else {
        None
    }
}

fn parse_filter_month(filter_month: Option<&str>) -> Option<(i32, u32)> {
    let raw = filter_month?.trim();
    if raw.len() < 7 {
        return None;
    }
    let (y_s, m_s) = raw.split_once('-')?;
    let y = y_s.parse::<i32>().ok()?;
    let m = m_s.get(..2)?.parse::<u32>().ok()?;
    if (2000..=2100).contains(&y) && (1..=12).contains(&m) {
        Some((y, m))
    } else {
        None
    }
}

fn matches_filter_month(date: NaiveDate, filter_ym: Option<(i32, u32)>) -> bool {
    match filter_ym {
        Some((y, m)) => date.year() == y && date.month() == m,
        None => true,
    }
}

/// Normalize factory style string such as `"SN18090758941  (LAYOUT)"` into:
/// - canonical `style_code = Some("SN18090758941")` (collapsed whitespace, uppercase, max 60 chars)
/// - optional parenthetical `style_tag = Some("LAYOUT")`
pub fn normalize_style_code(raw: &str) -> (Option<String>, Option<String>) {
    let collapsed = raw.split_whitespace().collect::<Vec<_>>().join(" ");
    let trimmed = collapsed.trim();
    if trimmed.is_empty() || matches!(trimmed, "-" | "." | "," | "N/A") {
        return (None, None);
    }

    let (base_part, tag_part) = if let Some(open_idx) = trimmed.find('(') {
        let before = trimmed[..open_idx].trim();
        let after = trimmed[open_idx + 1..].trim();
        let tag = after.strip_suffix(')').unwrap_or(after).trim();
        let tag_opt = if tag.is_empty() {
            None
        } else {
            Some(tag.to_ascii_uppercase())
        };
        if before.is_empty() {
            (trimmed, None)
        } else {
            (before, tag_opt)
        }
    } else {
        (trimmed, None)
    };

    let code: String = base_part
        .split_whitespace()
        .collect::<Vec<_>>()
        .join(" ")
        .to_ascii_uppercase()
        .chars()
        .take(60)
        .collect();
    if code.is_empty() {
        (None, tag_part)
    } else {
        (Some(code), tag_part)
    }
}

fn is_defect_code(token: &str) -> bool {
    let bytes = token.as_bytes();
    bytes.len() == 3 && bytes[0].is_ascii_alphabetic() && bytes[1].is_ascii_digit() && bytes[2].is_ascii_digit()
}

fn extract_sheet_day(sheet_name: &str) -> Option<u32> {
    let trimmed = sheet_name.trim();
    if trimmed.is_empty() {
        return None;
    }
    let digits: String = trimmed.chars().take_while(|c| c.is_ascii_digit()).collect();
    if digits.is_empty() || digits.len() > 2 {
        return None;
    }
    // Reject MM-DD / DD-MM / DD/MM / DD.MM sheet names so month-day titles are never treated as bare day numbers.
    if let Some(next_ch) = trimmed.chars().nth(digits.len())
        && matches!(next_ch, '-' | '/' | '.')
    {
        return None;
    }
    let day = digits.parse::<u32>().ok()?;
    if (1..=31).contains(&day) { Some(day) } else { None }
}

fn is_summary_sheet_name(sheet_name: &str) -> bool {
    let up = sheet_name.trim().to_ascii_uppercase();
    up.starts_with("WEEKLY")
        || up.starts_with("MONTHLY")
        || up.starts_with("REKAP")
        || up.starts_with("SUMMARY")
        || up.starts_with("TOTAL")
}

fn clean_line_token(raw: &str) -> Option<String> {
    let t = raw.trim();
    if t.is_empty() || matches!(t, "," | "." | "-" | "_") {
        return None;
    }
    let up = t.to_ascii_uppercase();
    if up.contains("TOTAL") || up == "LINE" || up.starts_with("GRAND") || up.starts_with("SUBTOTAL") {
        return None;
    }
    Some(t.to_string())
}

fn push_unique_warning(warnings: &mut Vec<String>, msg: String) {
    if !warnings.iter().any(|w| w == &msg) {
        warnings.push(msg);
    }
}

/// Pure parser for the factory Weekly Target Excel workbook (`weekly target sewing*.xlsx`).
/// Each line block consists of:
/// - Header row: `line | tgl | <date1> | <date2> | ... | ttl | ...`
/// - `hari` row
/// - `<line_no> | target | <qty_per_20_min> ...`
/// - `jam (7) | <slots_per_day, default 24> ...`
/// - `hasil | <daily_target or changeover note e.g. s#981/mini> ...`
pub fn parse_weekly_target_bytes(
    bytes: &[u8],
    filename: &str,
    filter_month: Option<&str>,
) -> Result<ParsedWeeklyTargetWorkbook, String> {
    let sheets = read_workbook_sheets(bytes)?;
    let filter_ym = parse_filter_month(filter_month);
    let default_year = infer_year_month_from_text(filename).map(|(y, _)| y);

    let mut sheets_scanned = 0usize;
    let mut warnings = Vec::new();
    let mut dedup: BTreeMap<(String, NaiveDate), ParsedWeeklyTargetEntry> = BTreeMap::new();

    for (sname, grid) in sheets {
        if grid.is_empty() {
            continue;
        }
        sheets_scanned += 1;
        let mut r = 0usize;
        while r < grid.len() {
            let row = &grid[r];
            let c0 = row.first().map(|s| s.trim().to_ascii_lowercase()).unwrap_or_default();
            let c1 = row.get(1).map(|s| s.trim().to_ascii_lowercase()).unwrap_or_default();

            let is_header = (c0 == "line" || c0.starts_with("line "))
                && (c1 == "tgl" || c1.starts_with("tgl") || c1 == "tanggal" || c1 == "date");
            if !is_header {
                r += 1;
                continue;
            }

            // Parse date columns from col 2 onwards, correcting backward Excel drag-down year typos
            let mut date_cols: Vec<(usize, NaiveDate)> = Vec::new();
            let mut prev_date: Option<NaiveDate> = None;
            for (ci, cell) in row.iter().enumerate().skip(2) {
                let low = cell.trim().to_ascii_lowercase();
                if low.is_empty() || low == "ttl" || low == "total" {
                    continue;
                }
                if let Some(mut d) = parse_date_cell(cell, default_year) {
                    if let Some(prev) = prev_date
                        && d < prev
                        && (prev - d).num_days() > 300
                        && let Some(fixed) = d.with_year(d.year() + 1)
                    {
                        push_unique_warning(
                            &mut warnings,
                            format!(
                                "Sheet '{sname}': typo tahun drag-down Excel dikoreksi otomatis ({} → {}).",
                                d.format("%Y-%m-%d"),
                                fixed.format("%Y-%m-%d")
                            ),
                        );
                        d = fixed;
                    }
                    prev_date = Some(d);
                    date_cols.push((ci, d));
                }
            }

            // Scan immediately following rows for `target`, `jam`, `hasil` within this line block
            let mut target_row_idx: Option<usize> = None;
            let mut jam_row_idx: Option<usize> = None;
            let mut hasil_row_idx: Option<usize> = None;
            let mut line_raw: Option<String> = None;

            let mut scan = r + 1;
            let scan_limit = (r + 8).min(grid.len());
            while scan < scan_limit {
                let srow = &grid[scan];
                let sc0 = srow.first().map(|s| s.trim()).unwrap_or("");
                let sc1 = srow.get(1).map(|s| s.trim().to_ascii_lowercase()).unwrap_or_default();

                // Stop if we encounter the next line header block
                if (sc0.eq_ignore_ascii_case("line") || sc0.to_ascii_lowercase().starts_with("line "))
                    && (sc1 == "tgl" || sc1.starts_with("tgl") || sc1 == "tanggal" || sc1 == "date")
                {
                    break;
                }

                if sc1.starts_with("target") && target_row_idx.is_none() {
                    target_row_idx = Some(scan);
                    if let Some(tok) = clean_line_token(sc0) {
                        line_raw = Some(tok);
                    }
                } else if (sc1.starts_with("jam") || sc1.starts_with("slot")) && jam_row_idx.is_none() {
                    jam_row_idx = Some(scan);
                    if line_raw.is_none()
                        && let Some(tok) = clean_line_token(sc0)
                    {
                        line_raw = Some(tok);
                    }
                } else if (sc1.starts_with("hasil") || sc1 == "total") && hasil_row_idx.is_none() {
                    hasil_row_idx = Some(scan);
                    if line_raw.is_none()
                        && let Some(tok) = clean_line_token(sc0)
                    {
                        line_raw = Some(tok);
                    }
                    scan += 1;
                    break;
                }
                scan += 1;
            }

            if let (Some(line_tok), Some(t_idx)) = (line_raw, target_row_idx)
                && !date_cols.is_empty()
            {
                let t_row = &grid[t_idx];
                let j_row = jam_row_idx.map(|i| &grid[i]);
                let h_row = hasil_row_idx.map(|i| &grid[i]);

                for &(ci, target_date) in &date_cols {
                    if !matches_filter_month(target_date, filter_ym) {
                        continue;
                    }
                    let t_cell = t_row.get(ci).map(|s| s.as_str()).unwrap_or("");
                    let j_cell = j_row.and_then(|jr| jr.get(ci)).map(|s| s.as_str()).unwrap_or("");
                    let h_cell = h_row.and_then(|hr| hr.get(ci)).map(|s| s.as_str()).unwrap_or("");

                    let raw_target_slot = parse_positive_int(t_cell);
                    // Explicit jam = 0 means line did not run that day; do not silently substitute 24 slots.
                    if parse_nonneg_int(j_cell) == Some(0) {
                        continue;
                    }
                    let parsed_slots = parse_positive_int(j_cell)
                        .and_then(|v| i16::try_from(v).ok())
                        .unwrap_or(DEFAULT_TIME_SLOTS);
                    let raw_hasil_int = parse_positive_int(h_cell);

                    let h_trim = h_cell.trim();
                    let style_note = if !h_trim.is_empty() && h_trim.replace(',', "").parse::<f64>().is_err() {
                        Some(h_trim.chars().take(120).collect::<String>())
                    } else {
                        None
                    };

                    let (target_per_slot, time_slots, daily_target_output) = if let Some(tps) = raw_target_slot {
                        (tps, parsed_slots, tps.saturating_mul(i32::from(parsed_slots)))
                    } else if let Some(h_val) = raw_hasil_int {
                        let est_slot = (h_val / i32::from(parsed_slots)).max(1);
                        (est_slot, parsed_slots, h_val)
                    } else {
                        continue;
                    };

                    dedup.insert(
                        (line_tok.clone(), target_date),
                        ParsedWeeklyTargetEntry {
                            line_raw: line_tok.clone(),
                            target_date,
                            target_per_slot,
                            time_slots,
                            daily_target_output,
                            style_note,
                            sheet_name: sname.clone(),
                        },
                    );
                }
            }

            r = scan.max(r + 1);
        }
    }

    let entries: Vec<ParsedWeeklyTargetEntry> = dedup.into_values().collect();
    if entries.is_empty() {
        return Err(
            "Tidak ditemukan jadwal target harian per line (`line | tgl`, `target`, `jam`, `hasil`) pada file Excel."
                .to_string(),
        );
    }

    Ok(ParsedWeeklyTargetWorkbook {
        entries,
        sheets_scanned,
        warnings,
    })
}

struct DefectColumnSpec {
    col_idx: usize,
    code: String,
    group: String,
    label: String,
}

struct QcHeaderLayout {
    qty_col: usize,
    style_col: usize,
    total_defect_col: usize,
    data_start_row: usize,
    defect_cols: Vec<DefectColumnSpec>,
}

fn detect_qc_header_layout(grid: &[Vec<String>]) -> Option<QcHeaderLayout> {
    let limit = grid.len().min(12);
    for r in 0..limit {
        let row = &grid[r];
        let c0 = row.first().map(|s| s.trim().to_ascii_uppercase()).unwrap_or_default();
        if c0 != "LINE" {
            continue;
        }
        let mut style_col = 1usize;
        let mut qty_col = 2usize;
        let mut total_defect_col: Option<usize> = None;
        for (ci, cell) in row.iter().enumerate() {
            let up = cell.to_ascii_uppercase();
            if up.contains("STYLE") {
                style_col = ci;
            } else if up.contains("CHECKED") {
                qty_col = ci;
            } else if up.contains("TOTAL") && up.contains("DEFECT") {
                total_defect_col = Some(ci);
            }
        }
        let tot_col = total_defect_col?;
        if r + 2 >= grid.len() {
            continue;
        }
        let code_row = &grid[r + 1];
        let label_row = &grid[r + 2];

        let mut defect_cols = Vec::new();
        let mut cur_group = String::new();
        for ci in (qty_col + 1)..tot_col {
            if let Some(g) = row.get(ci).map(|s| s.trim()).filter(|s| !s.is_empty()) {
                cur_group = g.split_whitespace().collect::<Vec<_>>().join(" ");
            }
            let code_raw = code_row.get(ci).map(|s| s.trim()).unwrap_or("");
            if is_defect_code(code_raw) {
                let label = label_row
                    .get(ci)
                    .map(|s| s.split_whitespace().collect::<Vec<_>>().join(" "))
                    .filter(|s| !s.is_empty())
                    .unwrap_or_else(|| code_raw.to_ascii_uppercase());
                defect_cols.push(DefectColumnSpec {
                    col_idx: ci,
                    code: code_raw.to_ascii_uppercase(),
                    group: if cur_group.is_empty() {
                        "LAINNYA".to_string()
                    } else {
                        cur_group.clone()
                    },
                    label,
                });
            }
        }

        if !defect_cols.is_empty() {
            return Some(QcHeaderLayout {
                qty_col,
                style_col,
                total_defect_col: tot_col,
                data_start_row: r + 3,
                defect_cols,
            });
        }
    }
    None
}

fn extract_sheet_b2_date(grid: &[Vec<String>], default_year: Option<i32>) -> Option<NaiveDate> {
    for row in grid.iter().take(4) {
        // Check B2 (col 1) and C2 (col 2) first, because A2 often holds a stale template string like "DATE :  27-10-2025"
        for ci in [1usize, 2usize] {
            if let Some(cell) = row.get(ci)
                && let Some(d) = parse_date_cell(cell, default_year)
            {
                return Some(d);
            }
        }
        if let Some(a_cell) = row.first()
            && let Some((_, rhs)) = a_cell.split_once(':')
            && let Some(d) = parse_date_cell(rhs, default_year)
        {
            return Some(d);
        }
    }
    None
}

fn detect_qc_stage_from_sheets_and_filename(
    sheets: &[(String, SheetGrid)],
    filename: &str,
    stage_override: Option<&str>,
) -> String {
    if let Some(ov) = stage_override.map(str::trim) {
        match ov.to_ascii_lowercase().as_str() {
            "finishing" => return "finishing".to_string(),
            "endline" => return "endline".to_string(),
            _ => {}
        }
    }
    let fn_up = filename.to_ascii_uppercase();
    for (_, grid) in sheets.iter().take(6) {
        if let Some(r0) = grid.first() {
            let title = r0.join(" ").to_ascii_uppercase();
            if title.contains("FINISHING") {
                return "finishing".to_string();
            }
            if title.contains("ENDLINE") {
                return "endline".to_string();
            }
        }
    }
    if fn_up.contains("FINISHING") {
        "finishing".to_string()
    } else {
        "endline".to_string()
    }
}

struct RawSheetQcRow {
    line_raw: String,
    style_code: Option<String>,
    style_tag: Option<String>,
    style_raw: Option<String>,
    checked_qty: i32,
    total_defect_qty: i32,
    defect_rate_pct: String,
    breakdown: Vec<DefectBreakdownItem>,
}

/// Pure parser for factory Daily Defect QC Finishing and QC Endline Excel reports.
/// - Auto-detects `finishing` vs `endline` from sheet titles or filename unless overridden.
/// - Skips `WEEKLY*`, `MONTHLY*`, and empty template sheets (`27blm`, `26bebas`).
/// - Cross-checks sheet-name day vs cell `B2` against the workbook's majority `(year, month)`
///   to catch copy-paste date typos (e.g. sheet `05` carrying `2026-11-03`, sheet `30` carrying `2026-11-27`).
/// - Extracts per-code defect breakdowns (`E01..H02` / `F01..H02`) with category groups and descriptions.
pub fn parse_qc_defect_bytes(
    bytes: &[u8],
    filename: &str,
    stage_override: Option<&str>,
    filter_month: Option<&str>,
) -> Result<ParsedQcDefectWorkbook, String> {
    let sheets = read_workbook_sheets(bytes)?;
    let detected_stage = detect_qc_stage_from_sheets_and_filename(&sheets, filename, stage_override);
    let filter_ym = parse_filter_month(filter_month);
    let filename_ym = infer_year_month_from_text(filename);
    let default_year = filename_ym.map(|(y, _)| y);

    let mut sheets_scanned = 0usize;
    let mut skipped_sheets = Vec::new();
    let mut warnings = Vec::new();

    struct CandidateSheet {
        name: String,
        b2_date: Option<NaiveDate>,
        rows: Vec<RawSheetQcRow>,
    }

    let mut candidates: Vec<CandidateSheet> = Vec::new();
    let mut ym_votes: HashMap<(i32, u32), usize> = HashMap::new();

    for (sname, grid) in sheets {
        sheets_scanned += 1;
        if grid.is_empty() {
            skipped_sheets.push(sname);
            continue;
        }
        if is_summary_sheet_name(&sname) {
            skipped_sheets.push(sname);
            continue;
        }
        if let Some(r0) = grid.first() {
            let title_up = r0.join(" ").to_ascii_uppercase();
            if title_up.contains("WEEKLY ") || title_up.contains("MONTHLY ") {
                skipped_sheets.push(sname);
                continue;
            }
        }

        let Some(layout) = detect_qc_header_layout(&grid) else {
            skipped_sheets.push(sname);
            continue;
        };
        let b2_date = extract_sheet_b2_date(&grid, default_year);

        let mut parsed_rows = Vec::new();
        let mut current_line: Option<String> = None;

        for row in grid.iter().skip(layout.data_start_row) {
            let c0_raw = row.first().map(|s| s.trim()).unwrap_or("");
            let c0_up = c0_raw.to_ascii_uppercase();
            if c0_up.contains("TOTAL") || c0_up.starts_with("GRAND") {
                break;
            }
            if let Some(tok) = clean_line_token(c0_raw) {
                current_line = Some(tok);
            }

            let checked_qty = row.get(layout.qty_col).and_then(|s| parse_nonneg_int(s)).unwrap_or(0);

            let mut breakdown = Vec::new();
            let mut sum_defects: i32 = 0;
            for dcol in &layout.defect_cols {
                if let Some(q) = row.get(dcol.col_idx).and_then(|s| parse_positive_int(s)) {
                    sum_defects = sum_defects.saturating_add(q);
                    breakdown.push(DefectBreakdownItem {
                        code: dcol.code.clone(),
                        group: dcol.group.clone(),
                        label: dcol.label.clone(),
                        qty: q,
                        pct: String::new(),
                    });
                }
            }
            let total_col_defects = row
                .get(layout.total_defect_col)
                .and_then(|s| parse_nonneg_int(s))
                .unwrap_or(0);
            let mut total_defect_qty = if sum_defects > 0 {
                if total_col_defects > 0 && total_col_defects != sum_defects {
                    push_unique_warning(
                        &mut warnings,
                        format!(
                            "Sheet '{sname}' Line {}: jumlah rincian defect ({sum_defects}) berbeda dengan kolom TOTAL DEFECT ({total_col_defects}); digunakan nilai terbesar.",
                            current_line.as_deref().unwrap_or("?")
                        ),
                    );
                    total_col_defects.max(sum_defects)
                } else {
                    sum_defects
                }
            } else {
                total_col_defects
            };

            let Some(line_tok) = current_line.clone() else {
                continue;
            };

            if checked_qty <= 0 {
                if total_defect_qty > 0 {
                    push_unique_warning(
                        &mut warnings,
                        format!(
                            "Sheet '{sname}' Line {line_tok}: Total Checked Qty = 0 namun tercatat {total_defect_qty} defect — baris dilewati."
                        ),
                    );
                }
                continue;
            }

            if total_defect_qty > checked_qty {
                push_unique_warning(
                    &mut warnings,
                    format!(
                        "Sheet '{sname}' Line {line_tok}: total defect ({total_defect_qty}) melebihi checked qty ({checked_qty}); dibatasi ke {checked_qty}."
                    ),
                );
                total_defect_qty = checked_qty;
            }

            for item in &mut breakdown {
                item.pct = format!("{:.2}", (f64::from(item.qty) / f64::from(checked_qty)) * 100.0);
            }
            breakdown.sort_by(|a, b| b.qty.cmp(&a.qty).then_with(|| a.code.cmp(&b.code)));

            let style_raw_str = row
                .get(layout.style_col)
                .map(|s| s.trim().to_string())
                .filter(|s| !s.is_empty());
            let (style_code, style_tag) = style_raw_str
                .as_deref()
                .map(normalize_style_code)
                .unwrap_or((None, None));
            let defect_rate_pct = format!("{:.2}", (f64::from(total_defect_qty) / f64::from(checked_qty)) * 100.0);

            parsed_rows.push(RawSheetQcRow {
                line_raw: line_tok,
                style_code,
                style_tag,
                style_raw: style_raw_str,
                checked_qty,
                total_defect_qty,
                defect_rate_pct,
                breakdown,
            });
        }

        if parsed_rows.is_empty() {
            skipped_sheets.push(sname);
            continue;
        }

        if let Some(d) = b2_date {
            *ym_votes.entry((d.year(), d.month())).or_insert(0) += 1;
        }
        candidates.push(CandidateSheet {
            name: sname,
            b2_date,
            rows: parsed_rows,
        });
    }

    let majority_ym: Option<(i32, u32)> = ym_votes
        .into_iter()
        .max_by(|(ym_a, cnt_a), (ym_b, cnt_b)| {
            cnt_a
                .cmp(cnt_b)
                .then_with(|| (Some(*ym_a) == filename_ym).cmp(&(Some(*ym_b) == filename_ym)))
        })
        .map(|(ym, _)| ym)
        .or(filename_ym);

    let mut entries = Vec::new();
    let mut daily_sheets_imported = 0usize;

    for cand in candidates {
        let sheet_day = extract_sheet_day(&cand.name);
        let resolved_date = match (cand.b2_date, sheet_day, majority_ym) {
            (Some(b2), Some(sday), Some((my, mm))) if b2.day() != sday => {
                // Only override B2 when the sheet day disagrees with B2 (classic copy-paste template typo),
                // preserving valid cross-month sheets whose B2 day already matches the sheet name!
                let (ty, tm) = if (b2.year(), b2.month()) != (my, mm) {
                    (my, mm)
                } else {
                    (b2.year(), b2.month())
                };
                if let Some(fixed) = NaiveDate::from_ymd_opt(ty, tm, sday) {
                    push_unique_warning(
                        &mut warnings,
                        format!(
                            "Sheet '{}': tanggal sel B2 ({}) tidak cocok dengan nama sheet, dikoreksi otomatis menjadi {}.",
                            cand.name,
                            b2.format("%Y-%m-%d"),
                            fixed.format("%Y-%m-%d")
                        ),
                    );
                    Some(fixed)
                } else {
                    Some(b2)
                }
            }
            (Some(b2), _, _) => Some(b2),
            (None, Some(sday), Some((my, mm))) => NaiveDate::from_ymd_opt(my, mm, sday),
            _ => None,
        };

        let Some(insp_date) = resolved_date else {
            push_unique_warning(
                &mut warnings,
                format!(
                    "Sheet '{}': tanggal inspeksi tidak dapat dideteksi — dilewati.",
                    cand.name
                ),
            );
            skipped_sheets.push(cand.name);
            continue;
        };

        if !matches_filter_month(insp_date, filter_ym) {
            continue;
        }

        daily_sheets_imported += 1;
        for rr in cand.rows {
            entries.push(ParsedQcDefectEntry {
                sheet_name: cand.name.clone(),
                inspection_date: insp_date,
                line_raw: rr.line_raw,
                style_code: rr.style_code,
                style_tag: rr.style_tag,
                style_raw: rr.style_raw,
                checked_qty: rr.checked_qty,
                total_defect_qty: rr.total_defect_qty,
                defect_rate_pct: rr.defect_rate_pct,
                breakdown: rr.breakdown,
            });
        }
    }

    if entries.is_empty() {
        return Err(
            "Tidak ditemukan data inspeksi QC harian (kolom LINE, TOTAL CHECKED Q'TY, dan kode defect) pada file Excel."
                .to_string(),
        );
    }

    Ok(ParsedQcDefectWorkbook {
        detected_stage,
        entries,
        sheets_scanned,
        daily_sheets_imported,
        skipped_sheets,
        warnings,
    })
}

#[derive(Clone)]
struct DeptLookupRow {
    id: i64,
    code: String,
    name: String,
}

struct LineResolver {
    by_exact_code: HashMap<String, DeptLookupRow>,
    by_exact_name: HashMap<String, DeptLookupRow>,
    sew_line_by_num: HashMap<u32, DeptLookupRow>,
    sew_alt_by_num: HashMap<u32, DeptLookupRow>,
}

impl LineResolver {
    async fn load() -> laravel::Result<Self> {
        let rows = db::query!("SELECT id, code, name FROM departments WHERE is_active = true ORDER BY code ASC")
            .select()
            .await?;

        let mut by_exact_code = HashMap::new();
        let mut by_exact_name = HashMap::new();
        let mut sew_line_by_num = HashMap::new();
        let mut sew_alt_by_num = HashMap::new();

        for r in rows {
            let item = DeptLookupRow {
                id: r.try_get("id")?,
                code: r.try_get("code")?,
                name: r.try_get("name")?,
            };
            let code_up = item.code.trim().to_ascii_uppercase();
            let name_up = item.name.trim().to_ascii_uppercase();
            if let Some(rest) = code_up.strip_prefix("SEW-L")
                && let Ok(num) = rest.parse::<u32>()
            {
                sew_line_by_num.entry(num).or_insert_with(|| item.clone());
            } else if let Some(rest) = code_up.strip_prefix("SEW-A")
                && let Ok(num) = rest.parse::<u32>()
            {
                sew_alt_by_num.entry(num).or_insert_with(|| item.clone());
            }
            by_exact_code.insert(code_up, item.clone());
            by_exact_name.insert(name_up, item);
        }

        Ok(Self {
            by_exact_code,
            by_exact_name,
            sew_line_by_num,
            sew_alt_by_num,
        })
    }

    fn resolve(&self, raw: &str) -> Option<&DeptLookupRow> {
        let clean = raw.trim().to_ascii_uppercase();
        if clean.is_empty() {
            return None;
        }
        if let Some(d) = self.by_exact_code.get(&clean) {
            return Some(d);
        }
        if let Some(d) = self.by_exact_name.get(&clean) {
            return Some(d);
        }
        // Bare number like "2", "02", "16" -> prioritize SEW-L02 over SEW-A02
        if let Ok(num) = clean.parse::<u32>() {
            return self.sew_line_by_num.get(&num).or_else(|| self.sew_alt_by_num.get(&num));
        }
        // "L2", "L02", "LINE 2", "LINE 02", "SEWING L02", "SEWING LINE 2"
        let stripped = clean
            .replace("SEWING", "")
            .replace("LINE", "")
            .replace(['-', '_', ' '], "");
        if let Some(rest) = stripped.strip_prefix('A')
            && let Ok(num) = rest.parse::<u32>()
        {
            return self.sew_alt_by_num.get(&num);
        }
        if let Some(rest) = stripped.strip_prefix('L')
            && let Ok(num) = rest.parse::<u32>()
        {
            return self.sew_line_by_num.get(&num);
        }
        if let Ok(num) = stripped.parse::<u32>() {
            return self.sew_line_by_num.get(&num).or_else(|| self.sew_alt_by_num.get(&num));
        }
        None
    }
}

fn is_date_in_locked_ranges(date: NaiveDate, locked: &[(NaiveDate, NaiveDate, String)]) -> bool {
    locked.iter().any(|(s, e, _)| date >= *s && date <= *e)
}

struct BatchManpowerCache {
    counts: HashMap<(i64, NaiveDate), (i16, i16)>,
}

impl BatchManpowerCache {
    /// Preloads `(standard_manpower, actual_manpower)` for all requested `(department_id, date)` pairs
    /// using 3 bulk SQL queries (employees, movements, attendance) so syncing 250+ rows runs in < 0.1s
    /// with exact parity to `production::resolve_line_manpower`.
    async fn load(pairs: &[(i64, NaiveDate)]) -> laravel::Result<Self> {
        let mut counts = HashMap::new();
        if pairs.is_empty() {
            return Ok(Self { counts });
        }

        let min_date = pairs.iter().map(|(_, d)| *d).min().unwrap();
        let max_date = pairs.iter().map(|(_, d)| *d).max().unwrap();
        let min_str = min_date.format("%Y-%m-%d").to_string();
        let max_str = max_date.format("%Y-%m-%d").to_string();

        let target_depts: HashSet<i64> = pairs.iter().map(|(did, _)| *did).collect();
        let unique_dates: BTreeSet<NaiveDate> = pairs.iter().map(|(_, d)| *d).collect();

        let emp_rows = db::query!(
            "SELECT id, department_id, TO_CHAR(join_date, 'YYYY-MM-DD') AS jd
             FROM employees
             WHERE deleted_at IS NULL
               AND employment_status IN ('active', 'probation')
               AND join_date <= CAST({max_str} AS date)"
        )
        .select()
        .await?;

        struct EmpInfo {
            id: i64,
            dept_id: Option<i64>,
            join_date: NaiveDate,
        }
        let mut emps = Vec::with_capacity(emp_rows.len());
        for r in emp_rows {
            let jd_s: String = r.try_get("jd")?;
            if let Ok(jd) = NaiveDate::parse_from_str(&jd_s, "%Y-%m-%d") {
                emps.push(EmpInfo {
                    id: r.try_get("id")?,
                    dept_id: r.try_get("department_id")?,
                    join_date: jd,
                });
            }
        }

        let mov_rows = db::query!(
            "SELECT employee_id,
                    TO_CHAR(effective_date, 'YYYY-MM-DD') AS eff_d,
                    TO_CHAR(end_date, 'YYYY-MM-DD') AS end_d,
                    to_department_id
             FROM employee_movements
             WHERE effective_date <= CAST({max_str} AS date)
             ORDER BY effective_date DESC, id DESC"
        )
        .select()
        .await?;

        struct MovSpan {
            eff: NaiveDate,
            end: Option<NaiveDate>,
            to_dept: Option<i64>,
        }
        let mut movs_by_emp: HashMap<i64, Vec<MovSpan>> = HashMap::new();
        for r in mov_rows {
            let eid: i64 = r.try_get("employee_id")?;
            let eff_s: String = r.try_get("eff_d")?;
            let end_s: Option<String> = r.try_get("end_d")?;
            if let Ok(eff) = NaiveDate::parse_from_str(&eff_s, "%Y-%m-%d") {
                let end = end_s
                    .as_deref()
                    .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok());
                movs_by_emp.entry(eid).or_default().push(MovSpan {
                    eff,
                    end,
                    to_dept: r.try_get("to_department_id")?,
                });
            }
        }

        let att_rows = db::query!(
            "SELECT DISTINCT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS ad
             FROM attendance_records
             WHERE attendance_date >= CAST({min_str} AS date)
               AND attendance_date <= CAST({max_str} AS date)
               AND status IN ('present', 'late')"
        )
        .select()
        .await?;

        let mut attended: HashSet<(i64, NaiveDate)> = HashSet::with_capacity(att_rows.len());
        for r in att_rows {
            let eid: i64 = r.try_get("employee_id")?;
            let ad_s: String = r.try_get("ad")?;
            if let Ok(ad) = NaiveDate::parse_from_str(&ad_s, "%Y-%m-%d") {
                attended.insert((eid, ad));
            }
        }

        let mut raw_std: HashMap<(i64, NaiveDate), i32> = HashMap::new();
        let mut raw_att: HashMap<(i64, NaiveDate), i32> = HashMap::new();

        for d in &unique_dates {
            for emp in &emps {
                if emp.join_date > *d {
                    continue;
                }
                let mut resolved_dept = emp.dept_id;
                if let Some(spans) = movs_by_emp.get(&emp.id) {
                    for sp in spans {
                        if sp.eff <= *d && sp.end.is_none_or(|e| e >= *d) {
                            resolved_dept = sp.to_dept.or(emp.dept_id);
                            break;
                        }
                    }
                }
                if let Some(did) = resolved_dept
                    && target_depts.contains(&did)
                {
                    *raw_std.entry((did, *d)).or_insert(0) += 1;
                    if attended.contains(&(emp.id, *d)) {
                        *raw_att.entry((did, *d)).or_insert(0) += 1;
                    }
                }
            }
        }

        for &(did, d) in pairs {
            let std_mp = raw_std
                .get(&(did, d))
                .copied()
                .unwrap_or(0)
                .clamp(1, i32::from(i16::MAX)) as i16;
            let att_raw = raw_att.get(&(did, d)).copied().unwrap_or(0);
            let act_mp = if att_raw > 0 {
                att_raw.clamp(1, i32::from(i16::MAX)) as i16
            } else {
                std_mp
            };
            counts.insert((did, d), (std_mp, act_mp));
        }

        Ok(Self { counts })
    }

    fn get(&self, dept_id: i64, date: NaiveDate) -> (i16, i16) {
        self.counts.get(&(dept_id, date)).copied().unwrap_or((1, 1))
    }
}

/// Import factory Weekly Target Excel file into `line_production_targets` and synchronize
/// `line_production_records` (updating targets on existing rows, or creating production rows
/// automatically when QC Finishing data already exists for that line & date).
pub async fn import_weekly_target_bytes_with_progress(
    bytes: &[u8],
    filename: &str,
    filter_month: Option<&str>,
    actor_id: i64,
    request: Option<&Request>,
    progress_key: Option<&str>,
) -> laravel::Result<WeeklyTargetImportReport> {
    report_job_progress(
        progress_key,
        15,
        0,
        0,
        Some(filename.to_string()),
        "running",
        "Membaca jadwal Weekly Target per line dari file Excel...",
    );

    let parsed = match parse_weekly_target_bytes(bytes, filename, filter_month) {
        Ok(p) => p,
        Err(msg) => {
            report_job_progress(progress_key, 100, 0, 0, None, "failed", &msg);
            invalid!(target_file => msg);
        }
    };

    let resolver = LineResolver::load().await?;
    let locked_ranges = governance::locked_date_ranges().await?;

    let mut unmatched_set: BTreeSet<String> = BTreeSet::new();
    let mut resolved_rows: Vec<(DeptLookupRow, ParsedWeeklyTargetEntry)> = Vec::new();
    let mut skipped_locked = 0usize;

    for entry in parsed.entries {
        if is_date_in_locked_ranges(entry.target_date, &locked_ranges) {
            skipped_locked += 1;
            continue;
        }
        match resolver.resolve(&entry.line_raw) {
            Some(dept) => resolved_rows.push((dept.clone(), entry)),
            None => {
                unmatched_set.insert(entry.line_raw);
            }
        }
    }

    if resolved_rows.is_empty() && skipped_locked == 0 {
        let msg = if !unmatched_set.is_empty() {
            format!(
                "Tidak ada kode line yang cocok di master departemen ({}).",
                unmatched_set.into_iter().collect::<Vec<_>>().join(", ")
            )
        } else {
            "Tidak ada data Weekly Target yang cocok dengan filter bulan.".to_string()
        };
        report_job_progress(progress_key, 100, 0, 0, None, "failed", &msg);
        invalid!(target_file => msg);
    }

    report_job_progress(
        progress_key,
        35,
        0,
        resolved_rows.len(),
        Some(filename.to_string()),
        "running",
        "Memuat data manpower HRD & QC Finishing untuk sinkronisasi otomatis...",
    );

    let pairs: Vec<(i64, NaiveDate)> = resolved_rows.iter().map(|(d, e)| (d.id, e.target_date)).collect();
    let mp_cache = BatchManpowerCache::load(&pairs).await?;

    // Preload finishing QC aggregates in range so we can create missing line_production_records cleanly
    let mut finishing_agg: HashMap<(i64, NaiveDate), (i32, Option<String>)> = HashMap::new();
    if let (Some(min_d), Some(max_d)) = (
        resolved_rows.iter().map(|(_, e)| e.target_date).min(),
        resolved_rows.iter().map(|(_, e)| e.target_date).max(),
    ) {
        let min_s = min_d.format("%Y-%m-%d").to_string();
        let max_s = max_d.format("%Y-%m-%d").to_string();
        let f_rows = db::query!(
            "SELECT department_id,
                    TO_CHAR(inspection_date, 'YYYY-MM-DD') AS d,
                    COALESCE(SUM(inspection_qty), 0)::int AS total_qty,
                    LEFT(STRING_AGG(DISTINCT NULLIF(TRIM(style_code), ''), ' / ' ORDER BY NULLIF(TRIM(style_code), '')), 60) AS style_code
             FROM line_qc_inspections
             WHERE stage = 'finishing'
               AND employee_id IS NULL
               AND inspection_date >= CAST({min_s} AS date)
               AND inspection_date <= CAST({max_s} AS date)
             GROUP BY department_id, inspection_date"
        )
        .select()
        .await?;
        for fr in f_rows {
            let did: i64 = fr.try_get("department_id")?;
            let ds: String = fr.try_get("d")?;
            let qty: i32 = fr.try_get("total_qty")?;
            let st: Option<String> = fr.try_get("style_code")?;
            if let Ok(dt) = NaiveDate::parse_from_str(&ds, "%Y-%m-%d")
                && qty > 0
            {
                finishing_agg.insert((did, dt), (qty, st));
            }
        }
    }

    let total = resolved_rows.len();
    let source_fn: String = filename.chars().take(255).collect();
    let progress_key_owned = progress_key.map(str::to_string);

    let (
        targets_saved,
        production_records_updated,
        production_records_created_from_finishing,
        lines_imported,
        min_date,
        max_date,
    ) = db::transaction(async move |tx| {
        let mut targets_saved = 0usize;
        let mut production_records_updated = 0usize;
        let mut production_records_created_from_finishing = 0usize;
        let mut lines_imported: BTreeSet<String> = BTreeSet::new();
        let mut min_date: Option<NaiveDate> = None;
        let mut max_date: Option<NaiveDate> = None;

        for (idx, (dept, entry)) in resolved_rows.into_iter().enumerate() {
            let did = dept.id;
            let date_str = entry.target_date.format("%Y-%m-%d").to_string();
            let tps = entry.target_per_slot;
            let slots = entry.time_slots;
            let daily_target = entry.daily_target_output;
            let style_note = entry.style_note.clone();

            db::query!(
                tx,
                "INSERT INTO line_production_targets
                    (department_id, target_date, target_per_slot, time_slots, daily_target_output,
                     style_note, source_filename, imported_by, created_at, updated_at)
                 VALUES
                    ({did}, CAST({date_str} AS date), {tps}, {slots}, {daily_target},
                     {style_note}, {source_fn}, {actor_id}, NOW(), NOW())
                 ON CONFLICT (department_id, target_date) DO UPDATE SET
                    target_per_slot = EXCLUDED.target_per_slot,
                    time_slots = EXCLUDED.time_slots,
                    daily_target_output = EXCLUDED.daily_target_output,
                    style_note = EXCLUDED.style_note,
                    source_filename = EXCLUDED.source_filename,
                    imported_by = EXCLUDED.imported_by,
                    updated_at = NOW()"
            )
            .insert()
            .await?;

            targets_saved += 1;
            lines_imported.insert(dept.code.clone());
            min_date = Some(min_date.map_or(entry.target_date, |m| m.min(entry.target_date)));
            max_date = Some(max_date.map_or(entry.target_date, |m| m.max(entry.target_date)));

            // Auto-sync line_production_records (avoid duplicating or silently leaving stale rows)
            let existing_prod_id: Option<i64> = db::query!(
                tx,
                "SELECT id FROM line_production_records
                 WHERE department_id = {did}
                   AND record_date = CAST({date_str} AS date)
                 ORDER BY CASE WHEN output_source = 'qc_finishing' THEN 0 ELSE 1 END, id DESC
                 LIMIT 1"
            )
            .scalar()
            .await?;

            if let Some(prod_id) = existing_prod_id {
                let sync_note_opt = style_note
                    .as_ref()
                    .map(|sn| format!("Target harian {tps}×{slots}={daily_target} pcs (Catatan: {sn})"));
                db::query!(
                    tx,
                    "UPDATE line_production_records
                     SET target_output = {daily_target},
                         target_per_slot = {tps},
                         time_slots = {slots},
                         notes = CASE
                             WHEN notes ILIKE '%Menunggu impor Weekly Target%' THEN COALESCE({sync_note_opt}, 'Disinkronkan otomatis dari QC Finishing & Weekly Target')
                             ELSE notes
                         END,
                         updated_at = NOW()
                     WHERE id = {prod_id}"
                )
                .update()
                .await?;
                production_records_updated += 1;
            } else if let Some((fin_qty, fin_style)) = finishing_agg.get(&(did, entry.target_date)) {
                let (std_mp, act_mp) = mp_cache.get(did, entry.target_date);
                let act_out = *fin_qty;
                let st_opt = fin_style.clone();
                let note_str = match &style_note {
                    Some(sn) => format!("Disinkronkan otomatis dari QC Finishing & Weekly Target (Catatan: {sn})"),
                    None => "Disinkronkan otomatis dari QC Finishing & Weekly Target".to_string(),
                };
                db::query!(
                    tx,
                    "INSERT INTO line_production_records
                        (department_id, style_code, record_date, target_output, actual_output,
                         target_per_slot, time_slots, output_source,
                         standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes,
                         rework_qty, notes, recorded_by, created_at, updated_at)
                     VALUES
                        ({did}, {st_opt}, CAST({date_str} AS date), {daily_target}, {act_out},
                         {tps}, {slots}, 'qc_finishing',
                         {std_mp}, {act_mp}, 480, 480,
                         0, {note_str}, {actor_id}, NOW(), NOW())"
                )
                .insert()
                .await?;
                production_records_created_from_finishing += 1;
            }

            if idx % 20 == 0 || idx + 1 == total {
                let pct = 35 + (((idx + 1) * 60) / total.max(1)) as u8;
                report_job_progress(
                    progress_key_owned.as_deref(),
                    pct.min(95),
                    idx + 1,
                    total,
                    Some(format!("{} · {}", dept.code, date_str)),
                    "running",
                    format!("Menyimpan target harian ({}/{})...", idx + 1, total),
                );
            }
        }

        Ok((
            targets_saved,
            production_records_updated,
            production_records_created_from_finishing,
            lines_imported,
            min_date,
            max_date,
        ))
    })
    .await?;

    let report = WeeklyTargetImportReport {
        filename: filename.to_string(),
        sheets_scanned: parsed.sheets_scanned,
        targets_saved,
        production_records_updated,
        production_records_created_from_finishing,
        skipped_locked_dates: skipped_locked,
        unmatched_lines: unmatched_set.into_iter().collect(),
        lines_imported: lines_imported.into_iter().collect(),
        date_min: min_date.map(|d| d.format("%Y-%m-%d").to_string()),
        date_max: max_date.map(|d| d.format("%Y-%m-%d").to_string()),
        warnings: parsed.warnings,
    };

    let audit_payload = json!({
        "filename": report.filename,
        "targets_saved": report.targets_saved,
        "production_records_updated": report.production_records_updated,
        "production_records_created_from_finishing": report.production_records_created_from_finishing,
        "skipped_locked_dates": report.skipped_locked_dates,
        "lines_imported": report.lines_imported,
        "date_min": report.date_min,
        "date_max": report.date_max,
        "warnings_count": report.warnings.len(),
    });
    audit::record(
        Some(actor_id),
        "line_weekly_target_imported",
        AUDITABLE_LINE_PROD,
        None,
        None,
        Some(&audit_payload),
        Some(&format!("Impor Excel Weekly Target Produksi ({filename})")),
        None,
        request,
    )
    .await?;

    report_job_progress(
        progress_key,
        100,
        total,
        total,
        None,
        "done",
        format!("Impor Weekly Target selesai: {targets_saved} target harian tersimpan."),
    );

    Ok(report)
}

/// Import factory Daily Defect QC Finishing or QC Endline Excel workbook into `line_qc_inspections`
/// with full per-code `defect_breakdown_json`.
/// - When `stage == "finishing"`: automatically updates/creates `line_production_records` so
///   authoritative clean output (`actual_output`) and `style_code` always come from QC Finishing,
///   pulling `target_output` from `line_production_targets` when available.
/// - When `stage == "endline"`: stores Endline inspection + defects only and NEVER mutates
///   `line_production_records.actual_output`.
pub async fn import_qc_defect_bytes_with_progress(
    bytes: &[u8],
    filename: &str,
    stage_override: Option<&str>,
    filter_month: Option<&str>,
    actor_id: i64,
    request: Option<&Request>,
    progress_key: Option<&str>,
) -> laravel::Result<QcDefectImportReport> {
    report_job_progress(
        progress_key,
        15,
        0,
        0,
        Some(filename.to_string()),
        "running",
        "Membaca seluruh sheet harian Daily Defect QC...",
    );

    let parsed = match parse_qc_defect_bytes(bytes, filename, stage_override, filter_month) {
        Ok(p) => p,
        Err(msg) => {
            report_job_progress(progress_key, 100, 0, 0, None, "failed", &msg);
            invalid!(qc_file => msg);
        }
    };

    let stage = parsed.detected_stage.clone();
    let resolver = LineResolver::load().await?;
    let locked_ranges = governance::locked_date_ranges().await?;

    let mut unmatched_set: BTreeSet<String> = BTreeSet::new();
    let mut grouped: BTreeMap<(i64, NaiveDate), (DeptLookupRow, Vec<ParsedQcDefectEntry>)> = BTreeMap::new();
    let mut skipped_locked = 0usize;

    for entry in parsed.entries {
        if is_date_in_locked_ranges(entry.inspection_date, &locked_ranges) {
            skipped_locked += 1;
            continue;
        }
        match resolver.resolve(&entry.line_raw) {
            Some(dept) => {
                grouped
                    .entry((dept.id, entry.inspection_date))
                    .or_insert_with(|| (dept.clone(), Vec::new()))
                    .1
                    .push(entry);
            }
            None => {
                unmatched_set.insert(entry.line_raw);
            }
        }
    }

    if grouped.is_empty() && skipped_locked == 0 {
        let msg = if !unmatched_set.is_empty() {
            format!(
                "Tidak ada kode line yang cocok di master departemen ({}).",
                unmatched_set.into_iter().collect::<Vec<_>>().join(", ")
            )
        } else {
            "Tidak ada data inspeksi QC yang cocok dengan filter bulan.".to_string()
        };
        report_job_progress(progress_key, 100, 0, 0, None, "failed", &msg);
        invalid!(qc_file => msg);
    }

    let is_finishing = stage == "finishing";
    let pairs: Vec<(i64, NaiveDate)> = grouped.keys().copied().collect();

    let mp_cache = if is_finishing {
        report_job_progress(
            progress_key,
            30,
            0,
            pairs.len(),
            Some(filename.to_string()),
            "running",
            "Memuat manpower HRD & jadwal Weekly Target untuk sinkronisasi output produksi...",
        );
        Some(BatchManpowerCache::load(&pairs).await?)
    } else {
        None
    };

    // Preload line_production_targets in date range when importing QC Finishing
    struct TargetSpec {
        target_per_slot: i32,
        time_slots: i16,
        daily_target_output: i32,
        style_note: Option<String>,
    }
    let mut targets_map: HashMap<(i64, NaiveDate), TargetSpec> = HashMap::new();
    if is_finishing
        && let (Some(min_d), Some(max_d)) = (pairs.iter().map(|(_, d)| *d).min(), pairs.iter().map(|(_, d)| *d).max())
    {
        let min_s = min_d.format("%Y-%m-%d").to_string();
        let max_s = max_d.format("%Y-%m-%d").to_string();
        let t_rows = db::query!(
            "SELECT department_id,
                    TO_CHAR(target_date, 'YYYY-MM-DD') AS d,
                    target_per_slot, time_slots, daily_target_output, style_note
             FROM line_production_targets
             WHERE target_date >= CAST({min_s} AS date)
               AND target_date <= CAST({max_s} AS date)"
        )
        .select()
        .await?;
        for tr in t_rows {
            let did: i64 = tr.try_get("department_id")?;
            let ds: String = tr.try_get("d")?;
            if let Ok(dt) = NaiveDate::parse_from_str(&ds, "%Y-%m-%d") {
                targets_map.insert(
                    (did, dt),
                    TargetSpec {
                        target_per_slot: tr.try_get("target_per_slot")?,
                        time_slots: tr.try_get("time_slots")?,
                        daily_target_output: tr.try_get("daily_target_output")?,
                        style_note: tr.try_get("style_note")?,
                    },
                );
            }
        }
    }

    let total_groups = grouped.len();
    let stage_tx = stage.clone();
    let progress_key_owned = progress_key.map(str::to_string);

    let (
        inspections_saved,
        production_synced,
        production_waiting_target,
        total_checked_qty,
        total_defect_qty,
        unique_styles,
        lines_imported,
        min_date,
        max_date,
    ) = db::transaction(async move |tx| {
        let mut inspections_saved = 0usize;
        let mut production_synced = 0usize;
        let mut production_waiting_target = 0usize;
        let mut total_checked_qty: i64 = 0;
        let mut total_defect_qty: i64 = 0;
        let mut unique_styles: BTreeSet<String> = BTreeSet::new();
        let mut lines_imported: BTreeSet<String> = BTreeSet::new();
        let mut min_date: Option<NaiveDate> = None;
        let mut max_date: Option<NaiveDate> = None;

        for (idx, ((did, insp_date), (dept, day_entries))) in grouped.into_iter().enumerate() {
            let date_str = insp_date.format("%Y-%m-%d").to_string();

            // Idempotently replace only imported / zero-rework rows of this exact stage for (department_id, inspection_date),
            // preserving any manual line QC rows carrying rework_qty > 0.
            db::query!(
                tx,
                "DELETE FROM line_qc_inspections
                 WHERE department_id = {did}
                   AND inspection_date = CAST({date_str} AS date)
                   AND stage = {stage_tx}
                   AND employee_id IS NULL
                   AND (rework_qty = 0 OR notes LIKE 'Impor Excel QC %')"
            )
            .delete()
            .await?;

            let mut day_checked_sum: i32 = 0;
            let mut day_styles: Vec<String> = Vec::new();
            let mut day_tags: Vec<String> = Vec::new();

            for entry in day_entries {
                let iqty = entry.checked_qty;
                let dqty = entry.total_defect_qty;
                let st_code = entry.style_code.clone();
                if let Some(ref sc) = st_code {
                    unique_styles.insert(sc.clone());
                    if !day_styles.contains(sc) {
                        day_styles.push(sc.clone());
                    }
                }
                if let Some(ref tg) = entry.style_tag
                    && !day_tags.contains(tg)
                {
                    day_tags.push(tg.clone());
                }

                let breakdown_val = serde_json::to_value(&entry.breakdown).unwrap_or_else(|_| json!([]));
                let breakdown_str = breakdown_val.to_string();
                let note_str = match &entry.style_tag {
                    Some(tg) => format!(
                        "Impor Excel QC {} (Sheet {}, Tag: {})",
                        if is_finishing { "Finishing" } else { "Endline" },
                        entry.sheet_name,
                        tg
                    ),
                    None => format!(
                        "Impor Excel QC {} (Sheet {})",
                        if is_finishing { "Finishing" } else { "Endline" },
                        entry.sheet_name
                    ),
                };

                db::query!(
                    tx,
                    "INSERT INTO line_qc_inspections
                        (department_id, style_code, inspection_date, stage,
                         inspection_qty, defect_qty, rework_qty, defect_breakdown_json,
                         inspector_id, notes, created_at, updated_at)
                     VALUES
                        ({did}, {st_code}, CAST({date_str} AS date), {stage_tx},
                         {iqty}, {dqty}, 0, CAST({breakdown_str} AS json),
                         {actor_id}, {note_str}, NOW(), NOW())"
                )
                .insert()
                .await?;

                inspections_saved += 1;
                day_checked_sum = day_checked_sum.saturating_add(iqty);
                total_checked_qty += i64::from(iqty);
                total_defect_qty += i64::from(dqty);
            }

            lines_imported.insert(dept.code.clone());
            min_date = Some(min_date.map_or(insp_date, |m| m.min(insp_date)));
            max_date = Some(max_date.map_or(insp_date, |m| m.max(insp_date)));

            // Authoritative clean output sync: ONLY when stage == "finishing"
            if is_finishing && day_checked_sum > 0 {
                let (std_mp, act_mp) = mp_cache.as_ref().map(|c| c.get(did, insp_date)).unwrap_or((1, 1));
                let combined_style: Option<String> = if day_styles.is_empty() {
                    None
                } else {
                    Some(day_styles.join(" / ").chars().take(60).collect())
                };
                let target_spec = targets_map.get(&(did, insp_date));

                // Prefer updating an existing `qc_finishing` row (or single existing row); if multiple manual rows
                // exist, clean up duplicate `qc_finishing` rows so day totals are never double-counted.
                let existing_prod_rows = db::query!(
                    tx,
                    "SELECT id, output_source FROM line_production_records
                     WHERE department_id = {did}
                       AND record_date = CAST({date_str} AS date)
                     ORDER BY CASE WHEN output_source = 'qc_finishing' THEN 0 ELSE 1 END, id DESC"
                )
                .select()
                .await?;

                let existing_prod_id: Option<i64> = existing_prod_rows
                    .first()
                    .map(|r| r.try_get::<i64>("id"))
                    .transpose()?;

                if existing_prod_rows.len() > 1 {
                    for extra in existing_prod_rows.iter().skip(1) {
                        let extra_id: i64 = extra.try_get("id")?;
                        let extra_src: Option<String> = extra.try_get("output_source")?;
                        if extra_src.as_deref() == Some("qc_finishing") {
                            db::query!(tx, "DELETE FROM line_production_records WHERE id = {extra_id}")
                                .delete()
                                .await?;
                        }
                    }
                }

                if let Some(prod_id) = existing_prod_id {
                    if let Some(ts) = target_spec {
                        let tgt = ts.daily_target_output;
                        let tps = ts.target_per_slot;
                        let slots = ts.time_slots;
                        db::query!(
                            tx,
                            "UPDATE line_production_records
                             SET actual_output = {day_checked_sum},
                                 target_output = {tgt},
                                 target_per_slot = {tps},
                                 time_slots = {slots},
                                 style_code = COALESCE({combined_style}, style_code),
                                 output_source = 'qc_finishing',
                                 standard_manpower = {std_mp},
                                 actual_manpower = {act_mp},
                                 updated_at = NOW()
                             WHERE id = {prod_id}"
                        )
                        .update()
                        .await?;
                    } else {
                        db::query!(
                            tx,
                            "UPDATE line_production_records
                             SET actual_output = {day_checked_sum},
                                 style_code = COALESCE({combined_style}, style_code),
                                 output_source = 'qc_finishing',
                                 standard_manpower = {std_mp},
                                 actual_manpower = {act_mp},
                                 updated_at = NOW()
                             WHERE id = {prod_id}"
                        )
                        .update()
                        .await?;
                    }
                } else if let Some(ts) = target_spec {
                    let tgt = ts.daily_target_output;
                    let tps = ts.target_per_slot;
                    let slots = ts.time_slots;
                    let note_str = match (&ts.style_note, day_tags.first()) {
                        (Some(sn), Some(tg)) => {
                            format!("Disinkronkan otomatis dari QC Finishing & Weekly Target (Tag: {tg}, Catatan: {sn})")
                        }
                        (Some(sn), None) => {
                            format!("Disinkronkan otomatis dari QC Finishing & Weekly Target (Catatan: {sn})")
                        }
                        (None, Some(tg)) => {
                            format!("Disinkronkan otomatis dari QC Finishing & Weekly Target (Tag: {tg})")
                        }
                        (None, None) => "Disinkronkan otomatis dari QC Finishing & Weekly Target".to_string(),
                    };
                    db::query!(
                        tx,
                        "INSERT INTO line_production_records
                            (department_id, style_code, record_date, target_output, actual_output,
                             target_per_slot, time_slots, output_source,
                             standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes,
                             rework_qty, notes, recorded_by, created_at, updated_at)
                         VALUES
                            ({did}, {combined_style}, CAST({date_str} AS date), {tgt}, {day_checked_sum},
                             {tps}, {slots}, 'qc_finishing',
                             {std_mp}, {act_mp}, 480, 480,
                             0, {note_str}, {actor_id}, NOW(), NOW())"
                    )
                    .insert()
                    .await?;
                } else {
                    // Store target_output = 0 (waiting for Weekly Target) instead of fabricating target = actual (100% score).
                    let note_str = "Output aktual dari QC Finishing (Menunggu impor Weekly Target)".to_string();
                    db::query!(
                        tx,
                        "INSERT INTO line_production_records
                            (department_id, style_code, record_date, target_output, actual_output,
                             output_source,
                             standard_manpower, actual_manpower, standard_working_minutes, actual_working_minutes,
                             rework_qty, notes, recorded_by, created_at, updated_at)
                         VALUES
                            ({did}, {combined_style}, CAST({date_str} AS date), 0, {day_checked_sum},
                             'qc_finishing',
                             {std_mp}, {act_mp}, 480, 480,
                             0, {note_str}, {actor_id}, NOW(), NOW())"
                    )
                    .insert()
                    .await?;
                    production_waiting_target += 1;
                }
                production_synced += 1;
            }

            if idx % 15 == 0 || idx + 1 == total_groups {
                let pct = 30 + (((idx + 1) * 62) / total_groups.max(1)) as u8;
                report_job_progress(
                    progress_key_owned.as_deref(),
                    pct.min(95),
                    idx + 1,
                    total_groups,
                    Some(format!("{} · {}", dept.code, date_str)),
                    "running",
                    format!(
                        "Menyimpan data QC {} ({}/{})...",
                        if is_finishing { "Finishing" } else { "Endline" },
                        idx + 1,
                        total_groups
                    ),
                );
            }
        }

        Ok((
            inspections_saved,
            production_synced,
            production_waiting_target,
            total_checked_qty,
            total_defect_qty,
            unique_styles,
            lines_imported,
            min_date,
            max_date,
        ))
    })
    .await?;

    // Persist discovered styles cleanly into master `styles` table
    let mut styles_saved = 0usize;
    for st in &unique_styles {
        if crate::operations::upsert_style_code(Some(st), actor_id)
            .await?
            .is_some()
        {
            styles_saved += 1;
        }
    }

    let overall_defect_pct = if total_checked_qty > 0 {
        Some(format!(
            "{:.2}",
            (total_defect_qty as f64 / total_checked_qty as f64) * 100.0
        ))
    } else {
        None
    };

    let report = QcDefectImportReport {
        filename: filename.to_string(),
        stage: stage.clone(),
        sheets_scanned: parsed.sheets_scanned,
        daily_sheets_imported: parsed.daily_sheets_imported,
        inspections_saved,
        production_synced,
        production_waiting_target,
        styles_saved,
        skipped_locked_dates: skipped_locked,
        total_checked_qty,
        total_defect_qty,
        overall_defect_pct,
        unmatched_lines: unmatched_set.into_iter().collect(),
        lines_imported: lines_imported.into_iter().collect(),
        date_min: min_date.map(|d| d.format("%Y-%m-%d").to_string()),
        date_max: max_date.map(|d| d.format("%Y-%m-%d").to_string()),
        warnings: parsed.warnings,
    };

    let audit_payload = json!({
        "filename": report.filename,
        "stage": report.stage,
        "daily_sheets_imported": report.daily_sheets_imported,
        "inspections_saved": report.inspections_saved,
        "production_synced": report.production_synced,
        "production_waiting_target": report.production_waiting_target,
        "total_checked_qty": report.total_checked_qty,
        "total_defect_qty": report.total_defect_qty,
        "overall_defect_pct": report.overall_defect_pct,
        "lines_imported": report.lines_imported,
        "date_min": report.date_min,
        "date_max": report.date_max,
        "warnings_count": report.warnings.len(),
    });
    audit::record(
        Some(actor_id),
        "line_qc_defect_imported",
        AUDITABLE_LINE_QC,
        None,
        None,
        Some(&audit_payload),
        Some(&format!(
            "Impor Excel Daily Defect QC {} ({filename})",
            if is_finishing { "Finishing" } else { "Endline" }
        )),
        None,
        request,
    )
    .await?;

    report_job_progress(
        progress_key,
        100,
        total_groups,
        total_groups,
        None,
        "done",
        format!(
            "Impor QC {} selesai: {} inspeksi tersimpan.",
            if is_finishing { "Finishing" } else { "Endline" },
            inspections_saved
        ),
    );

    Ok(report)
}
