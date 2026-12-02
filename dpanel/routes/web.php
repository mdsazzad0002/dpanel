<?php
use Illuminate\Http\Request;
use App\Http\Controllers\BackgroundTaskController;
use App\Http\Controllers\AiGatewayApiKeyController;
use App\Http\Controllers\AiGatewayController;
use App\Http\Controllers\AiGatewayMediaController;
use App\Http\Controllers\AiGatewayLocalLlmController;
use App\Http\Controllers\AiGatewayVoiceController;
use App\Http\Controllers\AiGatewayLogController;
use App\Http\Controllers\AiGatewayModelController;
use App\Http\Controllers\AiGatewayProviderController;
use App\Http\Controllers\Api\AiGatewayApiController;
use App\Http\Controllers\Api\McpController;
use App\Http\Controllers\Api\McpOAuthController;
use App\Http\Controllers\Api\WhmcsController;
use App\Http\Controllers\Auth\TelegramWebhookController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\Seo\PreviewProxyController;
use App\Http\Controllers\BillingSystemController;
use App\Http\Controllers\GithubIntegrationController;
use App\Http\Controllers\Webhooks\GitDeployWebhookController;
use App\Http\Controllers\CloneShareController;
use App\Http\Controllers\SitePushApiController;
use App\Http\Controllers\PanelLinkController;
use App\Http\Controllers\BandwidthController;
use App\Http\Controllers\UsageController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DnsController;
use App\Http\Controllers\DnsFindReplaceController;
use App\Http\Controllers\DnsZoneConnectionController;
use App\Http\Controllers\DnsZoneDnssecController;
use App\Http\Controllers\DnsZoneFileController;
use App\Http\Controllers\AiMemoryController;
use App\Http\Controllers\Email\MailAiController;
use App\Http\Controllers\Email\MailAutoresponderController;
use App\Http\Controllers\Email\MailForwarderController;
use App\Http\Controllers\Email\MailQueueController;
use App\Http\Controllers\Email\MailSendLimitController;
use App\Http\Controllers\Email\SmtpRelayController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\Settings\ApiTokenController;
use App\Http\Controllers\Settings\BrandingController;
use App\Http\Controllers\Settings\ExtensionController;
use App\Http\Controllers\Settings\IpAddressController;
use App\Http\Controllers\Settings\PanelUpdateController;
use App\Http\Controllers\MailBimiController;
use App\Http\Controllers\MailClientController;
use App\Http\Controllers\MailContactController;
use App\Http\Controllers\MailHealthController;
use App\Http\Controllers\MigrationController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PackagePlanController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PanelSearchController;
use App\Http\Controllers\PhpManagementController;
use App\Http\Controllers\PhpWorkersController;
use App\Http\Controllers\XSendfileController;
use App\Http\Controllers\MongoAdminController;
use App\Http\Controllers\MongodbController;
use App\Http\Controllers\PostgresqlController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RedisCacheController;
use App\Http\Controllers\RemoteMysqlAccessController;
use App\Http\Controllers\RoleManagementController;
use App\Http\Controllers\SecurityCenterController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\Security\FirewallRuleController;
use App\Http\Controllers\Security\WafBanController;
use App\Http\Controllers\Security\LoginUserController;
use App\Http\Controllers\Fail2banController;
use App\Http\Controllers\Security\LoginAuditController;
use App\Http\Controllers\DockerController;
use App\Http\Controllers\Docker\DockerNetworkController;
use App\Http\Controllers\Docker\DockerStackController;
use App\Http\Controllers\Docker\DockerSystemController;
use App\Http\Controllers\Docker\DockerVolumeController;
use App\Http\Controllers\MailHostnameController;
use App\Http\Controllers\McpAccessGroupController;
use App\Http\Controllers\McpOAuthConsentController;
use App\Http\Controllers\McpTokenController;
use App\Http\Controllers\SelfConnectionController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerTaskController;
use App\Http\Controllers\SsoController;
use App\Http\Controllers\SystemMailController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WebsiteTrashBackupController;
use App\Http\Controllers\WebTrashController;
use Illuminate\Support\Facades\Auth;
use App\Support\Platform\PlatformCapabilities;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (Auth::check() && session('panel_session_token')) {
        return redirect()->route('dashboard', [
            'token' => session('panel_session_token'),
        ]);
    }

    return redirect()->route('login');
});

Route::get('/test-https', function (Request $request) {
    return [
        'secure' => $request->isSecure(),
        'scheme' => $request->getScheme(),
        'url' => $request->fullUrl(),
    ];
});


// Public legal pages — no auth required, linked from the login screen and
// the authenticated panel footer alike.
Route::get('/privacy-policy', [PageController::class, 'privacyPolicy'])->name('privacy-policy');
Route::get('/terms-and-conditions', [PageController::class, 'termsAndConditions'])->name('terms-and-conditions');

Route::get('/dpt{token}/login', function () {
    // Viewing the login screen must not revoke the current token. Rotation
    // happens only after the user explicitly submits the login form.
    return redirect()->route('login');
})->where('token', '[0-9a-fA-F]{64}');

Route::middleware(['panel.session'])->group(function (): void {
    Route::match(['get', 'post'], '/webmail', [EmailController::class, 'webmailEntry'])
        ->name('webmail.mailbox');
});

// Public on purpose: the login page shows the server's logo (backlog U4).
Route::get('/branding/{branding}/logo', [BrandingController::class, 'logo'])->name('branding.logo');
Route::post('/sso/webmail/consume', [SsoController::class, 'consumeWebmail'])
    ->name('sso.webmail.consume');

// Public on purpose: Gmail, Yahoo and Apple Mail fetch a domain's BIMI logo
// from the URL in its default._bimi DNS record, without any login.
Route::get('/bimi/{domain}.svg', [MailBimiController::class, 'show'])
    ->where('domain', '[A-Za-z0-9.-]+')
    ->middleware('throttle:120,1')
    ->name('bimi.logo');

Route::post('/telegram/webhook', [TelegramWebhookController::class, 'store'])
    ->name('telegram.webhook');

// Deliberately outside the dpt{token}/auth group — a quick-export download link
// is meant to be shareable with someone who isn't logged into the panel at all.
// The random, single-purpose downloadToken (see BackupController::quickExportDownload)
// is the only credential; it's short-lived and tied to one file.
Route::get('/quick-exports/download/{downloadToken}', [BackupController::class, 'quickExportDownload'])
    ->middleware('throttle:30,1')
    ->name('quick-exports.download');
// Deliberately outside the dpt{token}/auth group — a Clone & Share package is
// meant to be pulled by a *different* server that isn't logged into this panel at
// all. Same single-purpose-token model as the quick-export download link above.
Route::get('/clone-share/download/{downloadToken}', [CloneShareController::class, 'download'])
    ->middleware('throttle:30,1')
    ->name('clone-share.download');
// Push to Live: another panel (often a local box with no public address, so
// this server can't pull from it) pushes a website here. Bearer push token
// only — no session, cookies or CSRF (see SitePushApiController).
Route::prefix('/api/site-push/v1')
    ->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \App\Http\Middleware\HandleInertiaRequests::class,
    ])
    ->group(function (): void {
        Route::post('/handshake', [SitePushApiController::class, 'handshake'])->middleware('throttle:30,1')->name('api.site-push.handshake');
        Route::post('/files/manifest', [SitePushApiController::class, 'fileManifest'])->middleware('throttle:10,1')->name('api.site-push.files.manifest');
        Route::post('/uploads', [SitePushApiController::class, 'startUpload'])->middleware('throttle:10,1')->name('api.site-push.uploads.store');
        Route::post('/uploads/{uploadId}/chunks/{index}', [SitePushApiController::class, 'chunk'])->whereUuid('uploadId')->whereNumber('index')->middleware('throttle:600,1')->name('api.site-push.uploads.chunk');
        Route::post('/uploads/{uploadId}/complete', [SitePushApiController::class, 'complete'])->whereUuid('uploadId')->middleware('throttle:10,1')->name('api.site-push.uploads.complete');
        Route::get('/uploads/{uploadId}', [SitePushApiController::class, 'status'])->whereUuid('uploadId')->middleware('throttle:120,1')->name('api.site-push.uploads.status');
    });
// Outside the panel session too: the URL Inspection Preview frame has an opaque
// origin and sends no cookies. The token signs the site's origin (PreviewProxy).
// No session or cookies either, or every proxied file would start a session.
Route::get('/seo/preview-proxy/{token}/{path?}', [PreviewProxyController::class, 'show'])
    ->where('path', '.*')
    ->middleware('throttle:1200,1')
    ->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \App\Http\Middleware\HandleInertiaRequests::class,
    ])
    ->name('seo.preview-proxy');
Route::post('/api/v1/alias', [RedisCacheController::class, 'aliasApiHandle'])->middleware('throttle:30,1')->name('api.alias');
Route::prefix('/api/whmcs/v1')->middleware(['whmcs.auth', 'throttle:120,1'])->group(function (): void {
    Route::post('/handshake', [WhmcsController::class, 'handshake'])->name('api.whmcs.handshake');
    Route::post('/plans', [WhmcsController::class, 'plans'])->name('api.whmcs.plans');
    Route::post('/provision', [WhmcsController::class, 'provision'])->name('api.whmcs.provision');
    Route::post('/account/{action}', [WhmcsController::class, 'lifecycle'])->whereIn('action', ['change-plan', 'suspend', 'unsuspend', 'terminate'])->name('api.whmcs.lifecycle');
    Route::post('/sso', [WhmcsController::class, 'issueSso'])->name('api.whmcs.sso');
});
Route::get('/whmcs/sso/{token}', [WhmcsController::class, 'consumeSso'])->middleware('throttle:20,1')->name('whmcs.sso.consume');

// External, OpenAI/OpenRouter-compatible AI Gateway API. Authenticated via
// `Authorization: Bearer sk-ag-...` (see AiGatewayApiKeyController for issuing
// keys), not the panel session — meant for use from outside the panel.
Route::middleware(['ai_gateway.key', 'throttle:ai-gateway'])->group(function (): void {
    Route::get('/api/v1/models', [AiGatewayApiController::class, 'models'])->name('api.ai-gateway.models');
    Route::post('/api/v1/chat/completions', [AiGatewayApiController::class, 'chatCompletions'])->name('api.ai-gateway.chat.completions');
    Route::post('/api/v1/images/generations', [AiGatewayApiController::class, 'imageGenerations'])->name('api.ai-gateway.images.generations');
    Route::post('/api/v1/audio/transcriptions', [AiGatewayApiController::class, 'audioTranscriptions'])->name('api.ai-gateway.audio.transcriptions');
    Route::post('/api/v1/audio/translations', [AiGatewayApiController::class, 'audioTranslations'])->name('api.ai-gateway.audio.translations');
});
// Remote MCP (Model Context Protocol) endpoint, so AI clients such as Claude
// or Cursor can diagnose and fix this server from anywhere. Authenticated via
// `Authorization: Bearer dp-mcp-...` (issued under Settings → MCP Access),
// not the panel session.
Route::match(['GET', 'POST', 'DELETE'], '/api/mcp', [McpController::class, 'handle'])
    ->middleware(['mcp.token', 'throttle:'.config('mcp.rate_limit', 120).',1'])
    ->name('api.mcp');

