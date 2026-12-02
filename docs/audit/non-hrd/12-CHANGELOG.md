# 12 — Changelog (`feature/non-hrd-scoring-hardening`)

**Base Commit:** `3799ffaa06bcbe5c5e442a4e50ce8ebf2da1cc1f` (`main`)  
**Branch:** `feature/non-hrd-scoring-hardening`  
**Cakupan:** P0–P6 Non-HRD Scoring Hardening, KPI Runtime Integration, Completeness, Security & Anti-Manipulation, Snapshot Integrity, Simulation, Independent Calculation Validation, & Audit Documentation.  
**Batas Ketat:** Zero perubahan pada modul HRD (`app/Modules/Hrd`), zero perubahan pada database production `epms`, zero penggunaan `eval()`.

---

## 1. File Baru

### Runtime KPI & Locked-Period Protection
- `app/Modules/Kpi/Services/KpiSafeFormulaEvaluator.php` — Recursive-descent BCMath formula evaluator aman (zero `eval()`, whitelist operator & fungsi `min`, `max`, `clamp`, `abs`, `round`, validasi sintaks).
- `app/Modules/Kpi/Services/KpiRuntimeConfigResolver.php` — Resolver runtime single-source-of-truth yang menghubungkan `AssessmentProfile` aktif, bobot indikator tervalidasi (`100.00%`), `AssessmentFormula` berdasarkan `effective_date <= period_end`, override alias v2+, dan metadata `executed_formulas`.
- `app/Modules/Scoring/Services/PeriodLockGuard.php` — Guard terpusat pemblokiran penulisan/mutasi operasional pada tanggal yang berada di dalam periode `LOCKED`.

### Unit Test Suites (6 Suite)
- `tests/Unit/KpiRuntimeIntegrationTest.php`
- `tests/Unit/ProductionScoringTest.php`
- `tests/Unit/QcScoringTest.php`
- `tests/Unit/IeScoringTest.php`
- `tests/Unit/HseScoringTest.php`
- `tests/Unit/FiveSScoringTest.php`

### Feature Test Suites (5 Suite)
- `tests/Feature/NonHrdAssessmentIntegrationTest.php` (Simulasi 15 karyawan `EMP001`–`EMP015` + skenario kompleks tambahan)
- `tests/Feature/NonHrdAssessmentCompletenessTest.php` (Seluruh kombinasi `is_required`, bobot `0`/`>0`, total `!= 100%`, missing KPI profile)
- `tests/Feature/NonHrdAssessmentSecurityTest.php` (12 vektor keamanan & anti-manipulasi + RBAC + audit log + ranking exclusion)
- `tests/Feature/NonHrdSnapshotIntegrityTest.php` (9 field wajib snapshot + v1/v2 immutability + SHA-256 verification)
- `tests/Feature/ManualVsSystemScoringTest.php` (Kalkulasi manual independen vs EMPS dengan toleransi `<= 0.01`)

### Dokumentasi Audit (13 Dokumen)
- `docs/audit/non-hrd/00-EXECUTIVE-SUMMARY.md` s/d `docs/audit/non-hrd/12-CHANGELOG.md`

---

## 2. File yang Diubah

### P0 — KPI Runtime & Automated Scoring Engine (P1)
- `app/Modules/Kpi/Services/KpiConfigurationService.php` — Menambahkan `validateModuleIndicatorWeights()` dan `assertFormulaExpressionSafe()` saat pembuatan indikator & publikasi versi formula.
- `database/seeders/KpiTemplateSeeder.php` — Menyelaraskan `$sharedHseIndicators` ke spesifikasi resmi (`30/25/20/15/10`, kode `HSE-HZD`, parameter hazard reporting).
- `app/Modules/Scoring/Services/AutomatedScoringEngine.php` — Memblokir missing KPI profile secara eksplisit, memvalidasi total bobot sumber tepat `100.00%`, menegakkan aturan P1 (optional+0% tidak memblokir, optional+>0% memblokir tanpa renormalisasi diam-diam), meneruskan `$profile` aktif ke 5 service non-HRD, dan merekam `_meta` + `executed_formulas` aktual ke `AssessmentSnapshot`.

