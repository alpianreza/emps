use std::collections::{HashMap, HashSet};

use chrono::{Duration, NaiveDate};
use laravel::db;
use serde::Serialize;

use crate::hrd::{AttendanceStatus, DisciplinaryLetterType, TrainingTier, holiday};

const CANONICAL_INDICATORS: [(&str, &str, i128); 5] = [
    ("HRD-ATT", "Kehadiran", 4000),
    ("HRD-PNC", "Ketepatan Waktu", 2000),
    ("HRD-DSP", "Catatan Disiplin (SP)", 2000),
    ("HRD-WHC", "Kepatuhan Jam Kerja", 1000),
    ("HRD-TRN", "Pelatihan (Tambahan)", 1000),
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
    pub certification_trainings_total: usize,
    pub certification_trainings_completed: usize,
    pub routine_trainings_total: usize,
    pub routine_trainings_completed: usize,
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
    dept_code: String,
    section_id: Option<i64>,
    position_id: i64,
    job_family: Option<String>,
    join_date: Option<NaiveDate>,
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
}

struct DisciplinaryEntry {
    letter_type: DisciplinaryLetterType,
    letter_number: String,
}

#[derive(Clone, Copy)]
struct DisciplinaryRuleConfig {
    coaching_e2: i128,
    sp1_e2: i128,
    sp2_e2: i128,
    sp3_e2: i128,
    suspension_e2: i128,
}

impl Default for DisciplinaryRuleConfig {
    fn default() -> Self {
        Self {
            coaching_e2: DisciplinaryLetterType::Coaching.disciplinary_penalty_e2(),
            sp1_e2: DisciplinaryLetterType::Sp1.disciplinary_penalty_e2(),
            sp2_e2: DisciplinaryLetterType::Sp2.disciplinary_penalty_e2(),
            sp3_e2: DisciplinaryLetterType::Sp3.disciplinary_penalty_e2(),
            suspension_e2: DisciplinaryLetterType::Suspension.disciplinary_penalty_e2(),
        }
    }
}

fn parse_disciplinary_rule_config(params: &serde_json::Value) -> DisciplinaryRuleConfig {
    let mut cfg = DisciplinaryRuleConfig::default();
    let Some(obj) = params.as_object() else {
        return cfg;
    };
    let read_pen = |key: &str, fallback: i128| -> i128 {
        let Some(v) = obj.get(key) else {
            return fallback;
        };
        let raw = if let Some(n) = v.as_f64() {
            if !n.is_finite() {
                return fallback;
            }
            (n * 100.0).round() as i128
        } else if let Some(s) = v.as_str() {
            match try_parse_e2(s) {
                Some(parsed) => parsed,
                None => return fallback,
            }
        } else {
            return fallback;
        };
        clamp_e2(raw)
    };
    cfg.coaching_e2 = read_pen("coaching_penalty", cfg.coaching_e2);
    cfg.sp1_e2 = read_pen("sp1_penalty", cfg.sp1_e2);
    cfg.sp2_e2 = read_pen("sp2_penalty", cfg.sp2_e2);
    cfg.sp3_e2 = read_pen("sp3_penalty", cfg.sp3_e2);
    cfg.suspension_e2 = read_pen("suspension_penalty", cfg.suspension_e2);
    cfg
}

impl DisciplinaryRuleConfig {
    const fn penalty_for(self, letter: DisciplinaryLetterType) -> i128 {
        match letter {
            DisciplinaryLetterType::Coaching => self.coaching_e2,
            DisciplinaryLetterType::Sp1 => self.sp1_e2,
            DisciplinaryLetterType::Sp2 => self.sp2_e2,
            DisciplinaryLetterType::Sp3 => self.sp3_e2,
            DisciplinaryLetterType::Suspension => self.suspension_e2,
            DisciplinaryLetterType::RegulationViolation => 0,
        }
    }
}

#[derive(Clone, Copy)]
struct TrainingEntry {
    tier: TrainingTier,
    completed: bool,
    score_e2: Option<i128>,
}

