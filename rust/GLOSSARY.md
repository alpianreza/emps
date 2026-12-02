# EPMS Domain Glossary (PHP → Rust)

| Domain Term | Meaning | PostgreSQL Table / Column | Rust Naming |
| :--- | :--- | :--- | :--- |
| **NIK Karyawan** | Employee company ID (e.g. `YHS15348`). Never KTP `nik`. | `employees.employee_code` | `Employee::employee_code` |
| **PKWTT** | Permanent employee (`Karyawan Tetap (PKWTT)`). | `employees.employment_type = 'pkwtt'` | `EmploymentType::Pkwtt` |
| **PKWT** | Contract employee (`Kontrak (PKWT)`). | `employees.employment_type = 'pkwt'` | `EmploymentType::Pkwt` |
| **Raw Fingerprint CSV** | 3-column headerless machine export (`YYYY-MM-DD HH:MM:SS,MASUK\|PULANG,PIN`). | `attendance_records` (`source='fingerprint_import'`), `attendance_schedules` | `services::hrd::fingerprint_import` |
| **Rekap Absen Harian (.xlsx)** | Multi-sheet `dd-mm-yyyy` exception workbook (`ALPA`, `SAKIT`, `CUTI & IZIN`). | `attendance_records` (`source='hrd_absence_excel'`), `leave_records` (`[IMPOR-REKAP-ABSEN]`) | `services::hrd::absence_excel_import` |
| **Retroaktif `SAKIT Nx`** | Consecutive sick streak (`2x`, `3x`, `5x`) promoting prior working-day `ALPA` to `sick_verified`. | `attendance_records.status = 'sick_verified'` | `apply_retroactive_sick_streaks` |
| **HRD 7 Indicators** | `HRD-ATT` (25%), `HRD-PNC` (20%), `HRD-DSP` (20%), `HRD-REG` (10%), `HRD-TRN` (10%), `HRD-ADM` (5%), `HRD-WHC` (10%) + progressive Alpha cap. | `attendance_*`, `leave_records`, `disciplinary_records`, `training_records`, `employee_documents` | `services::hrd::scoring` |
| **Mode Per-Line Non-SMV** | Default Production (`PROD-TGT/PRD/CST`) & QC (`QC-DEF/FPY/RWK`) scoring when `enable_smv_module = false`. | `system_settings`, `production_records`, `qc_records`, `employee_movements` | `services::production::scoring`, `services::qc::scoring` |
| **Period Lock** | Locks attendance & assessment records in closed periods (`is_locked = true`). | `attendance_records.is_locked`, `performance_periods` | `is_locked` guard |
| **Audit Log** | Append-only governance trail for every HRD/operational mutation. | `audit_logs` | `services::governance::audit_log` |
