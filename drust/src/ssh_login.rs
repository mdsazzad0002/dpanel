//! What sshd will actually do with a key the panel installs. Installing a key
//! is not the same as being able to log in: sshd may be refusing public keys
//! or root logins (the panel's own `99-dpanel.conf` can say so), the account's
//! shell may open no session, and `StrictModes` refuses a key whenever anyone
//! but its owner may write the home directory or `.ssh`. Every one of those
//! fails with the key sitting correctly in `authorized_keys`, so the panel
//! reports them instead of claiming success.

use std::path::Path;

use crate::platform::{account::can_login_shell, fs::FileMode};

/// sshd's effective settings, as `sshd -T` reports them.
#[derive(Clone, Debug)]
pub struct SshdPolicy {
    pub port: Option<u16>,
    pub public_keys: bool,
    /// `yes`, `no`, `prohibit-password` or `forced-commands-only`.
    pub permit_root_login: String,
    pub strict_modes: bool,
}

impl Default for SshdPolicy {
    /// What OpenSSH does when nothing says otherwise, used when `sshd -T`
    /// cannot be read: never claim a restriction the server may not have.
    fn default() -> Self {
        Self {
            port: None,
            public_keys: true,
            permit_root_login: "prohibit-password".into(),
            strict_modes: true,
        }
    }
}

impl SshdPolicy {
    /// Read the running configuration. Falls back to OpenSSH's own defaults.
    pub fn read() -> Self {
        let Some(text) = sshd_effective_config() else {
            return Self::default();
        };
        let value = |key: &str| -> Option<String> {
            text.lines().find_map(|line| {
                let mut parts = line.split_whitespace();
                (parts.next()? == key).then(|| parts.next().unwrap_or_default().to_string())
            })
        };
        let default = Self::default();

        Self {
            port: value("port").and_then(|port| port.parse().ok()),
            public_keys: value("pubkeyauthentication")
                .map_or(default.public_keys, |value| value != "no"),
            permit_root_login: value("permitrootlogin").unwrap_or(default.permit_root_login),
            strict_modes: value("strictmodes").map_or(default.strict_modes, |value| value != "no"),
        }
    }

    /// Whether this account could log in with a key at all, ignoring the
    /// files on disk: sshd's own policy for it.
    fn refuses(&self, name: &str) -> Option<String> {
        if !self.public_keys {
            return Some(
                "sshd has public key authentication turned off, so no installed key can log in \
                 (PubkeyAuthentication no)."
                    .into(),
            );
        }
        if name != "root" {
            return None;
        }
        match self.permit_root_login.as_str() {
            "no" => Some(
                "sshd refuses every root login, so this key cannot be used (PermitRootLogin no). \
                 Change it under Security → SSH, or install the key for a normal account instead."
                    .into(),
            ),
            "forced-commands-only" => Some(
                "sshd only runs forced commands as root, so an interactive login with this key is \
                 refused (PermitRootLogin forced-commands-only)."
                    .into(),
            ),
            _ => None,
        }
    }
}

fn sshd_effective_config() -> Option<String> {
    let output = std::process::Command::new(
        crate::platform::paths().binary_or_name(crate::platform::paths::Tool::Sshd),
    )
    .arg("-T")
    .output()
    .ok()?;

    output
        .status
        .success()
        .then(|| String::from_utf8_lossy(&output.stdout).to_ascii_lowercase())
}

/// Every reason a key installed for this account would still be refused, in
/// the order a person would act on them. Empty means the key should work.
pub fn blockers(name: &str, home: &Path, shell: Option<&str>, policy: &SshdPolicy) -> Vec<String> {
    let mut blockers = Vec::new();
    if let Some(refusal) = policy.refuses(name) {
        blockers.push(refusal);
    }
    match shell {
        Some(shell) if !can_login_shell(shell) => blockers.push(format!(
            "The account's shell is {shell}, which opens no session. Give it a login shell under \
             Security → Login Users."
        )),
        _ => {}
    }
    if policy.strict_modes {
        blockers.extend(strict_mode_problems(home));
    }
    blockers
}

/// Paths `StrictModes` would refuse: anyone but the owner may write them.
fn strict_mode_problems(home: &Path) -> Vec<String> {
    [home.to_path_buf(), home.join(".ssh")]
        .into_iter()
        .filter(|path| writable_by_others(path).unwrap_or(false))
        .map(|path| {
            format!(
                "{} may be written by other accounts, and sshd refuses a key behind such a path \
                 (StrictModes yes).",
                path.display()
            )
        })
        .collect()
}

/// `true` when the group or anyone else may write the path, `None` when the
/// path is missing or the OS has no such modes.
fn writable_by_others(path: &Path) -> Option<bool> {
    let metadata = std::fs::metadata(path).ok()?;
    let mode = crate::platform::files().mode_bits(&metadata)?;

    Some(mode & 0o022 != 0)
}

/// `.ssh` exists for keys alone, so its modes are always ours to set. A home
/// directory is not: an FTP-only account's home is a website's `public_html`,
/// which the site writes to, and taking the group's write away there would
/// break the website to fix a login nobody asked for. Such a home sits inside
/// another account's home, so only a home that does not is tightened; the
/// rest is reported by `blockers` and left to a person.
fn may_tighten_home(home: &Path) -> bool {
    let sites_root = crate::platform::paths().sites_root();

    // `/home/shop` is a home; `/home/shop/public_html` is a site's folder that
    // happens to be an FTP account's home.
    !home
        .parent()
        .is_some_and(|parent| parent != sites_root && parent.starts_with(sites_root))
}

