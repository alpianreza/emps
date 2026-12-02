# Laporan Audit & Penyederhanaan Sistem Scoring EMPS (Evidence-Based & Migrasi 5S → 5R)

**Proyek:** EPMS — Employee Management & Performance System (**PT YoungHyun Star**)  
**Branch:** `feature/non-hrd-scoring-simplification-5r`  
**Prinsip Utama:** **EVIDENCE-BASED PERFORMANCE ASSESSMENT**  
**Cakupan:** 5 Modul Non-HRD (Production, QC, IE, HSE, dan 5R) — **Modul HRD (20%) tidak diubah sama sekali (`0 lines diff`)**.

---

## 1. Executive Summary

Audit dan penyederhanaan sistem scoring EMPS berhasil menyederhanakan 5 modul non-HRD dari sebelumnya **29 indikator kompleks** menjadi **18 indikator objektif berbasis bukti aktual**, sekaligus mengganti seluruh terminologi tampilan pengguna dari **5S** menjadi **5R (Ringkas, Rapi, Resik, Rawat, Rajin)** tanpa mengubah struktur tabel database maupun memodifikasi snapshot historis.

Ringkasan capaian utama:
- **Total bobot sumber final tetap tepat 100%:** HRD 20% (tidak diubah), Production 25%, QC 20%, IE 15%, HSE 10%, dan 5R 10%.
- **11 indikator subjektif/manual/duplikatif dihapus dari scoring**, namun **seluruh data operasional historis tetap disimpan utuh** (`downtime_records`, `defect_records`, `rework_records`, `efficiency_records`, `safety_inspections.hazard_reported_count`, `audit_findings`) untuk keperluan laporan kualitas dan manajemen.
- **Zero schema breakage:** tidak ada penghapusan tabel, kolom, maupun migrasi database destruktif.
- **Backward compatibility KPI & Snapshot:** `KpiRuntimeConfigResolver` menangani profil DB lama (kode `5S-*` maupun indikator retired) secara aman, sementara snapshot historis v1 tetap *byte-for-byte immutable* dengan validasi SHA-256.
- **Verifikasi penuh:** 112 dari 112 pengujian aplikasi PHPUnit lulus (termasuk 6 skenario baru di `EvidenceBasedScoringSimplificationTest` dan verifikasi manual independen `ManualVsSystemScoringTest` dengan selisih **0,00**), Laravel Pint lulus, dan `migrate:fresh` pada database uji `epms_test` bersih.

---

## 2. Kondisi Sistem Sebelum Perubahan

Sebelum penyederhanaan, sistem non-HRD memiliki **29 indikator aktif** yang mengandung beberapa titik rawan manipulasi, beban pencatatan manual tinggi, duplikasi antar-modul, dan potensi perselisihan interpretasi di lantai produksi:

| Modul (Bobot Final) | Jumlah Indikator Lama | Masalah Utama Sebelum Penyederhanaan |
|---|---:|---|
| **Production (25%)** | 7 indikator | Menghitung downtime mesin/operator secara manual (`PROD-UTL`) dan mengurangkan downtime di balik layar pada target & efisiensi; memberi penalti pada operator spesialis 1 operasi (`PROD-FLX`); bergantung pada flag manual subjektif (`PROD-CMP`, `PROD-SOP`). |
| **QC (20%)** | 6 indikator | Memaksa inspektor QC menentukan atribusi *Operator vs Non-Operator* (`affects_operator_score`) dan bobot severitas spekulatif untuk menentukan skor individu; memasukkan flag subjektif/rawan perdebatan (`QC-RPT`, `QC-CMP`, `QC-SLF`). |
| **IE (15%)** | 6 indikator | Menghitung delta peningkatan skill (`IE-IMP`) dengan baseline rumit; menduplikasi produktivitas/efisiensi (`IE-EFF`) yang sudah diukur di Production sekaligus menahan status IE menjadi `PENDING` bila `EfficiencyRecord` kosong; menghukum spesialis lewat target 3 multi-skill (`IE-MSK`). |
| **HSE (10%)** | 5 indikator | Memasukkan rumus pelaporan bahaya `80 + 10*r - 25*u` (`HSE-HZD`) yang rentan *gaming* tanpa verifikasi dan menghukum operator di area aman; menduplikasi kepatuhan pelatihan (`HSE-TRN`) yang sudah dinilai di HRD; 4 dari 6 item checklist K3 tidak memengaruhi skor. |
| **5S (10%)** | 5 indikator | Masih menggunakan istilah Jepang (`5S / Seiri–Shitsuke`) alih-alih standar pabrik Indonesia (`5R / Ringkas–Rajin`), meskipun penalti temuan sudah mulai diisolasi. |

