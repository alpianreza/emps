use laravel::auth::{Authenticate, RedirectIfAuthenticated};
use laravel::http::middleware::{LimitUploads, PreventRequestForgery};
use laravel::prelude::*;

use crate::http::handlers::{auth, dashboard, employees, hrd, organization};

pub fn routes(route: &mut Router) {
    route.middleware(RedirectIfAuthenticated).group(|route| {
        route.get("/login", auth::create);
        route.post("/login", auth::store);
    });

    route.middleware(Authenticate).group(|route| {
        route.get("/", async || Redirect::to("/dashboard"));
        route.get("/dashboard", dashboard::show);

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
        route.post("/employees", employees::store);
        route.post("/employees/{id}/profile", employees::update_profile);
        route.post("/employees/{id}/movements", employees::store_movement);
        route
            .post("/employees/import-masterlist", employees::import_masterlist)
            .middleware(LimitUploads::megabytes(25));
        route.get("/employment-history", employees::history);

        // Wave 1: HRD Assessment & Log Importers
        route.get("/hrd", hrd::index);
        route
            .post("/hrd/import-fingerprint", hrd::import_fingerprint)
            .middleware(LimitUploads::megabytes(25));
        route
            .post("/hrd/import-absence-excel/preview", hrd::preview_absence_excel)
            .middleware(LimitUploads::megabytes(20));
        route
            .post("/hrd/import-absence-excel", hrd::import_absence_excel)
            .middleware(LimitUploads::megabytes(20));
        route.post("/logout", auth::destroy);
    });

    route
        .fallback(async || laravel::abort(404))
        .without_middleware::<PreventRequestForgery>();
}
