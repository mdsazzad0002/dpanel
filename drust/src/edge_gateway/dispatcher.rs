#![allow(dead_code)]

use axum::{
    body::Body,
    http::{HeaderValue, StatusCode, header},
    response::Response,
};
use axum::{extract::ConnectInfo, http::Request};
use crate::platform::{self, fs::FileMode};
use std::{
    fs,
    net::{IpAddr, SocketAddr},
    path::Path,
};

use super::{
    RouteAction, StaticAsset, StaticAssetBody, StaticFileConfig,
    ensure_node_process_running, ensure_python_process_running, execute_php_front_controller,
    forget_python_liveness, proxy_request_with_timeout, python_static_file,
    browser_cache_control, load_static_asset, normalize_request_path, proxy_request, resolve_route, resolve_static_path,
};

#[derive(Clone, Debug)]
pub struct DispatchContext {
    pub static_files: Option<StaticFileConfig>,
}

enum StaticPlan {
    Php,
    Asset(Result<StaticAsset, String>),
    Missing,
}

/// Decides how a static-route request is answered. Touches the disk, so it is
/// called from a blocking task.
fn plan_static_request(config: &StaticFileConfig, path: &str) -> StaticPlan {
    let has_front_controller = || config.document_root.join("index.php").is_file();
    // Prefer a PHP front controller for directory requests. This prevents a
    // leftover starter index.html from shadowing a real application
    // index.php in the same document root.
    if (path == "/" || path.ends_with('/')) && has_front_controller() {
        return StaticPlan::Php;
    }
    let exact_static_path = if is_php_path(path) {
        None
    } else {
        resolve_static_path(&config.document_root, path, &config.index_file, false)
    };
    if let Some(path_on_disk) = exact_static_path {
        return StaticPlan::Asset(load_static_asset(&path_on_disk));
    }
    if has_front_controller() {
        return StaticPlan::Php;
    }
    match resolve_static_path(&config.document_root, path, &config.index_file, config.spa_fallback) {
        Some(path_on_disk) => StaticPlan::Asset(load_static_asset(&path_on_disk)),
        None => StaticPlan::Missing,
    }
}

