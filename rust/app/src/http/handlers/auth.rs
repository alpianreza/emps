use laravel::auth::Auth;
use laravel::db;
use laravel::hash::{self, Password};
use laravel::inertia::{self, Inertia, Page, props};
use laravel::prelude::*;
use laravel::rate_limit::{self, Limit};
use laravel::validation::{ValidRequest, invalid};
use serde_json::json;

use crate::audit;
use crate::http::handlers::dashboard;
use crate::models::user::{SPATIE_USER_MODEL_TYPE, User};

#[laravel::input]
#[validate(anyone)]
pub struct LoginInput {
    #[validate(required, max_length(150))]
    pub login: String,
    #[validate(required)]
    pub password: Password,
    #[serde(default)]
    pub remember: bool,
}

#[laravel::auth::page(login)]
pub async fn create() -> Page {
    inertia::render("Auth/Login", props! {})
}

pub async fn store(auth: Auth<User>, form: ValidRequest<LoginInput>) -> laravel::Result<Redirect> {
    let identifier = form.login.trim().to_string();
    let limit = Limit::per_minute(10);
    let throttle_key = format!("login:{}|{}", identifier.to_lowercase(), form.request().ip());

    rate_limit::check(&throttle_key, limit).await??;

    let user = User::resolve_by_identifier(&identifier).await?;

    let valid = match &user {
        Some(u) if u.is_active => hash::check(&form.password, &u.password).await,
        _ => false,
    };

    if !valid {
        rate_limit::hit(&throttle_key, limit).await?;
        invalid!(login => "NIK / Email atau kata sandi salah, atau akun sedang dinonaktifkan.");
    }

    let user = user.expect("validated user must exist");
    auth.login(&user).remember(form.remember).await?;
    rate_limit::clear(&throttle_key).await?;

    let now = laravel::now();
    let user_id = user.id;
    db::query!("UPDATE users SET last_login_at = {now} WHERE id = {user_id}")
        .update()
        .await?;

    let primary_role = user.primary_role_name().await?;
    let payload = json!({
        "identifier": identifier,
        "username": user.username,
        "email": user.email,
        "role": primary_role,
    });
    audit::record(
        Some(user.id),
        "user_login",
        SPATIE_USER_MODEL_TYPE,
        Some(user.id),
        None,
        Some(&payload),
        Some("Autentikasi berhasil ke sistem EPMS PT YoungHyun Star (Laravel Rust)"),
        None,
        Some(form.request()),
    )
    .await?;

    Ok(Redirect::intended(dashboard::show, ()))
}

pub async fn destroy(auth: Auth<User>, inertia: Inertia, request: Request) -> laravel::Result<Redirect> {
    if let Some(user) = auth.user().await? {
        audit::record(
            Some(user.id),
            "user_logout",
            SPATIE_USER_MODEL_TYPE,
            Some(user.id),
            None,
            None,
            Some("Pengguna keluar dari sesi EPMS (Laravel Rust)"),
            None,
            Some(&request),
        )
        .await?;
    }

    auth.logout().await?;
    inertia.clear_history();

    Ok(Redirect::to("/login"))
}
