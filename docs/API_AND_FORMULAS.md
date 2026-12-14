# EPMS — Dokumentasi Formula Penilaian & Kontrak Endpoint

Prinsip inti: **"THE SYSTEM MEASURES. DATA PROVES. MANAGEMENT DECIDES."**
Seluruh perhitungan menggunakan presisi desimal (`bcmath`, 4 desimal internal, 2 desimal tampilan).

---

## 1. Formula Agregasi Nilai Akhir (Automated Scoring Engine)

$$\text{Final Score} = \sum_{s \in S} \left(\text{Score}_s \times \frac{\text{Weight}_s}{100}\right)$$

Konfigurasi bobot default (dapat dikonfigurasi per `assessment_profile`, wajib berjumlah `100.00%`):
- **HRD**: 20%
- **Production / SPV**: 25%
- **QC**: 20%
- **IE**: 15%
- **HSE**: 10%
- **5S**: 10%

> **Aturan Kelengkapan Data:** Jika salah satu sumber data wajib berstatus `Incomplete`, maka `Final Score = NULL` dan status = `PENDING ASSESSMENT`. Data kosong **tidak pernah** dikonversi menjadi angka `0`.

---

## 2. Formula Indikator per Sumber Penilaian

### A. HRD Assessment (Default 20%)
| Indikator | Bobot | Formula |
|---|---:|---|
| Attendance | 25% | `(ScheduledWorkingDays - UnexcusedAbsentDays) / ScheduledWorkingDays × 100` (cuti resmi & sakit berdokumen tidak mengurangi pembilang) |
| Punctuality | 20% | `(PresentDays - LateDays) / PresentDays × 100` (atau penalti berjenjang berbasis menit keterlambatan) |
| Disciplinary Record | 20% | `100 - Σ(ActiveOfficialSPPenalty)` berdasarkan surat resmi yang masih berlaku pada periode |
| Company Regulation Compliance | 10% | `100 - Σ(VerifiedRegulationViolationPenalty)` |
| Training Completion | 10% | `CompletedMandatoryTrainings / AssignedMandatoryTrainings × 100` |
| Administrative Compliance | 5% | `CompleteRequiredDocuments / TotalRequiredDocuments × 100` |
| Working Hour Compliance | 10% | `ActualCompliantWorkHours / ScheduledWorkHours × 100` (dibatasi maks 100) |

### B. Production Assessment (Default 25%)
| Indikator | Bobot | Formula |
|---|---:|---|
| Target Achievement | 30% | `ActualOutput / AdjustedTarget × 100` |
| Productivity | 25% | `EarnedStandardMinutes / AvailableWorkingMinutes × 100`, dengan `EarnedStandardMinutes = Σ(ActualOutput × SMV)` dan `AvailableWorkingMinutes = EffectiveMinutes - NonOperatorDowntimeMinutes` |
| Working Time Utilization | 10% | `ActiveProductionMinutes / AvailableWorkingMinutes × 100` |
| Job Completion | 10% | `CompletedOrdersOnTime / AssignedOrders × 100` |
| Rework Rate | 10% | `max(0, 100 - (OperatorReworkQty / ActualOutput × 100 × PenaltyFactor))` |
| SOP Compliance | 10% | `CompliantObservations / TotalObservations × 100` |
| Work Flexibility | 5% | `VerifiedDistinctOperationsExecuted / TargetMultiOperationCount × 100` |

### C. QC Assessment (Default 20%)
Hanya defect dengan `defect_root_causes.affects_operator_score = true` (`cause_group = 'operator'`) yang masuk pembilang penalti.
| Indikator | Bobot | Formula |
|---|---:|---|
| Defect Rate | 35% | `max(0, 100 - (OperatorDefectQty / InspectionQty × 100 × ThresholdMultiplier))` |
| Rework Rate | 20% | `max(0, 100 - (OperatorReworkQty / InspectionQty × 100 × PenaltyFactor))` |
| Repeated Defect | 15% | `max(0, 100 - (RepeatedOperatorDefectCount × PenaltyPerRepeat))` |
| First Pass Yield | 15% | `PassedFirstPassQty / InspectionQty × 100` |
| Quality Compliance | 10% | `CompliantInspections / TotalInspections × 100` |
| Self Detection | 5% | `SelfDetectedDefects / (SelfDetectedDefects + InspectorFoundOperatorDefects) × 100` |