pub async fn dispatch(
    site: Option<&super::SiteConfig>,
    ctx: &DispatchContext,
    request: Request<Body>,
    proxy_client: &reqwest::Client,
) -> Response {
    let host = request
        .headers()
        .get("host")
        .and_then(|value| value.to_str().ok())
        .unwrap_or("");
    let path = normalize_request_path(request.uri().path());

    if path == "/__dpanel/brand-logo.png" {
        return brand_logo_response();
    }
    if path == "/__dpanel/favicon.ico" {
        return favicon_response();
    }
    if path == "/installer.sh" {
        return redirect_response(
            302,
            "https://raw.githubusercontent.com/mdsazzad0002/dpanel/main/installer.sh",
        );
    }

    let Some(site) = site else {
        if let Some(response) = shared_acme_challenge_response(&path) {
            return annotated_response(response, "", "acme-challenge");
        }
        return annotated_response(
            not_found_response(
                "Site not found",
                "We could not find a site that matches this domain.",
                host,
                &path,
            ),
            "",
            "",
        );
    };
    // A token of drust's own ACME client: answered before the site's IP
    // rules, runtime or state get a say, because the CA asks from anywhere.
    if let Some(response) = shared_acme_challenge_response(&path) {
        return annotated_response(
            response,
            site.hostnames.first().map(String::as_str).unwrap_or(""),
            "acme-challenge",
        );
    }
    if !local_panel_host_allowed(site, host, peer_ip(&request)) {
        return annotated_response(
            not_found_response(
                "Site not found",
                "We could not find a site that matches this domain.",
                host,
                &path,
            ),
            "",
            "",
        );
    }
    let client_ips = request_client_ips(&request);
    let explicitly_allowed = client_ips.iter().any(|ip| site.allowed_ips.contains(ip));
    let explicitly_banned = client_ips.iter().any(|ip| site.banned_ips.contains(ip));
    if (!site.allowed_ips.is_empty() && !explicitly_allowed)
        || (explicitly_banned && !explicitly_allowed)
    {
        return annotated_response(
            simple_response(StatusCode::FORBIDDEN, "IP address blocked for this website"),
            site.hostnames.first().map(String::as_str).unwrap_or(""),
            "",
        );
    }
    if site.scope == "system" && is_system_phpmyadmin_path(&path) {
        let mut response = handle_system_phpmyadmin(
            request,
            &path,
            site.php_version.as_deref(),
            site.hostnames.first().map(String::as_str).unwrap_or(""),
        )
        .await;
        // Keep phpMyAdmin responses uncompressed. Its sign-on/logout flow
        // includes empty redirects that must not be transformed by the
        // global compression layer. Static assets are left alone: they may
        // already carry a precompressed body, and dropping its
        // Content-Encoding would hand the browser raw gzip/brotli bytes.
        if response.extensions().get::<super::edge_cache::StaticFileResponse>().is_none() {
            response.headers_mut().remove(header::CONTENT_ENCODING);
            response.extensions_mut().insert(super::compression::SkipCompression);
        }
        return response;
    }
    if site.scope == "system" && is_system_pgadmin_path(&path) {
        return handle_system_pgadmin(
            request,
            &path,
            proxy_client,
            site.hostnames.first().map(String::as_str).unwrap_or(""),
        )
        .await;
    }
    // Certbot's webroot authenticator writes its token to the site's root
    // path regardless of runtime. Node/Python/Docker sites route "/" through a
    // reverse proxy, so serve this one path straight off disk or SSL
    // issuance breaks.
    let closed = !site.serving_state.serves();
    if (closed
        || site.runtime == "node"
        || site.runtime == "python"
        || site.runtime == "docker"
        || site.routes.iter().any(|route| matches!(route.action, RouteAction::PortShare { .. } | RouteAction::RemoteShare(_))))
        && path.starts_with("/.well-known/acme-challenge/")
    {
        if let Some(document_root) = site.document_root.as_ref() {
            if let Some(path_on_disk) =
                resolve_static_path(document_root, &path, "index.html", false)
            {
                if let Ok(asset) = load_static_asset(&path_on_disk) {
                    return annotated_response(
                        static_response(asset, request.headers()).await,
                        site.hostnames.first().map(String::as_str).unwrap_or(""),
                        "acme-challenge",
                    );
                }
            }
        }
    }
    if closed {
        return annotated_response(
            closed_site_response(site.serving_state, host, &path),
            site.hostnames.first().map(String::as_str).unwrap_or(""),
            "",
        );
    }
    let Some(route) = resolve_route(site, &path) else {
        return annotated_response(
            not_found_response(
                "Route not found",
                "The site exists, but this request path does not match any configured route.",
                host,
                &path,
            ),
            site.hostnames.first().map(String::as_str).unwrap_or(""),
            "",
        );
    };
    let site_match = site.hostnames.first().map(String::as_str).unwrap_or("");
    let route_match = route.path_prefix.as_str();

    match &route.action {
        RouteAction::Static => {
            let config = if let Some(document_root) = site.document_root.as_ref() {
                StaticFileConfig {
                    document_root: document_root.clone(),
                    index_file: "index.html".to_string(),
                    spa_fallback: site.spa_fallback,
                }
            } else if let Some(config) = ctx.static_files.as_ref() {
                config.clone()
            } else {
                return simple_response(StatusCode::INTERNAL_SERVER_ERROR, "static root missing");
            };

            if is_blocked_htaccess_path(&path) {
                return annotated_response(
                    simple_response(StatusCode::FORBIDDEN, "forbidden"),
                    site_match,
                    route_match,
                );
            }

            // Disk lookups block, so they run off the async workers: on a slow
            // or busy disk they would otherwise stall every site's requests.
            let plan = {
                let config = config.clone();
                let path = path.clone();
                tokio::task::spawn_blocking(move || plan_static_request(&config, &path)).await
            };
            match plan {
                Ok(StaticPlan::Php) => {
                    let request = match super::waf::screen(site, request).await {
                        Ok(request) => request,
                        Err(response) => return annotated_response(response, site_match, route_match),
                    };
                    let owner = user_pool_owner(site.scope.as_str(), site.site_owner.as_deref());
                    let request_headers = request.headers().clone();
                    let response = execute_php_front_controller(
                        request,
                        &config.document_root,
                        site.php_version.as_deref(),
                        owner,
                    )
                    .await
                    .unwrap_or_else(|error| {
                        simple_response(
                            StatusCode::BAD_GATEWAY,
                            &format!("PHP application unavailable: {error}"),
                        )
                    });
                    let response = send_app_file(response, &request_headers, owner).await;
                    annotated_response(response, site_match, route_match)
                }
                Ok(StaticPlan::Asset(Ok(asset))) => annotated_response(
                    static_response(asset, request.headers()).await,
                    site_match,
                    route_match,
                ),
                Ok(StaticPlan::Asset(Err(error))) => {
                    simple_response(StatusCode::INTERNAL_SERVER_ERROR, &error)
                }
                Ok(StaticPlan::Missing) if path == "/" => annotated_response(
                    site_root_error_response(site_match, &config.document_root),
                    site_match,
                    route_match,
                ),
                Ok(StaticPlan::Missing) => annotated_response(
                    not_found_response(
                        "Page not found",
                        "The site matched, but this specific file or page is missing.",
                        host,
                        &path,
                    ),
                    site_match,
                    route_match,
                ),
                Err(error) => simple_response(
                    StatusCode::INTERNAL_SERVER_ERROR,
                    &format!("static file worker failed: {error}"),
                ),
            }
        }
        RouteAction::Proxy(upstream) => {
            if site.runtime == "node" {
                if let (Some(owner), Some(project_root)) =
                    (site.site_owner.as_deref(), site.project_root.as_deref())
                {
                    if let Err(error) = ensure_node_process_running(
                        &site.id,
                        owner,
                        project_root,
                        site.node_entry_file.as_deref(),
                        site.node_start_command.as_deref(),
                        site.node_version.as_deref(),
                        match upstream {
                            super::UpstreamConfig::Http(addr) => addr.port(),
                            super::UpstreamConfig::Unix(_) => 0,
                        },
                    )
                    .await
                    {
                        return annotated_response(
                            simple_response(
                                StatusCode::BAD_GATEWAY,
                                &format!("Node application unavailable: {error}"),
                            ),
                            site_match,
                            route_match,
                        );
                    }
                }
            } else if site.runtime == "python" {
                if let (Some(owner), Some(project_root)) =
                    (site.site_owner.as_deref(), site.project_root.as_deref())
                {
                    // Static assets come straight off disk; a gunicorn worker
                    // is far too expensive to spend on a CSS file.
                    let static_asset = {
                        let project_root = project_root.to_path_buf();
                        let entry_file = site.python_entry_file.clone();
                        let path = path.clone();
                        tokio::task::spawn_blocking(move || {
                            python_static_file(&project_root, entry_file.as_deref(), &path)
                                .and_then(|file| load_static_asset(&file).ok())
                        })
                        .await
                        .ok()
                        .flatten()
                    };
                    if let Some(asset) = static_asset {
                        return annotated_response(
                            static_response(asset, request.headers()).await,
                            site_match,
                            route_match,
                        );
                    }
                    if let Err(error) = ensure_python_process_running(
                        &site.id,
                        owner,
                        project_root,
                        site.python_entry_file.as_deref(),
                        site.python_start_command.as_deref(),
                        site.python_version.as_deref(),
                        site.python_run,
                        match upstream {
                            super::UpstreamConfig::Http(addr) => addr.port(),
                            super::UpstreamConfig::Unix(_) => 0,
                        },
                    )
                    .await
                    {
                        return annotated_response(
                            simple_response(
                                StatusCode::BAD_GATEWAY,
                                &format!("Python application unavailable: {error}"),
                            ),
                            site_match,
                            route_match,
                        );
                    }
                }
            }
            let request = match super::waf::screen(site, request).await {
                Ok(request) => request,
                Err(response) => return annotated_response(response, site_match, route_match),
            };
            let timeout = if site.runtime == "python" {
                site.python_run.proxy_timeout()
            } else {
                super::ProxyConfig::default().request_timeout
            };
            let response = proxy_request_with_timeout(proxy_client, upstream, request, timeout)
                .await
                .unwrap_or_else(|error| {
                    // The app may have died since it was last seen up; make
                    // the next request probe and restart it if needed.
                    if site.runtime == "python" || site.runtime == "node" {
                        if let super::UpstreamConfig::Http(addr) = upstream {
                            forget_python_liveness(addr.port());
                        }
                    }
                    if site.runtime == "docker" {
                        return simple_response(
                            StatusCode::BAD_GATEWAY,
                            &format!("Docker application unavailable: the container is stopped or not answering yet ({error})"),
                        );
                    }
                    simple_response(StatusCode::BAD_GATEWAY, &error)
                });
            return annotated_response(response, site_match, route_match);
        }
        RouteAction::PortShare { port, strip_prefix } => {
            let mut request = match super::waf::screen(site, request).await {
                Ok(request) => request,
                Err(response) => return annotated_response(response, site_match, route_match),
            };
            if *strip_prefix {
                if let Some(uri) = strip_uri_prefix(request.uri(), route_match) {
                    *request.uri_mut() = uri;
                }
            }
            let upstream = super::UpstreamConfig::Http(SocketAddr::from(([127, 0, 0, 1], *port)));
            let timeout = super::ProxyConfig::default().request_timeout;
            let response = proxy_request_with_timeout(proxy_client, &upstream, request, timeout)
                .await
                .unwrap_or_else(|error| {
                    simple_response(
                        StatusCode::BAD_GATEWAY,
                        &format!("Nothing is answering on shared port {port} yet ({error})"),
                    )
                });
            return annotated_response(response, site_match, route_match);
        }
        RouteAction::RemoteShare(share) => {
            let mut request = match super::waf::screen(site, request).await {
                Ok(request) => request,
                Err(response) => return annotated_response(response, site_match, route_match),
            };
            if share.strip_prefix {
                if let Some(uri) = strip_uri_prefix(request.uri(), route_match) {
                    *request.uri_mut() = uri;
                }
            }
            let peer = peer_ip(&request);
            let response = super::remote_share::forward(proxy_client, share, request, peer).await;
            return annotated_response(response, site_match, route_match);
        }
        RouteAction::Redirect { location, code } => {
            return annotated_response(redirect_response(*code, location), site_match, route_match);
        }
    }
}

