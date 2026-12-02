# 05 — Audit Modul Health, Safety & Environment / HSE (P3)

**Bobot dalam Final Score:** `10.00%`  
**File Utama:** `HseService.php`, `HseScoringService.php`, `SafetyInspection.php`, `SafetyViolation.php`, `HseAssessmentCenter.php`.

---

## 1. Masalah yang Ditemukan

1. **Checklist Kosong Otomatis Dianggap Patuh (`true`):**  
   `HseService::recordInspection()` sebelumnya menerima `$checklist = []` lalu mengisi otomatis seluruh 6 item (`ppe_worn`, `machine_guard`, `safety_sop`, `cable_electrical`, `ergonomic_posture`, `emergency_access`) sebagai `true`, menghasilkan skor `100.00` meski inspektor tidak mengisi checklist.
2. **Potensi Ketidakkonsistenan Kolom vs `checklist_results`:**  
   `ppe_compliant`/`safety_sop_compliant` dapat bertentangan dengan `checklist_results['ppe_worn']`/`['safety_sop']`, dan empat item checklist lainnya (`machine_guard`, `cable_electrical`, `ergonomic_posture`, `emergency_access`) belum diverifikasi konsistensinya saat scoring.
3. **Drift Bobot di `KpiTemplateSeeder` vs `HseScoringService`:**  
   Seeder sebelumnya menyimpan `HSE-VIO 25%`, `HSE-TRN 10%`, `HSE-HZR`, sedangkan scoring service menggunakan `30/25/20/15/10` (`HSE-HZD`).
4. **Celah Anti-Manipulasi & Immutability:**  
   - Belum ada guard duplikasi inspeksi individu pada `(employee_id, inspection_date)`.
   - Belum menolak `attribution_scope = area_only` yang membawa `employee_id` atau `section_id` palsu pada inspeksi individu.
   - `SafetyInspection` dan `SafetyViolation` belum memblokir mutasi kolom histori maupun penghapusan `evidence_path` saat `updating`.
5. **Risiko Insentif Manipulatif pada Formula Hazard Reporting (`HSE-HZD`):**  
   Formula resmi `clamp(80 + (10 × hazard_reported) - (25 × unreported_hazards), 0, 100)` memberi +10 poin per laporan bahaya tanpa verifikasi/validasi kualitas laporan.

---

## 2. Root Cause

- Nilai default `?? true` pada pemrosesan checklist di `HseService`.
- Tidak adanya validasi ketat seluruh 6 kunci boolean pada write path dan read path scoring.
- Tidak adanya `static::updating` immutability guard pada model HSE.

---

## 3. Perbaikan yang Diimplementasikan

1. **Validasi Ketat 6 Item Checklist (`HseService::validateChecklistCompleteness`):**
   - Wajib mengirimkan seluruh 6 kunci (`ppe_worn`, `machine_guard`, `safety_sop`, `cable_electrical`, `ergonomic_posture`, `emergency_access`) sebagai boolean ketat (`true`/`false`); menolak array kosong, kunci hilang, nilai `null`, atau kunci tidak dikenal.
   - Menolak kontradiksi antara `ppe_compliant` vs `checklist['ppe_worn']` dan `safety_sop_compliant` vs `checklist['safety_sop']`.
   - Menyediakan helper eksplisit `HseService::defaultChecklist()` untuk pemanggil sah yang sengaja mengisi seluruh 6 boolean.
2. **Filter Read-Path & Integrasi KPI Runtime (`HseScoringService`):**
   - Inspeksi individu dengan `checklist_results` tidak lengkap/korup di DB **dikecualikan** dari scoring (dihitung di `incomplete_inspections_excluded`) dan tidak pernah dianggap 100%; jika tidak tersisa inspeksi valid, status `PENDING ASSESSMENT`.
   - Membaca `ppe_worn` dan `safety_sop` secara konsisten dari `checklist_results` tersimpan, serta mengekspor `checklist_compliance_avg` (rata-rata kepatuhan seluruh 6 item) di `metrics` untuk transparansi penuh.
   - Terhubung penuh ke `KpiRuntimeConfigResolver` (bobot + parameter `HSE-HZD`) dan mencatat `executed_formulas`.
   - Mempertahankan isolasi `area_only`, penalti hanya untuk pelanggaran `VERIFIED`, dan training point-in-time (`completed_date <= period_end`).
