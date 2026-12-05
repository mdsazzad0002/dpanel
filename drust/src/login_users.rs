//! Linux accounts that can (or could) log in to the server: root plus every
//! regular user (uid >= 1000). Lets the panel see who can open a shell and
//! change that — login shell, password lock, password, live sessions.

use crate::platform::{
    account::{AccountList, can_login_shell},
    accounts,
};
use serde_json::{Value, json};
use std::{
    collections::{BTreeMap, BTreeSet},
    fs::{self, OpenOptions},
    io::Write,
    path::{Path, PathBuf},
    process::Command,
};

struct TemporaryKeyDirectory(PathBuf);
impl Drop for TemporaryKeyDirectory {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.0);
    }
}

/// Generate a one-time key for a real login account and install its public half.
pub fn generate_ssh_key(name: &str, comment: &str) -> Result<Value, String> {
    let user = find_user(name)?;
    if comment.is_empty() || comment.len() > 120 || comment.contains(['\r', '\n']) {
        return Err("Invalid SSH key comment.".into());
    }
    let suffix = crate::app::random_hex(12)
        .map_err(|error| format!("Unable to create temporary key path: {error}"))?;
    let directory = crate::platform::paths()
        .temp_dir()
        .join(format!("dpanel-login-key-{suffix}"));
    fs::create_dir(&directory)
        .map_err(|error| format!("Unable to create temporary key directory: {error}"))?;
    let _temporary = TemporaryKeyDirectory(directory.clone());
    let key_path = directory.join("login_key");
    let output = Command::new(
        crate::platform::paths().binary_or_name(crate::platform::paths::Tool::SshKeygen),
    )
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
    let public_key = public_key.trim();
    let fingerprint_output = Command::new(
        crate::platform::paths().binary_or_name(crate::platform::paths::Tool::SshKeygen),
    )
    .args(["-lf"])
    .arg(key_path.with_extension("pub"))
    .output()
    .map_err(|error| format!("Unable to read key fingerprint: {error}"))?;
    if !fingerprint_output.status.success() {
        return Err("Unable to read key fingerprint.".into());
    }
    let fingerprint = String::from_utf8_lossy(&fingerprint_output.stdout)
        .trim()
        .to_string();

    let home = PathBuf::from(&user.home);
    if !home.is_dir() {
        return Err("Login user's home directory does not exist.".into());
    }
    let ssh_dir = home.join(".ssh");
    if fs::symlink_metadata(&ssh_dir).is_ok_and(|metadata| metadata.file_type().is_symlink()) {
        return Err("Refusing to install a key through a symbolic .ssh directory.".into());
    }
    fs::create_dir_all(&ssh_dir)
        .map_err(|error| format!("Unable to create .ssh directory: {error}"))?;
    let authorized_keys = ssh_dir.join("authorized_keys");
    if fs::symlink_metadata(&authorized_keys)
        .is_ok_and(|metadata| metadata.file_type().is_symlink())
    {
        return Err("Refusing to install a key through a symbolic authorized_keys file.".into());
    }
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
    let owner = crate::platform::accounts()
        .lookup(name)
        .map_err(|error| error.to_string())?;
    crate::platform::files()
        .set_owner(&ssh_dir, &owner)
        .and_then(|_| crate::platform::files().set_owner(&authorized_keys, &owner))
        .map_err(|error| format!("Unable to set SSH key ownership: {error}"))?;
    crate::platform::files()
        .set_mode(&ssh_dir, crate::platform::fs::FileMode::PrivateDir)
        .and_then(|_| {
            crate::platform::files()
                .set_mode(&authorized_keys, crate::platform::fs::FileMode::Private)
        })
        .map_err(|error| format!("Unable to set SSH key permissions: {error}"))?;

    // sshd may still refuse this key: its own policy, the account's shell, or
    // a home directory other accounts may write. Say so rather than report a
    // success the person then spends an evening on.
    let policy = crate::ssh_login::SshdPolicy::read();
    let relaxed = crate::ssh_login::allow_strict_modes(&home);
    let blockers = crate::ssh_login::blockers(name, &home, Some(user.shell.as_str()), &policy);

    Ok(json!({
        "user": name,
        "private_key": private_key,
        "public_key": public_key,
        "fingerprint": fingerprint,
        "ssh_port": policy.port,
        "blockers": blockers,
        "repaired_paths": relaxed,
    }))
}

const NOBODY_UID: u32 = 65534;
const ADMIN_GROUPS: &[&str] = &["sudo", "admin", "wheel"];

struct PasswdEntry {
    name: String,
    uid: u32,
    gid: u32,
    gecos: String,
    home: String,
    shell: String,
}