/// "/app/x?y" under the "/app" share becomes "/x?y" for the upstream.
fn strip_uri_prefix(uri: &axum::http::Uri, prefix: &str) -> Option<axum::http::Uri> {
    let prefix = prefix.trim_end_matches('/');
    if prefix.is_empty() {
        return None;
    }
    let rest = uri.path().strip_prefix(prefix)?;
    let path = if rest.is_empty() { "/" } else { rest };
    let path_and_query = match uri.query() {
        Some(query) => format!("{path}?{query}"),
        None => path.to_string(),
    };
    path_and_query.parse().ok()
}

/// The address the connection really came from; never a header, which the
/// client writes itself.
fn peer_ip(request: &Request<Body>) -> Option<IpAddr> {
    request
        .extensions()
        .get::<ConnectInfo<SocketAddr>>()
        .map(|peer| peer.0.ip())
        .or_else(|| request.extensions().get::<SocketAddr>().map(SocketAddr::ip))
}

/// A PC's panel (the local entry, `id` "panel") answers its own name to this
/// PC only, even when `DRUST_ALLOW_NETWORK` shares the sites; a client on the
/// network could otherwise send that name in `Host`. The names added with
/// `DRUST_PANEL_HOSTS` come after it and answer anyone.
fn local_panel_host_allowed(site: &super::SiteConfig, host: &str, peer: Option<IpAddr>) -> bool {
    if site.id != "panel" || site.scope != "system" {
        return true;
    }
    let host = host.rsplit_once(':').filter(|(_, port)| port.bytes().all(|b| b.is_ascii_digit())).map_or(host, |(name, _)| name);
    let host = host.trim().trim_end_matches('.').to_ascii_lowercase();
    let shared = site.hostnames.iter().skip(1).any(|name| *name == host);
    shared || peer.is_some_and(|ip| ip.is_loopback() || ip.to_canonical().is_loopback())
}

fn request_client_ips(request: &Request<Body>) -> Vec<IpAddr> {
    let mut ips = Vec::new();
    if let Some(peer) = request.extensions().get::<ConnectInfo<SocketAddr>>() {
        ips.push(peer.0.ip());
    }
    if let Some(peer) = request.extensions().get::<SocketAddr>() {
        ips.push(peer.ip());
    }
    for header in ["cf-connecting-ip", "x-real-ip"] {
        if let Some(ip) = request
            .headers()
            .get(header)
            .and_then(|value| value.to_str().ok())
            .and_then(|value| value.trim().parse().ok())
        {
            ips.push(ip);
        }
    }
    if let Some(ip) = request
        .headers()
        .get("x-forwarded-for")
        .and_then(|value| value.to_str().ok())
        .and_then(|value| value.split(',').next())
        .and_then(|value| value.trim().parse().ok())
    {
        ips.push(ip);
    }
    ips.sort_unstable();
    ips.dedup();
    ips
}

fn is_system_phpmyadmin_path(path: &str) -> bool {
    path == "/phpmyadmin" || path.starts_with("/phpmyadmin/")
}

async fn handle_system_phpmyadmin(
    request: Request<Body>,
    path: &str,
    php_version: Option<&str>,
    site_match: &str,
) -> Response {
    // System paths are intentionally fixed. The hostname is database-driven,
    // while the service path remains stable across panel domain migrations.
    let root = platform::paths().install_root().join("phpmyadmin");
    let root = root.as_path();
    if let Err(error) = repair_phpmyadmin_sensitive_permissions(root) {
        return simple_response(
            StatusCode::INTERNAL_SERVER_ERROR,
            &format!("phpMyAdmin configuration permission repair failed: {error}"),
        );
    }
    let relative = path.strip_prefix("/phpmyadmin").unwrap_or("/");
    let relative = if relative.is_empty() { "/" } else { relative };
    let local_path = normalize_request_path(relative);

    // phpMyAdmin's logout route normally emits a compressed 302 to the
    // sign-on helper. Serve the helper directly to avoid browser-specific
    // corrupt-content handling on the first logout request.
    if local_path == "/index.php" && request.uri().query() == Some("route=/logout") {
        let response = simple_response(
            StatusCode::OK,
            r#"<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>phpMyAdmin Logged Out</title></head><body><p>Logged out from phpMyAdmin.</p><p>Start login again from ServerPanel.</p><p>You will be redirected to the panel in <span id="countdown">10</span> seconds.</p><script>let seconds=10;const countdown=document.getElementById('countdown');const timer=setInterval(()=>{seconds-=1;countdown.textContent=String(seconds);if(seconds<=0){clearInterval(timer);window.location.href='/';}},1000);</script></body></html>"#,
        );
        return annotated_response(response, site_match, "/phpmyadmin");
    }

    // Directory requests must execute index.php, never expose it as a
    // downloadable static asset.
    if local_path == "/" || local_path.ends_with('/') {
        if root.join("index.php").is_file() {
            let (mut parts, body) = request.into_parts();
            let query = parts
                .uri
                .query()
                .map(|value| format!("?{value}"))
                .unwrap_or_default();
            let Ok(uri) = format!("/{query}").parse() else {
                return simple_response(StatusCode::BAD_REQUEST, "Invalid phpMyAdmin path");
            };
            parts.uri = uri;
            let response = execute_php_front_controller(
                Request::from_parts(parts, body),
                root,
                php_version,
                None,
            )
            .await
            .unwrap_or_else(|error| {
                simple_response(
                    StatusCode::BAD_GATEWAY,
                    &format!("phpMyAdmin unavailable: {error}"),
                )
            });
            return annotated_response(response, site_match, "/phpmyadmin");
        }
    }
    let path_on_disk = if is_php_path(&local_path) {
        None
    } else {
        resolve_static_path(root, &local_path, "index.php", false)
    };

    if let Some(path_on_disk) = path_on_disk {
        return annotated_response(
            match load_static_asset(&path_on_disk) {
                Ok(asset) => static_response(asset, request.headers()).await,
                Err(error) => simple_response(StatusCode::INTERNAL_SERVER_ERROR, &error),
            },
            site_match,
            "/phpmyadmin",
        );
    }

    let (mut parts, body) = request.into_parts();
    let query = parts
        .uri
        .query()
        .map(|value| format!("?{value}"))
        .unwrap_or_default();
    let Ok(uri) = format!("{local_path}{query}").parse() else {
        return simple_response(StatusCode::BAD_REQUEST, "Invalid phpMyAdmin path");
    };
    parts.uri = uri;
    let response =
        execute_php_front_controller(Request::from_parts(parts, body), root, php_version, None)
            .await
            .unwrap_or_else(|error| {
                simple_response(
                    StatusCode::BAD_GATEWAY,
                    &format!("phpMyAdmin unavailable: {error}"),
                )
            });
    annotated_response(response, site_match, "/phpmyadmin")
}

