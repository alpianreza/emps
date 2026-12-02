# EPMS — PostgreSQL Database Schema Blueprint

Seluruh tabel menggunakan PostgreSQL 18 dengan standar:
- Primary key: `BIGSERIAL` (`$table->id()`)
- Nilai numerik presisi (skor, bobot, SMV, rasio): `NUMERIC(10,4)` atau `NUMERIC(6,2)` — **tanpa `FLOAT`/`DOUBLE`**
- Auditability: `created_at`, `updated_at`, `created_by`, `updated_by`
- Referential integrity: `ON DELETE RESTRICT` untuk master & transaksi historis (mencegah kehilangan jejak historis secara kaskade)
- Database Triggers: Proteksi immutability pada `audit_logs`, `employee_movements`, dan tabel snapshot penilaian.

---

## Grup 1: Organization & Employee (Phase 1–2)

| Tabel | Kolom Kunci | Keterangan & Constraint |
|---|---|---|
| `work_locations` | `id`, `code (UQ)`, `name`, `address`, `is_active` | Lokasi pabrik / plant |
| `departments` | `id`, `code (UQ)`, `name`, `parent_id (FK self)`, `description`, `is_active` | Hirarki departemen dinamis |
| `sections` | `id`, `department_id (FK)`, `code (UQ)`, `name`, `description`, `is_active` | Bagian di bawah departemen (Cutting, Sewing, dll.) |
| `positions` | `id`, `department_id (FK)`, `section_id (FK nullable)`, `code (UQ)`, `name`, `level`, `job_family`, `description`, `is_active` | Jabatan & pemetaan keluarga KPI |
| `employees` | `id`, `employee_code (UQ)`, `nik (UQ)`, `full_name`, `gender`, `join_date`, `department_id (FK)`, `section_id (FK nullable)`, `position_id (FK)`, `employment_type`, `contract_start`, `contract_end`, `supervisor_id (FK self)`, `work_location_id (FK)`, `employment_status`, `photo_path`, `email`, `phone`, `notes`, `deleted_at` | Master karyawan aktif & non-aktif (tanpa hard delete) |
| `employee_contracts` | `id`, `employee_id (FK)`, `contract_number (UQ)`, `contract_type`, `start_date`, `end_date`, `status`, `document_path`, `notes`, `created_by (FK users)` | Histori kontrak PKWT/PKWTT lengkap |
| `employee_movements` | `id`, `employee_id (FK)`, `movement_type`, `effective_date`, `end_date`, `from/to_department_id`, `from/to_section_id`, `from/to_position_id`, `from/to_work_location_id`, `from/to_employment_status`, `from/to_employment_type`, `from/to_supervisor_id`, `decree_number`, `reason`, `approved_by`, `created_by` | **IMMUTABLE** (Trigger DB mencegah DELETE). Interval `[effective_date, end_date]` menentukan KPI historis |
| `employee_documents` | `id`, `employee_id (FK)`, `document_type`, `title`, `document_number`, `file_path`, `original_filename`, `mime_type`, `file_size`, `issued_date`, `expiry_date`, `uploaded_by`, `notes` | Arsip berkas karyawan terotorisasi |

---

## Grup 2: HRD Operational Data (Phase 3)

