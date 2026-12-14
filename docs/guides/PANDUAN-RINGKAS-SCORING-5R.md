# Panduan Ringkas Penilaian Kinerja EPMS (Berbasis Bukti & Standar 5R)

**PT YoungHyun Star** · Berlaku untuk Supervisor Produksi, Tim QC, Tim IE, Tim HSE, dan Auditor 5R

---

## 1. Prinsip Penilaian: Evidence-Based (Berbasis Data Aktual)

- Nilai karyawan dihitung **otomatis dari data operasional yang tercatat**, bukan opini atau dugaan penyebab.
- Tidak ada potongan nilai karena hal di luar data objektif (tidak ada input downtime manual di skor, tidak ada tebak-tebakan penyebab defect untuk skor individu, tidak ada bonus spam laporan bahaya).
- Bila data dari salah satu sumber belum masuk, status karyawan adalah **PENDING ASSESSMENT** (bukan nilai `0`).
- Data operasional seperti log downtime mesin, klasifikasi 6 root cause defect, laporan bahaya K3, dan temuan audit 5R **tetap dicatat untuk laporan perbaikan pabrik**, tetapi tidak memotong skor individu.

---

## 2. Bobot Nilai Akhir (Total 100%)

| Sumber Penilaian | Bobot Final | Indikator Aktif di Skor | Catatan Utama untuk Tim Input |
|---|---:|---|---|
| **HRD** | **20%** | 5 indikator HRD (ATT 40%, PNC 20%, DSP 20%, WHC 10%, TRN 10%) | Kehadiran, ketepatan waktu, disiplin SP, jam kerja, dan pelatihan sebagai nilai tambahan (0 bila belum pernah ikut pelatihan). |
| **Production** | **25%** | 1. Target Produksi (`45%`)<br>2. Produktivitas SMV Aktual (`35%`)<br>3. Kualitas Output / Rework (`20%`) | Input output aktual, rework, & jam kerja aktual (`effective + overtime`). **Downtime mesin & pindah operasi tidak memengaruhi skor.** |
| **QC** | **20%** | 1. Persentase Defect Aktual (`50%`)<br>2. First Pass Yield Aktual (`30%`)<br>3. Persentase Rework Aktual (`20%`) | Cukup input jumlah diinspeksi, jumlah defect aktual, & rework aktual. Kategori/root cause opsional untuk laporan kualitas. Salah catat dikoreksi via status **Dibatalkan (Dismissed)**. |
| **IE** | **15%** | 1. Standar Kompetensi L0–L4 (`40%`)<br>2. Penguasaan Mesin (`30%`)<br>3. Penguasaan Operasi (`30%`) | Cukup lakukan asesmen kompetensi berkala dengan bukti & verifikasi (`VERIFIED`). Tidak perlu input delta rumit atau sinkronisasi efisiensi agar penilaian lengkap. |
| **HSE (K3)** | **10%** | 1. Penggunaan APD (`30%`)<br>2. Kepatuhan SOP K3 (`25%`)<br>3. Checklist K3 6 Item (`25%`)<br>4. Pelanggaran K3 Terverifikasi (`20%`) | Isi seluruh 6 item checklist K3 secara objektif pada inspeksi **Individu**. Inspeksi **Area Saja** & jumlah laporan bahaya tidak mengubah skor individu. |
| **Audit 5R** | **10%** | 1. **Ringkas** (`20%`) · 2. **Rapi** (`20%`)<br>3. **Resik** (`20%`) · 4. **Rawat** (`20%`)<br>5. **Rajin** (`20%`) | Isi lengkap 20 item checklist audit **Individu** (4 item per pilar). Audit **Area Saja** dan temuan tindak lanjut (`audit_findings`) tidak memberi penalti tambahan pada skor. |

---

## 3. Apa yang Berubah bagi Operator & Supervisor?

1. **Lebih Adil untuk Operator Spesialis:** Tidak ada lagi pengurangan skor hanya karena mengerjakan 1 operasi tetap atau tidak melapor bahaya di area yang memang aman.
2. **Input Lapangan Lebih Cepat:** Tim QC tidak wajib menebak siapa penyebab defect hanya untuk menyimpan hasil inspeksi; Tim Produksi tidak perlu berdebat soal menit downtime untuk menghitung skor.
3. **Istilah Seragam 5R:** Seluruh menu, layar penilaian, profil karyawan, dan laporan kini memakai **5R (Ringkas, Rapi, Resik, Rawat, Rajin)**.
4. **Koreksi Resmi & Tercatat:** Jika ada kesalahan input data atau kejadian luar biasa pabrik (mis. stop-line massal), lakukan koreksi melalui penyesuaian jam kerja resmi atau fitur **Correction Request** dengan bukti — setiap perubahan tercatat di audit log dan versi snapshot baru tanpa menghapus histori lama.
