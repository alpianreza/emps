# EPMS Rust Migration — Architecture Decision Records (ADRs)

## ADR-001: Full-App Migration to Laravel for Rust (`laravel-rust 0.1.x`)
Status: accepted (2026-12-03)
Context: EPMS (PT YoungHyun Star) is growing in daily operational log volume (raw fingerprint logs, daily HRD absence workbooks, production & QC records, audit logs). The team wants a full migration to Laravel for Rust (`laravel-rust`, Axum + Tokio) to eventually replace 100% of the Laravel PHP application while keeping the live PHP server running undisturbed during gradual wave-by-wave migration.
Decision: Build the standalone Laravel for Rust application inside `rust/app/` in this repository, migrating module by module across 6 waves. Keep the Laravel PHP app at repository root intact as reference and ground-truth oracle until all waves pass parity tests and cutover is explicitly approved.
Consequences: Both apps coexist in one repository (`rust/app/` runs on port `8001` during development while PHP stays on `8000`). No breaking changes to existing PHP tables or migrations.

## ADR-002: Frontend Stack — Inertia v3 + React 19 + TypeScript + Tailwind CSS v4
Status: accepted (2026-12-03)
Context: Laravel for Rust ships with Inertia.js v3 + React 19 + TypeScript + Tailwind v4 instead of Blade/Livewire.
Decision: Reimplement all EPMS UI pages in `rust/app/resources/js/pages/` using Inertia v3 + React 19 + TypeScript + Tailwind CSS v4, preserving the existing clean enterprise slate/emerald/blue visual language and Indonesian business copy.
Consequences: Every interactive Livewire screen (including searchable employee pickers by Nama + NIK Karyawan `employee_code`) will be built as typed React components backed by Laravel Rust JSON/Inertia handlers.

## ADR-003: Shared PostgreSQL Schema Compatibility (Zero Destructive Migrations)
Status: accepted (2026-12-03)
Context: Local PostgreSQL database `epms` already holds live PT YoungHyun Star data (1,130+ employees, 35,433 schedules, 24,535+ Nov 2026 attendance records, 189 leave records, KPI v3 profiles, audit logs).
Decision: `rust/app/` connects directly to the existing PostgreSQL schema (`epms` for dev/verification, `epms_test` or isolated DB for tests). Laravel Rust models map directly onto existing table & column names without dropping or renaming PHP columns. Any new Rust-only tables must be additive.
Consequences: Allows instant side-by-side verification against real Nov 2026 data and seamless cutover later without data migration downtime.

## ADR-004: Exact Decimal Arithmetic Parity (`rust_decimal` vs PHP `bcmath`)
Status: accepted (2026-12-03)
Context: EPMS scoring (`HrdScoringService`, `ProductionScoringService`, `QcScoringService`, `IeScoringService`, `HseScoringService`, `FiveSScoringService`) uses PHP `bcmath` exact decimal math (2 decimal places, truncation/rounding rules, Alpha caps). Floating-point (`f64`) drift is unacceptable for employee performance scores.
Decision: Use `rust_decimal` (with explicit scale/truncation helpers matching `bcadd`/`bcsub`/`bcmul`/`bcdiv` behavior) for every score calculation, and verify 100% parity against PHP outputs on real Nov 2026 employee data.
Consequences: Zero floating-point drift; Rust scores match PHP scores to the exact 2nd decimal digit.

## ADR-005: Non-Negotiable Domain & Security Invariants
Status: accepted (2026-12-03)
Context: Core business & legal rules established across the PHP EPMS system.
Decision: Every Rust module MUST enforce:
1. **NIK means NIK Karyawan (`employee_code`, e.g. `YHS15348`)** — NEVER query or expose KTP `nik` in pickers or logs.
2. **Employment status naming:** Always display `Karyawan Tetap (PKWTT)` — never use the deprecated legacy term.
3. **Attendance immutability & locks:** Never delete `attendance_records`; never overwrite `is_locked = true` rows; preserve real fingerprint `present`/`late` scans on Excel conflict; apply retroactive `SAKIT Nx` streak conversion; exclude Sat/Sun from `leave_records.total_days`.
4. **SMV toggleable off by default (`enable_smv_module = false` in `system_settings`):** Production & QC use Line-Based Non-SMV scoring by default while preserving SMV tables/code reversibly.
5. **QC operator self-detection disabled:** All QC defects come exclusively from QC Inspectors.
6. **Audit logging & RBAC:** Every write action enforces Spatie-compatible role/permission checks (`model_has_roles`, `role_has_permissions`) and writes to `audit_logs`.
Consequences: Guarantees regulatory, HRD fairness, and audit-trail continuity during and after cutover.

## ADR-006: Wave-First Order — Start with Wave 1 (Auth/DB + Log Importers + HRD Scoring)
Status: accepted (2026-12-03)
Context: The primary motivation for migrating to Rust is heavy daily log ingestion and scoring performance as historical logs grow.
Decision: Deliver Wave 1 first: PostgreSQL connection + Auth/RBAC adapter + Rust Raw Fingerprint CSV Importer + Rust Daily Absence Excel (`.xlsx`) Importer (with Dry-Run preview & retroactive `SAKIT Nx`) + Rust HRD 7-Indicator Scoring Engine + React `/hrd` Assessment Center UI.
Consequences: Immediately delivers the highest-value performance win and establishes all shared patterns (auth, RBAC, audit logging, decimal math, Inertia+React UI) for Waves 2–6.
