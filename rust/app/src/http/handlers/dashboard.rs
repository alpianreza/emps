use laravel::auth::Authenticated;
use laravel::inertia::{self, Page, props};

use crate::models::User;

#[laravel::auth::page(home)]
pub async fn show(Authenticated(user): Authenticated<User>) -> laravel::Result<Page> {
    let roles = user.roles().await?;
    let permissions = user.permissions().await?;

    Ok(inertia::render(
        "Dashboard",
        props! {
            roles => roles,
            permissionsCount => permissions.len(),
            laravelVersion => laravel::VERSION,
        },
    ))
}
