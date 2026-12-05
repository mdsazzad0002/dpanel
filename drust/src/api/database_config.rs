use std::{
    fs,
    path::{Path, PathBuf},
    sync::Arc,
    time::{SystemTime, UNIX_EPOCH},
};

use axum::{
    Router,
    extract::{Json, State},
    response::{IntoResponse, Response},
    routing::post,
};
use serde::Deserialize;
use crate::platform::{self, fs::FileMode};

use crate::api::{ApiResponse, ApiState, check_token};

pub fn routes() -> Router<Arc<ApiState>> {
    Router::new().route("/api/v1/database-config", post(handle))
}

#[derive(Deserialize)]
struct Request {
    site_owner: String,
    framework: String,
    config_path: String,
    database_name: String,
    database_user: String,
    database_password: String,
    database_host: Option<String>,
    database_port: Option<u16>,
    /// "mariadb" (default), "postgresql" or "sqlite".
    engine: Option<String>,
}

#[derive(Clone, Copy, Debug, PartialEq)]
enum Engine {
    Mariadb,
    Postgresql,
    /// A single file inside the site owner's home: no host, port or login.
    Sqlite,
}

impl Engine {
    fn parse(value: Option<&str>) -> Result<Self, String> {
        match value.unwrap_or("mariadb") {
            "mariadb" | "mysql" => Ok(Self::Mariadb),
            "postgresql" => Ok(Self::Postgresql),
            "sqlite" => Ok(Self::Sqlite),
            _ => Err("Unsupported database engine.".into()),
        }
    }

    fn default_port(self) -> u16 {
        match self {
            Self::Mariadb => 3306,
            Self::Postgresql => 5432,
            // SQLite has no server; the port is written but never used.
            Self::Sqlite => 0,
        }
    }

    /// The driver name each framework expects for this engine.
    fn driver(self, framework: &str) -> &'static str {
        match (framework, self) {
            ("laravel", Self::Mariadb) => "mysql",
            ("laravel", Self::Postgresql) => "pgsql",
            ("laravel", Self::Sqlite) => "sqlite",
            ("codeigniter4", Self::Mariadb) => "MySQLi",
            ("codeigniter4", Self::Postgresql) => "Postgre",
            ("codeigniter4", Self::Sqlite) => "SQLite3",
            (_, Self::Mariadb) => "mysqli",
            (_, Self::Postgresql) => "postgre",
            (_, Self::Sqlite) => "sqlite3",
        }
    }
}

async fn handle(
    State(state): State<Arc<ApiState>>,
    headers: axum::http::HeaderMap,
    Json(request): Json<Request>,
) -> Response {
    if let Err(error) = check_token(&state, &headers) {
        return error.into_response();
    }
    match apply(&request) {
        Ok(backup) => ApiResponse::ok_data(
            "Database configuration connected.",
            serde_json::json!({"backup_path": backup}),
        )
        .into_response(),
        Err(error) => ApiResponse::error(&error).into_response(),
    }
}

