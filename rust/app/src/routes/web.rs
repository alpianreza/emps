use laravel::auth::{Authenticate, RedirectIfAuthenticated};
use laravel::http::middleware::{LimitUploads, PreventRequestForgery, Timeout};
use laravel::prelude::*;
use laravel::time::ToSpan;

use crate::http::handlers::{
    auth, dashboard, employees, five_s, governance, hrd, holidays, hse, ie, kpi, office_reviews, organization,
    production, qc, reports, scoring,
};
use crate::http::middleware::ensure_active_user;

pub fn routes(route: &mut Router) {
    route.middleware(RedirectIfAuthenticated).group(|route| {
        route.get("/login", auth::create);
        route.post("/login", auth::store);
    });

    route.middleware((Authenticate, ensure_active_user)).group(|route| {
        route.get("/", auth::home);
        route.get("/dashboard", dashboard::show);
        route.get("/my-profile", employees::my_profile);
        route.get("/change-password", auth::show_change_password);
        route.post("/change-password", auth::update_password);

        // Wave 6: Data Integrity & Anomaly Center
        route.get("/anomalies", governance::anomalies_index);
        route
            .post("/anomalies/scan", governance::scan_anomalies)
            .middleware(Timeout::after(10.minutes()));
        route.post("/anomalies/{id}/resolve", governance::resolve_anomaly);

        // Wave 5: Composite Scoring Engine, Snapshots, Historical, PKWTT, Ranking & Exports
        route.get("/scoring", scoring::scoring_index);
        route.get("/scoring/progress/{key}", scoring::calculation_progress);
        route.get("/jobs/progress/{key}", scoring::job_progress);
        route.post("/scoring/periods", scoring::create_period_action);
        route
            .post("/scoring/calculate", scoring::calculate_period_action)
            .middleware(Timeout::after(10.minutes()));
        route
            .post("/scoring/apply-latest-weights", scoring::apply_latest_weights_action)
            .middleware(Timeout::after(10.minutes()));
        route
            .post("/scoring/recalculate/{id}", scoring::recalculate_result_action)
            .middleware(Timeout::after(5.minutes()));
        route.post("/scoring/lock", scoring::lock_period_action);
        route.post("/scoring/unlock", scoring::unlock_period_action);

        route.get("/historical-performance", scoring::historical_index);
        route
            .post("/historical-performance/sync", scoring::sync_historical_action)
            .middleware(Timeout::after(10.minutes()));

        route.get("/permanent-recommendations", scoring::permanent_index);
        route
            .post(
                "/permanent-recommendations/generate",
                scoring::generate_permanent_action,
            )
            .middleware(Timeout::after(10.minutes()));
        route.post(
            "/permanent-recommendations/{id}/decide",
            scoring::decide_permanent_action,
        );

        route.get("/ranking", scoring::ranking_index);

        route.get("/reports", reports::index);
        route
            .get("/reports/employee-dossier/{id}/pdf", reports::employee_dossier_pdf)
            .middleware(Timeout::after(5.minutes()));
        route
            .get("/reports/period-scoring/{format}", reports::period_scoring)
            .middleware(Timeout::after(10.minutes()));
        route
            .get(
                "/reports/permanent-recommendations/{format}",
                reports::permanent_recommendations,
            )
            .middleware(Timeout::after(10.minutes()));
        route
            .get("/reports/employee-ranking/{format}", reports::employee_ranking)
            .middleware(Timeout::after(10.minutes()));
        route
            .get(
                "/reports/historical-performance/{format}",
                reports::historical_performance,
            )
            .middleware(Timeout::after(10.minutes()));
        route
            .get("/reports/hrd-summary/xlsx", reports::hrd_summary_xlsx)
            .middleware(Timeout::after(10.minutes()));
        route
            .get("/reports/production-smv/xlsx", reports::production_smv_xlsx)
            .middleware(Timeout::after(10.minutes()));
        route
            .get("/reports/qc-defect-attribution/xlsx", reports::qc_defect_xlsx)
            .middleware(Timeout::after(10.minutes()));
        route
            .get("/reports/ie-hse-fives/xlsx", reports::ie_hse_five_s_xlsx)
            .middleware(Timeout::after(10.minutes()));

        // Wave 4: Operational Modules (Non-HRD)
        route.get("/office-reviews", office_reviews::index);
        route.post("/office-reviews", office_reviews::store);
        route.post("/office-reviews/{id}/delete", office_reviews::destroy);

        route.get("/production", production::index);
        route.get("/production/lines/{id}", production::show_line);
        route.get("/production/line-manpower", production::line_manpower);
        route.post("/production/line-outputs", production::store_line_output);
        route.post("/production/line-outputs/{id}", production::update_line_output);
        route.post("/production/line-outputs/{id}/delete", production::delete_line_output);
        route
            .post("/production/import-weekly-target", production::import_weekly_target)
            .middleware((LimitUploads::megabytes(20), Timeout::after(10.minutes())));
        route.post("/production/outputs", production::store_output);
        route.post("/production/outputs/{id}/delete", production::delete_output);
        route.post("/production/orders", production::store_order);
        route.post("/production/operations", production::store_operation);
        route.post("/production/downtime", production::store_downtime);
        route.post("/production/downtime/{id}/delete", production::delete_downtime);
        route.post("/production/working-hours", production::store_working_hour);

        route.get("/qc", qc::index);
        route.get("/qc/lines/{id}", qc::show_line);
        route.get("/qc/inline-context", qc::inline_context);
        route.post("/qc/line-inspections", qc::store_line_inspection);
        route.post("/qc/line-inspections/{id}", qc::update_line_inspection);
        route.post("/qc/line-inspections/{id}/delete", qc::delete_line_inspection);
        route
            .post("/qc/import-daily-defect", qc::import_daily_defect)
            .middleware((LimitUploads::megabytes(25), Timeout::after(10.minutes())));
        route.post("/qc/operator-records", qc::store_operator_record);
        route.post("/qc/operator-records/{id}/delete", qc::delete_operator_record);
        route
            .post("/qc/import-operator-dhu", qc::import_operator_dhu)
            .middleware((LimitUploads::megabytes(25), Timeout::after(10.minutes())));
        route.post("/qc/inspections", qc::store_inspection);
        route.post("/qc/inspections/{id}/delete", qc::delete_inspection);
        route.post("/qc/defects/{id}/investigate", qc::investigate_defect);

        route.get("/ie", ie::index);
        route
            .post("/ie/assessments", ie::store_assessment)
            .middleware(LimitUploads::megabytes(10));
        route
            .post("/ie/assessments/batch", ie::store_assessments_batch)
            .middleware(LimitUploads::megabytes(10));
        route.post("/ie/assessments/{id}/verify", ie::verify_assessment);
        route.post("/ie/assessments/{id}/delete", ie::delete_assessment);
        route.get("/ie/assessments/{id}/evidence", ie::download_assessment_evidence);
        route
            .post("/ie/matrix/import", ie::import_matrix)
            .middleware((LimitUploads::megabytes(15), Timeout::after(10.minutes())));
        route.post("/ie/matrix/{id}/delete", ie::delete_matrix_row);
        route.post("/ie/efficiency", ie::store_efficiency);
        route.post("/ie/efficiency/{id}/delete", ie::delete_efficiency);
        route.post("/ie/efficiency/sync-production", ie::sync_production_efficiency);
        route.post("/ie/smv-standards", ie::store_smv_standard);
        route.post("/ie/smv-standards/{id}/delete", ie::delete_smv_standard);
        route.post("/ie/skill-categories", ie::store_skill_category);
        route.post("/ie/skill-categories/{id}/delete", ie::delete_skill_category);

        route.get("/hse", hse::index);
        route
            .post("/hse/inspections", hse::store_inspection)
            .middleware(LimitUploads::megabytes(10));
        route.post("/hse/inspections/{id}/delete", hse::delete_inspection);
        route.get("/hse/inspections/{id}/evidence", hse::download_inspection_evidence);
        route
            .post("/hse/violations", hse::store_violation)
            .middleware(LimitUploads::megabytes(10));
        route.post("/hse/violations/{id}/review", hse::review_violation);
        route.post("/hse/violations/{id}/delete", hse::delete_violation);
        route.get("/hse/violations/{id}/evidence", hse::download_violation_evidence);

        route.get("/five-s", five_s::index);
        route
            .post("/five-s/audits", five_s::store_audit)
            .middleware(LimitUploads::megabytes(10));
        route.post("/five-s/audits/{id}/delete", five_s::delete_audit);
        route.get("/five-s/audits/{id}/evidence", five_s::download_audit_evidence);
        route.post("/five-s/findings/{id}/status", five_s::update_finding_status);

        // Wave 3: KPI Configuration & Governance
        route.get("/kpi", kpi::index);
        route.post("/kpi/profiles", kpi::save_profile);
        route.post("/kpi/profiles/{id}/weights", kpi::save_weights);
        route.get(
            "/kpi/profiles/{id}/weights/recalculate-preview",
            kpi::recalculate_weights_preview,
        );
        route
            .post("/kpi/profiles/{id}/weights/recalculate", kpi::recalculate_weights)
            .middleware(Timeout::after(10.minutes()));
        route.post("/kpi/profiles/{id}/indicators", kpi::store_indicator);
        route.post("/kpi/indicators/{id}", kpi::update_indicator);
        route.post("/kpi/indicators/{id}/formulas", kpi::publish_formula);
        route.post("/kpi/sync-simplified", kpi::sync_simplified);

        route.get("/settings", governance::settings_index);
        route.post("/settings", governance::save_settings);
        route.post("/settings/users/{id}", governance::update_user_access);

        route.get("/periods", governance::periods_index);
        route.post("/periods", governance::create_period);
        route.post("/periods/{id}/update", governance::update_period);
        route.post("/periods/{id}/delete", governance::delete_period);
        route.post("/periods/{id}/lock", governance::lock_period);
        route.post("/periods/{id}/unlock", governance::unlock_period);

        route.get("/audit-logs", governance::audit_logs_index);

        route.get("/corrections", governance::corrections_index);
        route.get("/corrections/sources", governance::correction_sources);
        route
            .post("/corrections", governance::submit_correction)
            .middleware(LimitUploads::megabytes(10));
        route.post("/corrections/{id}/approve", governance::approve_correction);
        route.post("/corrections/{id}/reject", governance::reject_correction);
        route.get("/governance/evidence/{id}/download", governance::download_evidence);

        // Wave 2: Organization & Master Employee
        route.get("/organization", organization::index);
        route.post("/organization/departments", organization::save_department);
        route.post("/organization/departments/{id}/toggle", organization::toggle_department);
        route.post("/organization/sections", organization::save_section);
        route.post("/organization/sections/{id}/toggle", organization::toggle_section);
        route.post("/organization/positions", organization::save_position);
        route.post("/organization/positions/{id}/toggle", organization::toggle_position);
        route.post("/organization/locations", organization::save_location);
        route.post("/organization/locations/{id}/toggle", organization::toggle_location);

        route.get("/employees", employees::index);
        route.get("/employees/search", employees::search);
        route.get("/employees/{id}", employees::show);
        route.post("/employees", employees::store);
        route.post("/employees/{id}/profile", employees::update_profile);
        route.post("/employees/{id}/movements", employees::store_movement);
        route
            .post("/employees/{id}/contracts", employees::store_contract)
            .middleware(LimitUploads::megabytes(10));
        route
            .post("/employees/{id}/documents", employees::store_document)
            .middleware(LimitUploads::megabytes(10));
        route.post("/employees/{id}/documents/{doc_id}/delete", employees::destroy_document);
        route.post("/employees/{id}/provision-account", employees::store_provision_account);
        route
            .post("/employees/bulk-provision", employees::store_bulk_provision)
            .middleware(Timeout::after(10.minutes()));
        route.get(
            "/employees/bulk-provision/{token}/xlsx",
            employees::download_bulk_provision_xlsx,
        );
        route.get(
            "/employees/{id}/documents/{doc_id}/download",
            employees::download_document,
        );
        route.get(
            "/employees/{id}/contracts/{contract_id}/download",
            employees::download_contract,
        );
        route
            .post("/employees/import-masterlist", employees::import_masterlist)
            .middleware((LimitUploads::megabytes(25), Timeout::after(10.minutes())));
        route.get("/employment-history", employees::history);

        // Wave 1: HRD Assessment & Log Importers
        route.get("/hrd", hrd::index);
        route.get("/hrd/holidays", holidays::index);
        route.post("/hrd/holidays", holidays::store);
        route.post("/hrd/holidays/{id}/update", holidays::update);
        route.post("/hrd/holidays/{id}/delete", holidays::destroy);
        route
            .post("/hrd/schedules/generate", hrd::generate_schedules)
            .middleware(Timeout::after(10.minutes()));
        route.post("/hrd/attendance", hrd::store_attendance);
        route.post("/hrd/attendance/{id}/delete", hrd::delete_attendance);
        route
            .post("/hrd/leaves", hrd::store_leave)
            .middleware(LimitUploads::megabytes(6));
        route.post("/hrd/leaves/{id}/decide", hrd::decide_leave);
        route.post("/hrd/leaves/{id}/delete", hrd::delete_leave);
        route
            .post("/hrd/disciplinary", hrd::store_disciplinary)
            .middleware(LimitUploads::megabytes(6));
        route.post("/hrd/disciplinary/{id}/revoke", hrd::revoke_disciplinary);
        route.post("/hrd/disciplinary/{id}/delete", hrd::delete_disciplinary);
        route.post("/hrd/trainings", hrd::store_training);
        route.post("/hrd/trainings/{id}/delete", hrd::delete_training);
        route.get("/hrd/fingerprint-template", hrd::download_fingerprint_template);
        route.get("/hrd/leaves/{id}/document", hrd::download_leave_document);
        route.get("/hrd/disciplinary/{id}/document", hrd::download_disciplinary_document);
        route
            .post("/hrd/import-fingerprint", hrd::import_fingerprint)
            .middleware((LimitUploads::megabytes(25), Timeout::after(10.minutes())));
        route
            .post("/hrd/import-absence-excel/preview", hrd::preview_absence_excel)
            .middleware((LimitUploads::megabytes(20), Timeout::after(10.minutes())));
        route
            .post("/hrd/import-absence-excel", hrd::import_absence_excel)
            .middleware((LimitUploads::megabytes(20), Timeout::after(10.minutes())));
        route.post("/logout", auth::destroy);
    });

    route
        .fallback(async || laravel::abort(404))
        .without_middleware::<PreventRequestForgery>();
}
