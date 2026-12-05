//! One account's `~/.ssh/authorized_keys`: reading the keys in it, installing
//! one, and revoking one.
//!
//! Websites and server login accounts both keep keys this way, and a second
//! copy of this logic is how one of them ends up locking an account out of
//! its own server, so both go through here.

use crate::platform::fs::FileMode;
use serde_json::{Value, json};
use std::{
    fs::{self, OpenOptions},
    io::Write,
    path::{Path, PathBuf},
    process::Command,
    sync::{Mutex, MutexGuard},
};

/// `authorized_keys` is read, changed and written back as a whole. Two
/// requests doing that at once would lose one of the two changes, so every
/// writer takes this lock first.
static LOCK: Mutex<()> = Mutex::new(());

fn lock() -> MutexGuard<'static, ()> {
    // A panic in an earlier writer poisons the lock but leaves no state of
    // ours behind: the file on disk is whatever it last was.
    LOCK.lock().unwrap_or_else(|error| error.into_inner())
}

fn ssh_keygen() -> PathBuf {
    crate::platform::paths().binary_or_name(crate::platform::paths::Tool::SshKeygen)
}

/// `ssh-keygen -lf` for one `authorized_keys` line, or `None` when it cannot
/// be read as a key.
pub fn fingerprint(scratch: &Path, line: &str) -> Option<String> {
    let file = scratch.join("key.pub");
    fs::write(&file, line).ok()?;
    let output = Command::new(ssh_keygen()).arg("-lf").arg(&file).output().ok()?;
    output
        .status
        .success()
        .then(|| String::from_utf8_lossy(&output.stdout).trim().to_string())
}

/// The `SHA256:…` (or `MD5:…`) token out of an `ssh-keygen -lf` line, so a key
/// can be named by its hash alone and not by the whole line, whose size and
/// comment fields the panel has no reason to keep byte-exact.
pub fn fingerprint_hash(fingerprint: &str) -> Option<String> {
    fingerprint
        .split_whitespace()
        .find(|token| token.starts_with("SHA256:") || token.starts_with("MD5:"))
        .map(str::to_string)
}

/// A scratch directory for the `ssh-keygen -lf` calls of one request: one for
/// the whole file, not one per key.
fn scratch_dir() -> Result<tempfile::TempDir, String> {
    tempfile::Builder::new()
        .prefix("dpanel-ssh-keys-")
        .tempdir_in(crate::platform::paths().temp_dir())
        .map_err(|error| format!("Unable to create temporary key directory: {error}"))
}

/// The `.ssh` directory and `authorized_keys` path under `home`, with the
/// directory created.
///
/// A symlink at either place would let whoever planted it have the key
/// written somewhere else, or read a file the account cannot read, so both
/// are refused rather than followed.
fn resolve(home: &Path) -> Result<(PathBuf, PathBuf), String> {
    if !home.is_dir() {
        return Err("The account's home directory does not exist.".into());
    }
    let ssh_dir = home.join(".ssh");
    if fs::symlink_metadata(&ssh_dir).is_ok_and(|metadata| metadata.file_type().is_symlink()) {
        return Err("Refusing to use a symbolic .ssh directory.".into());
    }
    fs::create_dir_all(&ssh_dir)
        .map_err(|error| format!("Unable to create .ssh directory: {error}"))?;
    let authorized_keys = ssh_dir.join("authorized_keys");
    if fs::symlink_metadata(&authorized_keys)
        .is_ok_and(|metadata| metadata.file_type().is_symlink())
    {
        return Err("Refusing to use a symbolic authorized_keys file.".into());
    }
    Ok((ssh_dir, authorized_keys))
}

/// `chown` to the account, except on a one-user profile where the panel is
/// the only account there is, then `chmod`.
fn secure(owner: &str, path: &Path, mode: FileMode) -> Result<(), String> {
    let files = crate::platform::files();
    if !crate::platform::current().one_user() {
        let id = crate::platform::accounts().lookup(owner).map_err(|error| error.to_string())?;
        files
            .set_owner(path, &id)
            .map_err(|error| format!("Unable to set SSH key ownership: {error}"))?;
    }
    files
        .set_mode(path, mode)
        .map_err(|error| format!("Unable to set SSH key permissions: {error}"))?;
    Ok(())
}

/// The key lines of `authorized_keys`, each with its fingerprint. A line
/// `ssh-keygen` will not read is still listed, with no fingerprint, because a
/// key that can log in must never be invisible on the page.
pub fn list(home: &Path) -> Vec<Value> {
    let contents = fs::read_to_string(home.join(".ssh").join("authorized_keys")).unwrap_or_default();
    let Ok(scratch) = scratch_dir() else {
        return Vec::new();
    };
    key_lines(&contents)
        .map(|line| json!({"public_key": line, "fingerprint": fingerprint(scratch.path(), line)}))
        .collect()
}

