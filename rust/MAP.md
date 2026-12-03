# EPMS Rust Migration Map

**Goal:** Gradually replace 100% of the Laravel PHP EPMS application with a standalone **Laravel for Rust** (`laravel-rust 0.1.x` + Inertia v3 + React 19 + TypeScript + Tailwind v4) application in `rust/app/`, sharing the existing PostgreSQL `epms` database with 100% behavioral & numeric parity.

**ADRs:** See [DECISIONS.md](DECISIONS.md) (ADR-001 through ADR-006).  
**Terms:** See [GLOSSARY.md](GLOSSARY.md).

## Migration Waves

| Wave | Scope / Units | Status | Parity Gate |
| :--- | :--- | :--- | :--- |
| **Phase 0** | Toolchain (`rustc 1.100.1`, `cargo 1.100.1`, `rust-anything 5.1.1`), ADRs, scaffold `rust/app/` (Laravel Rust `0.1.4` + Inertia v3 React 19 + PostgreSQL `epms` on `:8001` & isolated test slots `epms_rust_test_*`) | `done` | `cargo test`, `cargo clippy`, `npm run types:check`, `npm run build` pass |
| **Wave 1** | **Unit 1A (Auth/RBAC/Audit + Login/Dashboard UI):** `done` · **Unit 1B (Log Importers: Fingerprint CSV + Daily Absence `.xlsx`):** `done` · **Unit 1C (HRD 7-Indicator Scoring + React `/hrd` UI):** `done` | `done` | 1A: PHP `$2y$` bcrypt + RBAC/Audit · 1B: 100% real-workbook parity (`detail_absen.xlsx`) · 1C: **0 diffs across all 1,196 live employees (`2026-11`)** (Rust debug 1.53s vs PHP 22.49s = 14.7× faster) + `/hrd` Inertia React UI + all Rust/TS/Vite checks pass |
| **Wave 2** | **Organization & Master Employee:** Departments, Sections, Positions, Work Locations, Employee CRUD, Employee Movements, Masterlist `.xlsx`/`.xls` importer, reusable React Searchable Employee Picker (Nama + `employee_code`) | `done` | 16/16 Rust tests + circular parent & active-employee guards + immutable movement closing + idempotent Masterlist import + picker never matches KTP `nik` + clippy/TS/build pass |
| **Wave 3** | **KPI Configuration & Governance:** KPI Profiles/Weights/Indicators/Formulas (`/kpi`), System Settings (`enable_smv_module` toggle) & User RBAC (`/settings`), Performance Periods & Locks (`/periods`), Immutable Audit Logs viewer (`/audit-logs`), Correction Requests & SHA-256 Evidence (`/corrections`, `/governance/evidence/{id}/download`) | `done` | 100.00% weight sum & historical weight=100% guards, PostgreSQL immutability triggers (`weights`, `formulas`, `audit_logs`, `evidence_attachments`), SMV & Non-SMV simplified profile sync idempotency, period lock/unlock freeze across operational tables, 2-step L1/L2 correction separation-of-duties & RBAC/Inertia UI pass |
| **Wave 4** | **Operational Modules (Non-HRD):** KPI runtime resolver (`kpi::runtime`), Production (`/production` Line Non-SMV + reversible SMV), QC (`/qc` Inspector-only, no self-detect, RCA), IE Competence (`/ie` immutable skills + SMV versioning), HSE Safety (`/hse` 6-item checklist + verified violations), 5R Discipline (`/five-s` 20-item checklist + findings) | `done` | **0.00 score parity diff vs PHP** across all 5 modules + SMV/Non-SMV line modes, PostgreSQL `trg_guard_skill_assessments` immutability, private evidence RBAC, period locks & **27/27** `cargo test` + strict `clippy` + TS/Vite build pass |
| **Wave 5** | **Executive Dashboard, Snapshots, Ranking & Exports:** Composite Scoring (`/scoring`), SHA-256 `assessment_snapshots`, Multi-Year Historical Performance (`/historical-performance`), Permanent (`PKWTT`) 6-Rule Gate & Atomic Conversion (`/permanent-recommendations`), Fair Competition Peer Ranking (`/ranking`), 9 Official PDF/Excel Reports (`/reports`: `RPT-01-DOSSIER`..`RPT-09-IE-HSE-5R`), and Executive Dashboard (`/dashboard`) | `done` | **0.0000 fractional score parity diff vs PHP** (`bcmath` composite/4dp contributions/2-3yr history/ranking ties & percentiles), PostgreSQL `trg_guard_assessment_snapshots` immutability, optional `>0%` completeness blocking, self-dossier RBAC + `'report.exported'` audit logs, **32/32** `cargo test` + strict `clippy` + TS/Vite build pass |
| **Wave 6** | **Cutover & Lift:** Full end-to-end verification, LAN production build (`cargo build --release`), switch `:8000` to Rust binary, retire PHP fallback | `open` | Zero open obligations; user sign-off |

## Out of Scope During Phase 0
- Modifying or stopping the running Laravel PHP LAN server (`:8000`).
- Altering existing PostgreSQL table definitions in `epms`.