fn apply(request: &Request) -> Result<PathBuf, String> {
    validate(request)?;
    let engine = Engine::parse(request.engine.as_deref())?;
    ensure_engine_supported(&request.framework, engine)?;
    let path = PathBuf::from(&request.config_path);
    let original = if path.is_file() {
        fs::read_to_string(&path)
            .map_err(|error| format!("Unable to read project configuration: {error}"))?
    } else if request.framework == "codeigniter4" {
        let template = path.with_file_name("env");
        fs::read_to_string(&template).map_err(|error| {
            format!("CodeIgniter .env and env template are unavailable: {error}")
        })?
    } else {
        return Err("Project configuration file does not exist.".into());
    };
    let stamp = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_err(|error| error.to_string())?
        .as_secs();
    let backup_dir = crate::platform::paths().site_home(&request.site_owner).join(".dpanel").join("backups");
    fs::create_dir_all(&backup_dir)
        .map_err(|error| format!("Unable to create protected backup directory: {error}"))?;
    platform::files().set_mode(&backup_dir, FileMode::PrivateDir)
        .map_err(|error| format!("Unable to protect backup directory: {error}"))?;
    let backup = backup_dir.join(format!(
        "{}-{}-{stamp}.bak",
        request.framework,
        path.file_name()
            .and_then(|name| name.to_str())
            .unwrap_or("config")
    ));
    fs::write(&backup, &original)
        .map_err(|error| format!("Unable to back up project configuration: {error}"))?;
    platform::files().set_mode(&backup, FileMode::Private)
        .map_err(|error| format!("Unable to protect configuration backup: {error}"))?;

    let host = request
        .database_host
        .as_deref()
        .filter(|value| !value.trim().is_empty())
        .unwrap_or("127.0.0.1");
    let port = request
        .database_port
        .unwrap_or(engine.default_port())
        .to_string();
    let driver = engine.driver(&request.framework);
    let updated = match request.framework.as_str() {
        // SQLite reads only the driver and the file path; the host, port and
        // login lines in the project's .env are left as they are.
        "laravel" if engine == Engine::Sqlite => update_env(
            original,
            &[
                ("DB_CONNECTION", driver),
                ("DB_DATABASE", &request.database_name),
            ],
        ),
        "laravel" => update_env(
            original,
            &[
                ("DB_CONNECTION", driver),
                ("DB_HOST", host),
                ("DB_PORT", &port),
                ("DB_DATABASE", &request.database_name),
                ("DB_USERNAME", &request.database_user),
                ("DB_PASSWORD", &request.database_password),
            ],
        ),
        "wordpress" => update_wordpress(original, request, host)?,
        "codeigniter4" => update_codeigniter4(original, request, host, &port, driver),
        "codeigniter3" if is_env_file(&path) => {
            update_codeigniter3_env(original, request, host, &port, driver)
        }
        "codeigniter3" => update_codeigniter3(original, request, host, &port, driver)?,
        _ => return Err("Only Laravel, WordPress, and CodeIgniter projects are supported.".into()),
    };
    fs::write(&path, updated)
        .map_err(|error| format!("Unable to update project database configuration: {error}"))?;
    Ok(backup)
}

/// Point a site restored from another panel's backup at its database, with
/// the same backup-then-rewrite as the Connect Database action.
pub(super) fn connect_restored(
    site_owner: &str,
    framework: &str,
    config_path: &Path,
    database: &str,
    user: &str,
    password: &str,
) -> Result<PathBuf, String> {
    apply(&Request {
        site_owner: site_owner.to_string(),
        framework: framework.to_string(),
        config_path: config_path.to_string_lossy().into_owned(),
        database_name: database.to_string(),
        database_user: user.to_string(),
        database_password: password.to_string(),
        database_host: None,
        database_port: None,
        engine: None,
    })
}

/// The database name a project's config uses, when it can be read.
pub(super) fn referenced_database(framework: &str, config: &str) -> Option<String> {
    let quoted = |text: &str| -> Option<String> {
        let start = text.find(['\'', '"'])?;
        let quote = text[start..].chars().next()?;
        let rest = &text[start + 1..];
        Some(rest[..rest.find(quote)?].to_string())
    };
    let env = |key: &str| -> Option<String> {
        config.lines().map(str::trim).find_map(|line| {
            let (k, v) = line.split_once('=')?;
            (k.trim() == key).then(|| v.trim().trim_matches(['\'', '"']).to_string())
        })
    };
    let value = match framework {
        "wordpress" => config.lines().find_map(|line| {
            let at = line
                .find("'DB_NAME'")
                .or_else(|| line.find("\"DB_NAME\""))?;
            quoted(&line[at + 9..])
        }),
        "laravel" => env("DB_DATABASE"),
        "codeigniter4" => env("database.default.database"),
        "codeigniter3" => env("DB_DATABASE").or_else(|| {
            config.lines().find_map(|line| {
                let at = line.find("'database'")?;
                let arrow = line[at..].find("=>")?;
                quoted(&line[at + arrow + 2..])
            })
        }),
        _ => None,
    };
    value.filter(|v| !v.is_empty())
}

fn ensure_engine_supported(framework: &str, engine: Engine) -> Result<(), String> {
    if matches!(engine, Engine::Postgresql | Engine::Sqlite) && framework == "wordpress" {
        return Err("WordPress only runs on MySQL/MariaDB; choose a MariaDB database.".into());
    }
    Ok(())
}