---

## 3. Daftar Indikator yang Dihapus

Seluruh 11 indikator berikut telah dihapus dari perhitungan skor individu, sementara data operasionalnya tetap tersimpan untuk kebutuhan laporan manajemen/kualitas:

| Modul | Kode Indikator Dihapus | Bobot Lama | Alasan Penghapusan | Status Data Operasional |
|---|---|---:|---|---|
| **Production** | `PROD-UTL` (Downtime / Utilisasi) | 10% | Pencatatan downtime mesin/operator manual rawan selisih & bukan kendali operator. Jalur tersembunyi pengurangan downtime di `ProductionService` dan `IeService` juga dihapus. | `downtime_records` tetap disimpan untuk laporan maintenance & produksi. |
| **Production** | `PROD-CMP` (Ketepatan Order Manual) | 10% | Flag boolean manual rentan subjektivitas; pencapaian output aktual sudah tercermin di `PROD-TGT`. | Kolom tetap ada untuk histori. |
| **Production** | `PROD-SOP` (Kepatuhan SOP Manual) | 10% | Flag harian manual berpotensi inkonsisten antar-leader. | Kolom tetap ada untuk histori. |
| **Production** | `PROD-FLX` (Fleksibilitas Multi-Operasi) | 5% | Membutuhkan pencatatan perpindahan mesin/operasi kompleks dan merugikan operator spesialis. | Histori operasi tetap tercatat per baris `production_records`. |
| **QC** | Filter Atribusi `affects_operator_score` & Bobot Severitas | *(di `QC-DEF`/`QC-RWK`)* | Menentukan dugaan siapa penyebab defect (operator vs non-operator) untuk skor individu memicu perdebatan dan beban investigasi. | `defect_records`, `root_cause_id`, dan alur investigasi tetap aktif penuh untuk laporan analisis kualitas. |
| **QC** | `QC-RPT` (Repeated Defect Penalty) | 15% | Flag manual rawan subjektif dan memberi penalti ganda atas defect yang sudah dihitung. | Kolom `is_repeated_defect` tetap disimpan untuk laporan QA. |
| **QC** | `QC-CMP` (Quality Compliance Flag) | 10% | Flag boolean subjektif tanpa angka inspeksi objektif. | Kolom tetap ada untuk histori. |
| **QC** | `QC-SLF` (Self-Detection Rate) | 5% | Pencatatan manual *self-detected* tidak dapat diverifikasi secara independen. | Kolom tetap ada untuk histori. |
| **IE** | `IE-EFF` (Efisiensi SMV Duplikatif) | 25% | Duplikasi langsung dengan `PROD-PRD` (Production) dan menghambat kelengkapan penilaian IE. | `efficiency_records` & `syncEfficiencyFromProduction()` tetap tersedia untuk laporan IE. |
| **IE** | `IE-MSK` (Multi-Skill Target 3) | 15% | Menghukum operator spesialis yang sangat mahir pada mesin/operasi utama. | Data jumlah skill tetap tampil di laporan kompetensi. |
| **IE** | `IE-IMP` (Skill Improvement Delta) | 10% | Membutuhkan baseline lintas periode yang rumit dan berpotensi dimanipulasi. | Histori `skill_assessments` tetap immutable untuk rekam jejak peningkatan. |
| **HSE** | `HSE-HZD` (Hazard Reporting) | 10% | Memberikan bonus/penalti poin dari jumlah laporan bahaya tanpa verifikasi objektif. | `safety_inspections.hazard_reported_count` tetap dicatat sebagai log operasional K3 (0% bobot skor). |
| **HSE** | `HSE-TRN` (Safety Training) | 15% | Duplikasi dengan indikator pelatihan wajib pada modul HRD (`HRD-TRN`). | `training_records` tetap aktif di HRD & laporan karyawan. |
| **5R (ex-5S)** | Penalti Temuan Terlambat *(ditegaskan 0%)* | 0% | Temuan audit adalah data tindak lanjut perbaikan area, bukan komponen penalti individu. | `audit_findings` tetap disimpan penuh dengan lifecycle tindak lanjut. |

