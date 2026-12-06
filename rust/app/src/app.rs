use laravel::foundation::ApplicationBuilder;
use laravel::{Application, inertia, model};

use crate::console::import_masterlist::ImportMasterlistCommand;
use crate::http::middleware::{HandleInertiaRequests, example_middleware};
use crate::models::User;
use crate::routes;

pub fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_migrations(laravel::db::migrations!("database/migrations"))
        .with_schema(laravel::db::schema!("database/schema"))
        .with_commands(|commands, _| {
            commands.add::<ImportMasterlistCommand>();
        })
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
        })
        .with_routing(|routing, _| {
            routing
                .web(routes::web::routes)
                .api(routes::api::routes)
                .channels(routes::channels::routes)
                .health("/up");
        })
        .with_middleware(|middleware, config| {
            let trusted_raw = std::env::var("TRUSTED_HOSTS").ok().or_else(|| {
                std::fs::read_to_string(".env").ok().and_then(|contents| {
                    contents.lines().find_map(|line| {
                        let trimmed = line.trim();
                        trimmed
                            .strip_prefix("TRUSTED_HOSTS=")
                            .map(|val| val.trim().trim_matches('"').trim_matches('\'').to_string())
                    })
                })
            });
            let trusted = trusted_raw
                .map(|raw| {
                    raw.split(',')
                        .map(str::trim)
                        .filter(|s| !s.is_empty())
                        .map(str::to_string)
                        .collect::<Vec<_>>()
                })
                .filter(|list| !list.is_empty());

            if let Some(hosts) = trusted {
                middleware.trust_hosts(hosts);
            } else {
                let mut hosts = vec!["127.0.0.1".to_string(), "localhost".to_string()];
                if let Some(app_host) = config
                    .app
                    .url
                    .split_once("://")
                    .map_or(config.app.url.as_str(), |(_, rest)| rest)
                    .split(['/', '?', '#'])
                    .next()
                    .and_then(|auth| auth.split(':').next())
                    .filter(|h| !h.is_empty())
                {
                    hosts.push(app_host.to_string());
                }
                middleware.trust_hosts(hosts);
            }

            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests))
                    .append(example_middleware);
            });
        })
}

pub fn create() -> Application {
    configure().create()
}
