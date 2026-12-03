use std::collections::{HashMap, HashSet};

use chrono::{Duration, NaiveDate};
use laravel::db;
use serde::Serialize;

use crate::hrd::{AttendanceStatus, DisciplinaryLetterType};

const CANONICAL_INDICATORS: [(&str, &str, i128); 7] = [
    ("HRD-ATT", "Attendance", 2500),
    ("HRD-PNC", "Punctuality", 2000),
    ("HRD-DSP", "Disciplinary Record", 2000),
    ("HRD-REG", "Company Regulation Compliance", 1000),
    ("HRD-TRN", "Training Completion", 1000),
    ("HRD-ADM", "Administrative Compliance", 500),
    ("HRD-WHC", "Working Hour Compliance", 1000),
];

#[derive(Clone, Debug, Serialize)]
pub struct IndicatorScore {
    pub code: String,
    pub name: String,
    pub weight_pct: String,
    pub score: Option<String>,
    pub weighted_score: Option<String>,
    pub detail: String,
}

#[derive(Clone, Debug, Default, Serialize)]
pub struct HrdMetrics {
    pub scheduled_working_days: usize,
    pub attendance_records_count: usize,
    pub attended_days: usize,
    pub present_on_time_days: usize,
    pub late_days: usize,
    pub total_late_minutes: i64,
    pub excused_leave_days: usize,
    pub sick_verified_days: usize,
    pub unexcused_absent_days: usize,
    pub active_disciplinary_count: usize,
    pub mandatory_trainings_total: usize,
    pub mandatory_trainings_completed: usize,
    pub core_documents_fulfilled: usize,
    pub expected_attended_minutes: i64,
    pub compliant_worked_minutes: i64,
    pub uncapped_total_score: Option<String>,
    pub alpha_score_cap: Option<String>,
    pub alpha_score_cap_applied: bool,
}

#[derive(Clone, Debug, Serialize)]
pub struct HrdEvaluation {
    pub is_complete: bool,
    pub status: &'static str,
    pub total_score: Option<String>,
    pub missing_reasons: Vec<String>,
    pub indicators: Vec<IndicatorScore>,
    pub metrics: HrdMetrics,
    pub profile_code: Option<String>,
}

struct EmployeeOrg {
    department_id: i64,
    section_id: Option<i64>,
    position_id: i64,
    job_family: Option<String>,
}

struct ProfileRow {
    id: i64,
    code: String,
    department_id: Option<i64>,
    section_id: Option<i64>,
    position_id: Option<i64>,
    job_family: String,
}

struct IndicatorOverride {
    code: String,
    name: String,
    weight_e2: i128,
}

struct ScheduleEntry {
    work_date: NaiveDate,
    scheduled_minutes: i64,
}

struct RecordEntry {
    status: Option<AttendanceStatus>,
    late_minutes: i64,
    actual_work_minutes: i64,
}

struct DisciplinaryEntry {
    letter_type: DisciplinaryLetterType,
    letter_number: String,
}

