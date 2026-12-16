pub mod anomalies;

use std::collections::HashSet;

use chrono::NaiveDate;
use laravel::db;
use laravel::prelude::Request;
use laravel::storage;
use laravel::validation::invalid;
use serde::Serialize;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};

use crate::audit;
use crate::kpi;
use crate::models::{ROLE_SUPER_ADMIN, SPATIE_USER_MODEL_TYPE, User};

const ROLE_HRD_MANAGER: &str = "HRD Manager";
const ROLE_MANAGEMENT: &str = "Management";

const AUDITABLE_SETTING: &str = r"App\Modules\Governance\Models\SystemSetting";
const AUDITABLE_USER: &str = r"App\Models\User";
const AUDITABLE_PERIOD: &str = r"App\Modules\Scoring\Models\AssessmentPeriod";
const AUDITABLE_CORRECTION: &str = r"App\Modules\Governance\Models\CorrectionRequest";

pub const ALLOWED_ROLES: [&str; 11] = [
    "Super Admin",
    "HRD Admin",
    "HRD Manager",
    "Production Admin",
    "Supervisor",
    "QC Admin",
    "IE Admin",
    "HSE Officer",
    "5S Auditor",
    "Management",
    "Employee",
];

#[derive(Clone, Debug, Serialize)]
pub struct SystemSettingsValues {
    pub company_name: String,
    pub company_code: String,
    pub company_email_domain: String,
    pub historical_weight_latest_12m: i32,
    pub historical_weight_prev_12m: i32,
    pub historical_weight_earlier: i32,
    pub min_tenure_months_for_kartap: i32,
    pub contract_expiry_warning_days: i32,
    pub require_complete_data_for_kartap: bool,
    pub enable_smv_module: bool,
}

impl Default for SystemSettingsValues {
    fn default() -> Self {
        Self {
            company_name: "PT YoungHyun Star".to_string(),
            company_code: "YHS".to_string(),
            company_email_domain: "ptyhs.com".to_string(),
            historical_weight_latest_12m: 50,
            historical_weight_prev_12m: 30,
            historical_weight_earlier: 20,
            min_tenure_months_for_kartap: 24,
            contract_expiry_warning_days: 60,
            require_complete_data_for_kartap: true,
            enable_smv_module: false,
        }
    }
}

pub async fn is_smv_enabled() -> laravel::Result<bool> {
    let val: Option<String> = db::query!("SELECT value FROM system_settings WHERE key = 'enable_smv_module' LIMIT 1")
        .scalar()
        .await?;
    Ok(val.as_deref().is_some_and(parse_bool))
}

pub async fn load_settings() -> laravel::Result<SystemSettingsValues> {
    let rows = db::query!("SELECT key, value FROM system_settings").select().await?;

    let mut s = SystemSettingsValues::default();
    for row in rows {
        let key: String = row.try_get("key")?;
        let val: String = row.try_get::<Option<String>>("value")?.unwrap_or_default();
        match key.as_str() {
            "company_name" if !val.trim().is_empty() => s.company_name = val,
            "company_code" if !val.trim().is_empty() => s.company_code = val,
            "company_email_domain" if !val.trim().is_empty() => s.company_email_domain = val,
            "historical_weight_latest_12m" => {
                if let Ok(n) = val.parse::<i32>() {
                    s.historical_weight_latest_12m = n;
                }
            }
            "historical_weight_prev_12m" => {
                if let Ok(n) = val.parse::<i32>() {
                    s.historical_weight_prev_12m = n;
                }
            }
            "historical_weight_earlier" => {
                if let Ok(n) = val.parse::<i32>() {
                    s.historical_weight_earlier = n;
                }
            }
            "min_tenure_months_for_kartap" => {
                if let Ok(n) = val.parse::<i32>() {
                    s.min_tenure_months_for_kartap = n;
                }
            }
            "contract_expiry_warning_days" => {
                if let Ok(n) = val.parse::<i32>() {
                    s.contract_expiry_warning_days = n;
                }
            }
            "require_complete_data_for_kartap" => s.require_complete_data_for_kartap = parse_bool(&val),
            "enable_smv_module" => s.enable_smv_module = parse_bool(&val),
            _ => {}
        }
    }
    Ok(s)
}

pub async fn update_settings(
    next: &SystemSettingsValues,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let weight_sum =
        next.historical_weight_latest_12m + next.historical_weight_prev_12m + next.historical_weight_earlier;
    if weight_sum != 100 {
        invalid!(
            historical_weight_latest_12m => "Total bobot historis multi-tahun (12 bln terakhir + 12 bln sebelumnya + lebih awal) wajib tepat 100%."
        );
    }

    let entries: [(&str, &str, String, &str, &str); 10] = [
        (
            "company",
            "company_name",
            next.company_name.trim().to_string(),
            "string",
            "Nama resmi perusahaan pada laporan dan header",
        ),
        (
            "company",
            "company_code",
            next.company_code.trim().to_uppercase(),
            "string",
            "Kode perusahaan untuk NIK karyawan dan penomoran dokumen",
        ),
        (
            "company",
            "company_email_domain",
            next.company_email_domain.trim().to_lowercase(),
            "string",
            "Domain resmi alamat email perusahaan",
        ),
        (
            "assessment",
            "historical_weight_latest_12m",
            next.historical_weight_latest_12m.to_string(),
            "integer",
            "Bobot historis 12 bulan terakhir (%)",
        ),
        (
            "assessment",
            "historical_weight_prev_12m",
            next.historical_weight_prev_12m.to_string(),
            "integer",
            "Bobot historis 12 bulan sebelumnya (%)",
        ),
        (
            "assessment",
            "historical_weight_earlier",
            next.historical_weight_earlier.to_string(),
            "integer",
            "Bobot historis periode lebih awal (%)",
        ),
        (
            "permanent_employment",
            "min_tenure_months_for_kartap",
            next.min_tenure_months_for_kartap.to_string(),
            "integer",
            "Masa kerja minimum (bulan) untuk kelayakan rekomendasi pengangkatan karyawan tetap (PKWTT)",
        ),
        (
            "permanent_employment",
            "contract_expiry_warning_days",
            next.contract_expiry_warning_days.to_string(),
            "integer",
            "Ambang hari peringatan kontrak PKWT mendekati berakhir",
        ),
        (
            "governance",
            "require_complete_data_for_kartap",
            if next.require_complete_data_for_kartap {
                "true".to_string()
            } else {
                "false".to_string()
            },
            "boolean",
            "Blokir rekomendasi pengangkatan karyawan tetap apabila data sumber wajib belum lengkap",
        ),
        (
            "assessment",
            "enable_smv_module",
            if next.enable_smv_module {
                "true".to_string()
            } else {
                "false".to_string()
            },
            "boolean",
            "Aktifkan modul SMV (Standard Minute Value) & input produksi per operator; nonaktifkan untuk mode Penilaian per Line (Non-SMV)",
        ),
    ];

    let entries_owned: Vec<(String, String, String, String, String)> = entries
        .into_iter()
        .map(|(g, k, v, t, d)| (g.to_string(), k.to_string(), v, t.to_string(), d.to_string()))
        .collect();

    let (old_snap, new_snap, smv_changed) = db::transaction(async move |tx| {
        let mut old_snap = serde_json::Map::new();
        let mut new_snap = serde_json::Map::new();
        let mut smv_changed = false;

        for (group, key, new_val, vtype, desc) in entries_owned {
            let existing = db::query!(tx, "SELECT value FROM system_settings WHERE key = {key} LIMIT 1")
                .select_one()
                .await?;

            let old_val = match existing {
                Some(row) => {
                    let ov: Option<String> = row.try_get("value")?;
                    if ov.as_deref() == Some(new_val.as_str()) {
                        continue;
                    }
                    db::query!(
                        tx,
                        "UPDATE system_settings SET value = {new_val}, updated_by = {actor_id}, updated_at = NOW() WHERE key = {key}"
                    )
                    .update()
                    .await?;
                    ov.unwrap_or_default()
                }
                None => {
                    db::query!(
                        tx,
                        "INSERT INTO system_settings (\"group\", key, value, value_type, description, updated_by, created_at, updated_at)
                         VALUES ({group}, {key}, {new_val}, {vtype}, {desc}, {actor_id}, NOW(), NOW())"
                    )
                    .insert()
                    .await?;
                    String::new()
                }
            };

            if key == "enable_smv_module" {
                smv_changed = true;
            }
            old_snap.insert(key.clone(), json!(old_val));
            new_snap.insert(key, json!(new_val));
        }

        Ok((old_snap, new_snap, smv_changed))
    })
    .await?;

    if !new_snap.is_empty() {
        let old_v = Value::Object(old_snap);
        let new_v = Value::Object(new_snap);
        audit::record(
            actor_id,
            "settings.updated",
            AUDITABLE_SETTING,
            None,
            Some(&old_v),
            Some(&new_v),
            Some(reason.trim()),
            None,
            request,
        )
        .await?;
    }

    if smv_changed {
        let open_start: Option<String> = db::query!(
            "SELECT TO_CHAR(start_date, 'YYYY-MM-DD')
             FROM assessment_periods
             WHERE status <> 'locked'
             ORDER BY start_date ASC
             LIMIT 1"
        )
        .scalar()
        .await?;
        let eff_date = open_start
            .as_deref()
            .and_then(|s| NaiveDate::parse_from_str(s, "%Y-%m-%d").ok())
            .unwrap_or_else(|| chrono::Local::now().date_naive());
        kpi::sync_simplified_profiles(next.enable_smv_module, eff_date, actor_id, request).await?;
    }

    Ok(())
}

