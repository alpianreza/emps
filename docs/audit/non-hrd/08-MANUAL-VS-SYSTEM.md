# 08 — Perbandingan Manual Calculation vs System Calculation

**Suite Uji Independen:** `tests/Feature/ManualVsSystemScoringTest.php`  
**Prinsip Validasi:** Seluruh nilai `Manual Score` dihitung dari angka input mentah menggunakan formula matematis murni di luar scoring service EMPS (zero pemanggilan scoring service untuk nilai ekspektasi).  
**Toleransi Maksimal:** `<= 0.01`

---

## 1. Input Simulasi Uji (`MAN001` — Periode `2026-11-01` s/d `2026-11-30`)

### A. Production (Bobot Final: `25%`)
- **Working Hours (`2026-11-10`):** Regular `480m` + Overtime `120m` = `600m`
- **Downtime:** Non-operator section `POWER_OUTAGE = 60m` (mengurangi kapasitas) -> **`available_working_minutes = 540m`**; Operator downtime `OPERATOR_CAUSED = 30m` -> **`active_production_minutes = 510m`**
- **Output Harian Multi-Operasi (hari sama):**
  - `OP-MAN-1` (`SMV 1.0`): `280 pcs`, `rework = 2`, `on_time = true`, `sop = true` -> `earned = 280.00 mnt`
  - `OP-MAN-2` (`SMV 2.0`): `110 pcs`, `rework = 3`, `on_time = false`, `sop = true` -> `earned = 220.00 mnt`
- **Total:** `earned = 500.00 mnt`, `available = 540m`, `actual_output = 390 pcs`, `rework = 5 pcs`, `on_time = 1/2`, `sop = 2/2`, `distinct_ops = 2`

**Perhitungan Manual Production:**
- `PROD-TGT` (30%): `min(100, 500 / 540 × 100) = 92.59` -> kontribusi `27.7770`
- `PROD-PRD` (25%): `min(100, 500 / 540 × 100) = 92.59` -> kontribusi `23.1475`
- `PROD-UTL` (10%): `min(100, 510 / 540 × 100) = 94.44` -> kontribusi `9.4440`
- `PROD-CMP` (10%): `(1 / 2) × 100 = 50.00` -> kontribusi `5.0000`
- `PROD-RWK` (10%): `max(0, 100 - ((5 / 390) × 100 × 8)) = 89.74` -> kontribusi `8.9740`
- `PROD-SOP` (10%): `(2 / 2) × 100 = 100.00` -> kontribusi `10.0000`
- `PROD-FLX` (5%): `min(100, (2 / 2) × 100) = 100.00` -> kontribusi `5.0000`
- **Total Manual Production:** `27.7770 + 23.1475 + 9.4440 + 5.0000 + 8.9740 + 10.0000 + 5.0000 = 89.3425` -> **`89.34`**

### B. Quality Control / QC (Bobot Final: `20%`)
- **Inspeksi:** `inspection_qty = 300`, `compliant = 1/1`, `self_detected_qty = 3`
- **Defect Operator (`RCA-OP`):**
  - 2 Minor (`DEF-THR`, `0.5×`) -> bobot `1.0`, `rework = 2`
  - 4 Major (`DEF-BRK`, `1.0×`) -> bobot `4.0`, `rework = 2`
  - 2 Critical (`DEF-LBL`, `2.0×`, `repeated = true`) -> bobot `4.0`, `rework = 2`
  - **Total Operator:** `defect = 8`, `weighted_defect = 9.0`, `rework = 6`, `repeated_events = 1`
- **Defect Mesin (`RCA-MCH`):** 5 pcs + 5 rework + repeated -> **0 penalti** (diabaikan dari beban operator)

**Perhitungan Manual QC:**
- `QC-DEF` (35%): `max(0, 100 - ((9 / 300) × 100 × 12)) = 64.00` -> kontribusi `22.4000`
- `QC-RWK` (20%): `max(0, 100 - ((6 / 300) × 100 × 10)) = 80.00` -> kontribusi `16.0000`
- `QC-RPT` (15%): `max(0, 100 - (1 × 15)) = 85.00` -> kontribusi `12.7500`
- `QC-FPY` (15%): `((300 - 8) / 300) × 100 = 97.33` -> kontribusi `14.5995`
- `QC-CMP` (10%): `(1 / 1) × 100 = 100.00` -> kontribusi `10.0000`
- `QC-SLF` (5%): `(3 / (3 + 8)) × 100 = 27.27` -> kontribusi `1.3635`
- **Total Manual QC:** `22.4000 + 16.0000 + 12.7500 + 14.5995 + 10.0000 + 1.3635 = 77.1130` -> **`77.11`**

### C. Industrial Engineering / IE (Bobot Final: `15%`)
- **Skill Terverifikasi per Akhir Periode:**
  - `SKL-MCH-SNLS` (Machine): Oct L2 -> Nov L3 (`75.00`), net delta `+1`
  - `SKL-MCH-OVL` (Machine): Oct L4 (`100.00`)
  - `SKL-OPR-COL` (Operation): Oct L3 (`75.00`)