fn passwd_entries() -> Result<Vec<PasswdEntry>, String> {
    let text = accounts()
        .list(AccountList::Passwd)
        .map_err(|e| format!("read /etc/passwd: {e}"))?;
    Ok(text
        .lines()
        .filter_map(|line| {
            let fields: Vec<&str> = line.split(':').collect();
            if fields.len() < 7 {
                return None;
            }
            Some(PasswdEntry {
                name: fields[0].to_string(),
                uid: fields[2].parse().ok()?,
                gid: fields[3].parse().ok()?,
                gecos: fields[4].to_string(),
                home: fields[5].to_string(),
                shell: fields[6].to_string(),
            })
        })
        .filter(|entry| entry.uid == 0 || (entry.uid >= 1000 && entry.uid != NOBODY_UID))
        .collect())
}

/// name -> (password locked, has a usable password)
fn shadow_states() -> BTreeMap<String, (bool, bool)> {
    let Ok(text) = accounts().list(AccountList::Shadow) else {
        return BTreeMap::new();
    };
    text.lines()
        .filter_map(|line| {
            let mut fields = line.split(':');
            let name = fields.next()?.to_string();
            let hash = fields.next().unwrap_or("");
            let locked = hash.starts_with('!');
            let usable = hash.trim_start_matches('!');
            let has_password = !usable.is_empty() && usable != "*";
            Some((name, (locked, has_password)))
        })
        .collect()
}

fn admin_members() -> BTreeSet<String> {
    let Ok(text) = accounts().list(AccountList::Group) else {
        return BTreeSet::new();
    };
    text.lines()
        .filter_map(|line| {
            let fields: Vec<&str> = line.split(':').collect();
            (fields.len() >= 4 && ADMIN_GROUPS.contains(&fields[0])).then(|| fields[3])
        })
        .flat_map(|members| members.split(',').map(str::trim).filter(|m| !m.is_empty()))
        .map(str::to_string)
        .collect()
}

/// name -> number of open login sessions (from `who`).
fn session_counts() -> BTreeMap<String, usize> {
    let mut counts = BTreeMap::new();
    if let Ok(output) = Command::new("who").output() {
        for line in String::from_utf8_lossy(&output.stdout).lines() {
            if let Some(name) = line.split_whitespace().next() {
                *counts.entry(name.to_string()).or_insert(0) += 1;
            }
        }
    }
    counts
}

fn authorized_key_count(home: &str) -> usize {
    fs::read_to_string(Path::new(home).join(".ssh/authorized_keys"))
        .map(|text| {
            text.lines()
                .filter(|line| !line.trim().is_empty() && !line.trim_start().starts_with('#'))
                .count()
        })
        .unwrap_or(0)
}

pub fn allowed_shells() -> Vec<String> {
    let mut shells: Vec<String> = fs::read_to_string("/etc/shells")
        .unwrap_or_default()
        .lines()
        .map(str::trim)
        .filter(|line| line.starts_with('/') && Path::new(line).is_file())
        .map(str::to_string)
        .collect();
    let nologin = ["/usr/sbin/nologin", "/sbin/nologin"]
        .into_iter()
        .find(|path| Path::new(path).is_file())
        .unwrap_or("/usr/sbin/nologin");
    shells.push(nologin.to_string());
    shells.sort();
    shells.dedup();
    shells
}

/// One entry per real shell for the picker. On usrmerge systems /bin is a
/// link to /usr/bin, so /etc/shells names each shell twice; keep the /bin
/// spelling, the one useradd writes. Only the directory is resolved, so
/// /bin/sh stays apart from the dash it points at.
pub fn display_shells() -> Vec<String> {
    let all = allowed_shells();
    let real_dir = |path: &str| -> String {
        let path = Path::new(path);
        let dir = path
            .parent()
            .map(|dir| fs::canonicalize(dir).unwrap_or_else(|_| dir.to_path_buf()));
        match (dir, path.file_name()) {
            (Some(dir), Some(name)) => dir.join(name).to_string_lossy().into_owned(),
            _ => path.to_string_lossy().into_owned(),
        }
    };
    dedup_shells(&all, real_dir)
}

/// Keeps the shortest spelling of each shell `resolve` maps to the same file.
fn dedup_shells(shells: &[String], resolve: impl Fn(&str) -> String) -> Vec<String> {
    let mut chosen: Vec<(String, String)> = Vec::new();
    for shell in shells {
        let real = resolve(shell);
        match chosen.iter_mut().find(|(seen, _)| *seen == real) {
            Some((_, kept)) if shell.len() < kept.len() => *kept = shell.clone(),
            Some(_) => {}
            None => chosen.push((real, shell.clone())),
        }
    }
    let mut kept: Vec<String> = chosen.into_iter().map(|(_, shell)| shell).collect();
    kept.sort();
    kept
}