pub async fn update_user_access(
    target_user_id: i64,
    role_name: &str,
    is_active: bool,
    reason: &str,
    actor_id: i64,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if !ALLOWED_ROLES.contains(&role_name) {
        invalid!(role_name => "Peran RBAC tidak valid.");
    }

    if target_user_id == actor_id && (!is_active || role_name != ROLE_SUPER_ADMIN) {
        invalid!(is_active => "Anda tidak dapat menonaktifkan akun sendiri atau mencabut peran Super Admin Anda sendiri.");
    }

    let target = User::query()
        .find(target_user_id)
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let current_roles = target.roles().await?;
    let old_role = current_roles.first().cloned().unwrap_or_default();
    let old_active = target.is_active;
    let target_is_super_admin = target.has_role(ROLE_SUPER_ADMIN).await?;

    // Prevent privilege escalation: only Super Admin may assign Super Admin or modify a Super Admin account.
    if role_name == ROLE_SUPER_ADMIN || target_is_super_admin {
        let actor_is_super_admin: i64 = db::query!(
            "SELECT COUNT(*)
             FROM model_has_roles mhr
             INNER JOIN roles r ON r.id = mhr.role_id
             WHERE mhr.model_id = {actor_id}
               AND mhr.model_type = {SPATIE_USER_MODEL_TYPE}
               AND r.name = {ROLE_SUPER_ADMIN}"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if actor_is_super_admin == 0 {
            invalid!(role_name => "Hanya Super Admin yang dapat menetapkan atau mengubah akun dengan peran Super Admin.");
        }
    }

    if target_is_super_admin && (!is_active || role_name != ROLE_SUPER_ADMIN) {
        let model_type = SPATIE_USER_MODEL_TYPE;
        let other_admins: i64 = db::query!(
            "SELECT COUNT(DISTINCT u.id)
             FROM users u
             INNER JOIN model_has_roles mhr ON mhr.model_id = u.id AND mhr.model_type = {model_type}
             INNER JOIN roles r ON r.id = mhr.role_id
             WHERE r.name = 'Super Admin' AND u.is_active = true AND u.id <> {target_user_id}"
        )
        .scalar()
        .await?
        .unwrap_or(0);

        if other_admins == 0 {
            invalid!(role_name => "Minimal harus tersisa satu akun Super Admin aktif pada sistem.");
        }
    }

    let role_row = db::query!("SELECT id FROM roles WHERE name = {role_name} LIMIT 1")
        .select_one()
        .await?;
    let role_id: i64 = match role_row {
        Some(r) => r.try_get("id")?,
        None => {
            let ins = db::query!(
                "INSERT INTO roles (name, guard_name, created_at, updated_at)
                 VALUES ({role_name}, 'web', NOW(), NOW())
                 RETURNING id"
            )
            .select_one()
            .await?
            .expect("role id");
            ins.try_get("id")?
        }
    };

    let model_type = SPATIE_USER_MODEL_TYPE;
    db::transaction(async move |tx| {
        db::query!(
            tx,
            "UPDATE users
             SET is_active = {is_active},
                 remember_token = CASE WHEN {is_active} THEN remember_token ELSE NULL END,
                 updated_at = NOW()
             WHERE id = {target_user_id}"
        )
        .update()
        .await?;

        if !is_active {
            let has_sessions: i64 = db::query!(
                tx,
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = current_schema() AND table_name = 'sessions'"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if has_sessions > 0 {
                db::query!(tx, "DELETE FROM sessions WHERE user_id = {target_user_id}")
                    .delete()
                    .await?;
            }
        }

        db::query!(
            tx,
            "DELETE FROM model_has_roles WHERE model_id = {target_user_id} AND model_type = {model_type}"
        )
        .delete()
        .await?;

        db::query!(
            tx,
            "INSERT INTO model_has_roles (role_id, model_type, model_id)
             VALUES ({role_id}, {model_type}, {target_user_id})"
        )
        .insert()
        .await?;

        Ok(())
    })
    .await?;

    let old_v = json!({ "role": old_role, "is_active": old_active });
    let new_v = json!({ "role": role_name, "is_active": is_active });
    audit::record(
        Some(actor_id),
        "user.access_updated",
        AUDITABLE_USER,
        Some(target_user_id),
        Some(&old_v),
        Some(&new_v),
        Some(reason.trim()),
        None,
        request,
    )
    .await?;

    Ok(())
}

// =========================================================================
// Performance Periods & Operational Record Locking
// =========================================================================

pub async fn create_period(
    code: &str,
    name: &str,
    period_type: &str,
    start_date: NaiveDate,
    end_date: NaiveDate,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    if end_date < start_date {
        invalid!(end_date => "Tanggal selesai periode tidak boleh lebih awal dari tanggal mulai.");
    }
    let clean_type = match period_type.trim() {
        t @ ("monthly" | "quarterly" | "annual") => t,
        _ => invalid!(period_type => "Tipe periode harus monthly, quarterly, atau annual."),
    };
    let clean_code = code.trim().to_uppercase();
    let clean_name = name.trim().to_string();

    let dup: i64 = db::query!("SELECT COUNT(*) FROM assessment_periods WHERE UPPER(code) = {clean_code}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode periode sudah terdaftar.");
    }

    let start_str = start_date.format("%Y-%m-%d").to_string();
    let end_str = end_date.format("%Y-%m-%d").to_string();

    let row = db::query!(
        "INSERT INTO assessment_periods
            (code, name, period_type, start_date, end_date, status, created_by, created_at, updated_at)
         VALUES
            ({clean_code}, {clean_name}, {clean_type}, CAST({start_str} AS date), CAST({end_str} AS date), 'open', {actor_id}, NOW(), NOW())
         RETURNING id"
    )
    .select_one()
    .await?
    .expect("period id");
    let pid: i64 = row.try_get("id")?;

    let new_v = json!({
        "code": clean_code,
        "name": clean_name,
        "period_type": clean_type,
        "start_date": start_str,
        "end_date": end_str,
        "status": "open",
    });
    audit::record(
        actor_id,
        "scoring_period_created",
        AUDITABLE_PERIOD,
        Some(pid),
        None,
        Some(&new_v),
        Some("Pembuatan periode penilaian kinerja EPMS"),
        None,
        request,
    )
    .await?;

    Ok(pid)
}