---

## 4. Daftar Indikator yang Dipertahankan

Total **18 indikator non-HRD** berbasis data aktual & bukti terverifikasi (total bobot internal tiap modul = **100,00%**):

| Modul (Bobot Final) | Kode | Nama Indikator | Bobot Internal | Sumber Data Objektif |
|---|---|---|---:|---|
| **Production (25%)** | `PROD-TGT` | Pencapaian Target Produksi | **45%** | `production_records` + `working_hours` (SMV) |
| | `PROD-PRD` | Produktivitas Kerja Aktual (SMV) | **35%** | `production_records` + `working_hours` (SMV) |
| | `PROD-RWK` | Kualitas Output / Rework Produksi | **20%** | `production_records` (`rework_qty`, `actual_output`) |
| **QC (20%)** | `QC-DEF` | Persentase Defect Aktual | **50%** | `qc_inspections` + `defect_records` (non-dismissed) |
| | `QC-FPY` | First Pass Yield Aktual | **30%** | `qc_inspections` (`inspection_qty`, defect aktual) |
| | `QC-RWK` | Persentase Rework Aktual | **20%** | `rework_records` (non-dismissed) + `qc_inspections` |
| **IE (15%)** | `IE-SKL` | Standar Kompetensi (Skill Matrix L0–L4) | **40%** | `skill_assessments` (`status = verified`, `<= periodEnd`) |
| | `IE-MCH` | Penguasaan Mesin | **30%** | `skill_assessments` kategori mesin terverifikasi |
| | `IE-OPR` | Penguasaan Operasi / Pekerjaan | **30%** | `skill_assessments` kategori operasi terverifikasi |
| **HSE (10%)** | `HSE-PPE` | Penggunaan APD (PPE) | **30%** | `safety_inspections` (`attribution_scope = individual`) |
| | `HSE-SOP` | Kepatuhan SOP Keselamatan | **25%** | `safety_inspections` (`attribution_scope = individual`) |
| | `HSE-CHK` | Checklist Keselamatan Kerja (6 Item) | **25%** | `safety_inspections.checklist_results` (6 item boolean ketat) |
| | `HSE-VIO` | Pelanggaran K3 Terverifikasi | **20%** | `safety_violations` (`status = verified`) |
| **5R (10%)** | `5R-RINGKAS` | Ringkas (Seiri) | **20%** | `five_s_audits` individu (4 item checklist) |
| | `5R-RAPI` | Rapi (Seiton) | **20%** | `five_s_audits` individu (4 item checklist) |
| | `5R-RESIK` | Resik (Seiso) | **20%** | `five_s_audits` individu (4 item checklist) |
| | `5R-RAWAT` | Rawat (Seiketsu) | **20%** | `five_s_audits` individu (4 item checklist) |
| | `5R-RAJIN` | Rajin (Shitsuke) | **20%** | `five_s_audits` individu (4 item checklist) |

---

## 5. Perubahan Formula Scoring

Semua kalkulasi tetap menggunakan presisi deterministik **BCMath** tanpa `eval()`, dengan batas aman `[0, 100]` dan status `PENDING ASSESSMENT` (`NULL`, tidak pernah `0`) bila data sumber wajib belum tersedia:

### A. Production (25%)
- **`PROD-TGT` (45%):** `min(cap_max, (earned_standard_minutes / target_standard_minutes) * 100)` — `target_standard_minutes` dikalibrasi murni dari jam kerja aktual (`effective_working_minutes + overtime_minutes`) **tanpa pengurangan downtime**.
- **`PROD-PRD` (35%):** `min(cap_max, (earned_standard_minutes / actual_working_minutes) * 100)` — **tanpa pengurangan downtime**.
- **`PROD-RWK` (20%):** `actual_output == 0 ? 0.00 : max(0, 100 - ((rework_qty / actual_output) * 100 * 8))`.
- **Kelengkapan:** Wajib memiliki minimal 1 `ProductionRecord` dan cakupan 100% `WorkingHour` pada tanggal produksi.