| Tabel | Kolom Kunci |
|---|---|
| `attendance_schedules` | `id`, `employee_id`, `work_date`, `shift_code`, `scheduled_start`, `scheduled_end`, `scheduled_minutes`, `is_working_day`, `source` |
| `attendance_records` | `id`, `employee_id`, `attendance_date`, `clock_in`, `clock_out`, `late_minutes`, `early_leave_minutes`, `actual_work_minutes`, `status` (`present`, `late`, `excused_leave`, `sick_verified`, `unexcused_absent`, `holiday`), `fingerprint_device_id`, `raw_payload (JSONB)`, `is_locked` |
| `leave_records` | `id`, `employee_id`, `leave_type` (`annual`, `sick_doctor`, `maternity`, `official`, `unpaid`, `other`), `start_date`, `end_date`, `total_days`, `approval_status`, `document_path`, `approved_by` |
| `disciplinary_records` | `id`, `employee_id`, `letter_type` (`coaching`, `sp1`, `sp2`, `sp3`, `suspension`), `letter_number (UQ)`, `issued_date`, `valid_until`, `violation_category`, `description`, `document_path`, `status`, `issued_by` |
| `training_records` | `id`, `employee_id`, `training_code`, `training_name`, `category` (`hrd`, `sop`, `hse`, `technical`, `5s`), `scheduled_date`, `completed_date`, `is_mandatory`, `completion_status`, `score (NUMERIC 6,2)`, `certificate_path` |

---

## Grup 3: Production Operational Data (Phase 4)

| Tabel | Kolom Kunci |
|---|---|
| `production_orders` | `id`, `order_number (UQ)`, `buyer_name`, `style_code`, `style_name`, `order_qty`, `difficulty_factor (NUMERIC 6,4)`, `start_date`, `due_date`, `status` |
| `production_operations` | `id`, `department_id`, `section_id`, `operation_code (UQ)`, `operation_name`, `machine_type`, `standard_smv (NUMERIC 10,4)`, `difficulty_level`, `is_active` |
| `production_targets` | `id`, `production_order_id`, `operation_id`, `employee_id (nullable)`, `section_id`, `target_date`, `base_target_qty`, `adjusted_target_qty`, `smv_used (NUMERIC 10,4)`, `working_minutes_planned`, `version`, `change_reason` |
| `production_records` | `id`, `employee_id`, `production_order_id`, `operation_id`, `production_target_id`, `record_date`, `actual_output`, `rework_qty`, `smv_applied (NUMERIC 10,4)`, `earned_standard_minutes (NUMERIC 12,4)`, `sop_compliance_flag`, `is_locked`, `recorded_by` |
| `working_hours` | `id`, `employee_id`, `work_date`, `scheduled_minutes`, `effective_working_minutes`, `overtime_minutes`, `idle_non_operator_minutes` |
| `downtime_records` | `id`, `employee_id (nullable)`, `section_id`, `production_order_id`, `record_date`, `downtime_minutes`, `category` (`machine_breakdown`, `material_wait`, `power_outage`, `style_changeover`, `operator_caused`), `attributable_to_operator (BOOLEAN)`, `reason`, `verified_by` |

---

## Grup 4: Quality Control (Phase 5)

| Tabel | Kolom Kunci |
|---|---|
| `defect_categories` | `id`, `code (UQ)`, `name`, `severity` (`minor`, `major`, `critical`), `weight_multiplier (NUMERIC 6,4)`, `is_active` |
| `defect_root_causes` | `id`, `code (UQ)`, `name`, `cause_group` (`operator`, `machine`, `material`, `method`, `previous_process`, `environment`), `affects_operator_score (BOOLEAN)` |
| `qc_inspections` | `id`, `employee_id`, `production_order_id`, `operation_id`, `inspection_date`, `inspection_qty`, `passed_first_pass_qty`, `defect_qty`, `self_detected_qty`, `quality_compliance_flag`, `inspector_id (FK users)`, `is_locked` |
| `defect_records` | `id`, `qc_inspection_id`, `employee_id`, `defect_category_id`, `root_cause_id`, `defect_qty`, `is_repeated_defect (BOOLEAN)`, `investigation_status`, `investigation_notes`, `evidence_path`, `affects_operator_score (BOOLEAN)` |
| `rework_records` | `id`, `qc_inspection_id`, `employee_id`, `rework_qty`, `completed_qty`, `rework_date`, `root_cause_id`, `verified_by` |

---

## Grup 5: Industrial Engineering & Skill Matrix (Phase 6)