#[allow(clippy::too_many_arguments)]
pub async fn update_period(
    period_id: i64,
    name: &str,
    period_type: &str,
    start_date: NaiveDate,
    end_date: NaiveDate,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    if end_date < start_date {
        invalid!(end_date => "Tanggal selesai periode tidak boleh lebih awal dari tanggal mulai.");
    }
    let clean_type = match period_type.trim() {
        t @ ("monthly" | "quarterly" | "annual") => t,
        _ => invalid!(period_type => "Tipe periode harus monthly, quarterly, atau annual."),
    };
    let clean_name = name.trim().to_string();
    if clean_name.is_empty() {
        invalid!(name => "Nama periode wajib diisi.");
    }

    let row = db::query!(
        "SELECT code, name, period_type, status,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
         FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let status: String = row.try_get("status")?;
    if status == "locked" {
        invalid!(period => "Periode berstatus terkunci tidak dapat diubah sebelum dibuka kembali secara resmi.");
    }

    let old_v = json!({
        "code": row.try_get::<String>("code")?,
        "name": row.try_get::<String>("name")?,
        "period_type": row.try_get::<String>("period_type")?,
        "start_date": row.try_get::<String>("s_date")?,
        "end_date": row.try_get::<String>("e_date")?,
    });

    let start_str = start_date.format("%Y-%m-%d").to_string();
    let end_str = end_date.format("%Y-%m-%d").to_string();

    db::query!(
        "UPDATE assessment_periods
         SET name = {clean_name},
             period_type = {clean_type},
             start_date = CAST({start_str} AS date),
             end_date = CAST({end_str} AS date),
             updated_at = NOW()
         WHERE id = {period_id}"
    )
    .update()
    .await?;

    let new_v = json!({
        "name": clean_name,
        "period_type": clean_type,
        "start_date": start_str,
        "end_date": end_str,
    });
    audit::record(
        actor_id,
        "scoring_period_updated",
        AUDITABLE_PERIOD,
        Some(period_id),
        Some(&old_v),
        Some(&new_v),
        Some("Pembaruan metadata periode penilaian EPMS"),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub async fn delete_period(period_id: i64, actor_id: Option<i64>, request: Option<&Request>) -> laravel::Result<()> {
    let row = db::query!(
        "SELECT code, name, status,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
         FROM assessment_periods WHERE id = {period_id} LIMIT 1"
    )
    .select_one()
    .await?
    .ok_or_else(|| laravel::abort(404))?;

    let status: String = row.try_get("status")?;
    if status == "locked" {
        invalid!(period => "Periode terkunci tidak dapat dihapus.");
    }

    let snap_cnt: i64 =
        db::query!("SELECT COUNT(*) FROM assessment_snapshots WHERE assessment_period_id = {period_id}")
            .scalar()
            .await?
            .unwrap_or(0);
    let res_cnt: i64 = db::query!("SELECT COUNT(*) FROM assessment_results WHERE assessment_period_id = {period_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if snap_cnt > 0 || res_cnt > 0 {
        invalid!(
            period => "Periode ini sudah memiliki hasil/snapshot penilaian immutable sehingga tidak dapat dihapus. Gunakan fitur Ubah untuk memperbaiki nama/tanggal, atau Jalankan Mesin Skor untuk menghitung ulang."
        );
    }

    let rec_cnt: i64 =
        db::query!("SELECT COUNT(*) FROM kartap_recommendations WHERE assessment_period_id = {period_id}")
            .scalar()
            .await?
            .unwrap_or(0);
    let cor_cnt: i64 = db::query!("SELECT COUNT(*) FROM correction_requests WHERE assessment_period_id = {period_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if rec_cnt > 0 || cor_cnt > 0 {
        invalid!(
            period => "Periode ini sudah terhubung dengan rekomendasi PKWTT atau koreksi data sehingga tidak dapat dihapus."
        );
    }

    let old_v = json!({
        "code": row.try_get::<String>("code")?,
        "name": row.try_get::<String>("name")?,
        "status": status,
        "start_date": row.try_get::<String>("s_date")?,
        "end_date": row.try_get::<String>("e_date")?,
    });

    db::query!("DELETE FROM anomaly_alerts WHERE assessment_period_id = {period_id}")
        .delete()
        .await?;
    db::query!("DELETE FROM assessment_periods WHERE id = {period_id}")
        .delete()
        .await?;

    audit::record(
        actor_id,
        "scoring_period_deleted",
        AUDITABLE_PERIOD,
        Some(period_id),
        Some(&old_v),
        None,
        Some("Penghapusan periode penilaian kosong"),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub async fn lock_period(
    period_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let clean_reason = reason.trim().to_string();
    let reason_tx = clean_reason.clone();

    let old_status = db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "SELECT status, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date, TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
             FROM assessment_periods WHERE id = {period_id} FOR UPDATE"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let status: String = row.try_get("status")?;
        if status == "locked" {
            invalid!(period => "Periode penilaian sudah dalam status terkunci.");
        }

        let results_cnt: i64 =
            db::query!(tx, "SELECT COUNT(*) FROM assessment_results WHERE assessment_period_id = {period_id}")
                .scalar()
                .await?
                .unwrap_or(0);
        if results_cnt == 0 {
            invalid!(period => "Jalankan kalkulasi otomatis terlebih dahulu sebelum mengunci periode penilaian.");
        }

        let start_str: String = row.try_get("s_date")?;
        let end_str: String = row.try_get("e_date")?;

        db::query!(
            tx,
            "UPDATE assessment_periods
             SET status = 'locked', locked_at = NOW(), locked_by = {actor_id}, lock_reason = {reason_tx}, updated_at = NOW()
             WHERE id = {period_id}"
        )
        .update()
        .await?;

        set_operational_records_lock_tx(tx, period_id, &start_str, &end_str, true).await?;
        Ok(status)
    })
    .await?;

    let old_v = json!({ "status": old_status });
    let new_v = json!({ "status": "locked", "lock_reason": clean_reason });
    audit::record(
        actor_id,
        "scoring_period_locked",
        AUDITABLE_PERIOD,
        Some(period_id),
        Some(&old_v),
        Some(&new_v),
        Some(&clean_reason),
        None,
        request,
    )
    .await?;

    Ok(())
}

pub async fn unlock_period(
    period_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<()> {
    let clean_reason = reason.trim().to_string();
    let reason_tx = clean_reason.clone();

    db::transaction(async move |tx| {
        let row = db::query!(
            tx,
            "SELECT status, TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date, TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
             FROM assessment_periods WHERE id = {period_id} FOR UPDATE"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let status: String = row.try_get("status")?;
        if status != "locked" {
            invalid!(period => "Hanya periode berstatus terkunci (Locked) yang dapat dibuka kembali.");
        }

        let start_str: String = row.try_get("s_date")?;
        let end_str: String = row.try_get("e_date")?;

        db::query!(
            tx,
            "UPDATE assessment_periods
             SET status = 'reopened', reopened_at = NOW(), reopened_by = {actor_id}, reopen_reason = {reason_tx}, updated_at = NOW()
             WHERE id = {period_id}"
        )
        .update()
        .await?;

        set_operational_records_lock_tx(tx, period_id, &start_str, &end_str, false).await?;
        Ok(())
    })
    .await?;

    let old_v = json!({ "status": "locked" });
    let new_v = json!({ "status": "reopened", "reopen_reason": clean_reason });
    audit::record(
        actor_id,
        "scoring_period_reopened",
        AUDITABLE_PERIOD,
        Some(period_id),
        Some(&old_v),
        Some(&new_v),
        Some(&clean_reason),
        None,
        request,
    )
    .await?;

    Ok(())
}

async fn set_operational_records_lock_tx(
    tx: &mut db::AnyTransaction<'_>,
    period_id: i64,
    start_str: &str,
    end_str: &str,
    locked: bool,
) -> laravel::Result<()> {
    let tbl_rows = db::query!(
        tx,
        "SELECT table_name FROM information_schema.tables
         WHERE table_schema = current_schema()
           AND table_name IN (
               'attendance_records', 'production_records', 'qc_inspections',
               'efficiency_records', 'safety_inspections', 'safety_violations',
               'five_s_audits'
           )"
    )
    .select()
    .await?;

    let mut existing: HashSet<String> = HashSet::with_capacity(tbl_rows.len());
    for r in tbl_rows {
        existing.insert(r.try_get("table_name")?);
    }

    // On unlock (`locked == false`), never unfreeze dates still covered by another locked period!
    if existing.contains("attendance_records") {
        if locked {
            db::query!(
                tx,
                "UPDATE attendance_records SET is_locked = true
                 WHERE attendance_date >= CAST({start_str} AS date) AND attendance_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE attendance_records SET is_locked = false
                 WHERE attendance_date >= CAST({start_str} AS date) AND attendance_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= attendance_records.attendance_date
                         AND ap2.end_date >= attendance_records.attendance_date
                   )"
            )
            .update()
            .await?;
        }
    }
    if existing.contains("production_records") {
        if locked {
            db::query!(
                tx,
                "UPDATE production_records SET is_locked = true
                 WHERE record_date >= CAST({start_str} AS date) AND record_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE production_records SET is_locked = false
                 WHERE record_date >= CAST({start_str} AS date) AND record_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= production_records.record_date
                         AND ap2.end_date >= production_records.record_date
                   )"
            )
            .update()
            .await?;
        }
    }
    if existing.contains("qc_inspections") {
        if locked {
            db::query!(
                tx,
                "UPDATE qc_inspections SET is_locked = true
                 WHERE inspection_date >= CAST({start_str} AS date) AND inspection_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE qc_inspections SET is_locked = false
                 WHERE inspection_date >= CAST({start_str} AS date) AND inspection_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= qc_inspections.inspection_date
                         AND ap2.end_date >= qc_inspections.inspection_date
                   )"
            )
            .update()
            .await?;
        }
    }
    if existing.contains("efficiency_records") {
        if locked {
            db::query!(
                tx,
                "UPDATE efficiency_records SET is_locked = true
                 WHERE period_date >= CAST({start_str} AS date) AND period_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE efficiency_records SET is_locked = false
                 WHERE period_date >= CAST({start_str} AS date) AND period_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= efficiency_records.period_date
                         AND ap2.end_date >= efficiency_records.period_date
                   )"
            )
            .update()
            .await?;
        }
    }
    if existing.contains("safety_inspections") {
        if locked {
            db::query!(
                tx,
                "UPDATE safety_inspections SET is_locked = true
                 WHERE inspection_date >= CAST({start_str} AS date) AND inspection_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE safety_inspections SET is_locked = false
                 WHERE inspection_date >= CAST({start_str} AS date) AND inspection_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= safety_inspections.inspection_date
                         AND ap2.end_date >= safety_inspections.inspection_date
                   )"
            )
            .update()
            .await?;
        }
    }
    if existing.contains("safety_violations") {
        if locked {
            db::query!(
                tx,
                "UPDATE safety_violations SET is_locked = true
                 WHERE violation_date >= CAST({start_str} AS date) AND violation_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE safety_violations SET is_locked = false
                 WHERE violation_date >= CAST({start_str} AS date) AND violation_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= safety_violations.violation_date
                         AND ap2.end_date >= safety_violations.violation_date
                   )"
            )
            .update()
            .await?;
        }
    }
    if existing.contains("five_s_audits") {
        if locked {
            db::query!(
                tx,
                "UPDATE five_s_audits SET is_locked = true
                 WHERE audit_date >= CAST({start_str} AS date) AND audit_date <= CAST({end_str} AS date)"
            )
            .update()
            .await?;
        } else {
            db::query!(
                tx,
                "UPDATE five_s_audits SET is_locked = false
                 WHERE audit_date >= CAST({start_str} AS date) AND audit_date <= CAST({end_str} AS date)
                   AND NOT EXISTS (
                       SELECT 1 FROM assessment_periods ap2
                       WHERE ap2.status = 'locked' AND ap2.id <> {period_id}
                         AND ap2.start_date <= five_s_audits.audit_date
                         AND ap2.end_date >= five_s_audits.audit_date
                   )"
            )
            .update()
            .await?;
        }
    }

    Ok(())
}

