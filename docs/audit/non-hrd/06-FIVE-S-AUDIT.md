# 06 — Audit Modul 5S / Workplace Organization (P2)

**Bobot dalam Final Score:** `10.00%`  
**File Utama:** `FiveSService.php`, `FiveSScoringService.php`, `FiveSAudit.php`, `FiveSPillar.php`, `AuditFinding.php`, `FiveSAssessmentCenter.php`.

---

## 1. Masalah yang Ditemukan

1. **Checklist 5S Kosong/Parsial Otomatis Dianggap Lulus (`true`):**  
   `FiveSService::recordAudit()` sebelumnya mengisi item yang tidak dikirim dengan default `true`. Akibatnya, panggilan dengan `$checklist = []` atau hanya 1 pilar otomatis menghasilkan nilai `100.00` pada pilar yang tidak dinilai.
2. **Tidak Membedakan `false` vs Belum Dinilai (`null`/Hilang):**  
   Casting `(bool)` pada kunci yang tidak ada atau bernilai `null` membuat data tidak lengkap tidak terbedakan dari jawaban `false` atau `true`.
3. **Baris Audit Tidak Lengkap di Database Masuk ke Scoring:**  
   `FiveSScoringService` sebelumnya langsung merata-rata kolom skor pilar tanpa memverifikasi bahwa `checklist_json` audit berisi lengkap 5 pilar × 4 item (20 boolean).
4. **Konfigurasi Bobot Hardcoded & Celah Anti-Manipulasi:**  
   Bobot `20%` per pilar sebelumnya hardcoded; belum ada guard duplikasi audit individu pada `(employee_id, audit_date)`, `PeriodLockGuard`, maupun proteksi immutability `evidence_path` dan skor pilar pada `FiveSAudit::updating`.
5. **Aturan Penalti Temuan `OPEN` / `IN_PROGRESS` Belum Ditetapkan:**  
   Temuan 5S (`AuditFinding`) dicatat dan dilacak siklus hidupnya (`OPEN` -> `IN_PROGRESS` -> `CLOSED`/`DISMISSED`), namun belum ada business rule resmi mengenai apakah temuan yang tetap `OPEN`/`IN_PROGRESS` melewati tenggat mengurangi skor 5S.

---

## 2. Root Cause

- Nilai fallback `?? true` saat membangun `$normalizedChecklist` di `FiveSService::recordAudit()`.
- Tidak adanya validator terpusat untuk struktur 5 pilar × 4 item pada enum `FiveSPillar`.
- Tidak adanya validasi read-path di `FiveSScoringService`.

---

## 3. Perbaikan yang Diimplementasikan

1. **Validator 20-Item Ketat pada `FiveSPillar`:**
   - Menambahkan `FiveSPillar::validateChecklistCompleteness(mixed $checklist)` yang memverifikasi seluruh 5 pilar (`seiri`, `seiton`, `seiso`, `seiketsu`, `shitsuke`) × 4 item = **20 boolean ketat** (`is_bool()`).
   - Membedakan secara tegas: `false` (valid, skor item 0) vs `null`/hilang/kosong (ditolak dengan `ValidationException`, tidak pernah dianggap lulus).
   - Menolak pilar atau kunci item yang tidak dikenal.
   - Menyediakan helper eksplisit `FiveSPillar::allPassedChecklist(bool $defaultValue = true)`.
2. **Hardening `FiveSService` & `FiveSAudit`:**
   - Memanggil `FiveSPillar::validateChecklistCompleteness()` wajib sebelum penyimpanan.
   - Menambahkan `PeriodLockGuard` pada `recordAudit()` dan `updateFindingStatus()`.
   - Menolak duplikasi audit 5S individu pada `(employee_id, audit_date)`, menolak `employee_id` pada `area_only`, dan menolak spoofing `department_id`/`section_id`.
   - Menambahkan `static::updating` guard pada `FiveSAudit` untuk melindungi `is_locked`, `evidence_path`, `checklist_json`, dan skor 5 pilar.
   - Normalisasi boolean ketat dan derivasi org-hierarchy untuk scope individu di `FiveSAssessmentCenter::saveAudit()`.
