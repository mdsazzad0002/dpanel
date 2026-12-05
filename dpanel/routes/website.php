<?php

use App\Http\Controllers\BackupController;
use App\Http\Controllers\CloneShareController;
use App\Http\Controllers\SitePushController;
use App\Http\Controllers\CronJobController;
use App\Http\Controllers\FilemanagerTrashController;
use App\Http\Controllers\Ftp\FtpAccountController;
use App\Http\Controllers\MigrationController;
use App\Http\Controllers\RedisCacheController;
use App\Http\Controllers\RedisExplorerController;
use App\Http\Controllers\Projects\AppProjectController;
use App\Http\Controllers\Projects\PortShareController;
use App\Http\Controllers\Rules\RedirectRuleController;
use App\Http\Controllers\Rules\SiteGuardController;
use App\Http\Controllers\Seo\IconGeneratorController;
use App\Http\Controllers\Seo\ImageWatermarkController;
use App\Http\Controllers\Seo\SitemapVerifyController;
use App\Http\Controllers\Seo\UrlInspectionController;
use App\Http\Controllers\Website\WebsiteController;
use App\Http\Controllers\Website\WebsiteDockerController;
use App\Http\Controllers\Website\WebsiteEdgeCacheController;
use App\Http\Controllers\Website\WebsiteFileManagerController;
use App\Http\Controllers\Website\WebsiteGitController;
use App\Http\Controllers\Website\WebsiteHtaccessController;
use App\Http\Controllers\Website\WebsiteSqliteController;
use App\Http\Controllers\Website\WebsiteIpController;
use App\Http\Controllers\Website\WebsiteAiController;
use App\Http\Controllers\Website\WebsiteLogController;
use App\Http\Controllers\Wordpress\WordpressSafeUpdateController;
use App\Http\Controllers\Wordpress\WordpressToolkitController;
use App\Http\Controllers\Website\WebsiteManage\MainWebsiteController;
use App\Http\Controllers\Website\WebsiteOperationsController;
use App\Http\Controllers\Website\WebsiteBulkExportController;
use App\Http\Controllers\Website\WebsitePhpInfoController;
use App\Http\Controllers\Website\WebsiteSshKeyController;
use App\Http\Controllers\Website\WebsiteTerminalController;
use App\Http\Controllers\Website\AppInstallerController;
use App\Http\Controllers\Website\LaravelInstallerController;
use App\Http\Controllers\Website\LaravelQueueController;
use App\Http\Controllers\Website\WordpressController;
// Manage Website ===================================================================
use Illuminate\Support\Facades\Route;

