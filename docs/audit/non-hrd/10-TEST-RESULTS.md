# 10 — Hasil Pengujian, Quality Gates & Migrasi Database

**Tanggal Eksekusi:** 2026-12-02  
**Branch:** `feature/non-hrd-scoring-hardening`  
**Database Pengujian:** `epms_test` (PostgreSQL 18, terisolasi; database production `epms` tidak diubah)  
**Runtime:** PHP (`C:\xampp\php\php.exe` dengan `pdo_pgsql`, `bcmath`, `gd`, `zip`)

---

## 1. Ringkasan Quality Gates

| Pemeriksaan | Perintah | Hasil | Catatan |
|---|---|---|---|
| **Suite Unit Baru (6 Suite)** | `php artisan test tests/Unit` | **20/20 PASS** (19 baru + 1 Example) | 100% lulus |
| **Suite Feature Baru (5 Suite)** | `php artisan test tests/Feature/NonHrd*.php tests/Feature/ManualVsSystemScoringTest.php` | **11/11 PASS** | 100% lulus (termasuk 15-employee simulation & Manual vs System) |
| **Seluruh Suite PHPUnit** | `php artisan config:clear && php artisan test` | **106 PASS, 1 FAIL** (1.828 assertions, `364.47s`) | 100% test domain, scoring, KPI, HRD, & regresi LULUS; 1 gagal adalah `ExampleTest` pre-existing di `main` (copy `/login`) |
| **Laravel Pint** | `php vendor/bin/pint --dirty --test` | **PASS** | Seluruh file yang diubah & ditambahkan lolos standar formatting Laravel Pint |
| **Static Analysis (PHPStan / Psalm)** | `Test-Path vendor/bin/phpstan` / `psalm` | **TIDAK TERSEDIA** | Tidak terpasang pada repository (`vendor/bin/phpstan` & `vendor/bin/psalm` tidak ada); dilaporkan secara transparan |
| **Database Migration Test** | `DB_DATABASE=epms_test php artisan migrate:fresh --force` | **20/20 PASS** | Seluruh 20 file migrasi + trigger immutability PostgreSQL berjalan bersih dari nol di `epms_test` |

---

## 2. Rincian Suite Baru (11 Suite — 30 Test Baru — 100% PASS)

### Unit Tests (`tests/Unit/`)
| Suite | Jumlah Test | Status | Cakupan Utama |
|---|---:|---|---|
| `Tests\Unit\KpiRuntimeIntegrationTest` | 5 | **PASS** | Whitelist `KpiSafeFormulaEvaluator` & blokir injeksi, blokir publikasi formula berbahaya, perubahan bobot KPI dinamis (`80.00 -> 50.00`), effective date v1/v2 `SEW-DEF` (`76.00` Nov vs `70.00` Dec), invalid bobot modul `120%` -> `INVALID KPI CONFIGURATION` |
| `Tests\Unit\ProductionScoringTest` | 3 | **PASS** | Keadilan SMV (1.0 vs 2.5), lembur +120m, isolasi downtime section, coverage `working_hours` hilang -> `PENDING ASSESSMENT`, output 0 + rework = `0.00`, batas input & section spoof |
| `Tests\Unit\QcScoringTest` | 2 | **PASS** | Pengujian seluruh 6 root cause (`RCA-OP` vs `RCA-MCH`, `RCA-MAT`, `RCA-MTH`, `RCA-PRV`, `RCA-ENV`), penolakan qty 0/negatif, root cause kosong, unclassified defect, overflow, & duplikasi baris defect |
| `Tests\Unit\IeScoringTest` | 3 | **PASS** | Pending dikecualikan, skala L0–L4 terjaga, duplikasi diblokir, osilasi `L2->L1->L2` = delta `0`, multi-step `L2->L3->L4` = delta `+2`, sync efisiensi exact `450/500 = 90.00%` |
| `Tests\Unit\HseScoringTest` | 3 | **PASS** | Validasi ketat 6 item checklist (tolak kosong/parsial/null/unknown/kontradiksi), baris DB korup dikecualikan -> `PENDING`, `area_only` terisolasi, pelanggaran verified vs unverified, point-in-time training, batas `HSE-HZD` |
| `Tests\Unit\FiveSScoringTest` | 3 | **PASS** | Validasi ketat 20 item checklist (tolak kosong/hilang pilar/hilang item/null; explicit all-false valid `0.00`), baris DB korup dikecualikan, `area_only` terisolasi, open finding tanpa penalti sepihak |