#[derive(Clone, Copy)]
struct TrainingRuleConfig {
    cert_score_e2: i128,
    mandatory_score_e2: i128,
    routine_score_e2: i128,
    cert_weight: i128,
    mandatory_weight: i128,
    routine_weight: i128,
}

impl Default for TrainingRuleConfig {
    fn default() -> Self {
        Self {
            cert_score_e2: TrainingTier::Certification.default_score_e2(),
            mandatory_score_e2: TrainingTier::Mandatory.default_score_e2(),
            routine_score_e2: TrainingTier::Routine.default_score_e2(),
            cert_weight: TrainingTier::Certification.default_weight(),
            mandatory_weight: TrainingTier::Mandatory.default_weight(),
            routine_weight: TrainingTier::Routine.default_weight(),
        }
    }
}

fn parse_training_rule_config(params: &serde_json::Value) -> TrainingRuleConfig {
    let mut cfg = TrainingRuleConfig::default();
    let Some(obj) = params.as_object() else {
        return cfg;
    };
    let read_score_e2 = |key: &str, fallback: i128| -> i128 {
        let Some(v) = obj.get(key) else {
            return fallback;
        };
        let raw = if let Some(n) = v.as_f64() {
            (n * 100.0).round() as i128
        } else if let Some(s) = v.as_str() {
            parse_e2(s)
        } else {
            return fallback;
        };
        clamp_e2(raw).max(100)
    };
    let read_weight = |key: &str, fallback: i128| -> i128 {
        let Some(v) = obj.get(key) else {
            return fallback;
        };
        let w = v
            .as_i64()
            .map(i128::from)
            .or_else(|| v.as_str().and_then(|s| s.trim().parse::<i128>().ok()))
            .unwrap_or(fallback);
        w.clamp(1, 10)
    };

    cfg.cert_score_e2 = read_score_e2("certification_score", cfg.cert_score_e2);
    cfg.mandatory_score_e2 = read_score_e2("mandatory_score", cfg.mandatory_score_e2);
    cfg.routine_score_e2 = read_score_e2("routine_score", cfg.routine_score_e2);
    cfg.cert_weight = read_weight("certification_weight", cfg.cert_weight);
    cfg.mandatory_weight = read_weight("mandatory_weight", cfg.mandatory_weight);
    cfg.routine_weight = read_weight("routine_weight", cfg.routine_weight);
    cfg
}

struct TrainingScoreSummary {
    score_e2: i128,
    cert_total: usize,
    cert_completed: usize,
    mandatory_total: usize,
    mandatory_completed: usize,
    routine_total: usize,
    routine_completed: usize,
    detail: String,
}