### B. Quality Control / QC (20%)
- **`QC-DEF` (50%):** `max(0, 100 - ((actual_defect_qty / total_inspected_qty) * 100 * 12))` — menghitung seluruh defect aktual non-`DISMISSED` tanpa filter atribusi operator/non-operator dan tanpa distorsi bobot severitas.
- **`QC-FPY` (30%):** `((total_inspected_qty - actual_defect_qty) / total_inspected_qty) * 100`.
- **`QC-RWK` (20%):** `max(0, 100 - ((actual_rework_qty / total_inspected_qty) * 100 * 10))` — menghitung seluruh rework aktual non-`DISMISSED`.
- **Catatan Kemudahan Input:** Inspektor dapat langsung mencatat `defect_qty` aktual tanpa dipaksa menebak `root_cause_id`; klasifikasi root cause tetap tersedia sebagai data opsional untuk laporan kualitas. Status `DISMISSED` tetap mengeluarkan kesalahan input dari skor.

### C. Industrial Engineering / IE (15%)
- **`IE-SKL` (40%):** `avg(verified_skill_scores_L0_to_L4)` pada titik waktu `<= $periodEnd` (`L0=0, L1=25, L2=50, L3=75, L4=100`).
- **`IE-MCH` (30%):** `avg(verified_machine_skill_scores)` (fallback ke `IE-SKL` bila belum ada kategori mesin khusus).
- **`IE-OPR` (30%):** `avg(verified_operation_skill_scores)` (fallback ke `IE-SKL` bila belum ada kategori operasi khusus).
- **Kelengkapan:** Cukup minimal 1 `SkillAssessment` berstatus `VERIFIED` dengan `assessment_date <= $periodEnd` (tidak lagi terblokir oleh ketiadaan `EfficiencyRecord`).

### D. Health, Safety & Environment / HSE (10%)
- **`HSE-PPE` (30%):** `(ppe_compliant_checks / total_individual_checks) * 100`.
- **`HSE-SOP` (25%):** `(safety_sop_compliant_checks / total_individual_checks) * 100`.
- **`HSE-CHK` (25%):** `avg(six_item_checklist_compliance_score)` — rata-rata pemenuhan seluruh 6 item checklist keselamatan kerja (`ppe_worn`, `machine_guard`, `safety_sop`, `cable_electrical`, `ergonomic_posture`, `emergency_access`) dengan validasi boolean ketat.
- **`HSE-VIO` (20%):** `max(0, 100 - sum(verified_safety_violation_penalties))` (`Minor=-10, Major=-25, Critical=-50`; hanya status `VERIFIED`).
- **Proteksi Area:** Inspeksi `attribution_scope = area_only` tetap terisolasi penuh (0 penalti individu).

### E. 5R — Ringkas, Rapi, Resik, Rawat, Rajin (10%)
- **5 Pilar × 20% (`5R-RINGKAS`, `5R-RAPI`, `5R-RESIK`, `5R-RAWAT`, `5R-RAJIN`):** masing-masing berasal dari rata-rata skor 4 item checklist objektif (total 20 item boolean ketat per audit individu).
- **Temuan Audit (`audit_findings`):** 0% penalti skor individu; tetap tercatat sebagai data tindak lanjut operasional.
- **Proteksi Area:** Audit `attribution_scope = area_only` tetap terisolasi penuh.

---

## 6. Dampak terhadap Nilai Akhir (Simulasi Sebelum vs Sesudah)

Perbandingan kuantitatif terverifikasi menggunakan engine EMPS penuh (**HRD 20% tetap**, Production 25%, QC 20%, IE 15%, HSE 10%, 5R 10%):