/// Evaluate all 7 HRD indicators for a single employee in `[period_start, period_end]`.
pub async fn evaluate_employee(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<Option<HrdEvaluation>> {
    let mut map = evaluate_employees_batch(&[employee_id], period_start, period_end).await?;
    Ok(map.remove(&employee_id))
}

/// Evaluate all 7 HRD indicators for any batch of employees in a constant number of
/// PostgreSQL queries, using exact fixed-point decimal arithmetic matching PHP `bcmath`.
pub async fn evaluate_employees_batch(
    employee_ids: &[i64],
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<HashMap<i64, HrdEvaluation>> {
    if employee_ids.is_empty() {
        return Ok(HashMap::new());
    }

    let ids_json = serde_json::to_string(employee_ids)?;
    let start_str = period_start.format("%Y-%m-%d").to_string();
    let end_str = period_end.format("%Y-%m-%d").to_string();

    // 1. Load target employees and their current position job_family
    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, e.section_id, e.position_id, p.job_family
         FROM employees e
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))"
    )
    .select()
    .await?;

    let mut org_by_emp: HashMap<i64, EmployeeOrg> = HashMap::with_capacity(emp_rows.len());
    for row in emp_rows {
        let id: i64 = row.try_get("id")?;
        org_by_emp.insert(
            id,
            EmployeeOrg {
                department_id: row.try_get("department_id")?,
                section_id: row.try_get("section_id")?,
                position_id: row.try_get("position_id")?,
                job_family: row.try_get("job_family")?,
            },
        );
    }
    if org_by_emp.is_empty() {
        return Ok(HashMap::new());
    }

    // 2. Historical movement assignment at period_end (matches Employee::assignmentAt($end))
    let mov_rows = db::query!(
        "SELECT DISTINCT ON (m.employee_id)
                m.employee_id, m.to_department_id, m.to_section_id, m.to_position_id, p.job_family
         FROM employee_movements m
         LEFT JOIN positions p ON p.id = m.to_position_id
         WHERE m.employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND m.effective_date <= CAST({end_str} AS date)
           AND (m.end_date IS NULL OR m.end_date >= CAST({end_str} AS date))
         ORDER BY m.employee_id, m.effective_date DESC, m.id DESC"
    )
    .select()
    .await?;

    for row in mov_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let dept_id: i64 = row.try_get("to_department_id")?;
        let sec_id: Option<i64> = row.try_get("to_section_id")?;
        let pos_id: i64 = row.try_get("to_position_id")?;
        let mov_family: Option<String> = row.try_get("job_family")?;
        if let Some(org) = org_by_emp.get_mut(&emp_id) {
            org.department_id = dept_id;
            org.section_id = sec_id;
            org.position_id = pos_id;
            if mov_family.is_some() {
                org.job_family = mov_family;
            }
        }
    }

    // 3. Active KPI assessment profiles valid at period_end
    let profile_rows = db::query!(
        "SELECT id, code, department_id, section_id, position_id, job_family
         FROM assessment_profiles
         WHERE is_active = true AND effective_date <= CAST({end_str} AS date)
         ORDER BY effective_date DESC, id ASC"
    )
    .select()
    .await?;

    let mut profiles: Vec<ProfileRow> = Vec::with_capacity(profile_rows.len());
    for row in profile_rows {
        profiles.push(ProfileRow {
            id: row.try_get("id")?,
            code: row.try_get("code")?,
            department_id: row.try_get("department_id")?,
            section_id: row.try_get("section_id")?,
            position_id: row.try_get("position_id")?,
            job_family: row.try_get("job_family")?,
        });
    }

    // 4. Active HRD indicator overrides per profile
    let ind_rows = db::query!(
        "SELECT assessment_profile_id, code, name, CAST(weight_pct AS text) AS weight_text
         FROM assessment_indicators
         WHERE source_module = 'hrd' AND is_active = true
         ORDER BY id ASC"
    )
    .select()
    .await?;

    let mut overrides_by_profile: HashMap<i64, Vec<IndicatorOverride>> = HashMap::new();
    for row in ind_rows {
        let profile_id: i64 = row.try_get("assessment_profile_id")?;
        let code: String = row.try_get("code")?;
        let name: String = row.try_get("name")?;
        let weight_str: String = row.try_get("weight_text")?;
        overrides_by_profile
            .entry(profile_id)
            .or_default()
            .push(IndicatorOverride {
                code,
                name,
                weight_e2: parse_e2(&weight_str),
            });
    }

    // 5. Working-day attendance_schedules in [start, end]
    let sched_rows = db::query!(
        "SELECT employee_id, TO_CHAR(work_date, 'YYYY-MM-DD') AS w_date, scheduled_minutes
         FROM attendance_schedules
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND is_working_day = true
           AND work_date >= CAST({start_str} AS date)
           AND work_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut schedules_by_emp: HashMap<i64, Vec<ScheduleEntry>> = HashMap::new();
    for row in sched_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let date_str: String = row.try_get("w_date")?;
        let scheduled_minutes: i16 = row.try_get("scheduled_minutes")?;
        if let Ok(work_date) = NaiveDate::parse_from_str(&date_str, "%Y-%m-%d") {
            schedules_by_emp.entry(emp_id).or_default().push(ScheduleEntry {
                work_date,
                scheduled_minutes: i64::from(scheduled_minutes),
            });
        }
    }

    // 6. attendance_records in [start, end]
    let rec_rows = db::query!(
        "SELECT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS a_date, status, late_minutes, actual_work_minutes
         FROM attendance_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND attendance_date >= CAST({start_str} AS date)
           AND attendance_date <= CAST({end_str} AS date)"
    )
    .select()
    .await?;

    let mut records_by_emp: HashMap<i64, HashMap<NaiveDate, RecordEntry>> = HashMap::new();
    for row in rec_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let date_str: String = row.try_get("a_date")?;
        let status_str: String = row.try_get("status")?;
        let late_minutes: i16 = row.try_get("late_minutes")?;
        let actual_work_minutes: i16 = row.try_get("actual_work_minutes")?;
        if let Ok(d) = NaiveDate::parse_from_str(&date_str, "%Y-%m-%d") {
            records_by_emp.entry(emp_id).or_default().insert(
                d,
                RecordEntry {
                    status: AttendanceStatus::from_db(&status_str),
                    late_minutes: i64::from(late_minutes),
                    actual_work_minutes: i64::from(actual_work_minutes),
                },
            );
        }
    }

    // 7. Approved excused leave_records overlapping [start, end]
    let leave_rows = db::query!(
        "SELECT employee_id, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date, TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
         FROM leave_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND approval_status = 'approved'
           AND is_excused = true
           AND start_date <= CAST({end_str} AS date)
           AND end_date >= CAST({start_str} AS date)"
    )
    .select()
    .await?;

    let mut excused_dates_by_emp: HashMap<i64, HashSet<NaiveDate>> = HashMap::new();
    for row in leave_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let s_str: String = row.try_get("s_date")?;
        let e_str: String = row.try_get("e_date")?;
        let (Ok(s), Ok(e)) = (
            NaiveDate::parse_from_str(&s_str, "%Y-%m-%d"),
            NaiveDate::parse_from_str(&e_str, "%Y-%m-%d"),
        ) else {
            continue;
        };
        let mut cursor = s.max(period_start);
        let limit = e.min(period_end);
        let set = excused_dates_by_emp.entry(emp_id).or_default();
        while cursor <= limit {
            set.insert(cursor);
            cursor += Duration::days(1);
        }
    }

    // 8. Active disciplinary_records effective during [start, end]
    let disc_rows = db::query!(
        "SELECT employee_id, letter_type, letter_number
         FROM disciplinary_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND status = 'active'
           AND issued_date <= CAST({end_str} AS date)
           AND (valid_until IS NULL OR valid_until >= CAST({start_str} AS date))
         ORDER BY id ASC"
    )
    .select()
    .await?;

    let mut disc_by_emp: HashMap<i64, Vec<DisciplinaryEntry>> = HashMap::new();
    for row in disc_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let letter_type_str: String = row.try_get("letter_type")?;
        let letter_number: String = row.try_get("letter_number")?;
        if let Some(letter_type) = DisciplinaryLetterType::from_db(&letter_type_str) {
            disc_by_emp.entry(emp_id).or_default().push(DisciplinaryEntry {
                letter_type,
                letter_number,
            });
        }
    }

    // 9. Mandatory trainings scheduled in [start, end] excluding excused
    let trn_rows = db::query!(
        "SELECT employee_id, completion_status
         FROM training_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND is_mandatory = true
           AND scheduled_date >= CAST({start_str} AS date)
           AND scheduled_date <= CAST({end_str} AS date)
           AND completion_status <> 'excused'"
    )
    .select()
    .await?;

    let mut trn_counts_by_emp: HashMap<i64, (usize, usize)> = HashMap::new();
    for row in trn_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let status: String = row.try_get("completion_status")?;
        let entry = trn_counts_by_emp.entry(emp_id).or_insert((0, 0));
        entry.0 += 1;
        if status == "completed" {
            entry.1 += 1;
        }
    }

    // 10. Core documents + contracts for Administrative Compliance (HRD-ADM)
    let doc_rows = db::query!(
        "SELECT DISTINCT employee_id, document_type
         FROM employee_documents
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))"
    )
    .select()
    .await?;

    let mut docs_by_emp: HashMap<i64, HashSet<String>> = HashMap::new();
    for row in doc_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let doc_type: String = row.try_get("document_type")?;
        docs_by_emp.entry(emp_id).or_default().insert(doc_type);
    }

    let contract_rows = db::query!(
        "SELECT DISTINCT employee_id
         FROM employee_contracts
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))"
    )
    .select()
    .await?;

    let mut has_contract_set: HashSet<i64> = HashSet::with_capacity(contract_rows.len());
    for row in contract_rows {
        has_contract_set.insert(row.try_get("employee_id")?);
    }

    // Evaluate each employee in pure CPU memory
    let mut results: HashMap<i64, HrdEvaluation> = HashMap::with_capacity(org_by_emp.len());

    for (&emp_id, org) in &org_by_emp {
        let profile = resolve_profile(&profiles, org);
        let weights = resolve_weights(profile.map(|p| p.id), &overrides_by_profile);

        let schedules = schedules_by_emp.get(&emp_id).map(Vec::as_slice).unwrap_or(&[]);
        let records = records_by_emp.get(&emp_id);
        let records_count = records.map_or(0, HashMap::len);

        // Completeness guard: missing operational data is NEVER scored as 0
        let mut missing_reasons = Vec::new();
        if schedules.is_empty() {
            missing_reasons.push("Jadwal kerja (attendance_schedules) periode ini belum tersedia.".to_string());
        }
        if records_count == 0 {
            missing_reasons.push("Catatan kehadiran (attendance_records) periode ini belum tersedia.".to_string());
        }

        if !missing_reasons.is_empty() {
            let empty_indicators = weights
                .iter()
                .map(|(code, name, w_e2)| IndicatorScore {
                    code: (*code).to_string(),
                    name: name.clone(),
                    weight_pct: format_e2(*w_e2),
                    score: None,
                    weighted_score: None,
                    detail: "Menunggu kelengkapan data operasional HRD.".to_string(),
                })
                .collect();

            results.insert(
                emp_id,
                HrdEvaluation {
                    is_complete: false,
                    status: "PENDING ASSESSMENT",
                    total_score: None,
                    missing_reasons,
                    indicators: empty_indicators,
                    metrics: HrdMetrics {
                        scheduled_working_days: schedules.len(),
                        attendance_records_count: records_count,
                        ..HrdMetrics::default()
                    },
                    profile_code: profile.map(|p| p.code.clone()),
                },
            );
            continue;
        }

        let excused_dates = excused_dates_by_emp.get(&emp_id);

        let scheduled_working_days = schedules.len();
        let mut present_on_time_days: usize = 0;
        let mut late_days: usize = 0;
        let mut excused_days: usize = 0;
        let mut sick_verified_days: usize = 0;
        let mut unexcused_absent_days: usize = 0;
        let mut total_late_minutes: i64 = 0;
        let mut expected_attended_minutes: i64 = 0;
        let mut compliant_worked_minutes: i64 = 0;

        for sched in schedules {
            let is_excused_date = excused_dates.is_some_and(|s| s.contains(&sched.work_date));

            if let Some(rec) = records.and_then(|m| m.get(&sched.work_date)) {
                match rec.status {
                    Some(AttendanceStatus::Present) => {
                        present_on_time_days += 1;
                        expected_attended_minutes += sched.scheduled_minutes;
                        compliant_worked_minutes += rec.actual_work_minutes.min(sched.scheduled_minutes);
                    }
                    Some(AttendanceStatus::Late) => {
                        late_days += 1;
                        total_late_minutes += rec.late_minutes;
                        expected_attended_minutes += sched.scheduled_minutes;
                        compliant_worked_minutes += rec.actual_work_minutes.min(sched.scheduled_minutes);
                    }
                    Some(AttendanceStatus::SickVerified) => {
                        sick_verified_days += 1;
                    }
                    Some(AttendanceStatus::ExcusedLeave | AttendanceStatus::Holiday) => {
                        excused_days += 1;
                    }
                    Some(AttendanceStatus::UnexcusedAbsent) => {
                        if is_excused_date {
                            excused_days += 1;
                        } else {
                            unexcused_absent_days += 1;
                            expected_attended_minutes += sched.scheduled_minutes;
                        }
                    }
                    None => {}
                }
            } else if is_excused_date {
                excused_days += 1;
            }
        }

        let attended_days = present_on_time_days + late_days;
        let total_excused_days = excused_days + sick_verified_days;
        let required_non_excused_days = attended_days + unexcused_absent_days;

        // 1. HRD-ATT (25%): Progressive Alpha penalty bounded above by linear ratio
        let non_alpha_days = scheduled_working_days.saturating_sub(unexcused_absent_days);
        let linear_att_e2 = pct_e2(non_alpha_days as i64, scheduled_working_days as i64);
        let progressive_att_e2: i128 = match unexcused_absent_days {
            0 => 10_000,
            1 => 8_500,
            2 => 6_500,
            3 => 4_500,
            4 => 2_500,
            _ => 0,
        };
        let attendance_score_e2 = progressive_att_e2.min(linear_att_e2);

        // 2. HRD-PNC (20%): On-time attended days / required non-excused days
        let punctuality_score_e2 = if required_non_excused_days > 0 {
            pct_e2(present_on_time_days as i64, required_non_excused_days as i64)
        } else if total_excused_days > 0 {
            10_000
        } else {
            0
        };

        // 3 & 4. HRD-DSP (20%) & HRD-REG (10%)
        let effective_disc = disc_by_emp.get(&emp_id).map(Vec::as_slice).unwrap_or(&[]);
        let mut sp_penalty_e2: i128 = 0;
        let mut reg_penalty_e2: i128 = 0;
        let mut active_sp_letters: Vec<String> = Vec::with_capacity(effective_disc.len());

        for disc in effective_disc {
            sp_penalty_e2 += disc.letter_type.disciplinary_penalty_e2();
            reg_penalty_e2 += disc.letter_type.regulation_penalty_e2();
            active_sp_letters.push(format!("{} ({})", disc.letter_type.label(), disc.letter_number));
        }

        let disciplinary_score_e2 = clamp_e2(10_000 - sp_penalty_e2);
        let regulation_score_e2 = clamp_e2(10_000 - reg_penalty_e2);

        // 5. HRD-TRN (10%)
        let (mandatory_total, mandatory_completed) = trn_counts_by_emp.get(&emp_id).copied().unwrap_or((0, 0));
        let training_score_e2 = if mandatory_total > 0 {
            pct_e2(mandatory_completed as i64, mandatory_total as i64)
        } else {
            10_000
        };

        // 6. HRD-ADM (5%): Core docs (KTP, KK, Ijazah, Kontrak/SK)
        let doc_set = docs_by_emp.get(&emp_id);
        let has_doc = |t: &str| doc_set.is_some_and(|s| s.contains(t));
        let has_contract_proof = has_doc("pkwt") || has_doc("sk_pengangkatan") || has_contract_set.contains(&emp_id);
        let mut core_docs_fulfilled: usize = 0;
        if has_doc("ktp") {
            core_docs_fulfilled += 1;
        }
        if has_doc("kk") {
            core_docs_fulfilled += 1;
        }
        if has_doc("ijazah") {
            core_docs_fulfilled += 1;
        }
        if has_contract_proof {
            core_docs_fulfilled += 1;
        }
        let admin_score_e2 = pct_e2(core_docs_fulfilled as i64, 4);

        // 7. HRD-WHC (10%)
        let work_hour_score_e2 = if expected_attended_minutes > 0 {
            clamp_e2(pct_e2(compliant_worked_minutes, expected_attended_minutes))
        } else if total_excused_days > 0 {
            10_000
        } else {
            0
        };

        let score_and_detail = |code: &str| -> (i128, String) {
            match code {
                "HRD-ATT" => (
                    attendance_score_e2,
                    format!(
                        "{non_alpha_days}/{scheduled_working_days} hari kerja efektif (Alpha: {unexcused_absent_days} [penalti progresif], Cuti/Sakit Sah: {total_excused_days} tanpa penalti)"
                    ),
                ),
                "HRD-PNC" => (
                    punctuality_score_e2,
                    format!(
                        "{present_on_time_days}/{required_non_excused_days} hari kerja wajib tepat waktu (Terlambat: {late_days}h / {total_late_minutes}m, Alpha: {unexcused_absent_days}h)"
                    ),
                ),
                "HRD-DSP" => (
                    disciplinary_score_e2,
                    if active_sp_letters.is_empty() {
                        "Tidak ada SP resmi aktif pada periode ini".to_string()
                    } else {
                        format!(
                            "SP aktif: {} (Penalti -{})",
                            active_sp_letters.join(", "),
                            format_e2(sp_penalty_e2)
                        )
                    },
                ),
                "HRD-REG" => (
                    regulation_score_e2,
                    if reg_penalty_e2 == 0 {
                        "Patuh penuh terhadap Peraturan Perusahaan".to_string()
                    } else {
                        format!("Potongan pelanggaran peraturan aktif (-{})", format_e2(reg_penalty_e2))
                    },
                ),
                "HRD-TRN" => (
                    training_score_e2,
                    if mandatory_total > 0 {
                        format!("{mandatory_completed}/{mandatory_total} pelatihan wajib terselesaikan")
                    } else {
                        "Tidak ada pelatihan wajib terjadwal pada periode ini".to_string()
                    },
                ),
                "HRD-ADM" => (
                    admin_score_e2,
                    format!("{core_docs_fulfilled}/4 berkas administrasi inti terpenuhi (KTP, KK, Ijazah, Kontrak/SK)"),
                ),
                "HRD-WHC" => (
                    work_hour_score_e2,
                    format!("{compliant_worked_minutes}/{expected_attended_minutes} menit kerja efektif terpenuhi"),
                ),
                _ => (10_000, "-".to_string()),
            }
        };

        let mut indicator_results: Vec<IndicatorScore> = Vec::with_capacity(weights.len());
        let mut weighted_sum_e4: i128 = 0;
        let mut weight_total_e2: i128 = 0;

        for (code, name, w_e2) in &weights {
            let (raw_e2, detail) = score_and_detail(code);
            let contrib_e4 = (raw_e2 * *w_e2) / 100;
            weighted_sum_e4 += contrib_e4;
            weight_total_e2 += *w_e2;

            indicator_results.push(IndicatorScore {
                code: (*code).to_string(),
                name: name.clone(),
                weight_pct: format_e2(*w_e2),
                score: Some(format_e2(raw_e2)),
                weighted_score: Some(format_e2(round2_from_e4(contrib_e4))),
                detail,
            });
        }

        let final_total_e4 = if weight_total_e2 > 0 && weight_total_e2 != 10_000 {
            (weighted_sum_e4 * 10_000) / weight_total_e2
        } else {
            weighted_sum_e4
        };

        let uncapped_e2 = round2_from_e4(clamp_e4(final_total_e4));

        // Automatic Alpha Score Cap
        let alpha_cap_e2: Option<i128> = match unexcused_absent_days {
            n if n >= 5 => Some(5_500),
            4 => Some(6_800),
            3 => Some(7_500),
            _ => None,
        };
        let alpha_cap_applied = alpha_cap_e2.is_some_and(|cap| uncapped_e2 > cap);
        let final_e2 = if alpha_cap_applied {
            alpha_cap_e2.unwrap_or(uncapped_e2)
        } else {
            uncapped_e2
        };

        results.insert(
            emp_id,
            HrdEvaluation {
                is_complete: true,
                status: "COMPLETE",
                total_score: Some(format_e2(final_e2)),
                missing_reasons: Vec::new(),
                indicators: indicator_results,
                metrics: HrdMetrics {
                    scheduled_working_days,
                    attendance_records_count: records_count,
                    attended_days,
                    present_on_time_days,
                    late_days,
                    total_late_minutes,
                    excused_leave_days: excused_days,
                    sick_verified_days,
                    unexcused_absent_days,
                    active_disciplinary_count: effective_disc.len(),
                    mandatory_trainings_total: mandatory_total,
                    mandatory_trainings_completed: mandatory_completed,
                    core_documents_fulfilled: core_docs_fulfilled,
                    expected_attended_minutes,
                    compliant_worked_minutes,
                    uncapped_total_score: Some(format_e2(uncapped_e2)),
                    alpha_score_cap: alpha_cap_e2.map(format_e2),
                    alpha_score_cap_applied: alpha_cap_applied,
                },
                profile_code: profile.map(|p| p.code.clone()),
            },
        );
    }

    Ok(results)
}

