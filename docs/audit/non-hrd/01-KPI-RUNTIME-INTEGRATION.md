# 01 — Audit & Integrasi Runtime KPI Configuration (P0)

**Referensi Baseline Commit:** `3799ffaa06bcbe5c5e442a4e50ce8ebf2da1cc1f`  
**Branch:** `feature/non-hrd-scoring-hardening`  
**Cakupan:** Integrasi runtime antara `KpiConfigurationService`, `KpiTemplateSeeder`, `KpiRuntimeConfigResolver`, `KpiSafeFormulaEvaluator`, lima scoring service non-HRD (`Production`, `QC`, `IE`, `HSE`, `5S`), dan `AutomatedScoringEngine`.

---

## 1. Masalah yang Ditemukan

1. **Disconnection antara `KpiTemplateSeeder` dan Scoring Services:**  
   `ProductionScoringService`, `QcScoringService`, `IeScoringService`, `HseScoringService`, dan `FiveSScoringService` sebelumnya menggunakan konstanta bobot dan parameter hardcoded (misalnya `penalty_multiplier = 12`, bobot indikator statis). Perubahan bobot indikator atau penerbitan versi formula baru (v2+) di KPI Profile tidak pernah memengaruhi perhitungan runtime.
2. **Drift Konfigurasi Seeder HSE:**  
   `KpiTemplateSeeder::$sharedHseIndicators` sebelumnya menyimpan `HSE-VIO = 25%`, `HSE-TRN = 10%`, dan kode `HSE-HZR`, berbeda dengan spesifikasi operasional `HseScoringService` (`HSE-PPE 30%`, `HSE-SOP 25%`, `HSE-VIO 20%`, `HSE-TRN 15%`, `HSE-HZD 10%`).
3. **Fallback Diam-Diam saat KPI Profile Tidak Tersedia:**  
   Jika karyawan tidak memiliki KPI Profile aktif (`$profile === null`), `AutomatedScoringEngine` sebelumnya berpotensi jatuh ke default statis tanpa memblokir hasil secara eksplisit.
4. **Ketidaksinkronan Metadata Snapshot Formula:**  
   `AssessmentSnapshot::formula_versions_json` sebelumnya hanya membaca tabel `assessment_formulas` mentah tanpa mencatat formula & parameter yang benar-benar dieksekusi oleh masing-masing scoring service non-HRD.
5. **Tidak Ada Validasi Keamanan Ekspresi Formula:**  
   `KpiConfigurationService::createIndicator()` dan `publishFormulaVersion()` belum memvalidasi ekspresi formula terhadap whitelist operator/fungsi untuk mencegah injeksi sintaks atau ekspresi tidak valid.

---

## 2. Root Cause

- Tidak ada lapisan resolver terpusat yang memetakan indikator kanonik tiap modul non-HRD ke `AssessmentProfile` aktif serta mengekstrak `AssessmentFormula` efektif per `effective_date <= period_end`.
- Tidak tersedia evaluator matematika deterministik berbasis BCMath yang aman (bebas `eval()`).

---

## 3. Perbaikan yang Diimplementasikan

1. **Zero-`eval()` Safe Formula Evaluator (`KpiSafeFormulaEvaluator`):**
   - Recursive-descent parser murni menggunakan **BCMath (scale 8)** tanpa `eval()`.
   - Whitelist operator ketat: `+`, `-`, `*`, `/`, `(`, `)`.
   - Whitelist fungsi ketat: `min`, `max`, `clamp`, `abs`, `round`.
   - Pembagian dengan nol ditangani deterministik (`0.00000000`, tanpa PHP `DivisionByZeroError`).
   - Metode `validateSyntax()` menolak setiap fungsi/token di luar whitelist (seperti `eval`, `system`, `exec`, `shell_exec`, `$GLOBALS`, titik koma).
2. **Single Source of Truth Runtime Resolver (`KpiRuntimeConfigResolver`):**
   - Memetakan indikator kanonik dan parameter default untuk `production`, `qc`, `ie`, `hse`, dan `five_s`.
   - Memuat bobot, batas `min_score`/`max_score`, serta `AssessmentFormula` dengan `effective_date <= $periodEnd` dari `AssessmentProfile` aktif.
   - Mendukung resolusi override v2+ dari alias template departemen (contoh: `SEW-DEF` v2 dengan `penalty_multiplier = 15` efektif Desember 2026 meng-override parameter `QC-DEF` mulai Desember tanpa mengubah November).
   - Memvalidasi jumlah bobot indikator modul tepat `100.00%` (BCMath); jika tidak valid, mengembalikan `is_valid = false` sehingga scoring service memblokir evaluasi dengan status `INVALID KPI CONFIGURATION`.
