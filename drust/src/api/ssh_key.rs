use std::{
    fs::{self, OpenOptions},
    io::Write,
    path::{Path, PathBuf},
    process::Command,
    sync::{Arc, Mutex},
};

use axum::{
    Router,
    extract::{Json, State},
    response::{IntoResponse, Response},
    routing::post,
};
use serde::Deserialize;

use crate::{
    api::{ApiResponse, ApiState, check_token},
    app,
    platform::{fs::FileMode, paths::Tool},
};

pub fn routes() -> Router<Arc<ApiState>> {
    Router::new()
        .route("/api/v1/ssh-key/status", post(status))
        .route("/api/v1/ssh-key/generate", post(generate))
        .route("/api/v1/ssh-key/revoke", post(revoke))
}

#[derive(Deserialize)]
struct StatusRequest {
    site_owner: String,
}

async fn status(
    State(state): State<Arc<ApiState>>,
    headers: axum::http::HeaderMap,
    Json(request): Json<StatusRequest>,
) -> Response {
    if let Err(error) = check_token(&state, &headers) {
        return error.into_response();
    }
    match read_status(&request.site_owner) {
        Ok(data) => ApiResponse::ok_data("SSH login status loaded.", data).into_response(),
        Err(error) => ApiResponse::error(&error).into_response(),
    }
}

fn read_status(owner_name: &str) -> Result<serde_json::Value, String> {
    validate_owner(owner_name)?;
    let accounts = crate::platform::accounts();
    let exists = accounts.exists(owner_name).map_err(|error| error.to_string())?;
    let policy = crate::ssh_login::SshdPolicy::read();
    if !exists {
        return Ok(serde_json::json!({"user": owner_name, "exists": false, "shell": null, "can_login": false, "keys": [], "ssh_port": policy.port, "blockers": []}));
    }
    let home = crate::platform::paths().site_home(owner_name);
    let keys_path = home.join(".ssh").join("authorized_keys");
    let contents = fs::read_to_string(&keys_path).unwrap_or_default();
    let lines: Vec<&str> = contents
        .lines()
        .map(str::trim)
        .filter(|line| !line.is_empty() && !line.starts_with('#'))
        .collect();
    // One scratch directory for the whole file, not one per key. A line
    // ssh-keygen will not read is still listed, with no fingerprint, because
    // a key that can log in must never be invisible on the page.
    let scratch = tempfile::Builder::new()
        .prefix("dpanel-ssh-fingerprint-")
        .tempdir_in(crate::platform::paths().temp_dir())
        .ok();
    let keys: Vec<serde_json::Value> = lines
        .iter()
        .map(|line| {
            serde_json::json!({
                "public_key": line,
                "fingerprint": scratch.as_ref().and_then(|dir| fingerprint(dir.path(), line)),
            })
        })
        .collect();
    let shell = accounts.shell(owner_name);
    let blockers = crate::ssh_login::blockers(owner_name, &home, shell.as_deref(), &policy);

    Ok(serde_json::json!({
        "user": owner_name,
        "exists": true,
        "shell": shell,
        "can_login": shell.as_deref().is_some_and(crate::platform::account::can_login_shell),
        "keys": keys,
        "ssh_port": policy.port,
        "blockers": blockers,
    }))
}

/// `ssh-keygen -lf` for one `authorized_keys` line, or `None` when it cannot
/// be read as a key.
fn fingerprint(scratch: &std::path::Path, line: &str) -> Option<String> {
    let file = scratch.join("key.pub");
    fs::write(&file, line).ok()?;
    let output = Command::new(ssh_keygen()).arg("-lf").arg(&file).output().ok()?;
    output
        .status
        .success()
        .then(|| String::from_utf8_lossy(&output.stdout).trim().to_string())
}

/// The `SHA256:…` (or `MD5:…`) token out of an `ssh-keygen -lf` line, so a
/// key can be named by its hash alone and not by the whole line, whose size
/// and comment fields the panel has no reason to keep byte-exact.
fn fingerprint_hash(fingerprint: &str) -> Option<String> {
    fingerprint
        .split_whitespace()
        .find(|token| token.starts_with("SHA256:") || token.starts_with("MD5:"))
        .map(str::to_string)
}

#[derive(Deserialize)]
struct Request {
    site_owner: String,
    comment: Option<String>,
}

struct TemporaryDirectory(PathBuf);
impl Drop for TemporaryDirectory {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.0);
    }
}