fn validate(request: &Request) -> Result<(), String> {
    let engine = Engine::parse(request.engine.as_deref())?;
    let valid_owner = request
        .site_owner
        .chars()
        .enumerate()
        .all(|(index, value)| {
            value.is_ascii_lowercase()
                || value.is_ascii_digit()
                || value == '_'
                || (value == '-' && index > 0)
        });
    if request.site_owner.is_empty() || !valid_owner {
        return Err("Invalid website owner.".into());
    }
    let path = Path::new(&request.config_path);
    if !path.starts_with(crate::platform::paths().site_home(&request.site_owner))
        || path
            .components()
            .any(|part| matches!(part, std::path::Component::ParentDir))
    {
        return Err("Configuration path is outside the website owner's home.".into());
    }
    let expected: &[&str] = match request.framework.as_str() {
        "laravel" | "codeigniter4" => &[".env"],
        "wordpress" => &["wp-config.php"],
        // CI3 projects that load a root .env (phpdotenv) keep credentials there.
        "codeigniter3" => &["database.php", ".env"],
        _ => return Err("Unsupported project type.".into()),
    };
    if !path
        .file_name()
        .and_then(|name| name.to_str())
        .is_some_and(|name| expected.contains(&name))
    {
        return Err("Unexpected project configuration file.".into());
    }
    if !path.is_file()
        && !(request.framework == "codeigniter4" && path.with_file_name("env").is_file())
    {
        return Err("Project configuration file does not exist.".into());
    }
    if engine == Engine::Sqlite {
        // SQLite has no user or password to check, only its file.
        return validate_sqlite_file(&request.site_owner, &request.database_name);
    }
    for (value, label) in [
        (&request.database_name, "database name"),
        (&request.database_user, "database user"),
    ] {
        if value.is_empty()
            || value.len() > 64
            || !value
                .bytes()
                .all(|byte| byte.is_ascii_alphanumeric() || byte == b'_')
        {
            return Err(format!("Invalid {label}."));
        }
    }
    if request.database_password.is_empty() {
        return Err("Database password is empty.".into());
    }
    Ok(())
}

/// The SQLite "database name" is the file itself: it has to sit inside the
/// site owner's home and already exist.
fn validate_sqlite_file(site_owner: &str, database_name: &str) -> Result<(), String> {
    let file = Path::new(database_name);
    if !file.is_absolute()
        || !file.starts_with(crate::platform::paths().site_home(site_owner))
        || file
            .components()
            .any(|part| matches!(part, std::path::Component::ParentDir))
        || file.extension().and_then(|value| value.to_str()) != Some("sqlite")
    {
        return Err("Invalid SQLite database file.".into());
    }
    if !file.is_file() {
        return Err("SQLite database file does not exist.".into());
    }
    Ok(())
}

fn env_value(value: &str) -> String {
    if value
        .bytes()
        .all(|byte| byte.is_ascii_alphanumeric() || b"._-".contains(&byte))
    {
        return value.to_string();
    }
    format!(
        "\"{}\"",
        value
            .replace('\\', "\\\\")
            .replace('"', "\\\"")
            .replace('$', "\\$")
    )
}

fn update_env(mut text: String, values: &[(&str, &str)]) -> String {
    for (key, value) in values {
        let replacement = format!("{key}={}", env_value(value));
        let prefix = format!("{key}=");
        if let Some(old) = text
            .lines()
            .find(|line| line.trim_start().starts_with(&prefix))
            .map(str::to_owned)
        {
            text = text.replacen(&old, &replacement, 1);
        } else {
            if !text.ends_with('\n') {
                text.push('\n');
            }
            text.push_str(&replacement);
            text.push('\n');
        }
    }
    text
}

fn php_string(value: &str) -> String {
    value.replace('\\', "\\\\").replace('\'', "\\'")
}

fn update_wordpress(text: String, request: &Request, host: &str) -> Result<String, String> {
    let values = [
        ("DB_NAME", request.database_name.as_str()),
        ("DB_USER", request.database_user.as_str()),
        ("DB_PASSWORD", request.database_password.as_str()),
        ("DB_HOST", host),
    ];
    let mut output = text;
    for (key, value) in values {
        let replacement = format!("define( '{key}', '{}' );", php_string(value));
        let needle = format!("'{key}'");
        let old = output
            .lines()
            .find(|line| line.contains("define") && line.contains(&needle))
            .map(str::to_owned)
            .ok_or_else(|| format!("WordPress constant {key} was not found."))?;
        output = output.replacen(&old, &replacement, 1);
    }
    Ok(output)
}