/// Take away group and other write where `StrictModes` insists on it, and
/// where nothing else needs it. Returns the paths it changed, for the caller
/// to report. Anything deeper than `.ssh` is left alone.
pub fn allow_strict_modes(home: &Path) -> Vec<String> {
    let files = crate::platform::files();
    let mut paths = vec![home.join(".ssh")];
    if may_tighten_home(home) {
        paths.push(home.to_path_buf());
    }

    paths
        .into_iter()
        .filter_map(|path| {
            let metadata = std::fs::metadata(&path).ok()?;
            let mode = files.mode_bits(&metadata)?;
            if mode & 0o022 == 0 {
                return None;
            }
            files
                .set_mode(&path, FileMode::Raw(mode & !0o022))
                .is_ok()
                .then(|| path.display().to_string())
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn policy(permit_root: &str, public_keys: bool, strict: bool) -> SshdPolicy {
        SshdPolicy {
            port: Some(2002),
            public_keys,
            permit_root_login: permit_root.into(),
            strict_modes: strict,
        }
    }

    #[test]
    fn a_key_for_root_is_reported_as_refused_when_sshd_bars_root() {
        let home = std::path::Path::new("/root");
        let refused = blockers("root", home, Some("/bin/bash"), &policy("no", true, false));
        assert_eq!(refused.len(), 1);
        assert!(refused[0].contains("PermitRootLogin no"), "{refused:?}");

        // The very same account passes once sshd allows a key for it.
        assert!(
            blockers("root", home, Some("/bin/bash"), &policy("prohibit-password", true, false))
                .is_empty()
        );
        // And another account was never affected by the root setting.
        assert!(blockers("shop", home, Some("/bin/bash"), &policy("no", true, false)).is_empty());
    }

    #[test]
    fn public_keys_turned_off_and_a_shell_that_opens_nothing_are_both_reported() {
        let home = std::path::Path::new("/home/shop");
        let off = blockers("shop", home, Some("/bin/bash"), &policy("yes", false, false));
        assert_eq!(off.len(), 1);
        assert!(off[0].contains("PubkeyAuthentication no"), "{off:?}");

        let nologin = blockers("shop", home, Some("/usr/sbin/nologin"), &policy("yes", true, false));
        assert_eq!(nologin.len(), 1);
        assert!(nologin[0].contains("/usr/sbin/nologin"), "{nologin:?}");
    }

    #[test]
    fn a_home_other_accounts_may_write_is_reported_and_then_tightened() {
        if crate::platform::current().one_user() {
            return;
        }
        let home = std::env::temp_dir().join(format!("drust-ssh-login-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&home);
        std::fs::create_dir_all(home.join(".ssh")).unwrap();
        let files = crate::platform::files();
        files.set_mode(&home, FileMode::Raw(0o777)).unwrap();
        files.set_mode(&home.join(".ssh"), FileMode::Raw(0o777)).unwrap();

        let strict = policy("yes", true, true);
        assert_eq!(blockers("shop", &home, Some("/bin/bash"), &strict).len(), 2);
        // StrictModes off, and the same files are nobody's problem.
        assert!(blockers("shop", &home, Some("/bin/bash"), &policy("yes", true, false)).is_empty());

        let repaired = allow_strict_modes(&home);
        assert_eq!(repaired.len(), 2, "{repaired:?}");
        assert!(blockers("shop", &home, Some("/bin/bash"), &strict).is_empty());
        // Only the write bits went; the read and execute bits stayed.
        let mode = files.mode_bits(&std::fs::metadata(&home).unwrap()).unwrap();
        assert_eq!(mode & 0o777, 0o755);
        // Nothing to do the second time.
        assert!(allow_strict_modes(&home).is_empty());

        let _ = std::fs::remove_dir_all(&home);
    }

    #[test]
    fn a_home_that_is_really_a_website_folder_is_reported_but_never_tightened() {
        let sites_root = crate::platform::paths().sites_root();
        // An FTP-only account's home: a site's web root, which the site writes.
        assert!(!may_tighten_home(&sites_root.join("shop").join("public_html")));
        // A real home, and a login account outside the sites root.
        assert!(may_tighten_home(&sites_root.join("shop")));
        assert!(may_tighten_home(std::path::Path::new("/root")));
    }

    #[test]
    fn a_website_folder_home_keeps_its_modes_while_only_its_ssh_is_tightened() {
        if crate::platform::current().one_user() {
            return;
        }
        let sites_root = crate::platform::paths().sites_root();
        let site = sites_root.join(format!("drust-ssh-site-{}", std::process::id()));
        let home = site.join("public_html");
        let _ = std::fs::remove_dir_all(&site);
        if std::fs::create_dir_all(home.join(".ssh")).is_err() {
            return; // No write access to the sites root in this environment.
        }
        let files = crate::platform::files();
        files.set_mode(&home, FileMode::Raw(0o777)).unwrap();
        files.set_mode(&home.join(".ssh"), FileMode::Raw(0o777)).unwrap();

        let repaired = allow_strict_modes(&home);
        assert_eq!(repaired, vec![home.join(".ssh").display().to_string()]);
        // The site's own folder is untouched, so nothing it writes breaks.
        assert_eq!(files.mode_bits(&std::fs::metadata(&home).unwrap()).unwrap() & 0o777, 0o777);
        // And the person is still told why the key will not work.
        let strict = policy("yes", true, true);
        let left = blockers("ftp_shop", &home, Some("/bin/bash"), &strict);
        assert_eq!(left.len(), 1, "{left:?}");
        assert!(left[0].contains("public_html"), "{left:?}");

        let _ = std::fs::remove_dir_all(&site);
    }

    #[test]
    fn an_unreadable_sshd_config_claims_no_restriction() {
        let default = SshdPolicy::default();
        assert!(default.public_keys && default.port.is_none());
        assert!(blockers("root", std::path::Path::new("/root"), Some("/bin/bash"), &default).is_empty());
    }
}