fn compute_three_tier_training_score(entries: &[TrainingEntry], cfg: TrainingRuleConfig) -> TrainingScoreSummary {
    if entries.is_empty() {
        return TrainingScoreSummary {
            score_e2: 0,
            cert_total: 0,
            cert_completed: 0,
            mandatory_total: 0,
            mandatory_completed: 0,
            routine_total: 0,
            routine_completed: 0,
            detail: "Belum pernah mengikuti pelatihan (nilai tambahan 0.00)".to_string(),
        };
    }

    let mut cert_total = 0usize;
    let mut cert_completed = 0usize;
    let mut cert_earned_sum_e2: i128 = 0;

    let mut mandatory_total = 0usize;
    let mut mandatory_completed = 0usize;

    let mut routine_total = 0usize;
    let mut routine_completed = 0usize;

    let mut total_weight: i128 = 0;
    let mut completed_weight: i128 = 0;

    for e in entries {
        let w = match e.tier {
            TrainingTier::Certification => {
                cert_total += 1;
                if e.completed {
                    cert_completed += 1;
                    // Use actual post-test score when entered (capped at cert_score_e2), else full cert_score_e2
                    let earned = match e.score_e2 {
                        Some(sc) => clamp_e2(sc).min(cfg.cert_score_e2),
                        None => cfg.cert_score_e2,
                    };
                    cert_earned_sum_e2 += earned;
                }
                cfg.cert_weight
            }
            TrainingTier::Mandatory => {
                mandatory_total += 1;
                if e.completed {
                    mandatory_completed += 1;
                }
                cfg.mandatory_weight
            }
            TrainingTier::Routine => {
                routine_total += 1;
                if e.completed {
                    routine_completed += 1;
                }
                cfg.routine_weight
            }
        };
        total_weight += w;
        if e.completed {
            completed_weight += w;
        }
    }

    // Highest earned tier baseline among completed trainings (so attending an extra lower-tier
    // routine briefing never drags down an employee who passed a high-value certification).
    let mut best_completed_base_e2: i128 = 0;
    if cert_completed > 0 {
        let avg_cert_e2 = (cert_earned_sum_e2 + (cert_completed as i128 / 2)) / (cert_completed as i128);
        best_completed_base_e2 = best_completed_base_e2.max(avg_cert_e2);
    }
    if mandatory_completed > 0 {
        best_completed_base_e2 = best_completed_base_e2.max(cfg.mandatory_score_e2);
    }
    if routine_completed > 0 {
        best_completed_base_e2 = best_completed_base_e2.max(cfg.routine_score_e2);
    }

    let score_e2 = if total_weight > 0 && completed_weight > 0 {
        let raw_num = best_completed_base_e2 * completed_weight;
        let rounded = (raw_num + (total_weight / 2)) / total_weight;
        clamp_e2(rounded)
    } else {
        0
    };

    let mut parts = Vec::new();
    if cert_total > 0 {
        parts.push(format!("Sertifikasi/Post-Test {cert_completed}/{cert_total} (Tinggi)"));
    }
    if mandatory_total > 0 {
        parts.push(format!("Wajib/Drill {mandatory_completed}/{mandatory_total} (Sedang)"));
    }
    if routine_total > 0 {
        parts.push(format!("Rutin {routine_completed}/{routine_total} (Kecil)"));
    }

    let detail = format!(
        "{} · Bobot selesai {completed_weight}/{total_weight} (Berlaku selamanya)",
        parts.join(", ")
    );

    TrainingScoreSummary {
        score_e2,
        cert_total,
        cert_completed,
        mandatory_total,
        mandatory_completed,
        routine_total,
        routine_completed,
        detail,
    }
}

/// Evaluate all active HRD indicators for a single employee in `[period_start, period_end]`.
pub async fn evaluate_employee(
    employee_id: i64,
    period_start: NaiveDate,
    period_end: NaiveDate,
) -> laravel::Result<Option<HrdEvaluation>> {
    let mut map = evaluate_employees_batch(&[employee_id], period_start, period_end).await?;
    Ok(map.remove(&employee_id))
}