### P2 — 5S Checklist Validation & Hardening
- `app/Modules/FiveS/Enums/FiveSPillar.php` — Menambahkan `allPassedChecklist()` dan `validateChecklistCompleteness()` (validasi ketat 5 pilar × 4 item = 20 boolean).
- `app/Modules/FiveS/Services/FiveSService.php` — Validasi 20-item checklist wajib, `PeriodLockGuard`, guard duplikasi audit individu, guard `area_only` & `section_id`.
- `app/Modules/FiveS/Services/FiveSScoringService.php` — Integrasi `KpiRuntimeConfigResolver`, filter read-path mengecualikan audit DB dengan checklist tidak lengkap, ekspor `executed_formulas`.
- `app/Modules/FiveS/Models/FiveSAudit.php` — Guard `static::updating` melindungi `is_locked`, `evidence_path`, `checklist_json`, dan skor 5 pilar.
- `app/Livewire/FiveS/FiveSAssessmentCenter.php` — Normalisasi boolean ketat checklist & derivasi organisasi dari `$employee` untuk scope individu.

### P3 — HSE Checklist Validation & Hardening
- `app/Modules/Hse/Services/HseService.php` — Menambahkan `defaultChecklist()` & `validateChecklistCompleteness()` (6 boolean ketat), validasi konsistensi `ppe_compliant`/`safety_sop_compliant`, guard `hazard_reported_count >= 0`, `PeriodLockGuard`, guard duplikasi inspeksi individu, guard `area_only` & `section_id`.
- `app/Modules/Hse/Services/HseScoringService.php` — Integrasi `KpiRuntimeConfigResolver`, filter read-path mengecualikan inspeksi DB dengan checklist tidak lengkap, membaca `ppe_worn`/`safety_sop` langsung dari `checklist_results`, ekspor `checklist_compliance_avg` & `executed_formulas`.
- `app/Modules/Hse/Models/SafetyInspection.php` — Guard `static::updating` melindungi `is_locked`, `evidence_path`, dan kolom histori inti.
- `app/Modules/Hse/Models/SafetyViolation.php` — Guard `static::updating` melindungi `is_locked`, `evidence_path`, dan kolom histori inti.
- `app/Livewire/Hse/HseAssessmentCenter.php` — Normalisasi boolean ketat checklist & derivasi organisasi dari `$employee` untuk scope individu.
- `database/seeders/HseAndFiveSDemoSeeder.php` — Menggunakan `HseService::defaultChecklist($row[2], $row[3])` secara eksplisit (tidak lagi mengirim `[]`).

### P4 — IE Competency & Improvement Hardening
- `app/Modules/Ie/Services/IeService.php` — Guard duplikasi asesmen skill `(employee_id, skill_category_id, assessment_date, new_level)` dan `PeriodLockGuard`.
- `app/Modules/Ie/Services/IeScoringService.php` — Integrasi `KpiRuntimeConfigResolver` (bobot & parameter dinamis) dan ekspor `executed_formulas`.
- `app/Modules/Ie/Models/SkillAssessment.php` — Proteksi immutability `evidence_path` dan `evidence_original_name` pada `static::updating`.

### P5 — QC Scoring Validation & Hardening
- `app/Modules/Qc/Services/QcService.php` — `PeriodLockGuard`, validasi `self_detected_qty >= 0`, `rework_qty <= inspection_qty`, status aktif kategori & root cause, serta pemblokiran baris defect duplikat.
- `app/Modules/Qc/Services/QcScoringService.php` — Integrasi `KpiRuntimeConfigResolver` (termasuk override alias `SEW-DEF` v2+), guard `total_inspected_qty <= 0`, dan ekspor `executed_formulas`.

### P6 — Production Scoring Validation & Hardening
- `app/Modules/Production/Services/ProductionService.php` — `PeriodLockGuard`, validasi batas numerik output/rework/downtime/working_hours/overtime, dan validasi kecocokan `section_id` downtime terhadap karyawan.
- `app/Modules/Production/Services/ProductionScoringService.php` — Integrasi `KpiRuntimeConfigResolver`, coverage check `working_hours` (menolak asumsi 480m saat hilang -> `PENDING ASSESSMENT`), dan ekspor `executed_formulas`.

### Penyesuaian Pemanggilan Checklist Eksplisit pada Regression Test Existing (Zero Assertion Dihapus/Dilemahkan)
- `tests/Feature/HseAndFiveSAssessmentTest.php`
- `tests/Feature/AutomatedScoringEngineTest.php`
- `tests/Feature/ScoringAccuracyAndFairnessAuditTest.php`