// pgAdmin runs as its own gunicorn service (dpanel-pgadmin, installed by the
// dscript postgresql module) with SCRIPT_NAME=/pgadmin4, so the full request
// path is forwarded unchanged.
const PGADMIN_PATH: &str = "/pgadmin4";
const PGADMIN_UPSTREAM: ([u8; 4], u16) = ([127, 0, 0, 1], 5050);

fn is_system_pgadmin_path(path: &str) -> bool {
    path == PGADMIN_PATH || path.starts_with("/pgadmin4/")
}

async fn handle_system_pgadmin(
    mut request: Request<Body>,
    path: &str,
    proxy_client: &reqwest::Client,
    site_match: &str,
) -> Response {
    // pgAdmin logs in whoever these headers name (see crate::pgadmin_sso), so a
    // browser must never be able to send them. Only the SSO request below adds
    // them, after checking a one-time ticket.
    strip_pgadmin_identity_headers(request.headers_mut());

    // Check the raw path: `path` is normalized, which strips the trailing
    // slash, so "/pgadmin4/" would otherwise redirect to itself forever.
    if path == PGADMIN_PATH && request.uri().path() == PGADMIN_PATH {
        return annotated_response(
            redirect_response(301, "/pgadmin4/"),
            site_match,
            PGADMIN_PATH,
        );
    }
    if path == crate::pgadmin_sso::SSO_PATH {
        return annotated_response(
            pgadmin_sso_login(request, proxy_client).await,
            site_match,
            PGADMIN_PATH,
        );
    }
    if is_anonymous_pgadmin_entry(&request, path) {
        return annotated_response(
            pgadmin_notice_response(
                StatusCode::OK,
                "Open pgAdmin from dPanel",
                "pgAdmin signs you in through dPanel. Use <strong>DB Login</strong> on a PostgreSQL database, or <strong>Open pgAdmin</strong> on Database Management &rarr; PostgreSQL.",
            ),
            site_match,
            PGADMIN_PATH,
        );
    }
    let upstream = super::UpstreamConfig::Http(SocketAddr::from(PGADMIN_UPSTREAM));
    let response = match proxy_request(proxy_client, &upstream, request).await {
        Ok(response) => response,
        // The service is off by default; a refused connection means an admin
        // has not turned it on yet.
        Err(_) => pgadmin_unavailable_response(),
    };
    annotated_response(response, site_match, PGADMIN_PATH)
}

/// WSGI maps `X-Foo-Bar` and `X_Foo_Bar` to the same variable, so match both.
fn strip_pgadmin_identity_headers(headers: &mut axum::http::HeaderMap) {
    let blocked: Vec<axum::http::HeaderName> = headers
        .keys()
        .filter(|name| {
            let normalized = name.as_str().replace('_', "-");
            normalized == crate::pgadmin_sso::USER_HEADER
                || normalized == crate::pgadmin_sso::SECRET_HEADER
        })
        .cloned()
        .collect();
    for name in blocked {
        headers.remove(name);
    }
}

/// pgAdmin's own login page can't sign anyone in (webserver auth only), so a
/// visitor without a session gets a pointer back to dPanel instead.
fn is_anonymous_pgadmin_entry(request: &Request<Body>, path: &str) -> bool {
    if request.method() != axum::http::Method::GET {
        return false;
    }
    if path == "/pgadmin4/login" {
        return true;
    }
    let has_session = request
        .headers()
        .get_all(header::COOKIE)
        .iter()
        .filter_map(|value| value.to_str().ok())
        .flat_map(|value| value.split(';'))
        .any(|pair| pair.trim_start().starts_with("pga4_session="));
    path == PGADMIN_PATH && !has_session
}

/// Turns a one-time dPanel ticket into a pgAdmin login: forwards a fresh
/// (cookie-less) login request carrying the identity and shared secret, and
/// hands pgAdmin's session cookie and redirect back to the browser.
async fn pgadmin_sso_login(request: Request<Body>, proxy_client: &reqwest::Client) -> Response {
    let ticket = request
        .uri()
        .query()
        .unwrap_or("")
        .split('&')
        .find_map(|pair| pair.strip_prefix("ticket="))
        .unwrap_or("");
    let Some(identity) = crate::pgadmin_sso::consume(ticket) else {
        return pgadmin_notice_response(
            StatusCode::FORBIDDEN,
            "pgAdmin link expired",
            "This sign-in link has already been used or is older than a minute. Open pgAdmin again from dPanel.",
        );
    };
    let Some(secret) = crate::pgadmin_sso::shared_secret() else {
        return pgadmin_notice_response(
            StatusCode::SERVICE_UNAVAILABLE,
            "pgAdmin sign-on is not configured",
            "Run <code>sudo dpanel postgresql configure</code> on the server.",
        );
    };
    let (Ok(identity), Ok(secret)) = (
        HeaderValue::from_str(&identity),
        HeaderValue::from_str(&secret),
    ) else {
        return pgadmin_unavailable_response();
    };

    let mut login = Request::builder()
        .method(axum::http::Method::GET)
        .uri("/pgadmin4/login")
        .body(Body::empty())
        .expect("static pgAdmin login request is valid");
    for (name, value) in request.headers() {
        // Drop the old pgAdmin session so the login starts clean.
        if name != header::COOKIE {
            login.headers_mut().append(name.clone(), value.clone());
        }
    }
    login
        .headers_mut()
        .insert(crate::pgadmin_sso::USER_HEADER, identity);
    login
        .headers_mut()
        .insert(crate::pgadmin_sso::SECRET_HEADER, secret);

    let upstream = super::UpstreamConfig::Http(SocketAddr::from(PGADMIN_UPSTREAM));
    let mut response = match proxy_request(proxy_client, &upstream, login).await {
        Ok(response) => response,
        Err(_) => return pgadmin_unavailable_response(),
    };
    response
        .headers_mut()
        .insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    response
}