### D. IE & Skill Matrix (Default 15%)
Skala level baku: `L0 = 0`, `L1 = 25`, `L2 = 50`, `L3 = 75`, `L4 = 100`.
Indikator mencakup: Skill Matrix rata-rata skill inti jabatan, Efficiency, Multi Skill, Machine Competency, Operation Competency, dan Skill Improvement dibanding periode sebelumnya.

### E. HSE (Default 10%) & 5S (Default 10%)
- HSE: PPE Compliance, Safety SOP, Safety Violation, Safety Training, Hazard Reporting.
- 5S: Rata-rata tertimbang Seiri, Seiton, Seiso, Seiketsu, Shitsuke (hanya untuk temuan/audit dengan atribusi individu terverifikasi).

---

## 3. Pembobotan Historis (Historical Performance)

Bobot dasar 3+ tahun masa kerja:
- 12 Bulan Terakhir (`W1`): `50%`
- 12 Bulan Sebelumnya (`W2`): `30%`
- Periode Lebih Awal (`W3`): `20%`

Normalisasi otomatis jika masa kerja `< 3` tahun:
- 2 periode tersedia (`W1`, `W2`): `W1' = 50 / (50 + 30) = 62.50%`, `W2' = 30 / (50 + 30) = 37.50%`
- 1 periode tersedia (`W1`): `W1' = 100.00%`

---

## 4. Kategori Rekomendasi Pengangkatan Karyawan Tetap (PKWTT)

| Skor Kumulatif | Kategori Rekomendasi Internal |
|---|---|
| `95.00 – 100.00` | Outstanding |
| `90.00 – 94.99` | Priority Recommended |
| `85.00 – 89.99` | Recommended |
| `80.00 – 84.99` | Consideration |
| `70.00 – 79.99` | Further Evaluation |
| `< 70.00` | Not Recommended |

---

## 5. Kontrak Endpoint Phase 1