// OAuth 2.1 sign-in for MCP clients that don't take a pasted token (e.g.
// claude.ai connectors). The consent screen is inside the panel session below.
Route::get('/.well-known/oauth-protected-resource/{path?}', [McpOAuthController::class, 'protectedResource'])
    ->where('path', '.*')->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-authorization-server/{path?}', [McpOAuthController::class, 'authorizationServer'])
    ->where('path', '.*')->name('mcp.oauth.metadata');
Route::post('/oauth/register', [McpOAuthController::class, 'register'])
    ->middleware('throttle:10,1')->name('mcp.oauth.register');
Route::get('/oauth/authorize', [McpOAuthController::class, 'authorizeRequest'])
    ->middleware('throttle:30,1')->name('mcp.oauth.authorize');
Route::post('/oauth/token', [McpOAuthController::class, 'token'])
    ->middleware('throttle:60,1')->name('mcp.oauth.token');
Route::post('/oauth/revoke', [McpOAuthController::class, 'revoke'])
    ->middleware('throttle:30,1')->name('mcp.oauth.revoke');
Route::get('/telegram/webhook-url', [TelegramWebhookController::class, 'url'])
    ->name('telegram.webhook-url');

// GitHub OAuth redirect_uri must be a fixed URL registered on the admin's
// GitHub app, so it can't carry the rotating dpt token — it relies on the
// browser session and the state saved by GithubIntegrationController::connect().
Route::get('/github/oauth/callback', [GithubIntegrationController::class, 'callback'])
    ->middleware('throttle:30,1')
    ->name('github.oauth.callback');

// Push-to-deploy: one URL + HMAC secret per website deployment.
Route::post('/webhooks/git/{deployment}', GitDeployWebhookController::class)
    ->middleware('throttle:60,1')
    ->name('webhooks.git.deploy');