3. **Filter Read-Path & Integrasi KPI Runtime (`FiveSScoringService`):**
   - Mengecualikan audit di DB yang memiliki `checklist_json` tidak lengkap (`incomplete_audits_excluded`); jika tidak ada audit valid, status menjadi `PENDING ASSESSMENT` (`total_score = null`).
   - Mempertahankan isolasi mutlak `area_only` (tidak pernah memengaruhi skor individu).
   - Terhubung ke `KpiRuntimeConfigResolver` (bobot 5 pilar dinamis dari KPI Profile aktif + `executed_formulas`).
4. **Temuan `OPEN` / `IN_PROGRESS` (Tanpa Mengarang Penalti):**  
   Sesuai P2, sistem **tidak** mengarang penalti baru; `open_findings_count`, `in_progress_findings_count`, dan `closed_findings_count` dilacak transparan pada `metrics`, dan keputusan penalti dicatat pada `11-BUSINESS-RULE-QUESTIONS.md`.

---

## 4. File yang Berubah

- `app/Modules/FiveS/Enums/FiveSPillar.php`
- `app/Modules/FiveS/Services/FiveSService.php`
- `app/Modules/FiveS/Services/FiveSScoringService.php`
- `app/Modules/FiveS/Models/FiveSAudit.php`
- `app/Livewire/FiveS/FiveSAssessmentCenter.php`

---

## 5. Formula Resmi yang Digunakan (BCMath)

- **Skor Pilar per Audit:** `(jumlah_item_true_pada_pilar / 4) × 100` (4 item per pilar: `0`, `25`, `50`, `75`, atau `100`)

| Kode | Pilar | Bobot Default | Formula |
|---|---|---:|---|
| `5S-SEIRI` | Seiri (Ringkas) | 20% | `avg(seiri_score)` dari seluruh audit individu ber-checklist lengkap |
| `5S-SEITON` | Seiton (Rapi) | 20% | `avg(seiton_score)` dari seluruh audit individu ber-checklist lengkap |
| `5S-SEISO` | Seiso (Resik) | 20% | `avg(seiso_score)` dari seluruh audit individu ber-checklist lengkap |
| `5S-SEIKETSU` | Seiketsu (Rawat) | 20% | `avg(seiketsu_score)` dari seluruh audit individu ber-checklist lengkap |
| `5S-SHITSUKE` | Shitsuke (Rajin) | 20% | `avg(shitsuke_score)` dari seluruh audit individu ber-checklist lengkap |

---

## 6. Hasil Pengujian

- `Tests\Unit\FiveSScoringTest`: **3/3 PASS** (empty/missing pillar/missing item/null ditolak, explicit all-false valid bernilai `0.00`, baris DB korup dikecualikan -> `PENDING ASSESSMENT`, `area_only` terisolasi, open finding dilacak tanpa penalti sepihak).
- `Tests\Unit\KpiRuntimeIntegrationTest`: **PASS** (perubahan bobot `5S-SEIRI` menjadi `50%` mengubah skor secara deterministik dari `80.00` ke `50.00`).
- `Tests\Feature\HseAndFiveSAssessmentTest`: **5/5 PASS**.
- `Tests\Feature\ManualVsSystemScoringTest`: Manual `80.00` vs Sistem `80.00` (**Diff `0.00`**).

---

## 7. Risiko Tersisa & Keputusan Bisnis

- **Penalti Temuan `OPEN` / `IN_PROGRESS` / Overdue:** Saat ini temuan 5S terbuka hanya ditampilkan sebagai metrik pemantauan tanpa pemotongan skor tambahan di luar skor checklist. Diperlukan keputusan manajemen apakah temuan `OPEN` melewati `due_date` harus dikenai penalti poin atau tetap informasional (**BRQ-11**).
- **Wajib Lampiran Foto Bukti 5S:** Saat ini evidence foto opsional saat pencatatan audit 5S. Lihat **BRQ-06**.
