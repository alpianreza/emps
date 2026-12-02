# 09 — Audit Keamanan, Anti-Manipulasi & Integritas Snapshot

**Suite Uji Terkait:**
- `tests/Feature/NonHrdAssessmentSecurityTest.php`
- `tests/Feature/NonHrdSnapshotIntegrityTest.php`
- `tests/Feature/AntiManipulationAndSecurityHardeningTest.php`

---

## 1. Matriks Pengujian 12 Vektor Anti-Manipulasi & Keamanan

| # | Vektor Serangan / Manipulasi | Mekanisme Pertahanan | Hasil Uji |
|---|---|---|---|
| 1 | Manipulasi `employee_id` | Validasi eksistensi karyawan pada service; `area_only` menolak `employee_id` non-null (`ValidationException`) | **BLOCKED (PASS)** |
| 2 | Manipulasi `section_id` | Cross-check `section_id`/`department_id` terhadap profil karyawan aktual pada `ProductionService::recordDowntime()`, `HseService::recordInspection()`, `FiveSService::recordAudit()`; derivasi org otomatis di Livewire | **BLOCKED (PASS)** |
| 3 | Manipulasi `attribution_scope` | `INDIVIDUAL` wajib memiliki `employee_id`; `AREA_ONLY` dilarang mengikat `employee_id`; scoring mengecualikan `AREA_ONLY` dari skor individu | **BLOCKED (PASS)** |
| 4 | Duplikasi inspection | `HseService` menolak duplikasi inspeksi individu `(employee_id, inspection_date)`; `QcService` menolak duplikasi baris defect `(defect_category_id, root_cause_id, is_repeated_defect)` dalam 1 inspeksi | **BLOCKED (PASS)** |
| 5 | Duplikasi audit | `FiveSService` menolak duplikasi audit 5S individu `(employee_id, audit_date)` | **BLOCKED (PASS)** |
| 6 | Manipulasi defect quantity | `QcService` menolak `defect_qty < 0`, `defect_qty > inspection_qty`, `rework_qty > inspection_qty`, `self_detected_qty < 0`, serta `defect_qty > 0` tanpa klasifikasi root cause aktif | **BLOCKED (PASS)** |
| 7 | Manipulasi output | `ProductionService` menolak `actual_output < 0`, `rework_qty < 0`, `rework_qty > actual_output` (saat output > 0), dan `smv_applied <= 0` | **BLOCKED (PASS)** |
| 8 | Manipulasi overtime & jam kerja | `ProductionService` membatasi `overtime_minutes` `0..720` dan `effective_working_minutes` `1..1440`; menolak nilai negatif/ekstrem | **BLOCKED (PASS)** |
| 9 | Manipulasi skill assessment | `IeService` menolak duplikasi `(employee_id, skill_category_id, assessment_date, new_level)`; `IeScoringService` memakai net delta per periode (osilasi `L2->L1->L2 = 0`); `SkillAssessment::updating` & DB trigger memblokir edit kolom histori | **BLOCKED (PASS)** |
| 10 | Pengubahan/penulisan periode terkunci | `PeriodLockGuard::assertDateNotLocked()` menolak insert/mutasi di seluruh 5 service non-HRD pada periode `LOCKED`; model `updating` memblokir edit saat `is_locked = true` | **BLOCKED (PASS)** |
| 11 | Penghapusan/pengubahan evidence | `SafetyInspection`, `SafetyViolation`, `FiveSAudit`, dan `SkillAssessment` memblokir `delete()` dan memblokir pengubahan/penghapusan `evidence_path`/`evidence_original_name` pada `updating` (`LogicException`) | **BLOCKED (PASS)** |
| 12 | Pengubahan data pasca snapshot, RBAC, Audit Log & Ranking | Snapshot v1 immutable (Eloquent + DB trigger); rekalkulasi membuat Snapshot v2 tanpa menyentuh v1; RBAC menolak akses lintas modul (`403 Forbidden`); seluruh transaksi menulis `audit_logs`; karyawan `PENDING_ASSESSMENT` dikecualikan dari `EmployeeRankingService` | **PASS** |

### Keamanan Ekspresi Formula (P0)
- **Zero `eval()`:** `KpiSafeFormulaEvaluator` tidak pernah memanggil `eval()`, `preg_replace('/e')`, atau dynamic PHP execution.
- Seluruh payload berbahaya (`system(...)`, `eval(...)`, `shell_exec(...)`, `phpinfo()`, `$GLOBALS[...]`, `; exit()`) ditolak dengan `InvalidArgumentException` / `ValidationException`.

---

## 2. Verifikasi 9 Field Wajib Snapshot (`NonHrdSnapshotIntegrityTest`)

| # | Field Wajib (Section 8) | Lokasi pada `AssessmentSnapshot` | Terverifikasi? |
|---|---|---|---|
| 1 | Source scores | `source_metrics_json` + `weights_snapshot_json.*.source_score` | Ya |
| 2 | Indicator breakdown | `indicator_breakdown_json` (5 modul non-HRD + HRD) | Ya |
| 3 | Formula version | `formula_versions_json.<INDICATOR_CODE>.version` + `formula_expression` + `parameters` + `effective_date` | Ya |
| 4 | KPI profile version | `formula_versions_json._meta.profile_code` & `profile_version` | Ya |
| 5 | Source weights | `weights_snapshot_json.<source>.weight_pct` & `is_required` | Ya |
| 6 | Weighted contribution | `weights_snapshot_json.<source>.weighted_contribution` | Ya |
| 7 | Calculation timestamp | `created_at` & `formula_versions_json._meta.calculated_at` | Ya |
| 8 | Calculation run ID | `calculation_run_id` | Ya |
| 9 | Snapshot hash | `snapshot_hash` (64-char SHA-256) terverifikasi lewat `verifyIntegrity()` | Ya |

---

## 3. Batas Keamanan Hash SHA-256 (Threat Model Boundary — WAJIB DOKUMENTASI)

> **Peringatan Batas Keamanan:**  
> Hash `SHA-256` (`snapshot_hash`) yang dihitung di lapisan aplikasi PHP bersama trigger PostgreSQL (`epms_guard_assessment_snapshots`) **efektif** untuk:
> 1. Mendeteksi korupsi data tak disengaja atau modifikasi baris oleh kode aplikasi/SQL biasa.
> 2. Mencegah pengguna aplikasi, operator, dan bahkan Super Admin aplikasi mengubah snapshot historis melalui UI/Eloquent.
>
> Namun, mekanisme ini **BUKAN perlindungan kriptografis terhadap Administrator Database (PostgreSQL Superuser / DBA)** yang memiliki akses langsung ke server database. Seorang DBA dengan hak `SUPERUSER` dapat menonaktifkan trigger (`DISABLE TRIGGER`), memodifikasi payload JSON serta `final_score_snapshot`, lalu menghitung ulang dan menimpa kolom `snapshot_hash` secara bersamaan tanpa terdeteksi oleh `verifyIntegrity()`.
>
> **Rekomendasi Mitigasi Bila Threat Model Mencakup DBA:**
> - Pisahkan peran database aplikasi (non-superuser, hanya `INSERT`/`SELECT` pada `assessment_snapshots` dan `audit_logs`) dari peran DBA.
> - Gunakan penandatanganan kriptografis (HMAC/ECDSA dengan private key tersimpan di KMS/HSM eksternal di luar database) atau anchoring hash periodik ke penyimpanan eksternal *append-only* / WORM (*Write-Once-Read-Many*).