async fn generate(
    State(state): State<Arc<ApiState>>,
    headers: axum::http::HeaderMap,
    Json(request): Json<Request>,
) -> Response {
    if let Err(error) = check_token(&state, &headers) {
        return error.into_response();
    }
    match create_and_install(&request) {
        Ok((private_key, public_key, fingerprint)) => {
            let (blockers, repaired, port) = login_report(&request.site_owner);

            ApiResponse::ok_data(
                "SSH key generated and installed.",
                serde_json::json!({
                    "private_key": private_key,
                    "public_key": public_key,
                    "fingerprint": fingerprint,
                    "ssh_port": port,
                    "blockers": blockers,
                    "repaired_paths": repaired,
                }),
            )
            .into_response()
        }
        Err(error) => ApiResponse::error(&error).into_response(),
    }
}

fn create_and_install(request: &Request) -> Result<(String, String, String), String> {
    validate_owner(&request.site_owner)?;
    let comment = request.comment.as_deref().unwrap_or("dpanel-deploy").trim();
    if comment.is_empty() || comment.len() > 120 || comment.contains(['\r', '\n']) {
        return Err("Invalid SSH key comment.".into());
    }

    let suffix = app::random_hex(12)
        .map_err(|error| format!("Unable to create temporary key path: {error}"))?;
    let directory = crate::platform::paths().temp_dir().join(format!("dpanel-ssh-key-{suffix}"));
    fs::create_dir(&directory)
        .map_err(|error| format!("Unable to create temporary key directory: {error}"))?;
    let _temporary = TemporaryDirectory(directory.clone());
    let key_path = directory.join("deploy_key");

    let output = Command::new(ssh_keygen())
        .args(["-q", "-t", "ed25519", "-N", "", "-C", comment, "-f"])
        .arg(&key_path)
        .output()
        .map_err(|error| format!("Unable to start ssh-keygen: {error}"))?;
    if !output.status.success() {
        return Err(format!(
            "ssh-keygen failed: {}",
            String::from_utf8_lossy(&output.stderr).trim()
        ));
    }

    let private_key = fs::read_to_string(&key_path)
        .map_err(|error| format!("Unable to read private key: {error}"))?;
    let public_key = fs::read_to_string(key_path.with_extension("pub"))
        .map_err(|error| format!("Unable to read public key: {error}"))?;
    install_public_key(&request.site_owner, public_key.trim())?;

    let fingerprint_output = Command::new(ssh_keygen())
        .args(["-lf"])
        .arg(key_path.with_extension("pub"))
        .output()
        .map_err(|error| format!("Unable to read key fingerprint: {error}"))?;
    let fingerprint = String::from_utf8_lossy(&fingerprint_output.stdout)
        .trim()
        .to_string();
    Ok((private_key, public_key.trim().to_string(), fingerprint))
}

/// What would still refuse this key once it is installed, and the paths that
/// had to be tightened for sshd to accept it at all.
fn login_report(owner: &str) -> (Vec<String>, Vec<String>, Option<u16>) {
    let home = crate::platform::paths().site_home(owner);
    let policy = crate::ssh_login::SshdPolicy::read();
    let repaired = crate::ssh_login::allow_strict_modes(&home);
    let shell = crate::platform::accounts().shell(owner);
    let blockers = crate::ssh_login::blockers(owner, &home, shell.as_deref(), &policy);

    (blockers, repaired, policy.port)
}

fn ssh_keygen() -> PathBuf {
    crate::platform::paths().binary_or_name(Tool::SshKeygen)
}

fn validate_owner(owner: &str) -> Result<(), String> {
    let valid = owner.chars().enumerate().all(|(index, value)| {
        value.is_ascii_lowercase()
            || value.is_ascii_digit()
            || value == '_'
            || (value == '-' && index > 0)
    });
    if owner.is_empty() || !valid {
        return Err("Invalid website owner.".into());
    }
    if !crate::platform::accounts().exists(owner).map_err(|error| error.to_string())? {
        return Err("Website system user does not exist.".into());
    }
    Ok(())
}

/// `authorized_keys` is read, changed and written back as a whole. Two
/// requests doing that at once would lose one of the two changes, so every
/// writer takes this lock first.
static AUTHORIZED_KEYS_LOCK: Mutex<()> = Mutex::new(());

fn authorized_keys_lock() -> std::sync::MutexGuard<'static, ()> {
    // A panic in an earlier writer poisons the lock but leaves no state of
    // ours behind: the file on disk is whatever it last was.
    AUTHORIZED_KEYS_LOCK.lock().unwrap_or_else(|error| error.into_inner())
}

