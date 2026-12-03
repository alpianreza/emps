use laravel::inertia::{self, Props, props};
use laravel::prelude::*;
use serde::Serialize;

use crate::models::User;

#[derive(Serialize)]
struct SharedAuthUser {
    id: i64,
    name: String,
    email: Option<String>,
    username: Option<String>,
    employee_id: Option<i64>,
    must_change_password: bool,
    roles: Vec<String>,
    permissions: Vec<String>,
}

pub struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    async fn share(&self, request: &Request) -> laravel::Result<Props> {
        let auth_user = match request.user::<User>().await? {
            Some(user) => {
                let roles = user.roles().await?;
                let permissions = user.permissions().await?;
                Some(SharedAuthUser {
                    id: user.id,
                    name: user.name,
                    email: user.email,
                    username: user.username,
                    employee_id: user.employee_id,
                    must_change_password: user.must_change_password,
                    roles,
                    permissions,
                })
            }
            None => None,
        };

        Ok(props! {
            name => laravel::config().app.name.clone(),
            status => request.session().ok().and_then(|session| session.get::<String>("status")),
            auth => props! {
                user => auth_user,
            },
        })
    }

    fn configure(&self, config: inertia::Config) -> inertia::Config {
        config.encrypt_history(true)
    }

    fn error_page(&self) -> Option<&str> {
        Some("Error")
    }
}
