# 03 — Audit Modul Quality Control / QC (P5)

**Bobot dalam Final Score:** `20.00%`  
**File Utama:** `QcService.php`, `QcScoringService.php`, `QcInspection.php`, `DefectRecord.php`, `DefectCategory.php`, `DefectRootCause.php`, `ReworkRecord.php`.

---

## 1. Masalah yang Ditemukan

1. **Parameter & Bobot Hardcoded di `QcScoringService`:**  
   Bobot (`35/20/15/15/10/5`) dan pengali penalti (`QC-DEF = 12`, `QC-RWK = 10`, `QC-RPT = 15`) belum terhubung ke `AssessmentProfile` aktif maupun `effective_date` formula.
2. **Celah Validasi Duplikasi & Kuantitas di `QcService`:**  
   - Belum memblokir baris defect duplikat dengan `(defect_category_id, root_cause_id, is_repeated_defect)` yang sama dalam satu inspeksi.
   - Belum memblokir `self_detected_qty < 0` atau `rework_qty > inspection_qty`.
   - Belum memvalidasi status `is_active = true` pada `DefectCategory` dan `DefectRootCause`.
   - Belum memblokir pencatatan atau investigasi pada periode `LOCKED`.
3. **Zero-Quantity Guard di `QcScoringService`:**  
   Jika korup di DB membuat `total_inspected_qty <= 0`, pembagian nol harus eksplisit menghasilkan `PENDING ASSESSMENT` alih-alih nilai semu.

---

## 2. Root Cause

- Validasi integritas baris defect dan status master kategori/root cause belum ditegakkan secara menyeluruh di `QcService::recordInspection()`.
- Belum ada koneksi ke `KpiRuntimeConfigResolver` dan `PeriodLockGuard`.

---

## 3. Perbaikan yang Diimplementasikan

1. **Hardening Validasi Input (`QcService`):**
   - Menambahkan `PeriodLockGuard::assertDateNotLocked()` pada `recordInspection()` dan `investigateDefect()`.
   - Menolak `inspection_qty <= 0`, `self_detected_qty < 0`, `defect_qty < 0`, `rework_qty < 0`, `rework_qty > inspection_qty`, `total_defect_qty > inspection_qty`.
   - Menolak `defect_qty > 0` tanpa klasifikasi `DefectRecord` (mencegah skor 100% palsu akibat defect tak terklasifikasi).
   - Mewajibkan `defect_category_id` dan `root_cause_id` aktif (`is_active = true`) untuk setiap baris defect.
   - Menolak duplikasi `(defect_category_id, root_cause_id, is_repeated_defect)` dalam satu inspeksi.
2. **Integrasi Runtime KPI & Guard Denominator (`QcScoringService`):**
   - Membaca bobot indikator dan parameter (`penalty_multiplier`, `penalty_per_event`) dari KPI Profile aktif efektif per `period_end` (termasuk override alias `SEW-DEF` v2+).
   - Mempertahankan presisi 6 desimal (`bcdiv(..., 6)`) sebelum pembulatan konsisten 2 desimal (memastikan rasio non-terminating seperti `1/300` akurat).
   - Menjaga atribusi ketat 6 root cause: hanya `RCA-OP` (`affects_operator_score = true` dan status `!= DISMISSED`) yang memengaruhi skor operator; 5 root cause eksternal (`RCA-MCH`, `RCA-MAT`, `RCA-MTH`, `RCA-PRV`, `RCA-ENV`) menghasilkan `0` penalti.
   - Mengembalikan `PENDING ASSESSMENT` jika `total_inspected_qty <= 0`.

---

## 4. File yang Berubah

- `app/Modules/Qc/Services/QcService.php`
- `app/Modules/Qc/Services/QcScoringService.php`

---

## 5. Formula Resmi yang Digunakan (BCMath)

- **Weighted Operator Defect Qty:** `Σ (operator_defect_qty × severity_weight)` (Minor `0.5×`, Major `1.0×`, Critical `2.0×`)

| Kode | Indikator | Bobot | Formula |
|---|---|---:|---|
| `QC-DEF` | Defect Rate (Operator) | 35% | `max(0, 100 - ((weighted_operator_defect_qty / total_inspected_qty) × 100 × penalty_multiplier))` (default `12`) |
| `QC-RWK` | Rework Rate (Operator) | 20% | `max(0, 100 - ((operator_rework_qty / total_inspected_qty) × 100 × penalty_multiplier))` (default `10`) |
| `QC-RPT` | Repeated Defect | 15% | `max(0, 100 - (repeated_operator_events × penalty_per_event))` (default `15`) |
| `QC-FPY` | First Pass Yield | 15% | `((total_inspected_qty - operator_defect_qty) / total_inspected_qty) × 100` |
| `QC-CMP` | Quality Compliance | 10% | `(compliant_inspections / total_inspections) × 100` |
| `QC-SLF` | Self Detection | 5% | `(self_detected_qty + operator_defect_qty) == 0 ? 100 : (self_detected_qty / (self_detected_qty + operator_defect_qty)) × 100` |

---

## 6. Hasil Pengujian

- `Tests\Unit\QcScoringTest`: **2/2 PASS** (pengujian individual seluruh 6 root cause: `RCA-OP` kena penalti akurat `60.00` pada `10/300`, sedangkan `RCA-MCH`, `RCA-MAT`, `RCA-MTH`, `RCA-PRV`, `RCA-ENV` masing-masing `100.00`; validasi 7 skenario input tidak valid).
- `Tests\Feature\QcAssessmentTest`: **6/6 PASS**.
- `Tests\Feature\ManualVsSystemScoringTest`: Manual `77.11` vs Sistem `77.11` (**Diff `0.00`**).

---

## 7. Risiko Tersisa & Keputusan Bisnis

- **Aturan Batas Rework vs Defect:** Saat ini `rework_qty <= inspection_qty` diizinkan (karena satu garment defect dapat dirework ulang hingga lulus, sesuai regression test `QcAssessmentTest`). Jika manajemen ingin membatasi `rework_qty <= defect_qty`, lihat **BRQ-05** di `11-BUSINESS-RULE-QUESTIONS.md`.
- **Inspeksi QC Tanpa Evidence Foto:** Tabel `qc_inspections` tidak mewajibkan lampiran foto evidence per inspeksi; audit QC tanpa evidence tetap diterima sesuai skema existing. Lihat **BRQ-06**.