| Method | URI | Middleware / Permission | Fungsi |
|---|---|---|---|
| `GET` | `/login` | `guest` | Halaman masuk EPMS |
| `POST` | `/login` | `guest`, `throttle:10,1` | Autentikasi Laravel + catat `last_login_at` & audit log |
| `POST` | `/logout` | `auth` | Keluar sesi + invalidasi CSRF/session |
| `GET` | `/` | `auth` | Redirect ke `/dashboard` |
| `GET` | `/dashboard` | `auth` | Dashboard ringkasan data aktual karyawan & kontrak |
| `GET` | `/employees` | `auth`, `can:employees.view-any` | Daftar master karyawan (Livewire 4, search, filter, CRUD modal, mutasi modal) |
| `GET` | `/employees/{employee}` | `auth`, Policy `view` | Profil lengkap karyawan (Info, Histori Mutasi, Kontrak, Dokumen, Status Performa) |
| `GET` | `/employees/{employee}/documents/{document}/download` | `auth`, Policy `view` | Unduh dokumen karyawan terotorisasi (private storage) |
| `GET` | `/employment-history` | `auth`, `can:movements.view-any` | Ledger immutable histori pergerakan & mutasi karyawan |
| `GET` | `/audit-logs` | `auth`, `can:audit-logs.view` | Jejak audit immutable seluruh perubahan data |
| `GET` | `/my-profile` | `auth` | Akses mandiri karyawan ke profil & histori dirinya sendiri |
| `GET` | `/organization` | `auth`, `can:organization.view` | Manajemen dinamis Departemen, Section, Jabatan, & Lokasi Kerja (Phase 2) |
| `GET` | `/kpi` | `auth`, `can:kpi.view` | Konfigurasi Profil KPI, Bobot Berversi (100%), Indikator & Version History Formula (Phase 2) |
| `GET` | `/hrd` | `auth`, `can:hrd.view` | Pusat Penilaian HRD Otomatis (5 Indikator: ATT 40%, PNC 20%, DSP 20%, WHC 10%, TRN tambahan 10% — baseline 0 bila belum pernah pelatihan), Absensi, Impor Fingerprint CSV, Cuti, SP Resmi, & Pelatihan (Phase 3) |
| `GET` | `/hrd/fingerprint-template` | `auth`, `can:hrd.view` | Unduh template CSV impor log fingerprint |
| `GET` | `/hrd/leaves/{leave}/document` | `auth`, Policy `view` | Unduh lampiran surat cuti / surat dokter terotorisasi |
| `GET` | `/hrd/disciplinary/{record}/document` | `auth`, Policy `view` | Unduh scan dokumen SP resmi terotorisasi |
| `GET` | `/production` | `auth`, `can:production.view` | Pusat Penilaian Produksi Otomatis berbasis SMV (7 Indikator), Order, Operasi SMV, Output & Downtime (Phase 4) |
| `GET` | `/qc` | `auth`, `can:qc.view` | Pusat Penilaian QC Otomatis berbasis Atribusi Akar Masalah (6 Indikator), Inspeksi, Klasifikasi Defect, Investigasi & Rework (Phase 5) |
| `GET` | `/ie` | `auth`, `can:ie.view` | Pusat Penilaian IE & Skill Matrix (L0–L4, 6 Indikator Otomatis, Verifikasi Asesmen Immutable, Standar SMV & Efisiensi) (Phase 6) |
| `GET` | `/ie/assessments/{assessment}/evidence` | `auth`, `ie.view` / Policy `view` | Unduh berkas bukti asesmen skill IE terotorisasi |
| `GET` | `/hse` | `auth`, `can:hse.view` | Pusat Penilaian K3 / HSE (5 Indikator Otomatis, Inspeksi Individu vs Area, Pelanggaran K3 & Verifikasi) (Phase 7) |
| `GET` | `/hse/inspections/{inspection}/evidence` | `auth`, `hse.view` / Policy `view` | Unduh berkas bukti inspeksi HSE terotorisasi |
| `GET` | `/hse/violations/{violation}/evidence` | `auth`, `hse.view` / Policy `view` | Unduh berkas bukti pelanggaran K3 terotorisasi |
| `GET` | `/five-s` | `auth`, `can:five-s.view` | Pusat Audit 5S (Checklist Objektif 5 Pilar Seiri–Shitsuke, Atribusi Individu vs Area, Temuan & Corrective Action) (Phase 7) |
| `GET` | `/five-s/audits/{audit}/evidence` | `auth`, `five-s.view` / Policy `view` | Unduh berkas bukti audit 5S terotorisasi |
| `GET` | `/scoring` | `auth`, `can:scoring.view` | Mesin Skor Otomatis (Agregasi 6 Sumber `bcmath`, Snapshot Immutable SHA-256, Rekalkulasi Berjejak Audit, Kunci/Buka Periode) (Phase 8) |
| `GET` | `/historical-performance` | `auth`, `can:scoring.view` | Histori Performa Multi-Tahun (Pembobotan 50%/30%/20% & Normalisasi `<3` Tahun, Deteksi Tren, Pelacakan KPI Lintas Mutasi) (Phase 9) |
| `GET` | `/permanent-recommendations` | `auth`, `can:kartap.view` | Rekomendasi Pengangkatan Karyawan Tetap (PKWTT) — 6 Kategori Skor, Eligibility Gate Terpisah, & Keputusan Manajemen (Phase 10) |
| `GET` | `/ranking` | `auth`, `can:ranking.view` | Peringkat Karyawan Berbasis Peer-Group (Perusahaan, Departemen, Bagian, Jabatan, Masa Kerja, & Periode) (Phase 10) |
| `GET` | `/change-password` | `auth` | Pembaruan kata sandi mandiri setelah menerima kata sandi sementara dari HRD |