fn resolve_profile<'a>(profiles: &'a [ProfileRow], org: &EmployeeOrg) -> Option<&'a ProfileRow> {
    // Priority 1: Exact position profile
    if let Some(p) = profiles.iter().find(|p| p.position_id == Some(org.position_id)) {
        return Some(p);
    }

    // Priority 2: Exact section profile
    if let Some(sec_id) = org.section_id
        && let Some(p) = profiles
            .iter()
            .find(|p| p.section_id == Some(sec_id) && p.position_id.is_none())
    {
        return Some(p);
    }

    // Priority 3: Exact department profile
    if let Some(p) = profiles
        .iter()
        .find(|p| p.department_id == Some(org.department_id) && p.section_id.is_none() && p.position_id.is_none())
    {
        return Some(p);
    }

    // Priority 4: Job family template (+ canonical Masterlist aliases)
    if let Some(ref jf) = org.job_family {
        let alias = normalize_job_family_alias(jf);
        if let Some(p) = profiles
            .iter()
            .find(|p| p.job_family == *jf || alias.is_some_and(|a| p.job_family == a))
        {
            return Some(p);
        }
    }

    None
}

pub fn normalize_job_family_alias(job_family: &str) -> Option<&'static str> {
    match job_family.trim().to_ascii_lowercase().as_str() {
        "production_sewing" => Some("sewing"),
        "production_cutting" => Some("cutting"),
        "production_finishing" => Some("finishing"),
        "production_packing" => Some("packing"),
        "maintenance_tech" => Some("maintenance"),
        "admin_staff" => Some("administration"),
        "hrd_staff" => Some("hrd"),
        "qc_inspector" => Some("qc"),
        "ie_staff" => Some("ie"),
        "warehouse_staff" => Some("warehouse"),
        "sample_maker" => Some("sample_room"),
        "general_affairs" => Some("driver"),
        _ => None,
    }
}