fn pgadmin_notice_response(status: StatusCode, title: &str, message: &str) -> Response {
    let mut response = simple_response(
        status,
        &format!(
            r#"<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{title}</title></head><body style="font-family:system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem"><h1>{title}</h1><p>{message}</p></body></html>"#
        ),
    );
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=utf-8"),
    );
    response
        .headers_mut()
        .insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    response
}

fn pgadmin_unavailable_response() -> Response {
    let mut response = simple_response(
        StatusCode::SERVICE_UNAVAILABLE,
        r#"<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>pgAdmin is turned off</title></head><body style="font-family:system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem"><h1>pgAdmin is turned off</h1><p>PostgreSQL and pgAdmin are installed but not running.</p><p>An admin can turn them on from <strong>dPanel &rarr; Database Management &rarr; PostgreSQL</strong>, or on the server with <code>sudo dpanel postgresql start</code>.</p></body></html>"#,
    );
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=utf-8"),
    );
    response
        .headers_mut()
        .insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    response
}

fn repair_phpmyadmin_sensitive_permissions(root: &Path) -> Result<(), String> {
    for (name, mode) in [("config.inc.php", 0o640), ("phpmyadminsignin.php", 0o640)] {
        let path = root.join(name);
        let metadata =
            fs::metadata(&path).map_err(|error| format!("{}: {error}", path.display()))?;
        // Windows has no file modes and no `www-data`; the file only has
        // to exist there.
        let Some(current_mode) = platform::files().mode_bits(&metadata) else {
            continue;
        };
        let current_mode = current_mode & 0o777;
        if current_mode == mode {
            continue;
        }

        let owner = platform::fs::owner_named("root", "www-data").map_err(|e| e.to_string())?;
        platform::files()
            .set_owner(&path, &owner)
            .map_err(|error| format!("failed to chown {}: {error}", path.display()))?;
        platform::files().set_mode(&path, FileMode::Raw(mode))
            .map_err(|error| format!("failed to chmod {}: {error}", path.display()))?;
        crate::app::info(&format!(
            "repaired phpMyAdmin permission: {} {:o} -> {:o}",
            path.display(),
            current_mode,
            mode
        ));
    }
    Ok(())
}

/// Answers a PHP response that carries `X-Sendfile` with the file it names,
/// sent by the gateway with byte ranges. A file the site may not send is a
/// 404, as with mod_xsendfile. System sites (no owner) never get this.
async fn send_app_file(
    mut response: Response,
    request_headers: &axum::http::HeaderMap,
    owner: Option<&str>,
) -> Response {
    // The header names a path on this server, so it never reaches the client,
    // not even when the gateway leaves the response as it is.
    let Some(header) = response.headers_mut().remove(super::sendfile::SENDFILE_HEADER) else {
        return response;
    };
    let Some(owner) = owner else { return response };
    // A file name is bytes, and most of the world's are not ASCII; PHP sends
    // the path as it is on disk, so read it as UTF-8 rather than as a header string.
    let Some(requested) = std::str::from_utf8(header.as_bytes()).ok().map(str::to_owned) else {
        return simple_response(StatusCode::NOT_FOUND, "file not found");
    };
    let owner = owner.to_string();
    let loaded = tokio::task::spawn_blocking(move || {
        super::sendfile::allowed_file(&requested, &owner).map(|file| load_static_asset(&file))
    })
    .await;
    let asset = match loaded {
        Ok(Some(Ok(asset))) => asset,
        Ok(None) => return simple_response(StatusCode::NOT_FOUND, "file not found"),
        _ => return simple_response(StatusCode::INTERNAL_SERVER_ERROR, "file unavailable"),
    };
    let mut file_response = static_response(asset, request_headers).await;
    if file_response.status().is_success() {
        // The app decides how its file is cached, as with mod_xsendfile.
        file_response.headers_mut().remove(header::CACHE_CONTROL);
        super::sendfile::carry_app_headers(response.headers(), &mut file_response);
    }
    file_response
}

fn user_pool_owner<'a>(scope: &str, site_owner: Option<&'a str>) -> Option<&'a str> {
    if scope.eq_ignore_ascii_case("system") {
        None
    } else {
        site_owner
    }
}

fn annotated_response(mut response: Response, site_match: &str, route_match: &str) -> Response {
    if let Ok(value) = HeaderValue::from_str(site_match) {
        response.headers_mut().insert("x-site-match", value);
    }
    if let Ok(value) = HeaderValue::from_str(route_match) {
        response.headers_mut().insert("x-route-match", value);
    }
    response
}