pub fn list() -> Result<Value, String> {
    let shadow = shadow_states();
    let admins = admin_members();
    let sessions = session_counts();
    let users: Vec<Value> = passwd_entries()?
        .into_iter()
        .map(|entry| {
            let (password_locked, has_password) =
                shadow.get(&entry.name).copied().unwrap_or((false, false));
            json!({
                "name": entry.name,
                "uid": entry.uid,
                "gid": entry.gid,
                "comment": entry.gecos.split(',').next().unwrap_or(""),
                "home": entry.home,
                "shell": entry.shell,
                "can_login": can_login_shell(&entry.shell),
                "password_locked": password_locked,
                "has_password": has_password,
                "is_admin": entry.uid == 0 || admins.contains(&entry.name),
                "ssh_keys": authorized_key_count(&entry.home),
                "sessions": sessions.get(&entry.name).copied().unwrap_or(0),
            })
        })
        .collect();
    let policy = crate::ssh_login::SshdPolicy::read();

    Ok(json!({
        "users": users,
        "shells": display_shells(),
        "ssh_port": policy.port,
        "public_keys": policy.public_keys,
        "permit_root_login": policy.permit_root_login,
    }))
}


fn find_user(name: &str) -> Result<PasswdEntry, String> {
    passwd_entries()?
        .into_iter()
        .find(|entry| entry.name == name)
        .ok_or_else(|| format!("{name} is not a manageable login user."))
}

pub fn set_shell(name: &str, shell: &str) -> Result<String, String> {
    let user = find_user(name)?;
    if !allowed_shells().iter().any(|allowed| allowed == shell) {
        return Err("That shell is not installed on this server.".into());
    }
    if user.uid == 0 && !can_login_shell(shell) {
        return Err("root must keep a login shell, or the server can become unrecoverable.".into());
    }
    accounts()
        .set_shell(name, shell)
        .map_err(|e| e.to_string())?;
    Ok(if can_login_shell(shell) {
        format!("{name} can now log in ({shell}).")
    } else {
        format!("{name} can no longer open a shell.")
    })
}

pub fn set_password_lock(name: &str, locked: bool) -> Result<String, String> {
    find_user(name)?;
    accounts().lock(name, locked).map_err(|e| e.to_string())?;
    Ok(format!(
        "Password login {} for {name}.",
        if locked { "locked" } else { "unlocked" }
    ))
}

pub fn set_password(name: &str, password: &str) -> Result<String, String> {
    find_user(name)?;
    if password.chars().count() < 6 || password.chars().count() > 128 {
        return Err("Password must be 6 to 128 characters.".into());
    }
    if password.contains(['\n', '\r', ':']) {
        return Err("Password cannot contain new lines or ':'.".into());
    }
    accounts()
        .set_password(name, password)
        .map_err(|e| e.to_string())?;
    Ok(format!("Password updated for {name}."))
}

/// Ends interactive login sessions only — site PHP-FPM workers and cron jobs
/// run as the same user but outside logind sessions, so they keep running.
pub fn end_sessions(name: &str) -> Result<String, String> {
    let user = find_user(name)?;
    if user.uid == 0 {
        return Err("Ending root sessions from the panel is not allowed.".into());
    }
    accounts().end_sessions(name).map_err(|e| e.to_string())?;
    Ok(format!("Login sessions ended for {name}."))
}

#[cfg(test)]
mod tests {
    #[test]
    fn usrmerge_duplicates_collapse_to_bin() {
        let shells: Vec<String> = [
            "/bin/bash",
            "/bin/rbash",
            "/bin/sh",
            "/usr/bin/bash",
            "/usr/bin/dash",
            "/usr/bin/rbash",
            "/usr/bin/sh",
            "/usr/sbin/nologin",
        ]
        .iter()
        .map(|s| s.to_string())
        .collect();
        let merged = |path: &str| {
            path.replacen("/bin/", "/usr/bin/", 1)
                .replacen("/usr/usr/", "/usr/", 1)
        };
        assert_eq!(
            super::dedup_shells(&shells, merged),
            [
                "/bin/bash",
                "/bin/rbash",
                "/bin/sh",
                "/usr/bin/dash",
                "/usr/sbin/nologin"
            ]
        );
    }

    use super::*;

    #[test]
    fn nologin_shells_cannot_log_in() {
        assert!(!can_login_shell("/usr/sbin/nologin"));
        assert!(!can_login_shell("/bin/false"));
        assert!(!can_login_shell(""));
        assert!(can_login_shell("/bin/bash"));
    }
}