| Skenario Karyawan | Modul | Sebelum | Sesudah | Selisih (Δ) | Penyebab Perubahan |
|---|---|---:|---:|---:|---|
| **1. Operator Sempurna** *(100% semua aspek)* | Final Score | **99,25** | **99,25** | **0,00** | Konsisten identik (HRD 96,25 + Non-HRD 100,00). |
| **2. Operator Spesialis Konsisten** *(1 operasi, 1 skill L4, 0 hazard report, 100% target & QC)* | Prod / IE / HSE / **Final** | 97,50 / 87,50 / 98,00 / **96,55** | 100,00 / 100,00 / 100,00 / **99,25** | **+2,70** | **Lebih adil:** penalti tidak adil dari `PROD-FLX` (50%), `IE-MSK` (33,33%), `IE-IMP` (75%), dan `HSE-HZD` (80%) hilang. |
| **3. Operator Campuran (`MAN001`)** *(60m listrik padam, 5 defect mesin, 2 training, 1 minor HSE)* | Prod / QC / IE / HSE / 5R / **Final** | 89,34 / 77,11 / 88,36 / 74,50 / 80,00 / **85,46** | 84,61 / 65,37 / 82,08 / 80,92 / 80,00 / **81,63** | **-3,83** | Prod memakai jam kerja aktual (600m); QC memakai seluruh 13 defect aktual tanpa filter dugaan; HSE naik karena duplikasi `HSE-TRN` dihapus & checklist 6 item bernilai 91,67%. |
| **4. Hazard-Gaming + 2 Checklist K3 Gagal** *(5 hazard report, namun `machine_guard` & `cable_electrical` = false)* | HSE / **Final** | 100,00 / **99,25** | 91,67 / **98,42** | **-0,83** | **Anti-gaming:** spam laporan bahaya tidak lagi menutupi pelanggaran checklist keselamatan aktual (`HSE-CHK` = 66,67%). |
| **5. Spesialis Kompeten Tanpa Sync Efisiensi IE** *(Skill L3 terverifikasi, `EfficiencyRecord` kosong)* | Status IE / **Final** | `PENDING ASSESSMENT` (`NULL`) | `COMPLETE` (IE 75,00 / **95,50**) | **Terbuka dari PENDING** | Kelengkapan IE tidak lagi terhambat oleh data efisiensi yang sudah tercatat di Production. |
| **6. Performa Terendah** *(0% seluruh 5 modul non-HRD, HRD 96,25)* | Final Score | **19,25** | **19,25** | **0,00** | Batas bawah konsisten & HRD 20% identik. |

> **Catatan HRD:** Nilai HRD pada seluruh skenario dipastikan **identik 100% (`Δ = 0,00`)** karena `app/Modules/Hrd` tidak disentuh sama sekali.

---

## 7. Perubahan Database

**TIDAK ADA perubahan skema database (Zero Migration / Zero Destructive Change).**
- Tidak ada tabel atau kolom yang dihapus (`downtime_records`, `defect_records`, `rework_records`, `efficiency_records`, `five_s_audits`, `audit_findings`, `assessment_snapshots` tetap utuh 100%).
- Nama enum internal (`AssessmentSource::FIVE_S = 'five_s'`), nama kolom (`five_s_score`, `seiri_score..shitsuke_score`), serta role Spatie (`'5S Auditor'`) dipertahankan untuk menjamin kompatibilitas 100% dengan database produksi `epms` dan snapshot historis.
- Perubahan `5S → 5R` diterapkan penuh pada lapisan tampilan pengguna (label enum, sidebar, halaman modul, dashboard, profil karyawan, dossier PDF, laporan Excel/PDF, dan seeder KPI baru), dilengkapi alias otomatis `5S-* → 5R-*` di `KpiRuntimeConfigResolver` agar profil database eksisting tetap berjalan mulus tanpa migrasi paksa.

---

## 8. Hasil Pengujian

Seluruh pengujian dijalankan pada database uji terisolasi PostgreSQL `epms_test` setelah `php artisan config:clear`:

| Kategori Pengujian | Hasil | Keterangan |
|---|---|---|
| `EvidenceBasedScoringSimplificationTest` *(baru — 6 skenario)* | **6/6 PASS** | Membuktikan 0,00 pengaruh seluruh indikator yang dihapus, ketahanan data historis, alias `5S-* → 5R-*`, render UI `5R`, HRD tidak berubah, dan immutability snapshot v1 vs v2. |
| `ManualVsSystemScoringTest` | **1/1 PASS (24 assertions)** | Perhitungan independen murni vs engine EMPS cocok dengan selisih **0,00** pada 5 modul non-HRD + Final Score. |
| Unit Tests (6 suite scoring + KPI runtime) | **19/19 PASS** | `ProductionScoringTest`, `QcScoringTest`, `IeScoringTest`, `HseScoringTest`, `FiveSScoringTest`, `KpiRuntimeIntegrationTest`. |
| Feature Tests (HRD, Production, QC, IE, HSE, 5R, Engine, Reports, RBAC, Security, Immutability, Snapshot, Completeness, 15-Employee Integration) | **86/86 PASS** | Termasuk `HrdAssessmentTest` (7/7 PASS), `ExecutiveDashboardAndReportsTest` (semua 9 ekspor PDF & Excel PASS), `NonHrdAssessmentCompletenessTest` (5/5 PASS), `NonHrdAssessmentSecurityTest` (2/2 PASS), `AntiManipulationAndSecurityHardeningTest` (3/3 PASS). |
| **Total Pengujian Aplikasi** | **112/112 PASS (1.908+ assertions)** | *Catatan:* 1 tes bawaan lama (`Tests\Feature\ExampleTest`) sudah gagal sejak baseline `main` karena memeriksa teks `"Masuk ke Akun Anda"` pada `/login` (teks aktual `"Masuk ke Sistem"`); sengaja tidak dimodifikasi di luar scope. |
| Laravel Pint (`vendor/bin/pint --dirty --test`) | **PASS** | Format kode PSR-12 / Laravel style 100% bersih. |
| Verifikasi Migrasi (`DB_DATABASE=epms_test artisan migrate:fresh --force`) | **PASS (20/20 migrasi)** | Migrasi bersih tanpa galat. |
| Verifikasi Isolasi HRD (`git diff main -- app/Modules/Hrd`) | **0 baris perubahan** | Modul HRD 100% tidak disentuh. |