/// `chown` to the site user, except on a one-user profile where the panel is
/// the only account, then `chmod`.
fn secure_path(owner: &str, path: &Path, mode: FileMode) -> Result<(), String> {
    let files = crate::platform::files();
    if !crate::platform::current().one_user() {
        let id = crate::platform::accounts().lookup(owner).map_err(|error| error.to_string())?;
        files
            .set_owner(path, &id)
            .map_err(|error| format!("Unable to apply SSH permissions: {error}"))?;
    }
    files
        .set_mode(path, mode)
        .map_err(|error| format!("Unable to apply SSH permissions: {error}"))?;
    Ok(())
}

/// The `.ssh` directory and `authorized_keys` path for a site owner, with the
/// directory created and locked down.
fn authorized_keys_path(owner: &str) -> Result<(PathBuf, PathBuf), String> {
    let home = crate::platform::paths().site_home(owner);
    if !home.is_dir() {
        return Err("Website user home directory does not exist.".into());
    }
    let ssh_dir = home.join(".ssh");
    fs::create_dir_all(&ssh_dir)
        .map_err(|error| format!("Unable to create .ssh directory: {error}"))?;
    let authorized_keys = ssh_dir.join("authorized_keys");
    Ok((ssh_dir, authorized_keys))
}

fn install_public_key(owner: &str, public_key: &str) -> Result<(), String> {
    let (ssh_dir, authorized_keys) = authorized_keys_path(owner)?;
    let _guard = authorized_keys_lock();
    let existing = fs::read_to_string(&authorized_keys).unwrap_or_default();
    if !existing.lines().any(|line| line.trim() == public_key) {
        let mut file = OpenOptions::new()
            .create(true)
            .append(true)
            .open(&authorized_keys)
            .map_err(|error| format!("Unable to open authorized_keys: {error}"))?;
        writeln!(file, "{public_key}")
            .map_err(|error| format!("Unable to install public key: {error}"))?;
    }
    secure_path(owner, &ssh_dir, FileMode::PrivateDir)?;
    secure_path(owner, &authorized_keys, FileMode::Private)
}

#[derive(Deserialize)]
struct RevokeRequest {
    site_owner: String,
    /// Either an `ssh-keygen -lf` line, or just its `SHA256:…` token.
    fingerprint: Option<String>,
    /// The exact `authorized_keys` line, for a key `ssh-keygen` cannot read
    /// and so has no fingerprint to name it by.
    public_key: Option<String>,
}

async fn revoke(
    State(state): State<Arc<ApiState>>,
    headers: axum::http::HeaderMap,
    Json(request): Json<RevokeRequest>,
) -> Response {
    if let Err(error) = check_token(&state, &headers) {
        return error.into_response();
    }
    match remove_key(&request) {
        Ok((removed, remaining)) => ApiResponse::ok_data(
            &format!("Revoked {removed} SSH {}.", if removed == 1 { "key" } else { "keys" }),
            serde_json::json!({"revoked": removed, "keys": remaining}),
        )
        .into_response(),
        Err(error) => ApiResponse::error(&error).into_response(),
    }
}

/// Takes one key out of `authorized_keys`, named by fingerprint or by its
/// exact line, and returns how many lines went and what is left.
fn remove_key(request: &RevokeRequest) -> Result<(usize, Vec<serde_json::Value>), String> {
    validate_owner(&request.site_owner)?;
    let wanted_hash = request
        .fingerprint
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .and_then(fingerprint_hash);
    let wanted_line = request
        .public_key
        .as_deref()
        .map(str::trim)
        .filter(|value| !value.is_empty());
    if wanted_hash.is_none() && wanted_line.is_none() {
        return Err("Name the key to revoke by its fingerprint or its public key.".into());
    }

    let (ssh_dir, authorized_keys) = authorized_keys_path(&request.site_owner)?;
    let _guard = authorized_keys_lock();
    let contents = fs::read_to_string(&authorized_keys).unwrap_or_default();
    // One scratch directory for the whole file, as the status page does.
    let scratch = tempfile::Builder::new()
        .prefix("dpanel-ssh-revoke-")
        .tempdir_in(crate::platform::paths().temp_dir())
        .map_err(|error| format!("Unable to create temporary key directory: {error}"))?;

    let (kept, removed) =
        partition_keys(&contents, wanted_hash.as_deref(), wanted_line, scratch.path());
    if removed == 0 {
        return Err("That key is not installed for this website.".into());
    }

    write_authorized_keys(&request.site_owner, &ssh_dir, &authorized_keys, &kept)?;

    let remaining = kept
        .iter()
        .map(|line| line.trim())
        .filter(|line| !line.is_empty() && !line.starts_with('#'))
        .map(|line| {
            serde_json::json!({
                "public_key": line,
                "fingerprint": fingerprint(scratch.path(), line),
            })
        })
        .collect();
    Ok((removed, remaining))
}

