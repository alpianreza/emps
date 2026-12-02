# EPMS — System Architecture & Repository Audit

## 1. Hasil Audit Repository & Lingkungan

| Komponen | Hasil Audit |
|---|---|
| Status Repository Awal | Greenfield (`c:\Users\REZA\Documents\emps` kosong sebelum inisialisasi) |
| Framework & Runtime | Laravel 12.74.0, PHP 8.2.12 (`C:\xampp\php\php.exe` dengan `pdo_pgsql`, `pgsql`, `bcmath`, `gd`, `zip`, `intl`, `fileinfo`) |
| Frontend Stack | Livewire 4.4.10, Tailwind CSS 4 (`@tailwindcss/vite`), Vite 6.4.6, Chart.js 4.6.2, Blade Lucide Icons (`mallardduck/blade-lucide-icons` 2.0) |
| Database | PostgreSQL 18 (`127.0.0.1:5432`), database produksi/lokal `epms` & database uji terisolasi `epms_test` |
| Authorization | `spatie/laravel-permission` 6.25 + Laravel Policies (Row-Level Security) |
| Export Engine | `barryvdh/laravel-dompdf` 3.1 (PDF) & `maatwebsite/excel` 3.1 (Excel/XLSX) |
| Integrasi Tersedia (Target) | Fingerprint/Attendance import (CSV/API), Production Order & SMV ERP feed, QC Line Inspection feed, Document Storage (`storage/app/private` & `public`) |

> **Catatan Teknis Lingkungan:** Binary `php` default di PATH sistem adalah PHP 8.5.8 tanpa file `php.ini` maupun ekstensi `pdo_pgsql`. Seluruh perintah `artisan`, `phpunit`, dan server runtime pada lingkungan ini dijalankan menggunakan `C:\xampp\php\php.exe` yang sudah memiliki ekstensi PostgreSQL lengkap.

---

## 2. Arsitektur Modular Monolith

EPMS dibangun dengan arsitektur **Modular Monolith** agar domain bisnis terpisah secara tegas, mudah diuji, tidak memiliki *spaghetti controller*, dan siap dipecah bila skala meningkat.

```text
app/
├── Livewire/                  # Presentation layer (Livewire 4 reactive components)
│   ├── Dashboard/
│   ├── Employees/
│   ├── Organization/
│   ├── Hrd/
│   ├── Production/
│   ├── Qc/
│   ├── Ie/
│   ├── Hse/
│   ├── FiveS/
│   ├── Kpi/
│   ├── Scoring/
│   ├── Kartap/
│   ├── Governance/
│   └── Reports/
├── Modules/                   # Domain modules (strict separation from UI)
│   ├── Organization/          # Models, Services, Policies
│   ├── Employee/              # Models, Enums, Services, Policies
│   ├── Hrd/                   # Attendance, Leave, Disciplinary, Training
│   ├── Production/            # Orders, SMV, Output, Downtime, Rework
│   ├── Qc/                    # Inspections, Defects, Root Causes, Rework
│   ├── Ie/                    # Skill Matrix (L0-L4), Assessments, Efficiency
│   ├── Hse/                   # Safety Inspections & Violations
│   ├── FiveS/                 # 5S Audits & Findings
│   ├── Kpi/                   # Configurable KPI Profiles, Indicators, Versioned Formulas
│   ├── Scoring/               # Automated Scoring Engine, Completeness, Historical Weighting
│   ├── Kartap/                # Eligibility Engine, Recommendations, Peer Ranking
│   ├── Governance/            # Immutable Audit Trail, Period Lock, Corrections, Approvals, Anomalies
│   └── Reporting/             # PDF & Excel Export Services
└── Http/Controllers/          # Auth, Secure File Downloads, API/Export Endpoints
```

### Aturan Ketat Antar-Layer
1. **Livewire & Controller** hanya bertugas menangani state UI, validasi input, otorisasi, dan memanggil **Service Layer**.
2. **Service Layer** menjalankan seluruh *business logic* di dalam `DB::transaction()` dan wajib menulis jejak ke `AuditLogService`.
3. **Scoring Engine** bersifat *read-only* terhadap transaksi operasional dan *write-only* (append/snapshot) terhadap hasil kalkulasi; **tidak ada endpoint untuk mengedit Final Score secara manual**.
4. **PostgreSQL Immutability Guards**: Tabel kritis (`audit_logs`, `employee_movements`, dan ke depan `assessment_snapshots` serta transaksi periode terkunci) dilindungi *trigger* PostgreSQL di level database agar tidak bisa dihapus atau diubah secara diam-diam.

---

## 3. Matriks Role-Based Access Control (11 Role)