3. **Validasi di `KpiConfigurationService`:**
   - Menambahkan `validateModuleIndicatorWeights()` dan `assertFormulaExpressionSafe()` pada pembuatan indikator dan penerbitan versi formula baru.
4. **Penyelarasan `KpiTemplateSeeder`:**
   - Menyelaraskan `$sharedHseIndicators` ke spesifikasi resmi `HSE-PPE (30%)`, `HSE-SOP (25%)`, `HSE-VIO (20%)`, `HSE-TRN (15%)`, `HSE-HZD (10%)` dengan parameter `base_score=80, bonus_per_report=10, penalty_per_unreported=25`.
   - *Catatan:* Database production `epms` tidak disentuh sesuai aturan audit. Sinkronisasi baris existing pada production wajib melalui migrasi/command yang disetujui saat rilis.
5. **Integrasi `AutomatedScoringEngine` & Snapshot:**
   - Meneruskan `$profile` yang teresolusi pada tanggal akhir periode ke seluruh 5 scoring service non-HRD.
   - Jika `$profile === null`, engine eksplisit mengembalikan `PENDING_ASSESSMENT` (`final_score = null`, `missing_sources = ['source' => 'kpi_profile']`).
   - Menyimpan `_meta` (`profile_code`, `profile_version`, `period_code`, `period_start`, `period_end`, `calculated_at`, `source_weight_sum`) dan peta lengkap `executed_formulas` ke `AssessmentSnapshot::formula_versions_json`.
   - Modul HRD (`HrdScoringService`) dan formula HRD **tidak diubah sama sekali**.

---

## 4. File yang Berubah

- **Baru:** `app/Modules/Kpi/Services/KpiSafeFormulaEvaluator.php`
- **Baru:** `app/Modules/Kpi/Services/KpiRuntimeConfigResolver.php`
- **Diubah:** `app/Modules/Kpi/Services/KpiConfigurationService.php`
- **Diubah:** `database/seeders/KpiTemplateSeeder.php`
- **Diubah:** `app/Modules/Scoring/Services/AutomatedScoringEngine.php`
- **Diubah:** `app/Modules/Production/Services/ProductionScoringService.php`
- **Diubah:** `app/Modules/Qc/Services/QcScoringService.php`
- **Diubah:** `app/Modules/Ie/Services/IeScoringService.php`
- **Diubah:** `app/Modules/Hse/Services/HseScoringService.php`
- **Diubah:** `app/Modules/FiveS/Services/FiveSScoringService.php`

---

## 5. Formula & Aturan Resolusi Runtime

- **Resolusi Profil:** Berdasarkan histori mutasi karyawan pada `end_date` periode (`KpiConfigurationService::resolveProfileForEmployeeAt()`).
- **Resolusi Bobot Sumber:** `AssessmentProfile::resolveWeightsAt($endDate)` — harus tepat `100.00%` (HRD 20%, Production 25%, QC 20%, IE 15%, HSE 10%, 5S 10% pada template standar produksi).
- **Resolusi Versi Formula:** `AssessmentFormula` terbaru dengan `effective_date <= $periodEnd`.
- **Validasi Total Bobot Indikator Modul:** `Σ weight_pct == 100.00` (toleransi `0.00`, BCMath scale 2).

---

## 6. Hasil Pengujian

- `Tests\Unit\KpiRuntimeIntegrationTest`: **5/5 PASS** (evaluator whitelist & blokir injeksi, blokir publikasi formula tidak aman, perubahan bobot 5S mengubah skor `80.00 -> 50.00`, effective date `SEW-DEF` v1 Nov `76.00` vs v2 Dec `70.00`, bobot modul `120.00%` ditolak dengan `INVALID KPI CONFIGURATION`).
- `Tests\Feature\NonHrdSnapshotIntegrityTest`: **PASS** (perubahan formula v2 setelah snapshot v1 menghasilkan snapshot v2 tanpa mengubah snapshot v1 maupun hash-nya).

---

## 7. Risiko Tersisa & Keputusan Bisnis

- **Risiko:** Database production `epms` existing mungkin masih memiliki baris indikator HSE lama (`HSE-VIO 25%`, `HSE-TRN 10%`, `HSE-HZR`) hasil seeding sebelum perbaikan ini. Perlu migrasi data satu kali pada saat deployment yang disetujui.
- **Keputusan Bisnis:** Lihat `11-BUSINESS-RULE-QUESTIONS.md` (BRQ-01) mengenai apakah indikator legacy departemen non-kanonik (seperti `SEW-TGT`, `CUT-OUT`) harus dikonsolidasikan sepenuhnya ke kode kanonik (`PROD-TGT`, `QC-DEF`, dst.) atau tetap memakai pemetaan alias.
