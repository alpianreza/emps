use laravel::db;
use laravel::prelude::Request;
use laravel::validation::invalid;
use serde_json::json;

use crate::audit;

const AUDITABLE_DEPARTMENT: &str = r"App\Modules\Organization\Models\Department";
const AUDITABLE_SECTION: &str = r"App\Modules\Organization\Models\Section";
const AUDITABLE_POSITION: &str = r"App\Modules\Organization\Models\Position";
const AUDITABLE_LOCATION: &str = r"App\Modules\Organization\Models\WorkLocation";

pub struct DepartmentPayload {
    pub id: Option<i64>,
    pub code: String,
    pub name: String,
    pub parent_id: Option<i64>,
    pub description: Option<String>,
    pub is_active: bool,
}

pub struct SectionPayload {
    pub id: Option<i64>,
    pub department_id: i64,
    pub code: String,
    pub name: String,
    pub description: Option<String>,
    pub is_active: bool,
}

pub struct PositionPayload {
    pub id: Option<i64>,
    pub department_id: i64,
    pub section_id: Option<i64>,
    pub code: String,
    pub name: String,
    pub level: i16,
    pub job_family: String,
    pub description: Option<String>,
    pub is_active: bool,
}

pub struct WorkLocationPayload {
    pub id: Option<i64>,
    pub code: String,
    pub name: String,
    pub address: Option<String>,
    pub city: Option<String>,
    pub is_active: bool,
}