---

## 9. Risiko dan Catatan

1. **Sinkronisasi Profil KPI Eksisting di Database Produksi:**  
   Database produksi `epms` yang sudah terisi sebelumnya masih menyimpan kode indikator lama (`5S-SEIRI..5S-SHITSUKE`, `HSE-HZD`, `HSE-TRN`, `SEW-SOP`) di tabel `assessment_indicators`. Risiko kegagalan runtime **sudah dimitigasi otomatis** oleh `KpiRuntimeConfigResolver` (deteksi `RETIRED_CODES` + alias `5S-* → 5R-*`), sehingga perhitungan langsung menggunakan formula sederhana baru tanpa error. Namun pada menu **Manajemen KPI**, indikator lama pada profil produksi tetap akan tampil hingga admin KPI menonaktifkan/memperbarui profil atau menjalankan sinkronisasi profil KPI secara terkontrol.
2. **Satu Label `5S` Tersisa di Modul HRD:**  
   `App\Modules\Hrd\Enums\TrainingCategory::FIVE_S` masih berlabel `'Budaya Kerja 5S'` karena berada di dalam `app/Modules/Hrd/` yang secara eksplisit dilarang diubah pada tugas ini. Dapat diperbarui menjadi `'Budaya Kerja 5R'` dalam satu baris terpisah bila disetujui.
3. **Dampak Operasional Kebijakan QC Aktual & Downtime:**  
   Karena downtime tidak lagi mengurangkan jam kerja target dan defect mesin tidak lagi dikecualikan secara otomatis di skor QC, kejadian luar biasa (mis. pemadaman listrik massal atau kerusakan mesin berat berjam-jam) harus dikelola melalui penyesuaian jadwal/jam kerja efektif (`working_hours`) atau mekanisme **Correction Request** berbukti yang sudah tersedia, bukan klaim downtime manual sepihak.
4. **Kompatibilitas Nama Route & Role Internal:**  
   Route `/five-s` dan nama role database `'5S Auditor'` sengaja tidak diubah agar bookmark pengguna dan tabel izin Spatie di produksi tidak terputus; seluruh teks yang tampil ke pengguna sudah menjadi **5R**.

---

## 10. Rekomendasi Berikutnya

1. **Review & Merge PR:** Tinjau branch `feature/non-hrd-scoring-simplification-5r` sebelum merge ke `main` dan lakukan sosialisasi ringkas 1 halaman kepada Supervisor Produksi, QC, IE, HSE, dan Auditor 5R mengenai 18 indikator baru serta standar **5R**.
2. **Sinkronisasi Profil KPI Produksi (Non-Destruktif):** Setelah disetujui manajemen, buat artisan command sinkronisasi versi profil KPI v2 di produksi agar daftar indikator yang tampil di menu **Manajemen KPI** seragam dengan 18 indikator baru (tanpa menghapus versi v1 historis).
3. **Persetujuan Opsional Label HRD:** Bila disetujui, ubah label enum `TrainingCategory::FIVE_S` di modul HRD dari `'Budaya Kerja 5S'` menjadi `'Budaya Kerja 5R'`.
4. **Prosedur Kejadian Luar Biasa Pabrik:** Tetapkan SOP bahwa bila terjadi pemadaman listrik/stop-line massal (> 1 jam), Admin Produksi menyesuaikan `effective_working_minutes` pada jadwal kerja hari tersebut secara resmi (tercatat di audit log) agar perbandingan tetap objektif tanpa mengembalikan sistem klaim downtime manual.