// =========================================================================
// Anti-Manipulation Correction Request Workflow
// =========================================================================

pub fn allowed_fields_for_table(table: &str) -> Option<&'static [&'static str]> {
    match table {
        "attendance_records" => Some(&["status", "late_minutes", "actual_work_minutes", "notes"]),
        "production_records" => Some(&[
            "actual_output",
            "rework_qty",
            "sop_compliance_flag",
            "order_completed_on_time",
            "notes",
        ]),
        "qc_inspections" => Some(&["inspection_qty", "passed_first_pass_qty", "defect_qty", "notes"]),
        "safety_violations" => Some(&["status", "verification_notes"]),
        _ => None,
    }
}

pub struct SubmitCorrectionPayload<'a> {
    pub requested_by: i64,
    pub employee_id: i64,
    pub assessment_period_id: Option<i64>,
    pub target_table: &'a str,
    pub target_record_id: i64,
    pub field_name: &'a str,
    pub field_value: &'a str,
    pub reason: &'a str,
    pub evidence_bytes: &'a [u8],
    pub evidence_filename: &'a str,
    pub evidence_mime: &'a str,
}

#[derive(Debug)]
pub struct CorrectionApprovalOutcome {
    pub request_number: String,
    pub status: &'static str,
}

pub async fn submit_correction(
    payload: SubmitCorrectionPayload<'_>,
    request: Option<&Request>,
) -> laravel::Result<(i64, String)> {
    let Some(allowed_cols) = allowed_fields_for_table(payload.target_table) else {
        invalid!(
            target_table => "Tabel target tidak diizinkan untuk permintaan koreksi. Skor akhir tidak pernah boleh dikoreksi secara langsung."
        );
    };

    if !allowed_cols.contains(&payload.field_name) {
        invalid!(proposed_changes => "Kolom target tidak masuk dalam daftar putih koreksi.");
    }

    // Verify target record exists and belongs to `employee_id`
    verify_target_ownership(payload.target_table, payload.target_record_id, payload.employee_id).await?;

    let proposed_json = build_typed_changes_json(payload.target_table, payload.field_name, payload.field_value)?;
    let proposed_str = proposed_json.to_string();

    let sha256_hex: String = Sha256::digest(payload.evidence_bytes)
        .iter()
        .map(|b| format!("{b:02x}"))
        .collect();

    let now_ym = chrono::Local::now().format("%Y-%m").to_string();
    let ext = std::path::Path::new(payload.evidence_filename)
        .extension()
        .and_then(|e| e.to_str())
        .map(|e| e.to_ascii_lowercase())
        .filter(|e| !e.is_empty() && e.chars().all(|c| c.is_ascii_alphanumeric()))
        .unwrap_or_else(|| "bin".to_string());
    let now_nanos = chrono::Local::now().timestamp_nanos_opt().unwrap_or(0);
    let stored_path = format!(
        "governance/evidence/{now_ym}/{now_nanos}-{}.{ext}",
        &sha256_hex[..16]
    );
    storage::disk("local")?
        .put(&stored_path, payload.evidence_bytes.to_vec())
        .await?;

    let target_tbl = payload.target_table.to_string();
    let target_rec_id = payload.target_record_id;
    let emp_id = payload.employee_id;
    let period_id = payload.assessment_period_id;
    let requester_id = payload.requested_by;
    let clean_reason = payload.reason.trim().to_string();
    let orig_filename = payload.evidence_filename.to_string();
    let mime_type = payload.evidence_mime.to_string();
    let file_size = payload.evidence_bytes.len() as i64;
    let sha_clone = sha256_hex.clone();
    let role_l1 = ROLE_HRD_MANAGER;
    let role_l2 = ROLE_MANAGEMENT;

    let (corr_id, req_num_ret) = db::transaction(async move |tx| {
        // Serialize COR-YYYY-MM-NNNN generation to prevent unique-key collision under concurrent submissions
        db::query!(tx, "SELECT pg_advisory_xact_lock(7421901)").select().await?;

        let prefix = format!("COR-{now_ym}-");
        let prefix_len: i32 = prefix.chars().count() as i32;
        let prefix_like = format!("{prefix}%");
        let max_seq: Option<i64> = db::query!(
            tx,
            "SELECT COALESCE(MAX(CAST(SUBSTRING(request_number FROM {prefix_len} + 1) AS bigint)), 0)
             FROM correction_requests
             WHERE request_number LIKE {prefix_like}"
        )
        .scalar()
        .await?;
        let seq = max_seq.unwrap_or(0) + 1;
        let request_number = format!("COR-{now_ym}-{seq:04}");

        let row = db::query!(
            tx,
            "INSERT INTO correction_requests
                (request_number, requested_by, employee_id, assessment_period_id, target_table, target_record_id, proposed_changes, reason, status, created_at, updated_at)
             VALUES
                ({request_number}, {requester_id}, {emp_id}, {period_id}, {target_tbl}, {target_rec_id}, CAST({proposed_str} AS jsonb), {clean_reason}, 'pending_l1', NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("correction id");
        let cid: i64 = row.try_get("id")?;

        db::query!(
            tx,
            "INSERT INTO evidence_attachments
                (attachable_type, attachable_id, file_path, original_filename, mime_type, file_size, sha256_hash, uploaded_by, created_at)
             VALUES
                ({AUDITABLE_CORRECTION}, {cid}, {stored_path}, {orig_filename}, {mime_type}, {file_size}, {sha_clone}, {requester_id}, NOW())"
        )
        .insert()
        .await?;

        db::query!(
            tx,
            "INSERT INTO approval_workflows
                (approvable_type, approvable_id, step_order, required_role, status, created_at, updated_at)
             VALUES
                ({AUDITABLE_CORRECTION}, {cid}, 1, {role_l1}, 'pending', NOW(), NOW()),
                ({AUDITABLE_CORRECTION}, {cid}, 2, {role_l2}, 'waiting', NOW(), NOW())"
        )
        .insert()
        .await?;

        Ok((cid, request_number))
    })
    .await?;

    let audit_new = json!({
        "request_number": req_num_ret,
        "target_table": payload.target_table,
        "target_record_id": payload.target_record_id,
        "proposed_changes": proposed_json,
        "evidence_sha256": sha256_hex,
    });
    audit::record(
        Some(payload.requested_by),
        "correction.submitted",
        AUDITABLE_CORRECTION,
        Some(corr_id),
        None,
        Some(&audit_new),
        Some(payload.reason.trim()),
        Some(&req_num_ret),
        request,
    )
    .await?;

    Ok((corr_id, req_num_ret))
}

pub async fn approve_correction_step(
    correction_id: i64,
    notes: &str,
    actor: &User,
    request: Option<&Request>,
) -> laravel::Result<CorrectionApprovalOutcome> {
    if !actor.can("corrections.approve").await? {
        invalid!(approval => "Anda tidak memiliki izin persetujuan permintaan koreksi.");
    }

    let is_super_admin = actor.has_role(ROLE_SUPER_ADMIN).await?;
    let actor_roles = actor.roles().await?;
    let actor_id = actor.id;
    let actor_emp_id = actor.employee_id;
    let clean_notes = notes.trim().to_string();
    let notes_tx = clean_notes.clone();

    enum TxOutcome {
        StepApproved {
            req_number: String,
            step_order: i16,
        },
        FinalApplied {
            req_number: String,
            target_table: String,
            target_record_id: i64,
            proposed_changes: Value,
            old_vals: Value,
            recalc_hash: String,
        },
    }

    let tx_outcome = db::transaction(async move |tx| {
        let corr_row = db::query!(
            tx,
            "SELECT id, request_number, requested_by, employee_id, assessment_period_id,
                    target_table, target_record_id, proposed_changes, status
             FROM correction_requests
             WHERE id = {correction_id}
             FOR UPDATE"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let req_number: String = corr_row.try_get("request_number")?;
        let requested_by: i64 = corr_row.try_get("requested_by")?;
        let employee_id: i64 = corr_row.try_get("employee_id")?;
        let period_id: Option<i64> = corr_row.try_get("assessment_period_id")?;
        let target_table: String = corr_row.try_get("target_table")?;
        let target_record_id: i64 = corr_row.try_get("target_record_id")?;
        let proposed_changes: Value = corr_row.try_get("proposed_changes")?;
        let curr_status: String = corr_row.try_get("status")?;

        if curr_status != "pending_l1" && curr_status != "pending_l2" {
            invalid!(approval => "Permintaan koreksi ini tidak berada dalam status menunggu persetujuan.");
        }

        let step_row = db::query!(
            tx,
            "SELECT id, step_order, required_role
             FROM approval_workflows
             WHERE approvable_type = {AUDITABLE_CORRECTION}
               AND approvable_id = {correction_id}
               AND status = 'pending'
             ORDER BY step_order ASC
             LIMIT 1
             FOR UPDATE"
        )
        .select_one()
        .await?;

        let Some(active_step) = step_row else {
            invalid!(approval => "Tahap persetujuan aktif tidak ditemukan.");
        };

        let active_step_id: i64 = active_step.try_get("id")?;
        let step_order: i16 = active_step.try_get("step_order")?;
        let required_role: String = active_step.try_get("required_role")?;

        if !is_super_admin && !actor_roles.iter().any(|r| r == &required_role) {
            invalid!(approval => format!("Tahap {step_order} hanya dapat disetujui oleh peran {required_role}."));
        }

        if !is_super_admin && requested_by == actor_id {
            invalid!(approval => "Pengaju koreksi tidak diizinkan menyetujui pengajuannya sendiri (pemisahan wewenang).");
        }
        if !is_super_admin && actor_emp_id == Some(employee_id) {
            invalid!(approval => "Karyawan yang datanya dikoreksi tidak diizinkan menyetujui koreksi atas dirinya sendiri.");
        }

        if !is_super_admin {
            let same_approver: i64 = db::query!(
                tx,
                "SELECT COUNT(*) FROM approval_workflows
                 WHERE approvable_type = {AUDITABLE_CORRECTION}
                   AND approvable_id = {correction_id}
                   AND step_order < {step_order}
                   AND approver_id = {actor_id}"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if same_approver > 0 {
                invalid!(approval => "Pengguna yang sama tidak boleh menyetujui lebih dari satu tahap persetujuan berjenjang.");
            }
        }

        let next_step_opt = db::query!(
            tx,
            "SELECT id FROM approval_workflows
             WHERE approvable_type = {AUDITABLE_CORRECTION}
               AND approvable_id = {correction_id}
               AND step_order > {step_order}
             ORDER BY step_order ASC
             LIMIT 1
             FOR UPDATE"
        )
        .select_one()
        .await?;

        if let Some(next_step) = next_step_opt {
            let next_step_id: i64 = next_step.try_get("id")?;
            db::query!(
                tx,
                "UPDATE approval_workflows
                 SET approver_id = {actor_id}, status = 'approved', notes = {notes_tx}, acted_at = NOW(), updated_at = NOW()
                 WHERE id = {active_step_id}"
            )
            .update()
            .await?;

            db::query!(
                tx,
                "UPDATE approval_workflows
                 SET status = 'pending', updated_at = NOW()
                 WHERE id = {next_step_id}"
            )
            .update()
            .await?;

            db::query!(
                tx,
                "UPDATE correction_requests
                 SET status = 'pending_l2', updated_at = NOW()
                 WHERE id = {correction_id}"
            )
            .update()
            .await?;

            return Ok(TxOutcome::StepApproved { req_number, step_order });
        }

        // Final Step 2 Approval: neither linked period nor target record/date may be locked!
        if let Some(pid) = period_id {
            let p_row = db::query!(tx, "SELECT code, status FROM assessment_periods WHERE id = {pid} LIMIT 1")
                .select_one()
                .await?;
            if let Some(p) = p_row {
                let p_status: String = p.try_get("status")?;
                if p_status == "locked" {
                    let p_code: String = p.try_get("code")?;
                    invalid!(approval => format!("Periode {p_code} sedang terkunci (LOCKED). Super Admin harus membuka kunci periode terlebih dahulu sebelum menerapkan koreksi final."));
                }
            }
        }

        verify_target_ownership_and_unlocked_tx(tx, &target_table, target_record_id, employee_id).await?;
        let (old_vals, recalc_hash) =
            apply_whitelisted_source_patch_tx(tx, &target_table, target_record_id, &proposed_changes).await?;

        db::query!(
            tx,
            "UPDATE approval_workflows
             SET approver_id = {actor_id}, status = 'approved', notes = {notes_tx}, acted_at = NOW(), updated_at = NOW()
             WHERE id = {active_step_id}"
        )
        .update()
        .await?;

        db::query!(
            tx,
            "UPDATE correction_requests
             SET status = 'approved_applied', applied_at = NOW(),
                 recalculated_snapshot_hash = {recalc_hash},
                 decision_notes = {notes_tx}, updated_at = NOW()
             WHERE id = {correction_id}"
        )
        .update()
        .await?;

        Ok(TxOutcome::FinalApplied {
            req_number,
            target_table,
            target_record_id,
            proposed_changes,
            old_vals,
            recalc_hash,
        })
    })
    .await?;

    match tx_outcome {
        TxOutcome::StepApproved { req_number, step_order } => {
            let old_v = json!({ "status": "pending_l1" });
            let new_v = json!({ "status": "pending_l2", "step_order": step_order });
            audit::record(
                Some(actor.id),
                "correction.step_approved",
                AUDITABLE_CORRECTION,
                Some(correction_id),
                Some(&old_v),
                Some(&new_v),
                Some(&clean_notes),
                Some(&req_number),
                request,
            )
            .await?;

            Ok(CorrectionApprovalOutcome {
                request_number: req_number,
                status: "pending_l2",
            })
        }
        TxOutcome::FinalApplied {
            req_number,
            target_table,
            target_record_id,
            proposed_changes,
            old_vals,
            recalc_hash,
        } => {
            let mut new_vals = proposed_changes.as_object().cloned().unwrap_or_default();
            new_vals.insert("recalculated_snapshot_hash".to_string(), json!(recalc_hash));
            let new_val_obj = Value::Object(new_vals);
            let reason = format!(
                "Koreksi {req_number} disetujui berjenjang dan diterapkan otomatis. Catatan: {clean_notes}"
            );
            audit::record(
                Some(actor.id),
                "correction.approved_and_applied",
                target_auditable_type(&target_table),
                Some(target_record_id),
                Some(&old_vals),
                Some(&new_val_obj),
                Some(&reason),
                Some(&req_number),
                request,
            )
            .await?;

            Ok(CorrectionApprovalOutcome {
                request_number: req_number,
                status: "approved_applied",
            })
        }
    }
}

pub async fn reject_correction_step(
    correction_id: i64,
    notes: &str,
    actor: &User,
    request: Option<&Request>,
) -> laravel::Result<String> {
    if !actor.can("corrections.approve").await? {
        invalid!(approval => "Anda tidak memiliki izin menolak permintaan koreksi.");
    }

    let is_super_admin = actor.has_role(ROLE_SUPER_ADMIN).await?;
    let actor_roles = actor.roles().await?;
    let actor_id = actor.id;
    let actor_emp_id = actor.employee_id;
    let clean_notes = notes.trim().to_string();
    let notes_tx = clean_notes.clone();

    let (req_number, old_status) = db::transaction(async move |tx| {
        let corr_row = db::query!(
            tx,
            "SELECT request_number, status, requested_by, employee_id
             FROM correction_requests WHERE id = {correction_id} FOR UPDATE"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let req_number: String = corr_row.try_get("request_number")?;
        let old_status: String = corr_row.try_get("status")?;
        let requested_by: i64 = corr_row.try_get("requested_by")?;
        let employee_id: i64 = corr_row.try_get("employee_id")?;
        if old_status != "pending_l1" && old_status != "pending_l2" {
            invalid!(approval => "Permintaan koreksi sudah selesai diproses.");
        }

        let active_step = db::query!(
            tx,
            "SELECT step_order, required_role
             FROM approval_workflows
             WHERE approvable_type = {AUDITABLE_CORRECTION}
               AND approvable_id = {correction_id}
               AND status = 'pending'
             ORDER BY step_order ASC
             LIMIT 1
             FOR UPDATE"
        )
        .select_one()
        .await?;
        let Some(active_step) = active_step else {
            invalid!(approval => "Tahap persetujuan aktif tidak ditemukan.");
        };
        let step_order: i16 = active_step.try_get("step_order")?;
        let required_role: String = active_step.try_get("required_role")?;
        if !is_super_admin && !actor_roles.iter().any(|r| r == &required_role) {
            invalid!(approval => format!("Tahap {step_order} hanya dapat ditolak oleh peran {required_role}."));
        }
        if !is_super_admin && requested_by == actor_id {
            invalid!(approval => "Pengaju koreksi tidak diizinkan menolak pengajuannya sendiri (pemisahan wewenang).");
        }
        if !is_super_admin && actor_emp_id == Some(employee_id) {
            invalid!(approval => "Karyawan yang datanya dikoreksi tidak diizinkan memproses koreksi atas dirinya sendiri.");
        }

        db::query!(
            tx,
            "UPDATE approval_workflows
             SET approver_id = {actor_id}, status = 'rejected', notes = {notes_tx}, acted_at = NOW(), updated_at = NOW()
             WHERE approvable_type = {AUDITABLE_CORRECTION}
               AND approvable_id = {correction_id}
               AND step_order = {step_order}
               AND status = 'pending'"
        )
        .update()
        .await?;

        db::query!(
            tx,
            "UPDATE correction_requests
             SET status = 'rejected', decision_notes = {notes_tx}, updated_at = NOW()
             WHERE id = {correction_id}"
        )
        .update()
        .await?;

        Ok((req_number, old_status))
    })
    .await?;

    let old_v = json!({ "status": old_status });
    let new_v = json!({ "status": "rejected" });
    audit::record(
        Some(actor.id),
        "correction.rejected",
        AUDITABLE_CORRECTION,
        Some(correction_id),
        Some(&old_v),
        Some(&new_v),
        Some(&clean_notes),
        Some(&req_number),
        request,
    )
    .await?;

    Ok(req_number)
}

async fn verify_target_ownership_and_unlocked_tx(
    tx: &mut db::AnyTransaction<'_>,
    table: &str,
    record_id: i64,
    employee_id: i64,
) -> laravel::Result<()> {
    let row = match table {
        "attendance_records" => db::query!(
            tx,
            "SELECT is_locked, TO_CHAR(attendance_date, 'YYYY-MM-DD') AS dt
             FROM attendance_records WHERE id = {record_id} AND employee_id = {employee_id} LIMIT 1"
        )
        .select_one()
        .await?,
        "production_records" => db::query!(
            tx,
            "SELECT is_locked, TO_CHAR(record_date, 'YYYY-MM-DD') AS dt
             FROM production_records WHERE id = {record_id} AND employee_id = {employee_id} LIMIT 1"
        )
        .select_one()
        .await?,
        "qc_inspections" => db::query!(
            tx,
            "SELECT is_locked, TO_CHAR(inspection_date, 'YYYY-MM-DD') AS dt
             FROM qc_inspections WHERE id = {record_id} AND employee_id = {employee_id} LIMIT 1"
        )
        .select_one()
        .await?,
        "safety_violations" => db::query!(
            tx,
            "SELECT is_locked, TO_CHAR(violation_date, 'YYYY-MM-DD') AS dt
             FROM safety_violations WHERE id = {record_id} AND employee_id = {employee_id} LIMIT 1"
        )
        .select_one()
        .await?,
        _ => None,
    };

    let Some(r) = row else {
        invalid!(target_record_id => "Data transaksi sumber tidak ditemukan atau bukan milik karyawan yang dipilih.");
    };
    let is_locked: bool = r.try_get("is_locked")?;
    let dt_str: String = r.try_get("dt")?;
    if is_locked {
        invalid!(approval => format!("Data sumber pada tanggal {dt_str} sedang terkunci (LOCKED). Buka kunci periode terkait terlebih dahulu sebelum menerapkan koreksi."));
    }
    let locked_period_code: Option<String> = db::query!(
        tx,
        "SELECT code FROM assessment_periods
         WHERE status = 'locked'
           AND start_date <= CAST({dt_str} AS date)
           AND end_date >= CAST({dt_str} AS date)
         LIMIT 1"
    )
    .scalar()
    .await?;
    if let Some(p_code) = locked_period_code {
        invalid!(approval => format!("Periode {p_code} yang mencakup tanggal {dt_str} sedang terkunci (LOCKED). Buka kunci periode terlebih dahulu."));
    }
    Ok(())
}

async fn verify_target_ownership(table: &str, record_id: i64, employee_id: i64) -> laravel::Result<()> {
    let exists_in_schema: i64 = db::query!(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = current_schema() AND table_name = {table}"
    )
    .scalar()
    .await?
    .unwrap_or(0);

    if exists_in_schema == 0 {
        invalid!(target_record_id => "Tabel sumber operasional tersebut belum diaktifkan.");
    }

    let count: i64 = match table {
        "attendance_records" => {
            db::query!("SELECT COUNT(*) FROM attendance_records WHERE id = {record_id} AND employee_id = {employee_id}")
                .scalar()
                .await?
                .unwrap_or(0)
        }
        "production_records" => {
            db::query!("SELECT COUNT(*) FROM production_records WHERE id = {record_id} AND employee_id = {employee_id}")
                .scalar()
                .await?
                .unwrap_or(0)
        }
        "qc_inspections" => {
            db::query!("SELECT COUNT(*) FROM qc_inspections WHERE id = {record_id} AND employee_id = {employee_id}")
                .scalar()
                .await?
                .unwrap_or(0)
        }
        "safety_violations" => {
            db::query!("SELECT COUNT(*) FROM safety_violations WHERE id = {record_id} AND employee_id = {employee_id}")
                .scalar()
                .await?
                .unwrap_or(0)
        }
        _ => 0,
    };

    if count == 0 {
        invalid!(target_record_id => "Data transaksi sumber tidak ditemukan atau bukan milik karyawan yang dipilih.");
    }
    Ok(())
}

async fn apply_whitelisted_source_patch_tx(
    tx: &mut db::AnyTransaction<'_>,
    table: &str,
    record_id: i64,
    proposed: &Value,
) -> laravel::Result<(Value, String)> {
    let Some(obj) = proposed.as_object() else {
        invalid!(proposed_changes => "Format perubahan usulan tidak valid.");
    };
    let (field, val) = obj.iter().next().ok_or_else(|| laravel::abort(422))?;

    let mut old_map = serde_json::Map::new();
    match table {
        "attendance_records" => {
            let cur = db::query!(
                tx,
                "SELECT status, late_minutes, actual_work_minutes, notes
                 FROM attendance_records WHERE id = {record_id} FOR UPDATE"
            )
            .select_one()
            .await?
            .ok_or_else(|| laravel::abort(404))?;

            match field.as_str() {
                "status" => {
                    let s = val.as_str().unwrap_or_default().trim();
                    if !matches!(
                        s,
                        "present" | "late" | "excused_leave" | "sick_verified" | "unexcused_absent" | "holiday" | "rest_day"
                    ) {
                        invalid!(proposed_changes => "Status absensi usulan tidak valid.");
                    }
                    old_map.insert("status".into(), json!(cur.try_get::<String>("status")?));
                    db::query!(
                        tx,
                        "UPDATE attendance_records SET status = {s}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "late_minutes" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1440).contains(&raw) {
                        invalid!(proposed_changes => "Menit keterlambatan harus antara 0 hingga 1440 menit.");
                    }
                    let n = raw as i16;
                    old_map.insert("late_minutes".into(), json!(cur.try_get::<i16>("late_minutes")?));
                    db::query!(
                        tx,
                        "UPDATE attendance_records SET late_minutes = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "actual_work_minutes" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1440).contains(&raw) {
                        invalid!(proposed_changes => "Menit kerja aktual harus antara 0 hingga 1440 menit.");
                    }
                    let n = raw as i16;
                    old_map.insert(
                        "actual_work_minutes".into(),
                        json!(cur.try_get::<i16>("actual_work_minutes")?),
                    );
                    db::query!(
                        tx,
                        "UPDATE attendance_records SET actual_work_minutes = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "notes" => {
                    let s = val.as_str().unwrap_or_default().trim();
                    old_map.insert("notes".into(), json!(cur.try_get::<Option<String>>("notes")?));
                    db::query!(
                        tx,
                        "UPDATE attendance_records SET notes = {s}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                _ => invalid!(proposed_changes => "Kolom koreksi absensi tidak diizinkan."),
            }
        }
        "safety_violations" => {
            let cur = db::query!(
                tx,
                "SELECT status, verification_notes FROM safety_violations WHERE id = {record_id} FOR UPDATE"
            )
            .select_one()
            .await?
            .ok_or_else(|| laravel::abort(404))?;
            match field.as_str() {
                "status" => {
                    let s = val.as_str().unwrap_or_default().trim();
                    if !matches!(s, "reported" | "verified" | "dismissed") {
                        invalid!(proposed_changes => "Status pelanggaran K3 harus reported, verified, atau dismissed.");
                    }
                    old_map.insert("status".into(), json!(cur.try_get::<String>("status")?));
                    db::query!(
                        tx,
                        "UPDATE safety_violations SET status = {s}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "verification_notes" => {
                    let s = val.as_str().unwrap_or_default().trim();
                    old_map.insert(
                        "verification_notes".into(),
                        json!(cur.try_get::<Option<String>>("verification_notes")?),
                    );
                    db::query!(
                        tx,
                        "UPDATE safety_violations SET verification_notes = {s}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                _ => invalid!(proposed_changes => "Kolom koreksi K3 tidak diizinkan."),
            }
        }
        "production_records" => {
            let cur = db::query!(
                tx,
                "SELECT actual_output, rework_qty, sop_compliance_flag, order_completed_on_time, notes
                 FROM production_records WHERE id = {record_id} FOR UPDATE"
            )
            .select_one()
            .await?
            .ok_or_else(|| laravel::abort(404))?;
            match field.as_str() {
                "actual_output" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1_000_000).contains(&raw) {
                        invalid!(proposed_changes => "Output produksi aktual harus antara 0 hingga 1.000.000.");
                    }
                    let n = raw as i32;
                    old_map.insert("actual_output".into(), json!(cur.try_get::<i32>("actual_output")?));
                    db::query!(
                        tx,
                        "UPDATE production_records SET actual_output = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "rework_qty" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1_000_000).contains(&raw) {
                        invalid!(proposed_changes => "Qty rework harus antara 0 hingga 1.000.000.");
                    }
                    let n = raw as i32;
                    old_map.insert("rework_qty".into(), json!(cur.try_get::<i32>("rework_qty")?));
                    db::query!(
                        tx,
                        "UPDATE production_records SET rework_qty = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "sop_compliance_flag" => {
                    let b = val.as_bool().unwrap_or(true);
                    old_map.insert(
                        "sop_compliance_flag".into(),
                        json!(cur.try_get::<bool>("sop_compliance_flag")?),
                    );
                    db::query!(
                        tx,
                        "UPDATE production_records SET sop_compliance_flag = {b}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "order_completed_on_time" => {
                    let b = val.as_bool().unwrap_or(true);
                    old_map.insert(
                        "order_completed_on_time".into(),
                        json!(cur.try_get::<bool>("order_completed_on_time")?),
                    );
                    db::query!(
                        tx,
                        "UPDATE production_records SET order_completed_on_time = {b}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "notes" => {
                    let s = val.as_str().unwrap_or_default().trim();
                    old_map.insert("notes".into(), json!(cur.try_get::<Option<String>>("notes")?));
                    db::query!(
                        tx,
                        "UPDATE production_records SET notes = {s}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                _ => invalid!(proposed_changes => "Kolom koreksi produksi tidak diizinkan."),
            }
        }
        "qc_inspections" => {
            let cur = db::query!(
                tx,
                "SELECT inspection_qty, passed_first_pass_qty, defect_qty, notes
                 FROM qc_inspections WHERE id = {record_id} FOR UPDATE"
            )
            .select_one()
            .await?
            .ok_or_else(|| laravel::abort(404))?;
            match field.as_str() {
                "inspection_qty" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1_000_000).contains(&raw) {
                        invalid!(proposed_changes => "Qty inspeksi harus antara 0 hingga 1.000.000.");
                    }
                    let n = raw as i32;
                    old_map.insert("inspection_qty".into(), json!(cur.try_get::<i32>("inspection_qty")?));
                    db::query!(
                        tx,
                        "UPDATE qc_inspections SET inspection_qty = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "passed_first_pass_qty" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1_000_000).contains(&raw) {
                        invalid!(proposed_changes => "Qty lolos pertama kali harus antara 0 hingga 1.000.000.");
                    }
                    let n = raw as i32;
                    old_map.insert(
                        "passed_first_pass_qty".into(),
                        json!(cur.try_get::<i32>("passed_first_pass_qty")?),
                    );
                    db::query!(
                        tx,
                        "UPDATE qc_inspections SET passed_first_pass_qty = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "defect_qty" => {
                    let raw = val.as_i64().unwrap_or(-1);
                    if !(0..=1_000_000).contains(&raw) {
                        invalid!(proposed_changes => "Qty defect harus antara 0 hingga 1.000.000.");
                    }
                    let n = raw as i32;
                    old_map.insert("defect_qty".into(), json!(cur.try_get::<i32>("defect_qty")?));
                    db::query!(
                        tx,
                        "UPDATE qc_inspections SET defect_qty = {n}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                "notes" => {
                    let s = val.as_str().unwrap_or_default().trim();
                    old_map.insert("notes".into(), json!(cur.try_get::<Option<String>>("notes")?));
                    db::query!(
                        tx,
                        "UPDATE qc_inspections SET notes = {s}, updated_at = NOW() WHERE id = {record_id}"
                    )
                    .update()
                    .await?;
                }
                _ => invalid!(proposed_changes => "Kolom koreksi QC tidak diizinkan."),
            }
        }
        _ => invalid!(target_table => "Tabel target tidak valid."),
    }

    let hash_input = format!("{table}:{record_id}:{proposed}");
    let patch_hash: String = Sha256::digest(hash_input.as_bytes())
        .iter()
        .map(|b| format!("{b:02x}"))
        .collect();

    Ok((Value::Object(old_map), patch_hash))
}

fn build_typed_changes_json(table: &str, field: &str, raw_value: &str) -> laravel::Result<Value> {
    let trimmed = raw_value.trim();
    if trimmed.is_empty() {
        invalid!(proposed_value => "Nilai usulan koreksi wajib diisi.");
    }
    let val = match (table, field) {
        ("attendance_records", "status") => {
            if !matches!(
                trimmed,
                "present" | "late" | "excused_leave" | "sick_verified" | "unexcused_absent" | "holiday" | "rest_day"
            ) {
                invalid!(proposed_value => "Status absensi tidak valid. Gunakan: present, late, excused_leave, sick_verified, unexcused_absent, holiday, atau rest_day.");
            }
            json!(trimmed)
        }
        ("safety_violations", "status") => {
            if !matches!(trimmed, "reported" | "verified" | "dismissed") {
                invalid!(proposed_value => "Status pelanggaran K3 tidak valid. Gunakan: reported, verified, atau dismissed.");
            }
            json!(trimmed)
        }
        ("attendance_records", "late_minutes" | "actual_work_minutes") => {
            let Ok(num) = trimmed.parse::<i64>() else {
                invalid!(proposed_value => "Nilai usulan koreksi untuk kolom ini harus berupa angka bulat.");
            };
            if !(0..=1440).contains(&num) {
                invalid!(proposed_value => "Nilai menit harus berada di antara 0 hingga 1440 menit.");
            }
            json!(num)
        }
        (
            "production_records",
            "actual_output" | "rework_qty",
        )
        | (
            "qc_inspections",
            "inspection_qty" | "passed_first_pass_qty" | "defect_qty",
        ) => {
            let Ok(num) = trimmed.parse::<i64>() else {
                invalid!(proposed_value => "Nilai usulan koreksi untuk kolom ini harus berupa angka bulat.");
            };
            if !(0..=1_000_000).contains(&num) {
                invalid!(proposed_value => "Nilai jumlah harus berada di antara 0 hingga 1.000.000.");
            }
            json!(num)
        }
        (_, "sop_compliance_flag" | "order_completed_on_time") => {
            json!(parse_bool(trimmed))
        }
        _ => json!(trimmed),
    };
    Ok(json!({ field: val }))
}

fn target_auditable_type(table: &str) -> &'static str {
    match table {
        "attendance_records" => r"App\Modules\Hrd\Models\AttendanceRecord",
        "production_records" => r"App\Modules\Production\Models\ProductionRecord",
        "qc_inspections" => r"App\Modules\Qc\Models\QcInspection",
        "safety_violations" => r"App\Modules\Hse\Models\SafetyViolation",
        _ => AUDITABLE_CORRECTION,
    }
}

fn parse_bool(raw: &str) -> bool {
    matches!(raw.trim().to_ascii_lowercase().as_str(), "1" | "true" | "yes" | "on")
}

/// Return all `(start_date, end_date, period_code)` ranges currently in `locked` status.
/// Used by bulk Excel importers to check locked dates in memory without N+1 queries.
pub async fn locked_date_ranges() -> laravel::Result<Vec<(NaiveDate, NaiveDate, String)>> {
    let rows = db::query!(
        "SELECT code,
                TO_CHAR(start_date, 'YYYY-MM-DD') AS s_date,
                TO_CHAR(end_date, 'YYYY-MM-DD') AS e_date
         FROM assessment_periods
         WHERE status = 'locked'"
    )
    .select()
    .await?;

    let mut out = Vec::with_capacity(rows.len());
    for r in rows {
        let code: String = r.try_get("code")?;
        let s: String = r.try_get("s_date")?;
        let e: String = r.try_get("e_date")?;
        if let (Ok(sd), Ok(ed)) = (
            NaiveDate::parse_from_str(&s, "%Y-%m-%d"),
            NaiveDate::parse_from_str(&e, "%Y-%m-%d"),
        ) {
            out.push((sd, ed, code));
        }
    }
    Ok(out)
}

/// Prevent inserting or directly mutating operational source records whose date falls within a
/// `locked` assessment period. Mirrors PHP `PeriodLockGuard::assertDateNotLocked`.
pub async fn assert_date_not_locked(date: NaiveDate, field: &str) -> laravel::Result<()> {
    let date_str = date.format("%Y-%m-%d").to_string();
    let locked_code: Option<String> = db::query!(
        "SELECT code FROM assessment_periods
         WHERE status = 'locked'
           AND start_date <= CAST({date_str} AS date)
           AND end_date >= CAST({date_str} AS date)
         LIMIT 1"
    )
    .scalar()
    .await?;

    if let Some(code) = locked_code {
        let msg = format!(
            "Periode penilaian {code} berstatus terkunci (LOCKED). Perubahan atau pencatatan data pada tanggal {date_str} diblokir; gunakan mekanisme Correction Request setelah periode dibuka resmi."
        );
        match field {
            "record_date" => invalid!(record_date => msg),
            "work_date" => invalid!(work_date => msg),
            "inspection_date" => invalid!(inspection_date => msg),
            "assessment_date" => invalid!(assessment_date => msg),
            "period_date" => invalid!(period_date => msg),
            "violation_date" => invalid!(violation_date => msg),
            "audit_date" => invalid!(audit_date => msg),
            _ => invalid!(date => msg),
        }
    }

    Ok(())
}
