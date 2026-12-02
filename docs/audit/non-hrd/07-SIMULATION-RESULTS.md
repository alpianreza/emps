# 07 — Hasil Simulasi 15 Karyawan & Skenario Kompleks

**Database Pengujian:** `epms_test` (terisolasi via `RefreshDatabase`; database production `epms` **tidak disentuh**)  
**Suite Uji:** `tests/Feature/NonHrdAssessmentIntegrationTest.php`  
**Periode Simulasi:** `2026-11-01` s/d `2026-11-30` (`KPI-SEWING`: HRD 20%, Production 25%, QC 20%, IE 15%, HSE 10%, 5S 10%)

---

## 1. Matriks Simulasi 15 Karyawan (`EMP001`–`EMP015`)

| Karyawan | Skenario Uji | Production | QC | IE | HSE | 5S | Status Kelengkapan | Masuk Ranking? | Hasil Verifikasi |
|---|---|---:|---:|---:|---:|---:|---|---|---|
| `EMP001` | Semua indikator sempurna | `100.00` | `100.00` | `100.00` | `100.00` | `100.00` | `COMPLETE` | Ya | **PASS** — seluruh 5 modul non-HRD tepat `100.00` |
| `EMP002` | Semua indikator buruk | `0.00` | `0.00` | `0.00` | `0.00` | `0.00` | `COMPLETE` | Ya | **PASS** — clamping batas bawah tepat `0.00` (termasuk output 0 + rework 10 -> `0.00`) |
| `EMP003` | Production tinggi, QC rendah | `100.00` | `< 35.00` | `100.00` | `100.00` | `100.00` | `COMPLETE` | Ya | **PASS** — bobot Production 25% & QC 20% tercermin proporsional |
| `EMP004` | Production rendah, QC tinggi | `< 40.00` | `100.00` | `100.00` | `100.00` | `100.00` | `COMPLETE` | Ya | **PASS** — Production rendah tidak mencemari QC (`100.00`) |
| `EMP005` | HSE pelanggaran minor (verified) | `100.00` | `100.00` | `100.00` | `98.00` | `100.00` | `COMPLETE` | Ya | **PASS** — `HSE-VIO = 90.00` (-10 minor) -> `HSE = 98.00` |
| `EMP006` | HSE pelanggaran critical (verified) | `100.00` | `100.00` | `100.00` | `90.00` | `100.00` | `COMPLETE` | Ya | **PASS** — `HSE-VIO = 50.00` (-50 critical) -> `HSE = 90.00` |
| `EMP007` | 5S sempurna (20/20 checklist) | `100.00` | `100.00` | `100.00` | `100.00` | `100.00` | `COMPLETE` | Ya | **PASS** — 5 pilar × 4 item = `100.00` |
| `EMP008` | 5S checklist tidak lengkap | `100.00` | `100.00` | `100.00` | `100.00` | `NULL` | `PENDING_ASSESSMENT` | **Tidak** | **PASS** — audit korup/parsial dikecualikan, Final `NULL` |
| `EMP009` | IE skill L0 (verified) | `100.00` | `100.00` | `< 40.00` | `100.00` | `100.00` | `COMPLETE` | Ya | **PASS** — `IE-SKL = 0.00`, `IE-MSK = 0.00`, skala L0–L4 konsisten |
| `EMP010` | IE skill L4 (3 skill + 100% eff) | `100.00` | `100.00` | `100.00` | `100.00` | `100.00` | `COMPLETE` | Ya | **PASS** — `IE = 100.00` |
| `EMP011` | Skill assessment pending | `100.00` | `100.00` | `NULL` | `100.00` | `100.00` | `PENDING_ASSESSMENT` | **Tidak** | **PASS** — pending skill dikecualikan -> IE `PENDING`, Final `NULL` |
| `EMP012` | Data QC tanpa root cause | `100.00` | `NULL` | `100.00` | `100.00` | `100.00` | `PENDING_ASSESSMENT` | **Tidak** | **PASS** — `QcService` menolak write (`ValidationException`) -> QC `PENDING` |
| `EMP013` | Data Production tanpa `working_hours` | `NULL` | `100.00` | `100.00` | `100.00` | `100.00` | `PENDING_ASSESSMENT` | **Tidak** | **PASS** — coverage guard menolak asumsi 480m -> Production `PENDING` |
| `EMP014` | Hanya area-only audit (HSE & 5S 0%) | `100.00` | `100.00` | `100.00` | `NULL` | `NULL` | `PENDING_ASSESSMENT` | **Tidak** | **PASS** — audit area-only gagal tidak pernah menghukum individu |
| `EMP015` | Data seluruh modul kosong | `NULL` | `NULL` | `NULL` | `NULL` | `NULL` | `PENDING_ASSESSMENT` | **Tidak** | **PASS** — `missing_sources = 6`, Final `NULL` |