/// Evaluate all active HRD indicators for any batch of employees in a constant number of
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

    // 1. Load target employees, join_date, and their current position job_family
    let emp_rows = db::query!(
        "SELECT e.id, e.department_id, COALESCE(d.code, '') AS dept_code, e.section_id, e.position_id, p.job_family,
                TO_CHAR(e.join_date, 'YYYY-MM-DD') AS join_date_str
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN positions p ON p.id = e.position_id
         WHERE e.id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))"
    )
    .select()
    .await?;

    let mut org_by_emp: HashMap<i64, EmployeeOrg> = HashMap::with_capacity(emp_rows.len());
    for row in emp_rows {
        let id: i64 = row.try_get("id")?;
        let join_str: Option<String> = row.try_get("join_date_str")?;
        let join_date = join_str
            .as_deref()
            .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok());
        org_by_emp.insert(
            id,
            EmployeeOrg {
                department_id: row.try_get("department_id")?,
                dept_code: row.try_get::<String>("dept_code")?.trim().to_uppercase(),
                section_id: row.try_get("section_id")?,
                position_id: row.try_get("position_id")?,
                job_family: row.try_get("job_family")?,
                join_date,
            },
        );
    }
    if org_by_emp.is_empty() {
        return Ok(HashMap::new());
    }

    // 2. Historical movement assignment at period_end (matches Employee::assignmentAt($end))
    let mov_rows = db::query!(
        "SELECT DISTINCT ON (m.employee_id)
                m.employee_id, m.to_department_id, COALESCE(d.code, '') AS dept_code,
                m.to_section_id, m.to_position_id, p.job_family
         FROM employee_movements m
         LEFT JOIN departments d ON d.id = m.to_department_id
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
        let dept_code: String = row.try_get::<String>("dept_code")?.trim().to_uppercase();
        let sec_id: Option<i64> = row.try_get("to_section_id")?;
        let pos_id: i64 = row.try_get("to_position_id")?;
        let mov_family: Option<String> = row.try_get("job_family")?;
        if let Some(org) = org_by_emp.get_mut(&emp_id) {
            org.department_id = dept_id;
            org.dept_code = dept_code;
            org.section_id = sec_id;
            org.position_id = pos_id;
            if mov_family.is_some() {
                org.job_family = mov_family;
            }
        }
    }

    let holidays = holiday::holiday_dates_in_range(period_start, period_end).await?;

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

    // 4. Active HRD indicator overrides per profile (+ latest HRD-TRN formula parameters)
    let ind_rows = db::query!(
        "SELECT i.assessment_profile_id, i.code, i.name, CAST(i.weight_pct AS text) AS weight_text,
                (
                    SELECT f.parameters_json
                    FROM assessment_formulas f
                    WHERE f.assessment_indicator_id = i.id
                      AND f.effective_date <= CAST({end_str} AS date)
                    ORDER BY f.effective_date DESC, f.version DESC
                    LIMIT 1
                ) AS formula_params
         FROM assessment_indicators i
         WHERE i.source_module = 'hrd'
           AND i.is_active = true
           AND i.effective_date <= CAST({end_str} AS date)
         ORDER BY i.id ASC"
    )
    .select()
    .await?;

    let mut overrides_by_profile: HashMap<i64, Vec<IndicatorOverride>> = HashMap::new();
    let mut trn_rule_by_profile: HashMap<i64, TrainingRuleConfig> = HashMap::new();
    let mut dsp_rule_by_profile: HashMap<i64, DisciplinaryRuleConfig> = HashMap::new();
    for row in ind_rows {
        let profile_id: i64 = row.try_get("assessment_profile_id")?;
        let code: String = row.try_get("code")?;
        let name: String = row.try_get("name")?;
        let weight_str: String = row.try_get("weight_text")?;
        if code.eq_ignore_ascii_case("HRD-TRN")
            && let Some(params) = row.try_get::<Option<serde_json::Value>>("formula_params")?
        {
            trn_rule_by_profile.insert(profile_id, parse_training_rule_config(&params));
        } else if code.eq_ignore_ascii_case("HRD-DSP")
            && let Some(params) = row.try_get::<Option<serde_json::Value>>("formula_params")?
        {
            dsp_rule_by_profile.insert(profile_id, parse_disciplinary_rule_config(&params));
        }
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
        "SELECT employee_id, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS a_date, status,
                late_minutes, early_leave_minutes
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
        if let Ok(d) = NaiveDate::parse_from_str(&date_str, "%Y-%m-%d") {
            records_by_emp.entry(emp_id).or_default().insert(
                d,
                RecordEntry {
                    status: AttendanceStatus::from_db(&status_str),
                    late_minutes: i64::from(late_minutes),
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

    // 8. Lifetime verified disciplinary_records received during employment up to period_end
    //    (explicit whitelist: only verified 'active' / historical 'expired' count; revoked/draft/pending/cancelled excluded)
    let disc_rows = db::query!(
        "SELECT employee_id, letter_type, letter_number
         FROM disciplinary_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND status IN ('active', 'expired')
           AND issued_date <= CAST({end_str} AS date)
         ORDER BY issued_date ASC, id ASC"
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

    // 9. Lifetime non-excused certificates & trainings up to period_end (valid forever)
    //    (certification = high, mandatory/drill = medium, routine = low; future completed_date > period_end does NOT count as completed)
    let trn_rows = db::query!(
        "SELECT employee_id, training_tier, is_mandatory, completion_status,
                TO_CHAR(completed_date, 'YYYY-MM-DD') AS comp_date_str,
                CAST(score AS text) AS score_text
         FROM training_records
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND scheduled_date <= CAST({end_str} AS date)
           AND completion_status <> 'excused'"
    )
    .select()
    .await?;

    let mut trn_entries_by_emp: HashMap<i64, Vec<TrainingEntry>> = HashMap::new();
    for row in trn_rows {
        let emp_id: i64 = row.try_get("employee_id")?;
        let tier_raw: Option<String> = row.try_get("training_tier")?;
        let is_mandatory: bool = row.try_get("is_mandatory")?;
        let status: String = row.try_get("completion_status")?;
        let comp_date_str: Option<String> = row.try_get("comp_date_str")?;
        let completed_date = comp_date_str
            .as_deref()
            .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok());
        let score_text: Option<String> = row.try_get("score_text")?;
        let score_e2 = score_text.as_deref().filter(|s| !s.trim().is_empty()).map(parse_e2);
        let tier = tier_raw
            .as_deref()
            .and_then(TrainingTier::from_db)
            .unwrap_or(if is_mandatory {
                TrainingTier::Mandatory
            } else {
                TrainingTier::Routine
            });
        let completed_by_period_end = status == "completed" && completed_date.is_none_or(|cd| cd <= period_end);
        trn_entries_by_emp.entry(emp_id).or_default().push(TrainingEntry {
            tier,
            completed: completed_by_period_end,
            score_e2,
        });
    }

    // 10. Valid non-expired core documents + valid active/completed contracts for Administrative Compliance (HRD-ADM)
    let doc_rows = db::query!(
        "SELECT DISTINCT employee_id, document_type
         FROM employee_documents
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND (issued_date IS NULL OR issued_date <= CAST({end_str} AS date))
           AND (expiry_date IS NULL OR expiry_date >= CAST({end_str} AS date))"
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
         WHERE employee_id IN (SELECT value::bigint FROM jsonb_array_elements_text(CAST({ids_json} AS jsonb)))
           AND status IN ('active', 'completed')
           AND start_date <= CAST({end_str} AS date)
           AND (end_date IS NULL OR end_date >= CAST({start_str} AS date))"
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

        let is_security = org.dept_code == holiday::SECURITY_DEPT_CODE;
        let all_schedules = schedules_by_emp.get(&emp_id).map(Vec::as_slice).unwrap_or(&[]);
        // Exclude pre-join schedules for mid-period new hires AND national holidays (for non-Security)
        let schedules: Vec<&ScheduleEntry> = all_schedules
            .iter()
            .filter(|s| {
                org.join_date.is_none_or(|jd| s.work_date >= jd)
                    && (is_security || !holidays.contains(&s.work_date))
            })
            .collect();
        let records = records_by_emp.get(&emp_id);
        let excused_dates = excused_dates_by_emp.get(&emp_id);
        // Count only attendance records / excused leaves that actually cover scheduled working days
        let records_count = schedules
            .iter()
            .filter(|s| {
                records.is_some_and(|m| m.contains_key(&s.work_date))
                    || excused_dates.is_some_and(|ex| ex.contains(&s.work_date))
            })
            .count();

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
                    code: code.clone(),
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
                    Some(AttendanceStatus::Present | AttendanceStatus::Late) => {
                        let eff_late = if rec.status == Some(AttendanceStatus::Late) {
                            late_days += 1;
                            let lm = rec.late_minutes.max(0);
                            total_late_minutes += lm;
                            lm
                        } else {
                            present_on_time_days += 1;
                            0
                        };
                        expected_attended_minutes += sched.scheduled_minutes;
                        // Policy: only late check-in reduces compliant worked minutes (no early-leave penalty)
                        let day_worked = (sched.scheduled_minutes - eff_late).clamp(0, sched.scheduled_minutes);
                        compliant_worked_minutes += day_worked;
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

        // 1. HRD-ATT (40%): Progressive Alpha penalty bounded above by linear ratio over covered working days
        let effective_att_denom = (attended_days + total_excused_days + unexcused_absent_days).max(1);
        let non_alpha_days = effective_att_denom.saturating_sub(unexcused_absent_days);
        let linear_att_e2 = pct_e2(non_alpha_days as i64, effective_att_denom as i64);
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

        // 3 & 4. HRD-DSP (20%) & HRD-REG (10%) — Cumulative lifetime counts per SP type
        let effective_disc = disc_by_emp.get(&emp_id).map(Vec::as_slice).unwrap_or(&[]);
        let dsp_cfg = profile
            .and_then(|p| dsp_rule_by_profile.get(&p.id))
            .copied()
            .unwrap_or_default();
        let mut sp_penalty_e2: i128 = 0;
        let mut reg_penalty_e2: i128 = 0;
        let mut coaching_cnt = 0usize;
        let mut sp1_cnt = 0usize;
        let mut sp2_cnt = 0usize;
        let mut sp3_cnt = 0usize;
        let mut susp_cnt = 0usize;
        let mut reg_cnt = 0usize;

        for disc in effective_disc {
            sp_penalty_e2 += dsp_cfg.penalty_for(disc.letter_type);
            reg_penalty_e2 += disc.letter_type.regulation_penalty_e2();
            match disc.letter_type {
                DisciplinaryLetterType::Coaching => coaching_cnt += 1,
                DisciplinaryLetterType::Sp1 => sp1_cnt += 1,
                DisciplinaryLetterType::Sp2 => sp2_cnt += 1,
                DisciplinaryLetterType::Sp3 => sp3_cnt += 1,
                DisciplinaryLetterType::Suspension => susp_cnt += 1,
                DisciplinaryLetterType::RegulationViolation => reg_cnt += 1,
            }
        }

        let mut sp_summary_parts = Vec::new();
        if coaching_cnt > 0 {
            sp_summary_parts.push(format!("Coaching {coaching_cnt}x"));
        }
        if sp1_cnt > 0 {
            sp_summary_parts.push(format!("SP1 {sp1_cnt}x"));
        }
        if sp2_cnt > 0 {
            sp_summary_parts.push(format!("SP2 {sp2_cnt}x"));
        }
        if sp3_cnt > 0 {
            sp_summary_parts.push(format!("SP3 {sp3_cnt}x"));
        }
        if susp_cnt > 0 {
            sp_summary_parts.push(format!("Skorsing {susp_cnt}x"));
        }
        let sp_numbers_summary = effective_disc
            .iter()
            .filter(|d| dsp_cfg.penalty_for(d.letter_type) > 0)
            .map(|d| d.letter_number.as_str())
            .collect::<Vec<_>>()
            .join(", ");

        let mut reg_summary_parts = Vec::new();
        if sp1_cnt > 0 {
            reg_summary_parts.push(format!("SP1 {sp1_cnt}x"));
        }
        if sp2_cnt > 0 {
            reg_summary_parts.push(format!("SP2 {sp2_cnt}x"));
        }
        if sp3_cnt > 0 {
            reg_summary_parts.push(format!("SP3 {sp3_cnt}x"));
        }
        if susp_cnt > 0 {
            reg_summary_parts.push(format!("Skorsing {susp_cnt}x"));
        }
        if reg_cnt > 0 {
            reg_summary_parts.push(format!("Pelanggaran PP {reg_cnt}x"));
        }
        let reg_numbers_summary = effective_disc
            .iter()
            .filter(|d| d.letter_type.regulation_penalty_e2() > 0)
            .map(|d| d.letter_number.as_str())
            .collect::<Vec<_>>()
            .join(", ");

        let disciplinary_score_e2 = clamp_e2(10_000 - sp_penalty_e2);
        let regulation_score_e2 = clamp_e2(10_000 - reg_penalty_e2);

        // 5. HRD-TRN (10%): 3-tier weighted training scoring (Certification > Mandatory/Drill > Routine)
        let trn_entries = trn_entries_by_emp.get(&emp_id).map(Vec::as_slice).unwrap_or(&[]);
        let trn_cfg = profile
            .and_then(|p| trn_rule_by_profile.get(&p.id))
            .copied()
            .unwrap_or_default();
        let trn_summary = compute_three_tier_training_score(trn_entries, trn_cfg);
        let training_score_e2 = trn_summary.score_e2;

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
                    if sp_summary_parts.is_empty() {
                        "Tidak ada catatan SP selama masa kerja".to_string()
                    } else {
                        format!(
                            "Riwayat SP semasa kerja: {} [{}] · Pengurangan -{}",
                            sp_summary_parts.join(", "),
                            sp_numbers_summary,
                            format_e2(sp_penalty_e2)
                        )
                    },
                ),
                "HRD-REG" => (
                    regulation_score_e2,
                    if reg_penalty_e2 == 0 {
                        "Patuh penuh terhadap Peraturan Perusahaan".to_string()
                    } else {
                        format!(
                            "Pelanggaran peraturan: {} [{}] · Pengurangan -{}",
                            reg_summary_parts.join(", "),
                            reg_numbers_summary,
                            format_e2(reg_penalty_e2)
                        )
                    },
                ),
                "HRD-TRN" => (training_score_e2, trn_summary.detail.clone()),
                "HRD-ADM" => (
                    admin_score_e2,
                    format!("{core_docs_fulfilled}/4 berkas administrasi inti terpenuhi (KTP, KK, Ijazah, Kontrak/SK)"),
                ),
                "HRD-WHC" => {
                    let suffix = if total_late_minutes > 0 {
                        format!(" (terlambat -{total_late_minutes}m)")
                    } else {
                        String::new()
                    };
                    (
                        work_hour_score_e2,
                        format!(
                            "{compliant_worked_minutes}/{expected_attended_minutes} menit kerja efektif terpenuhi{suffix}"
                        ),
                    )
                }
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
                code: code.clone(),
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
                    mandatory_trainings_total: trn_summary.mandatory_total,
                    mandatory_trainings_completed: trn_summary.mandatory_completed,
                    certification_trainings_total: trn_summary.cert_total,
                    certification_trainings_completed: trn_summary.cert_completed,
                    routine_trainings_total: trn_summary.routine_total,
                    routine_trainings_completed: trn_summary.routine_completed,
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

    // Priority 4: Job family template (+ canonical Masterlist aliases), NEVER leaking position-scoped profiles
    if let Some(ref jf) = org.job_family {
        let jf_lower = jf.trim().to_ascii_lowercase();
        let alias = normalize_job_family_alias(&jf_lower);
        let matches_jf = |p: &ProfileRow| {
            let p_jf = p.job_family.trim().to_ascii_lowercase();
            p_jf == jf_lower || alias.is_some_and(|a| p_jf == a)
        };
        if let Some(p) = profiles
            .iter()
            .find(|p| p.position_id.is_none() && p.section_id.is_none() && matches_jf(p))
            .or_else(|| profiles.iter().find(|p| p.position_id.is_none() && matches_jf(p)))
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
        "production_embroidery" => Some("embroidery"),
        "production_printing" => Some("printing"),
        "washing" | "after_washing" => Some("laundry"),
        "maintenance_tech" => Some("maintenance"),
        "admin_staff" => Some("administration"),
        "hrd_staff" => Some("hrd"),
        "qc_inspector" => Some("qc"),
        "ie_staff" => Some("ie"),
        "ppic_staff" => Some("ppic"),
        "hse_officer" => Some("hse"),
        "warehouse_staff" => Some("warehouse"),
        "sample_maker" => Some("sample_room"),
        "security_guard" | "security" => Some("security"),
        "general_affairs" | "driver" => Some("driver"),
        _ => None,
    }
}

fn resolve_weights(
    profile_id: Option<i64>,
    overrides_by_profile: &HashMap<i64, Vec<IndicatorOverride>>,
) -> Vec<(String, String, i128)> {
    if let Some(pid) = profile_id
        && let Some(overrides) = overrides_by_profile.get(&pid)
        && !overrides.is_empty()
    {
        // Respect the exact set of active HRD indicators configured on this profile
        // (never re-injecting deactivated indicators such as HRD-REG / HRD-ADM).
        let canonical_order = |code: &str| -> usize {
            match code {
                "HRD-ATT" => 0,
                "HRD-PNC" => 1,
                "HRD-DSP" => 2,
                "HRD-WHC" => 3,
                "HRD-TRN" => 4,
                "HRD-REG" => 5,
                "HRD-ADM" => 6,
                _ => 99,
            }
        };
        let mut active: Vec<(String, String, i128)> = overrides
            .iter()
            .filter(|ov| ov.weight_e2 > 0)
            .map(|ov| (ov.code.clone(), ov.name.clone(), ov.weight_e2))
            .collect();
        active.sort_by_key(|(code, _, _)| canonical_order(code));
        if !active.is_empty() {
            return active;
        }
    }

    CANONICAL_INDICATORS
        .iter()
        .map(|&(code, name, w)| (code.to_string(), name.to_string(), w))
        .collect()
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

/// Strict decimal parser to scale-4 integer: rejects NaN, inf, scientific notation, commas, and overflow.
pub fn try_parse_e4(raw: &str) -> Option<i128> {
    let s = raw.trim();
    if s.is_empty() {
        return None;
    }
    let (neg, rest) = match s.strip_prefix('-') {
        Some(r) => (true, r),
        None => (false, s.strip_prefix('+').unwrap_or(s)),
    };
    if rest.is_empty() {
        return None;
    }
    let mut parts = rest.split('.');
    let whole_str = parts.next()?;
    let frac_str = parts.next();
    if parts.next().is_some() {
        return None;
    }
    if whole_str.is_empty() && frac_str.is_none_or(str::is_empty) {
        return None;
    }
    if !whole_str.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    let whole: i128 = if whole_str.is_empty() {
        0
    } else {
        whole_str.parse().ok()?
    };
    let frac = frac_str.unwrap_or("");
    if !frac.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    let digits: Vec<u8> = frac.bytes().map(|b| b - b'0').collect();
    let d1 = i128::from(*digits.first().unwrap_or(&0));
    let d2 = i128::from(*digits.get(1).unwrap_or(&0));
    let d3 = i128::from(*digits.get(2).unwrap_or(&0));
    let d4 = i128::from(*digits.get(3).unwrap_or(&0));
    let d5 = i128::from(*digits.get(4).unwrap_or(&0));
    let mut val = whole
        .checked_mul(10_000)?
        .checked_add(d1 * 1_000 + d2 * 100 + d3 * 10 + d4)?;
    if d5 >= 5 {
        val = val.checked_add(1)?;
    }
    if neg && val != 0 { val.checked_neg() } else { Some(val) }
}

pub fn parse_e4(raw: &str) -> i128 {
    try_parse_e4(raw).unwrap_or(0)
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

/// Strict decimal parser to scale-2 integer: rejects NaN, inf, scientific notation, commas, and overflow.
pub fn try_parse_e2(raw: &str) -> Option<i128> {
    let s = raw.trim();
    if s.is_empty() {
        return None;
    }
    let (neg, rest) = match s.strip_prefix('-') {
        Some(r) => (true, r),
        None => (false, s.strip_prefix('+').unwrap_or(s)),
    };
    if rest.is_empty() {
        return None;
    }
    let mut parts = rest.split('.');
    let whole_str = parts.next()?;
    let frac_str = parts.next();
    if parts.next().is_some() {
        return None;
    }
    if whole_str.is_empty() && frac_str.is_none_or(str::is_empty) {
        return None;
    }
    if !whole_str.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    let whole: i128 = if whole_str.is_empty() {
        0
    } else {
        whole_str.parse().ok()?
    };
    let frac = frac_str.unwrap_or("");
    if !frac.bytes().all(|b| b.is_ascii_digit()) {
        return None;
    }
    let digits: Vec<u8> = frac.bytes().map(|b| b - b'0').collect();
    let d1 = i128::from(*digits.first().unwrap_or(&0));
    let d2 = i128::from(*digits.get(1).unwrap_or(&0));
    let d3 = i128::from(*digits.get(2).unwrap_or(&0));
    let mut cents = whole.checked_mul(100)?.checked_add(d1 * 10 + d2)?;
    if d3 >= 5 {
        cents = cents.checked_add(1)?;
    }
    if neg && cents != 0 { cents.checked_neg() } else { Some(cents) }
}

/// Parse a decimal string such as `"25.00"`, `"5"`, or `"12.345"` to exact scale-2 integer.
pub fn parse_e2(raw: &str) -> i128 {
    try_parse_e2(raw).unwrap_or(0)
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