pub async fn save_department(
    payload: DepartmentPayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let code = payload.code.trim().to_uppercase();
    let name = payload.name.trim().to_string();
    let parent_id = payload.parent_id;
    let desc = payload
        .description
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let is_active = payload.is_active;

    if let Some(pid) = parent_id {
        let parent_exists: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {pid}")
            .scalar()
            .await?
            .unwrap_or(0);
        if parent_exists == 0 {
            invalid!(parent_id => "Departemen induk yang dipilih tidak ditemukan.");
        }
    }

    if let (Some(dept_id), Some(pid)) = (payload.id, parent_id) {
        if pid == dept_id {
            invalid!(parent_id => "Departemen tidak dapat menjadi induk bagi dirinya sendiri.");
        }
        // Prevent circular ancestry
        let mut cursor = Some(pid);
        let mut hops = 0;
        while let Some(cid) = cursor {
            if cid == dept_id || hops > 64 {
                invalid!(parent_id => "Hirarki melingkar terdeteksi pada struktur induk departemen.");
            }
            let row = db::query!("SELECT parent_id FROM departments WHERE id = {cid} LIMIT 1")
                .select_one()
                .await?;
            cursor = match row {
                Some(r) => r.try_get("parent_id")?,
                None => None,
            };
            hops += 1;
        }
    }

    // Unique code check
    let exclude_id = payload.id.unwrap_or(-1);
    let dup: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE UPPER(code) = {code} AND id <> {exclude_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode departemen sudah digunakan.");
    }

    let (old_vals, id, action) = if let Some(dept_id) = payload.id {
        let existing = db::query!(
            "SELECT code, name, parent_id, description, is_active FROM departments WHERE id = {dept_id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let was_active: bool = existing.try_get("is_active")?;
        if was_active && !is_active {
            let active_emps: i64 = db::query!(
                "SELECT COUNT(*) FROM employees
                 WHERE department_id = {dept_id}
                   AND deleted_at IS NULL
                   AND employment_status IN ('active', 'probation')"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if active_emps > 0 {
                invalid!(
                    is_active => format!(
                        "Departemen tidak dapat dinonaktifkan karena masih memiliki {active_emps} karyawan aktif."
                    )
                );
            }
        }

        let old = json!({
            "code": existing.try_get::<String>("code")?,
            "name": existing.try_get::<String>("name")?,
            "parent_id": existing.try_get::<Option<i64>>("parent_id")?,
            "description": existing.try_get::<Option<String>>("description")?,
            "is_active": was_active,
        });

        db::query!(
            "UPDATE departments
             SET code = {code}, name = {name}, parent_id = {parent_id}, description = {desc},
                 is_active = {is_active}, updated_at = NOW()
             WHERE id = {dept_id}"
        )
        .update()
        .await?;

        (Some(old), dept_id, "department_updated")
    } else {
        let row = db::query!(
            "INSERT INTO departments (code, name, parent_id, description, is_active, created_at, updated_at)
             VALUES ({code}, {name}, {parent_id}, {desc}, {is_active}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert returning id");
        let new_id: i64 = row.try_get("id")?;
        (None, new_id, "department_created")
    };

    let new_vals = json!({
        "code": code,
        "name": name,
        "parent_id": parent_id,
        "description": desc,
        "is_active": is_active,
    });
    audit::record(
        actor_id,
        action,
        AUDITABLE_DEPARTMENT,
        Some(id),
        old_vals.as_ref(),
        Some(&new_vals),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub async fn toggle_department_status(
    dept_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<bool> {
    let row = db::query!("SELECT name, is_active FROM departments WHERE id = {dept_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let name: String = row.try_get("name")?;
    let current_active: bool = row.try_get("is_active")?;
    let target_active = !current_active;

    if !target_active {
        let active_emps: i64 = db::query!(
            "SELECT COUNT(*) FROM employees
             WHERE department_id = {dept_id}
               AND deleted_at IS NULL
               AND employment_status IN ('active', 'probation')"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if active_emps > 0 {
            invalid!(
                department => format!(
                    "Departemen {name} tidak dapat dinonaktifkan karena masih memiliki {active_emps} karyawan aktif."
                )
            );
        }
    }

    db::query!("UPDATE departments SET is_active = {target_active}, updated_at = NOW() WHERE id = {dept_id}")
        .update()
        .await?;

    let old_v = json!({ "is_active": current_active });
    let new_v = json!({ "is_active": target_active });
    audit::record(
        actor_id,
        if target_active {
            "department_activated"
        } else {
            "department_deactivated"
        },
        AUDITABLE_DEPARTMENT,
        Some(dept_id),
        Some(&old_v),
        Some(&new_v),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(target_active)
}

pub async fn save_section(
    payload: SectionPayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let department_id = payload.department_id;
    let code = payload.code.trim().to_uppercase();
    let name = payload.name.trim().to_string();
    let desc = payload
        .description
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let is_active = payload.is_active;

    let dept_exists: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {department_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dept_exists == 0 {
        invalid!(department_id => "Departemen yang dipilih tidak ditemukan.");
    }

    let exclude_id = payload.id.unwrap_or(-1);
    let dup: i64 = db::query!("SELECT COUNT(*) FROM sections WHERE UPPER(code) = {code} AND id <> {exclude_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode bagian / section sudah digunakan.");
    }

    let (old_vals, id, action) = if let Some(sec_id) = payload.id {
        let existing = db::query!(
            "SELECT department_id, code, name, description, is_active FROM sections WHERE id = {sec_id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let old_dept_id: i64 = existing.try_get("department_id")?;
        let was_active: bool = existing.try_get("is_active")?;
        if (was_active && !is_active) || old_dept_id != department_id {
            let active_emps: i64 = db::query!(
                "SELECT COUNT(*) FROM employees
                 WHERE section_id = {sec_id}
                   AND deleted_at IS NULL
                   AND employment_status IN ('active', 'probation')"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if active_emps > 0 {
                if was_active && !is_active {
                    invalid!(
                        is_active => format!(
                            "Bagian tidak dapat dinonaktifkan karena masih memiliki {active_emps} karyawan aktif."
                        )
                    );
                }
                invalid!(
                    department_id => format!(
                        "Departemen bagian tidak dapat diubah karena masih memiliki {active_emps} karyawan aktif."
                    )
                );
            }
        }

        let old = json!({
            "department_id": old_dept_id,
            "code": existing.try_get::<String>("code")?,
            "name": existing.try_get::<String>("name")?,
            "description": existing.try_get::<Option<String>>("description")?,
            "is_active": was_active,
        });

        db::query!(
            "UPDATE sections
             SET department_id = {department_id}, code = {code}, name = {name},
                 description = {desc}, is_active = {is_active}, updated_at = NOW()
             WHERE id = {sec_id}"
        )
        .update()
        .await?;

        (Some(old), sec_id, "section_updated")
    } else {
        let row = db::query!(
            "INSERT INTO sections (department_id, code, name, description, is_active, created_at, updated_at)
             VALUES ({department_id}, {code}, {name}, {desc}, {is_active}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert returning id");
        let new_id: i64 = row.try_get("id")?;
        (None, new_id, "section_created")
    };

    let new_vals = json!({
        "department_id": department_id,
        "code": code,
        "name": name,
        "description": desc,
        "is_active": is_active,
    });
    audit::record(
        actor_id,
        action,
        AUDITABLE_SECTION,
        Some(id),
        old_vals.as_ref(),
        Some(&new_vals),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub async fn toggle_section_status(
    sec_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<bool> {
    let row = db::query!("SELECT name, is_active FROM sections WHERE id = {sec_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let name: String = row.try_get("name")?;
    let current_active: bool = row.try_get("is_active")?;
    let target_active = !current_active;

    if !target_active {
        let active_emps: i64 = db::query!(
            "SELECT COUNT(*) FROM employees
             WHERE section_id = {sec_id}
               AND deleted_at IS NULL
               AND employment_status IN ('active', 'probation')"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if active_emps > 0 {
            invalid!(
                section => format!(
                    "Bagian {name} tidak dapat dinonaktifkan karena masih memiliki {active_emps} karyawan aktif."
                )
            );
        }
    }

    db::query!("UPDATE sections SET is_active = {target_active}, updated_at = NOW() WHERE id = {sec_id}")
        .update()
        .await?;

    let old_v = json!({ "is_active": current_active });
    let new_v = json!({ "is_active": target_active });
    audit::record(
        actor_id,
        if target_active {
            "section_activated"
        } else {
            "section_deactivated"
        },
        AUDITABLE_SECTION,
        Some(sec_id),
        Some(&old_v),
        Some(&new_v),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(target_active)
}

pub async fn save_position(
    payload: PositionPayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let department_id = payload.department_id;
    let section_id = payload.section_id;
    let code = payload.code.trim().to_uppercase();
    let name = payload.name.trim().to_string();
    let level = payload.level.clamp(1, 10);
    let job_family = payload.job_family.trim().to_lowercase();
    if job_family.is_empty()
        || !job_family
            .chars()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '_' || c == '-')
    {
        invalid!(job_family => "Rumpun jabatan (job family) hanya boleh berisi huruf kecil, angka, garis bawah, atau tanda hubung.");
    }
    let dept_exists: i64 = db::query!("SELECT COUNT(*) FROM departments WHERE id = {department_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dept_exists == 0 {
        invalid!(department_id => "Departemen yang dipilih tidak ditemukan.");
    }
    let desc = payload
        .description
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty());
    let is_active = payload.is_active;

    if let Some(sec_id) = section_id {
        let sec = db::query!("SELECT department_id FROM sections WHERE id = {sec_id} LIMIT 1")
            .select_one()
            .await?;
        let matches_dept = match sec {
            Some(r) => r.try_get::<i64>("department_id")? == department_id,
            None => false,
        };
        if !matches_dept {
            invalid!(section_id => "Bagian yang dipilih tidak berada di bawah departemen yang dipilih.");
        }
    }

    let exclude_id = payload.id.unwrap_or(-1);
    let dup: i64 = db::query!("SELECT COUNT(*) FROM positions WHERE UPPER(code) = {code} AND id <> {exclude_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode jabatan sudah digunakan.");
    }

    let (old_vals, id, action) = if let Some(pos_id) = payload.id {
        let existing = db::query!(
            "SELECT department_id, section_id, code, name, level, job_family, description, is_active
             FROM positions WHERE id = {pos_id} LIMIT 1"
        )
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;

        let old_dept_id: i64 = existing.try_get("department_id")?;
        let was_active: bool = existing.try_get("is_active")?;
        if (was_active && !is_active) || old_dept_id != department_id {
            let active_emps: i64 = db::query!(
                "SELECT COUNT(*) FROM employees
                 WHERE position_id = {pos_id}
                   AND deleted_at IS NULL
                   AND employment_status IN ('active', 'probation')"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if active_emps > 0 {
                if was_active && !is_active {
                    invalid!(
                        is_active => format!(
                            "Jabatan tidak dapat dinonaktifkan karena masih ditempati oleh {active_emps} karyawan aktif."
                        )
                    );
                }
                invalid!(
                    department_id => format!(
                        "Departemen jabatan tidak dapat diubah karena masih ditempati oleh {active_emps} karyawan aktif."
                    )
                );
            }
        }

        let old = json!({
            "department_id": old_dept_id,
            "section_id": existing.try_get::<Option<i64>>("section_id")?,
            "code": existing.try_get::<String>("code")?,
            "name": existing.try_get::<String>("name")?,
            "level": existing.try_get::<i16>("level")?,
            "job_family": existing.try_get::<String>("job_family")?,
            "description": existing.try_get::<Option<String>>("description")?,
            "is_active": was_active,
        });

        db::query!(
            "UPDATE positions
             SET department_id = {department_id}, section_id = {section_id}, code = {code},
                 name = {name}, level = {level}, job_family = {job_family},
                 description = {desc}, is_active = {is_active}, updated_at = NOW()
             WHERE id = {pos_id}"
        )
        .update()
        .await?;

        (Some(old), pos_id, "position_updated")
    } else {
        let row = db::query!(
            "INSERT INTO positions (department_id, section_id, code, name, level, job_family, description, is_active, created_at, updated_at)
             VALUES ({department_id}, {section_id}, {code}, {name}, {level}, {job_family}, {desc}, {is_active}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert returning id");
        let new_id: i64 = row.try_get("id")?;
        (None, new_id, "position_created")
    };

    let new_vals = json!({
        "department_id": department_id,
        "section_id": section_id,
        "code": code,
        "name": name,
        "level": level,
        "job_family": job_family,
        "description": desc,
        "is_active": is_active,
    });
    audit::record(
        actor_id,
        action,
        AUDITABLE_POSITION,
        Some(id),
        old_vals.as_ref(),
        Some(&new_vals),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub async fn toggle_position_status(
    pos_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<bool> {
    let row = db::query!("SELECT name, is_active FROM positions WHERE id = {pos_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let name: String = row.try_get("name")?;
    let current_active: bool = row.try_get("is_active")?;
    let target_active = !current_active;

    if !target_active {
        let active_emps: i64 = db::query!(
            "SELECT COUNT(*) FROM employees
             WHERE position_id = {pos_id}
               AND deleted_at IS NULL
               AND employment_status IN ('active', 'probation')"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if active_emps > 0 {
            invalid!(
                position => format!(
                    "Jabatan {name} tidak dapat dinonaktifkan karena masih ditempati oleh {active_emps} karyawan aktif."
                )
            );
        }
    }

    db::query!("UPDATE positions SET is_active = {target_active}, updated_at = NOW() WHERE id = {pos_id}")
        .update()
        .await?;

    let old_v = json!({ "is_active": current_active });
    let new_v = json!({ "is_active": target_active });
    audit::record(
        actor_id,
        if target_active {
            "position_activated"
        } else {
            "position_deactivated"
        },
        AUDITABLE_POSITION,
        Some(pos_id),
        Some(&old_v),
        Some(&new_v),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(target_active)
}

pub async fn save_work_location(
    payload: WorkLocationPayload,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<i64> {
    let code = payload.code.trim().to_uppercase();
    let name = payload.name.trim().to_string();
    let address = payload.address.map(|s| s.trim().to_string()).filter(|s| !s.is_empty());
    let city = payload.city.map(|s| s.trim().to_string()).filter(|s| !s.is_empty());
    let is_active = payload.is_active;

    let exclude_id = payload.id.unwrap_or(-1);
    let dup: i64 = db::query!("SELECT COUNT(*) FROM work_locations WHERE UPPER(code) = {code} AND id <> {exclude_id}")
        .scalar()
        .await?
        .unwrap_or(0);
    if dup > 0 {
        invalid!(code => "Kode lokasi kerja sudah digunakan.");
    }

    let (old_vals, id, action) = if let Some(loc_id) = payload.id {
        let existing =
            db::query!("SELECT code, name, address, city, is_active FROM work_locations WHERE id = {loc_id} LIMIT 1")
                .select_one()
                .await?
                .ok_or_else(|| laravel::abort(404))?;

        let was_active: bool = existing.try_get("is_active")?;
        if was_active && !is_active {
            let active_emps: i64 = db::query!(
                "SELECT COUNT(*) FROM employees
                 WHERE work_location_id = {loc_id}
                   AND deleted_at IS NULL
                   AND employment_status IN ('active', 'probation')"
            )
            .scalar()
            .await?
            .unwrap_or(0);
            if active_emps > 0 {
                invalid!(
                    is_active => format!(
                        "Lokasi kerja tidak dapat dinonaktifkan karena masih memiliki {active_emps} karyawan aktif."
                    )
                );
            }
        }

        let old = json!({
            "code": existing.try_get::<String>("code")?,
            "name": existing.try_get::<String>("name")?,
            "address": existing.try_get::<Option<String>>("address")?,
            "city": existing.try_get::<Option<String>>("city")?,
            "is_active": was_active,
        });

        db::query!(
            "UPDATE work_locations
             SET code = {code}, name = {name}, address = {address}, city = {city},
                 is_active = {is_active}, updated_at = NOW()
             WHERE id = {loc_id}"
        )
        .update()
        .await?;

        (Some(old), loc_id, "work_location_updated")
    } else {
        let row = db::query!(
            "INSERT INTO work_locations (code, name, address, city, is_active, created_at, updated_at)
             VALUES ({code}, {name}, {address}, {city}, {is_active}, NOW(), NOW())
             RETURNING id"
        )
        .select_one()
        .await?
        .expect("insert returning id");
        let new_id: i64 = row.try_get("id")?;
        (None, new_id, "work_location_created")
    };

    let new_vals = json!({
        "code": code,
        "name": name,
        "address": address,
        "city": city,
        "is_active": is_active,
    });
    audit::record(
        actor_id,
        action,
        AUDITABLE_LOCATION,
        Some(id),
        old_vals.as_ref(),
        Some(&new_vals),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(id)
}

pub async fn toggle_work_location_status(
    loc_id: i64,
    reason: &str,
    actor_id: Option<i64>,
    request: Option<&Request>,
) -> laravel::Result<bool> {
    let row = db::query!("SELECT name, is_active FROM work_locations WHERE id = {loc_id} LIMIT 1")
        .select_one()
        .await?
        .ok_or_else(|| laravel::abort(404))?;
    let name: String = row.try_get("name")?;
    let current_active: bool = row.try_get("is_active")?;
    let target_active = !current_active;

    if !target_active {
        let active_emps: i64 = db::query!(
            "SELECT COUNT(*) FROM employees
             WHERE work_location_id = {loc_id}
               AND deleted_at IS NULL
               AND employment_status IN ('active', 'probation')"
        )
        .scalar()
        .await?
        .unwrap_or(0);
        if active_emps > 0 {
            invalid!(
                work_location => format!(
                    "Lokasi {name} tidak dapat dinonaktifkan karena masih memiliki {active_emps} karyawan aktif."
                )
            );
        }
    }

    db::query!("UPDATE work_locations SET is_active = {target_active}, updated_at = NOW() WHERE id = {loc_id}")
        .update()
        .await?;

    let old_v = json!({ "is_active": current_active });
    let new_v = json!({ "is_active": target_active });
    audit::record(
        actor_id,
        if target_active {
            "work_location_activated"
        } else {
            "work_location_deactivated"
        },
        AUDITABLE_LOCATION,
        Some(loc_id),
        Some(&old_v),
        Some(&new_v),
        Some(reason),
        None,
        request,
    )
    .await?;

    Ok(target_active)
}