async fn static_response(
    asset: StaticAsset,
    request_headers: &axum::http::HeaderMap,
) -> Response {
    if request_headers
        .get(header::IF_NONE_MATCH)
        .and_then(|v| v.to_str().ok())
        .is_some_and(|v| v.split(',').any(|tag| tag.trim() == asset.etag))
    {
        let mut response = Response::new(Body::empty());
        *response.status_mut() = StatusCode::NOT_MODIFIED;
        if let Ok(value) = HeaderValue::from_str(&asset.etag) {
            response.headers_mut().insert(header::ETAG, value);
        }
        response.extensions_mut().insert(super::edge_cache::StaticFileResponse);
        return response;
    }
    let size = match &asset.body {
        StaticAssetBody::Memory(body) => body.len() as u64,
        StaticAssetBody::Stream(path) => match tokio::fs::metadata(path).await {
            Ok(meta) => meta.len(),
            Err(_) => return simple_response(StatusCode::NOT_FOUND, "static file unavailable"),
        },
    };
    // Video players seek, and resume downloads, with byte ranges.
    let range = super::sendfile::requested_range(request_headers, &asset.etag, size);
    if range == super::sendfile::ByteRange::Unsatisfiable {
        let mut response = super::sendfile::unsatisfiable(size);
        response.extensions_mut().insert(super::edge_cache::StaticFileResponse);
        return response;
    }
    // Only a whole in-memory file is worth compressing.
    let memory_body = match (&asset.body, &range) {
        (StaticAssetBody::Memory(body), super::sendfile::ByteRange::Full) => Some(body.clone()),
        _ => None,
    };
    let partial = match range {
        super::sendfile::ByteRange::Partial { start, end } => Some((start, end)),
        _ => None,
    };
    let body = match (asset.body, partial) {
        (StaticAssetBody::Memory(body), Some((start, end))) => {
            Body::from(body.slice(start as usize..=end as usize))
        }
        (StaticAssetBody::Memory(body), None) => Body::from(body),
        (StaticAssetBody::Stream(path), partial) => {
            use tokio::io::{AsyncReadExt, AsyncSeekExt};
            let Ok(mut file) = tokio::fs::File::open(path).await else {
                return simple_response(StatusCode::NOT_FOUND, "static file unavailable");
            };
            match partial {
                Some((start, end)) => {
                    if file.seek(std::io::SeekFrom::Start(start)).await.is_err() {
                        return simple_response(StatusCode::NOT_FOUND, "static file unavailable");
                    }
                    Body::from_stream(tokio_util::io::ReaderStream::new(file.take(end - start + 1)))
                }
                None => Body::from_stream(tokio_util::io::ReaderStream::new(file)),
            }
        }
    };
    let mut response = Response::new(body);
    *response.status_mut() = if partial.is_some() { StatusCode::PARTIAL_CONTENT } else { StatusCode::OK };
    let headers = response.headers_mut();
    match partial {
        Some((start, end)) => {
            if let Ok(value) = HeaderValue::from_str(&format!("bytes {start}-{end}/{size}")) {
                headers.insert(header::CONTENT_RANGE, value);
            }
            headers.insert(header::CONTENT_LENGTH, HeaderValue::from(end - start + 1));
        }
        // A streamed body has no length of its own; players want one.
        None if memory_body.is_none() => {
            headers.insert(header::CONTENT_LENGTH, HeaderValue::from(size));
        }
        None => {}
    }
    headers.insert(
        header::CONTENT_TYPE,
        HeaderValue::from_str(&asset.content_type)
            .unwrap_or_else(|_| HeaderValue::from_static("application/octet-stream")),
    );
    headers.insert(
        header::ETAG,
        HeaderValue::from_str(&asset.etag)
            .unwrap_or_else(|_| HeaderValue::from_static("\"invalid\"")),
    );
    headers.insert(
        header::LAST_MODIFIED,
        HeaderValue::from_str(&format_http_date(asset.last_modified))
            .unwrap_or_else(|_| HeaderValue::from_static("Thu, 01 Jan 1970 00:00:00 GMT")),
    );
    headers.insert(header::ACCEPT_RANGES, HeaderValue::from_static("bytes"));
    headers.insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static(browser_cache_control(&asset.path, &asset.content_type)),
    );
    response.extensions_mut().insert(super::edge_cache::StaticFileResponse);
    match memory_body {
        Some(body) => super::precompress::encode(response, request_headers, &body, &asset.variants).await,
        None => response,
    }
}

fn redirect_response(code: u16, location: &str) -> Response {
    let mut response = Response::new(Body::empty());
    *response.status_mut() = StatusCode::from_u16(code).unwrap_or(StatusCode::FOUND);
    if let Ok(value) = HeaderValue::from_str(location) {
        response
            .headers_mut()
            .insert(axum::http::header::LOCATION, value);
    }
    response
}

pub fn snapshot_reload_response(version: u64) -> Response {
    let mut response = Response::new(Body::from(format!("snapshot reloaded: {version}")));
    *response.status_mut() = StatusCode::OK;
    response
}

pub fn upstream_health_response(body: String) -> Response {
    let mut response = Response::new(Body::from(body));
    *response.status_mut() = StatusCode::OK;
    response
}

/// The one folder of HTTP-01 tokens that answers for every hostname. drust's
/// ACME client writes each website's token here, and certbot writes those of
/// hostnames that are not websites (the mail hostname).
fn shared_acme_challenge_response(path: &str) -> Option<Response> {
    acme_token_response(&platform::acme::challenge_dir(), path)
}

fn acme_token_response(directory: &Path, path: &str) -> Option<Response> {
    let token = path.strip_prefix("/.well-known/acme-challenge/")?;
    if token.is_empty()
        || !token
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || byte == b'-' || byte == b'_')
    {
        return None;
    }
    let body = fs::read(directory.join(token)).ok()?;
    let mut response = Response::new(Body::from(body));
    response
        .headers_mut()
        .insert(header::CONTENT_TYPE, HeaderValue::from_static("text/plain"));
    Some(response)
}

fn simple_response(status: StatusCode, message: &str) -> Response {
    let mut response = Response::new(Body::from(message.to_string()));
    *response.status_mut() = status;
    response
}

fn brand_logo_response() -> Response {
    let mut response = Response::new(Body::from(
        include_bytes!("../../../dpanel/public/dpanel_logo.png").as_slice(),
    ));
    *response.status_mut() = StatusCode::OK;
    response
        .headers_mut()
        .insert(header::CONTENT_TYPE, HeaderValue::from_static("image/png"));
    response.headers_mut().insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("public, max-age=86400"),
    );
    response
}

fn favicon_response() -> Response {
    let mut response = Response::new(Body::from(
        include_bytes!("../../../dpanel/public/favicon.ico").as_slice(),
    ));
    *response.status_mut() = StatusCode::OK;
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("image/x-icon"),
    );
    response.headers_mut().insert(
        header::CACHE_CONTROL,
        HeaderValue::from_static("public, max-age=86400"),
    );
    response
}

fn is_php_path(path: &str) -> bool {
    path.rsplit('/').next().is_some_and(|name| {
        name.rsplit_once('.')
            .is_some_and(|(_, extension)| extension.eq_ignore_ascii_case("php"))
    })
}

fn is_blocked_htaccess_path(path: &str) -> bool {
    // `/.well-known/` (RFC 8615) is public by design: ACME tokens, OAuth and
    // OpenID discovery, security.txt, app links. Only a hidden name inside it
    // stays blocked.
    if let Some(rest) = path.strip_prefix("/.well-known") {
        if rest.is_empty() || rest.starts_with('/') {
            return rest.split('/').any(|segment| segment.starts_with('.'));
        }
    }

    if path
        .split('/')
        .filter(|segment| !segment.is_empty())
        .any(|segment| segment.starts_with('.'))
    {
        return true;
    }
    let file_name = path.rsplit('/').next().unwrap_or("");
    // A web app manifest is public by design; every other .json file stays
    // blocked so project files (composer.json, package.json, auth.json) never leak.
    if file_name.eq_ignore_ascii_case("manifest.json") {
        return false;
    }
    let extension = file_name
        .rsplit_once('.')
        .map(|(_, extension)| extension.to_ascii_lowercase());
    matches!(
        extension.as_deref(),
        Some(
            "sh" | "bash"
                | "env"
                | "ini"
                | "conf"
                | "sql"
                | "sqlite"
                | "yml"
                | "yaml"
                | "json"
                | "md"
        )
    )
}

fn not_found_response(title: &str, message: &str, host: &str, path: &str) -> Response {
    notice_page(StatusCode::NOT_FOUND, "HTTP 404 · Not Found", title, message, host, path)
}

