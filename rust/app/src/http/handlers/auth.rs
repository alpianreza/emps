use laravel::auth::{Auth, Authenticated};
use laravel::db;
use laravel::hash::{self, Password};
use laravel::inertia::{self, Inertia, Page, props};
use laravel::prelude::*;
use laravel::rate_limit::{self, Limit};
use laravel::validation::{ValidRequest, invalid};
use serde_json::json;

use crate::audit;
use crate::employee;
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

#[laravel::input]
#[validate(authenticated)]
pub struct ChangePasswordInput {
    #[validate(required)]
    pub current_password: Password,
    #[validate(required, min_length(8))]
    pub new_password: Password,
    #[validate(required)]
    pub new_password_confirmation: Password,
}

#[laravel::auth::page(login)]
pub async fn create() -> Page {
    inertia::render("Auth/Login", props! {})
}

pub async fn store(auth: Auth<User>, form: ValidRequest<LoginInput>) -> laravel::Result<Redirect> {
    let identifier = form.login.trim().to_string();
    let limit = Limit::per_minute(10);
    let ip_limit = Limit::per_minute(40);
    let client_ip = form.request().ip();
    let throttle_key = format!("login:{}|{}", identifier.to_lowercase(), client_ip);
    let ip_throttle_key = format!("login_ip:{client_ip}");

    rate_limit::check(&ip_throttle_key, ip_limit).await??;
    rate_limit::check(&throttle_key, limit).await??;

    let user = User::resolve_by_identifier(&identifier).await?;

    let valid = match &user {
        Some(u) if u.is_active => hash::check(&form.password, &u.password).await,
        _ => false,
    };

    if !valid {
        rate_limit::hit(&throttle_key, limit).await?;
        rate_limit::hit(&ip_throttle_key, ip_limit).await?;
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

    if user.must_change_password {
        return Ok(Redirect::to("/change-password"));
    }

    if user.is_self_service_only().await? {
        return Ok(Redirect::to("/my-profile"));
    }

    Ok(Redirect::intended(dashboard::show, ()))
}

pub async fn home(Authenticated(user): Authenticated<User>) -> laravel::Result<Redirect> {
    if user.is_self_service_only().await? {
        Ok(Redirect::to("/my-profile"))
    } else {
        Ok(Redirect::to("/dashboard"))
    }
}

pub async fn show_change_password() -> Page {
    inertia::render("Auth/ChangePassword", props! {})
}

pub async fn update_password(Authenticated(user): Authenticated<User>, request: Request) -> laravel::Result<Redirect> {
    let form: ChangePasswordInput = request.validate().await?;
    if form.new_password.as_str() != form.new_password_confirmation.as_str() {
        invalid!(new_password_confirmation => "Konfirmasi kata sandi baru tidak cocok.");
    }
    employee::change_own_password(
        &user,
        form.current_password.as_str(),
        form.new_password.as_str(),
        Some(&request),
    )
    .await?;

    inertia::flash("toast", "Kata sandi Anda berhasil diperbarui.")?;
    Ok(Redirect::back())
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