3. **Anti-Manipulasi & Immutability (`HseService`, `SafetyInspection`, `SafetyViolation`, `HseAssessmentCenter`):**
   - Menambahkan `PeriodLockGuard` pada `recordInspection()`, `recordViolation()`, `reviewViolation()`.
   - Menolak duplikasi inspeksi individu pada `(employee_id, inspection_date)`, menolak `employee_id` pada `area_only`, menolak spoofing `department_id`/`section_id`, dan menolak `hazard_reported_count < 0`.
   - Menambahkan `static::updating` guard pada `SafetyInspection` & `SafetyViolation` untuk melindungi record `is_locked`, `evidence_path`, dan kolom histori inti.
   - Normalisasi boolean ketat di `HseAssessmentCenter::saveInspection()` dan derivasi organisasi dari `$employee` untuk inspeksi individu.
4. **Formula Hazard Reporting TIDAK Diubah:**  
   Sesuai instruksi P3, formula `clamp(80 + 10×r - 25×u, 0, 100)` dipertahankan persis dan risikonya didokumentasikan pada bagian 7 serta `11-BUSINESS-RULE-QUESTIONS.md`.

---

## 4. File yang Berubah

- `app/Modules/Hse/Services/HseService.php`
- `app/Modules/Hse/Services/HseScoringService.php`
- `app/Modules/Hse/Models/SafetyInspection.php`
- `app/Modules/Hse/Models/SafetyViolation.php`
- `app/Livewire/Hse/HseAssessmentCenter.php`
- `database/seeders/KpiTemplateSeeder.php`
- `database/seeders/HseAndFiveSDemoSeeder.php`

---

## 5. Formula Resmi yang Digunakan (BCMath)

| Kode | Indikator | Bobot | Formula |
|---|---|---:|---|
| `HSE-PPE` | PPE Compliance (APD) | 30% | `(count(checklist.ppe_worn == true) / valid_individual_inspections) × 100` |
| `HSE-SOP` | Safety SOP Compliance | 25% | `(count(checklist.safety_sop == true) / valid_individual_inspections) × 100` |
| `HSE-VIO` | Safety Violation Record | 20% | `max(0, 100 - Σ verified_violation_penalty_points)` (Minor `-10`, Major `-25`, Critical `-50`) |
| `HSE-TRN` | Safety Training | 15% | `assigned == 0 ? 100 : (completed_on_or_before_period_end / assigned) × 100` |
| `HSE-HZD` | Hazard Reporting | 10% | `clamp(80 + (10 × hazard_reported) - (25 × verified_unreported_hazards), 0, 100)` |

---

## 6. Hasil Pengujian

- `Tests\Unit\HseScoringTest`: **3/3 PASS** (6-item checklist ketat menolak kosong/parsial/null/unknown/kontradiksi, baris DB korup dikecualikan -> `PENDING ASSESSMENT`, `area_only` terisolasi, pelanggaran terverifikasi vs unverified, point-in-time training, batas `HSE-HZD [0, 100]`).
- `Tests\Feature\HseAndFiveSAssessmentTest`: **5/5 PASS**.
- `Tests\Feature\ManualVsSystemScoringTest`: Manual `74.50` vs Sistem `74.50` (**Diff `0.00`**).

---

## 7. Risiko Tersisa & Keputusan Bisnis

1. **Risiko Manipulasi Pelaporan Bahaya (`HSE-HZD`):**  
   Karena `80 + 10 × hazard_reported` tidak mensyaratkan verifikasi validitas laporan bahaya, karyawan berpotensi membuat 2 laporan bahaya trivial/fiktif setiap bulan demi langsung mencapai `100.00` (+2.00 pada HSE / +0.20 pada Final Score).  
   **Rekomendasi:** Memerlukan status verifikasi HSE Officer (`verified_hazard_reports`) sebelum poin `+10` diberikan, atau menetapkan batas pelaporan per inspeksi. Dicatat di **BRQ-09**.
2. **Dampak 4 Item Checklist Lainnya terhadap Skor HSE:**  
   Saat ini `machine_guard`, `cable_electrical`, `ergonomic_posture`, dan `emergency_access` divalidasi ketat dan tersimpan pada `compliance_score` serta `metrics.checklist_compliance_avg`, namun skor numerik `HSE-PPE` dan `HSE-SOP` hanya membaca `ppe_worn` dan `safety_sop` sesuai business rule existing. Apakah `HSE-SOP` seharusnya menjadi rata-rata 5 item keselamatan non-APD (`machine_guard`, `safety_sop`, `cable_electrical`, `ergonomic_posture`, `emergency_access`)? Dicatat di **BRQ-10** (tidak diubah tanpa persetujuan manajemen).