fn notice_page(status: StatusCode, badge: &str, title: &str, message: &str, host: &str, path: &str) -> Response {
    let body = format!(
        "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><link rel=\"icon\" type=\"image/x-icon\" href=\"/__dpanel/favicon.ico\"><link rel=\"shortcut icon\" href=\"/__dpanel/favicon.ico\"><title>{title} · dPanel</title><style>\
        :root{{color-scheme:dark;--text:#f8fafc;--muted:#cbd5e1;--accent:#fca5a5;--accent-strong:#fb7185;--border:rgba(255,255,255,.10)}}\
        *{{box-sizing:border-box}} body{{margin:0;min-height:100vh;font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,\"Segoe UI\",sans-serif;color:var(--text);background-color:#03060f;background-image:linear-gradient(rgba(255,255,255,.03) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.03) 1px,transparent 1px),radial-gradient(circle at top left,rgba(248,113,113,.13),transparent 35%),radial-gradient(circle at bottom right,rgba(251,113,133,.09),transparent 30%),linear-gradient(180deg,#040814 0%,#02050a 100%);background-size:72px 72px,72px 72px,100% 100%,100% 100%,100% 100%;display:grid;place-items:center;padding:24px}}\
        .wrap{{width:min(896px,100%);position:relative}} .glow{{position:absolute;inset:-70px auto auto -70px;width:220px;height:220px;border-radius:50%;background:rgba(248,113,113,.16);filter:blur(42px)}}\
        .card{{position:relative;overflow:hidden;border:1px solid var(--border);border-radius:32px;background:rgba(255,255,255,.04);box-shadow:0 30px 100px rgba(0,0,0,.45);backdrop-filter:blur(20px);padding:clamp(28px,6vw,56px)}}\
        .brand-logo{{display:none}}\
        .badge{{display:inline-flex;align-items:center;gap:10px;padding:8px 14px;border-radius:999px;background:rgba(248,113,113,.10);border:1px solid rgba(252,165,165,.28);color:var(--accent);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;font-weight:700;letter-spacing:.16em;text-transform:uppercase}}\
        h1{{margin:18px 0 10px;font-size:clamp(32px,5vw,52px);line-height:1.04;letter-spacing:-.04em}} p{{margin:0;color:var(--muted);font-size:16px;line-height:1.65;max-width:62ch}}\
        .meta{{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin:28px 0}} .item{{padding:16px 18px;border-radius:16px;background:rgba(0,0,0,.22);border:1px solid var(--border)}}\
        .label{{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.14em;color:#94a3b8;margin-bottom:8px}} .value{{font-size:14px;word-break:break-word;color:#e2e8f0}}\
        .actions{{display:flex;flex-wrap:wrap;gap:12px;margin-top:24px}} a,button{{appearance:none;border:none;cursor:pointer;text-decoration:none;font:inherit}}\
        .primary{{background:linear-gradient(135deg,var(--accent),var(--accent-strong));color:#2b080b;font-weight:800;padding:12px 18px;border-radius:14px;box-shadow:0 10px 30px rgba(248,113,113,.16)}}\
        .secondary{{background:transparent;color:#fecaca;border:1px solid rgba(252,165,165,.24);padding:12px 18px;border-radius:14px}}\
        .primary:hover{{filter:brightness(1.06)}} .secondary:hover{{background:rgba(248,113,113,.08)}} .footer{{margin-top:22px;font-size:13px;color:#94a3b8}} code{{padding:.18rem .42rem;border-radius:8px;background:rgba(255,255,255,.06);color:#fecaca}}\
        @media (min-width:1024px){{.brand-logo{{display:block;position:absolute;right:46px;width:270px;height:auto;object-fit:contain;opacity:.92}} .card{{padding-top:72px}}}}\
        @media (max-width:640px){{.card{{padding:24px}} .meta{{grid-template-columns:1fr}} h1{{font-size:34px}} p{{font-size:16px}}}}\
        </style></head><body><main class=\"wrap\"><div class=\"glow\"></div><section class=\"card\"><img class=\"brand-logo\" src=\"/__dpanel/brand-logo.png\" alt=\"dPanel\"><div class=\"badge\">{badge}</div><h1>{title}</h1><p>{message}</p><div class=\"meta\"><div class=\"item\"><span class=\"label\">Host</span><span class=\"value\">{host_value}</span></div><div class=\"item\"><span class=\"label\">Path</span><span class=\"value\">{path_value}</span></div></div><div class=\"actions\"><a class=\"primary\" href=\"/\">Go to home</a><a class=\"secondary\" href=\"javascript:history.back()\">Go back</a></div><div class=\"footer\">If this should exist, check the site entry, route rules, and whether the gateway snapshot has been reloaded.</div></section></main></body></html>",
        badge = escape_html(badge),
        title = escape_html(title),
        message = escape_html(message),
        host_value = escape_html(if host.is_empty() { "-" } else { host }),
        path_value = escape_html(if path.is_empty() { "/" } else { path }),
    );
    let mut response = Response::new(Body::from(body));
    *response.status_mut() = status;
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=utf-8"),
    );
    response
}

/// Never runs the site's code. `no-store` so that nothing keeps the page after
/// the site is back.
fn closed_site_response(state: super::SiteState, host: &str, path: &str) -> Response {
    let (title, message) = match state {
        super::SiteState::OverLimit => (
            "Website over its limit",
            "This website has used up its plan's limit. Its owner can contact the host.",
        ),
        _ => (
            "Website suspended",
            "This website is suspended. Its owner can contact the host.",
        ),
    };
    let mut response = notice_page(StatusCode::SERVICE_UNAVAILABLE, "HTTP 503 · Unavailable", title, message, host, path);
    response.headers_mut().insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    response
}

fn escape_html(input: &str) -> String {
    input
        .replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#39;")
}

fn site_root_error_response(site_domain: &str, document_root: &std::path::Path) -> Response {
    let body = format!(
        "<!doctype html><html><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>Website root not ready</title></head><body><main><h1>Website root not ready</h1><p>The domain is configured, but no <code>index.html</code> or <code>index.php</code> front controller was found in its document root.</p><dl><dt>Domain</dt><dd>{site_domain}</dd><dt>Document root</dt><dd>{document_root}</dd></dl></main></body></html>",
        site_domain = escape_html(site_domain),
        document_root = escape_html(&document_root.display().to_string()),
    );
    let mut response = Response::new(Body::from(body));
    *response.status_mut() = StatusCode::INTERNAL_SERVER_ERROR;
    response.headers_mut().insert(
        header::CONTENT_TYPE,
        HeaderValue::from_static("text/html; charset=utf-8"),
    );
    response
}

