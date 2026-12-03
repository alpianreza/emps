use laravel::db;
use laravel::prelude::Request;
use serde_json::Value;

/// Append an immutable governance audit log row into `audit_logs`,
/// compatible with PHP's `AuditLogService::record`.
#[allow(clippy::too_many_arguments)]
pub async fn record(
    user_id: Option<i64>,
    action: &str,
    auditable_type: &str,
    auditable_id: Option<i64>,
    old_values: Option<&Value>,
    new_values: Option<&Value>,
    reason: Option<&str>,
    approval_reference: Option<&str>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let old_json = old_values.map(Value::to_string);
    let new_json = new_values.map(Value::to_string);
    let ip_address = request.map(|req| req.ip().to_string());
    let user_agent = request
        .and_then(|req| req.header("user-agent"))
        .map(|ua| ua.chars().take(500).collect::<String>());
    let now = laravel::now();

    db::query!(
        "INSERT INTO audit_logs
            (user_id, auditable_type, auditable_id, action, old_values, new_values, reason, approval_reference, ip_address, user_agent, created_at)
         VALUES
            ({user_id}, {auditable_type}, {auditable_id}, {action}, CAST({old_json} AS jsonb), CAST({new_json} AS jsonb), {reason}, {approval_reference}, {ip_address}, {user_agent}, {now})"
    )
    .insert()
    .await?;

    Ok(())
}