Route::prefix('dpt{token}')
    ->where(['token' => '[0-9a-fA-F]{64}'])
    ->middleware(['panel.session', 'auth'])
    ->group(function (): void {
        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->name('dashboard');
        Route::get('/dashboard/usage', fn (Request $request, string $token) => redirect()->route('bandwidth.index', ['token' => $token, ...$request->only('month')]))
            ->name('dashboard.usage');
        Route::get('/bandwidth', [BandwidthController::class, 'index'])
            ->name('bandwidth.index');
        Route::get('/usage', [UsageController::class, 'index'])
            ->name('usage.index');
        Route::get('/usage/{id}/history', [UsageController::class, 'history'])
            ->middleware('throttle:60,1')
            ->name('usage.history');

        Route::get('/billing', [BillingSystemController::class, 'index'])
            ->middleware('role:admin|superadmin')
            ->name('billing.index');
        Route::get('/billing/whmcs', [BillingSystemController::class, 'whmcs'])
            ->middleware('role:admin|superadmin')
            ->name('billing.whmcs');

        Route::get('/search', [PanelSearchController::class, 'index'])
            ->name('panel.search');

        Route::get('/notifications', [NotificationController::class, 'index'])
            ->name('notifications.index');
        Route::get('/notifications/all', [NotificationController::class, 'all'])
            ->name('notifications.all');
        Route::get('/notifications/{id}', [NotificationController::class, 'show'])
            ->name('notifications.show');
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])
            ->name('notifications.read');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])
            ->name('notifications.read-all');
        Route::delete('/notifications', [NotificationController::class, 'destroyAll'])
            ->name('notifications.clear');

        Route::middleware('auth')->group(function () {
            // The floating task queue's cards: any queued background work of
            // the signed-in user (see App\Services\Tasks\BackgroundTaskQueue).
            Route::get('/tasks/queue', [BackgroundTaskController::class, 'index'])
                ->name('tasks.queue.status');
            Route::delete('/tasks/queue/{taskId}', [BackgroundTaskController::class, 'destroy'])
                ->name('tasks.queue.dismiss');

            Route::redirect('/dpanel', '/servers')
                ->middleware('role:admin|reseller|general|general_user')
                ->name('dpanel.index');

            Route::get('/servers', [ServerController::class, 'index'])
                ->middleware('role:admin|reseller')
                ->name('servers.index');
            Route::get('/servers/create', [ServerController::class, 'create'])
                ->middleware('role:admin|reseller')
                ->name('servers.create');
            Route::post('/servers', [ServerController::class, 'store'])
                ->middleware('role:admin|reseller')
                ->name('servers.store');
            Route::get('/servers/{server}', [ServerController::class, 'show'])
                ->middleware('role:admin|reseller')
                ->name('servers.show');
            Route::get('/servers/{server}/edit', [ServerController::class, 'edit'])
                ->middleware('role:admin|reseller')
                ->name('servers.edit');
            Route::patch('/servers/{server}', [ServerController::class, 'update'])
                ->middleware('role:admin|reseller')
                ->name('servers.update');
            Route::delete('/servers/{server}', [ServerController::class, 'destroy'])
                ->middleware('role:admin|reseller')
                ->name('servers.destroy');
            Route::post('/servers/{server}/test-connection', [ServerController::class, 'testConnection'])
                ->middleware('role:admin|reseller')
                ->name('servers.test-connection');
            Route::post('/servers/{server}/scan', [ServerController::class, 'scanInventory'])
                ->middleware('role:admin|reseller')
                ->name('servers.scan');

            Route::redirect('/commands', '/servers');
            Route::redirect('/commands/{any}', '/servers')->where('any', '.*');
            Route::get('/server-tasks', [ServerTaskController::class, 'index'])
                ->middleware('role:admin|reseller')
                ->name('server-tasks.index');
            Route::get('/server-tasks/create', [ServerTaskController::class, 'create'])
                ->middleware('role:admin|reseller')
                ->name('server-tasks.create');
            Route::post('/server-tasks', [ServerTaskController::class, 'store'])
                ->middleware('role:admin|reseller')
                ->name('server-tasks.store');
            Route::get('/server-tasks/{task}', [ServerTaskController::class, 'show'])
                ->middleware('role:admin|reseller')
                ->name('server-tasks.show');
            Route::post('/server-tasks/{task}/start', [ServerTaskController::class, 'start'])
                ->middleware('role:admin|reseller')
                ->name('server-tasks.start');
            Route::post('/server-tasks/{task}/cancel', [ServerTaskController::class, 'cancel'])
                ->middleware('role:admin|reseller')
                ->name('server-tasks.cancel');

            Route::get('/settings/branding', [BrandingController::class, 'edit'])
                ->middleware('role:admin|reseller')
                ->name('settings.branding');
            Route::post('/settings/branding', [BrandingController::class, 'update'])
                ->middleware('role:admin|reseller')
                ->name('settings.branding.update');
            // Each user's own tokens for the public API (U1, routes/api.php).
            Route::get('/settings/api-tokens', [ApiTokenController::class, 'index'])
                ->name('settings.api-tokens');
            Route::post('/settings/api-tokens', [ApiTokenController::class, 'store'])
                ->middleware('throttle:20,1')
                ->name('settings.api-tokens.store');
            Route::delete('/settings/api-tokens/{apiToken}', [ApiTokenController::class, 'destroy'])
                ->whereNumber('apiToken')
                ->name('settings.api-tokens.destroy');
            // Updating dPanel itself and rolling it back (U6).
            Route::middleware('role:admin')->prefix('system/updates')->name('system.updates.')->group(function (): void {
                Route::get('/', [PanelUpdateController::class, 'index'])->name('index');
                Route::get('/check', [PanelUpdateController::class, 'check'])->middleware('throttle:20,1')->name('check');
                Route::get('/status', [PanelUpdateController::class, 'status'])->name('status');
                Route::post('/', [PanelUpdateController::class, 'update'])->middleware('throttle:10,1')->name('update');
                Route::post('/rollback', [PanelUpdateController::class, 'rollback'])->middleware('throttle:10,1')->name('rollback');
            });
            // Extensions: installed from a manifest, acting through their own scoped API token (U7).
            Route::middleware('role:admin')->prefix('system/extensions')->name('system.extensions.')->group(function (): void {
                Route::get('/', [ExtensionController::class, 'index'])->name('index');
                Route::post('/review', [ExtensionController::class, 'review'])->middleware('throttle:30,1')->name('review');
                Route::post('/', [ExtensionController::class, 'store'])->middleware('throttle:20,1')->name('store');
                Route::put('/{extension}/state', [ExtensionController::class, 'state'])->whereNumber('extension')->name('state');
                Route::post('/{extension}/credentials', [ExtensionController::class, 'credentials'])->whereNumber('extension')->middleware('throttle:10,1')->name('credentials');
                Route::post('/{extension}/ping', [ExtensionController::class, 'ping'])->whereNumber('extension')->middleware('throttle:20,1')->name('ping');
                Route::delete('/{extension}', [ExtensionController::class, 'destroy'])->whereNumber('extension')->name('destroy');
                Route::get('/{extension}/page', [ExtensionController::class, 'page'])->whereNumber('extension')->name('page');
            });
            // The IP pool (U5): admins manage it, a reseller passes their addresses on.
            Route::middleware('role:admin|reseller')->prefix('system/ip-addresses')->name('system.ip-addresses.')->group(function (): void {
                Route::get('/', [IpAddressController::class, 'index'])->name('index');
                Route::patch('/{id}', [IpAddressController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1')->name('update');
                Route::middleware('role:admin')->group(function (): void {
                    Route::post('/', [IpAddressController::class, 'store'])->middleware('throttle:30,1')->name('store');
                    Route::post('/{id}/main', [IpAddressController::class, 'makeMain'])->whereNumber('id')->middleware('throttle:10,1')->name('main');
                    Route::delete('/{id}', [IpAddressController::class, 'destroy'])->whereNumber('id')->middleware('throttle:30,1')->name('destroy');
                });
            });
            // Forward-only addresses, catch-all, automatic replies and the relay (M1-M3, M8).
            Route::get('/emails/forwarders', [MailForwarderController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.forwarders');
            Route::post('/emails/forwarders', [MailForwarderController::class, 'store'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.forwarders.store');
            Route::delete('/emails/forwarders/{id}', [MailForwarderController::class, 'destroy'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.forwarders.destroy');
            Route::put('/emails/catch-all', [MailForwarderController::class, 'catchAll'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.catch-all');
            Route::get('/emails/smtp-relay', [SmtpRelayController::class, 'show'])
                ->middleware('role:admin')
                ->name('emails.smtp-relay');
            Route::put('/emails/smtp-relay', [SmtpRelayController::class, 'update'])
                ->middleware('role:admin')
                ->name('emails.smtp-relay.update');
            Route::delete('/emails/smtp-relay', [SmtpRelayController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('emails.smtp-relay.destroy');
            Route::get('/emails/{id}/autoresponder', [MailAutoresponderController::class, 'show'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.autoresponder');
            Route::put('/emails/{id}/autoresponder', [MailAutoresponderController::class, 'update'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.autoresponder.update');
            // Before the /emails/{id} routes, which would otherwise take "system-mail" as an id.
            Route::get('/emails/system-mail', [SystemMailController::class, 'show'])
                ->middleware('role:admin')
                ->name('emails.system-mail');
            Route::put('/emails/system-mail', [SystemMailController::class, 'update'])
                ->middleware('role:admin')
                ->name('emails.system-mail.update');
            Route::delete('/emails/system-mail', [SystemMailController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('emails.system-mail.destroy');
            Route::post('/emails/system-mail/test', [SystemMailController::class, 'test'])
                ->middleware(['role:admin', 'throttle:5,1'])
                ->name('emails.system-mail.test');
            Route::get('/emails/create', [EmailController::class, 'create'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.create');
            Route::get('/emails/{id}/connect-device', [EmailController::class, 'connectionGuide'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.connect-device');
            Route::post('/emails/{id}/connect-device/send', [EmailController::class, 'sendConnectionGuide'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:5,1'])
                ->name('emails.connect-device.send');
            Route::get('/mail-health', [MailHealthController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|view_mail_health')
                ->name('mail-health.index');
            Route::post('/mail-health/clear-log', [MailHealthController::class, 'clearLog'])
                ->middleware(['role:admin|superadmin', 'throttle:5,1'])
                ->name('mail-health.clear-log');
            Route::get('/mail-health/download-log', [MailHealthController::class, 'downloadLog'])
                ->middleware(['role:admin|superadmin', 'throttle:10,1'])
                ->name('mail-health.download-log');
            Route::post('/mail-health/outbound-check', [MailHealthController::class, 'outboundCheck'])
                ->middleware(['role:admin|superadmin', 'throttle:5,1'])
                ->name('mail-health.outbound-check');
            Route::patch('/mail-health/outbound-gate', [MailHealthController::class, 'setOutboundGate'])
                ->middleware(['role:admin|superadmin', 'throttle:10,1'])
                ->name('mail-health.outbound-gate');
            Route::delete('/mail-health/queue', [MailQueueController::class, 'destroy'])
                ->middleware(['role:admin|superadmin', 'throttle:20,1'])
                ->name('mail-health.queue.destroy');
            Route::post('/mail-health/queue/retry', [MailQueueController::class, 'retry'])
                ->middleware(['role:admin|superadmin', 'throttle:5,1'])
                ->name('mail-health.queue.retry');
            Route::get('/mail-health/send-limits', [MailSendLimitController::class, 'index'])
                ->middleware(['role:admin|superadmin', 'throttle:30,1'])
                ->name('mail-health.send-limits');
            Route::post('/mail-health/send-limits/apply', [MailSendLimitController::class, 'apply'])
                ->middleware(['role:admin|superadmin', 'throttle:5,1'])
                ->name('mail-health.send-limits.apply');
            Route::post('/emails', [EmailController::class, 'store'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.store');
            Route::get('/emails/{id}/edit', [EmailController::class, 'edit'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.edit');
            Route::patch('/emails/{id}', [EmailController::class, 'update'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.update');
            Route::delete('/emails/{id}', [EmailController::class, 'destroy'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.destroy');
            Route::post('/emails/{id}/enable', [EmailController::class, 'enable'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:10,1'])
                ->name('emails.enable');
            Route::patch('/emails/{id}/delivery-mode', [EmailController::class, 'setDeliveryMode'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.delivery-mode');
            Route::patch('/emails/{id}/reseller', [EmailController::class, 'assignReseller'])
                ->middleware('role:admin')
                ->name('emails.assign-reseller');
            Route::patch('/emails/{id}/owner', [EmailController::class, 'assignOwner'])
                ->middleware('role:admin|reseller')
                ->name('emails.assign-owner');
            Route::post('/emails/{id}/disable', [EmailController::class, 'disable'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.disable');

            // Who may open which mailbox is decided per mailbox by Mailbox::visibleTo().
            Route::get('/mail-image', [MailClientController::class, 'image'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:600,1'])
                ->name('mailbox.image');

            Route::get('/mail/{id}', [MailClientController::class, 'show'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.open');

            Route::get('/mail/{id}/data', [MailClientController::class, 'data'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.data');

            Route::get('/mail/{id}/message', [MailClientController::class, 'message'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.message');

            Route::get('/mail/{id}/thread', [MailClientController::class, 'thread'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:120,1'])
                ->name('mailbox.thread');

            Route::get('/mail-avatar', [MailClientController::class, 'avatar'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:600,1'])
                ->name('mailbox.avatar');

            Route::post('/mail/{id}/photo', [MailClientController::class, 'uploadPhoto'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:20,1'])
                ->name('mailbox.photo');

            Route::delete('/mail/{id}/photo', [MailClientController::class, 'deletePhoto'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.photo.destroy');

            Route::get('/mail/{id}/raw', [MailClientController::class, 'raw'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:60,1'])
                ->name('mailbox.raw');

            Route::get('/mail/{id}/raw/download', [MailClientController::class, 'rawDownload'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:60,1'])
                ->name('mailbox.raw-download');

            Route::post('/mail/{id}/send', [MailClientController::class, 'send'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.send');

            Route::get('/mail/{id}/contacts', [MailContactController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.contacts');
            Route::post('/mail/{id}/contacts', [MailContactController::class, 'store'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:60,1'])
                ->name('mailbox.contacts.store');
            Route::delete('/mail/{id}/contacts/{contact}', [MailContactController::class, 'destroy'])
                ->where('contact', '[0-9]+')
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.contacts.destroy');

            // Webmail AI: summary and reply draft through the AI Gateway.
            Route::post('/mail/{id}/ai/summary', [MailAiController::class, 'summary'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:20,1'])
                ->name('mailbox.ai.summary');
            Route::post('/mail/{id}/ai/reply', [MailAiController::class, 'reply'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:20,1'])
                ->name('mailbox.ai.reply');
            Route::post('/mail/{id}/ai/compose', [MailAiController::class, 'compose'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:20,1'])
                ->name('mailbox.ai.compose');
            Route::post('/mail/{id}/ai/polish', [MailAiController::class, 'polish'])
                ->middleware(['role_or_permission:admin|reseller|manage_email', 'throttle:30,1'])
                ->name('mailbox.ai.polish');

            Route::post('/mail/{id}/delete', [MailClientController::class, 'delete'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.delete-message');

            Route::get('/emails/{id}/login', function (string $token, string $id) {
                return redirect()->route('mailbox.open', [
                    'id' => $id,
                    'token' => $token,
                ]);
            })
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.login');

            Route::get('/emails/{id}/login/data', [MailClientController::class, 'data'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.data');

            Route::post('/emails/{id}/login/send', [MailClientController::class, 'send'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.send');

            Route::post('/emails/{id}/login/delete', [MailClientController::class, 'delete'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.delete-message');

            Route::get('/emails/list', [EmailController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('emails.list');

            Route::get('/emails/guide', [EmailController::class, 'dnsGuide'])
                ->middleware('role_or_permission:admin|reseller|manage_mail_dns')
                ->name('emails.guide');
            Route::post('/emails/guide/bimi', [MailBimiController::class, 'store'])
                ->middleware(['role_or_permission:admin|reseller|manage_mail_dns', 'throttle:10,1'])
                ->name('emails.guide.bimi');
            Route::delete('/emails/guide/bimi', [MailBimiController::class, 'destroy'])
                ->middleware('role_or_permission:admin|reseller|manage_mail_dns')
                ->name('emails.guide.bimi.destroy');
            Route::post('/emails/guide/dkim', [EmailController::class, 'generateDkim'])
                ->middleware(['role_or_permission:admin|reseller|manage_mail_dns', 'throttle:10,1'])
                ->name('emails.guide.dkim');
            Route::post('/emails/guide/apply-zone', [EmailController::class, 'applyDnsZone'])
                ->middleware(['role_or_permission:admin|reseller|manage_mail_dns', 'throttle:10,1'])
                ->name('emails.guide.apply-zone');
            Route::get('/emails/guide/export/{domain}', [EmailController::class, 'exportDnsZone'])
                ->where('domain', '[A-Za-z0-9.-]+')
                ->middleware('role_or_permission:admin|reseller|manage_mail_dns')
                ->name('emails.guide.export');
            Route::get('/emails/mail-ssl', [MailHostnameController::class, 'page'])
                ->middleware('role_or_permission:admin|manage_mail_server')
                ->name('emails.mail-ssl');
            Route::get('/emails/mail-hostname', [MailHostnameController::class, 'show'])
                ->middleware('role_or_permission:admin|manage_mail_server')
                ->name('emails.mail-hostname.show');
            Route::post('/emails/mail-hostname', [MailHostnameController::class, 'update'])
                ->middleware(['role_or_permission:admin|manage_mail_server', 'throttle:10,1'])
                ->name('emails.mail-hostname.update');
            Route::get('/emails/mail-ips', [MailHostnameController::class, 'ips'])
                ->middleware('role_or_permission:admin|manage_mail_server')
                ->name('emails.mail-ips');
            Route::post('/emails/mail-ips', [MailHostnameController::class, 'storeIp'])
                ->middleware(['role_or_permission:admin|manage_mail_server', 'throttle:10,1'])
                ->name('emails.mail-ips.store');
            Route::patch('/emails/mail-ips/{id}', [MailHostnameController::class, 'updateIp'])
                ->middleware(['role_or_permission:admin|manage_mail_server', 'throttle:10,1'])
                ->name('emails.mail-ips.update');
            Route::delete('/emails/mail-ips/{id}', [MailHostnameController::class, 'destroyIp'])
                ->middleware(['role_or_permission:admin|manage_mail_server', 'throttle:10,1'])
                ->name('emails.mail-ips.destroy');
            Route::post('/emails/mail-ips/assign', [MailHostnameController::class, 'assignDomain'])
                ->middleware(['role_or_permission:admin|manage_mail_server', 'throttle:30,1'])
                ->name('emails.mail-ips.assign');
            Route::post('/emails/mail-ips/ssl', [MailHostnameController::class, 'issueTls'])
                ->middleware(['role_or_permission:admin|manage_mail_server', 'throttle:5,1'])
                ->name('emails.mail-ips.ssl');
            Route::get('/emails/guide/verify/{domain}', [EmailController::class, 'verifyDns'])
                ->where('domain', '[A-Za-z0-9.-]+')
                ->middleware(['role_or_permission:admin|reseller|manage_mail_dns', 'throttle:20,1'])
                ->name('emails.guide.verify');

            Route::post('/mail/{id}/bulk', [MailClientController::class, 'bulk'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.bulk');

            Route::post('/mail/{id}/mark-read', [MailClientController::class, 'markRead'])
                ->middleware('role_or_permission:admin|reseller|manage_email')
                ->name('mailbox.mark-read');

            Route::redirect('/package-plans', '/packages');
            Route::get('/packages', [PackagePlanController::class, 'index'])
                ->middleware('role_or_permission:admin|superadmin|reseller|manage_packages')
                ->name('packages.index');
            Route::get('/packages/create', [PackagePlanController::class, 'create'])
                ->middleware('role_or_permission:admin|superadmin|reseller|manage_packages')
                ->name('packages.create');
            Route::post('/packages', [PackagePlanController::class, 'store'])
                ->middleware('role_or_permission:admin|superadmin|reseller|manage_packages')
                ->name('packages.store');
            Route::get('/packages/{id}/edit', [PackagePlanController::class, 'edit'])
                ->middleware('role_or_permission:admin|superadmin|reseller|manage_packages')
                ->name('packages.edit');
            Route::patch('/packages/{id}', [PackagePlanController::class, 'update'])
                ->middleware('role_or_permission:admin|superadmin|reseller|manage_packages')
                ->name('packages.update');
            Route::delete('/packages/{id}', [PackagePlanController::class, 'destroy'])
                ->middleware('role_or_permission:admin|superadmin|reseller|manage_packages')
                ->name('packages.destroy');

            Route::get('/backups', [BackupController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.index');

            Route::get('/migrations', [MigrationController::class, 'index'])->middleware('role:admin|reseller')->name('migrations.index');
            Route::get('/migrations/cpanel', [MigrationController::class, 'cpanel'])->middleware('role:admin|reseller')->name('migrations.cpanel');
            Route::get('/migrations/cpanel-partial', [MigrationController::class, 'cpanelPartial'])->middleware('role:admin|reseller')->name('migrations.cpanel-partial');
            Route::get('/migrations/directadmin', [MigrationController::class, 'directadmin'])->middleware('role:admin|reseller')->name('migrations.directadmin');
            Route::get('/migrations/plesk', [MigrationController::class, 'plesk'])->middleware('role:admin|reseller')->name('migrations.plesk');
            Route::get('/migrations/wordpress', [MigrationController::class, 'wordpress'])->middleware('role:admin|reseller')->name('migrations.wordpress');
            Route::get('/migrations/dpanel', [MigrationController::class, 'dpanel'])->middleware('role:admin')->name('migrations.dpanel');
            Route::post('/migrations/dpanel', [MigrationController::class, 'prepareDpanelImport'])->middleware(['role:admin', 'throttle:10,1'])->name('migrations.dpanel.prepare');
            Route::post('/migrations/dpanel/{migrationImport}/chunks', [MigrationController::class, 'uploadDpanelImportChunk'])->middleware(['role:admin', 'throttle:3000,1'])->name('migrations.dpanel.chunks');
            Route::post('/migrations/dpanel/{migrationImport}/complete', [MigrationController::class, 'completeDpanelImport'])->middleware(['role:admin', 'throttle:10,1'])->name('migrations.dpanel.complete');
            Route::post('/migrations/dpanel/{migrationImport}/restore', [MigrationController::class, 'restoreDpanel'])->middleware(['role:admin', 'throttle:2,1'])->name('migrations.dpanel.restore');
            // dPanel ⇄ dPanel live connection (PanelLinkController, RunPanelTransferJob).
            Route::middleware('role:admin')->prefix('/migrations/dpanel/link')->name('migrations.dpanel.link.')->group(function (): void {
                Route::get('/', [PanelLinkController::class, 'index'])->name('index');
                Route::post('/connections', [PanelLinkController::class, 'store'])->middleware('throttle:10,1')->name('connections.store');
                Route::post('/connections/{connection}/test', [PanelLinkController::class, 'test'])->middleware('throttle:20,1')->name('connections.test');
                Route::delete('/connections/{connection}', [PanelLinkController::class, 'destroy'])->name('connections.destroy');
                Route::get('/connections/{connection}/inventory', [PanelLinkController::class, 'inventory'])->middleware('throttle:20,1')->name('connections.inventory');
                Route::post('/connections/{connection}/transfers', [PanelLinkController::class, 'transfer'])->middleware('throttle:20,1')->name('connections.transfers');
                Route::get('/transfers', [PanelLinkController::class, 'transfers'])->name('transfers');
                Route::post('/transfers/{transfer}/cancel', [PanelLinkController::class, 'cancel'])->name('transfers.cancel');
            });
            Route::get('/migrations/cyberpanel-ssh', [MigrationController::class, 'cyberpanelSsh'])->middleware('role:admin|reseller')->name('migrations.cyberpanel-ssh');
            Route::post('/migrations/cyberpanel-ssh/inspect', [MigrationController::class, 'inspectCyberpanelSsh'])->middleware(['role:admin|reseller', 'throttle:10,1'])->name('migrations.cyberpanel-ssh.inspect');
            Route::post('/migrations/cyberpanel-ssh/download', [MigrationController::class, 'downloadCyberpanelSsh'])->middleware(['role:admin|reseller', 'throttle:6,1'])->name('migrations.cyberpanel-ssh.download');
            Route::post('/migrations/cyberpanel-ssh/prepare', [MigrationController::class, 'prepareCyberpanelSsh'])->middleware(['role:admin|reseller', 'throttle:10,1'])->name('migrations.cyberpanel-ssh.prepare');
            Route::post('/migrations/cyberpanel-ssh/{migrationImport}/stage', [MigrationController::class, 'stageCyberpanelSsh'])->middleware(['role:admin|reseller', 'throttle:6,1'])->name('migrations.cyberpanel-ssh.stage');
            Route::post('/migrations/cyberpanel-ssh/{migrationImport}/restore', [MigrationController::class, 'restoreCyberpanelSsh'])->middleware(['role:admin|reseller', 'throttle:6,1'])->name('migrations.cyberpanel-ssh.restore');
            Route::get('/migrations/cyberpanel-ssh/connections/{connection}', [MigrationController::class, 'showCyberpanelSshConnection'])->middleware('role:admin|reseller')->name('migrations.cyberpanel-ssh.connections.show');
            Route::delete('/migrations/cyberpanel-ssh/connections/{connection}', [MigrationController::class, 'destroyCyberpanelSshConnection'])->middleware(['role:admin|reseller', 'throttle:10,1'])->name('migrations.cyberpanel-ssh.connections.destroy');
            Route::post('/migrations', [MigrationController::class, 'store'])->middleware('role:admin|reseller')->name('migrations.store');
            Route::post('/migrations/{migrationImport}/restore', [MigrationController::class, 'restore'])->middleware('role:admin|reseller')->name('migrations.restore');
            Route::delete('/migrations/{migrationImport}', [MigrationController::class, 'destroy'])->middleware('role:admin|reseller')->name('migrations.destroy');
            Route::get('/backups/incremental', [\App\Http\Controllers\ResticBackupController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.incremental');
            Route::post('/backups/incremental/run', [\App\Http\Controllers\ResticBackupController::class, 'runNow'])
                ->middleware(['role_or_permission:admin|reseller|manage_backups', 'throttle:10,1'])
                ->name('backups.incremental.run');
            Route::post('/backups/incremental/repository', [\App\Http\Controllers\ResticBackupController::class, 'connect'])
                ->middleware(['role:admin', 'throttle:10,1'])
                ->name('backups.incremental.connect');
            Route::get('/backups/incremental/key', [\App\Http\Controllers\ResticBackupController::class, 'downloadKey'])
                ->middleware(['role:admin', 'throttle:10,1'])
                ->name('backups.incremental.key');
            Route::post('/backups/incremental/key/confirm', [\App\Http\Controllers\ResticBackupController::class, 'confirmKey'])
                ->middleware('role:admin')
                ->name('backups.incremental.key.confirm');
            Route::patch('/backups/incremental/schedule', [\App\Http\Controllers\ResticBackupController::class, 'updateSchedule'])
                ->middleware('role:admin')
                ->name('backups.incremental.schedule');
            Route::get('/backups/incremental/restores/{restore}', [\App\Http\Controllers\ResticBackupController::class, 'restoreStatus'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->whereUuid('restore')
                ->name('backups.incremental.restore.status');
            Route::get('/backups/incremental/{website}/{snapshot}', [\App\Http\Controllers\ResticBackupController::class, 'showPoint'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('snapshot', '[0-9a-f]{8,64}')
                ->name('backups.incremental.point');
            Route::post('/backups/incremental/{website}/{snapshot}/browse', [\App\Http\Controllers\ResticBackupController::class, 'browse'])
                ->middleware(['role_or_permission:admin|reseller|manage_backups', 'throttle:60,1'])
                ->where('snapshot', '[0-9a-f]{8,64}')
                ->name('backups.incremental.browse');
            Route::post('/backups/incremental/{website}/{snapshot}/restore', [\App\Http\Controllers\ResticBackupController::class, 'restore'])
                ->middleware(['role_or_permission:admin|reseller|manage_backups', 'throttle:10,1'])
                ->where('snapshot', '[0-9a-f]{8,64}')
                ->name('backups.incremental.restore');
            Route::post('/backups/incremental/test', [\App\Http\Controllers\ResticBackupController::class, 'testNow'])
                ->middleware(['role:admin', 'throttle:6,1'])
                ->name('backups.incremental.test');
            Route::patch('/backups/incremental/test', [\App\Http\Controllers\ResticBackupController::class, 'updateRestoreTest'])
                ->middleware('role:admin')
                ->name('backups.incremental.test.settings');
            Route::post('/backups/incremental/sync', [\App\Http\Controllers\ResticBackupController::class, 'sync'])
                ->middleware(['role:admin', 'throttle:10,1'])
                ->name('backups.incremental.sync');
            Route::post('/backups/run', [BackupController::class, 'runNow'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.run');
            Route::get('/backups/data', [BackupController::class, 'data'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.data');
            Route::get('/backups/scp', [BackupController::class, 'scp'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.scp');
            Route::get('/backups/storage', [BackupController::class, 'storageIndex'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.storage.index');
            Route::get('/backups/storage/{driver}', [BackupController::class, 'storageConfigure'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('driver', 'local|google_drive|s3|s3_compatible|sftp|custom')
                ->name('backups.storage.configure');
            Route::patch('/backups/storage/{driver}', [BackupController::class, 'updateStorage'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('driver', 'local|google_drive|s3|s3_compatible|sftp|custom')
                ->name('backups.storage.update');
            Route::patch('/backups/scp/settings', [BackupController::class, 'updateScpSettings'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.scp.settings.update');
            Route::patch('/backups/settings', [BackupController::class, 'updateSettings'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->name('backups.settings.update');
            Route::get('/backups/{run}/fetch/{encoded}', [BackupController::class, 'downloadEncoded'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('run', '[0-9]{8}_[0-9]{6}')
                ->where('encoded', '[A-Za-z0-9_-]+')
                ->name('backups.download');
            Route::get('/backups/{run}/download', [BackupController::class, 'downloadFromQuery'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('run', '[0-9]{8}_[0-9]{6}')
                ->name('backups.download.query');
            Route::get('/backups/{run}/{file}', [BackupController::class, 'download'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('run', '[0-9]{8}_[0-9]{6}')
                ->where('file', '[^/]+')
                ->name('backups.download.legacy');
            Route::delete('/backups/{run}', [BackupController::class, 'destroyRun'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('run', '[0-9]{8}_[0-9]{6}')
                ->name('backups.destroy');
            Route::post('/backups/{run}/restore/{encoded}', [BackupController::class, 'restore'])
                ->middleware('role_or_permission:admin|reseller|manage_backups')
                ->where('run', '[0-9]{8}_[0-9]{6}')
                ->where('encoded', '[A-Za-z0-9_-]+')
                ->name('backups.restore');
            Route::get('/trash-backups', [WebsiteTrashBackupController::class, 'index'])
                ->middleware('role:admin|reseller|general|general_user')
                ->name('trash-backups.index');
            Route::patch('/trash-backups/retention', [WebsiteTrashBackupController::class, 'updateRetention'])
                ->middleware('role:admin')
                ->name('trash-backups.retention.update');
            Route::post('/trash-backups/bulk-delete', [WebsiteTrashBackupController::class, 'bulkDestroy'])
                ->middleware('role:admin|reseller|general|general_user')
                ->name('trash-backups.bulk-destroy');
            Route::get('/trash-backups/{id}/download', [WebsiteTrashBackupController::class, 'download'])
                ->middleware('role:admin|reseller|general|general_user')
                ->whereUuid('id')
                ->name('trash-backups.download');
            Route::post('/trash-backups/{id}/restore', [WebsiteTrashBackupController::class, 'restore'])
                ->middleware('role:admin|reseller|general|general_user')
                ->whereUuid('id')
                ->name('trash-backups.restore');
            Route::get('/web-trash', [WebTrashController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_websites')
                ->name('web-trash.index');
            Route::get('/web-trash/{id}/stats', [WebTrashController::class, 'stats'])
                ->middleware('role_or_permission:admin|reseller|manage_websites')
                ->name('web-trash.stats');
            Route::delete('/web-trash/{id}', [WebTrashController::class, 'clear'])
                ->middleware('role_or_permission:admin|reseller|manage_websites')
                ->name('web-trash.clear');
            Route::get('/monitoring', [MonitoringController::class, 'index'])
                ->middleware('role:admin|reseller')
                ->name('monitoring.index');
            Route::get('/monitoring/snapshot', [MonitoringController::class, 'snapshot'])
                ->middleware('role:admin|reseller')
                ->name('monitoring.snapshot');

            // ------------------------------------------------------------------
            // AI Gateway
            // ------------------------------------------------------------------
            // "Ask AI" search (topbar command palette) is open to any
            // authenticated user; AI Gateway administration below stays
            // restricted to admin|reseller.
            Route::prefix('ai-gateway')
                ->group(function (): void {
                    // Chat playground (provider-agnostic; provider is switched in-page)
                    Route::get('chat', [AiGatewayProviderController::class, 'chat'])->name('ai-gateway.chat');

                    // Auto mode: gateway picks the provider automatically per model,
                    // with rate-limit failover across providers serving the same model.
                    Route::post('chat/send', [AiGatewayProviderController::class, 'chatAutoSend'])->name('ai-gateway.chat.auto.send');
                    // Shared by both the full-page playground (Chat.vue) and the
                    // command-palette "Ask AI" modal — throttled since the palette
                    // can now reach this same endpoint from anywhere in the panel.
                    Route::post('chat/stream', [AiGatewayProviderController::class, 'chatAutoStream'])
                        ->middleware('throttle:20,1')
                        ->name('ai-gateway.chat.auto.stream');
                    Route::get('chat/history', [AiGatewayProviderController::class, 'chatHistoryIndexAuto'])->name('ai-gateway.chat.auto.history.index');
                    Route::post('chat/history', [AiGatewayProviderController::class, 'chatHistorySaveAuto'])->name('ai-gateway.chat.auto.history.save');
                    Route::get('chat/history/{session}', [AiGatewayProviderController::class, 'chatHistoryShowAuto'])->name('ai-gateway.chat.auto.history.show');
                    Route::delete('chat/history/{session}', [AiGatewayProviderController::class, 'chatHistoryDestroyAuto'])->name('ai-gateway.chat.auto.history.destroy');

                    // Long-term chat memory (admins with server tools): view and delete.
                    Route::get('memories', [AiMemoryController::class, 'index'])->name('ai-gateway.memories.index');
                    Route::delete('memories', [AiMemoryController::class, 'clear'])->name('ai-gateway.memories.clear');
                    Route::delete('memories/{memory}', [AiMemoryController::class, 'destroy'])->whereNumber('memory')->name('ai-gateway.memories.destroy');

                    // Images: attach to a chat message, generate, and view.
                    Route::post('media', [AiGatewayMediaController::class, 'upload'])
                        ->middleware('throttle:30,1')
                        ->name('ai-gateway.media.upload');
                    Route::get('media/{media}', [AiGatewayMediaController::class, 'show'])->name('ai-gateway.media.show');
                    Route::post('images/generate', [AiGatewayMediaController::class, 'generate'])
                        ->middleware('throttle:10,1')
                        ->name('ai-gateway.images.generate');
                });

            Route::prefix('ai-gateway')
                ->middleware('role:admin|reseller')
                ->group(function (): void {
                    Route::get('/', [AiGatewayController::class, 'index'])->name('ai-gateway.dashboard');

                    // Providers
                    Route::get('providers', [AiGatewayProviderController::class, 'index'])->name('ai-gateway.providers.index');
                    Route::get('providers/create', [AiGatewayProviderController::class, 'create'])->name('ai-gateway.providers.create');
                    Route::post('providers', [AiGatewayProviderController::class, 'store'])->name('ai-gateway.providers.store');
                    Route::get('providers/{provider}/edit', [AiGatewayProviderController::class, 'edit'])->name('ai-gateway.providers.edit');
                    Route::patch('providers/{provider}', [AiGatewayProviderController::class, 'update'])->name('ai-gateway.providers.update');
                    Route::delete('providers/{provider}', [AiGatewayProviderController::class, 'destroy'])->name('ai-gateway.providers.destroy');
                    Route::post('providers/reorder', [AiGatewayProviderController::class, 'reorder'])->name('ai-gateway.providers.reorder');
                    Route::post('providers/{provider}/models/reorder', [AiGatewayProviderController::class, 'reorderModels'])->name('ai-gateway.providers.models.reorder');
                    Route::patch('providers/{provider}/toggle', [AiGatewayProviderController::class, 'toggle'])->name('ai-gateway.providers.toggle');
                    Route::post('providers/{provider}/test', [AiGatewayProviderController::class, 'test'])->name('ai-gateway.providers.test');
                    Route::post('providers/{provider}/chat/send', [AiGatewayProviderController::class, 'chatSend'])->name('ai-gateway.providers.chat.send');
                    Route::post('providers/{provider}/chat/stream', [AiGatewayProviderController::class, 'chatStream'])->name('ai-gateway.providers.chat.stream');
                    Route::get('providers/{provider}/chat/history', [AiGatewayProviderController::class, 'chatHistoryIndex'])->name('ai-gateway.providers.chat.history.index');
                    Route::post('providers/{provider}/chat/history', [AiGatewayProviderController::class, 'chatHistorySave'])->name('ai-gateway.providers.chat.history.save');
                    Route::get('providers/{provider}/chat/history/{session}', [AiGatewayProviderController::class, 'chatHistoryShow'])->name('ai-gateway.providers.chat.history.show');
                    Route::delete('providers/{provider}/chat/history/{session}', [AiGatewayProviderController::class, 'chatHistoryDestroy'])->name('ai-gateway.providers.chat.history.destroy');

                    // Models
                    Route::get('models', [AiGatewayModelController::class, 'index'])->name('ai-gateway.models.index');
                    Route::get('providers/{provider}/models/remote', [AiGatewayModelController::class, 'remoteModels'])->name('ai-gateway.models.remote');
                    Route::post('models', [AiGatewayModelController::class, 'store'])->name('ai-gateway.models.store');
                    Route::patch('models/{model}', [AiGatewayModelController::class, 'update'])->name('ai-gateway.models.update');
                    Route::post('models/{model}/test', [AiGatewayModelController::class, 'test'])->name('ai-gateway.models.test');
                    Route::delete('models/{model}', [AiGatewayModelController::class, 'destroy'])->name('ai-gateway.models.destroy');

                    // Logs (usage stats are on the merged Dashboard page)
                    Route::get('logs', [AiGatewayLogController::class, 'index'])->name('ai-gateway.logs.index');
                    Route::get('logs/{log}', [AiGatewayLogController::class, 'show'])->name('ai-gateway.logs.show');
                    Route::delete('logs', [AiGatewayLogController::class, 'clear'])->name('ai-gateway.logs.clear');

                    // API keys for the external, OpenAI/OpenRouter-compatible
                    // /api/v1 endpoints (see below, outside the panel session).
                    Route::get('api-keys', [AiGatewayApiKeyController::class, 'index'])->name('ai-gateway.api-keys.index');
                    Route::post('api-keys', [AiGatewayApiKeyController::class, 'store'])->name('ai-gateway.api-keys.store');
                    Route::patch('api-keys/{apiKey}/toggle', [AiGatewayApiKeyController::class, 'toggle'])->name('ai-gateway.api-keys.toggle');
                    Route::patch('api-keys/{apiKey}/limits', [AiGatewayApiKeyController::class, 'updateLimits'])->name('ai-gateway.api-keys.limits');
                    Route::post('api-keys/{apiKey}/regenerate', [AiGatewayApiKeyController::class, 'regenerate'])->name('ai-gateway.api-keys.regenerate');
                    Route::delete('api-keys/{apiKey}', [AiGatewayApiKeyController::class, 'destroy'])->name('ai-gateway.api-keys.destroy');

                    // API docs (how to call the external endpoints below)
                    Route::get('docs', [AiGatewayController::class, 'docs'])->name('ai-gateway.docs');
                });

            // Voice to text (drust's whisper.cpp): model file, CPU threads, restart and a test form.
            // It runs on this server's CPUs, so only admins manage it.
            Route::prefix('ai-gateway/voice')
                ->middleware('role:admin')
                ->group(function (): void {
                    Route::get('/', [AiGatewayVoiceController::class, 'index'])->name('ai-gateway.voice.index');
                    Route::post('settings', [AiGatewayVoiceController::class, 'save'])->name('ai-gateway.voice.save');
                    Route::post('restart', [AiGatewayVoiceController::class, 'restart'])->name('ai-gateway.voice.restart');
                    Route::get('state', [AiGatewayVoiceController::class, 'state'])->name('ai-gateway.voice.state');
                    Route::post('mode', [AiGatewayVoiceController::class, 'mode'])->name('ai-gateway.voice.mode');
                    Route::post('models/pull', [AiGatewayVoiceController::class, 'pull'])->name('ai-gateway.voice.pull');
                    Route::post('models/remove', [AiGatewayVoiceController::class, 'remove'])->name('ai-gateway.voice.remove');
                    Route::post('test', [AiGatewayVoiceController::class, 'test'])
                        ->middleware('throttle:20,1')
                        ->name('ai-gateway.voice.test');
                });

            // Local models (drust-llm): downloads use this server's disk and
            // loaded models its RAM, so only admins manage them.
            Route::prefix('ai-gateway/local')
                ->middleware('role:admin')
                ->where(['model' => '[A-Za-z0-9_-][A-Za-z0-9._-]{0,127}'])
                ->group(function (): void {
                    Route::get('/', [AiGatewayLocalLlmController::class, 'index'])->name('ai-gateway.local.index');
                    Route::get('state', [AiGatewayLocalLlmController::class, 'state'])->name('ai-gateway.local.state');
                    Route::post('service', [AiGatewayLocalLlmController::class, 'toggle'])->name('ai-gateway.local.service');
                    Route::post('pull', [AiGatewayLocalLlmController::class, 'pull'])->name('ai-gateway.local.pull');
                    Route::delete('pulls/{model}', [AiGatewayLocalLlmController::class, 'cancel'])->name('ai-gateway.local.cancel');
                    Route::post('connect', [AiGatewayLocalLlmController::class, 'connect'])->name('ai-gateway.local.connect');
                    Route::post('models/{model}/load', [AiGatewayLocalLlmController::class, 'load'])->name('ai-gateway.local.load');
                    Route::post('models/{model}/unload', [AiGatewayLocalLlmController::class, 'unload'])->name('ai-gateway.local.unload');
                    Route::post('models/{model}/tune', [AiGatewayLocalLlmController::class, 'tune'])->name('ai-gateway.local.tune');
                    Route::delete('models/{model}', [AiGatewayLocalLlmController::class, 'destroy'])->name('ai-gateway.local.destroy');
                });

            Route::get('/databases/create', [DatabaseController::class, 'create'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.create');
            Route::post('/databases', [DatabaseController::class, 'store'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.store');
            Route::get('/databases/{id}/edit', [DatabaseController::class, 'edit'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.edit');

            Route::get('/phpmyadmin/root-autologin', [DatabaseController::class, 'openPhpMyAdminRootGlobal'])
                ->middleware('role:admin')
                ->name('phpmyadmin.root-autologin');

            Route::get('/databases/{id}/phpmyadmin/autologin', [DatabaseController::class, 'openPhpMyAdmin'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->where('id', '[^/]+')
                ->name('databases.phpmyadmin.autologin');

            Route::get('/databases/{id}/phpmyadmin/root-autologin', [DatabaseController::class, 'openPhpMyAdminRoot'])
                ->middleware('role:admin')
                ->where('id', '[^/]+')
                ->name('databases.phpmyadmin.root-autologin');

            Route::get('/databases/{id}/pgadmin/autologin', [DatabaseController::class, 'openPgAdmin'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->where('id', '[^/]+')
                ->name('databases.pgadmin.autologin');

            Route::redirect('/databases/{id}/phpmyadmin/{path?}', '/phpmyadmin')
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->where('path', '.*')
                ->where('id', '[^/]+')
                ->name('databases.phpmyadmin');

            // Tools → Hash Forge (any signed-in user; nothing is stored).
            Route::get('/tools/hash-forge', [\App\Http\Controllers\Tools\HashForgeController::class, 'index'])
                ->name('tools.hash-forge.index');
            Route::post('/tools/hash-forge/generate', [\App\Http\Controllers\Tools\HashForgeController::class, 'generate'])
                ->middleware('throttle:60,1')
                ->name('tools.hash-forge.generate');
            Route::post('/tools/hash-forge/verify', [\App\Http\Controllers\Tools\HashForgeController::class, 'verify'])
                ->middleware('throttle:60,1')
                ->name('tools.hash-forge.verify');
            Route::post('/tools/hash-forge/identify', [\App\Http\Controllers\Tools\HashForgeController::class, 'identify'])
                ->middleware('throttle:60,1')
                ->name('tools.hash-forge.identify');
            Route::post('/tools/hash-forge/crack', [\App\Http\Controllers\Tools\HashForgeController::class, 'crack'])
                ->middleware('throttle:30,1')
                ->name('tools.hash-forge.crack');
            Route::post('/tools/hash-forge/audit', [\App\Http\Controllers\Tools\HashForgeController::class, 'audit'])
                ->middleware('throttle:60,1')
                ->name('tools.hash-forge.audit');

            // Tools → Load Test (capped; only against the account's own domains).
            Route::get('/tools/load-test', [\App\Http\Controllers\Tools\LoadTestController::class, 'index'])
                ->name('tools.load-test.index');
            Route::post('/tools/load-test/run', [\App\Http\Controllers\Tools\LoadTestController::class, 'run'])
                ->middleware('throttle:6,1')
                ->name('tools.load-test.run');

            include __DIR__.'/website.php';

            Route::patch('/databases/{id}', [DatabaseController::class, 'update'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.update');
            Route::delete('/databases/{id}', [DatabaseController::class, 'destroy'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.destroy');
            Route::post('/databases/{id}/export', [DatabaseController::class, 'export'])
                ->middleware(['role_or_permission:admin|reseller|manage_databases', 'throttle:60,1'])
                ->name('databases.export');
            Route::get('/databases/exports/{exportId}', [DatabaseController::class, 'exportStatus'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.export.status');
            Route::get('/databases/list', [DatabaseController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.list');

            Route::get('/dns/nameservers', [DnsController::class, 'nameservers'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.nameservers');
            Route::post('/dns/nameservers', [DnsController::class, 'storeNameserver'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.nameservers.store');
            Route::patch('/dns/nameservers/{id}', [DnsController::class, 'updateNameserver'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.nameservers.update');
            Route::delete('/dns/nameservers/{id}', [DnsController::class, 'destroyNameserver'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.nameservers.destroy');

            Route::get('/dns/transfers', [\App\Http\Controllers\DnsTransfersController::class, 'index'])
                ->middleware('role:admin')
                ->name('dns.transfers');
            Route::post('/dns/transfers', [\App\Http\Controllers\DnsTransfersController::class, 'store'])
                ->middleware(['role:admin', 'throttle:20,1'])
                ->name('dns.transfers.store');
            Route::delete('/dns/transfers/{id}', [\App\Http\Controllers\DnsTransfersController::class, 'destroy'])
                ->middleware('role:admin')
                ->whereNumber('id')
                ->name('dns.transfers.destroy');

            Route::get('/dns/zones', [DnsController::class, 'zones'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones');
            Route::post('/dns/zones', [DnsController::class, 'storeZone'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.store');
            Route::patch('/dns/zones/{id}', [DnsController::class, 'updateZone'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.update');
            Route::delete('/dns/zones/{id}', [DnsController::class, 'destroyZone'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.destroy');
            Route::patch('/dns/zones/{id}/transfer', [DnsController::class, 'transferZone'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.zones.transfer');
            Route::get('/dns/zones/{id}/export', [DnsZoneFileController::class, 'export'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.export');
            Route::post('/dns/zones/{id}/import', [DnsZoneFileController::class, 'import'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.import');
            Route::get('/dns/zones/{id}/dnssec', [DnsZoneDnssecController::class, 'show'])
                ->middleware(['role_or_permission:admin|reseller|general|general_user|manage_dns', 'throttle:30,1'])
                ->name('dns.zones.dnssec');
            Route::put('/dns/zones/{id}/dnssec', [DnsZoneDnssecController::class, 'update'])
                ->middleware(['role_or_permission:admin|reseller|general|general_user|manage_dns', 'throttle:10,1'])
                ->name('dns.zones.dnssec.update');
            Route::get('/dns/zones/connection', [DnsZoneConnectionController::class, 'index'])
                ->middleware(['role_or_permission:admin|reseller|general|general_user|manage_dns', 'throttle:20,1'])
                ->name('dns.zones.connection');
            Route::post('/dns/zones/find-replace/preview', [DnsFindReplaceController::class, 'preview'])
                ->middleware(['role_or_permission:admin|reseller|general|general_user|manage_dns', 'throttle:30,1'])
                ->name('dns.zones.find-replace.preview');
            Route::post('/dns/zones/find-replace', [DnsFindReplaceController::class, 'apply'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.find-replace');
            Route::get('/dns/zones/{id}/scan', [DnsZoneFileController::class, 'scan'])
                ->middleware(['role_or_permission:admin|reseller|general|general_user|manage_dns', 'throttle:10,1'])
                ->name('dns.zones.scan');
            Route::post('/dns/zones/{id}/import-records', [DnsZoneFileController::class, 'importRecords'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.zones.import-records');
            Route::get('/dns/cloudflare/review', [DnsController::class, 'reviewCloudflare'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.cloudflare.review');
            Route::post('/dns/cloudflare/sync', [DnsController::class, 'syncCloudflare'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.cloudflare.sync');
            Route::post('/dns/cloudflare/import', [DnsController::class, 'importCloudflareZone'])
                ->middleware('role_or_permission:admin|reseller|manage_dns')
                ->name('dns.cloudflare.import');

            Route::post('/dns/records', [DnsController::class, 'storeRecord'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.records.store');
            Route::patch('/dns/records/{id}', [DnsController::class, 'updateRecord'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.records.update');
            Route::delete('/dns/records/{id}', [DnsController::class, 'destroyRecord'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_dns')
                ->name('dns.records.destroy');

            Route::get('/php/versions', [PhpManagementController::class, 'versions'])
                ->middleware('role:admin|reseller')
                ->name('php.versions');
            Route::get('/php/manager', [PhpManagementController::class, 'manager'])
                ->middleware('role:admin|reseller')
                ->name('php.manager');
            Route::get('/php/extensions', [PhpManagementController::class, 'extensions'])
                ->middleware('role:admin|reseller')
                ->name('php.extensions');
            Route::get('/php/extensions/details', [PhpManagementController::class, 'extensionDetails'])
                ->middleware('role:admin|reseller')
                ->name('php.extensions.details');
            Route::patch('/php/extensions', [PhpManagementController::class, 'updateExtensions'])
                ->middleware('role:admin|reseller')
                ->name('php.extensions.update');
            Route::post('/php/extensions/sync', [PhpManagementController::class, 'syncExtensionsFromServer'])
                ->middleware('role:admin|reseller')
                ->name('php.extensions.sync');

            Route::get('/php/config', [PhpManagementController::class, 'config'])
                ->middleware('role:admin|reseller')
                ->name('php.config');
            Route::get('/php/config/details', [PhpManagementController::class, 'configDetails'])
                ->middleware('role:admin|reseller')
                ->name('php.config.details');
            Route::patch('/php/config', [PhpManagementController::class, 'updateConfig'])
                ->middleware('role:admin|reseller')
                ->name('php.config.update');

            Route::get('/php/workers', [PhpWorkersController::class, 'index'])
                ->middleware('role:admin')
                ->name('php.workers');
            Route::get('/php/workers/data', [PhpWorkersController::class, 'data'])
                ->middleware('role:admin')
                ->name('php.workers.data');
            Route::post('/php/workers', [PhpWorkersController::class, 'update'])
                ->middleware('role:admin')
                ->name('php.workers.update');

            Route::get('/php/xsendfile', [XSendfileController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|general|general_user|manage_websites')
                ->name('php.xsendfile');

            Route::get('/php/settings', [PhpManagementController::class, 'config'])
                ->middleware('role:admin|reseller')
                ->name('php.settings');

            Route::get('/security/center', [SecurityCenterController::class, 'dashboard'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center');
            Route::get('/security/center/findings', [SecurityCenterController::class, 'findings'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center.findings');
            Route::get('/security/center/scans', [SecurityCenterController::class, 'scans'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center.scans');
            Route::post('/security/center/scans', [SecurityCenterController::class, 'startScan'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center.scans.start');
            Route::post('/security/center/scans/category', [SecurityCenterController::class, 'scanCategory'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center.scans.category');
            Route::get('/security/center/scans/{scan}', [SecurityCenterController::class, 'scanStatus'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->whereNumber('scan')
                ->name('security.center.scans.show');
            Route::get('/security/center/scans/{scan}/findings', [SecurityCenterController::class, 'scanFindings'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->whereNumber('scan')
                ->name('security.center.scans.findings');
            Route::get('/security/center/scans/{scan}/findings/{finding}/file', [SecurityCenterController::class, 'scanFindingFile'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->whereNumber('scan')
                ->whereNumber('finding')
                ->name('security.center.scans.findings.file');
            Route::post('/security/center/findings/{finding}/status', [SecurityCenterController::class, 'updateFinding'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->whereNumber('finding')
                ->name('security.center.findings.status');
            Route::delete('/security/center/findings', [SecurityCenterController::class, 'destroyFindings'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center.findings.destroy');
            Route::delete('/security/center/scans', [SecurityCenterController::class, 'destroyScans'])
                ->middleware('role_or_permission:admin|view_security_center')
                ->name('security.center.scans.destroy');
            Route::get('/security/center/rules', [SecurityCenterController::class, 'rules'])
                ->middleware('role:admin')
                ->name('security.center.rules');
            Route::post('/security/center/rules/{rule}/toggle', [SecurityCenterController::class, 'toggleRule'])
                ->middleware('role:admin')
                ->where('rule', 'DP-[A-Z]+-[0-9]+')
                ->name('security.center.rules.toggle');
            Route::post('/security/center/upload-scan', [SecurityCenterController::class, 'updateUploadScan'])
                ->middleware('role:admin')
                ->name('security.center.upload-scan');

            Route::get('/security', [SecurityController::class, 'manager'])
                ->middleware('role:admin|reseller')
                ->name('security.manager');
            Route::get('/security/ports', [SecurityController::class, 'ports'])
                ->middleware('role:admin|reseller')
                ->name('security.ports');
            Route::get('/security/firewall-settings', [SecurityController::class, 'firewall'])
                ->middleware('role:admin|reseller')
                ->name('security.firewall');
            Route::get('/security/ssh-settings', [SecurityController::class, 'ssh'])
                ->middleware('role:admin|reseller')
                ->name('security.ssh');
            Route::get('/security/live', [SecurityController::class, 'live'])
                ->middleware('role:admin|reseller')
                ->name('security.live');
            Route::get('/security/ssh-guide', [SecurityController::class, 'sshGuide'])
                ->middleware('role:admin|reseller')
                ->name('security.ssh.guide');
            Route::get('/security/firewall-guide', [SecurityController::class, 'firewallGuide'])
                ->middleware('role:admin|reseller')
                ->name('security.firewall.guide');

            // Firewall rules (S3): drust undoes a change that is not confirmed in time.
            Route::get('/security/firewall/rules', [FirewallRuleController::class, 'index'])
                ->middleware('role:admin')
                ->name('security.firewall.rules');
            Route::get('/security/firewall/rules/list', [FirewallRuleController::class, 'list'])
                ->middleware('role:admin')
                ->name('security.firewall.rules.list');
            Route::post('/security/firewall/rules', [FirewallRuleController::class, 'store'])
                ->middleware('role:admin')
                ->name('security.firewall.rules.store');
            Route::delete('/security/firewall/rules/{rule}', [FirewallRuleController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('security.firewall.rules.destroy');
            Route::post('/security/firewall/confirm', [FirewallRuleController::class, 'confirm'])
                ->middleware('role:admin')
                ->name('security.firewall.confirm');
            // Automatic WAF bans: listed, and lifted early by an admin.
            Route::get('/security/firewall/waf-bans', [WafBanController::class, 'index'])
                ->middleware('role:admin')
                ->name('security.firewall.waf-bans');
            Route::delete('/security/firewall/waf-bans/{ip}', [WafBanController::class, 'destroy'])
                ->middleware('role:admin')
                ->where('ip', '[0-9a-fA-F:.]+')
                ->name('security.firewall.waf-bans.destroy');

            // Linux accounts that can log in to the server — root-level changes, admins only.
            Route::get('/security/login-users', [LoginUserController::class, 'index'])
                ->middleware('role:admin')
                ->name('security.login-users');
            Route::get('/security/login-users/list', [LoginUserController::class, 'list'])
                ->middleware('role:admin')
                ->name('security.login-users.list');
            Route::post('/security/login-users', [LoginUserController::class, 'control'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.login-users.control');

            // Panel and SSH login audit with IP location, admins only.
            Route::get('/security/login-audit', [LoginAuditController::class, 'index'])
                ->middleware('role:admin')
                ->name('security.login-audit');
            Route::get('/security/login-audit/events', [LoginAuditController::class, 'events'])
                ->middleware('role:admin')
                ->name('security.login-audit.events');
            Route::get('/security/login-audit/map', [LoginAuditController::class, 'map'])
                ->middleware('role:admin')
                ->name('security.login-audit.map');
            Route::post('/security/login-audit/sync', [LoginAuditController::class, 'sync'])
                ->middleware(['role:admin', 'throttle:10,1'])
                ->name('security.login-audit.sync');
            Route::post('/security/login-audit/location', [LoginAuditController::class, 'location'])
                ->middleware(['role:admin', 'throttle:20,1'])
                ->name('security.login-audit.location');
            Route::post('/security/login-audit/geoip', [LoginAuditController::class, 'geoip'])
                ->middleware(['role:admin', 'throttle:3,10'])
                ->name('security.login-audit.geoip');
            Route::get('/security/login-audit/geoip/status', [LoginAuditController::class, 'geoipStatus'])
                ->middleware(['role:admin', 'throttle:240,1'])
                ->name('security.login-audit.geoip.status');

            // Server-wide bans, so admins only.
            Route::get('/security/fail2ban', [Fail2banController::class, 'index'])
                ->middleware('role:admin')
                ->name('security.fail2ban');
            Route::get('/security/fail2ban/blocklist', [Fail2banController::class, 'blocklist'])
                ->middleware('role:admin')
                ->name('security.fail2ban.blocklist');
            Route::get('/security/fail2ban/whitelist', [Fail2banController::class, 'whitelist'])
                ->middleware('role:admin')
                ->name('security.fail2ban.whitelist');
            Route::get('/security/fail2ban/status', [Fail2banController::class, 'status'])
                ->middleware('role:admin')
                ->name('security.fail2ban.status');
            Route::post('/security/fail2ban/unban', [Fail2banController::class, 'unban'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.unban');
            Route::post('/security/fail2ban/ban', [Fail2banController::class, 'ban'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.ban');
            Route::post('/security/fail2ban/bulk', [Fail2banController::class, 'bulk'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.bulk');
            Route::get('/security/fail2ban/ssh-history', [Fail2banController::class, 'history'])
                ->middleware('role:admin')
                ->name('security.fail2ban.history');
            Route::post('/security/fail2ban/ssh-history/delete', [Fail2banController::class, 'historyDelete'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.history.delete');
            Route::post('/security/fail2ban/ssh-history/clear', [Fail2banController::class, 'historyClear'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.history.clear');
            Route::post('/security/fail2ban/ssh-history/restore', [Fail2banController::class, 'historyRestore'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.history.restore');
            Route::post('/security/fail2ban/policy', [Fail2banController::class, 'policy'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.policy');
            Route::post('/security/fail2ban/whitelist', [Fail2banController::class, 'whitelistAdd'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.whitelist.store');
            Route::delete('/security/fail2ban/whitelist', [Fail2banController::class, 'whitelistRemove'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('security.fail2ban.whitelist.destroy');

            // Docker access is root access, so admins only.
            Route::middleware('role:admin')->prefix('docker')->name('docker.')->group(function () {
                Route::get('/', [DockerController::class, 'containers'])->name('containers');
                Route::get('/overview', [DockerSystemController::class, 'index'])->name('overview');
                Route::get('/images', [DockerController::class, 'images'])->name('images');
                Route::get('/stacks', [DockerStackController::class, 'index'])->name('stacks');
                Route::get('/networks', [DockerNetworkController::class, 'index'])->name('networks');
                Route::get('/volumes', [DockerVolumeController::class, 'index'])->name('volumes');
                Route::get('/templates', [DockerSystemController::class, 'templates'])->name('templates');

                Route::get('/status', [DockerController::class, 'status'])->name('status');
                Route::get('/system/overview', [DockerSystemController::class, 'overview'])->name('system.overview');
                Route::post('/system/action', [DockerSystemController::class, 'action'])->middleware('throttle:10,1')->name('system.action');

                Route::post('/containers/action', [DockerController::class, 'containerAction'])->middleware('throttle:30,1')->name('containers.action');
                Route::post('/containers/bulk', [DockerController::class, 'bulk'])->middleware('throttle:10,1')->name('containers.bulk');
                Route::post('/containers/rename', [DockerController::class, 'rename'])->middleware('throttle:30,1')->name('containers.rename');
                Route::post('/containers/run', [DockerController::class, 'run'])->middleware('throttle:10,1')->name('containers.run');
                Route::post('/containers/recreate', [DockerController::class, 'recreate'])->middleware('throttle:10,1')->name('containers.recreate');
                Route::post('/containers/prune', [DockerController::class, 'pruneContainers'])->middleware('throttle:10,1')->name('containers.prune');
                Route::post('/containers/logs', [DockerController::class, 'logs'])->middleware('throttle:60,1')->name('containers.logs');
                Route::post('/containers/inspect', [DockerController::class, 'inspect'])->middleware('throttle:60,1')->name('containers.inspect');
                Route::get('/containers/stats', [DockerController::class, 'stats'])->middleware('throttle:60,1')->name('containers.stats');
                Route::post('/containers/exec', [DockerController::class, 'exec'])->middleware('throttle:30,1')->name('containers.exec');

                Route::post('/images/pull', [DockerController::class, 'pull'])->middleware('throttle:10,1')->name('images.pull');
                Route::delete('/images', [DockerController::class, 'removeImage'])->middleware('throttle:30,1')->name('images.destroy');
                Route::post('/images/prune', [DockerController::class, 'pruneImages'])->middleware('throttle:10,1')->name('images.prune');

                Route::get('/networks/list', [DockerNetworkController::class, 'list'])->name('networks.list');
                Route::post('/networks/action', [DockerNetworkController::class, 'action'])->middleware('throttle:30,1')->name('networks.action');

                Route::get('/volumes/list', [DockerVolumeController::class, 'list'])->name('volumes.list');
                Route::post('/volumes/action', [DockerVolumeController::class, 'action'])->middleware('throttle:30,1')->name('volumes.action');

                Route::get('/stacks/list', [DockerStackController::class, 'list'])->name('stacks.list');
                Route::post('/stacks/show', [DockerStackController::class, 'show'])->middleware('throttle:60,1')->name('stacks.show');
                Route::post('/stacks/action', [DockerStackController::class, 'action'])->middleware('throttle:20,1')->name('stacks.action');
                Route::post('/stacks/logs', [DockerStackController::class, 'logs'])->middleware('throttle:60,1')->name('stacks.logs');
            });

            Route::get('/integrations/github', [GithubIntegrationController::class, 'index'])
                ->middleware('role_or_permission:admin|reseller|manage_websites')
                ->name('github.index');
            Route::put('/integrations/github/app', [GithubIntegrationController::class, 'saveApp'])
                ->middleware('role:admin|superadmin')
                ->name('github.app.save');
            Route::delete('/integrations/github/app', [GithubIntegrationController::class, 'destroyApp'])
                ->middleware('role:admin|superadmin')
                ->name('github.app.destroy');
            Route::get('/integrations/github/connect', [GithubIntegrationController::class, 'connect'])
                ->middleware('role_or_permission:admin|reseller|manage_websites')
                ->name('github.connect');
            Route::delete('/integrations/github/accounts/{account}', [GithubIntegrationController::class, 'destroyAccount'])
                ->middleware('role_or_permission:admin|reseller|manage_websites')
                ->name('github.accounts.destroy');
            Route::put('/integrations/github/accounts/{account}/global', [GithubIntegrationController::class, 'setGlobal'])
                ->middleware('role:admin|superadmin')
                ->name('github.accounts.global');
            Route::get('/integrations/github/accounts/{account}/repositories', [GithubIntegrationController::class, 'repositories'])
                ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:60,1'])
                ->name('github.accounts.repositories');
            Route::get('/integrations/github/accounts/{account}/branches', [GithubIntegrationController::class, 'branches'])
                ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:60,1'])
                ->name('github.accounts.branches');

            Route::get('/settings/self-connection', [SelfConnectionController::class, 'manager'])
                ->middleware('role:admin')
                ->name('self-connection.manager');
            Route::post('/settings/self-connection/database/test', [SelfConnectionController::class, 'testDatabase'])
                ->middleware('role:admin')
                ->name('self-connection.database.test');
            Route::post('/settings/self-connection/database/apply', [SelfConnectionController::class, 'applyDatabase'])
                ->middleware('role:admin')
                ->name('self-connection.database.apply');
            Route::post('/settings/self-connection/redis/test', [SelfConnectionController::class, 'testRedis'])
                ->middleware('role:admin')
                ->name('self-connection.redis.test');
            Route::post('/settings/self-connection/redis/apply', [SelfConnectionController::class, 'applyRedis'])
                ->middleware('role:admin')
                ->name('self-connection.redis.apply');

            Route::get('/settings/mcp', [McpTokenController::class, 'index'])
                ->middleware('role:admin')
                ->name('mcp.tokens.index');
            Route::post('/settings/mcp/tokens', [McpTokenController::class, 'store'])
                ->middleware(['role:admin', 'throttle:20,1'])
                ->name('mcp.tokens.store');
            Route::patch('/settings/mcp/tokens/{mcpToken}/toggle', [McpTokenController::class, 'toggle'])
                ->middleware('role:admin')
                ->name('mcp.tokens.toggle');
            Route::delete('/settings/mcp/tokens/{mcpToken}', [McpTokenController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('mcp.tokens.destroy');
            Route::post('/settings/mcp/groups', [McpAccessGroupController::class, 'store'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('mcp.groups.store');
            Route::put('/settings/mcp/groups/{mcpGroup}', [McpAccessGroupController::class, 'update'])
                ->middleware(['role:admin', 'throttle:30,1'])
                ->name('mcp.groups.update');
            Route::delete('/settings/mcp/groups/{mcpGroup}', [McpAccessGroupController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('mcp.groups.destroy');
            Route::get('/settings/mcp/authorize/{requestId}', [McpOAuthConsentController::class, 'show'])
                ->middleware('role:admin')
                ->where('requestId', '[A-Za-z0-9]{40}')
                ->name('mcp.oauth.consent');
            Route::post('/settings/mcp/authorize/{requestId}', [McpOAuthConsentController::class, 'decide'])
                ->middleware(['role:admin', 'throttle:20,1'])
                ->where('requestId', '[A-Za-z0-9]{40}')
                ->name('mcp.oauth.decide');

            Route::get('/databases/remote-access', [RemoteMysqlAccessController::class, 'index'])
                ->middleware('role:admin')
                ->name('databases.remote-access');
            Route::post('/databases/remote-access', [RemoteMysqlAccessController::class, 'store'])
                ->middleware('role:admin')
                ->name('databases.remote-access.store');
            Route::delete('/databases/remote-access/{id}', [RemoteMysqlAccessController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('databases.remote-access.destroy');
            Route::post('/databases/remote-access/restrict-wildcard', [RemoteMysqlAccessController::class, 'restrictWildcard'])
                ->middleware('role:admin')
                ->name('databases.remote-access.restrict-wildcard');
            Route::post('/databases/remote-access/refresh', [RemoteMysqlAccessController::class, 'refresh'])
                ->middleware('role:admin')
                ->name('databases.remote-access.refresh');

            Route::get('/databases/postgresql', [PostgresqlController::class, 'index'])
                ->middleware('role:admin')
                ->name('databases.postgresql');
            Route::post('/databases/postgresql/refresh', [PostgresqlController::class, 'refresh'])
                ->middleware('role:admin')
                ->name('databases.postgresql.refresh');
            Route::get('/databases/postgresql/pgadmin', [PostgresqlController::class, 'openPgAdmin'])
                ->middleware('role:admin')
                ->name('databases.postgresql.pgadmin');
            Route::post('/databases/postgresql/{service}/toggle', [PostgresqlController::class, 'toggle'])
                ->middleware('role:admin')
                ->where('service', 'postgresql|pgadmin')
                ->name('databases.postgresql.toggle');

            Route::get('/databases/mongodb', [MongodbController::class, 'index'])
                ->middleware('role:admin')
                ->name('databases.mongodb');
            Route::post('/databases/mongodb/refresh', [MongodbController::class, 'refresh'])
                ->middleware('role:admin')
                ->name('databases.mongodb.refresh');
            Route::post('/databases/mongodb/{service}/toggle', [MongodbController::class, 'toggle'])
                ->middleware('role:admin')
                ->where('service', 'mongodb')
                ->name('databases.mongodb.toggle');
            Route::get('/databases/mongodb/admin', [MongoAdminController::class, 'index'])
                // Admins open every database; others only their own (checked in the controller).
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.mongodb.admin');
            Route::post('/databases/mongodb/admin/run', [MongoAdminController::class, 'run'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.mongodb.admin.run');
            Route::get('/databases/mongodb/admin/export', [MongoAdminController::class, 'export'])
                ->middleware('role_or_permission:admin|reseller|manage_databases')
                ->name('databases.mongodb.admin.export');

            Route::get('/admin', [UserManagementController::class, 'index'])
                ->middleware('role:admin')
                ->name('admin.panel');

            Route::get('/reseller', [UserManagementController::class, 'index'])
                ->middleware('role:admin|reseller')
                ->name('reseller.panel');

            Route::get('/user-panel', [UserManagementController::class, 'index'])
                ->middleware('role:admin|reseller')
                ->name('user.panel');
            Route::get('/users/manage', [UserManagementController::class, 'index'])
                ->middleware('role:admin|reseller')
                ->name('users.manage');
            Route::post('/users/manage', [UserManagementController::class, 'store'])
                ->middleware('role:admin|reseller')
                ->name('users.manage.store');
            Route::patch('/users/manage/{user}', [UserManagementController::class, 'update'])
                ->middleware('role:admin|reseller')
                ->name('users.manage.update');
            Route::patch('/users/manage/{user}/suspension', [UserManagementController::class, 'updateSuspension'])
                ->middleware('role:admin|reseller')
                ->name('users.manage.suspension');
            Route::delete('/users/manage/{user}', [UserManagementController::class, 'destroy'])
                ->middleware('role:admin|reseller')
                ->name('users.manage.destroy');
            Route::post('/users/manage/{user}/impersonate', [UserManagementController::class, 'impersonate'])
                ->middleware(['role:admin', 'throttle:10,1'])
                ->name('users.manage.impersonate');
            Route::post('/impersonation/stop', [UserManagementController::class, 'stopImpersonating'])
                ->middleware('throttle:10,1')
                ->name('impersonation.stop');
            Route::get('/roles/manage', [RoleManagementController::class, 'index'])
                ->middleware('role:admin')
                ->name('roles.manage');
            Route::post('/roles/manage', [RoleManagementController::class, 'store'])
                ->middleware('role:admin')
                ->name('roles.manage.store');
            Route::patch('/roles/manage/{role}', [RoleManagementController::class, 'update'])
                ->middleware('role:admin')
                ->name('roles.manage.update');
            Route::delete('/roles/manage/{role}', [RoleManagementController::class, 'destroy'])
                ->middleware('role:admin')
                ->name('roles.manage.destroy');

            Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
            Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
            Route::patch('/profile/two-factor', [ProfileController::class, 'updateTwoFactor'])->name('profile.two-factor.update');
            Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
        });
    });

// The strict dpt route group above only accepts a 64-character hex token.
// Catch malformed or mismatched tokenized URLs so they return to login instead
// of exposing a generic 404. A valid current token with an unknown inner path
// remains a genuine 404.
Route::any('/dpt{token}/{path?}', function (string $token, ?string $path = null) {
    $sessionToken = (string) session('panel_session_token', '');
    $isValidCurrentToken = Auth::check()
        && preg_match('/\A[0-9a-f]{64}\z/i', $token) === 1
        && hash_equals($sessionToken, $token);

    abort_if($isValidCurrentToken, 404);
    if (! Auth::check()) {
        \App\Support\PanelReturnPath::rememberRequest(request());
    }

    return redirect()->route('login');
})->where([
    'token' => '[^/]+',
    'path' => '.*',
])->name('panel.invalid-token');

require __DIR__.'/auth.php';

// Last, so a route added anywhere above is covered by its name alone.
foreach (Route::getRoutes() as $route) {
    if ($capability = PlatformCapabilities::forRoute($route->getName())) {
        $route->middleware("capability:{$capability}");
    }
}
