# 02 — Audit Modul Production (P6)

**Bobot dalam Final Score:** `25.00%`  
**File Utama:** `ProductionService.php`, `ProductionScoringService.php`, `ProductionRecord.php`, `ProductionTarget.php`, `WorkingHour.php`, `DowntimeRecord.php`, `ProductionOrder.php`, `ProductionOperation.php`.

---

## 1. Masalah yang Ditemukan

1. **Asumsi 480 Menit saat `working_hours` Hilang:**  
   Jika terdapat `ProductionRecord` tanpa baris `WorkingHour` pada tanggal kerja yang sama (misalnya hasil impor/legacy data), `ProductionScoringService` sebelumnya diam-diam mengasumsikan `480` menit kerja standar alih-alih menandai data tidak lengkap.
2. **Konfigurasi Bobot & Parameter Hardcoded:**  
   Bobot 7 indikator (`30/25/10/10/10/10/5`), `cap_max = 100`, `penalty_multiplier = 8`, dan `target_ops = 2` sebelumnya belum terhubung ke `AssessmentProfile` aktif.
3. **Celahan Validasi Input & Manipulasi Section:**  
   - `recordDowntime()` belum memvalidasi kecocokan `section_id` terhadap section karyawan yang dipilih (potensi spoofing section).
   - `recordWorkingHour()` dan `recordProductionOutput()` belum membatasi durasi lembur ekstrem (`> 720` menit), jam kerja di luar `1..1440` menit, atau input pada periode `LOCKED`.

---

## 2. Root Cause

- Tidak ada pemeriksaan cakupan (`coverage check`) antara tanggal-tanggal pada `production_records` dengan ketersediaan record `working_hours`.
- Belum ada `PeriodLockGuard` di lapisan service penulisan operasional produksi.

---

## 3. Perbaikan yang Diimplementasikan

1. **Coverage Check `working_hours` (P6 #14):**  
   `ProductionScoringService::evaluate()` kini memverifikasi setiap tanggal produksi (`record_date`) memiliki record `WorkingHour` yang sah (`effective_working_minutes > 0`). Jika ada tanggal tanpa jam kerja valid, status dikembalikan `PENDING ASSESSMENT` dengan daftar eksplisit `missing_working_hour_dates` — tidak pernah mengarang 480 menit.
2. **Integrasi Runtime KPI (`KpiRuntimeConfigResolver`):**  
   Seluruh bobot dan parameter (`cap_max`, `penalty_multiplier`, `target_ops`) diambil dari KPI Profile aktif efektif per `period_end` dan dicatat pada `executed_formulas`.
3. **Hardening Validasi & Anti-Manipulasi (`ProductionService`):**
   - Menambahkan `PeriodLockGuard::assertDateNotLocked()` pada `recordProductionOutput()`, `recordDowntime()`, dan `recordWorkingHour()`.
   - Menolak output negatif, rework negatif, `rework_qty > actual_output` (saat `actual_output > 0`), `downtime_minutes` di luar `1..1440`, `effective_working_minutes` di luar `1..1440`, `overtime_minutes` di luar `0..720`.
   - Menolak `section_id` downtime yang bertentangan dengan section karyawan.
4. **Pertahanan Perbaikan Baseline yang Sudah Ada:**
   - Isolasi section downtime (`section_id = NULL` tidak bocor ke karyawan Masterlist tanpa section; downtime section Sewing tidak bocor ke Cutting).
   - Multi-operasi pada hari yang sama tidak menduplikasi jam kerja atau target menit harian.
   - `actual_output = 0` dengan `rework_qty > 0` tetap menghasilkan `PROD-RWK = 0.00` dan `PROD-FLX = 0.00` (tidak pernah 100%).

---

## 4. File yang Berubah

- `app/Modules/Production/Services/ProductionService.php`
- `app/Modules/Production/Services/ProductionScoringService.php`
- `app/Modules/Scoring/Services/PeriodLockGuard.php` (baru)

---

## 5. Formula Resmi yang Digunakan (BCMath)

- **Earned Standard Minutes:** `Σ (actual_output × smv_applied)`
- **Available Working Minutes (per hari kerja unik):** `Σ max(1, (effective_working_minutes + overtime_minutes) - non_operator_downtime_minutes)`
- **Active Production Minutes:** `max(0, available_working_minutes - operator_downtime_minutes)`

| Kode | Indikator | Bobot | Formula |
|---|---|---:|---|
| `PROD-TGT` | Target Achievement | 30% | `min(cap_max, (earned_standard_minutes / target_standard_minutes) × 100)` |
| `PROD-PRD` | Productivity (SMV Efficiency) | 25% | `min(cap_max, (earned_standard_minutes / available_working_minutes) × 100)` |
| `PROD-UTL` | Working Time Utilization | 10% | `min(100, (active_production_minutes / available_working_minutes) × 100)` |
| `PROD-CMP` | Job Completion | 10% | `(on_time_records / total_records) × 100` |
| `PROD-RWK` | Rework Rate | 10% | `actual_output == 0 ? 0 : max(0, 100 - ((rework_qty / actual_output) × 100 × penalty_multiplier))` (default multiplier `8`) |
| `PROD-SOP` | SOP Compliance | 10% | `(sop_compliant_records / total_records) × 100` |
| `PROD-FLX` | Work Flexibility | 5% | `min(100, (distinct_productive_operations / target_ops) × 100)` (default `target_ops = 2`, hanya operasi `actual_output > 0`) |

---

## 6. Hasil Pengujian

- `Tests\Unit\ProductionScoringTest`: **3/3 PASS** (keadilan SMV 1.0 vs 2.5, lembur +120m, isolasi downtime section, coverage `working_hours` hilang -> `PENDING ASSESSMENT`, output 0 + rework -> `0.00`, validasi batas input & section spoof).
- `Tests\Feature\ProductionAssessmentTest`: **5/5 PASS**.
- `Tests\Feature\ManualVsSystemScoringTest`: Manual `89.34` vs Sistem `89.34` (**Diff `0.00`**).

---

## 7. Risiko Tersisa & Keputusan Bisnis

- **Cakupan Hari Kerja terhadap Jadwal HRD:** Saat ini cakupan memastikan setiap tanggal yang memiliki `ProductionRecord` wajib memiliki `WorkingHour`. Namun jika seorang operator hanya memiliki 1 hari `ProductionRecord` dari 22 hari hadir HRD, skor produksi tetap `COMPLETE`. Lihat **BRQ-02** di `11-BUSINESS-RULE-QUESTIONS.md` untuk ambang minimum cakupan hari kerja produksi.
- **Keadilan `PROD-FLX` untuk Spesialis 1 Mesin:** Operator spesialis satu operasi (mis. auto-cutter atau bordir khusus) maksimal mendapat `50%` pada `PROD-FLX` (dampak `-2.50` pada skor Production / `-0.625` pada Final Score). Lihat **BRQ-03**.
- **Target `PROD-TGT` vs `PROD-PRD`:** Pada kondisi standar tanpa override target manual, `target_standard_minutes == available_working_minutes`, sehingga `PROD-TGT` dan `PROD-PRD` bernilai identik (bobot efektif 55% pada efisiensi SMV). Lihat **BRQ-04**.