### Feature Tests (`tests/Feature/`)
| Suite | Jumlah Test | Status | Cakupan Utama |
|---|---:|---|---|
| `Tests\Feature\NonHrdAssessmentIntegrationTest` | 2 | **PASS** | Simulasi 15 karyawan (`EMP001`–`EMP015`) + 9 skenario operasional kompleks (`EMP016`–`EMP017`) + isolasi ranking |
| `Tests\Feature\NonHrdAssessmentCompletenessTest` | 5 | **PASS** | Seluruh kombinasi P1 (`optional+0%`, `optional+>0%`, `required+0%`, sum `!= 100%`, missing KPI profile) |
| `Tests\Feature\NonHrdAssessmentSecurityTest` | 2 | **PASS** | 12 vektor keamanan & anti-manipulasi, locked period across 5 modules, immutability evidence, RBAC 403, audit log, pending excluded from ranking |
| `Tests\Feature\NonHrdSnapshotIntegrityTest` | 1 | **PASS** | 9 field wajib snapshot, v1 -> source & formula mutation -> recalculate -> v2, v1 & hash v1 tetap identik, deteksi tamper hash |
| `Tests\Feature\ManualVsSystemScoringTest` | 1 | **PASS** | Kalkulasi manual independen vs EMPS pada Production, QC, IE, HSE, 5S, & Final Score — selisih `0.00` (toleransi `<= 0.01`) |

---

## 3. Rincian Regression Tests Existing (76/76 Domain & Scoring PASS)

| Suite Existing | Jumlah Test | Status |
|---|---:|---|
| `Tests\Unit\ExampleTest` | 1 | **PASS** |
| `Tests\Feature\AntiManipulationAndSecurityHardeningTest` | 3 | **PASS** |
| `Tests\Feature\AuthenticationAndRbacTest` | 8 | **PASS** |
| `Tests\Feature\AutomatedScoringEngineTest` | 5 | **PASS** |
| `Tests\Feature\EmployeeManagementAndImmutabilityTest` | 6 | **PASS** |
| `Tests\Feature\ExecutiveDashboardAndReportsTest` | 4 | **PASS** |
| `Tests\Feature\HistoricalPerformanceTest` | 4 | **PASS** |
| `Tests\Feature\HrdAssessmentTest` | 7 | **PASS** *(HRD tidak diubah)* |
| `Tests\Feature\HseAndFiveSAssessmentTest` | 5 | **PASS** |
| `Tests\Feature\IeAssessmentTest` | 5 | **PASS** |
| `Tests\Feature\MasterlistExcelImportTest` | 1 | **PASS** |
| `Tests\Feature\OrganizationAndKpiConfigurationTest` | 6 | **PASS** |
| `Tests\Feature\PermanentRecommendationAndRankingTest` | 4 | **PASS** |
| `Tests\Feature\ProductionAssessmentTest` | 5 | **PASS** |
| `Tests\Feature\QcAssessmentTest` | 6 | **PASS** |
| `Tests\Feature\RawFingerprintCsvImportTest` | 1 | **PASS** |
| `Tests\Feature\ScoringAccuracyAndFairnessAuditTest` | 5 | **PASS** |
| `Tests\Feature\ExampleTest` *(pre-existing unrelated login UI copy)* | 1 | **FAIL (Pre-existing on `main`)** |

---

## 4. Test yang Gagal / Tidak Dapat Dijalankan & Alasannya

1. **`Tests\Feature\ExampleTest::test_root_redirects_unauthenticated_visitors_to_login` (FAIL — Pre-existing di `main`):**
   - **Alasan:** Halaman `/login` menampilkan heading `"Masuk ke Sistem"`, sedangkan `tests/Feature/ExampleTest.php:12` (sudah ada pada commit baseline `3799ffaa06bcbe5c5e442a4e50ce8ebf2da1cc1f`) masih menguji string lama `"Masuk ke Akun Anda"`.
   - **Tindakan:** Sesuai aturan pengerjaan (tidak menonaktifkan/melemahkan test dan tidak mengubah hal di luar scope non-HRD), test ini tidak dimodifikasi dan dilaporkan secara transparan.
2. **Static Analysis (PHPStan / Larastan / Psalm — TIDAK DAPAT DIJALANKAN):**
   - **Alasan:** Paket static analyzer tidak terpasang di `vendor/bin/` pada repository.
