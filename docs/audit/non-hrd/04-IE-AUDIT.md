# 04 — Audit Modul Industrial Engineering / IE (P4)

**Bobot dalam Final Score:** `15.00%`  
**File Utama:** `IeService.php`, `IeScoringService.php`, `SkillAssessment.php`, `EmployeeSkill.php`, `EfficiencyRecord.php`, `SkillCategory.php`.

---

## 1. Masalah yang Ditemukan

1. **Potensi Duplikasi Asesmen Skill:**  
   `IeService::recordSkillAssessment()` sebelumnya belum menolak pengiriman asesmen ganda untuk `(employee_id, skill_category_id, assessment_date, new_level)` yang identik.
2. **Potensi Penghapusan/Pengubahan Evidence Asesmen Skill:**  
   `SkillAssessment::updating` melindungi kolom level dan tanggal, tetapi belum memblokir penghapusan/penimpaan `evidence_path` dan `evidence_original_name` setelah bukti diunggah.
3. **Konfigurasi Bobot & Parameter Hardcoded di `IeScoringService`:**  
   Bobot 6 indikator (`25/25/15/15/10/10`) serta parameter `cap_max`, `target_count`, `base_score`, `upgrade_step`, `downgrade_step`, `ceiling_threshold` belum terhubung ke `AssessmentProfile` aktif.
4. **Perlindungan Periode Terkunci:**  
   `recordSkillAssessment()`, `verifySkillAssessment()`, dan `recordEfficiency()` belum menggunakan `PeriodLockGuard`.
5. **Risiko Kontribusi Ganda Satu Skill pada Competency & Improvement (P4):**  
   Satu skill yang naik level pada periode berjalan (misal asesmen awal L0->L4 pada periode yang sama atau upgrade L2->L3) secara desain existing berkontribusi pada `IE-SKL`/`IE-MCH`/`IE-OPR` (kompetensi saat ini) sekaligus `IE-IMP` (delta periode).

---

## 2. Root Cause

- Tidak ada unique/duplicate guard di `IeService::recordSkillAssessment()`.
- Kolom evidence belum dimasukkan dalam guard immutability `SkillAssessment::updating`.
- Integrasi `KpiRuntimeConfigResolver` dan `PeriodLockGuard` belum dipasang.

---

## 3. Perbaikan yang Diimplementasikan

1. **Pencegahan Duplikasi & Manipulasi Asesmen (`IeService`):**
   - Menolak asesmen ganda dengan `(employee_id, skill_category_id, assessment_date, new_level)` yang sudah berstatus `PENDING` atau `VERIFIED`.
   - Menambahkan `PeriodLockGuard::assertDateNotLocked()` pada `recordSkillAssessment()`, `verifySkillAssessment()`, dan `recordEfficiency()`.
2. **Immutability Evidence (`SkillAssessment`):**
   - Memblokir modifikasi/penghapusan `evidence_path` dan `evidence_original_name` apabila bukti sebelumnya sudah tercatat (`LogicException`).
3. **Integrasi Runtime KPI (`IeScoringService`):**
   - Membaca seluruh bobot indikator dan parameter (`cap_max`, `target_count`, `base_score=75`, `upgrade_step=12.5`, `downgrade_step=25`, `ceiling_threshold=95`) dari KPI Profile aktif efektif per `period_end` dan menyimpan `executed_formulas`.
4. **Pertahanan Aturan Anti-Double-Count & Sinkronisasi Efisiensi:**
   - Mempertahankan skala resmi `L0=0, L1=25, L2=50, L3=75, L4=100` tanpa mengubah skala.
   - Asesmen `PENDING` dan `REJECTED` dikecualikan sepenuhnya dari seluruh indikator.
   - Perhitungan `period_level_delta` menggunakan **net delta per skill** (`level_at_end - level_before_start`), sehingga:
     - Osilasi manipulatif `L2 -> L1 -> L2` dalam satu periode menghasilkan delta bersih `0` (bukan `+1`).
     - Multi-step upgrade `L1 -> L2 -> L3` menghasilkan delta bersih `+2` (bukan akumulasi palsu).
   - `IeService::syncEfficiencyFromProduction()` menyinkronkan `earned_minutes` dan `available_minutes` (termasuk lembur & pengurangan non-operator downtime per section) secara identik dengan modul Production.

---

## 4. File yang Berubah

- `app/Modules/Ie/Services/IeService.php`
- `app/Modules/Ie/Services/IeScoringService.php`
- `app/Modules/Ie/Models/SkillAssessment.php`

---

## 5. Formula Resmi yang Digunakan (BCMath)

| Kode | Indikator | Bobot | Formula |
|---|---|---:|---|
| `IE-SKL` | Skill Matrix | 25% | `avg(verified_skill_scores)` pada akhir periode (`L0=0, L1=25, L2=50, L3=75, L4=100`) |
| `IE-EFF` | Efficiency (SMV) | 25% | `min(cap_max, (Σ earned_minutes / Σ available_minutes) × 100)` |
| `IE-MSK` | Multi Skill (≥ L3) | 15% | `min(100, (count_skills_L3_or_L4 / target_count) × 100)` (default `target_count = 3`) |
| `IE-MCH` | Machine Competency | 15% | `avg(verified_machine_skill_scores)` (fallback ke technical/overall bila belum ada kategori mesin) |
| `IE-OPR` | Operation Competency | 10% | `avg(verified_operation_skill_scores)` (fallback ke overall bila belum ada kategori operasi) |
| `IE-IMP` | Skill Improvement | 10% | `net_delta > 0`: `min(100, 75 + 12.5 × net_delta)`; `net_delta < 0`: `max(0, 75 + 25 × net_delta)`; `net_delta == 0`: `100` jika `IE-SKL >= 95` (ceiling protection), selain itu `75` |

---

## 6. Hasil Pengujian

- `Tests\Unit\IeScoringTest`: **3/3 PASS** (pending dikecualikan, skala L0–L4 terjaga, duplikasi diblokir, osilasi `L2->L1->L2` = delta `0`, multi-step `L2->L3->L4` = delta `+2`, sinkronisasi efisiensi `450/500 = 90.00%` cocok dengan Production).
- `Tests\Feature\IeAssessmentTest`: **5/5 PASS**.
- `Tests\Feature\ManualVsSystemScoringTest`: Manual `88.36` vs Sistem `88.36` (**Diff `0.00`**).

---

## 7. Risiko Tersisa & Keputusan Bisnis

- **Baseline Pertama Kali pada Periode Berjalan:** Jika karyawan baru pertama kali dinilai suatu skill pada periode berjalan (misal langsung L4 dengan `previous_level = L0`), net delta tercatat `+4` sehingga `IE-IMP` langsung `100.00`. Apakah asesmen *initial baseline* (pertama kali) seharusnya dihitung sebagai `delta = 0` (netral `75.00`) agar tidak memberi bonus ganda bersama `IE-SKL`? Dicatat sebagai **BRQ-07** di `11-BUSINESS-RULE-QUESTIONS.md` (tidak diubah sepihak).
- **Fallback `IE-MCH` & `IE-OPR`:** Jika karyawan hanya memiliki 1 jenis skill (mis. hanya Machine), `IE-OPR` saat ini fallback ke `IE-SKL` (sehingga satu skill memengaruhi `IE-SKL`, `IE-MCH`, `IE-OPR`). Dicatat pada **BRQ-08**.
