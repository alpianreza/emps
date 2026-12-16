use std::path::{Component, Path, PathBuf};

use laravel::http::Response;
use laravel::storage;
use tokio::fs;

/// Sanitize a storage relative path, rejecting traversal (`..`), drive letters, or backslashes.
pub fn sanitize_rel_path(raw: &str) -> Option<String> {
    let trimmed = raw.trim();
    if trimmed.is_empty() || trimmed.contains('\0') {
        return None;
    }

    let normalized = trimmed.replace('\\', "/");
    let stripped = normalized.trim_start_matches('/');
    if stripped.is_empty() {
        return None;
    }

    let path = Path::new(stripped);
    for comp in path.components() {
        match comp {
            Component::Normal(_) => {}
            _ => return None,
        }
    }

    Some(stripped.to_string())
}

fn legacy_php_private_roots() -> Vec<PathBuf> {
    let mut roots = Vec::new();
    if let Ok(env_root) = std::env::var("EPMS_PHP_STORAGE_PRIVATE") {
        let trimmed = env_root.trim();
        if !trimmed.is_empty() {
            roots.push(PathBuf::from(trimmed));
        }
    }
    roots.push(PathBuf::from("../../storage/app/private"));
    roots.push(PathBuf::from("storage/app/private"));
    roots
}

/// Read a private file from Rust's `local` storage disk, falling back cleanly
/// to PHP's legacy `storage/app/private` directory so existing EPMS files remain downloadable after cutover.
pub async fn read_private_bytes(raw_path: &str) -> laravel::Result<Option<Vec<u8>>> {
    let Some(clean) = sanitize_rel_path(raw_path) else {
        return Ok(None);
    };

    if let Ok(disk) = storage::disk("local")
        && disk.exists(&clean).await.unwrap_or(false)
        && let Ok(bytes) = disk.get(&clean).await
    {
        return Ok(Some(bytes.into()));
    }

    for root in legacy_php_private_roots() {
        let candidate = root.join(&clean);
        if fs::try_exists(&candidate).await.unwrap_or(false)
            && let Ok(bytes) = fs::read(&candidate).await
        {
            return Ok(Some(bytes));
        }
    }

    Ok(None)
}

pub async fn put_private_bytes(raw_path: &str, bytes: Vec<u8>) -> laravel::Result<String> {
    let clean = sanitize_rel_path(raw_path).ok_or_else(|| laravel::abort(400))?;
    storage::disk("local")?.put(&clean, bytes).await?;
    Ok(clean)
}

pub async fn delete_private_file(raw_path: &str) -> laravel::Result<()> {
    let Some(clean) = sanitize_rel_path(raw_path) else {
        return Ok(());
    };
    if let Ok(disk) = storage::disk("local")
        && disk.exists(&clean).await.unwrap_or(false)
    {
        let _ = disk.delete(&clean).await;
    }
    for root in legacy_php_private_roots() {
        let candidate = root.join(&clean);
        if fs::try_exists(&candidate).await.unwrap_or(false) {
            let _ = fs::remove_file(&candidate).await;
        }
    }
    Ok(())
}

pub fn guess_mime_from_name(name: &str) -> &'static str {
    let ext = Path::new(name)
        .extension()
        .and_then(|s| s.to_str())
        .map(|s| s.to_ascii_lowercase());
    match ext.as_deref() {
        Some("pdf") => "application/pdf",
        Some("png") => "image/png",
        Some("jpg") | Some("jpeg") => "image/jpeg",
        Some("webp") => "image/webp",
        Some("csv") => "text/csv; charset=UTF-8",
        Some("xlsx") => "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
        _ => "application/octet-stream",
    }
}

pub fn sanitize_download_name(raw: &str, fallback: &str) -> String {
    let base = Path::new(raw.trim())
        .file_name()
        .and_then(|s| s.to_str())
        .unwrap_or(fallback);
    let clean: String = base
        .chars()
        .filter(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '-' | '_' | ' '))
        .collect();
    let trimmed = clean.trim();
    if trimmed.is_empty() {
        fallback.to_string()
    } else {
        trimmed.to_string()
    }
}

pub async fn download_private_response(raw_path: &str, preferred_name: &str) -> laravel::Result<Response> {
    let Some(bytes) = read_private_bytes(raw_path).await? else {
        return Err(laravel::abort(404));
    };
    let dl_name = sanitize_download_name(preferred_name, "document.bin");
    let mime = guess_mime_from_name(&dl_name);
    Ok(Response::new(bytes)
        .with_header("content-type", mime)
        .with_header("content-disposition", format!("attachment; filename=\"{dl_name}\""))
        .with_header("x-content-type-options", "nosniff")
        .with_header("cache-control", "no-store"))
}
