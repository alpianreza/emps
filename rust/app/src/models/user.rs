use laravel::auth::{Authenticatable, RememberToken};
use laravel::db;
use laravel::hash::PasswordHash;
use laravel::model::{Faker, IntoCreate, create, factory, model};
use laravel::time::Timestamp;

/// Matches Laravel PHP's Spatie `model_type` stored in `model_has_roles` and `model_has_permissions`.
pub const SPATIE_USER_MODEL_TYPE: &str = r"App\Models\User";
pub const ROLE_SUPER_ADMIN: &str = "Super Admin";
pub const ROLE_EMPLOYEE: &str = "Employee";

#[model]
#[derive(Authenticatable)]
pub struct User {
    pub id: i64,
    pub name: String,
    pub email: Option<String>,
    pub username: Option<String>,
    pub employee_id: Option<i64>,
    #[default]
    pub is_active: bool,
    #[default]
    pub must_change_password: bool,
    pub last_login_at: Option<Timestamp>,
    pub email_verified_at: Option<Timestamp>,
    #[serde(skip)]
    pub password: PasswordHash,
    #[serde(skip)]
    pub remember_token: Option<RememberToken>,
    pub created_at: Option<Timestamp>,
    pub updated_at: Option<Timestamp>,
}

impl User {
    /// Resolve a user by Email (`@`) OR NIK Karyawan (`users.username` / `employees.employee_code`).
    /// Never matches KTP `employees.nik` (ADR-005).
    pub async fn resolve_by_identifier(identifier: &str) -> laravel::Result<Option<Self>> {
        let trimmed = identifier.trim();
        if trimmed.is_empty() {
            return Ok(None);
        }

        let user_id: Option<i64> = if trimmed.contains('@') {
            let lower = trimmed.to_lowercase();
            db::query!(
                "SELECT id FROM users
                 WHERE LOWER(email) = {lower}
                 ORDER BY is_active DESC, id ASC
                 LIMIT 1"
            )
            .scalar()
            .await?
        } else {
            let upper = trimmed.to_uppercase();
            db::query!(
                "SELECT u.id
                 FROM users u
                 LEFT JOIN employees e ON e.id = u.employee_id AND e.deleted_at IS NULL
                 WHERE UPPER(COALESCE(u.username, '')) = {upper}
                    OR UPPER(COALESCE(e.employee_code, '')) = {upper}
                 ORDER BY u.is_active DESC, u.id ASC
                 LIMIT 1"
            )
            .scalar()
            .await?
        };

        match user_id {
            Some(id) => Self::query().find(id).await,
            None => Ok(None),
        }
    }

    /// Return all Spatie role names assigned to this user.
    pub async fn roles(&self) -> laravel::Result<Vec<String>> {
        let user_id = self.id;
        let model_type = SPATIE_USER_MODEL_TYPE;
        let rows = db::query!(
            "SELECT r.name
             FROM roles r
             INNER JOIN model_has_roles mhr ON mhr.role_id = r.id
             WHERE mhr.model_id = {user_id} AND mhr.model_type = {model_type}
             ORDER BY r.id ASC"
        )
        .select()
        .await?;

        let mut names = Vec::with_capacity(rows.len());
        for row in rows {
            names.push(row.try_get::<String>("name")?);
        }
        Ok(names)
    }

    pub async fn primary_role_name(&self) -> laravel::Result<Option<String>> {
        Ok(self.roles().await?.into_iter().next())
    }

    pub async fn has_role(&self, role_name: &str) -> laravel::Result<bool> {
        let user_id = self.id;
        let model_type = SPATIE_USER_MODEL_TYPE;
        let count: i64 = db::query!(
            "SELECT COUNT(*)
             FROM roles r
             INNER JOIN model_has_roles mhr ON mhr.role_id = r.id
             WHERE mhr.model_id = {user_id}
               AND mhr.model_type = {model_type}
               AND r.name = {role_name}"
        )
        .scalar()
        .await?
        .unwrap_or(0);

        Ok(count > 0)
    }

    /// Return all effective Spatie permissions (direct + role-inherited).
    pub async fn permissions(&self) -> laravel::Result<Vec<String>> {
        let user_id = self.id;
        let model_type = SPATIE_USER_MODEL_TYPE;
        let rows = db::query!(
            "SELECT DISTINCT p.name
             FROM permissions p
             WHERE EXISTS (
                 SELECT 1 FROM model_has_permissions mhp
                 WHERE mhp.permission_id = p.id
                   AND mhp.model_id = {user_id}
                   AND mhp.model_type = {model_type}
             ) OR EXISTS (
                 SELECT 1 FROM role_has_permissions rhp
                 INNER JOIN model_has_roles mhr ON mhr.role_id = rhp.role_id
                 WHERE rhp.permission_id = p.id
                   AND mhr.model_id = {user_id}
                   AND mhr.model_type = {model_type}
             )
             ORDER BY p.name ASC"
        )
        .select()
        .await?;

        let mut names = Vec::with_capacity(rows.len());
        for row in rows {
            names.push(row.try_get::<String>("name")?);
        }
        Ok(names)
    }

    /// Check Spatie permission (Super Admin always allowed, matching PHP `Gate::before`).
    pub async fn can(&self, permission: &str) -> laravel::Result<bool> {
        if self.has_role(ROLE_SUPER_ADMIN).await? {
            return Ok(true);
        }

        let user_id = self.id;
        let model_type = SPATIE_USER_MODEL_TYPE;
        let count: i64 = db::query!(
            "SELECT COUNT(*)
             FROM permissions p
             WHERE p.name = {permission}
               AND (
                 EXISTS (
                     SELECT 1 FROM model_has_permissions mhp
                     WHERE mhp.permission_id = p.id
                       AND mhp.model_id = {user_id}
                       AND mhp.model_type = {model_type}
                 ) OR EXISTS (
                     SELECT 1 FROM role_has_permissions rhp
                     INNER JOIN model_has_roles mhr ON mhr.role_id = rhp.role_id
                     WHERE rhp.permission_id = p.id
                       AND mhr.model_id = {user_id}
                       AND mhr.model_type = {model_type}
                 )
               )"
        )
        .scalar()
        .await?
        .unwrap_or(0);

        Ok(count > 0)
    }

    /// Abort with 403 Forbidden if user lacks the required Spatie permission.
    pub async fn require_permission(&self, permission: &str) -> laravel::Result<()> {
        if !self.can(permission).await? {
            return Err(laravel::abort(403));
        }
        Ok(())
    }

    pub async fn is_self_service_only(&self) -> laravel::Result<bool> {
        let roles = self.roles().await?;
        Ok(!roles.is_empty() && roles.iter().all(|r| r == ROLE_EMPLOYEE))
    }
}

#[factory(User)]
pub struct UserFactory;

impl UserFactory {
    fn definition(fake: &mut Faker) -> impl IntoCreate<User> {
        create!(User {
            name: fake.name(),
            email: Some(fake.unique().email()),
            username: None::<String>,
            employee_id: None::<i64>,
            is_active: true,
            must_change_password: false,
            email_verified_at: Some(laravel::now()),
            password: "password",
        })
    }

    pub fn inactive(self) -> Self {
        self.state(|user, _| user.is_active(false))
    }
}
