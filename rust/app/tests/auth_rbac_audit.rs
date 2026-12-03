use app::audit;
use app::models::User;
use app::models::user::SPATIE_USER_MODEL_TYPE;
use laravel::db;
use laravel::model::create;
use laravel::testing::prelude::*;

#[laravel::test]
async fn login_page_renders_and_rejects_invalid_or_inactive_accounts(app: Application) -> laravel::Result<()> {
    app.get("/login")
        .await
        .assert_ok()
        .assert_inertia()
        .component("Auth/Login");

    let active_user = create!(User {
        name: "HRD Admin",
        email: Some("hrd@ptyhs.com".to_string()),
        username: Some("YHS10001".to_string()),
        is_active: true,
        password: "secret-password",
    })
    .await?;

    let inactive_user = create!(User {
        name: "Resigned Staff",
        email: Some("resigned@ptyhs.com".to_string()),
        username: Some("YHS10002".to_string()),
        is_active: false,
        password: "secret-password",
    })
    .await?;

    // Wrong password rejected
    app.post("/login")
        .form([
            ("login", active_user.email.as_deref().unwrap()),
            ("password", "wrong-pass"),
        ])
        .await
        .assert_invalid(&["login"]);

    // Inactive user rejected even with right password
    app.post("/login")
        .form([
            ("login", inactive_user.email.as_deref().unwrap()),
            ("password", "secret-password"),
        ])
        .await
        .assert_invalid(&["login"]);

    Ok(())
}

#[laravel::test]
async fn users_can_login_with_email_or_nik_karyawan_never_ktp_and_logout_with_audit_logs(
    app: Application,
) -> laravel::Result<()> {
    // Seed an employee linked to a shop-floor user with NO email
    db::query!(
        "INSERT INTO employees (id, employee_code, nik, full_name, gender, join_date, department_id, position_id, employment_type, work_location_id, employment_status)
         VALUES (501, 'YHS15348', '3202119999990001', 'Dimas Arya Putra', 'L', '2025-01-01', 1, 1, 'pkwt', 1, 'active')"
    )
    .insert()
    .await?;

    let op_user = create!(User {
        name: "Dimas Arya Putra",
        email: None::<String>,
        username: None::<String>,
        employee_id: Some(501),
        is_active: true,
        password: "operator-secret",
    })
    .await?;

    // ADR-005: KTP `employees.nik` must NEVER resolve a user!
    app.post("/login")
        .form([("login", "3202119999990001"), ("password", "operator-secret")])
        .await
        .assert_invalid(&["login"]);

    // NIK Karyawan `employees.employee_code` (case-insensitive) logs in cleanly
    app.post("/login")
        .form([("login", "yhs15348"), ("password", "operator-secret")])
        .await
        .assert_redirect_to("/dashboard");

    // Dashboard renders with authenticated user shared props
    app.get("/dashboard")
        .acting_as(&op_user)
        .await
        .assert_ok()
        .assert_inertia()
        .component("Dashboard");

    // Audit log recorded for user_login & last_login_at populated
    app.assert_database_has(
        "audit_logs",
        json!({
            "user_id": op_user.id,
            "action": "user_login",
            "auditable_type": SPATIE_USER_MODEL_TYPE,
            "auditable_id": op_user.id,
        }),
    )
    .await;

    let refreshed = User::query().find(op_user.id).await?.unwrap();
    assert!(refreshed.last_login_at.is_some());

    // Logout clears session & writes user_logout audit log
    app.post("/logout")
        .acting_as(&op_user)
        .await
        .assert_redirect_to("/login");

    app.assert_database_has(
        "audit_logs",
        json!({
            "user_id": op_user.id,
            "action": "user_logout",
            "auditable_id": op_user.id,
        }),
    )
    .await;

    Ok(())
}

#[laravel::test]
async fn spatie_rbac_roles_permissions_super_admin_and_audit_writer_work(app: Application) -> laravel::Result<()> {
    let super_admin = User::factory().create().await?;
    let hrd_admin = User::factory().create().await?;
    let operator = User::factory().create().await?;

    let model_type = SPATIE_USER_MODEL_TYPE;
    db::query!("INSERT INTO roles (id, name, guard_name) VALUES (1, 'Super Admin', 'web'), (2, 'HRD Admin', 'web'), (3, 'Employee', 'web')")
        .insert()
        .await?;
    db::query!("INSERT INTO permissions (id, name, guard_name) VALUES (10, 'hrd.view', 'web'), (11, 'hrd.manage', 'web'), (12, 'settings.manage', 'web')")
        .insert()
        .await?;
    db::query!("INSERT INTO role_has_permissions (permission_id, role_id) VALUES (10, 2), (11, 2)")
        .insert()
        .await?;

    let sa_id = super_admin.id;
    let hrd_id = hrd_admin.id;
    let op_id = operator.id;
    db::query!(
        "INSERT INTO model_has_roles (role_id, model_type, model_id)
         VALUES (1, {model_type}, {sa_id}), (2, {model_type}, {hrd_id}), (3, {model_type}, {op_id})"
    )
    .insert()
    .await?;

    // Super Admin bypasses all permission checks
    assert!(super_admin.can("settings.manage").await?);
    assert!(super_admin.can("any.future.permission").await?);

    // HRD Admin has role-inherited hrd.view & hrd.manage, but NOT settings.manage
    assert!(hrd_admin.can("hrd.view").await?);
    assert!(hrd_admin.can("hrd.manage").await?);
    assert!(!hrd_admin.can("settings.manage").await?);
    assert!(hrd_admin.require_permission("settings.manage").await.is_err());

    // Employee role is self-service only
    assert!(operator.is_self_service_only().await?);
    assert!(!hrd_admin.is_self_service_only().await?);

    // Direct permission grant works too
    db::query!(
        "INSERT INTO model_has_permissions (permission_id, model_type, model_id)
         VALUES (12, {model_type}, {hrd_id})"
    )
    .insert()
    .await?;
    assert!(hrd_admin.can("settings.manage").await?);

    // Audit writer stores jsonb payloads cleanly
    let old_val = json!({ "status": "unexcused_absent" });
    let new_val = json!({ "status": "sick_verified" });
    audit::record(
        Some(hrd_admin.id),
        "hrd_attendance_updated",
        r"App\Modules\Hrd\Models\AttendanceRecord",
        Some(99),
        Some(&old_val),
        Some(&new_val),
        Some("Test audit"),
        None,
        None,
    )
    .await?;

    app.assert_database_has(
        "audit_logs",
        json!({
            "user_id": hrd_admin.id,
            "action": "hrd_attendance_updated",
            "auditable_id": 99,
        }),
    )
    .await;

    Ok(())
}

#[laravel::test]
async fn php_laravel_2y_bcrypt_hashes_login_end_to_end(app: Application) -> laravel::Result<()> {
    // Standard PHP `password_hash('password', PASSWORD_BCRYPT)` ($2y$ prefix used by Laravel PHP)
    let php_hash = "$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi";
    db::query!(
        "INSERT INTO users (name, email, username, is_active, must_change_password, password)
         VALUES ('PHP Legacy User', 'legacy@ptyhs.com', 'YHS00001', true, false, {php_hash})"
    )
    .insert()
    .await?;

    app.post("/login")
        .form([("login", "legacy@ptyhs.com"), ("password", "wrong")])
        .await
        .assert_invalid(&["login"]);

    app.post("/login")
        .form([("login", "legacy@ptyhs.com"), ("password", "password")])
        .await
        .assert_redirect_to("/dashboard");

    Ok(())
}
