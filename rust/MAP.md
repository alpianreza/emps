# EPMS Rust Migration Map

**Goal:** Gradually replace 100% of the Laravel PHP EPMS application with a standalone **Laravel for Rust** (`laravel-rust 0.1.x` + Inertia v3 + React 19 + TypeScript + Tailwind v4) application in `rust/app/`, sharing the existing PostgreSQL `epms` database with 100% behavioral & numeric parity.

**ADRs:** See [DECISIONS.md](DECISIONS.md) (ADR-001 through ADR-006).  
**Terms:** See [GLOSSARY.md](GLOSSARY.md).

## Migration Waves

| Wave | Scope / Units | Status | Parity Gate |
| :--- | :--- | :--- | :--- |
| **Phase 0** | Toolchain (`rustc 1.100.1`, `cargo 1.100.1`, `rust-anything 5.1.1`), ADRs, scaffold `rust/app/` (Laravel Rust `0.1.4` + Inertia v3 React 19 + PostgreSQL `epms` on `:8001` & isolated test slots `epms_rust_test_*`) | `done` | `cargo test`, `cargo clippy`, `npm run types:check`, `npm run build` pass |
| **Wave 1** | **Unit 1A (Auth/RBAC/Audit + Login/Dashboard UI):** `done` · **Unit 1B (Log Importers: Fingerprint CSV + Daily Absence `.xlsx`):** `done` · **Unit 1C (HRD 7-Indicator Scoring + React `/hrd` UI):** `open` | `in_progress` | 1A: 6/6 tests + PHP `$2y$` bcrypt parity · 1B: 9/9 tests + 100% real-workbook parity (`detail_absen.xlsx`, 21 sheets, 493 rows, 21 retroactive `SAKIT Nx`, 7 conflicts, 189 leave spans) + clippy pass · 1C next |
| **Wave 2** | **Organization & Master Employee:** Departments, Sections, Positions, Work Locations, Employee CRUD, Employee Movements, Masterlist `.xlsx` importer, reusable React Searchable Employee Picker (Nama + `employee_code`) | `open` | Parity vs PHP Masterlist import & movement history |
| **Wave 3** | **KPI Configuration & Governance:** KPI Profiles/Indicators (`/kpi`), System Settings (`enable_smv_module` toggle), Performance Periods & Locks, Audit Logs viewer, Correction Requests | `open` | Profile sync & lock guards match PHP |
| **Wave 4** | **Operational Modules (Non-HRD):** Production (Line-Based Non-SMV + reversible SMV), QC (Inspector-only, no self-detect), IE Competence, HSE Safety, 5R Discipline | `open` | 100% score parity vs PHP non-HRD services |
| **Wave 5** | **Executive Dashboard, Snapshots, Ranking & Exports:** Composite Scoring, Permanent (`PKWTT`) Recommendations, Historical Snapshots, PDF/Excel Report Exports | `open` | Identical composite rankings & snapshot hashes |
| **Wave 6** | **Cutover & Lift:** Full end-to-end verification, LAN production build (`cargo build --release`), switch `:8000` to Rust binary, retire PHP fallback | `open` | Zero open obligations; user sign-off |

## Out of Scope During Phase 0
- Modifying or stopping the running Laravel PHP LAN server (`:8000`).
- Altering existing PostgreSQL table definitions in `epms`.