/// How many keys are installed, without spawning `ssh-keygen` for each one.
pub fn count(home: &Path) -> usize {
    let contents = fs::read_to_string(home.join(".ssh").join("authorized_keys")).unwrap_or_default();
    key_lines(&contents).count()
}

/// The lines that carry a key: not the blank ones, not the comments.
fn key_lines(contents: &str) -> impl Iterator<Item = &str> {
    contents
        .lines()
        .map(str::trim)
        .filter(|line| !line.is_empty() && !line.starts_with('#'))
}

/// Appends a public key, unless that exact line is already there.
pub fn install(owner: &str, home: &Path, public_key: &str) -> Result<(), String> {
    let (ssh_dir, authorized_keys) = resolve(home)?;
    let _guard = lock();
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
    secure(owner, &ssh_dir, FileMode::PrivateDir)?;
    secure(owner, &authorized_keys, FileMode::Private)
}

/// Takes a key out of `authorized_keys`, named by fingerprint or by its exact
/// line, and returns how many lines went and what is left.
pub fn revoke(
    owner: &str,
    home: &Path,
    wanted_fingerprint: Option<&str>,
    wanted_public_key: Option<&str>,
) -> Result<(usize, Vec<Value>), String> {
    let wanted_hash = wanted_fingerprint
        .map(str::trim)
        .filter(|value| !value.is_empty())
        .and_then(fingerprint_hash);
    let wanted_line = wanted_public_key.map(str::trim).filter(|value| !value.is_empty());
    if wanted_hash.is_none() && wanted_line.is_none() {
        return Err("Name the key to revoke by its fingerprint or its public key.".into());
    }

    let (ssh_dir, authorized_keys) = resolve(home)?;
    let _guard = lock();
    let contents = fs::read_to_string(&authorized_keys).unwrap_or_default();
    let scratch = scratch_dir()?;

    let (kept, removed) =
        partition(&contents, wanted_hash.as_deref(), wanted_line, scratch.path());
    if removed == 0 {
        return Err("That key is not installed for this account.".into());
    }
    write(owner, &ssh_dir, &authorized_keys, &kept)?;

    let remaining = kept
        .iter()
        .map(String::as_str)
        .map(str::trim)
        .filter(|line| !line.is_empty() && !line.starts_with('#'))
        .map(|line| json!({"public_key": line, "fingerprint": fingerprint(scratch.path(), line)}))
        .collect();
    Ok((removed, remaining))
}

/// Splits `authorized_keys` into the lines that stay and a count of those
/// revoked. Blank lines and comments carry no key, so they are kept as they
/// are; every other line is matched by its exact text or by its fingerprint.
fn partition(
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
fn write(
    owner: &str,
    ssh_dir: &Path,
    authorized_keys: &Path,
    lines: &[String],
) -> Result<(), String> {
    let suffix = crate::app::random_hex(12)
        .map_err(|error| format!("Unable to create temporary key path: {error}"))?;
    let temporary = ssh_dir.join(format!(".authorized_keys.dpanel-{suffix}"));
    let body: String = lines.iter().map(|line| format!("{line}\n")).collect();
    let written = fs::write(&temporary, &body)
        .map_err(|error| format!("Unable to write authorized_keys: {error}"))
        .and_then(|_| secure(owner, &temporary, FileMode::Private))
        .and_then(|_| {
            fs::rename(&temporary, authorized_keys)
                .map_err(|error| format!("Unable to replace authorized_keys: {error}"))
        });
    if written.is_err() {
        let _ = fs::remove_file(&temporary);
    }
    written?;
    secure(owner, ssh_dir, FileMode::PrivateDir)?;
    secure(owner, authorized_keys, FileMode::Private)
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

        let (kept, removed) = partition(&contents, None, Some(KEY_A), &scratch);

        assert_eq!(removed, 1);
        assert_eq!(kept, vec!["# managed by dpanel".to_string(), String::new(), KEY_B.to_string()]);
    }

    #[test]
    fn a_line_that_is_not_there_removes_nothing() {
        let scratch = std::env::temp_dir();
        let contents = format!("{KEY_A}\n");

        let (kept, removed) = partition(&contents, None, Some(KEY_B), &scratch);

        assert_eq!(removed, 0);
        assert_eq!(kept, vec![KEY_A.to_string()]);
    }

    #[test]
    fn the_same_key_installed_twice_goes_in_one_revoke() {
        let scratch = std::env::temp_dir();
        let contents = format!("{KEY_A}\n{KEY_B}\n  {KEY_A}  \n");

        let (kept, removed) = partition(&contents, None, Some(KEY_A), &scratch);

        assert_eq!(removed, 2);
        assert_eq!(kept, vec![KEY_B.to_string()]);
    }

    #[test]
    fn comments_and_blank_lines_are_not_counted_as_keys() {
        assert_eq!(key_lines("# note\n\n  \n").count(), 0);
        assert_eq!(key_lines(&format!("# note\n{KEY_A}\n\n{KEY_B}\n")).count(), 2);
    }
}