### Ringkasan Ranking Simulasi 15 Karyawan
- **Peer Ranked (`COMPLETE`):** `9` karyawan (`EMP001`, `EMP002`, `EMP003`, `EMP004`, `EMP005`, `EMP006`, `EMP007`, `EMP009`, `EMP010`).
- **Pending Excluded (`PENDING_ASSESSMENT`):** `6` karyawan (`EMP008`, `EMP011`, `EMP012`, `EMP013`, `EMP014`, `EMP015`) — **0%** karyawan pending masuk daftar ranking.

---

## 2. Skenario Data Tambahan (`EMP016` & `EMP017`)

| Skenario Tambahan | Input Simulasi | Hasil Terukur | Status |
|---|---|---|---|
| Multiple operations (hari sama) | `300 × 1.0 SMV` + `105 × 2.0 SMV` pada `2026-11-10` | `earned = 510.00 mnt`, jam kerja tidak terduplikasi | **PASS** |
| Overtime | Regular `480m` + Overtime `120m` = `600m` | Dihitung penuh dalam kapasitas harian | **PASS** |
| Section downtime (non-op) | `60m` `POWER_OUTAGE` pada `PROD-SEW` | `EMP016` (`PROD-SEW`) `available = 540m`; `EMP017` (`PROD-CUT`) tetap `480m` (terisolasi) | **PASS** |
| Operator downtime | `30m` `OPERATOR_CAUSED` pada `EMP016` | `active = 510m / 540m` -> `PROD-UTL = 94.44%` | **PASS** |
| Non-operator downtime | `POWER_OUTAGE` 60m | Mengurangi `available_working_minutes` (600 -> 540), tidak mengurangi `PROD-UTL` | **PASS** |
| Multiple defects & rework | 2 Minor (`0.5×`) + 2 Major (`1.0×`) operator + 5 Machine (`RCA-MCH`) | Operator weighted = `3.00`, `QC-DEF = 82.00`, `QC-RWK = 85.00`; 5 defect/rework mesin = `0` penalti | **PASS** |
| Training selesai setelah periode | Jadwal Nov 15, selesai **Dec 5** | Nov 2026 `HSE-TRN = 0.00%`; Dec 2026 `HSE-TRN = 100.00%` | **PASS** |
| Multiple skill assessments | Oct L1 -> Nov 5 L2 -> Nov 20 L3 + sync efisiensi | Net delta = `+2`, efisiensi tersinkron exact `510/540 = 94.44%` | **PASS** |

---

## 3. Verifikasi Completeness P1 (`NonHrdAssessmentCompletenessTest`)

| Kombinasi Konfigurasi | Hasil Sistem | Status |
|---|---|---|
| Optional (`is_required=false`) + bobot `0.00%` (total `100.00%`) | `COMPLETE`, skor dihitung sah tanpa sumber 0% | **PASS** |
| Optional (`is_required=false`) + bobot `10.00%` (tidak lengkap) | `PENDING_ASSESSMENT`, menolak renormalisasi diam-diam | **PASS** |
| Required (`is_required=true`) + bobot `0.00%` (tidak lengkap) | `PENDING_ASSESSMENT` | **PASS** |
| Total bobot sumber `90.00% != 100.00%` | `PENDING_ASSESSMENT` (`source = weight_configuration`) | **PASS** |
| KPI Profile tidak ditemukan (`null`) | `PENDING_ASSESSMENT` (`source = kpi_profile`) | **PASS** |