/// Splits `authorized_keys` into the lines that stay and a count of those
/// revoked. Blank lines and comments carry no key, so they are kept as they
/// are; every other line is matched by its exact text or by its fingerprint.
fn partition_keys(
    contents: &str,
    wanted_hash: Option<&str>,
    wanted_line: Option<&str>,
    scratch: &Path,
) -> (Vec<String>, usize) {
    let mut kept: Vec<String> = Vec::new();
    let mut removed = 0usize;
    for line in contents.lines() {
        let trimmed = line.trim();
        if trimmed.is_empty() || trimmed.starts_with('#') {
            kept.push(line.to_string());
            continue;
        }
        let matches_line = wanted_line.is_some_and(|wanted| wanted == trimmed);
        let matches_hash = wanted_hash.is_some_and(|wanted| {
            fingerprint(scratch, trimmed)
                .as_deref()
                .and_then(fingerprint_hash)
                .is_some_and(|found| found == wanted)
        });
        if matches_line || matches_hash {
            removed += 1;
        } else {
            kept.push(line.to_string());
        }
    }
    (kept, removed)
}

/// Replaces `authorized_keys` through a temporary file in the same directory,
/// so a crash or a full disk leaves the old file whole rather than a half
/// written one that would lock the account out of its own server.
fn write_authorized_keys(
    owner: &str,
    ssh_dir: &Path,
    authorized_keys: &Path,
    lines: &[String],
) -> Result<(), String> {
    let suffix = app::random_hex(12)
        .map_err(|error| format!("Unable to create temporary key path: {error}"))?;
    let temporary = ssh_dir.join(format!(".authorized_keys.dpanel-{suffix}"));
    let body: String = lines.iter().map(|line| format!("{line}\n")).collect();
    let write = fs::write(&temporary, &body)
        .map_err(|error| format!("Unable to write authorized_keys: {error}"))
        .and_then(|_| secure_path(owner, &temporary, FileMode::Private))
        .and_then(|_| {
            fs::rename(&temporary, authorized_keys)
                .map_err(|error| format!("Unable to replace authorized_keys: {error}"))
        });
    if write.is_err() {
        let _ = fs::remove_file(&temporary);
    }
    write?;
    secure_path(owner, ssh_dir, FileMode::PrivateDir)?;
    secure_path(owner, authorized_keys, FileMode::Private)
}

#[cfg(test)]
mod tests {
    use super::*;

    const KEY_A: &str = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA deploy@a";
    const KEY_B: &str = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB deploy@b";

    #[test]
    fn a_fingerprint_line_gives_up_its_hash() {
        assert_eq!(
            fingerprint_hash("256 SHA256:abc/def deploy@a (ED25519)").as_deref(),
            Some("SHA256:abc/def")
        );
        // Already just the hash, which is what the panel may send.
        assert_eq!(fingerprint_hash("SHA256:abc").as_deref(), Some("SHA256:abc"));
        assert_eq!(fingerprint_hash("256 MD5:aa:bb x (RSA)").as_deref(), Some("MD5:aa:bb"));
        assert_eq!(fingerprint_hash("nothing here"), None);
    }

    #[test]
    fn an_exact_line_is_removed_and_the_rest_is_left_alone() {
        let scratch = std::env::temp_dir();
        let contents = format!("# managed by dpanel\n{KEY_A}\n\n{KEY_B}\n");

        let (kept, removed) = partition_keys(&contents, None, Some(KEY_A), &scratch);

        assert_eq!(removed, 1);
        assert_eq!(kept, vec!["# managed by dpanel".to_string(), String::new(), KEY_B.to_string()]);
    }

    #[test]
    fn a_line_that_is_not_there_removes_nothing() {
        let scratch = std::env::temp_dir();
        let contents = format!("{KEY_A}\n");

        let (kept, removed) = partition_keys(&contents, None, Some(KEY_B), &scratch);

        assert_eq!(removed, 0);
        assert_eq!(kept, vec![KEY_A.to_string()]);
    }

    #[test]
    fn the_same_key_installed_twice_goes_in_one_revoke() {
        let scratch = std::env::temp_dir();
        let contents = format!("{KEY_A}\n{KEY_B}\n  {KEY_A}  \n");

        let (kept, removed) = partition_keys(&contents, None, Some(KEY_A), &scratch);

        assert_eq!(removed, 2);
        assert_eq!(kept, vec![KEY_B.to_string()]);
    }
}