| Tabel | Kolom Kunci |
|---|---|
| `skill_categories` | `id`, `department_id`, `section_id`, `code (UQ)`, `name`, `skill_type` (`operation`, `machine`, `quality`, `technical`, `administrative`), `is_active` |
| `smv_standards` | `id`, `operation_id`, `style_code`, `smv_minutes (NUMERIC 10,4)`, `effective_date`, `version`, `approved_by` |
| `employee_skills` | `id`, `employee_id`, `skill_category_id`, `current_level` (`0..4` -> L0–L4), `current_score (NUMERIC 6,2)`, `last_assessed_at`, `verified_by`, UNIQUE(`employee_id`, `skill_category_id`) |
| `skill_assessments` | `id`, `employee_id`, `skill_category_id`, `assessor_id`, `assessment_date`, `previous_level`, `new_level`, `previous_score (NUMERIC 6,2)`, `new_score (NUMERIC 6,2)`, `evidence_path`, `verification_status` (`pending`, `verified`, `rejected`), `verified_by`, `notes` (**IMMUTABLE**) |
| `efficiency_records` | `id`, `employee_id`, `period_date`, `earned_minutes (NUMERIC 12,4)`, `available_minutes (NUMERIC 12,4)`, `efficiency_pct (NUMERIC 8,4)`, `source_reference` |

---

## Grup 6: HSE & 5S (Phase 7)

| Tabel | Kolom Kunci |
|---|---|
| `safety_inspections` | `id`, `inspector_id`, `inspection_date`, `work_location_id`, `department_id`, `section_id`, `employee_id (nullable — wajib diisi jika atribusi individu)`, `attribution_scope` (`individual`, `area_only`), `checklist_results (JSONB)`, `compliance_score (NUMERIC 6,2)`, `evidence_path`, `findings`, `corrective_action`, `status` |
| `safety_violations` | `id`, `employee_id`, `violation_date`, `violation_type` (`ppe`, `safety_sop`, `unsafe_act`, `hazard_unreported`), `severity`, `description`, `evidence_path`, `reported_by`, `verified_by`, `status` |
| `five_s_audits` | `id`, `auditor_id`, `audit_date`, `work_location_id`, `department_id`, `section_id`, `employee_id (nullable)`, `attribution_scope` (`individual`, `area_only`), `seiri_score`, `seiton_score`, `seiso_score`, `seiketsu_score`, `shitsuke_score`, `total_score (NUMERIC 6,2)`, `checklist_json (JSONB)`, `evidence_path` |
| `audit_findings` | `id`, `five_s_audit_id`, `employee_id (nullable)`, `pillar` (`seiri`..`shitsuke`), `finding_description`, `corrective_action`, `due_date`, `closed_at`, `evidence_path`, `status` |

---

## Grup 7: KPI Configuration, Assessment & KARTAP (Phase 2, 8, 9, 10)