| Role | Cakupan Utama | Pembatasan Kritis |
|---|---|---|
| `Super Admin` | Konfigurasi sistem, manajemen user/role, KPI, period unlock darurat (dengan audit + alasan) | Tetap tidak bisa mengedit `final_score` secara manual |
| `HRD Admin` | Master karyawan, kontrak, mutasi, absensi, cuti, SP, training | Tidak bisa menyetujui pengangkatan KARTAP final |
| `HRD Manager` | Semua akses HRD Admin + approval mutasi/koreksi HRD, kelola profil KPI, review KARTAP | Tidak bisa menghapus histori/audit log |
| `Production Admin` | Input/impor data produksi, target, jam kerja, downtime, rework | Tidak dapat mengubah skor QC/HRD/IE |
| `Supervisor` | Lihat tim/section sendiri, verifikasi data produksi/kehadiran lini, usul koreksi | Terbatas pada section/bawahannya |
| `QC Admin` | Input inspeksi QC, klasifikasi defect, penetapan root cause & investigasi | Hanya defect `root_cause = operator` yang memengaruhi skor operator |
| `IE Admin` | Master SMV, Skill Matrix (L0–L4), asesmen kompetensi & efisiensi | Perubahan level wajib menyertakan histori & bukti |
| `HSE Officer` | Inspeksi K3, pelanggaran APD/SOP, laporan hazard, training K3 | Penilaian area tidak otomatis dibebankan tanpa atribusi |
| `5S Auditor` | Audit 5S (Seiri–Shitsuke), temuan, foto bukti, tindakan korektif | Wajib melampirkan checklist & lokasi |
| `Management` | Dashboard eksekutif, ranking, laporan lengkap, keputusan final KARTAP & approval koreksi | Akses read-only untuk transaksi operasional |
| `Employee` | Profil performa pribadi, histori kontrak/mutasi pribadi, pengajuan koreksi data sendiri | **Strict row-level isolation**: 403 untuk data karyawan lain |

---

## 4. Identifikasi Risiko Teknis & Risiko Bisnis

### Risiko Teknis
1. **Presisi Floating-Point pada Skor & SMV**: Penggunaan `float`/`double` berisiko menyebabkan selisih pembulatan pada ambang batas KARTAP (mis. `89.999999` vs `90.00`).
   - *Mitigasi*: Seluruh kolom skor, bobot, SMV, dan persentase di PostgreSQL menggunakan `NUMERIC(10,4)` / `NUMERIC(6,2)`, dan kalkulasi di PHP menggunakan `bcmath` (`bcadd`, `bcmul`, `bcdiv`, `bccomp`).
2. **Perubahan KPI Merusak Histori Masa Lalu**: Admin mengubah bobot/formula KPI pada tahun ke-3 dan secara tidak sengaja mengubah skor tahun ke-1.
   - *Mitigasi*: Setiap indikator & formula memiliki `version` + `effective_date`, dan setiap hasil penilaian disimpan sebagai *immutable snapshot* (`assessment_snapshots`) bersama formula version ID.
3. **Karyawan Mutasi Antar-Departemen di Tengah Periode**: Operator Sewing pindah ke Packing pada bulan ke-8.
   - *Mitigasi*: `employee_movements` menyimpan interval temporal non-overlapping `[effective_date, end_date]` yang immutable sehingga Scoring Engine selalu memetakan KPI sesuai jabatan pada rentang tanggal tersebut.
4. **Data Tidak Lengkap Dianggap Nol**: Divisi IE belum mengunggah asesmen bulan berjalan sehingga nilai IE menjadi 0 dan merusak skor karyawan.
   - *Mitigasi*: Mesin `DataCompletenessService` memeriksa kelengkapan setiap sumber data wajib; jika ada yang kosong, status menjadi `PENDING ASSESSMENT` dan rekomendasi KARTAP diblokir.
5. **Manipulasi Langsung di Database / Backdoor UI**: Pengguna mencoba mengubah histori atau menghapus log.
   - *Mitigasi*: Trigger PostgreSQL `BEFORE UPDATE OR DELETE` pada `audit_logs` & `employee_movements`, Period Lock di backend, serta Correction Request Workflow dengan persetujuan berjenjang.

### Risiko Bisnis (Garment Manufacturing)
1. **Ketidakadilan Perbandingan Output Mentah**: Operator jahit kerah (SMV tinggi) dibandingkan langsung dengan operator obras sederhana (SMV rendah).
   - *Mitigasi*: Produktivitas selalu berbasis **Earned Standard Minutes (`Actual Output × SMV`) / Available Working Minutes**, dan ranking dilakukan di dalam *peer group* (departemen/section/posisi).
2. **Atribusi Defect yang Salah**: Defect akibat kain cacat (*material*) atau mesin rusak (*machine*) menurunkan skor operator.
   - *Mitigasi*: Klasifikasi 6 *root cause* wajib di QC (`operator`, `machine`, `material`, `method`, `previous_process`, `environment`). Hanya `operator` yang dihitung ke skor individu.
3. **Penalti atas Cuti Sah / Sakit Resmi**: Sistem absensi menghukum cuti tahunan/melahirkan/sakit berdokumen.
   - *Mitigasi*: Formula HRD memisahkan ketidakhadiran sah (*excused leave*) dari mangkir (*unexcused absence / alpha*).
4. **Kepatuhan Hukum Ketenagakerjaan (PKWT/PKWTT)**: Skor tinggi saja tidak cukup bila masa kerja/administrasi kontrak belum memenuhi aturan perusahaan & UU Cipta Kerja / PP 35/2021.
   - *Mitigasi*: `KartapRecommendation` memisahkan **Score Category** dari **Eligibility Gate** dan menegaskan bahwa keputusan final berada di tangan Manajemen.