fn resolve_weights(
    profile_id: Option<i64>,
    overrides_by_profile: &HashMap<i64, Vec<IndicatorOverride>>,
) -> Vec<(&'static str, String, i128)> {
    let mut weights: Vec<(&'static str, String, i128)> = CANONICAL_INDICATORS
        .iter()
        .map(|&(code, name, w)| (code, name.to_string(), w))
        .collect();

    if let Some(pid) = profile_id
        && let Some(overrides) = overrides_by_profile.get(&pid)
    {
        for ov in overrides {
            if let Some(slot) = weights.iter_mut().find(|(code, _, _)| *code == ov.code) {
                slot.1 = ov.name.clone();
                slot.2 = ov.weight_e2;
            }
        }
    }

    weights
}

/// Exact equivalent of PHP `bcmath` `percentage`:
/// `round2(bcdiv(bcmul($num, '100', 6), $den, 6))` with half-up `bcadd(abs, '0.005', 2)`.
pub fn pct_e2(numerator: i64, denominator: i64) -> i128 {
    if denominator <= 0 {
        return 0;
    }
    let raw_e6 = (i128::from(numerator) * 100_000_000) / i128::from(denominator);
    round2_from_e6(raw_e6)
}

pub fn round2_from_e6(val_e6: i128) -> i128 {
    let neg = val_e6 < 0;
    let abs = val_e6.abs();
    let rounded = (abs + 5_000) / 10_000;
    if neg && rounded != 0 { -rounded } else { rounded }
}

pub fn round2_from_e4(val_e4: i128) -> i128 {
    let neg = val_e4 < 0;
    let abs = val_e4.abs();
    let rounded = (abs + 50) / 100;
    if neg && rounded != 0 { -rounded } else { rounded }
}

pub fn clamp_e2(val_e2: i128) -> i128 {
    val_e2.clamp(0, 10_000)
}

pub fn clamp_e4(val_e4: i128) -> i128 {
    val_e4.clamp(0, 1_000_000)
}

pub fn parse_e4(raw: &str) -> i128 {
    let s = raw.trim();
    if s.is_empty() {
        return 0;
    }
    let (neg, rest) = match s.strip_prefix('-') {
        Some(r) => (true, r),
        None => (false, s.strip_prefix('+').unwrap_or(s)),
    };
    let mut parts = rest.splitn(2, '.');
    let whole: i128 = parts.next().unwrap_or("0").parse().unwrap_or(0);
    let frac_str = parts.next().unwrap_or("");
    let digits: Vec<u8> = frac_str
        .bytes()
        .take_while(|b| b.is_ascii_digit())
        .map(|b| b - b'0')
        .collect();
    let d1 = i128::from(*digits.first().unwrap_or(&0));
    let d2 = i128::from(*digits.get(1).unwrap_or(&0));
    let d3 = i128::from(*digits.get(2).unwrap_or(&0));
    let d4 = i128::from(*digits.get(3).unwrap_or(&0));
    let d5 = i128::from(*digits.get(4).unwrap_or(&0));
    let mut val = whole * 10_000 + d1 * 1_000 + d2 * 100 + d3 * 10 + d4;
    if d5 >= 5 {
        val += 1;
    }
    if neg && val != 0 { -val } else { val }
}

pub fn format_e4(val_e4: i128) -> String {
    let neg = val_e4 < 0;
    let abs = val_e4.abs();
    let whole = abs / 10_000;
    let frac = abs % 10_000;
    if neg && abs != 0 {
        format!("-{whole}.{frac:04}")
    } else {
        format!("{whole}.{frac:04}")
    }
}

/// Parse a decimal string such as `"25.00"`, `"5"`, or `"12.345"` to exact scale-2 integer.
pub fn parse_e2(raw: &str) -> i128 {
    let s = raw.trim();
    if s.is_empty() {
        return 0;
    }
    let (neg, rest) = match s.strip_prefix('-') {
        Some(r) => (true, r),
        None => (false, s.strip_prefix('+').unwrap_or(s)),
    };
    let mut parts = rest.splitn(2, '.');
    let whole: i128 = parts.next().unwrap_or("0").parse().unwrap_or(0);
    let frac_str = parts.next().unwrap_or("");
    let digits: Vec<u8> = frac_str
        .bytes()
        .take_while(|b| b.is_ascii_digit())
        .map(|b| b - b'0')
        .collect();
    let d1 = i128::from(*digits.first().unwrap_or(&0));
    let d2 = i128::from(*digits.get(1).unwrap_or(&0));
    let d3 = i128::from(*digits.get(2).unwrap_or(&0));
    let mut cents = whole * 100 + d1 * 10 + d2;
    if d3 >= 5 {
        cents += 1;
    }
    if neg && cents != 0 { -cents } else { cents }
}

pub fn format_e2(val_e2: i128) -> String {
    let neg = val_e2 < 0;
    let abs = val_e2.abs();
    let whole = abs / 100;
    let frac = abs % 100;
    if neg && abs != 0 {
        format!("-{whole}.{frac:02}")
    } else {
        format!("{whole}.{frac:02}")
    }
}