| Tabel | Kolom Kunci |
|---|---|
| `assessment_profiles` | `id`, `code (UQ)`, `name`, `department_id (nullable)`, `section_id (nullable)`, `position_id (nullable)`, `job_family`, `effective_date`, `version`, `is_active`, `created_by` |
| `assessment_weights` | `id`, `assessment_profile_id`, `source_module` (`hrd`, `production`, `qc`, `ie`, `hse`, `five_s`), `weight_pct (NUMERIC 6,2)`, `is_required (BOOLEAN)`, `version`, `effective_date` |
| `assessment_indicators` | `id`, `assessment_profile_id`, `source_module`, `code`, `name`, `description`, `data_source`, `weight_pct (NUMERIC 6,2)`, `min_score (NUMERIC 6,2)`, `max_score (NUMERIC 6,2)`, `applicable_position_id`, `effective_date`, `version`, `is_active` |
| `assessment_formulas` | `id`, `assessment_indicator_id`, `formula_type` (`percentage`, `target_achievement`, `defect_rate`, `productivity`, `skill_based`, `threshold`, `weighted_average`), `formula_expression`, `parameters_json (JSONB)`, `version`, `effective_date`, `change_notes`, `created_by` (**IMMUTABLE VERSION HISTORY**) |
| `assessment_periods` | `id`, `code (UQ)`, `name`, `period_type` (`monthly`, `quarterly`, `annual`), `start_date`, `end_date`, `status` (`open`, `calculating`, `locked`, `reopened`), `locked_at`, `locked_by`, `lock_reason` |
| `assessment_results` | `id`, `employee_id`, `assessment_period_id`, `assessment_profile_id`, `department_id_at_period`, `position_id_at_period`, `hrd_score`, `production_score`, `qc_score`, `ie_score`, `hse_score`, `five_s_score`, `final_score (NUMERIC 8,4)`, `completeness_status` (`complete`, `pending_assessment`), `missing_sources (JSONB)`, `calculated_at`, `calculation_run_id` |
| `assessment_snapshots` | `id`, `assessment_result_id`, `employee_id`, `assessment_period_id`, `formula_versions_json (JSONB)`, `source_metrics_json (JSONB)`, `indicator_breakdown_json (JSONB)`, `weights_snapshot_json (JSONB)`, `snapshot_hash (SHA-256)`, `created_at` (**IMMUTABLE**) |
| `employee_performance_history` | `id`, `employee_id`, `year_index`, `period_start`, `period_end`, `average_score (NUMERIC 8,4)`, `applied_weight_pct (NUMERIC 6,2)`, `cumulative_score (NUMERIC 8,4)`, `trend_direction`, `positions_held_json (JSONB)` |
| `kartap_recommendations` | `id`, `employee_id`, `assessment_period_id`, `cumulative_score (NUMERIC 8,4)`, `score_category`, `is_data_complete (BOOLEAN)`, `eligibility_passed (BOOLEAN)`, `eligibility_checks_json (JSONB)`, `system_recommendation`, `management_decision` (`pending`, `approved_kartap`, `extend_contract`, `rejected`, `deferred`), `decided_by`, `decided_at`, `decision_notes` |

---

## Grup 8: Governance & Anti-Manipulation (Phase 1 & 12)

| Tabel | Kolom Kunci |
|---|---|
| `users` | `id`, `name`, `email (UQ)`, `password`, `employee_id (FK employees nullable UQ)`, `is_active`, `last_login_at`, `avatar_path` |
| `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` | Spatie Permission tables |
| `audit_logs` | `id`, `user_id`, `auditable_type`, `auditable_id`, `action`, `old_values (JSONB)`, `new_values (JSONB)`, `reason`, `approval_reference`, `ip_address`, `user_agent`, `created_at` (**IMMUTABLE DB TRIGGER**) |
| `correction_requests` | `id`, `request_number (UQ)`, `requested_by`, `employee_id`, `assessment_period_id`, `target_table`, `target_record_id`, `proposed_changes (JSONB)`, `reason`, `status` (`pending`, `under_review`, `approved`, `rejected`, `applied`), `reviewed_by`, `reviewed_at`, `decision_notes` |
| `approval_workflows` | `id`, `approvable_type`, `approvable_id`, `step_order`, `required_role`, `approver_id`, `status`, `notes`, `acted_at` |
| `evidence_attachments` | `id`, `attachable_type`, `attachable_id`, `file_path`, `original_filename`, `mime_type`, `file_size`, `sha256_hash`, `uploaded_by`, `created_at` |
| `system_settings` | `id`, `group`, `key (UQ)`, `value`, `value_type`, `description`, `updated_by` |
| `anomaly_alerts` | `id`, `assessment_period_id`, `employee_id`, `anomaly_type`, `severity`, `details_json (JSONB)`, `status` (`open`, `investigating`, `resolved`, `dismissed`), `resolved_by`, `resolution_notes` |
