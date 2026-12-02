use laravel::config::database::{ConnectionConfig, Database};
use laravel::config::{self, Env};

#[config::section]
fn database(env: &Env) -> Database {
    let mut database = Database::from_env(env);

    let url = env
        .get::<String>("DATABASE_URL")
        .unwrap_or_else(|| "postgres://postgres@127.0.0.1:5432/epms".to_string());

    database
        .add_connection("postgres", ConnectionConfig::new(url))
        .apply_env(env);

    database
}