Route::get('/websites/create', [MainWebsiteController::class, 'create'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.create');

Route::post('/websites', [MainWebsiteController::class, 'store'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.store');

// Manage Website

// Manage Alis Website =============================================================
use App\Http\Controllers\Website\WebsiteManage\AlisWebsiteController;

Route::get('/websites/alias/create', [AlisWebsiteController::class, 'create'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.alias.create');

// End Alis Website

Route::get('/websites/parent-domains/search', [WebsiteController::class, 'searchParentDomains'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.parent-domains.search');
Route::get('/websites/switcher', [WebsiteController::class, 'switcherOptions'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.switcher');
Route::post('/websites/cache/reload', [WebsiteController::class, 'reloadGatewayCache'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.cache.reload');
Route::patch('/websites/{id}/ownership', [WebsiteController::class, 'updateOwnership'])
    ->middleware('role:admin|reseller')
    ->name('websites.ownership.update');

Route::patch('/websites/{id}/alias', [MainWebsiteController::class, 'updateAlias'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.alias.update');
Route::delete('/websites/{id}', [MainWebsiteController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.destroy');
Route::patch('/websites/{id}/status', [WebsiteController::class, 'updateStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.status.update');
Route::post('/websites/{id}/status/check', [WebsiteController::class, 'refreshRuntimeStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.status.check');
Route::get('/websites/{id}/manage', [WebsiteOperationsController::class, 'manage'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.manage');
Route::get('/ftp', [FtpAccountController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('ftp.index');
Route::get('/ftp/create', [FtpAccountController::class, 'create'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('ftp.create');
Route::get('/ftp/connect', [FtpAccountController::class, 'connect'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('ftp.connect');
Route::post('/ftp/connect/test', [FtpAccountController::class, 'testServer'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])->name('ftp.test');
Route::get('/ftp/{account}', [FtpAccountController::class, 'show'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('ftp.show');
Route::post('/ftp/{account}/test', [FtpAccountController::class, 'testLogin'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('ftp.test-login');
Route::get('/ftp/{account}/filezilla', [FtpAccountController::class, 'filezilla'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('ftp.filezilla');
Route::get('/ftp/{account}/vscode', [FtpAccountController::class, 'vscode'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('ftp.vscode');
Route::post('/ftp', [FtpAccountController::class, 'store'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('ftp.store');
Route::patch('/ftp/{account}/password', [FtpAccountController::class, 'updatePassword'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('ftp.password');
Route::delete('/ftp/{account}', [FtpAccountController::class, 'destroy'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('ftp.destroy');
// Old per-website page; FTP now lives in its own module, filtered to that site.
Route::get('/websites/{id}/ftp-accounts', fn (string $token, string $id) => redirect()->route('ftp.index', ['website' => $id]))
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.ftp.index');
Route::get('/websites/{id}/quick-export', [WebsiteOperationsController::class, 'quickExportPage'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.quick-export.page');
Route::post('/websites/{id}/quick-export', [BackupController::class, 'quickExport'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.quick-export');
Route::get('/websites/{id}/quick-export/status/{exportId}', [BackupController::class, 'quickExportStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.quick-export.status');
Route::post('/websites/{id}/clone-share/clone', [CloneShareController::class, 'clone'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.clone-share.clone');
Route::post('/websites/{id}/clone-share/share', [CloneShareController::class, 'share'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.clone-share.share');
Route::post('/websites/{id}/clone-share/import', [CloneShareController::class, 'importFromUrl'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.clone-share.import');
Route::get('/websites/{id}/clone-share/status/{jobId}', [CloneShareController::class, 'status'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.clone-share.status');
Route::get('/websites/{id}/push-to-live', [SitePushController::class, 'page'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.push-to-live.index');
Route::post('/websites/{id}/push-to-live/tokens', [SitePushController::class, 'createToken'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.push-to-live.tokens.store');
Route::post('/websites/{id}/push-to-live/tokens/{tokenId}/regenerate', [SitePushController::class, 'regenerateToken'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->whereNumber('tokenId')
    ->name('websites.push-to-live.tokens.regenerate');
Route::delete('/websites/{id}/push-to-live/tokens/{tokenId}', [SitePushController::class, 'revokeToken'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->whereNumber('tokenId')
    ->name('websites.push-to-live.tokens.destroy');
Route::post('/websites/{id}/push-to-live/connect', [SitePushController::class, 'connect'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.push-to-live.connect');
Route::post('/websites/{id}/push-to-live/push', [SitePushController::class, 'push'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.push-to-live.push');
Route::get('/websites/{id}/push-to-live/status/{pushId}', [SitePushController::class, 'status'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.push-to-live.status');
Route::get('/websites/{id}/ip-rules', [WebsiteOperationsController::class, 'ipRules'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.ip-rules.index');
Route::patch('/websites/{id}/runtime-settings', [WebsiteOperationsController::class, 'updateRuntimeSettings'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.update');
Route::get('/websites/{id}/git', [WebsiteGitController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.git.index');
Route::put('/websites/{id}/git', [WebsiteGitController::class, 'store'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.git.store');
Route::post('/websites/{id}/git/detect', [WebsiteGitController::class, 'detect'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('websites.git.detect');
Route::post('/websites/{id}/git/probe', [WebsiteGitController::class, 'probe'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])->name('websites.git.probe');
Route::post('/websites/{id}/git/run', [WebsiteGitController::class, 'run'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.git.run');
Route::post('/websites/{id}/git/conflicts', [WebsiteGitController::class, 'conflicts'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])->name('websites.git.conflicts');
Route::post('/websites/{id}/git/conflicts/ai', [WebsiteGitController::class, 'aiSuggest'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:6,1'])->name('websites.git.conflicts.ai');
Route::post('/websites/{id}/git/resolve', [WebsiteGitController::class, 'resolve'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('websites.git.resolve');
Route::post('/websites/{id}/git/resolve/pending', [WebsiteGitController::class, 'pendingResolution'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])->name('websites.git.resolve.pending');
Route::post('/websites/{id}/git/resolve/finish', [WebsiteGitController::class, 'finishResolution'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('websites.git.resolve.finish');
Route::put('/websites/{id}/git/webhook', [WebsiteGitController::class, 'webhook'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.git.webhook');
Route::post('/websites/{id}/git/link', [WebsiteGitController::class, 'link'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('websites.git.link');
Route::delete('/websites/{id}/git/link', [WebsiteGitController::class, 'unlink'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.git.unlink');
Route::delete('/websites/{id}/git', [WebsiteGitController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.git.destroy');
Route::get('/websites/{id}/php-info', [WebsitePhpInfoController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.php-info.index');
Route::get('/websites/{id}/php-info/render', [WebsitePhpInfoController::class, 'render'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])->name('websites.php-info.render');
Route::get('/websites/{id}/htaccess', [WebsiteHtaccessController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.htaccess.index');
Route::post('/websites/{id}/htaccess/check', [WebsiteHtaccessController::class, 'check'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:60,1'])->name('websites.htaccess.check');
Route::post('/websites/{id}/htaccess/save', [WebsiteHtaccessController::class, 'save'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])->name('websites.htaccess.save');
Route::post('/websites/{id}/htaccess/apply', [WebsiteHtaccessController::class, 'apply'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])->name('websites.htaccess.apply');
Route::get('/websites/{id}/ssh-key', [WebsiteSshKeyController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.ssh-key.index');
Route::post('/websites/{id}/ssh-key', [WebsiteSshKeyController::class, 'generate'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:6,1'])->name('websites.ssh-key.generate');
Route::delete('/websites/{id}/ssh-key', [WebsiteSshKeyController::class, 'revoke'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])->name('websites.ssh-key.revoke');
Route::get('/websites/{id}/terminal', [WebsiteTerminalController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.terminal.index');
Route::post('/websites/{id}/terminal', [WebsiteTerminalController::class, 'execute'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])->name('websites.terminal.execute');
Route::post('/websites/{id}/terminal/session', [WebsiteTerminalController::class, 'session'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])->name('websites.terminal.session');
Route::get('/websites/{id}/ssl', [WebsiteOperationsController::class, 'sslManager'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.ssl');
Route::post('/websites/{id}/ssl/issue', [WebsiteOperationsController::class, 'issueSsl'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.ssl.issue');
Route::post('/websites/{id}/ssl/custom', [WebsiteOperationsController::class, 'uploadSsl'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.ssl.custom');
Route::delete('/websites/{id}/ssl', [WebsiteOperationsController::class, 'uninstallSsl'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.ssl.uninstall');
Route::patch('/websites/{id}/ssl/wildcard', [WebsiteOperationsController::class, 'updateSslWildcard'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.ssl.wildcard');
// The address of the IP pool the site answers on (U5).
Route::get('/websites/{id}/ip', [WebsiteIpController::class, 'show'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.ip.show');
Route::put('/websites/{id}/ip', [WebsiteIpController::class, 'update'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.ip.update');
Route::patch('/websites/{id}/ssl/status', [WebsiteOperationsController::class, 'updateSslStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.ssl.status.update');
Route::post('/websites/{id}/project-cache/clear', [WebsiteOperationsController::class, 'clearProjectCache'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.project-cache.clear');
Route::post('/websites/{id}/local-development', [WebsiteOperationsController::class, 'localDevelopment'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.local-development');
Route::post('/websites/{id}/project-permissions/fix', [WebsiteOperationsController::class, 'fixProjectPermissions'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.project-permissions.fix');
Route::post('/websites/{id}/project-database/connect', [WebsiteOperationsController::class, 'connectProjectDatabase'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.project-database.connect');
Route::post('/websites/{id}/project-dependencies/install', [WebsiteOperationsController::class, 'installProjectDependencies'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:6,1'])
    ->name('websites.project-dependencies.install');
Route::post('/websites/{id}/node/control', [WebsiteOperationsController::class, 'nodeProcessControl'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.node.control');
Route::post('/websites/{id}/python/control', [WebsiteOperationsController::class, 'pythonProcessControl'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.python.control');
// A container runs as root on the host, so Docker sites are admin-only.
Route::post('/websites/{id}/docker/control', [WebsiteDockerController::class, 'control'])
    ->middleware(['role:admin', 'throttle:20,1'])
    ->name('websites.docker.control');
Route::patch('/websites/{id}/docker/public', [WebsiteDockerController::class, 'updatePublic'])
    ->middleware(['role:admin', 'throttle:10,1'])
    ->name('websites.docker.public');
Route::get('/websites/{id}/queue-workers', [LaravelQueueController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.queue-workers.index');
Route::post('/websites/{id}/queue-workers', [LaravelQueueController::class, 'store'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.queue-workers.store');
Route::post('/websites/{id}/queue-workers/restart', [LaravelQueueController::class, 'restart'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.queue-workers.restart');
Route::put('/websites/{id}/queue-workers/{worker}', [LaravelQueueController::class, 'update'])
    ->whereNumber('worker')
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.queue-workers.update');
Route::delete('/websites/{id}/queue-workers/{worker}', [LaravelQueueController::class, 'destroy'])
    ->whereNumber('worker')
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.queue-workers.destroy');
Route::get('/websites/{id}/queue-workers/{worker}/logs', [LaravelQueueController::class, 'logs'])
    ->whereNumber('worker')
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.queue-workers.logs');
Route::post('/websites/{id}/project-storage-link', [WebsiteOperationsController::class, 'updateProjectStorageLink'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.project-storage-link.update');
Route::post('/websites/{id}/project-migrate/run', [WebsiteOperationsController::class, 'runProjectMigration'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:6,1'])
    ->name('websites.project-migrate.run');
Route::get('/websites/{id}/import', [MigrationController::class, 'websiteImport'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.import.index');
Route::get('/websites/{id}/import/databases', [MigrationController::class, 'websiteImportDatabases'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.import.databases');
Route::post('/websites/{id}/import', [MigrationController::class, 'storeWebsiteImport'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:6,1'])->name('websites.import.store');
Route::post('/websites/{id}/import/{tracking}/chunks/{kind}', [MigrationController::class, 'uploadWebsiteImportChunk'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:240,1'])->whereUuid('tracking')->whereIn('kind', ['archive', 'database'])->name('websites.import.chunk');
Route::post('/websites/{id}/import/{tracking}/complete/{kind}', [MigrationController::class, 'completeWebsiteImportUpload'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->whereUuid('tracking')->whereIn('kind', ['archive', 'database'])->name('websites.import.complete');
Route::post('/websites/{id}/import/{tracking}/connect', [MigrationController::class, 'connectWebsiteImport'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->whereUuid('tracking')->name('websites.import.connect');
Route::get('/websites/{id}/import/{tracking}/status', [MigrationController::class, 'websiteImportStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->whereUuid('tracking')->name('websites.import.status');
Route::post('/websites/{id}/ip-rules', [WebsiteOperationsController::class, 'storeIpRule'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.ip-rules.store');
Route::delete('/websites/{id}/ip-rules/{rule}', [WebsiteOperationsController::class, 'destroyIpRule'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.ip-rules.destroy');

// WordPress Management Routes
Route::get('/websites/{id}/wordpress', [WordpressController::class, 'wordpressManager'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.wordpress.manager');
Route::post('/websites/{id}/wordpress/install', [WordpressController::class, 'installWordPress'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.wordpress.install');
Route::get('/websites/{id}/wordpress/install/status/{installId}', [WordpressController::class, 'installStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.wordpress.install.status');
Route::post('/websites/{id}/wordpress/sso', [WordpressController::class, 'wordpressSsoLogin'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.wordpress.sso');

// Laravel Installer Routes
Route::get('/websites/{id}/laravel', [LaravelInstallerController::class, 'laravelInstaller'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.laravel.installer');
Route::post('/websites/{id}/laravel/install', [LaravelInstallerController::class, 'installLaravel'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:5,1'])
    ->name('websites.laravel.install');
Route::get('/websites/{id}/laravel/install/status/{installId}', [LaravelInstallerController::class, 'laravelInstallStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.laravel.install.status');

// App catalog installer routes (one installer class per app in AppInstallerRegistry)
Route::get('/websites/{id}/apps/{app}', [AppInstallerController::class, 'installer'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->whereIn('app', \App\Services\Website\Apps\AppInstallerRegistry::keys())
    ->name('websites.apps.installer');
Route::post('/websites/{id}/apps/{app}/install', [AppInstallerController::class, 'install'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:5,1'])
    ->whereIn('app', \App\Services\Website\Apps\AppInstallerRegistry::keys())
    ->name('websites.apps.install');
Route::post('/websites/{id}/apps/{app}/upload', [AppInstallerController::class, 'startUpload'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->whereIn('app', ['whmcs'])
    ->name('websites.apps.upload.start');
Route::post('/websites/{id}/apps/{app}/upload/{uploadId}/chunks', [AppInstallerController::class, 'uploadChunk'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:240,1'])
    ->whereIn('app', ['whmcs'])
    ->whereUuid('uploadId')
    ->name('websites.apps.upload.chunk');
Route::post('/websites/{id}/apps/{app}/upload/{uploadId}/complete', [AppInstallerController::class, 'completeUpload'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->whereIn('app', ['whmcs'])
    ->whereUuid('uploadId')
    ->name('websites.apps.upload.complete');
Route::get('/websites/{id}/apps/{app}/install/status/{installId}', [AppInstallerController::class, 'installStatus'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->whereIn('app', \App\Services\Website\Apps\AppInstallerRegistry::keys())
    ->name('websites.apps.install.status');

Route::get('/websites/{id}/logs', [WebsiteLogController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.logs.index');
Route::get('/websites/{id}/logs/lines', [WebsiteLogController::class, 'lines'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:60,1'])
    ->name('websites.logs.lines');
Route::post('/websites/{id}/logs/explain', [WebsiteAiController::class, 'logs'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.logs.explain');

Route::get('/websites/{id}/edge-cache', [WebsiteEdgeCacheController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.edge-cache.index');
Route::put('/websites/{id}/edge-cache', [WebsiteEdgeCacheController::class, 'update'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.edge-cache.update');
Route::post('/websites/{id}/edge-cache/purge', [WebsiteEdgeCacheController::class, 'purge'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])
    ->name('websites.edge-cache.purge');
Route::post('/websites/{id}/edge-cache/development-mode', [WebsiteEdgeCacheController::class, 'developmentMode'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.edge-cache.development-mode');
Route::get('/websites/{id}/edge-cache/stats', [WebsiteEdgeCacheController::class, 'stats'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.edge-cache.stats');

Route::get('/websites/{id}/redis-cache', [RedisCacheController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.redis-cache.index');
Route::post('/websites/{id}/redis-cache/clear', [RedisCacheController::class, 'clearWebsiteCache'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.redis-cache.clear');
Route::post('/websites/{id}/redis-cache/configure', [RedisCacheController::class, 'configure'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.redis-cache.configure');
Route::post('/websites/{id}/redis-cache/revisions/{revision}/rollback', [RedisCacheController::class, 'rollback'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.redis-cache.rollback');
Route::middleware('role_or_permission:admin|reseller|manage_websites')->group(function () {
    Route::get('/websites/{id}/redis-explorer', [RedisExplorerController::class, 'index'])->name('websites.redis-explorer.index');
    Route::get('/websites/{id}/redis-explorer/keys', [RedisExplorerController::class, 'keys'])->name('websites.redis-explorer.keys');
    Route::get('/websites/{id}/redis-explorer/stats', [RedisExplorerController::class, 'stats'])->name('websites.redis-explorer.stats');
    Route::get('/websites/{id}/redis-explorer/key', [RedisExplorerController::class, 'show'])->name('websites.redis-explorer.show');
    Route::post('/websites/{id}/redis-explorer/key/delete', [RedisExplorerController::class, 'destroy'])->name('websites.redis-explorer.destroy');
    Route::post('/websites/{id}/redis-explorer/key/ttl', [RedisExplorerController::class, 'ttl'])->name('websites.redis-explorer.ttl');
    Route::post('/websites/{id}/redis-explorer/key/value', [RedisExplorerController::class, 'update'])->name('websites.redis-explorer.update');
});
Route::get('/websites/{id}/alias-api', [RedisCacheController::class, 'aliasApiPage'])->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.alias-api.index');
Route::get('/websites/{id}/alias-api/settings', [RedisCacheController::class, 'aliasApiSettings'])->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.alias-api.settings');
Route::post('/websites/{id}/alias-api/rotate', [RedisCacheController::class, 'aliasApiRotate'])->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.alias-api.rotate');
Route::patch('/websites/{id}/alias-api', [RedisCacheController::class, 'aliasApiToggle'])->middleware('role_or_permission:admin|reseller|manage_websites')->name('websites.alias-api.toggle');
Route::get('/websites/{id}/filemanager', [WebsiteFileManagerController::class, 'fileManager'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager');
Route::post('/websites/{id}/sqlite/run', [WebsiteSqliteController::class, 'run'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:120,1'])
    ->name('websites.sqlite.run');
Route::post('/websites/{id}/sqlite/ai', [WebsiteSqliteController::class, 'ai'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.sqlite.ai');
Route::post('/websites/{id}/sqlite/convert', [WebsiteSqliteController::class, 'convert'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:120,1'])
    ->name('websites.sqlite.convert');
Route::patch('/websites/{id}/filemanager/settings', [WebsiteFileManagerController::class, 'updateFileManagerSettings'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.settings');
Route::get('/websites/{id}/cron-jobs', [CronJobController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.cronjobs.index');
Route::post('/websites/{id}/cron-jobs/ai', [WebsiteAiController::class, 'cron'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('websites.cronjobs.ai');
Route::post('/websites/{id}/cron-jobs', [CronJobController::class, 'store'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.cronjobs.store');
Route::patch('/websites/{id}/cron-jobs/{jobId}', [CronJobController::class, 'update'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.cronjobs.update');
Route::delete('/websites/{id}/cron-jobs/{jobId}', [CronJobController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.cronjobs.destroy');
Route::post('/websites/{id}/filemanager/folder', [WebsiteFileManagerController::class, 'createFolder'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.folder.store');
Route::post('/websites/{id}/filemanager/file', [WebsiteFileManagerController::class, 'createFile'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.file.store');
Route::patch('/websites/{id}/filemanager/file', [WebsiteFileManagerController::class, 'saveFile'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.file.save');
Route::post('/websites/{id}/filemanager/upload', [WebsiteFileManagerController::class, 'startUpload'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:120,1'])
    ->name('websites.filemanager.upload.start');
Route::post('/websites/{id}/filemanager/upload/{uploadId}/chunks', [WebsiteFileManagerController::class, 'uploadChunk'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:1200,1'])
    ->whereUuid('uploadId')
    ->name('websites.filemanager.upload.chunk');
Route::post('/websites/{id}/filemanager/upload/{uploadId}/complete', [WebsiteFileManagerController::class, 'completeUpload'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:120,1'])
    ->whereUuid('uploadId')
    ->name('websites.filemanager.upload.complete');
Route::delete('/websites/{id}/filemanager/upload/{uploadId}', [WebsiteFileManagerController::class, 'cancelUpload'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:120,1'])
    ->whereUuid('uploadId')
    ->name('websites.filemanager.upload.cancel');
Route::patch('/websites/{id}/filemanager/permissions', [WebsiteFileManagerController::class, 'changePermissions'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.permissions');
Route::get('/websites/{id}/filemanager/search', [WebsiteFileManagerController::class, 'search'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:90,1'])
    ->name('websites.filemanager.search');
Route::get('/websites/{id}/filemanager/tree', [WebsiteFileManagerController::class, 'folderTree'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.tree');
Route::get('/websites/{id}/filemanager/folder-size', [WebsiteFileManagerController::class, 'calculateFolderSize'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.folder-size');
Route::patch('/websites/{id}/filemanager/rename', [WebsiteFileManagerController::class, 'renameItem'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.item.rename');
Route::patch('/websites/{id}/filemanager/move', [WebsiteFileManagerController::class, 'moveItems'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.item.move');
Route::patch('/websites/{id}/filemanager/copy', [WebsiteFileManagerController::class, 'copyItems'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.item.copy');
Route::get('/websites/{id}/filemanager/download', [WebsiteFileManagerController::class, 'downloadFile'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.file.download');
Route::post('/websites/{id}/filemanager/zip', [WebsiteFileManagerController::class, 'zipSelected'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.zip');
Route::post('/websites/{id}/filemanager/unzip', [WebsiteFileManagerController::class, 'unzipItem'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.unzip');
Route::delete('/websites/{id}/filemanager/item', [WebsiteFileManagerController::class, 'deleteItem'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.item.delete');
Route::get('/websites/{id}/filemanager/trash', [FilemanagerTrashController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.trash.index');
Route::post('/websites/{id}/filemanager/trash/restore', [FilemanagerTrashController::class, 'restore'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.trash.restore');
Route::delete('/websites/{id}/filemanager/trash', [FilemanagerTrashController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.filemanager.trash.destroy');
Route::post('/websites/bulk-export', [WebsiteBulkExportController::class, 'store'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('websites.bulk-export');
Route::get('/websites/list', [WebsiteController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('websites.list');

// Node.js Apps / Python Apps =========================================================
Route::get('/apps/node', [AppProjectController::class, 'nodeIndex'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('apps.node.index');
Route::get('/apps/python', [AppProjectController::class, 'pythonIndex'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('apps.python.index');
Route::get('/apps/rust', [AppProjectController::class, 'rustIndex'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('apps.rust.index');
Route::post('/apps', [AppProjectController::class, 'store'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('apps.store');
Route::put('/apps/{project}', [AppProjectController::class, 'update'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('apps.update');
Route::post('/apps/{project}/control', [AppProjectController::class, 'control'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])
    ->name('apps.control');
Route::get('/apps/{project}/status', [AppProjectController::class, 'status'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('apps.status');
Route::delete('/apps/{project}', [AppProjectController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('apps.destroy');

// Rules → Redirect Rules ============================================================
Route::get('/rules/redirects', [RedirectRuleController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.redirects.index');
Route::post('/rules/redirects', [RedirectRuleController::class, 'store'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.redirects.store');
Route::put('/rules/redirects/{rule}', [RedirectRuleController::class, 'update'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.redirects.update');
Route::patch('/rules/redirects/{rule}/toggle', [RedirectRuleController::class, 'toggle'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.redirects.toggle');
Route::delete('/rules/redirects/{rule}', [RedirectRuleController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.redirects.destroy');

// Rules → Site Protection ===========================================================
Route::get('/rules/site-protection', [SiteGuardController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.site-protection.index');
Route::post('/rules/site-protection/{website}/users', [SiteGuardController::class, 'storeUser'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])
    ->name('rules.site-protection.users.store');
Route::delete('/rules/site-protection/users/{user}', [SiteGuardController::class, 'destroyUser'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->whereNumber('user')
    ->name('rules.site-protection.users.destroy');
Route::put('/rules/site-protection/{website}/settings', [SiteGuardController::class, 'updateSettings'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.site-protection.settings.update');
Route::put('/rules/site-protection/{website}/waf', [SiteGuardController::class, 'updateWaf'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.site-protection.waf.update');
Route::put('/rules/site-protection/{website}/ddos', [SiteGuardController::class, 'updateDdos'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.site-protection.ddos.update');

// Rules → Port Share ================================================================
Route::get('/rules/port-shares', [PortShareController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.port-shares.index');
Route::post('/rules/port-shares', [PortShareController::class, 'store'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])
    ->name('rules.port-shares.store');
Route::put('/rules/port-shares/{share}', [PortShareController::class, 'update'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.port-shares.update');
Route::patch('/rules/port-shares/{share}/toggle', [PortShareController::class, 'toggle'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.port-shares.toggle');
Route::patch('/rules/port-shares/websites/{website}/subdomains', [PortShareController::class, 'subdomains'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.port-shares.subdomains');
Route::delete('/rules/port-shares/{share}', [PortShareController::class, 'destroy'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('rules.port-shares.destroy');

// SEO Tools → Sitemap Verify =========================================================
Route::get('/seo/sitemap-verify', [SitemapVerifyController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('seo.sitemap-verify.index');
Route::post('/seo/sitemap-verify', [SitemapVerifyController::class, 'verify'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('seo.sitemap-verify.run');
Route::post('/seo/sitemap-verify/inspect', [SitemapVerifyController::class, 'inspect'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:60,1'])
    ->name('seo.sitemap-verify.inspect');
Route::post('/seo/sitemap-verify/pages', [SitemapVerifyController::class, 'pages'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('seo.sitemap-verify.pages');
Route::put('/seo/sitemap-verify/robots', [SitemapVerifyController::class, 'saveRobots'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:20,1'])
    ->name('seo.sitemap-verify.robots');

// SEO Tools → URL Inspection =========================================================
Route::get('/seo/url-inspection', [UrlInspectionController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('seo.url-inspection.index');
Route::post('/seo/url-inspection', [UrlInspectionController::class, 'inspect'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('seo.url-inspection.run');

// SEO Tools → Icon Generator =========================================================
Route::get('/seo/icon-generator', [IconGeneratorController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('seo.icon-generator.index');
Route::post('/seo/icon-generator/target', [IconGeneratorController::class, 'target'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])
    ->name('seo.icon-generator.target');
Route::post('/seo/icon-generator/install', [IconGeneratorController::class, 'install'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:10,1'])
    ->name('seo.icon-generator.install');

// SEO Tools → Image Watermark ========================================================
Route::get('/seo/image-watermark', [ImageWatermarkController::class, 'index'])
    ->middleware('role_or_permission:admin|reseller|manage_websites')
    ->name('seo.image-watermark.index');
Route::post('/seo/image-watermark/check', [ImageWatermarkController::class, 'check'])
    ->middleware(['role_or_permission:admin|reseller|manage_websites', 'throttle:30,1'])
    ->name('seo.image-watermark.check');

// Every WordPress site on one page (W1-W4): wp-cli runs as each site's user.
Route::middleware('role_or_permission:admin|reseller|manage_websites')->group(function () {
    Route::get('/wordpress', [WordpressToolkitController::class, 'index'])->name('wordpress.index');
    Route::get('/wordpress/sites', [WordpressToolkitController::class, 'sites'])->name('wordpress.sites');
    Route::get('/wordpress/sites/{site}', [WordpressToolkitController::class, 'info'])->whereUuid('site')->name('wordpress.info');
    Route::post('/wordpress/sites/{site}/update', [WordpressToolkitController::class, 'update'])->whereUuid('site')->middleware('throttle:30,1')->name('wordpress.update');
    Route::get('/wordpress/sites/{site}/security', [WordpressToolkitController::class, 'security'])->whereUuid('site')->name('wordpress.security');
    Route::post('/wordpress/sites/{site}/fix', [WordpressToolkitController::class, 'fix'])->whereUuid('site')->name('wordpress.fix');
    Route::get('/wordpress/sites/{site}/staging', [WordpressToolkitController::class, 'staging'])->whereUuid('site')->name('wordpress.staging');
    Route::post('/wordpress/sites/{site}/staging', [WordpressToolkitController::class, 'link'])->whereUuid('site')->name('wordpress.staging.link');
    Route::delete('/wordpress/sites/{site}/staging', [WordpressToolkitController::class, 'unlink'])->whereUuid('site')->name('wordpress.staging.unlink');
    Route::post('/wordpress/sites/{site}/staging/copy', [WordpressToolkitController::class, 'copy'])->whereUuid('site')->middleware('throttle:10,1')->name('wordpress.staging.copy');
    Route::post('/wordpress/sites/{site}/safe-update', WordpressSafeUpdateController::class)->whereUuid('site')->middleware('throttle:10,1')->name('wordpress.safe-update');
});
