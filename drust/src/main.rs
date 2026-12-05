mod admin;
mod api;
mod app;
mod authorized_keys;
mod cron;
mod database;
mod dns_lookup;
mod docker;
mod edge_gateway;
mod fail2ban;
mod filemanager;
mod health;
mod installer;
mod laravel_queue;
mod local_dev;
mod local_llm;
mod php;
mod platform;
mod pgadmin_sso;
mod php_config;
mod runtimes;
mod mongo_admin;
mod mongodb;
mod service_toggle;
mod ssh_login;
mod sso_ticket;
mod postgresql;
mod script;
mod scripts;
mod login_users;
mod security;
mod security_scan;
mod ssl;
mod supervise;
mod upload_scan;
mod vhost;
mod vhost_ops;

fn main() -> std::process::ExitCode {
    let args = std::env::args().skip(1).collect::<Vec<_>>();
    // Before any logging: the worker's stdout carries its answers.
    if args.first().map(String::as_str) == Some("waf-worker") {
        let rules = args.get(1).map(std::path::PathBuf::from).unwrap_or_else(platform::waf::rules_file);
        return match edge_gateway::run_waf_worker(&rules) {
            Ok(()) => std::process::ExitCode::from(0),
            Err(error) => {
                eprintln!("waf-worker: {error}");
                std::process::ExitCode::from(1)
            }
        };
    }
    tracing_subscriber::fmt::init();
    if args.first().map(String::as_str) == Some("runtime") {
        return runtimes::cli(&args[1..]);
    }
    match args.first().map(String::as_str) {
        Some("supervise") => return supervise::supervise(&args[1..]),
        Some("service") => return supervise::service(&args[1..]),
        Some("autostart") => return supervise::autostart(&args[1..]),
        Some("hosts") => return local_dev::hosts_cli(&args[1..]),
        Some("local-ca") => return local_dev::local_ca_cli(&args[1..]),
        _ => {}
    }
    if args.first().map(String::as_str) == Some("edge-gateway") {
        // DRUST_HTTP_BIND is the canonical public listener. Keep the old
        // variable as a fallback for existing installations during upgrades.
        let bind = std::env::var("DRUST_HTTP_BIND")
            .or_else(|_| std::env::var("DRUST_EDGE_GATEWAY_BIND"))
            .unwrap_or_else(|_| "0.0.0.0:80".to_string());
        return match edge_gateway::serve_gateway(&bind) {
            Ok(()) => std::process::ExitCode::from(0),
            Err(error) => {
                eprintln!("{error}");
                std::process::ExitCode::from(1)
            }
        };
    }
    if args.first().map(String::as_str) == Some("demo-server") {
        let mut http_bind = "127.0.0.1:8088".to_string();
        let mut https_bind = "127.0.0.1:8443".to_string();
        let mut cert_path: Option<String> = None;
        let mut key_path: Option<String> = None;
        let mut iter = args.into_iter().skip(1);
        while let Some(arg) = iter.next() {
            match arg.as_str() {
                "--http" => {
                    if let Some(value) = iter.next() {
                        http_bind = value;
                    }
                }
                "--https" => {
                    if let Some(value) = iter.next() {
                        https_bind = value;
                    }
                }
                "--cert" => {
                    if let Some(value) = iter.next() {
                        cert_path = Some(value);
                    }
                }
                "--key" => {
                    if let Some(value) = iter.next() {
                        key_path = Some(value);
                    }
                }
                other => {
                    eprintln!("Unknown demo-server option: {other}");
                    return std::process::ExitCode::from(1);
                }
            }
        }

        let result = if let (Some(cert), Some(key)) = (cert_path, key_path) {
            let tls_runtime = edge_gateway::default_tls_runtime();
            eprintln!(
                "TLS runtime prepared: cert_dir={}, key_dir={}",
                tls_runtime.cert_dir.display(),
                tls_runtime.key_dir.display()
            );
            let tls = edge_gateway::TlsListenerConfig::new(
                https_bind,
                http_bind.clone(),
                edge_gateway::sample_tls_store(cert.into(), key.into()),
            );
            edge_gateway::serve_demo_with_tls(
                edge_gateway::sample_snapshot(),
                edge_gateway::sample_dispatch_context(),
                edge_gateway::SnapshotCacheConfig::fast(),
                edge_gateway::DbSnapshotConfig::new(),
                &http_bind,
                tls,
            )
        } else {
            edge_gateway::serve_demo_with_tls(
                edge_gateway::sample_snapshot(),
                edge_gateway::sample_dispatch_context(),
                edge_gateway::SnapshotCacheConfig::fast(),
                edge_gateway::DbSnapshotConfig::new(),
                &http_bind,
                edge_gateway::scaffold_tls_listener_config(&https_bind, &http_bind),
            )
        };
        return match result {
            Ok(()) => std::process::ExitCode::from(0),
            Err(error) => {
                eprintln!("{error}");
                std::process::ExitCode::from(1)
            }
        };
    }
    api::serve(args)
}
