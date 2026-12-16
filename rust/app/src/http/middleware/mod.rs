mod handle_inertia_requests;

use laravel::http::{IntoResponse, Next, middleware};
use laravel::prelude::*;

use crate::models::User;

pub use handle_inertia_requests::HandleInertiaRequests;

/// Enforce live `users.is_active` status on every authenticated request (so deactivated
/// accounts lose access immediately even if a session/remember cookie was still present)
/// and block write mutations while `must_change_password` is active.
#[middleware]
pub async fn ensure_active_user(request: Request, next: Next) -> Response {
    let path = request.uri().path().to_string();
    let is_write = !matches!(request.method().as_str(), "GET" | "HEAD" | "OPTIONS");

    if let Ok(Some(user)) = request.user::<User>().await {
        if !user.is_active {
            if let Ok(session) = request.session() {
                let _ = session.invalidate();
            }
            return Redirect::to("/login").into_response();
        }
        if user.must_change_password && is_write && path != "/change-password" && path != "/logout" {
            return Redirect::to("/change-password").into_response();
        }
    }

    next.run(request).await
}