fn format_http_date(_value: std::time::SystemTime) -> String {
    "Thu, 01 Jan 1970 00:00:00 GMT".to_string()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_shared_pc_keeps_its_panel_name_to_itself() {
        let panel = super::super::source::panel_site(
            vec!["p.localhost".into(), "192.168.0.106".into()],
            Path::new("panel"),
        );
        let lan: IpAddr = "192.168.0.50".parse().unwrap();
        let mapped_loopback: IpAddr = "::ffff:127.0.0.1".parse().unwrap();

        assert!(local_panel_host_allowed(&panel, "p.localhost", Some("127.0.0.1".parse().unwrap())));
        assert!(local_panel_host_allowed(&panel, "p.localhost:80", Some(mapped_loopback)));
        assert!(!local_panel_host_allowed(&panel, "p.localhost", Some(lan)), "Host header from the LAN");
        assert!(!local_panel_host_allowed(&panel, "P.Localhost.", Some(lan)));
        assert!(!local_panel_host_allowed(&panel, "p.localhost", None), "no peer, no panel");
        assert!(local_panel_host_allowed(&panel, "192.168.0.106", Some(lan)), "a name the user shared");
        assert!(local_panel_host_allowed(&panel, "192.168.0.106:80", Some(lan)));

        let mut site = panel.clone();
        site.id = "shop".into();
        site.scope = "user".into();
        assert!(local_panel_host_allowed(&site, "p.localhost", Some(lan)), "websites are not limited");
    }

    #[tokio::test]
    async fn an_acme_token_is_served_from_the_shared_folder_and_nothing_else_is() {
        let folder = tempfile::tempdir().unwrap();
        std::fs::write(folder.path().join("tok_en-1"), "tok_en-1.thumbprint").unwrap();
        std::fs::write(folder.path().join("secret.txt"), "no").unwrap();

        let response = acme_token_response(folder.path(), "/.well-known/acme-challenge/tok_en-1").unwrap();
        assert_eq!(response.headers()[header::CONTENT_TYPE], "text/plain");
        let body = axum::body::to_bytes(response.into_body(), 1024).await.unwrap();
        assert_eq!(&body[..], b"tok_en-1.thumbprint");

        for path in [
            "/.well-known/acme-challenge/missing",
            "/.well-known/acme-challenge/secret.txt",
            "/.well-known/acme-challenge/../tok_en-1",
            "/.well-known/acme-challenge/",
            "/tok_en-1",
        ] {
            assert!(acme_token_response(folder.path(), path).is_none(), "{path}");
        }
    }

    #[test]
    fn strips_share_prefix_and_keeps_query() {
        let uri: axum::http::Uri = "/app/x/y?z=1".parse().unwrap();
        assert_eq!(strip_uri_prefix(&uri, "/app").unwrap(), "/x/y?z=1");
        let uri: axum::http::Uri = "/app".parse().unwrap();
        assert_eq!(strip_uri_prefix(&uri, "/app/").unwrap(), "/");
        assert!(strip_uri_prefix(&uri, "/").is_none());
    }

    #[test]
    fn build_simple_response() {
        let response = simple_response(StatusCode::NOT_FOUND, "missing");
        assert_eq!(response.status(), StatusCode::NOT_FOUND);
    }

    #[test]
    fn system_sites_never_select_a_user_pool() {
        assert_eq!(user_pool_owner("system", Some("dpanel_localhost")), None);
        assert_eq!(user_pool_owner("SYSTEM", Some("root")), None);
        assert_eq!(
            user_pool_owner("user", Some("account_user")),
            Some("account_user")
        );
    }

    #[test]
    fn a_closed_site_gets_a_503_page_nothing_keeps() {
        let response = closed_site_response(crate::edge_gateway::SiteState::Suspended, "shop.test", "/");
        assert_eq!(response.status(), StatusCode::SERVICE_UNAVAILABLE);
        assert_eq!(response.headers()[header::CACHE_CONTROL], "no-store");
    }

    #[test]
    fn permits_well_known_without_exposing_other_hidden_paths() {
        assert!(!is_blocked_htaccess_path(
            "/.well-known/acme-challenge/example-token"
        ));
        assert!(is_blocked_htaccess_path("/.env"));
        assert!(!is_blocked_htaccess_path("/.well-known/security.txt"));
        assert!(!is_blocked_htaccess_path("/.well-known/assetlinks.json"));
        assert!(!is_blocked_htaccess_path("/.well-known/acme-challenge"));
        assert!(!is_blocked_htaccess_path("/.well-known/oauth-authorization-server"));
        assert!(!is_blocked_htaccess_path("/.well-known/oauth-protected-resource/api/mcp"));
        assert!(is_blocked_htaccess_path("/.well-known/oauth-protected-resource/.env"));
        assert!(is_blocked_htaccess_path("/.well-knownx/a"));
    }

    #[test]
    fn serves_web_app_manifests_but_not_other_json() {
        assert!(!is_blocked_htaccess_path("/manifest.json"));
        assert!(!is_blocked_htaccess_path("/app/Manifest.JSON"));
        assert!(is_blocked_htaccess_path("/composer.json"));
        assert!(is_blocked_htaccess_path("/auth.json"));
        assert!(is_blocked_htaccess_path("/manifest.json.bak.json"));
        assert!(is_blocked_htaccess_path("/.git/manifest.json"));
    }

    #[test]
    fn browsers_cannot_send_pgadmin_identity_headers() {
        let mut headers = axum::http::HeaderMap::new();
        headers.insert("x-dpanel-pgadmin-user", HeaderValue::from_static("dpanel-admin"));
        headers.insert("x_dpanel_pgadmin_user", HeaderValue::from_static("dpanel-admin"));
        headers.insert("x-pgadmin-webserver-secret", HeaderValue::from_static("guess"));
        headers.insert("x_pgadmin_webserver_secret", HeaderValue::from_static("guess"));
        headers.insert("accept", HeaderValue::from_static("text/html"));
        strip_pgadmin_identity_headers(&mut headers);
        assert_eq!(headers.len(), 1);
        assert!(headers.contains_key("accept"));
    }

    #[test]
    fn only_sessionless_pgadmin_entry_pages_are_intercepted() {
        let request = |uri: &str, cookie: Option<&str>| {
            let mut builder = Request::builder().method("GET").uri(uri);
            if let Some(cookie) = cookie {
                builder = builder.header(header::COOKIE, cookie);
            }
            builder.body(Body::empty()).unwrap()
        };
        assert!(is_anonymous_pgadmin_entry(&request("/pgadmin4/", None), "/pgadmin4"));
        assert!(is_anonymous_pgadmin_entry(&request("/pgadmin4/login", Some("pga4_session=x")), "/pgadmin4/login"));
        assert!(!is_anonymous_pgadmin_entry(
            &request("/pgadmin4/", Some("PGADMIN_LANGUAGE=en; pga4_session=abc")),
            "/pgadmin4"
        ));
        assert!(!is_anonymous_pgadmin_entry(&request("/pgadmin4/browser/", None), "/pgadmin4/browser"));
    }
}