fn update_codeigniter4(
    mut text: String,
    request: &Request,
    host: &str,
    port: &str,
    driver: &str,
) -> String {
    for (key, value) in [
        ("database.default.hostname", host),
        ("database.default.database", request.database_name.as_str()),
        ("database.default.username", request.database_user.as_str()),
        (
            "database.default.password",
            request.database_password.as_str(),
        ),
        ("database.default.DBDriver", driver),
        ("database.default.port", port),
    ] {
        let replacement = format!("{key} = {}", env_value(value));
        let existing = text
            .lines()
            .find(|line| {
                let normalized = line.trim().trim_start_matches('#').trim_start();
                normalized.starts_with(key) && normalized[key.len()..].trim_start().starts_with('=')
            })
            .map(str::to_owned);
        if let Some(old) = existing {
            text = text.replacen(&old, &replacement, 1);
        } else {
            if !text.ends_with('\n') {
                text.push('\n');
            }
            text.push_str(&replacement);
            text.push('\n');
        }
    }
    text
}

/// CodeIgniter 3's own default config template (shipped since CI 3.0) writes
/// `$db['default'] = array('hostname' => '...', ...)`, not the older exploded
/// `$db['default']['hostname'] = '...';` form. Real-world CI3 sites overwhelmingly
/// use the array-literal style, so both are matched here.
fn replace_ci3_setting(text: &str, key: &str, value: &str) -> Option<String> {
    let exploded_needle = format!("$db['default']['{key}']");
    if let Some(old) = text
        .lines()
        .find(|line| line.trim_start().starts_with(&exploded_needle))
        .map(str::to_owned)
    {
        let replacement = format!("{exploded_needle} = '{}';", php_string(value));
        return Some(text.replacen(&old, &replacement, 1));
    }

    for quote in ['\'', '"'] {
        let key_needle = format!("{quote}{key}{quote}");
        if let Some(old) = text
            .lines()
            .find(|line| {
                line.trim_start()
                    .strip_prefix(&key_needle)
                    .is_some_and(|rest| rest.trim_start().starts_with("=>"))
            })
            .map(str::to_owned)
        {
            let indent: String = old.chars().take_while(|c| c.is_whitespace()).collect();
            let terminator = if old.trim_end().ends_with(',') { "," } else { "" };
            let replacement =
                format!("{indent}{quote}{key}{quote} => '{}'{terminator}", php_string(value));
            return Some(text.replacen(&old, &replacement, 1));
        }
    }

    None
}

fn update_codeigniter3(
    mut text: String,
    request: &Request,
    host: &str,
    port: &str,
    driver: &str,
) -> Result<String, String> {
    for (key, value) in [
        ("hostname", host),
        ("username", request.database_user.as_str()),
        ("password", request.database_password.as_str()),
        ("database", request.database_name.as_str()),
        ("dbdriver", driver),
    ] {
        text = replace_ci3_setting(&text, key, value)
            .ok_or_else(|| format!("CodeIgniter database setting {key} was not found."))?;
    }
    text = match replace_ci3_setting(&text, "port", port) {
        Some(updated) => updated,
        None => {
            let port_line = format!("$db['default']['port'] = '{}';", php_string(port));
            if let Some(position) = text.rfind("?>") {
                text.insert_str(position, &format!("{port_line}\n"));
            } else {
                if !text.ends_with('\n') {
                    text.push('\n');
                }
                text.push_str(&port_line);
                text.push('\n');
            }
            text
        }
    };
    Ok(text)
}

fn is_env_file(path: &Path) -> bool {
    path.file_name().and_then(|name| name.to_str()) == Some(".env")
}