- **Efisiensi Tersinkron dari Production:** `earned = 500.00`, `available = 540.00` -> `92.59%`

**Perhitungan Manual IE:**
- `IE-SKL` (25%): `(75 + 100 + 75) / 3 = 83.33` -> kontribusi `20.8325`
- `IE-EFF` (25%): `min(100, 500 / 540 × 100) = 92.59` -> kontribusi `23.1475`
- `IE-MSK` (15%): `min(100, (3 / 3) × 100) = 100.00` -> kontribusi `15.0000`
- `IE-MCH` (15%): `(75 + 100) / 2 = 87.50` -> kontribusi `13.1250`
- `IE-OPR` (10%): `75.00` -> kontribusi `7.5000`
- `IE-IMP` (10%): `min(100, 75 + (1 × 12.5)) = 87.50` -> kontribusi `8.7500`
- **Total Manual IE:** `20.8325 + 23.1475 + 15.0000 + 13.1250 + 7.5000 + 8.7500 = 88.3550` -> **`88.36`**

### D. Health, Safety & Environment / HSE (Bobot Final: `10%`)
- **Inspeksi Individu:** 2 inspeksi lengkap 6 item: (1) `PPE=true, SOP=true, hazard=1`; (2) `PPE=false, SOP=true, hazard=0`
- **Pelanggaran:** 1 Verified Minor (`-10`), 1 Unverified Critical (`0` penalti)
- **Training Wajib HSE:** 2 jadwal di Nov (`TRN-M1` selesai Nov 15, `TRN-M2` selesai **Dec 5** -> hanya `1/2` selesai pada akhir Nov)

**Perhitungan Manual HSE:**
- `HSE-PPE` (30%): `(1 / 2) × 100 = 50.00` -> kontribusi `15.0000`
- `HSE-SOP` (25%): `(2 / 2) × 100 = 100.00` -> kontribusi `25.0000`
- `HSE-VIO` (20%): `100 - 10 = 90.00` -> kontribusi `18.0000`
- `HSE-TRN` (15%): `(1 / 2) × 100 = 50.00` -> kontribusi `7.5000`
- `HSE-HZD` (10%): `clamp(80 + (10 × 1) - (25 × 0), 0, 100) = 90.00` -> kontribusi `9.0000`
- **Total Manual HSE:** `15.00 + 25.00 + 18.00 + 7.50 + 9.00` = **`74.50`**

### E. 5S / Workplace Organization (Bobot Final: `10%`)
- **Audit Individu (20 item):** Seiri `4/4` (`100.00`), Seiton `3/4` (`75.00`), Seiso `2/4` (`50.00`), Seiketsu `4/4` (`100.00`), Shitsuke `3/4` (`75.00`)
- **Total Manual 5S:** `(100 + 75 + 50 + 100 + 75) × 0.20` = **`80.00`**

### F. Final Score (6 Sumber, HRD Tidak Diubah = `96.25` pada bobot 20%)
- `96.25 × 0.20 + 89.34 × 0.25 + 77.11 × 0.20 + 88.36 × 0.15 + 74.50 × 0.10 + 80.00 × 0.10`
- `= 19.2500 + 22.3350 + 15.4220 + 13.2540 + 7.4500 + 8.0000 = 85.7110` -> **`85.71`**

---

## 2. Tabel Perbandingan Resmi (Manual vs EMPS System)

| Module | Bobot Final | Manual Score | System Score | Difference | Status |
|---|---:|---:|---:|---:|---|
| **Production** | 25% | `89.34` | `89.34` | `0.00` | **PASS** (`<= 0.01`) |
| **QC** | 20% | `77.11` | `77.11` | `0.00` | **PASS** (`<= 0.01`) |
| **IE** | 15% | `88.36` | `88.36` | `0.00` | **PASS** (`<= 0.01`) |
| **HSE** | 10% | `74.50` | `74.50` | `0.00` | **PASS** (`<= 0.01`) |
| **5S** | 10% | `80.00` | `80.00` | `0.00` | **PASS** (`<= 0.01`) |
| **Final Score** *(incl. HRD 20% = 96.25)* | **100%** | **`85.71`** | **`85.71`** | **`0.00`** | **PASS** (`<= 0.01`) |

### Validasi Skenario Tambahan pada `ScoringAccuracyAndFairnessAuditTest`
Selain `MAN001`, suite regresi `ScoringAccuracyAndFairnessAuditTest` juga membandingkan kalkulasi independen terhadap EMPS pada skenario ekstrem (`S1` semua 100, `S2` semua 0, `S3` satu indikator 0 per modul, `1/300` non-terminating decimal) — seluruhnya menunjukkan selisih **`0.00`** (BCMath deterministik).
