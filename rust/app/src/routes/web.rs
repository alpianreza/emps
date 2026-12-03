use laravel::auth::{Authenticate, RedirectIfAuthenticated};
use laravel::http::middleware::{LimitUploads, PreventRequestForgery};
use laravel::prelude::*;

use crate::http::handlers::{auth, dashboard, hrd};

pub fn routes(route: &mut Router) {
    route.middleware(RedirectIfAuthenticated).group(|route| {
        route.get("/login", auth::create);
        route.post("/login", auth::store);
    });

    route.middleware(Authenticate).group(|route| {
        route.get("/", async || Redirect::to("/dashboard"));
        route.get("/dashboard", dashboard::show);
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
