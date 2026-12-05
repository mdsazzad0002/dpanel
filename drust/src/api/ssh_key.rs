use std::{fs, path::PathBuf, process::Command, sync::Arc};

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
    platform::paths::Tool,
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
    let keys = crate::authorized_keys::list(&home);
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
    let home = crate::platform::paths().site_home(&request.site_owner);
    crate::authorized_keys::install(&request.site_owner, &home, public_key.trim())?;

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

/// Takes one key out of the website owner's `authorized_keys`.
fn remove_key(request: &RevokeRequest) -> Result<(usize, Vec<serde_json::Value>), String> {
    validate_owner(&request.site_owner)?;
    let home = crate::platform::paths().site_home(&request.site_owner);
    crate::authorized_keys::revoke(
        &request.site_owner,
        &home,
        request.fingerprint.as_deref(),
        request.public_key.as_deref(),
    )
}