/// CI3 has no .env convention of its own: keep whichever key style the project
/// already uses (CI4-style `database.default.*` or `DB_*`, including common
/// aliases), and fall back to the Laravel-style `DB_*` names for missing keys.
fn update_codeigniter3_env(
    text: String,
    request: &Request,
    host: &str,
    port: &str,
    driver: &str,
) -> String {
    let uses_ci4_keys = text.lines().any(|line| {
        line.trim()
            .trim_start_matches('#')
            .trim_start()
            .starts_with("database.default.")
    });
    if uses_ci4_keys {
        return update_codeigniter4(text, request, host, port, driver);
    }
    let groups: [(&[&str], &str); 6] = [
        (&["DB_HOST", "DB_HOSTNAME"], host),
        (&["DB_PORT"], port),
        (&["DB_DATABASE", "DB_NAME"], request.database_name.as_str()),
        (&["DB_USERNAME", "DB_USER"], request.database_user.as_str()),
        (&["DB_PASSWORD", "DB_PASS"], request.database_password.as_str()),
        (&["DB_DRIVER", "DB_DBDRIVER", "DB_CONNECTION"], driver),
    ];
    let mut values: Vec<(&str, &str)> = Vec::new();
    for (keys, value) in groups {
        let present: Vec<&str> = keys
            .iter()
            .copied()
            .filter(|key| {
                let prefix = format!("{key}=");
                text.lines().any(|line| line.trim_start().starts_with(&prefix))
            })
            .collect();
        if present.is_empty() {
            values.push((keys[0], value));
        } else {
            values.extend(present.into_iter().map(|key| (key, value)));
        }
    }
    update_env(text, &values)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn request(framework: &str) -> Request {
        Request {
            site_owner: "example".into(),
            framework: framework.into(),
            config_path: "/home/example/config".into(),
            database_name: "app_db".into(),
            database_user: "app_user".into(),
            database_password: "s'ecret".into(),
            database_host: Some("127.0.0.1".into()),
            database_port: Some(3306),
            engine: None,
        }
    }

    #[test]
    fn sqlite_writes_only_the_driver_and_the_file_path() {
        assert_eq!(Engine::parse(Some("sqlite")).unwrap().driver("laravel"), "sqlite");
        let output = update_env(
            "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_DATABASE=app_db\nDB_USERNAME=app_user\n".into(),
            &[
                ("DB_CONNECTION", "sqlite"),
                ("DB_DATABASE", "/home/example/public_html/database/app.sqlite"),
            ],
        );
        assert!(output.contains("DB_CONNECTION=sqlite"));
        assert!(output.contains("DB_DATABASE=\"/home/example/public_html/database/app.sqlite\""));
        // The login lines are left alone; SQLite ignores them.
        assert!(output.contains("DB_USERNAME=app_user"));
    }

    #[test]
    fn sqlite_refuses_a_file_outside_the_owners_home_and_wordpress() {
        assert_eq!(
            validate_sqlite_file("example", "/etc/passwd.sqlite").unwrap_err(),
            "Invalid SQLite database file.",
        );
        assert_eq!(
            validate_sqlite_file("example", "/home/example/app.db").unwrap_err(),
            "Invalid SQLite database file.",
        );
        assert_eq!(
            validate_sqlite_file("example", "/home/example/missing.sqlite").unwrap_err(),
            "SQLite database file does not exist.",
        );

        assert!(ensure_engine_supported("wordpress", Engine::Sqlite).is_err());
        assert!(ensure_engine_supported("laravel", Engine::Sqlite).is_ok());
    }

    #[test]
    fn updates_codeigniter4_commented_env_values() {
        let output = update_codeigniter4(
            "# database.default.hostname = localhost\n".into(),
            &request("codeigniter4"),
            "db",
            "3306",
            "MySQLi",
        );
        assert!(output.contains("database.default.hostname = db"));
        assert!(output.contains("database.default.database = app_db"));
    }

    #[test]
    fn updates_codeigniter3_default_connection() {
        let input = [
            "hostname", "username", "password", "database", "dbdriver", "port",
        ]
        .map(|key| format!("$db['default']['{key}'] = '';"))
        .join("\n");
        let output = update_codeigniter3(input, &request("codeigniter3"), "db", "3306", "mysqli").unwrap();
        assert!(output.contains("$db['default']['database'] = 'app_db';"));
        assert!(output.contains("$db['default']['password'] = 's\\'ecret';"));
    }

    #[test]
    fn updates_codeigniter3_array_literal_connection() {
        // This is CodeIgniter 3's own shipped default config template, and
        // what real-world CI3 sites overwhelmingly use in practice.
        let input = "<?php\n\
            $active_group = 'default';\n\
            $query_builder = TRUE;\n\
            \n\
            $db['default'] = array(\n\
            \t'dsn'\t=> '',\n\
            \t'hostname' => '127.0.0.1',\n\
            \t'username' => 'old_user',\n\
            \t'password' => 'old_pass',\n\
            \t'database' => 'old_db',\n\
            \t'dbdriver' => 'mysqli',\n\
            \t'port' => 3306,\n\
            );\n";
        let output =
            update_codeigniter3(input.into(), &request("codeigniter3"), "db", "3307", "mysqli").unwrap();
        assert!(output.contains("'hostname' => 'db',"));
        assert!(output.contains("'database' => 'app_db',"));
        assert!(output.contains("'username' => 'app_user',"));
        assert!(output.contains("'password' => 's\\'ecret',"));
        assert!(output.contains("'dbdriver' => 'mysqli',"));
        assert!(output.contains("'port' => '3307',"));
    }

    #[test]
    fn updates_codeigniter3_env_keeping_existing_key_names() {
        let input = "APP_ENV=production\nDB_HOSTNAME=localhost\nDB_USER=old\nDB_PASS=old\nDB_NAME=old\n";
        let output = update_codeigniter3_env(input.into(), &request("codeigniter3"), "db", "3306", "mysqli");
        assert!(output.contains("DB_HOSTNAME=db\n"));
        assert!(output.contains("DB_USER=app_user\n"));
        assert!(output.contains("DB_PASS=\"s'ecret\"\n"));
        assert!(output.contains("DB_NAME=app_db\n"));
        assert!(output.contains("DB_PORT=3306\n"));
        assert!(output.contains("DB_DRIVER=mysqli\n"));
        assert!(!output.contains("DB_USERNAME="));
    }

    #[test]
    fn updates_codeigniter3_env_with_ci4_style_keys() {
        let input = "# database.default.hostname = localhost\n";
        let output = update_codeigniter3_env(input.into(), &request("codeigniter3"), "db", "3306", "mysqli");
        assert!(output.contains("database.default.hostname = db"));
        assert!(output.contains("database.default.database = app_db"));
        assert!(!output.contains("DB_HOST"));
    }

    #[test]
    fn each_framework_gets_the_driver_for_its_engine() {
        let pg = Engine::parse(Some("postgresql")).unwrap();
        let my = Engine::parse(None).unwrap();
        assert_eq!(pg.driver("laravel"), "pgsql");
        assert_eq!(my.driver("laravel"), "mysql");
        assert_eq!(pg.driver("codeigniter4"), "Postgre");
        assert_eq!(pg.driver("codeigniter3"), "postgre");
        assert_eq!(pg.default_port(), 5432);
        assert_eq!(my.default_port(), 3306);
        assert!(Engine::parse(Some("oracle")).is_err());
    }

    #[test]
    fn codeigniter4_postgres_driver_is_written() {
        let output = update_codeigniter4(String::new(), &request("codeigniter4"), "127.0.0.1", "5432", "Postgre");
        assert!(output.contains("database.default.DBDriver = Postgre"));
        assert!(output.contains("database.default.port = 5432"));
    }

    #[test]
    fn reads_the_database_a_config_uses() {
        let wordpress = "define( 'DB_NAME', 'bob_wp' );\ndefine('DB_USER', 'x');";
        assert_eq!(
            referenced_database("wordpress", wordpress).as_deref(),
            Some("bob_wp")
        );
        assert_eq!(
            referenced_database("laravel", "APP_NAME=x\nDB_DATABASE=\"shop\"\n").as_deref(),
            Some("shop")
        );
        let codeigniter = "$db['default'] = array(\n  'database' => 'ci_db',\n);";
        assert_eq!(
            referenced_database("codeigniter3", codeigniter).as_deref(),
            Some("ci_db")
        );
        assert_eq!(referenced_database("laravel", "DB_DATABASE=\n"), None);
    }

    #[test]
    fn wordpress_refuses_postgresql() {
        assert!(ensure_engine_supported("wordpress", Engine::Postgresql).is_err());
        assert!(ensure_engine_supported("wordpress", Engine::Mariadb).is_ok());
        assert!(ensure_engine_supported("laravel", Engine::Postgresql).is_ok());
    }
}
