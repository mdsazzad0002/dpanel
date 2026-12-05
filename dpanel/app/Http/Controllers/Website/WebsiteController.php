<?php

namespace App\Http\Controllers\Website;

use App\Services\Website\SiteOwnerIsolation;
use App\Support\Platform\LocalCommand;
use App\Http\Controllers\Controller;
use App\Models\CronJob;
use App\Models\DatabaseRequest;
use App\Models\Domain;
use App\Models\SslCertificate;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteIpRule;
use App\Services\EdgeGatewayReloader;
use App\Services\Filemanager\FilemanagerService;
use App\Services\PathService;
use App\Services\ScriptExecutionGateway;
use App\Services\Ssl\SslLifecycleService;
use App\Services\Website\ProjectDependencyService;
use App\Services\Website\WebsiteCreateEditService;
use App\Services\Website\WebsiteResolverService;
use App\Services\Website\WebsiteTemplateCatalogService;
use App\Services\Website\WordpressInstallService;
use App\Support\Platform\ProcessIdentity;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
// Service Quick Use
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class WebsiteController extends Controller
{
    public function reloadGatewayCache(EdgeGatewayReloader $reloader): JsonResponse
    {
        if (! $reloader->reload()) {
            return response()->json(['message' => 'Gateway reload failed; the previous cache is still active.'], 502);
        }

        return response()->json(['message' => 'Website routing and static caches reloaded.']);
    }

    public function __construct(
        protected WebsiteResolverService $websiteResolver,
        protected WebsiteTemplateCatalogService $templateCatalog,
        protected WebsiteCreateEditService $websiteCreateEdit,
        protected SslLifecycleService $sslLifecycleService,
        protected FilemanagerService $filemanagerService,
        protected WordpressInstallService $wordpressInstallService,
    ) {}

    private const WEBSITE_METRICS_TABLE = 'website_metrics';

    private const DEFAULT_SITE_DIR = 'public_html';

    /**
     * Marks a row that stands for a .sqlite file found in the website's root
     * rather than a database record, so its path travels as the row's id.
     */
    private const SQLITE_FILE_ID_PREFIX = 'file:';

    private const PHP_SETTINGS_TABLE = 'php_management_settings';

    private const PHP_STATE_KEY = 'state';

    /**
     * @var array<int, string>
     */
    private const FALLBACK_PHP_VERSIONS = ['7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'];

    public function __call(string $method, array $parameters): mixed
    {
        if (method_exists($this->websiteResolver, $method)) {
            return $this->websiteResolver->{$method}(...$parameters);
        }

        throw new \BadMethodCallException(sprintf('Method %s::%s does not exist.', static::class, $method));
    }

    public function searchParentDomains(Request $request): JsonResponse
    {
        $query = strtolower(trim((string) $request->query('q', '')));
        $limit = (int) $request->query('limit', 10);
        $limit = max(1, min($limit, 10));

        $domains = Website::query()
            ->visibleTo($request->user())
            ->whereNull('parent_id')
            ->where('type', 'primary')
            ->when($query !== '', fn ($builder) => $builder->where('domain', 'like', '%'.$query.'%'))
            ->orderBy('domain')
            ->limit($limit)
            ->get(['id', 'domain', 'root_path', 'start_directory'])
            ->map(function (Website $item): array {
                $domain = $this->normalizeDomain((string) $item->domain);

                return [
                    'id' => (string) $item->id,
                    'domain' => $domain,
                    'root_path' => (string) $item->root_path,
                    'start_directory' => (string) ($item->start_directory ?: 'public'),
                ];
            })
            ->filter(fn (array $item): bool => $item['domain'] !== '')
            ->unique('domain')
            ->values()
            ->all();

        return response()->json([
            'data' => $domains,
        ]);
    }

    /**
     * Options for the Manage page's website switcher — every site the actor
     * can see (primary, alias and subdomain), fetched only when the dropdown
     * is opened or searched.
     */
    public function switcherOptions(Request $request): JsonResponse
    {
        $query = strtolower(trim((string) $request->query('q', '')));
        $like = '%'.addcslashes($query, '\\%_').'%';

        $websites = Website::query()
            ->visibleTo($request->user())
            ->when($query !== '', fn ($builder) => $builder->where(function ($q) use ($like): void {
                $q->where('domain', 'like', $like)->orWhere('hostname', 'like', $like);
            }))
            ->orderBy('domain')
            ->limit(30)
            ->get(['id', 'domain', 'type', 'status'])
            ->map(fn (Website $item): array => [
                'id' => (string) $item->id,
                'domain' => $this->normalizeDomain((string) $item->domain),
                'type' => (string) ($item->type ?: 'primary'),
                'status' => (string) ($item->status ?: 'pending'),
            ])
            ->filter(fn (array $item): bool => $item['domain'] !== '')
            ->values()
            ->all();

        return response()->json([
            'data' => $websites,
        ]);
    }

    /**
     * List created website requests/commands.
     */
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $requests = $this->decorateWebsiteRecords(
            $this->visibleRequestsForActor($actor)
        );

        return Inertia::render('Websites/List', [
            'websiteRequests' => $requests,
            'canChangeOwner' => (bool) $actor?->hasAnyRole(['admin', 'reseller']),
            'canChangeReseller' => (bool) $actor?->hasRole('admin'),
            'ownershipUsers' => $actor?->hasAnyRole(['admin', 'reseller'])
                ? User::query()
                    ->whereIn('role', ['reseller', 'general', 'general_user'])
                    ->when($actor?->hasRole('reseller'), function ($query) use ($actor): void {
                        $query->where('reseller_id', $actor->id)
                            ->whereIn('role', ['general', 'general_user']);
                    })
                    ->orderBy('name')
                    ->get(['id', 'name', 'email', 'role', 'reseller_id'])
                    ->map(fn (User $user): array => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'role' => $user->hasRole('reseller')
                            ? 'reseller'
                            : ($user->hasRole('general_user') ? 'general_user' : 'general'),
                    ])
                    ->values()
                    ->all()
                : [],
        ]);
    }

    public function updateOwnership(Request $request, string $token, string $id): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor?->hasAnyRole(['admin', 'reseller']), 403);

        $validated = $request->validate([
            'owner_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'reseller_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $this->findAuthorizedWebsiteOrFail($id, $actor);
        $website = Website::query()->findOrFail($id);
        $owner = isset($validated['owner_user_id'])
            ? User::query()->findOrFail((int) $validated['owner_user_id'])
            : null;
        $reseller = $actor->hasRole('admin') && isset($validated['reseller_user_id'])
            ? User::query()->findOrFail((int) $validated['reseller_user_id'])
            : ($website->assigned_reseller_id ? User::query()->find($website->assigned_reseller_id) : null);

        if ($owner && ! $owner->hasAnyRole(['general', 'general_user'])) {
            return response()->json(['message' => 'The selected owner must be a General User.'], 422);
        }
        if ($reseller && ! $reseller->hasRole('reseller')) {
            return response()->json(['message' => 'The selected reseller must have the Reseller role.'], 422);
        }
        if ($actor->hasRole('reseller') && $owner && (int) $owner->reseller_id !== (int) $actor->id) {
            return response()->json(['message' => 'You may only assign one of your own users.'], 403);
        }

        $assignedUserId = $owner?->id;
        $assignedResellerId = $reseller?->id;

        $affectedIds = DB::transaction(function () use ($website, $assignedUserId, $assignedResellerId): array {
            $affectedIds = [(string) $website->id];
            $frontier = $affectedIds;

            while ($frontier !== []) {
                $children = Website::query()
                    ->whereIn('parent_id', $frontier)
                    ->pluck('id')
                    ->map(fn ($childId): string => (string) $childId)
                    ->all();
                $children = array_values(array_diff($children, $affectedIds));
                if ($children === []) {
                    break;
                }
                $affectedIds = array_values(array_unique(array_merge($affectedIds, $children)));
                $frontier = $children;
            }

            Website::query()->whereIn('id', $affectedIds)->update([
                'assigned_user_id' => $assignedUserId,
                'assigned_reseller_id' => $assignedResellerId,
                'updated_at' => now(),
            ]);

            return $affectedIds;
        });

        return response()->json([
            'message' => count($affectedIds) > 1
                ? 'Website ownership and all child ownerships updated.'
                : 'Website ownership updated.',
            'affected_ids' => $affectedIds,
            'owner' => [
                'assigned_user_id' => $assignedUserId,
                'assigned_reseller_id' => $assignedResellerId,
                'assigned_user_name' => $owner?->name,
                'assigned_reseller_name' => $reseller?->name,
                'label' => $reseller?->name ?? $owner?->name ?? 'Admin',
            ],
        ]);
    }

    /**
     * Show website management overview.
     */
    public function manage(string $token, string $id): Response|RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        if (! empty($website['parent_id']) && in_array(strtolower((string) ($website['type'] ?? '')), ['alis', 'alias'], true)) {
            // An alias has no tools of its own; it is managed as an item on
            // its main website's Alias page.
            return redirect()->route('websites.alias-api.index', ['token' => $token, 'id' => (string) $website['parent_id']]);
        }
        $runtimeStatus = strtolower(trim((string) ($website['status'] ?? 'pending'))) === 'live'
            ? 'live'
            : $this->detectRuntimeStatus($website);

        $activities = [
            [
                'label' => 'Request Created',
                'value' => $website['created_at'] ?? null,
            ],
            [
                'label' => 'Request Updated',
                'value' => $website['updated_at'] ?? null,
            ],
            [
                'label' => 'Status',
                'value' => $runtimeStatus,
            ],
            [
                'label' => 'Root Path',
                'value' => (string) ($website['root_path'] ?? '-'),
            ],
        ];

        // sslStatus/autoRenewNotice share one TLS handshake; autoRenewNotice's
        // closure reuses the status the sslStatus closure already resolved
        // instead of inspecting the certificate a second time.
        $sslStatus = null;
        // rootInspection and connectedDatabase share one inspection so the
        // Rust inspect call runs once per deferred 'diagnostics' request.
        $inspection = null;
        // Shared by the connectedDatabase/connectedDatabaseId pair, so the
        // project's config file is read once per deferred request.
        $connectedName = false;

        $isAdmin = (bool) request()->user()?->hasRole('admin');

        return Inertia::render('Websites/Manage', [
            'website' => $website,
            // Docker is admin-only; variable values can hold secrets.
            'docker' => $isAdmin ? [
                'installed' => app(\App\Services\Docker\DrustDockerClient::class)->installed(),
                'env' => ($website['runtime'] ?? '') === 'docker'
                    ? (array) (Website::query()->find($id)?->docker_env ?? [])
                    : [],
                'server_ip' => ($website['runtime'] ?? '') === 'docker'
                    ? app(\App\Services\Mail\MailDnsRecords::class)->serverIp()
                    : '',
            ] : null,
            // Existing workers keep their panel visible even if the app is no
            // longer detected as Laravel, so they can still be removed.
            'queueWorkerCount' => \App\Models\WebsiteQueueWorker::query()->where('website_id', $id)->count(),
            'phpVersions' => $this->getPhpVersionsForWebsites(),
            'activities' => $activities,
            // These involve a recursive filesystem scan, a `du` shell-out, and a
            // live TLS handshake to the domain — deferred so the page itself
            // renders immediately and the heavy checks load in via background
            // requests afterwards.
            'metrics' => Inertia::defer(fn () => $this->safeBuildDynamicMetrics($website), 'diagnostics'),
            'rootInspection' => Inertia::defer(function () use ($website, &$inspection) {
                return $inspection ??= $this->inspectWebsiteApplication($website);
            }, 'diagnostics'),
            'connectedDatabase' => Inertia::defer(function () use ($website, &$inspection, &$connectedName) {
                $inspection ??= $this->inspectWebsiteApplication($website);

                return $connectedName = $connectedName !== false ? $connectedName : $this->detectConnectedDatabaseName($website, $inspection);
            }, 'diagnostics'),
            'connectedDatabaseId' => Inertia::defer(function () use ($website, &$inspection, &$connectedName) {
                $inspection ??= $this->inspectWebsiteApplication($website);
                $connectedName = $connectedName !== false ? $connectedName : $this->detectConnectedDatabaseName($website, $inspection);

                return $this->connectedDatabaseId($website, request()->user(), $connectedName);
            }, 'diagnostics'),
            'sslStatus' => Inertia::defer(function () use ($website, &$sslStatus) {
                return $sslStatus = $this->inspectWebsiteSslStatus($website);
            }, 'ssl'),
            'autoRenewNotice' => Inertia::defer(function () use ($website, &$sslStatus) {
                return $this->autoRenewWebsiteSslIfNeeded($website, $sslStatus);
            }, 'ssl'),
            'databaseConnection' => $this->websiteDatabaseConnection($website, request()->user()),
        ]);
    }

    public function quickExportPage(string $token, string $id): Response
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $databaseRequests = DatabaseRequest::query()
            ->visibleTo(request()->user())
            ->whereRaw('LOWER(domain) = ?', [strtolower((string) ($website['domain'] ?? ''))])
            ->where('status', 'active')
            ->latest()
            ->get();

        return Inertia::render('Websites/QuickExport', [
            'website' => $website,
            'databaseConnection' => [
                'available' => $databaseRequests->isNotEmpty(),
                'database_name' => $databaseRequests->first()?->database_name,
                'status' => $databaseRequests->first()?->status,
                'databases' => $databaseRequests->map(fn (DatabaseRequest $database): array => [
                    'id' => $database->id,
                    'database_name' => $database->database_name,
                ])->values()->all(),
            ],
        ]);
    }

    /**
     * Update the settings that determine the website's public entry point.
     */
    public function updateRuntimeSettings(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate([
            'start_directory' => ['nullable', 'string', 'max:255'],
            // Node/Python apps are projects now (Projects + Port Share).
            'runtime' => ['nullable', 'string', 'in:php,docker'],
            'php_version' => [($request->input('runtime') ?? $website['runtime'] ?? 'php') === 'php' ? 'required' : 'nullable', 'string', 'regex:/^\d+\.\d+$/'],
            'node_entry_file' => ['nullable', 'string', 'max:255'],
            'node_start_command' => ['nullable', 'string', 'max:255'],
            'node_version' => ['nullable', 'string', 'max:10'],
            'python_entry_file' => ['nullable', 'string', 'max:255'],
            'python_start_command' => ['nullable', 'string', 'max:255'],
            'python_version' => ['nullable', 'string', 'max:10'],
            'python_workers' => ['nullable', 'integer', 'min:1', 'max:'.Website::MAX_PYTHON_WORKERS],
            'python_mode' => ['nullable', 'string', 'in:'.implode(',', Website::PYTHON_MODES)],
            'python_timeout' => ['nullable', 'integer', 'min:'.Website::MIN_PYTHON_TIMEOUT, 'max:'.Website::MAX_PYTHON_TIMEOUT],
            'docker_image' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/:@-]*$/'],
            'docker_container_port' => ['nullable', 'integer', 'between:1,65535'],
            // Absolute, without the ':' or ',' Docker splits -v on, and never '..'.
            'docker_mount_target' => ['nullable', 'string', 'max:255', 'regex:/^\/[^:,]*$/', 'not_regex:/(^|\/)\.\.(\/|$)/'],
            'docker_env' => ['nullable', 'array', 'max:100'],
            'docker_env.*.key' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z_][A-Za-z0-9_.-]*$/'],
            'docker_env.*.value' => ['nullable', 'string', 'max:4096'],
            'docker_public' => ['nullable', 'boolean'],
            'docker_source' => ['nullable', 'string', 'in:image,port'],
            'docker_stack' => ['nullable', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,62}$/'],
            'docker_target_port' => ['nullable', 'integer', 'between:1,65535'],
        ]);

        $runtime = $validated['runtime'] ?? (string) ($website['runtime'] ?? 'php');
        $previousRuntime = (string) ($website['runtime'] ?? 'php');
        // A container runs as root on the host, so only admins may set one up,
        // change it, or move a site off it.
        if (($runtime === 'docker' || $previousRuntime === 'docker') && ! $request->user()?->hasRole('admin')) {
            return response()->json(['message' => 'Only an administrator can change the Docker runtime.'], 403);
        }
        if ($runtime === 'docker' && ! app(\App\Services\Docker\DrustDockerClient::class)->installed()) {
            return response()->json([
                'message' => 'Docker is not installed on this server. Install it with: sudo dpanel install docker',
                'errors' => ['runtime' => ['Docker is not installed on this server.']],
            ], 422);
        }
        $dockerSource = (string) ($validated['docker_source'] ?? ($website['docker_source'] ?? null) ?: 'image');
        $previousDockerSource = (string) (($website['docker_source'] ?? null) ?: 'image');
        if ($runtime === 'docker' && $dockerSource === 'port') {
            $targetPort = (int) ($validated['docker_target_port'] ?? 0);
            if ($targetPort < 1) {
                return response()->json([
                    'message' => 'Choose the port this domain should be sent to.',
                    'errors' => ['docker_target_port' => ['Choose the port this domain should be sent to.']],
                ], 422);
            }
            // Only a port a container publishes: never drust, the panel, MySQL or
            // anything else that listens on the server.
            try {
                $published = app(\App\Services\Docker\DrustDockerClient::class)->publishedPorts();
            } catch (\Throwable $e) {
                return response()->json(['message' => 'Could not read Docker containers: '.$e->getMessage()], 422);
            }
            if (! in_array($targetPort, $published, true)) {
                return response()->json([
                    'message' => "No Docker container publishes port {$targetPort}. Deploy the stack first, then pick one of its ports.",
                    'errors' => ['docker_target_port' => ["No Docker container publishes port {$targetPort}."]],
                ], 422);
            }
            // Two sites on one port would serve the same app under two configurations.
            $owner = Website::query()
                ->where('docker_port', $targetPort)
                ->where('runtime', 'docker')
                ->whereKeyNot($website['id'])
                ->where(fn ($q) => $q->whereNull('parent_id')->orWhere('parent_id', '!=', (string) $website['id']))
                ->value('domain');
            if ($owner !== null) {
                return response()->json([
                    'message' => "Port {$targetPort} is already used by {$owner}.",
                    'errors' => ['docker_target_port' => ["Port {$targetPort} is already used by {$owner}."]],
                ], 422);
            }
        } elseif ($runtime === 'docker' && (trim((string) ($validated['docker_image'] ?? '')) === '' || empty($validated['docker_container_port']))) {
            return response()->json([
                'message' => 'An image and the port the app listens on are required for the Docker runtime.',
                'errors' => ['docker_image' => ['An image and the port the app listens on are required for the Docker runtime.']],
            ], 422);
        }
        // Node/Python sites are created without a PHP version; keep whatever
        // they have instead of demanding one the sidebar does not even show.
        $phpVersion = $runtime === 'php'
            ? trim((string) $validated['php_version'])
            : (trim((string) ($validated['php_version'] ?? '')) ?: (string) ($website['php_version'] ?? ''));
        $availableVersions = $this->getPhpVersionsForWebsites();
        if ($runtime === 'php' && ! in_array($phpVersion, $availableVersions, true)) {
            return response()->json([
                'message' => 'The selected PHP version is not available on this server.',
                'errors' => ['php_version' => ['The selected PHP version is not available on this server.']],
            ], 422);
        }

        if ($runtime === 'node' && trim((string) ($validated['node_entry_file'] ?? '')) === '') {
            return response()->json([
                'message' => 'An entry file is required for the Node.js runtime.',
                'errors' => ['node_entry_file' => ['An entry file is required for the Node.js runtime.']],
            ], 422);
        }
        if ($runtime === 'python' && trim((string) ($validated['python_entry_file'] ?? '')) === '') {
            return response()->json([
                'message' => 'A WSGI entry module is required for the Python runtime.',
                'errors' => ['python_entry_file' => ['A WSGI entry module is required for the Python runtime.']],
            ], 422);
        }

        // Blank means the root path itself is the public document root.
        $startDirectory = trim((string) ($validated['start_directory'] ?? '')) === ''
            ? ''
            : $this->normalizeSiteDirectory((string) $validated['start_directory'], '');

        $affectedDomains = Website::query()
            ->whereKey((string) $website['id'])
            ->orWhere(function ($query) use ($website): void {
                $query->where('parent_id', (string) $website['id'])
                    ->whereIn('type', ['alis', 'alias']);
            })
            ->pluck('domain')
            ->all();

        DB::transaction(function () use ($website, $startDirectory, $phpVersion, $runtime, $validated, $dockerSource, $previousDockerSource): void {
            $runtimeSettings = [
                'start_directory' => $startDirectory,
                'php_version' => $phpVersion,
                'runtime' => $runtime,
                'updated_at' => now(),
            ];

            if ($runtime === 'node') {
                $runtimeSettings['node_entry_file'] = trim((string) ($validated['node_entry_file'] ?? '')) ?: null;
                $runtimeSettings['node_start_command'] = trim((string) ($validated['node_start_command'] ?? '')) ?: null;
                $runtimeSettings['node_version'] = trim((string) ($validated['node_version'] ?? '')) ?: null;
                if (empty($website['node_port'])) {
                    $runtimeSettings['node_port'] = app(\App\Services\Website\WebsiteService::class)->allocateNodePort();
                }
                if (empty($website['node_process_status']) || $website['node_process_status'] === 'stopped') {
                    $runtimeSettings['node_process_status'] = 'pending';
                }
            }

            if ($runtime === 'python') {
                $runtimeSettings['python_entry_file'] = trim((string) ($validated['python_entry_file'] ?? '')) ?: null;
                $runtimeSettings['python_start_command'] = trim((string) ($validated['python_start_command'] ?? '')) ?: null;
                $runtimeSettings['python_version'] = trim((string) ($validated['python_version'] ?? '')) ?: null;
                $runtimeSettings['python_workers'] = (int) ($validated['python_workers'] ?? Website::DEFAULT_PYTHON_WORKERS);
                $runtimeSettings['python_mode'] = $validated['python_mode'] ?? 'production';
                $runtimeSettings['python_timeout'] = (int) ($validated['python_timeout'] ?? Website::DEFAULT_PYTHON_TIMEOUT);
                if (empty($website['python_port'])) {
                    $runtimeSettings['python_port'] = app(\App\Services\Website\WebsiteService::class)->allocatePythonPort();
                }
                if (empty($website['python_process_status']) || $website['python_process_status'] === 'stopped') {
                    $runtimeSettings['python_process_status'] = 'pending';
                }
            }

            if ($runtime === 'docker' && $dockerSource === 'port') {
                $runtimeSettings['docker_source'] = 'port';
                $runtimeSettings['docker_stack'] = ($validated['docker_stack'] ?? '') ?: null;
                $runtimeSettings['docker_port'] = (int) $validated['docker_target_port'];
                // Nothing for the panel to start: the app is already running there.
                $runtimeSettings['docker_process_status'] = 'running';
                $runtimeSettings['docker_public'] = false;
            } elseif ($runtime === 'docker') {
                $runtimeSettings['docker_source'] = 'image';
                $runtimeSettings['docker_stack'] = null;
                $runtimeSettings['docker_image'] = trim((string) $validated['docker_image']);
                $runtimeSettings['docker_container_port'] = (int) $validated['docker_container_port'];
                $runtimeSettings['docker_mount_target'] = trim((string) ($validated['docker_mount_target'] ?? '')) ?: null;
                $runtimeSettings['docker_public'] = (bool) ($validated['docker_public'] ?? false);
                // A port that fronted a stack belongs to that stack; the site's own container gets a fresh one.
                if (empty($website['docker_port']) || $previousDockerSource === 'port') {
                    $runtimeSettings['docker_port'] = app(\App\Services\Website\WebsiteService::class)->allocateDockerPort();
                }
                if (empty($website['docker_process_status']) || $website['docker_process_status'] === 'stopped' || $previousDockerSource === 'port') {
                    $runtimeSettings['docker_process_status'] = 'pending';
                }
                // Through the model, so the encrypted cast applies; aliases never get a container.
                Website::query()->findOrFail($website['id'])->forceFill([
                    'docker_env' => array_values(array_map(static fn (array $env): array => [
                        'key' => (string) $env['key'],
                        'value' => (string) ($env['value'] ?? ''),
                    ], $validated['docker_env'] ?? [])),
                ])->saveQuietly();
            }

            Website::query()->whereKey($website['id'])->update($runtimeSettings);

            // Aliases share their parent's document root and PHP runtime.
            Website::query()
                ->where('parent_id', (string) $website['id'])
                ->whereIn('type', ['alis', 'alias'])
                ->update($runtimeSettings);
        });

        $gatewayReloaded = app(EdgeGatewayReloader::class)->reloadDomains($affectedDomains);

        // Apply the new settings right away instead of waiting for a manual restart.
        if ($runtime === 'python') {
            \App\Jobs\StartPythonProcessJob::dispatch((string) $website['id']);
        }
        if ($runtime === 'docker' && $dockerSource === 'image') {
            \App\Jobs\StartDockerSiteJob::dispatch((string) $website['id']);
        } elseif ($runtime === 'docker' && $previousRuntime === 'docker' && $previousDockerSource === 'image') {
            // Now fronting a stack: the site's own container would only hold a port.
            \App\Jobs\RemoveDockerSiteJob::dispatch(Website::query()->findOrFail($website['id'])->dockerContainerName());
        } elseif ($runtime !== 'docker' && $previousRuntime === 'docker') {
            \App\Jobs\RemoveDockerSiteJob::dispatch(Website::query()->findOrFail($website['id'])->dockerContainerName());
        }

        return response()->json([
            'success' => $gatewayReloaded,
            'message' => $gatewayReloaded
                ? match ($runtime) {
                    'python' => 'Website runtime settings saved. The Python app is restarting with them in the background.',
                    'docker' => $dockerSource === 'port'
                        ? 'Website runtime settings saved. The domain now opens the app on port '.(int) ($validated['docker_target_port'] ?? 0).'.'
                        : 'Website runtime settings saved. The container is being created in the background; pulling the image can take a few minutes.',
                    default => 'Website runtime settings updated and its cache refreshed successfully.',
                }
                : 'Website settings were saved, but its gateway cache could not be refreshed.',
            'cache_scope' => 'website',
            'domains' => $affectedDomains,
        ], $gatewayReloaded ? 200 : 502);
    }

    public function storeIpRule(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate([
            'rule_type' => ['required', 'string', 'in:ban,allow'],
            'ip_address' => ['required', 'string', 'max:45', 'ip'],
        ]);
        $ip = (string) filter_var(trim((string) $validated['ip_address']), FILTER_VALIDATE_IP);
        $type = (string) $validated['rule_type'];
        $oppositeType = $type === 'allow' ? 'ban' : 'allow';

        $hasOppositeRule = WebsiteIpRule::query()
            ->where('website_id', $id)
            ->where('rule_type', $oppositeType)
            ->where('ip_address', $ip)
            ->exists();
        if ($hasOppositeRule) {
            $oppositeLabel = $oppositeType === 'allow' ? 'whitelist' : 'ban';

            return response()->json([
                'message' => "This IP is already on the {$oppositeLabel} for this website. Remove it from there first.",
                'errors' => ['ip_address' => ["This IP is already on the {$oppositeLabel} for this website."]],
            ], 422);
        }

        $rule = WebsiteIpRule::query()->firstOrCreate(
            ['website_id' => $id, 'rule_type' => $type, 'ip_address' => $ip],
            ['id' => (string) str()->uuid(), 'created_by' => $request->user()?->id],
        );

        if ($rule->wasRecentlyCreated) {
            app(EdgeGatewayReloader::class)->reloadDomains([(string) $website['domain']]);
        }

        return response()->json([
            'success' => true,
            'message' => $rule->wasRecentlyCreated ? 'IP rule added successfully.' : 'This IP rule already exists.',
            'rule' => ['id' => (string) $rule->id, 'rule_type' => (string) $rule->rule_type, 'ip_address' => (string) $rule->ip_address, 'created_at' => $rule->created_at?->toIso8601String()],
        ]);
    }

    public function ipRules(string $token, string $id): Response
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        return Inertia::render('Websites/Whitelist', [
            'website' => $website,
            'rules' => WebsiteIpRule::query()
                ->where('website_id', $id)
                ->latest()
                ->get(['id', 'rule_type', 'ip_address', 'created_at'])
                ->map(fn (WebsiteIpRule $rule): array => [
                    'id' => (string) $rule->id,
                    'rule_type' => (string) $rule->rule_type,
                    'ip_address' => (string) $rule->ip_address,
                    'created_at' => $rule->created_at?->toIso8601String(),
                ])
                ->all(),
        ]);
    }

    public function destroyIpRule(Request $request, string $token, string $id, string $rule): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        WebsiteIpRule::query()->where('website_id', $id)->findOrFail($rule)->delete();

        app(EdgeGatewayReloader::class)->reloadDomains([(string) $website['domain']]);

        return response()->json(['success' => true, 'message' => 'IP rule removed successfully.']);
    }

    public function sslManager(string $token, string $id): RedirectResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);

        return redirect()->route('websites.manage', ['token' => $token, 'id' => $id]);
    }

    public function issueSsl(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $force = $request->boolean('force');
        $website = Website::query()->findOrFail($id);
        $website->forceFill(['enable_ssl' => true])->save();

        try {
            $result = $this->sslLifecycleService->ensureForWebsite($website->fresh(), $force);
        } catch (\Throwable $e) {
            $message = ($force ? 'SSL reinstall failed. ' : 'SSL issue failed. ').$e->getMessage();

            return $request->expectsJson()
                ? response()->json(['type' => 'error', 'message' => $message], 422)
                : back()->with('error', $message);
        }

        $childErrors = $this->cascadeSslToChildren($website, true);

        $action = $force ? 'reinstalled' : (! empty($result['renewed']) ? 'renewed' : (! empty($result['issued']) ? 'issued' : 'verified'));
        $message = "SSL certificate {$action} successfully.";
        if ($childErrors !== []) {
            $message .= ' Some child domains failed to follow: '.implode('; ', $childErrors);
        }

        return $request->expectsJson()
            ? response()->json(['type' => 'success', 'message' => $message, 'ssl' => $result])
            : back()->with('success', $message);
    }

    /** Backlog M5: the customer's own certificate instead of an issued one. */
    public function uploadSsl(Request $request, string $token, string $id): JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate([
            'certificate' => ['required', 'string', 'max:49152'],
            'private_key' => ['required', 'string', 'max:16384'],
            'chain' => ['nullable', 'string', 'max:16384'],
        ]);
        $website = Website::query()->findOrFail($id);
        $certificate = trim($validated['certificate'])."\n";
        if (trim((string) ($validated['chain'] ?? '')) !== '') {
            $certificate .= trim((string) $validated['chain'])."\n";
        }

        try {
            $result = $this->sslLifecycleService->installCustomForWebsite($website, $certificate, trim($validated['private_key'])."\n");
        } catch (\Throwable $e) {
            return response()->json(['type' => 'error', 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'type' => 'success',
            'message' => 'Your certificate is installed.',
            'ssl' => collect($result)->only(['status', 'custom', 'expires_at', 'names'])->all(),
        ]);
    }

    public function uninstallSsl(Request $request, string $token, string $id): JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $website = Website::query()->findOrFail($id);

        try {
            $this->sslLifecycleService->removeForWebsite($website);
        } catch (\Throwable $e) {
            return response()->json(['type' => 'error', 'message' => 'SSL uninstall failed. '.$e->getMessage()], 422);
        }

        // Aliases follow the parent onto HTTP, as with Disable SSL.
        $childErrors = $this->cascadeSslToChildren($website, false);
        $message = 'SSL certificate uninstalled. The site is now served over HTTP.';
        if ($childErrors !== []) {
            $message .= ' Some child domains failed to follow: '.implode('; ', $childErrors);
        }

        return response()->json(['type' => 'success', 'message' => $message]);
    }

    /**
     * Backlog M4: the certificate also covers *.<domain>, proved in DNS. On a
     * failure the site keeps its setting and its certificate.
     */
    public function updateSslWildcard(Request $request, string $token, string $id): JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $website = Website::query()->findOrFail($id);
        $enabled = (bool) $validated['enabled'];
        $domain = strtolower((string) $website->domain);

        if ($enabled && (str_starts_with($domain, 'www.') || filter_var($domain, FILTER_VALIDATE_IP) !== false
            || SslLifecycleService::isReservedSslDomain($domain) || $website->parent_id !== null)) {
            return response()->json(['type' => 'error', 'message' => "A wildcard certificate is only for a main domain, not for {$domain}."], 422);
        }
        if ((bool) $website->ssl_wildcard === $enabled && (bool) $website->enable_ssl) {
            return response()->json(['type' => 'success', 'enabled' => $enabled, 'message' => 'Nothing to change.']);
        }

        $before = ['enable_ssl' => (bool) $website->enable_ssl, 'ssl_wildcard' => (bool) $website->ssl_wildcard];
        try {
            $website->forceFill(['enable_ssl' => true, 'ssl_wildcard' => $enabled])->save();
            // Turning it off asks for a plain certificate now, instead of
            // keeping the wildcard until it is due.
            $result = $this->sslLifecycleService->ensureForWebsite($website->fresh(), ! $enabled);
        } catch (\Throwable $e) {
            $website->forceFill($before)->save();

            return response()->json(['type' => 'error', 'message' => 'Wildcard SSL failed. '.$e->getMessage()], 422);
        }

        return response()->json([
            'type' => 'success',
            'enabled' => $enabled,
            'message' => $enabled ? "The certificate now covers *.{$domain}." : 'The certificate no longer covers subdomains.',
            'ssl' => collect($result)->only(['status', 'wildcard', 'expires_at'])->all(),
        ]);
    }

    public function updateSslStatus(Request $request, string $token, string $id): JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $website = Website::query()->findOrFail($id);
        $originalStatus = (bool) $website->enable_ssl;
        $enabled = (bool) $validated['enabled'];

        try {
            $website->forceFill(['enable_ssl' => $enabled])->save();
            $this->sslLifecycleService->ensureForWebsite($website->fresh());
        } catch (\Throwable $e) {
            $website->forceFill(['enable_ssl' => $originalStatus])->save();

            return response()->json([
                'type' => 'error',
                'message' => 'SSL status update failed. '.$e->getMessage(),
            ], 422);
        }

        $childErrors = $this->cascadeSslToChildren($website, $enabled);

        $message = $enabled ? 'SSL enabled successfully.' : 'SSL disabled successfully.';
        if ($childErrors !== []) {
            $message .= ' Some child domains failed to follow: '.implode('; ', $childErrors);
        }

        return response()->json([
            'type' => 'success',
            'enabled' => $enabled,
            'message' => $message,
        ]);
    }

    /**
     * Apply the same SSL enable/disable state to every child (alias) domain
     * of $website, so toggling SSL on the main domain isn't left half-applied
     * across its subdomains. Returns a list of "<domain>: <error>" strings
     * for any child that failed; the parent's own SSL change already
     * succeeded by the time this runs, so a child failure is reported but
     * does not roll back the parent.
     *
     * @return array<int, string>
     */
    private function cascadeSslToChildren(Website $website, bool $enabled): array
    {
        $errors = [];
        $children = Website::query()->where('parent_id', $website->id)->get();
        foreach ($children as $child) {
            if ((bool) $child->enable_ssl === $enabled) {
                continue;
            }
            try {
                $child->forceFill(['enable_ssl' => $enabled])->save();
                $this->sslLifecycleService->ensureForWebsite($child->fresh());
            } catch (\Throwable $e) {
                $errors[] = "{$child->domain}: {$e->getMessage()}";
            }
        }

        return $errors;
    }

    public function clearProjectCache(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $respond = function (bool $success, string $message, int $status = 200) use ($request, $id): RedirectResponse|JsonResponse {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => $success,
                    'message' => $message,
                ], $status);
            }

            return redirect()
                ->route('websites.manage', $id)
                ->with($success ? 'success' : 'error', $message);
        };

        $website = $this->findAuthorizedWebsiteOrFail($id);
        $rootInspection = $this->inspectWebsiteApplication($website);
        $detectedApp = strtolower((string) ($rootInspection['detected_app'] ?? ''));
        if (! in_array($detectedApp, ['wordpress', 'laravel', 'codeigniter'], true)) {
            return $respond(false, 'Cache clear is only available for detected WordPress, Laravel, or CodeIgniter websites.', 422);
        }

        if ($detectedApp === 'wordpress') {
            $cachePath = rtrim((string) ($rootInspection['root_path'] ?? ''), '/').'/wp-content/cache';
            $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath((string) ($website['root_path'] ?? '')));
            try {
                if (is_dir($cachePath)) {
                    $this->filemanagerService->deletePath($siteOwner, $cachePath);
                }
                $this->filemanagerService->createDirectory($siteOwner, $cachePath);

                return $respond(true, 'WordPress cache cleared successfully.');
            } catch (\Throwable $e) {
                return $respond(false, 'WordPress cache clear failed: '.$e->getMessage(), 422);
            }
        }

        if ($detectedApp === 'codeigniter') {
            $projectPath = rtrim((string) ($rootInspection['root_path'] ?? ''), '/');
            $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($projectPath));
            $cachePath = is_file($projectPath.'/spark')
                ? $projectPath.'/writable/cache'
                : $projectPath.'/application/cache';

            if (! is_dir($cachePath)) {
                return $respond(true, 'CodeIgniter cache directory is already empty.');
            }

            try {
                $protectedNames = ['.', '..', 'index.html', '.htaccess', '.gitignore'];
                foreach (new \FilesystemIterator($cachePath, \FilesystemIterator::SKIP_DOTS) as $item) {
                    if (in_array($item->getFilename(), $protectedNames, true)) {
                        continue;
                    }
                    $this->filemanagerService->deletePath($siteOwner, $item->getPathname());
                }

                return $respond(true, 'CodeIgniter cache cleared successfully.');
            } catch (\Throwable $e) {
                return $respond(false, 'CodeIgniter cache clear failed: '.$e->getMessage(), 422);
            }
        }

        $rootPath = (string) ($rootInspection['root_path'] ?? $website['root_path'] ?? '');
        if ($rootPath === '') {
            return $respond(false, 'Website root path is missing or inaccessible.', 422);
        }
        $projectPath = rtrim($rootPath, '/');
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($rootPath));
        $primary = $this->runProjectArtisanCommand($projectPath, 'optimize:clear', $siteOwner, (string) ($website['php_version'] ?? ''));

        if ($primary['success']) {
            return $respond(true, 'Project cache cleared successfully (optimize:clear).');
        }

        $fallbackCommands = ['cache:clear', 'config:clear', 'route:clear', 'view:clear'];
        $fallbackResults = collect($fallbackCommands)
            ->map(fn (string $command): array => $this->runProjectArtisanCommand($projectPath, $command, $siteOwner, (string) ($website['php_version'] ?? '')))
            ->all();
        $successCount = collect($fallbackResults)->filter(fn (array $result): bool => (bool) ($result['success'] ?? false))->count();

        if ($successCount === count($fallbackCommands)) {
            return $respond(true, 'Project cache cleared successfully (fallback commands).');
        }

        if ($successCount > 0) {
            return $respond(false, 'Project cache clear partially completed. Check file permissions and Laravel CLI access.', 422);
        }

        $errorDetails = trim((string) ($primary['output'] ?? ''));
        if ($errorDetails !== '') {
            $errorDetails = substr(preg_replace('/\s+/', ' ', $errorDetails) ?? '', 0, 180);
        }
        $suffix = $errorDetails !== '' ? " Error: {$errorDetails}" : '';

        return $respond(false, 'Project cache clear failed.'.$suffix, 422);
    }

    public function localDevelopment(Request $request, string $token, string $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:trust,ignore_file_mode,open_permissions']]);
        // chmod 777 has no meaning where the OS has no Unix modes.
        abort_if($data['action'] === 'open_permissions' && ! app(\App\Support\Platform\PlatformCapabilities::class)->allows('file_permissions'), 404);
        $this->findAuthorizedWebsiteOrFail($id);
        $website = \App\Models\Website::query()->findOrFail($id);
        if (trim((string) $website->site_owner) === '') {
            return response()->json(['success' => false, 'message' => 'Website owner is unavailable.'], 422);
        }

        $result = app(\App\Services\Website\WebsiteGitService::class)->localDevelopment($website, $data['action']);
        if (! $result['success']) {
            return response()->json(['success' => false, 'message' => $result['message'] ?: 'The action failed.'], 422);
        }

        return response()->json([
            'success' => true,
            'message' => trim($result['message'].' '.implode(', ', $result['paths'])),
            'paths' => $result['paths'],
        ]);
    }

    public function fixProjectPermissions(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath((string) ($website['project_root'] ?? '')));
        $accountHome = $siteOwner !== '' ? PathService::siteHome($siteOwner) : '';

        if ($siteOwner === '' || $accountHome === '') {
            return response()->json(['success' => false, 'message' => 'Website owner is unavailable.'], 422);
        }

        try {
            // A project shipped as a plain zip/tar (rather than a git clone) often
            // drops Laravel's empty storage/bootstrap-cache directories entirely,
            // since they normally only survive in git via a per-directory
            // .gitignore placeholder. Recreate them before the recursive
            // chown/chmod below so they end up with correct ownership too —
            // otherwise the app keeps failing with errors like "Please provide
            // a valid cache path." even after permissions are "fixed".
            $envCreated = false;
            $keyGenerated = false;
            $vite = null;
            try {
                $inspection = $this->inspectWebsiteApplication($website);
                if ((string) ($inspection['detected_app'] ?? '') === 'laravel') {
                    $root = rtrim((string) ($inspection['root_path'] ?? ''), '/');
                    if ($root !== '') {
                        $this->filemanagerService->ensureLaravelStorageSkeleton($siteOwner, $root);
                        // A fresh clone/zip ships only .env.example; Laravel won't boot without .env.
                        $envCreated = $this->filemanagerService->ensureLaravelEnvFile($siteOwner, $root);
                        $keyGenerated = $this->filemanagerService->ensureLaravelAppKey($siteOwner, $root);
                        // Runs before the permission fix so public/build ends up with correct ownership.
                        $vite = app(ProjectDependencyService::class)->ensureViteAssets($siteOwner, $root, (string) ($website['php_version'] ?? ''));
                    }
                }
            } catch (\Throwable) {
                // Best-effort: the permission fix below still runs regardless.
            }

            $result = $this->filemanagerService->fixWebsitePermissions($siteOwner, $accountHome);
            if (! $result['success']) {
                return response()->json(['success' => false, 'message' => $result['output'] ?: 'Permission repair failed.'], 422);
            }

            $message = "Permissions fixed recursively from {$accountHome} for {$siteOwner}.";
            if ($envCreated) {
                $message .= ' .env was missing, so it was created from .env.example.';
            }
            if ($keyGenerated) {
                $message .= ' APP_KEY was empty, so a new one was generated.';
            }
            if ($vite['hot_removed'] ?? false) {
                $message .= ' Removed stale public/hot.';
            }
            if ($vite['built'] ?? false) {
                $message .= ' Vite build was missing, so assets were built.';
            } elseif (($vite['error'] ?? null) !== null) {
                $message .= ' Vite build was missing but building failed: '.mb_substr((string) $vite['error'], -500);
            }

            return response()->json(['success' => true, 'message' => $message]);
        } catch (\Throwable $error) {
            return response()->json(['success' => false, 'message' => 'Permission repair failed: '.$error->getMessage()], 422);
        }
    }

    public function connectProjectDatabase(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $inspection = $this->inspectWebsiteApplication($website);
        $target = $this->resolveProjectDatabaseConfig($inspection);
        if ($target === null) {
            return response()->json(['success' => false, 'message' => 'Laravel, WordPress, or CodeIgniter project was not detected.'], 422);
        }

        $root = rtrim((string) ($inspection['root_path'] ?? ''), '/');
        [$framework, $configPath] = $target;
        $validated = $request->validate(['database_id' => ['nullable', 'string']]);
        $databaseId = trim((string) ($validated['database_id'] ?? ''));

        // A row the panel found as a file in the website's root carries its
        // path instead of a record id, so there is nothing to look up.
        if (str_starts_with($databaseId, self::SQLITE_FILE_ID_PREFIX)) {
            $path = substr($databaseId, strlen(self::SQLITE_FILE_ID_PREFIX));
            $error = $this->sqliteFileError($website, $path, $framework);
            if ($error !== null) {
                return response()->json(['success' => false, 'message' => $error], 422);
            }
            $connection = ['engine' => DatabaseRequest::ENGINE_SQLITE, 'name' => $path, 'user' => '', 'password' => '', 'host' => '', 'port' => 0, 'label' => 'SQLite'];
        } else {
            $databaseQuery = DatabaseRequest::query()
                ->visibleTo($request->user())
                ->whereRaw('LOWER(domain) = ?', [strtolower((string) ($website['domain'] ?? ''))])
                ->where('status', 'active');
            $database = $databaseId !== ''
                ? (clone $databaseQuery)->whereKey($databaseId)->first()
                : (clone $databaseQuery)->latest()->first();
            if ($database === null) {
                return response()->json(['success' => false, 'message' => 'No active database is assigned to this website domain.'], 422);
            }
            $isPostgresql = $database->isPostgresql();
            if ($isPostgresql && $framework === 'wordpress') {
                return response()->json(['success' => false, 'message' => 'WordPress only runs on MySQL/MariaDB. Connect a MariaDB database instead.'], 422);
            }
            if ($database->isMongodb()) {
                return response()->json(['success' => false, 'message' => 'A MongoDB database cannot be written into a PHP framework\'s SQL configuration.'], 422);
            }
            $isSqlite = $database->isSqlite();
            if ($isSqlite && $framework === 'wordpress') {
                return response()->json(['success' => false, 'message' => 'WordPress only runs on MySQL/MariaDB. Connect a MariaDB database instead.'], 422);
            }
            if ($isSqlite && $database->sqliteFilePath() === '') {
                return response()->json(['success' => false, 'message' => 'The SQLite record has no file path.'], 422);
            }
            $connection = [
                'engine' => $isSqlite
                    ? DatabaseRequest::ENGINE_SQLITE
                    : ($isPostgresql ? DatabaseRequest::ENGINE_POSTGRESQL : DatabaseRequest::ENGINE_MARIADB),
                // A SQLite "name" is the path of its file, which is what the
                // framework's DB_DATABASE has to hold.
                'name' => $isSqlite ? $database->sqliteFilePath() : (string) $database->database_name,
                'user' => (string) $database->database_user,
                'password' => (string) $database->database_password,
                'host' => $isSqlite ? '' : (string) ($database->database_host ?: '127.0.0.1'),
                'port' => $isPostgresql ? (int) config('postgresql.port', 5432) : 3306,
                'label' => $isSqlite ? 'SQLite' : ($isPostgresql ? 'PostgreSQL' : 'MariaDB'),
            ];
        }

        $client = Http::acceptJson()->asJson()->timeout((int) config('dpanel.execution_api_timeout', 60));
        $apiToken = trim((string) config('dpanel.execution_api_token', ''));
        if ($apiToken !== '') {
            $client = $client->withToken($apiToken);
        }
        $response = $client->post(rtrim((string) config('dpanel.execution_api_base_url'), '/').'/api/v1/database-config', [
            'site_owner' => (string) ($website['site_owner'] ?? ''),
            'framework' => $framework,
            'config_path' => $configPath,
            'database_name' => $connection['name'],
            'database_user' => $connection['user'],
            'database_password' => $connection['password'],
            'database_host' => $connection['host'],
            // drust writes the matching driver (pgsql / Postgre / postgre or the MySQL ones).
            'engine' => $connection['engine'],
            'database_port' => $connection['port'],
        ]);
        $json = $response->json();
        if (! $response->successful() || ! ($json['success'] ?? false)) {
            return response()->json(['success' => false, 'message' => (string) ($json['message'] ?? 'Database configuration update failed.')], 422);
        }

        if ($framework === 'laravel') {
            $this->runProjectArtisanCommand($root, 'config:clear', (string) ($website['site_owner'] ?? ''), (string) ($website['php_version'] ?? ''));
        }
        $frameworkLabel = match ($framework) {
            'codeigniter3' => 'CodeIgniter 3',
            'codeigniter4' => 'CodeIgniter 4',
            default => ucfirst($framework),
        };

        return response()->json(['success' => true, 'message' => sprintf(
            '%s database connected successfully (%s: %s).',
            $frameworkLabel,
            $connection['label'],
            $connection['name'],
        )]);
    }

    /**
     * Why a .sqlite file found in the website's root cannot be connected, or
     * null when it can. drust checks the path again before writing, but the
     * panel refuses an unusable one with a message the user can act on.
     */
    private function sqliteFileError(array $website, string $path, string $framework): ?string
    {
        if ($framework === 'wordpress') {
            return 'WordPress only runs on MySQL/MariaDB. Connect a MariaDB database instead.';
        }
        $root = rtrim((string) ($website['root_path'] ?? ''), '/');
        if ($root === '' || ! str_starts_with($path, $root.'/') || str_contains($path, '..')
            || ! str_ends_with(strtolower($path), '.sqlite')) {
            return 'That SQLite file is not inside this website.';
        }
        try {
            if (! $this->filemanagerService->fileExists($path)) {
                return 'The SQLite file no longer exists at '.$path.'.';
            }
        } catch (\Throwable) {
            // Fall through: drust refuses a missing file when it writes.
        }

        return null;
    }

    /**
     * Framework variant and config file that hold the project's DB credentials.
     *
     * @return array{0:string,1:string}|null
     */
    private function resolveProjectDatabaseConfig(array $inspection): ?array
    {
        $framework = strtolower((string) ($inspection['detected_app'] ?? ''));
        $root = rtrim((string) ($inspection['root_path'] ?? ''), '/');
        if ($root === '' || ! in_array($framework, ['laravel', 'wordpress', 'codeigniter'], true)) {
            return null;
        }
        if ($framework === 'codeigniter') {
            $signals = (array) data_get($inspection, 'signals.codeigniter', []);
            $isCodeIgniter4 = in_array('spark', $signals, true) || in_array('app/Config/App.php', $signals, true);
            $framework = $isCodeIgniter4 ? 'codeigniter4' : 'codeigniter3';
        }

        return [$framework, match ($framework) {
            'laravel', 'codeigniter4' => $root.'/.env',
            'wordpress' => $root.'/wp-config.php',
            // CI3 projects that ship a root .env read DB credentials from it.
            'codeigniter3' => is_file($root.'/.env') ? $root.'/.env' : $root.'/application/config/database.php',
        }];
    }

    /**
     * Database name the project's config file currently points at, or null
     * when the project/config can't be read.
     */
    private function detectConnectedDatabaseName(array $website, array $inspection): ?string
    {
        $target = $this->resolveProjectDatabaseConfig($inspection);
        if ($target === null) {
            return null;
        }
        [$framework, $configPath] = $target;
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($configPath));

        try {
            $content = $this->filemanagerService->readTextFile($siteOwner, $configPath)['content'];
        } catch (\Throwable) {
            return null;
        }

        $pattern = match (true) {
            $framework === 'laravel' => '/^\s*DB_DATABASE\s*=\s*["\']?([^"\'\s#]*)/m',
            $framework === 'codeigniter4' => '/^\s*database\.default\.database\s*=\s*["\']?([^"\'\s#]*)/m',
            $framework === 'wordpress' => '/define\(\s*[\'"]DB_NAME[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]/',
            str_ends_with($configPath, '/.env') => '/^\s*(?:DB_DATABASE|DB_NAME|database\.default\.database)\s*=\s*["\']?([^"\'\s#]*)/m',
            default => '/\$db\[[\'"]default[\'"]\]\[[\'"]database[\'"]\]\s*=\s*[\'"]([^\'"]*)[\'"]/',
        };

        return preg_match($pattern, $content, $match) && $match[1] !== '' ? $match[1] : null;
    }

    /**
     * The id of the one database record a project's config points at, so the
     * panel marks exactly one row connected even when two records share a
     * name (for instance the same name on MariaDB and on PostgreSQL).
     */
    private function connectedDatabaseId(array $website, ?\App\Models\User $user, ?string $connectedName): ?string
    {
        if ($connectedName === null || trim($connectedName) === '') {
            return null;
        }
        // A SQLite project stores a file path; match it by the file itself.
        $isPath = str_contains($connectedName, '/');
        $fileName = $isPath ? basename($connectedName) : $connectedName;

        $candidates = DatabaseRequest::query()
            ->visibleTo($user)
            ->whereRaw('LOWER(domain) = ?', [strtolower((string) ($website['domain'] ?? ''))])
            ->where('status', 'active')
            ->latest()
            ->get();

        $match = $candidates->first(function (DatabaseRequest $database) use ($connectedName, $fileName, $isPath): bool {
            if ($database->isSqlite()) {
                $path = $database->sqliteFilePath();

                return $path !== '' && ($path === $connectedName || basename($path) === $fileName);
            }

            return ! $isPath && (string) $database->database_name === $connectedName;
        });
        if ($match !== null) {
            return $match->id;
        }
        // The project may point at a .sqlite file that has no record of its
        // own; that file is a row here too, so mark it connected.
        if (str_ends_with(strtolower($fileName), '.sqlite')) {
            foreach ($this->detectedSqliteFiles($website, $candidates) as $row) {
                $path = (string) $row['sqlite_path'];
                if ($path === $connectedName || basename($path) === $fileName) {
                    return (string) $row['id'];
                }
            }
        }

        return null;
    }

    public function installProjectDependencies(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate(['action' => ['required', 'string', 'in:composer_install,npm_install,npm_build']]);
        $inspection = $this->inspectWebsiteApplication($website);
        $root = rtrim((string) ($inspection['root_path'] ?? ''), '/');
        $manifest = $validated['action'] === 'composer_install' ? 'composer.json' : 'package.json';
        if ($root === '' || ! is_file($root.'/'.$manifest)) {
            return response()->json(['success' => false, 'message' => $manifest.' was not found in the detected project root.'], 422);
        }

        $result = app(ProjectDependencyService::class)->run((string) ($website['site_owner'] ?? ''), $root, $validated['action'], (string) ($website['php_version'] ?? ''));
        if (! $result['success']) {
            return response()->json(['success' => false, 'message' => $result['output'] !== '' ? $result['output'] : 'Dependency installation failed.'], 422);
        }
        $message = match ($validated['action']) {
            'composer_install' => 'Composer dependencies installed successfully.',
            'npm_build' => 'Frontend assets built successfully.',
            default => 'NPM dependencies installed and frontend assets built successfully.',
        };

        return response()->json(['success' => true, 'message' => $message]);
    }

    public function nodeProcessControl(Request $request, string $token, string $id): JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate(['action' => ['required', 'string', 'in:start,stop,restart,status']]);
        $website = Website::query()->findOrFail($id);

        try {
            $data = app(\App\Services\Website\NodeProcessService::class)->control($website, $validated['action']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => match ($validated['action']) {
                'start' => 'Node.js process started.',
                'stop' => 'Node.js process stopped.',
                'restart' => 'Node.js process restarted.',
                default => 'Node.js process status refreshed.',
            },
            'data' => $data,
            'node_process_status' => $website->fresh()->node_process_status,
        ]);
    }

    public function pythonProcessControl(Request $request, string $token, string $id): JsonResponse
    {
        $this->findAuthorizedWebsiteOrFail($id);
        $validated = $request->validate(['action' => ['required', 'string', 'in:start,stop,restart,status']]);
        $website = Website::query()->findOrFail($id);

        try {
            $data = app(\App\Services\Website\PythonProcessService::class)->control($website, $validated['action']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => match ($validated['action']) {
                'start' => 'Python process started.',
                'stop' => 'Python process stopped.',
                'restart' => 'Python process restarted.',
                default => 'Python process status refreshed.',
            },
            'data' => $data,
            'python_process_status' => $website->fresh()->python_process_status,
        ]);
    }

    public function updateProjectStorageLink(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $respond = function (bool $success, string $message, bool $linked, int $status = 200) use ($request, $id): RedirectResponse|JsonResponse {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => $success,
                    'message' => $message,
                    'linked' => $linked,
                ], $status);
            }

            return redirect()
                ->route('websites.manage', $id)
                ->with($success ? 'success' : 'error', $message);
        };

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:link,refresh,unlink'],
        ]);
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $inspection = $this->inspectWebsiteApplication($website);
        if (strtolower((string) ($inspection['detected_app'] ?? '')) !== 'laravel') {
            return $respond(false, 'Storage link is only available for detected Laravel websites.', false, 422);
        }

        $artisanPath = $this->resolveProjectArtisanPath((string) ($inspection['root_path'] ?? $website['root_path'] ?? ''));
        if ($artisanPath === null) {
            return $respond(false, 'Laravel artisan file not found for this website.', false, 422);
        }

        $projectPath = dirname($artisanPath);
        $publicStoragePath = $projectPath.'/public/storage';
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath((string) ($website['root_path'] ?? '')));
        $action = (string) $validated['action'];

        if (in_array($action, ['refresh', 'unlink'], true)) {
            $unlink = $this->runProjectArtisanCommand($projectPath, 'storage:unlink', $siteOwner, (string) ($website['php_version'] ?? ''));
            if (! $unlink['success'] && is_link($publicStoragePath)) {
                return $respond(false, 'Storage unlink failed: '.trim($unlink['output']), true, 422);
            }
        }

        if ($action === 'unlink') {
            $linked = is_link($publicStoragePath);

            return $respond(! $linked, $linked ? 'Storage link could not be removed.' : 'Storage link removed successfully.', $linked, $linked ? 422 : 200);
        }

        $link = $this->runProjectArtisanCommand($projectPath, 'storage:link', $siteOwner, (string) ($website['php_version'] ?? ''));
        $linked = is_link($publicStoragePath);
        if (! $link['success'] || ! $linked) {
            $details = trim((string) ($link['output'] ?? ''));
            $message = $action === 'refresh' ? 'Storage link refresh failed.' : 'Storage link creation failed.';

            return $respond(false, $details !== '' ? $message.' '.$details : $message, $linked, 422);
        }

        return $respond(true, $action === 'refresh' ? 'Storage link refreshed successfully.' : 'Storage link created successfully.', true);
    }

    public function runProjectMigration(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $respond = function (bool $success, string $message, string $output = '', int $status = 200) use ($request, $id): RedirectResponse|JsonResponse {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => $success,
                    'message' => $message,
                    'output' => $output,
                ], $status);
            }

            return redirect()
                ->route('websites.manage', $id)
                ->with($success ? 'success' : 'error', $message);
        };

        $website = $this->findAuthorizedWebsiteOrFail($id);
        $inspection = $this->inspectWebsiteApplication($website);
        if (strtolower((string) ($inspection['detected_app'] ?? '')) !== 'laravel') {
            return $respond(false, 'Migrations can only be run for detected Laravel websites.');
        }

        $projectPath = rtrim((string) ($inspection['root_path'] ?? $website['root_path'] ?? ''), '/');
        if ($projectPath === '') {
            return $respond(false, 'Laravel project root could not be resolved for this website.');
        }

        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath((string) ($website['root_path'] ?? '')));

        $result = $this->runProjectArtisanCommand($projectPath, 'migrate --force', $siteOwner, (string) ($website['php_version'] ?? ''));
        $output = trim((string) ($result['output'] ?? ''));
        if (! $result['success']) {
            return $respond(false, $output !== '' ? 'Migration failed: '.$output : 'Migration failed.', $output);
        }

        return $respond(true, 'Migrations ran successfully.', $output);
    }

    /** @param array<string, mixed> $website */
    private function inspectWebsiteApplication(array $website): array
    {
        $installationRoot = $this->wordpressInstallService->resolveInstallationRoot($website);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($installationRoot));
        $candidates = array_values(array_unique(array_filter([
            $installationRoot,
            (string) ($website['project_root'] ?? ''),
            (string) ($website['root_path'] ?? ''),
        ])));
        $fallback = null;

        foreach ($candidates as $candidate) {
            try {
                $inspection = $this->filemanagerService->inspectWebsiteApplication($siteOwner, $candidate);
            } catch (\Throwable $exception) {
                continue;
            }
            $fallback ??= $inspection;
            if (in_array((string) ($inspection['detected_app'] ?? ''), ['wordpress', 'laravel', 'codeigniter'], true)) {
                return $inspection;
            }
        }

        return $fallback ?? [
            'detected_app' => 'missing',
            'root_path' => $installationRoot,
        ];
    }

    /**
     * @return array<string, callable>
     */
    protected function websiteMutationDeps(Request $request): array
    {
        return [
            'buildCommand' => fn (array $payload): array => $this->buildCommand($payload),
            'applyWebsiteFilesystemIsolation' => function (string $siteOwner, string $projectRoot, string $rootPath): void {
                $this->applyWebsiteFilesystemIsolation($siteOwner, $projectRoot, $rootPath);
            },
            'ensureWebsiteFoldersExist' => function (Request $request, string $rootPath, string $projectRoot, string $context): RedirectResponse|JsonResponse|null {
                return $this->filemanagerService->ensureWebsiteFoldersExist($request, $rootPath, $projectRoot, $context);
            },
            'installSelectedApplication' => fn (string $installer, string $rootPath, string $domain, string $phpVersion, string $wordpressVersion = 'latest'): array => $this->installSelectedApplication($installer, $rootPath, $domain, $phpVersion, $wordpressVersion),
            'initializeWebsiteStarterFiles' => function (string $rootPath, string $domain, ?string $phpVersion = null): void {
                $this->initializeWebsiteStarterFiles($rootPath, $domain, $phpVersion);
            },
            'runIssueSslScript' => fn (string $domain, string $rootPath, bool $includeWwwAlias): array => $this->runIssueSslScript($domain, $rootPath, $includeWwwAlias),
            'readRequests' => fn (): array => $this->readRequests(),
            'writeRequests' => function (array $requests): void {
                $this->writeRequests($requests);
            },
            'detectRuntimeStatus' => fn (array $website): string => $this->detectRuntimeStatus($website),
            'defaultResellerId' => function () use ($request): ?int {
                $actor = $request->user();

                if (! $actor) {
                    return null;
                }
                if ($actor->hasRole('reseller')) {
                    return (int) $actor->id;
                }

                // A General User's site belongs to their reseller too.
                return $actor->hasAnyRole(['general', 'general_user']) && $actor->reseller_id
                    ? (int) $actor->reseller_id
                    : null;
            },
            'defaultOwnerUserId' => function () use ($request): ?int {
                $actor = $request->user();

                return $actor && $actor->hasAnyRole(['general', 'general_user']) ? (int) $actor->id : null;
            },
            'websiteModelToArray' => fn (Website $website): array => $this->websiteModelToArray($website),
        ];
    }

    /**
     * The website's active databases, shaped for the quick-actions panel on
     * the Manage page and in the file manager drawer.
     *
     * @return array<string, mixed>
     */
    private function websiteDatabaseConnection(array $website, ?\App\Models\User $user): array
    {
        $databaseRequests = DatabaseRequest::query()
            ->visibleTo($user)
            ->whereRaw('LOWER(domain) = ?', [strtolower((string) ($website['domain'] ?? ''))])
            ->where('status', 'active')
            ->latest()
            ->get();

        $rows = $databaseRequests->map(fn (DatabaseRequest $database): array => [
            'id' => $database->id,
            'database_name' => $database->database_name,
            'database_user' => $database->database_user,
            'engine' => in_array((string) $database->engine, [
                DatabaseRequest::ENGINE_POSTGRESQL,
                DatabaseRequest::ENGINE_MONGODB,
                DatabaseRequest::ENGINE_SQLITE,
            ], true) ? (string) $database->engine : DatabaseRequest::ENGINE_MARIADB,
            'sqlite_path' => $database->sqliteFilePath(),
            'detected' => false,
        ])->values()->all();
        $rows = array_merge($rows, $this->detectedSqliteFiles($website, $databaseRequests));
        $first = $databaseRequests->first();

        return [
            'available' => $rows !== [],
            'database_name' => $first?->database_name ?? ($rows[0]['database_name'] ?? null),
            // A file that is simply there is as usable as a synced record.
            'status' => $first?->status ?? ($rows === [] ? null : 'active'),
            'databases' => $rows,
        ];
    }

    /**
     * SQLite files that already sit in a website's root — a Laravel project
     * cloned with its database/database.sqlite, say — have no database
     * record, so the panel would list no row, and no Connect button, for the
     * very database the project runs on. They are surfaced as file-backed
     * rows whose id carries the path behind {@see self::SQLITE_FILE_ID_PREFIX}.
     *
     * @param  \Illuminate\Support\Collection<int, DatabaseRequest>  $records
     * @return list<array<string, mixed>>
     */
    private function detectedSqliteFiles(array $website, $records): array
    {
        $root = rtrim((string) ($website['root_path'] ?? ''), '/');
        if ($root === '') {
            return [];
        }
        $known = $records->map(fn (DatabaseRequest $database): string => $database->sqliteFilePath())
            ->filter()
            ->values()
            ->all();
        $found = [];
        // Laravel and CodeIgniter keep the file in database/; a project that
        // drops it in the root is still worth offering.
        foreach ([$root.'/database/*.sqlite', $root.'/*.sqlite'] as $pattern) {
            foreach ((array) @glob($pattern) as $path) {
                $path = (string) $path;
                if (isset($found[$path]) || in_array($path, $known, true) || ! @is_file($path)) {
                    continue;
                }
                $found[$path] = [
                    'id' => self::SQLITE_FILE_ID_PREFIX.$path,
                    'database_name' => basename($path),
                    'database_user' => '',
                    'engine' => DatabaseRequest::ENGINE_SQLITE,
                    'sqlite_path' => $path,
                    'detected' => true,
                ];
            }
        }

        return array_values($found);
    }

    /**
     * File manager for website root.
     */
    public function fileManager(Request $request, string $token, string $id): Response
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        $websiteRoot = $this->normalizeRootPath((string) ($website['root_path'] ?? ''), (string) ($website['domain'] ?? 'site'));
        $defaultPath = $scopeRoot !== ''
            ? $scopeRoot
            : $this->relativePathFromBase($basePath, $websiteRoot);
        $currentPath = $this->sanitizeRelativePath((string) $request->query('path', $defaultPath));
        $showHidden = $request->has('show_hidden')
            ? $request->boolean('show_hidden')
            : (bool) ($website['filemanager_show_hidden'] ?? false);
        try {
            $listing = $this->filemanagerService->browseDirectory($siteOwner, $basePath, $currentPath, $showHidden);
        } catch (\Throwable $exception) {
            if ($currentPath === $defaultPath) {
                throw $exception;
            }
            $listing = $this->filemanagerService->browseDirectory($siteOwner, $basePath, $defaultPath, $showHidden);
        }
        $currentPath = $listing['current_path'];
        $directory = $this->resolvePathInsideBase($basePath, $currentPath);
        $items = array_map(function (array $item): array {
            if (isset($item['modified_at']) && is_numeric($item['modified_at'])) {
                $item['modified_at'] = date('c', (int) $item['modified_at']);
            }

            return $item;
        }, $listing['items']);

        $selectedFilePath = $this->sanitizeRelativePath((string) ($request->query('file', $request->query('file_path', ''))));
        $selectedFile = $this->readSelectedFile($siteOwner, $basePath, $selectedFilePath, $request->boolean('full'));
        $directoryTree = $listing['directory_tree'];

        // The quick-actions drawer runs the same project actions as the Manage
        // page, so it gets the same inputs: rootInspection and
        // connectedDatabase share one inspection, deferred so opening the file
        // manager never waits on it.
        $inspection = null;
        $connectedName = false;

        return Inertia::render('FileManager/FileManager', [
            'website' => [
                'id' => $website['id'],
                'domain' => $website['domain'] ?? '',
                'root_path' => $website['root_path'] ?? '',
                'project_root' => $website['project_root'] ?? '',
                'enable_ssl' => (bool) ($website['enable_ssl'] ?? false),
                'site_owner' => $siteOwner,
            ],
            'canUseTerminal' => $request->user()->hasRole('admin') || $request->user()->hasAccess('use_terminal'),
            'basePath' => $basePath,
            'browseSites' => $this->websiteResolver->browsableSites($request->user(), $siteOwner),
            'rootFolder' => $scopeRoot,
            'currentPath' => $currentPath,
            'showHidden' => $showHidden,
            'openUploadTab' => $request->boolean('open_upload', false),
            'openEditorModal' => $request->boolean('open_editor', false),
            'openEditorPage' => $request->boolean('editor_page', false),
            'hasProjectArtisan' => $this->resolveProjectArtisanPath($directory) !== null,
            'directoryTree' => $directoryTree,
            'items' => $items,
            'selectedFile' => $selectedFile,
            'rootInspection' => Inertia::defer(function () use ($website, &$inspection) {
                return $inspection ??= $this->inspectWebsiteApplication($website);
            }, 'diagnostics'),
            'connectedDatabase' => Inertia::defer(function () use ($website, &$inspection, &$connectedName) {
                $inspection ??= $this->inspectWebsiteApplication($website);

                return $connectedName = $connectedName !== false ? $connectedName : $this->detectConnectedDatabaseName($website, $inspection);
            }, 'diagnostics'),
            'connectedDatabaseId' => Inertia::defer(function () use ($website, &$inspection, &$connectedName) {
                $inspection ??= $this->inspectWebsiteApplication($website);
                $connectedName = $connectedName !== false ? $connectedName : $this->detectConnectedDatabaseName($website, $inspection);

                return $this->connectedDatabaseId($website, request()->user(), $connectedName);
            }, 'diagnostics'),
            'databaseConnection' => $this->websiteDatabaseConnection($website, $request->user()),
        ]);
    }

    public function updateFileManagerSettings(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'show_hidden' => ['required', 'boolean'],
            'path' => ['nullable', 'string', 'max:1000'],
            'root' => ['nullable', 'string', 'max:1000'],
            'file_path' => ['nullable', 'string', 'max:1000'],
        ]);

        Website::query()
            ->where('id', $website['id'])
            ->update([
                'filemanager_show_hidden' => (bool) $validated['show_hidden'],
                'updated_at' => now(),
            ]);

        return redirect()->route(
            'websites.filemanager',
            $this->fileManagerRouteParams(
                $id,
                (string) ($validated['path'] ?? ''),
                (string) ($validated['root'] ?? ''),
                array_filter([
                    'file_path' => (string) ($validated['file_path'] ?? ''),
                ], fn ($value): bool => $value !== null && $value !== ''),
            ),
        );
    }

    public function createFolder(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:1000'],
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\\\\\\/:*?\"<>|]+$/'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $currentPath = $this->sanitizeRelativePath((string) ($validated['path'] ?? ''));
        $folderName = trim((string) $validated['name']);
        $targetRelative = $this->sanitizeRelativePath(trim($currentPath.'/'.$folderName, '/'));
        $targetPath = $this->resolvePathInsideBase($basePath, $targetRelative);

        if (is_dir($targetPath)) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Folder already exists.');
        }

        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        try {
            $this->filemanagerService->createDirectory($siteOwner, $targetPath);
        } catch (\Throwable $e) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to create folder. '.$e->getMessage());
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', 'Folder created.');
    }

    public function createFile(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'path' => ['nullable', 'string', 'max:1000'],
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\\\\\\/:*?\"<>|]+$/'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $currentPath = $this->sanitizeRelativePath((string) ($validated['path'] ?? ''));
        $fileName = trim((string) $validated['name']);
        $targetRelative = $this->sanitizeRelativePath(trim($currentPath.'/'.$fileName, '/'));
        $targetPath = $this->resolvePathInsideBase($basePath, $targetRelative);

        if (is_file($targetPath)) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'File already exists.');
        }

        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        try {
            $this->filemanagerService->writeTextFile($siteOwner, $targetPath, '');
        } catch (\Throwable $e) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to create file. '.$e->getMessage());
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot, ['file' => $targetRelative]))->with('success', 'File created.');
    }

    public function saveFile(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'file_path' => ['required', 'string', 'max:1500'],
            'content' => ['nullable', 'string'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $fileRelative = $this->sanitizeRelativePath((string) $validated['file_path']);
        $filePath = $this->resolvePathInsideBase($basePath, $fileRelative);

        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        try {
            $this->filemanagerService->writeTextFile(
                $siteOwner,
                $filePath,
                (string) ($validated['content'] ?? ''),
                true,
            );
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Failed to save file.', 'error' => $e->getMessage()], 422);
            }

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, '', $scopeRoot, ['file_path' => $fileRelative]))->with('error', 'Failed to save file. '.$e->getMessage());
        }

        $parent = dirname($fileRelative);
        $path = $parent === '.' ? '' : $parent;

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'File saved.',
                'file_path' => $fileRelative,
                'path' => $path,
                'scope_root' => $scopeRoot,
            ]);
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $path, $scopeRoot, ['file_path' => $fileRelative]))->with('success', 'File saved.');
    }

    public function changePermissions(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'item_path' => ['required', 'string', 'max:1500'],
            'current_path' => ['nullable', 'string', 'max:1500'],
            'permissions' => ['required', 'string', 'regex:/^[0-7]{3,4}$/'],
            'recursive' => ['nullable', 'boolean'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $itemRelative = $this->sanitizeRelativePath((string) $validated['item_path']);
        $itemPath = $this->resolvePathInsideBase($basePath, $itemRelative);
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));

        if (! file_exists($itemPath)) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Item not found.');
        }

        $recursive = (bool) ($validated['recursive'] ?? false);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        try {
            $this->filemanagerService->changePermissions(
                $siteOwner,
                $itemPath,
                (string) $validated['permissions'],
                $recursive && is_dir($itemPath)
            );
        } catch (\Throwable $e) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to change permissions. '.$e->getMessage());
        }

        $message = $recursive && is_dir($itemPath)
            ? 'Permissions updated recursively.'
            : 'Permissions updated.';

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', $message);
    }

    public function calculateFolderSize(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'item_path' => ['required', 'string', 'max:1500'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $itemRelative = $this->sanitizeRelativePath((string) $validated['item_path']);
        $itemPath = $this->resolvePathInsideBase($basePath, $itemRelative);

        if (! is_dir($itemPath)) {
            return response()->json(['message' => 'Folder not found.'], 404);
        }

        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        try {
            $size = $this->filemanagerService->calculateFolderSize($siteOwner, $itemPath);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Failed to calculate folder size. '.$e->getMessage()], 422);
        }

        return response()->json(['size' => $size]);
    }

    public function renameItem(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'item_path' => ['required', 'string', 'max:1500'],
            'current_path' => ['nullable', 'string', 'max:1500'],
            'new_name' => ['required', 'string', 'max:255', 'regex:/^[^\\\\\\/:*?\"<>|]+$/'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        $itemRelative = $this->sanitizeRelativePath((string) $validated['item_path']);
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));
        $itemPath = $this->resolvePathInsideBase($basePath, $itemRelative);

        $newName = $this->sanitizeFilename((string) $validated['new_name']);
        if ($newName === '') {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Invalid new name.'], 422);
            }

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Invalid new name.');
        }

        $parent = dirname($itemRelative);
        $parent = $parent === '.' ? '' : $parent;
        $targetRelative = $this->sanitizeRelativePath(trim($parent.'/'.$newName, '/'));
        $targetPath = $this->resolvePathInsideBase($basePath, $targetRelative);

        try {
            $this->filemanagerService->movePath($siteOwner, $itemPath, $targetPath);
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Failed to rename item. '.$e->getMessage()], 422);
            }

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to rename item. '.$e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Item renamed.', 'path' => $targetRelative]);
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', 'Item renamed.');
    }

    public function moveItems(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'item_path' => ['nullable', 'string', 'max:1500'],
            'item_paths' => ['nullable', 'array', 'min:1'],
            'item_paths.*' => ['required', 'string', 'max:1500'],
            'current_path' => ['nullable', 'string', 'max:1500'],
            'destination_path' => ['nullable', 'string', 'max:1500'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));
        $destinationPathRelative = $this->resolveDestinationRelative($basePath, $currentPath, (string) ($validated['destination_path'] ?? ''));
        if ($destinationPathRelative === null) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', "Destination must stay inside {$basePath}.");
        }

        $allItems = [];
        if (! empty($validated['item_path'])) {
            $allItems[] = $this->sanitizeRelativePath((string) $validated['item_path']);
        }
        foreach ((array) ($validated['item_paths'] ?? []) as $multiItem) {
            $allItems[] = $this->sanitizeRelativePath((string) $multiItem);
        }

        $allItems = array_values(array_unique(array_filter($allItems)));
        if (count($allItems) === 0) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'No item selected to move.');
        }

        $movedCount = 0;
        $sameDestinationCount = 0;
        $errors = [];

        foreach ($allItems as $itemRelative) {
            $itemPath = $this->resolvePathInsideBase($basePath, $itemRelative);
            $targetRelative = $this->sanitizeRelativePath(trim($destinationPathRelative.'/'.basename($itemRelative), '/'));
            if ($targetRelative === $itemRelative) {
                $sameDestinationCount++;

                continue;
            }

            if (str_starts_with($targetRelative.'/', $itemRelative.'/')) {
                $errors[] = "Cannot move folder into itself: {$itemRelative}";

                continue;
            }

            $targetPath = $this->resolvePathInsideBase($basePath, $targetRelative);
            try {
                $this->filemanagerService->movePath($siteOwner, $itemPath, $targetPath);
            } catch (\Throwable $e) {
                $errors[] = basename($itemRelative).': '.$e->getMessage();

                continue;
            }

            $movedCount++;
        }

        if ($movedCount === 0 && $sameDestinationCount > 0 && count($errors) === 0) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Selected item(s) are already in that folder.');
        }

        if ($movedCount === 0) {
            $details = implode(' | ', array_slice($errors, 0, 3));

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', $details !== '' ? "Move failed. {$details}" : 'Move failed.');
        }

        if (count($errors) > 0 || $sameDestinationCount > 0) {
            $parts = ["Moved {$movedCount} item(s)."];
            if ($sameDestinationCount > 0) {
                $parts[] = "{$sameDestinationCount} already in destination.";
            }
            if (count($errors) > 0) {
                $details = implode(' | ', array_slice($errors, 0, 2));
                $parts[] = 'Skipped: '.$details;
            }

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', implode(' ', $parts));
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', "Moved {$movedCount} item(s).");
    }

    public function copyItems(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'item_path' => ['nullable', 'string', 'max:1500'],
            'item_paths' => ['nullable', 'array', 'min:1'],
            'item_paths.*' => ['required', 'string', 'max:1500'],
            'current_path' => ['nullable', 'string', 'max:1500'],
            'destination_path' => ['nullable', 'string', 'max:1500'],
            'new_name' => ['nullable', 'string', 'max:255', 'regex:/^[^\\\\\\/:*?\"<>|]+$/'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));
        $destinationPathRelative = $this->resolveDestinationRelative($basePath, $currentPath, (string) ($validated['destination_path'] ?? ''));
        if ($destinationPathRelative === null) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', "Destination must stay inside {$basePath}.");
        }

        $allItems = [];
        if (! empty($validated['item_path'])) {
            $allItems[] = $this->sanitizeRelativePath((string) $validated['item_path']);
        }
        foreach ((array) ($validated['item_paths'] ?? []) as $multiItem) {
            $allItems[] = $this->sanitizeRelativePath((string) $multiItem);
        }

        $allItems = array_values(array_unique(array_filter($allItems)));
        if (count($allItems) === 0) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'No item selected to copy.');
        }

        // A new name only makes sense for a single selected item — copying
        // several items to the same name would just collide.
        $newName = count($allItems) === 1 ? $this->sanitizeFilename((string) ($validated['new_name'] ?? '')) : '';

        $copiedCount = 0;
        $errors = [];

        foreach ($allItems as $itemRelative) {
            $itemPath = $this->resolvePathInsideBase($basePath, $itemRelative);
            $targetName = $newName !== '' ? $newName : basename($itemRelative);
            $targetRelative = $this->sanitizeRelativePath(trim($destinationPathRelative.'/'.$targetName, '/'));
            if ($targetRelative === $itemRelative) {
                $errors[] = basename($itemRelative).': source and destination are the same';

                continue;
            }

            if (str_starts_with($targetRelative.'/', $itemRelative.'/')) {
                $errors[] = "Cannot copy folder into itself: {$itemRelative}";

                continue;
            }

            $targetPath = $this->resolvePathInsideBase($basePath, $targetRelative);
            try {
                $this->filemanagerService->copyPath($siteOwner, $itemPath, $targetPath);
            } catch (\Throwable $e) {
                $errors[] = basename($itemRelative).': '.$e->getMessage();

                continue;
            }

            $copiedCount++;
        }

        if ($copiedCount === 0) {
            $details = implode(' | ', array_slice($errors, 0, 3));

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', $details !== '' ? "Copy failed. {$details}" : 'Copy failed.');
        }

        if (count($errors) > 0) {
            $details = implode(' | ', array_slice($errors, 0, 2));

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', "Copied {$copiedCount} item(s). Skipped: {$details}");
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', "Copied {$copiedCount} item(s).");
    }

    public function downloadFile(Request $request, string $token, string $id): BinaryFileResponse|RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'file_path' => ['required', 'string', 'max:1500'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $fileRelative = $this->sanitizeRelativePath((string) $validated['file_path']);
        $filePath = $this->resolvePathInsideBase($basePath, $fileRelative);

        if (! is_file($filePath)) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, '', $scopeRoot))->with('error', 'File not found for download.');
        }

        if ($request->boolean('inline', false)) {
            // Served from the panel origin, so a site's HTML/SVG must never run
            // script here: sandbox the response and stop MIME sniffing.
            // PDFs are exempt: Chrome refuses to render a PDF under CSP sandbox.
            $headers = ['X-Content-Type-Options' => 'nosniff'];
            if (strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) !== 'pdf') {
                $headers['Content-Security-Policy'] = 'sandbox';
            }

            return response()->file($filePath, $headers);
        }

        return response()->download($filePath, basename($filePath));
    }

    public function zipSelected(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'current_path' => ['nullable', 'string', 'max:1500'],
            'item_paths' => ['required', 'array', 'min:1'],
            'item_paths.*' => ['required', 'string', 'max:1500'],
            'zip_name' => ['nullable', 'string', 'max:255'],
            'archive_format' => ['required', 'in:zip,tar,tar.gz'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));
        $itemPaths = collect((array) $validated['item_paths'])
            ->map(fn ($path) => $this->sanitizeRelativePath((string) $path))
            ->filter(fn (string $path) => $path !== '')
            ->values()
            ->all();

        if (count($itemPaths) === 0) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'No valid items selected for zip.');
        }

        $archiveFormat = (string) $validated['archive_format'];
        $archiveExtension = match ($archiveFormat) {
            'tar' => '.tar',
            'tar.gz' => '.tar.gz',
            default => '.zip',
        };
        $archiveNameInput = trim((string) ($validated['zip_name'] ?? ''));
        $archiveName = $this->sanitizeFilename($archiveNameInput !== '' ? $archiveNameInput : 'archive-'.now()->format('Ymd-His'));
        $archiveName = preg_replace('/\.(?:tar\.gz|zip|tar)$/i', '', $archiveName) ?? $archiveName;
        $archiveName .= $archiveExtension;

        $archiveRelative = $this->sanitizeRelativePath(trim($currentPath.'/'.$archiveName, '/'));
        $archivePath = $this->resolvePathInsideBase($basePath, $archiveRelative);

        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        try {
            $sourcePaths = array_map(
                fn (string $itemRelative): string => $this->resolvePathInsideBase($basePath, $itemRelative),
                $itemPaths
            );
            $this->filemanagerService->zipPaths($siteOwner, $sourcePaths, $archivePath, $archiveFormat);
            $this->filemanagerService->changePermissions($siteOwner, $archivePath, '644', false);
        } catch (\Throwable $e) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to create archive. '.$e->getMessage());
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', 'Archive created successfully.');
    }

    public function unzipItem(Request $request, string $token, string $id): RedirectResponse|JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'zip_path' => ['required', 'string', 'max:1500'],
            'current_path' => ['nullable', 'string', 'max:1500'],
            'destination_path' => ['nullable', 'string', 'max:1500'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        $zipRelative = $this->sanitizeRelativePath((string) $validated['zip_path']);
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));
        $zipPath = $this->resolvePathInsideBase($basePath, $zipRelative);
        // The extract modal sends the chosen folder; older clients only send
        // the folder being viewed. drust creates the folder when missing.
        $destinationRelative = $request->has('destination_path')
            ? $this->sanitizeRelativePath((string) ($validated['destination_path'] ?? ''))
            : $currentPath;
        $destinationPath = $this->resolvePathInsideBase($basePath, $destinationRelative);

        if (! preg_match('/\.(?:zip|tar|tar\.gz|tgz|gz)$/i', $zipPath)) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Supported archives are .zip, .tar, .tar.gz, .tgz, and .gz.'], 422);
            }

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Supported archives are .zip, .tar, .tar.gz, .tgz, and .gz.');
        }

        try {
            $this->filemanagerService->unzipFile($siteOwner, $zipPath, $destinationPath);
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Failed to extract archive. '.$e->getMessage()], 422);
            }

            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to extract archive. '.$e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Archive extracted successfully.']);
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', 'Archive extracted successfully.');
    }

    public function deleteItem(Request $request, string $token, string $id): RedirectResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);

        $validated = $request->validate([
            'item_path' => ['nullable', 'string', 'max:1500'],
            'item_paths' => ['nullable', 'array', 'min:1'],
            'item_paths.*' => ['required', 'string', 'max:1500'],
            'current_path' => ['nullable', 'string', 'max:1500'],
        ]);

        $scopeRoot = $this->sanitizeRelativePath((string) $request->query('root', ''));
        $basePath = $this->resolveFileManagerBasePath($website, $scopeRoot);
        $siteOwner = (string) ($website['site_owner'] ?? $this->extractSiteOwnerFromRootPath($basePath));
        $currentPath = $this->sanitizeRelativePath((string) ($validated['current_path'] ?? ''));
        $allItems = [];

        if (! empty($validated['item_path'])) {
            $allItems[] = $this->sanitizeRelativePath((string) $validated['item_path']);
        }

        foreach ((array) ($validated['item_paths'] ?? []) as $multiItem) {
            $allItems[] = $this->sanitizeRelativePath((string) $multiItem);
        }

        $allItems = array_values(array_unique(array_filter($allItems)));
        if (count($allItems) === 0) {
            return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'No item selected to delete.');
        }

        // Soft-delete: move (not zip) the selected items into a hidden .trash
        // folder in the account home, so an accidental delete isn't instantly
        // unrecoverable — cPanel-style, no database involved, no compression:
        // a moved folder keeps its full internal tree exactly as it was. Each
        // batch gets its own {site}_{timestamp} folder containing exactly one
        // readable subfolder named after the original directory (slashes
        // joined with "__", or the literal "_root") holding the item(s) — that
        // fixed shape is what lets FilemanagerTrashController tell "the
        // directory this came from" apart from "an actual trashed folder"
        // without a database, since both would otherwise look identical.
        $siteFolderName = basename(rtrim((string) ($website['root_path'] ?? ''), '/')) ?: (preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($website['domain'] ?? 'site')) ?: 'site');
        $batchFolder = $siteFolderName.'_'.now()->format('d_m_Y__H_i_s').'__'.random_int(100000, 999999);
        $originalDirectoryFolder = $currentPath !== '' ? str_replace('/', '__', $currentPath) : '_root';
        $trashContainer = $this->resolvePathInsideBase($basePath, '.trash/'.$batchFolder.'/'.$originalDirectoryFolder);

        foreach ($allItems as $itemRelative) {
            $itemPath = $this->resolvePathInsideBase($basePath, $itemRelative);
            $trashDestination = $trashContainer.'/'.basename($itemRelative);
            try {
                $this->filemanagerService->movePath($siteOwner, $itemPath, $trashDestination);
            } catch (\Throwable $e) {
                return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('error', 'Failed to move '.basename($itemRelative).' to trash. '.$e->getMessage());
            }
        }

        return redirect()->route('websites.filemanager', $this->fileManagerRouteParams($id, $currentPath, $scopeRoot))->with('success', 'Selected item(s) moved to trash.');
    }

    /**
     * Delete website request.
     */
    public function destroy(string $token, string $id): RedirectResponse
    {
        $requests = collect($this->readRequests());
        $existingRequest = $this->findAuthorizedWebsiteOrFail($id);
        $before = $requests->count();
        $filtered = $requests->reject(fn (array $item) => ($item['id'] ?? null) === $id)->values();

        if ($filtered->count() === $before) {
            return redirect()->route('websites.list')->with('error', 'Website request not found.');
        }

        $this->writeRequests($filtered->all());

        return redirect()->route('websites.list')->with('success', 'Website request deleted successfully.');
    }

    public function updateStatus(Request $request, string $token, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:enabled,disabled'],
        ]);

        $requests = collect($this->readRequests());
        $existingRequest = $this->findAuthorizedWebsiteOrFail($id);

        $targetStatus = $validated['status'] === 'disabled' ? 'disabled' : 'pending';

        $updated = $requests->map(function (array $item) use ($id, $targetStatus): array {
            if ((string) ($item['id'] ?? '') !== $id) {
                return $item;
            }

            $item['status'] = $targetStatus;
            $item['updated_at'] = now()->toIso8601String();

            return $item;
        })->values()->all();

        $this->writeRequests($updated);

        return redirect()->route('websites.list')->with('success', $validated['status'] === 'disabled'
            ? 'Website disabled successfully.'
            : 'Website enabled successfully.');
    }

    public function refreshRuntimeStatus(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->findAuthorizedWebsiteOrFail($id);
        $status = $this->detectRuntimeStatus($website);

        Website::query()->whereKey($id)->update([
            'status' => $status,
            'updated_at' => now(),
        ]);

        return response()->json([
            'type' => $status === 'live' ? 'success' : 'warning',
            'status' => $status,
            'message' => "Website check complete: status is {$status}.",
        ]);
    }

    /**
     * The site installer's argv for a payload.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    protected function buildCommand(array $payload): array
    {
        return [
            '/usr/local/bin/serverinstaller-site',
            'create',
            '--domain='.$payload['domain'],
            '--root='.$payload['root_path'],
            '--php='.$payload['php_version'],
            ...(! empty($payload['enable_ssl']) ? ['--ssl'] : []),
        ];
    }

    protected function normalizeStartDirectoryAlias(string $value): string
    {
        $value = trim(str_replace('\\', '/', $value));
        $value = preg_replace('/\s+/', ' ', $value) ?? '';
        if ($value === '') {
            return '';
        }

        return substr($value, 0, 255);
    }

    /**
     * @return RedirectResponse|JsonResponse|null
     */

    /**
     * Best-effort ownership and chmod isolation.
     * Only applies when running as root on Linux.
     */
    protected function applyWebsiteFilesystemIsolation(string $siteOwner, string $projectRoot, string $rootPath): void
    {
        if (! app(ProcessIdentity::class)->isRoot()) {
            return;
        }

        $homePath = rtrim($this->websiteBaseDirectory(), '/')."/{$siteOwner}";
        $projectRoot = trim(str_replace('\\', '/', $projectRoot));
        $rootPath = trim(str_replace('\\', '/', $rootPath));
        $publicRoot = $homePath.'/'.self::DEFAULT_SITE_DIR;
        if ($projectRoot === '' || ! str_starts_with($projectRoot, $homePath)) {
            $projectRoot = $homePath;
        }
        if ($rootPath === '' || ! str_starts_with($rootPath, $homePath.'/')) {
            $rootPath = $publicRoot;
        }

        $isolation = app(SiteOwnerIsolation::class);
        $isolation->apply($siteOwner, $homePath, $projectRoot, $publicRoot, $rootPath);

        // The recursive chown/chmod above targets $projectRoot, which for
        // some sites equals $homePath itself, clobbering the root:root 711
        // that bwrap's capability-stripped setup phase needs to traverse
        // into the home directory (e.g. to create .ssh).
        $isolation->lockHome($homePath);
    }

    protected function resolveProjectArtisanPath(string $rootPath): ?string
    {
        $normalized = rtrim($this->normalizeAbsolutePath($rootPath), '/');
        if ($normalized === '') {
            return null;
        }

        $parent = rtrim($this->normalizeAbsolutePath(dirname($normalized)), '/');
        $candidates = [
            $normalized.'/artisan',
            $parent !== '' && $parent !== '.' ? $parent.'/artisan' : '',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    protected function runProjectArtisanCommand(string $projectPath, string $artisanCommand, string $siteOwner = '', string $phpVersion = ''): array
    {
        $projectPath = rtrim($this->normalizeAbsolutePath($projectPath), '/');
        if ($projectPath === '' || trim($siteOwner) === '') {
            return [
                'success' => false,
                'output' => 'Invalid project path or website owner.',
                'exit_code' => 1,
            ];
        }

        return $this->filemanagerService->runArtisanCommand($siteOwner, $projectPath, $artisanCommand, $phpVersion);
    }

    protected function resolvePhpCliBinary(): string
    {
        $candidates = [
            defined('PHP_CLI_BINARY') ? (string) PHP_CLI_BINARY : '',
            trim((string) PHP_BINARY),
            PHP_BINDIR ? rtrim((string) PHP_BINDIR, '/').'/php' : '',
            '/usr/bin/php',
            '/usr/local/bin/php',
            '/usr/bin/php8.4',
            '/usr/bin/php8.3',
            '/usr/bin/php8.2',
            '/usr/bin/php8.1',
            '/usr/bin/php8.0',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }

            $basename = basename($candidate);
            if (str_starts_with($basename, 'php-fpm')) {
                continue;
            }

            if (str_contains($candidate, '/')) {
                if (is_executable($candidate)) {
                    return $candidate;
                }

                continue;
            }

            return $candidate;
        }

        return 'php';
    }

    /**
     * @return array{ran: bool, success: bool, output: string, exit_code: int}
     */
    protected function runIssueSslScript(string $domain, string $rootPath, bool $includeWwwAlias): array
    {
        $scriptCandidates = [
            base_path('scripts/issue-ssl.sh'),
            '/usr/local/bin/dpanel-issue-ssl.sh',
        ];

        $scriptPath = $this->resolveScriptPath($scriptCandidates);
        if ($scriptPath === '') {
            return ['ran' => false, 'success' => false, 'output' => 'issue-ssl script not found', 'exit_code' => 1];
        }

        $result = app(ScriptExecutionGateway::class)->execute($scriptPath, [
            $this->normalizeDomain($domain),
            $rootPath,
            $includeWwwAlias ? '1' : '0',
        ], [], true);
        $message = trim((string) ($result['output'] ?? ''));
        if (! ($result['success'] ?? false)) {
            Log::warning('SSL issue script failed', [
                'domain' => $domain,
                'root_path' => $rootPath,
                'include_www_alias' => $includeWwwAlias,
                'script' => $scriptPath,
                'exit_code' => (int) ($result['exit_code'] ?? 1),
                'output' => $message,
            ]);
        }

        return [
            'ran' => (bool) ($result['ran'] ?? true),
            'success' => (bool) ($result['success'] ?? false),
            'output' => $message,
            'exit_code' => (int) ($result['exit_code'] ?? 1),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function visibleRequestsForActor(?User $actor = null): Collection
    {
        $actor ??= request()->user();

        return collect($this->readRequests())
            ->filter(fn (array $website): bool => $this->actorCanAccessWebsite($website, $actor))
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $requests
     * @return array<int, array<string, mixed>>
     */
    protected function decorateWebsiteRecords(Collection $requests): array
    {
        $domains = $requests
            ->map(fn (array $item): string => strtolower(trim((string) ($item['domain'] ?? ''))))
            ->filter()
            ->unique()
            ->values();

        $certificatesByDomain = $domains->isNotEmpty()
            ? SslCertificate::query()
                ->whereIn('domain', $domains->all())
                ->orderBy('expires_at')
                ->get(['domain', 'status', 'expires_at'])
                ->keyBy(fn (SslCertificate $certificate): string => strtolower(trim($certificate->domain)))
            : collect();
        $managedDomainsByName = $domains->isNotEmpty()
            ? Domain::query()
                ->whereIn('name', $domains->all())
                ->get(['name', 'ssl_status', 'ssl_expires_at'])
                ->keyBy(fn (Domain $domain): string => strtolower(trim($domain->name)))
            : collect();

        $assignmentUserIds = $requests
            ->flatMap(fn (array $item): array => [
                (int) ($item['assigned_user_id'] ?? 0),
                (int) ($item['assigned_reseller_id'] ?? 0),
            ])
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $usersById = count($assignmentUserIds) > 0
            ? User::query()->whereIn('id', $assignmentUserIds)->get(['id', 'name', 'email'])->keyBy('id')
            : collect();

        return $requests
            ->map(function (array $item) use ($usersById, $certificatesByDomain, $managedDomainsByName): array {
                $item = $this->normalizeWebsiteRecord($item);
                $runtimeStatus = $this->detectRuntimeStatus($item);
                if ($runtimeStatus !== '') {
                    $item['status'] = $runtimeStatus;
                    if (! empty($item['id'])) {
                        Website::query()->whereKey((string) $item['id'])
                            ->where('status', '!=', $runtimeStatus)
                            ->update(['status' => $runtimeStatus, 'updated_at' => now()]);
                    }
                }
                $domain = (string) ($item['domain'] ?? '');
                $domainKey = strtolower(trim($domain));
                $certificate = $certificatesByDomain->get($domainKey);
                $managedDomain = $managedDomainsByName->get($domainKey);
                $expiresAt = $certificate?->expires_at ?? $managedDomain?->ssl_expires_at;

                $item['ssl_status'] = $certificate?->status
                    ?? $managedDomain?->ssl_status
                    ?? ($item['ssl_status'] ?? 'unknown');
                $item['ssl_expires_at'] = $expiresAt?->toIso8601String();
                $item['ssl_days_remaining'] = $expiresAt !== null
                    ? (int) now()->startOfDay()->diffInDays($expiresAt->copy()->startOfDay(), false)
                    : null;

                $assignedUserId = (int) ($item['assigned_user_id'] ?? 0);
                $assignedResellerId = (int) ($item['assigned_reseller_id'] ?? 0);
                $assignedUser = $assignedUserId > 0 ? $usersById->get($assignedUserId) : null;
                $assignedReseller = $assignedResellerId > 0 ? $usersById->get($assignedResellerId) : null;

                $item['assigned_user_id'] = $assignedUserId > 0 ? $assignedUserId : null;
                $item['assigned_reseller_id'] = $assignedResellerId > 0 ? $assignedResellerId : null;
                $item['assigned_user_name'] = $assignedUser?->name ?? null;
                $item['assigned_reseller_name'] = $assignedReseller?->name ?? null;
                $item['created_by_label'] = $assignedReseller?->name ?? $assignedUser?->name ?? 'Admin';

                return $item;
            })
            ->sortByDesc('created_at')
            ->values()
            ->all();
    }

    protected function isValidWebsiteRootPath(string $rootPath): bool
    {
        $homeBase = $this->websiteBaseDirectory();
        $normalized = $this->normalizeAbsolutePath($rootPath);
        if (! $this->pathStartsWith($normalized, $homeBase.'/')) {
            return false;
        }

        $suffix = trim(substr($normalized, strlen($homeBase.'/')), '/');
        if ($suffix === '') {
            return false;
        }

        $parts = array_values(array_filter(explode('/', $suffix), fn (string $part) => $part !== '' && $part !== '.' && $part !== '..'));
        $owner = (string) ($parts[0] ?? '');
        $siteDir = (string) ($parts[1] ?? '');

        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', strtolower($owner)) !== 1) {
            return false;
        }

        if ($siteDir === '' || preg_match('/^[A-Za-z0-9._-]+$/', $siteDir) !== 1) {
            return false;
        }

        return true;
    }

    /**
     * Create first-time starter files for newly created empty site root.
     */
    protected function initializeWebsiteStarterFiles(string $rootPath, string $domain, ?string $phpVersion = null): void
    {
        $rootPath = trim(str_replace('\\', '/', $rootPath));
        if ($rootPath === '') {
            return;
        }

        if (! is_dir($rootPath) && ! @mkdir($rootPath, 0755, true) && ! is_dir($rootPath)) {
            return;
        }

        $indexPhpPath = rtrim($rootPath, '/').'/index.php';
        $indexHtmlPath = rtrim($rootPath, '/').'/index.html';
        $existingPhp = is_file($indexPhpPath) ? (string) @file_get_contents($indexPhpPath) : '';
        $existingHtml = is_file($indexHtmlPath) ? (string) @file_get_contents($indexHtmlPath) : '';
        $managedStarter = str_contains($existingPhp, '@dpanel-starter')
            || str_contains($existingPhp, 'Starter page generated by ServerPanel')
            || str_contains($existingPhp, 'Managed by <strong>ServerPanel</strong>')
            || str_contains($existingHtml, 'Starter page generated by ServerPanel');

        $entries = array_values(array_filter(
            (array) @scandir($rootPath),
            fn (string $entry): bool => $entry !== '.' && $entry !== '..',
        ));
        if ($entries !== [] && ! $managedStarter) {
            return;
        }

        $template = @file_get_contents(resource_path('stubs/website/index.php'));
        if (! is_string($template) || ! str_contains($template, '@dpanel-starter')) {
            return;
        }

        $siteOwner = $this->extractSiteOwnerFromRootPath($rootPath);
        try {
            $this->filemanagerService->writeTextFile($siteOwner, $indexPhpPath, $template);
        } catch (\Throwable $e) {
            @file_put_contents($indexPhpPath, $template, LOCK_EX);
        }

        if ($existingHtml === '' || str_contains($existingHtml, 'Starter page generated by ServerPanel')) {
            try {
                if (is_file($indexHtmlPath)) {
                    $this->filemanagerService->deletePath($siteOwner, $indexHtmlPath);
                }
            } catch (\Throwable $e) {
                @unlink($indexHtmlPath);
            }
        }

        $legacyNote = rtrim($rootPath, '/').'/extra/first-site-note.txt';
        if (is_file($legacyNote) && str_contains((string) @file_get_contents($legacyNote), 'first website creation')) {
            try {
                $this->filemanagerService->deletePath($siteOwner, $legacyNote);
            } catch (\Throwable $e) {
                @unlink($legacyNote);
            }
            @rmdir(dirname($legacyNote));
        }
    }

    /**
     * @return array{attempted: bool, installed: bool, message: string}
     */
    protected function installSelectedApplication(string $installer, string $rootPath, string $domain, string $phpVersion, string $wordpressVersion = 'latest'): array
    {
        $normalized = strtolower(trim($installer));
        if ($normalized === '' || $normalized === 'none') {
            return [
                'attempted' => false,
                'installed' => false,
                'message' => '',
            ];
        }

        if ($normalized === 'wordpress') {
            return $this->installWordPressApplication($rootPath, $wordpressVersion);
        }

        return [
            'attempted' => true,
            'installed' => false,
            'message' => "Unsupported installer selected: {$normalized}.",
        ];
    }

    protected function hasWordPressFiles(string $rootPath): bool
    {
        $normalizedRootPath = rtrim(str_replace('\\', '/', trim($rootPath)), '/');
        if ($normalizedRootPath === '') {
            return false;
        }

        return is_file($normalizedRootPath.'/wp-includes/version.php')
            || is_file($normalizedRootPath.'/wp-config.php')
            || is_dir($normalizedRootPath.'/wp-admin');
    }

    /**
     * @return array{attempted: bool, installed: bool, message: string}
     */
    protected function installWordPressApplication(string $rootPath, string $wordpressVersion = 'latest'): array
    {
        $rootPath = trim(str_replace('\\', '/', $rootPath));
        $wordpressVersion = $this->normalizeWordPressVersion($wordpressVersion);
        $versionLabel = $wordpressVersion === 'latest' ? 'latest' : $wordpressVersion;
        if ($rootPath === '') {
            return [
                'attempted' => true,
                'installed' => false,
                'message' => 'WordPress install failed: empty website root path.',
            ];
        }

        if (! is_dir($rootPath) && ! @mkdir($rootPath, 0755, true) && ! is_dir($rootPath)) {
            return [
                'attempted' => true,
                'installed' => false,
                'message' => 'WordPress install failed: cannot create website root directory.',
            ];
        }

        $hasZipArchive = class_exists(ZipArchive::class);
        $hasPharData = class_exists(\PharData::class);
        if (! $hasZipArchive && ! $hasPharData) {
            return [
                'attempted' => true,
                'installed' => false,
                'message' => 'WordPress install failed: neither PHP zip nor phar extensions are available for package extraction.',
            ];
        }

        $tmpArchive = '';
        $packageUrl = '';
        $extractMethod = '';
        $tmpTar = '';

        $tempDir = $this->resolveTemporaryDirectory();

        if ($hasZipArchive) {
            $tmpArchive = $this->buildTemporaryFilePath($tempDir, 'wpzip_', '.zip');
            $packageUrl = $wordpressVersion === 'latest'
                ? 'https://wordpress.org/latest.zip'
                : 'https://wordpress.org/wordpress-'.$wordpressVersion.'.zip';
            $extractMethod = 'zip';
        } else {
            $tmpArchive = $this->buildTemporaryFilePath($tempDir, 'wp_targz_', '.tar.gz');
            $tmpTar = substr($tmpArchive, 0, -3);
            $packageUrl = $wordpressVersion === 'latest'
                ? 'https://wordpress.org/latest.tar.gz'
                : 'https://wordpress.org/wordpress-'.$wordpressVersion.'.tar.gz';
            $extractMethod = 'targz';
        }

        $tmpExtract = $this->buildTemporaryDirectoryPath($tempDir, 'wp_extract_');
        $downloaded = false;

        try {
            $downloaded = @copy($packageUrl, $tmpArchive);
            if (! $downloaded && function_exists('curl_init')) {
                $ch = @curl_init($packageUrl);
                if ($ch !== false) {
                    @curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    @curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                    @curl_setopt($ch, CURLOPT_TIMEOUT, 20);
                    @curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
                    $body = @curl_exec($ch);
                    $statusCode = (int) @curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    @curl_close($ch);
                    if (is_string($body) && $body !== '' && $statusCode >= 200 && $statusCode < 400) {
                        $downloaded = @file_put_contents($tmpArchive, $body) !== false;
                    }
                }
            }

            if (! $downloaded) {
                return [
                    'attempted' => true,
                    'installed' => false,
                    'message' => 'WordPress install failed: unable to download WordPress '.$versionLabel.' package from wordpress.org.',
                ];
            }

            if (! @mkdir($tmpExtract, 0755, true) && ! is_dir($tmpExtract)) {
                return [
                    'attempted' => true,
                    'installed' => false,
                    'message' => 'WordPress install failed: cannot create extraction directory.',
                ];
            }

            if ($extractMethod === 'zip') {
                $zip = new ZipArchive;
                if ($zip->open($tmpArchive) !== true) {
                    return [
                        'attempted' => true,
                        'installed' => false,
                        'message' => 'WordPress install failed: invalid downloaded WordPress '.$versionLabel.' zip package.',
                    ];
                }

                $extractOk = $zip->extractTo($tmpExtract);
                $zip->close();
                if (! $extractOk) {
                    return [
                        'attempted' => true,
                        'installed' => false,
                        'message' => 'WordPress install failed: cannot extract package.',
                    ];
                }
            } else {
                if ($tmpTar !== '' && is_file($tmpTar)) {
                    @unlink($tmpTar);
                }

                $archive = new \PharData($tmpArchive);
                $archive->decompress();
                $tarArchive = new \PharData($tmpTar);
                $tarArchive->extractTo($tmpExtract, null, true);
            }

            $sourceDir = $tmpExtract.'/wordpress';
            if (! is_dir($sourceDir)) {
                return [
                    'attempted' => true,
                    'installed' => false,
                    'message' => 'WordPress install failed: extracted wordpress directory not found.',
                ];
            }

            $copyResult = $this->copyDirectoryContentsRecursive($sourceDir, $rootPath);
            if (! $copyResult['success']) {
                return [
                    'attempted' => true,
                    'installed' => false,
                    'message' => 'WordPress install failed: '.$copyResult['message'],
                ];
            }

            return [
                'attempted' => true,
                'installed' => true,
                'message' => 'WordPress '.$versionLabel.' installed successfully.',
            ];
        } catch (\Throwable $e) {
            return [
                'attempted' => true,
                'installed' => false,
                'message' => 'WordPress install failed: '.$e->getMessage(),
            ];
        } finally {
            if ($tmpTar !== '' && is_file($tmpTar)) {
                @unlink($tmpTar);
            }
            if ($tmpArchive !== '' && is_file($tmpArchive)) {
                @unlink($tmpArchive);
            }
            if (is_dir($tmpExtract)) {
                $this->deleteDirectoryRecursive($tmpExtract);
            }
        }
    }

    protected function normalizeWordPressDatabasePrefix(string $prefix, string $domain = ''): string
    {
        $normalized = strtolower(trim($prefix));
        if ($normalized === '') {
            $normalized = (string) Str::of(explode('.', $this->normalizeDomain($domain))[0] ?? '')
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_')
                ->limit(20, '');
        }

        $normalized = preg_replace('/[^a-z0-9_]+/', '_', $normalized) ?? $normalized;
        $normalized = trim($normalized, '_');

        return $normalized !== '' ? substr($normalized, 0, 32) : 'wp';
    }

    /**
     * @return array<string, string>
     */
    protected function resolveWordPressDatabaseConfig(string $databasePrefix, string $domain, ?DatabaseRequest $existingDatabaseRequest = null): array
    {
        $base = $this->normalizeWordPressDatabasePrefix($databasePrefix, $domain);

        if ($existingDatabaseRequest !== null) {
            $storedName = trim((string) $existingDatabaseRequest->database_name);
            $storedUser = trim((string) $existingDatabaseRequest->database_user);
            $storedPassword = trim((string) $existingDatabaseRequest->database_password);
            $storedHost = trim((string) $existingDatabaseRequest->database_host);

            if ($storedName === '' || $storedUser === '' || $storedPassword === '') {
                $existingDatabaseRequest = null;
            } else {
                return [
                    'database_prefix' => $base,
                    'database_name' => $storedName,
                    'database_user' => $storedUser,
                    'database_password' => $storedPassword,
                    'database_host' => $storedHost !== '' ? $storedHost : (string) config('database.connections.mysql.host', config('database.connections.mariadb.host', '127.0.0.1')),
                    'database_port' => (string) config('database.connections.mysql.port', config('database.connections.mariadb.port', '3306')),
                    'charset' => (string) ($existingDatabaseRequest->charset ?: 'utf8mb4'),
                    'collation' => (string) ($existingDatabaseRequest->collation ?: 'utf8mb4_unicode_ci'),
                    'table_prefix' => $base.'_',
                ];
            }
        }

        return [
            'database_prefix' => $base,
            'database_name' => $this->makeWordPressDatabaseIdentifier($base, 'db'),
            'database_user' => $this->makeWordPressDatabaseIdentifier($base, 'user'),
            'database_password' => $this->generateWordPressDatabasePassword(),
            'database_host' => (string) config('database.connections.mysql.host', config('database.connections.mariadb.host', '127.0.0.1')),
            'database_port' => (string) config('database.connections.mysql.port', config('database.connections.mariadb.port', '3306')),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'table_prefix' => $base.'_',
        ];
    }

    protected function makeWordPressDatabaseIdentifier(string $prefix, string $suffix): string
    {
        $identifier = trim($prefix.'_'.$suffix, '_');
        $identifier = preg_replace('/[^A-Za-z0-9_]/', '_', $identifier) ?? $identifier;

        return substr($identifier, 0, 64);
    }

    protected function generateWordPressDatabasePassword(): string
    {
        try {
            return bin2hex(random_bytes(16)).'!A1';
        } catch (\Throwable $e) {
            return Str::random(24).'!A1';
        }
    }


    /**
     * @param  array<int, string>  $scriptCandidates
     */
    protected function resolveScriptPath(array $scriptCandidates): string
    {
        foreach ($scriptCandidates as $candidate) {
            if (trim((string) $candidate) !== '') {
                return (string) $candidate;
            }
        }

        return '';
    }



    /**
     * @param  array<string, string>  $databaseConfig
     * @return array{success: bool, message: string}
     */
    protected function writeWordPressConfig(string $rootPath, array $databaseConfig, string $tablePrefix): array
    {
        $normalizedRootPath = rtrim(str_replace('\\', '/', trim($rootPath)), '/');
        if ($normalizedRootPath === '') {
            return [
                'success' => false,
                'message' => 'WordPress config failed: empty website root path.',
            ];
        }

        $configPath = $normalizedRootPath.'/wp-config.php';
        $samplePath = $normalizedRootPath.'/wp-config-sample.php';
        $contents = is_file($configPath)
            ? @file_get_contents($configPath)
            : (is_file($samplePath) ? @file_get_contents($samplePath) : false);

        if (! is_string($contents) || trim($contents) === '') {
            return [
                'success' => false,
                'message' => 'WordPress config failed: wp-config-sample.php not found.',
            ];
        }

        $replacements = [
            'database_name_here' => (string) ($databaseConfig['database_name'] ?? ''),
            'username_here' => (string) ($databaseConfig['database_user'] ?? ''),
            'password_here' => (string) ($databaseConfig['database_password'] ?? ''),
        ];

        $updated = str_replace(array_keys($replacements), array_values($replacements), $contents);

        $updated = preg_replace(
            "/define\\(\\s*'DB_HOST'\\s*,\\s*'[^']*'\\s*\\);/",
            "define('DB_HOST', '".addslashes((string) ($databaseConfig['database_host'] ?? '127.0.0.1'))."');",
            $updated,
            1
        ) ?? $updated;

        $updated = preg_replace(
            '/\$table_prefix\s*=\s*\'[^\']*\';/',
            "\$table_prefix = '".addslashes($tablePrefix)."';",
            $updated,
            1
        ) ?? $updated;

        $saltKeys = [
            'AUTH_KEY',
            'SECURE_AUTH_KEY',
            'LOGGED_IN_KEY',
            'NONCE_KEY',
            'AUTH_SALT',
            'SECURE_AUTH_SALT',
            'LOGGED_IN_SALT',
            'NONCE_SALT',
        ];

        foreach ($saltKeys as $saltKey) {
            $saltValue = addslashes(Str::random(64));
            $updated = preg_replace(
                "/define\\(\\s*'".preg_quote($saltKey, '/')."'\\s*,\\s*'[^']*'\\s*\\);/",
                "define('{$saltKey}', '{$saltValue}');",
                $updated,
                1
            ) ?? $updated;
        }

        $written = @file_put_contents($configPath, $updated);
        if ($written === false) {
            return [
                'success' => false,
                'message' => 'WordPress config failed: unable to write wp-config.php.',
            ];
        }

        return [
            'success' => true,
            'message' => 'WordPress configuration updated successfully.',
        ];
    }

    protected function normalizeWordPressVersion(string $version): string
    {
        $normalized = strtolower(trim($version));
        if ($normalized === '' || $normalized === 'latest') {
            return 'latest';
        }

        if (preg_match('/^\d+\.\d+(?:\.\d+)?$/', $normalized) === 1) {
            return $normalized;
        }

        return 'latest';
    }

    /**
     * @return array<int, string>
     */
    protected function getWordPressVersionOptions(): array
    {
        try {
            return Cache::remember('wordpress.version.options', now()->addHours(6), function (): array {
                $url = 'https://api.wordpress.org/core/version-check/1.7/';
                $body = @file_get_contents(
                    $url,
                    false,
                    stream_context_create([
                        'http' => [
                            'timeout' => 6,
                        ],
                    ]),
                );

                if (! is_string($body) || trim($body) === '') {
                    $body = '';
                    if (function_exists('curl_init')) {
                        $ch = @curl_init($url);
                        if ($ch !== false) {
                            @curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                            @curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                            @curl_setopt($ch, CURLOPT_TIMEOUT, 10);
                            @curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
                            $responseBody = @curl_exec($ch);
                            $statusCode = (int) @curl_getinfo($ch, CURLINFO_HTTP_CODE);
                            @curl_close($ch);
                            if (is_string($responseBody) && $responseBody !== '' && $statusCode >= 200 && $statusCode < 400) {
                                $body = $responseBody;
                            }
                        }
                    }
                }

                $decoded = is_string($body) && $body !== '' ? json_decode($body, true) : null;
                if (! is_array($decoded)) {
                    return ['latest'];
                }

                $offers = $decoded['offers'] ?? null;
                if (! is_array($offers)) {
                    return ['latest'];
                }

                $versions = collect($offers)
                    ->map(function ($offer): string {
                        if (! is_array($offer)) {
                            return '';
                        }

                        return $this->normalizeWordPressVersion((string) ($offer['current'] ?? $offer['version'] ?? ''));
                    })
                    ->filter(fn (string $version): bool => $version !== '' && $version !== 'latest')
                    ->unique()
                    ->sort(fn (string $a, string $b): int => version_compare($b, $a))
                    ->take(15)
                    ->values()
                    ->all();

                return array_values(array_merge(['latest'], $versions));
            });
        } catch (\Throwable $e) {
            return ['latest'];
        }
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function copyDirectoryContentsRecursive(string $sourceDirectory, string $targetDirectory): array
    {
        if (! is_dir($sourceDirectory)) {
            return [
                'success' => false,
                'message' => 'Source directory does not exist.',
            ];
        }

        if (! is_dir($targetDirectory) && ! @mkdir($targetDirectory, 0755, true) && ! is_dir($targetDirectory)) {
            return [
                'success' => false,
                'message' => 'Cannot create target directory.',
            ];
        }

        $items = @scandir($sourceDirectory);
        if (! is_array($items)) {
            return [
                'success' => false,
                'message' => 'Cannot read source directory entries.',
            ];
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $sourcePath = $sourceDirectory.'/'.$item;
            $targetPath = $targetDirectory.'/'.$item;

            if (is_dir($sourcePath)) {
                $result = $this->copyDirectoryContentsRecursive($sourcePath, $targetPath);
                if (! $result['success']) {
                    return $result;
                }

                continue;
            }

            if (! @copy($sourcePath, $targetPath)) {
                return [
                    'success' => false,
                    'message' => "Cannot copy file: {$item}",
                ];
            }

            @chmod($targetPath, 0644);
        }

        return [
            'success' => true,
            'message' => 'Copied.',
        ];
    }

    /**
     * @param  array<string, mixed>  $website
     * @return array<string, int|float|string|null>
     */
    protected function safeBuildDynamicMetrics(array $website): array
    {
        try {
            return $this->buildDynamicMetrics($website);
        } catch (\Throwable $e) {
            return [
                'connections_current' => 0,
                'jobs_pending' => 0,
                'databases_count' => 0,
                'disk_used_mb' => 0,
                'disk_limit_mb' => 102400,
                'cpu_usage_percent' => 0,
                'ram_usage_mb' => 0,
                'file_count' => 0,
                'last_modified_at' => null,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $website
     * @return array<string, mixed>
     */
    protected function inspectWebsiteSslStatus(array $website): array
    {
        $checkedAt = now()->toIso8601String();
        $domain = $this->normalizeDomain((string) ($website['domain'] ?? ''));
        if ($domain === '') {
            return [
                'status' => 'unknown',
                'message' => 'Domain is missing.',
                'checked_at' => $checkedAt,
                'domain' => '',
                'valid_from' => null,
                'valid_to' => null,
                'days_remaining' => null,
                'subject_cn' => null,
                'issuer_cn' => null,
            ];
        }

        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => true,
                'peer_name' => $domain,
            ],
        ]);

        // Ask the local gateway first (SNI = domain): it shows what this server
        // actually serves, without depending on DNS or NAT hairpinning. Fall
        // back to the public address when the gateway is not local.
        $errno = 0;
        $errstr = '';
        $client = @stream_socket_client(
            'ssl://127.0.0.1:443',
            $errno,
            $errstr,
            3,
            STREAM_CLIENT_CONNECT,
            $context,
        );
        if (! is_resource($client)) {
            $client = @stream_socket_client(
                "ssl://{$domain}:443",
                $errno,
                $errstr,
                8,
                STREAM_CLIENT_CONNECT,
                $context,
            );
        }

        if (! is_resource($client)) {
            return [
                'status' => 'unreachable',
                'message' => trim($errstr) !== '' ? trim($errstr) : "Unable to connect to {$domain}:443.",
                'checked_at' => $checkedAt,
                'domain' => $domain,
                'valid_from' => null,
                'valid_to' => null,
                'days_remaining' => null,
                'subject_cn' => null,
                'issuer_cn' => null,
            ];
        }

        $params = stream_context_get_params($client);
        @fclose($client);

        $certificate = $params['options']['ssl']['peer_certificate'] ?? null;
        if ($certificate === null) {
            return [
                'status' => 'invalid',
                'message' => 'No certificate was presented by the server.',
                'checked_at' => $checkedAt,
                'domain' => $domain,
                'valid_from' => null,
                'valid_to' => null,
                'days_remaining' => null,
                'subject_cn' => null,
                'issuer_cn' => null,
            ];
        }

        if (! function_exists('openssl_x509_parse')) {
            return [
                'status' => 'unknown',
                'message' => 'Certificate found, but OpenSSL parsing is unavailable in PHP.',
                'checked_at' => $checkedAt,
                'domain' => $domain,
                'valid_from' => null,
                'valid_to' => null,
                'days_remaining' => null,
                'subject_cn' => null,
                'issuer_cn' => null,
            ];
        }

        $parsed = @openssl_x509_parse($certificate);
        if (! is_array($parsed)) {
            return [
                'status' => 'invalid',
                'message' => 'Certificate was presented but parsing failed.',
                'checked_at' => $checkedAt,
                'domain' => $domain,
                'valid_from' => null,
                'valid_to' => null,
                'days_remaining' => null,
                'subject_cn' => null,
                'issuer_cn' => null,
            ];
        }

        $validFromTs = isset($parsed['validFrom_time_t']) ? (int) $parsed['validFrom_time_t'] : null;
        $validToTs = isset($parsed['validTo_time_t']) ? (int) $parsed['validTo_time_t'] : null;
        $subjectCn = isset($parsed['subject']['CN']) ? (string) $parsed['subject']['CN'] : null;
        $issuerCn = isset($parsed['issuer']['CN']) ? (string) $parsed['issuer']['CN'] : null;
        $nowTs = now()->timestamp;
        $isValidNow = $validFromTs !== null && $validToTs !== null && $nowTs >= $validFromTs && $nowTs <= $validToTs;
        $daysRemaining = $validToTs !== null ? (int) floor(($validToTs - $nowTs) / 86400) : null;

        $status = 'valid';
        $message = 'SSL certificate is active and valid.';
        if (! $isValidNow) {
            if ($validToTs !== null && $validToTs < $nowTs) {
                $status = 'expired';
                $message = 'SSL certificate has expired.';
            } else {
                $status = 'invalid';
                $message = 'SSL certificate is present but not currently valid.';
            }
        }

        return [
            'status' => $status,
            'message' => $message,
            'checked_at' => $checkedAt,
            'domain' => $domain,
            'valid_from' => $validFromTs !== null ? Carbon::createFromTimestamp($validFromTs)->toIso8601String() : null,
            'valid_to' => $validToTs !== null ? Carbon::createFromTimestamp($validToTs)->toIso8601String() : null,
            'days_remaining' => $daysRemaining,
            'subject_cn' => $subjectCn,
            'issuer_cn' => $issuerCn,
        ];
    }

    protected function autoRenewWebsiteSslIfNeeded(array $website, ?array $status = null): ?string
    {
        if (! (bool) config('dpanel.ssl_auto_renew_enabled', true)) {
            return null;
        }

        $domain = $this->normalizeDomain((string) ($website['domain'] ?? ''));
        $rootPath = (string) ($website['root_path'] ?? '');
        if ($domain === '' || $rootPath === '') {
            return null;
        }

        $status ??= $this->inspectWebsiteSslStatus($website);
        $daysRemaining = isset($status['days_remaining']) ? (int) $status['days_remaining'] : null;
        $isExpired = (string) ($status['status'] ?? '') === 'expired';
        $renewThreshold = max(0, (int) config('dpanel.ssl_auto_renew_days', 30));

        if (! $isExpired && ($daysRemaining === null || $daysRemaining > $renewThreshold)) {
            return null;
        }

        $cooldownHours = max(1, (int) config('dpanel.ssl_auto_renew_cooldown_hours', 12));
        $cacheKey = 'website-ssl-auto-renew:'.sha1($domain.'|'.$rootPath);
        if (Cache::has($cacheKey)) {
            return null;
        }

        Cache::put($cacheKey, true, now()->addHours($cooldownHours));

        if (! is_dir($rootPath)) {
            return 'SSL auto-renew skipped because the website root path is missing.';
        }

        // www.<domain> is its own alias with its own certificate.
        $result = $this->runIssueSslScript($domain, $rootPath, false);
        if (! $result['ran']) {
            return 'SSL auto-renew script is not available on this server.';
        }

        if (! $result['success']) {
            $details = trim((string) ($result['output'] ?? ''));

            return $details !== ''
                ? 'SSL auto-renew failed: '.$details
                : 'SSL auto-renew failed.';
        }

        return 'SSL auto-renew completed successfully.';
    }

    /**
     * @param  array<string, mixed>  $website
     * @return array<string, int|float|string|null>
     */
    protected function buildDynamicMetrics(array $website): array
    {
        $basePath = $this->normalizeAbsolutePath((string) ($website['root_path'] ?? ''));
        $filesystem = $this->scanWebsiteFilesystemStats($basePath);
        $domain = $this->normalizeDomain((string) ($website['domain'] ?? ''));

        $cronJobs = $this->countWebsiteCronJobs((string) ($website['id'] ?? ''));
        $databases = $this->countWebsiteDatabases($domain);
        $diskUsedMb = (int) floor(($filesystem['size_bytes'] / 1024 / 1024) * 100) / 100;

        return [
            'connections_current' => $this->countActiveConnections($domain),
            'jobs_pending' => $cronJobs,
            'databases_count' => $databases,
            'disk_used_mb' => $diskUsedMb,
            'disk_limit_mb' => 102400,
            'cpu_usage_percent' => $this->currentCpuUsagePercent(),
            'ram_usage_mb' => $this->currentRamUsageMb(),
            'file_count' => $filesystem['file_count'],
            'last_modified_at' => $filesystem['last_modified_at'],
        ];
    }

    protected function resolveTemporaryDirectory(): string
    {
        $candidates = [
            sys_get_temp_dir(),
            storage_path('app/tmp'),
            storage_path('framework/tmp'),
            storage_path('app'),
        ];

        foreach ($candidates as $candidate) {
            $candidate = rtrim(str_replace('\\', '/', trim((string) $candidate)), '/');
            if ($candidate === '') {
                continue;
            }

            if (! is_dir($candidate) && ! @mkdir($candidate, 0775, true) && ! is_dir($candidate)) {
                continue;
            }

            if (! is_writable($candidate)) {
                @chmod($candidate, 0775);
            }

            if (is_writable($candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException('WordPress install failed: no writable temporary directory is available.');
    }

    protected function buildTemporaryFilePath(string $directory, string $prefix, string $suffix): string
    {
        $directory = rtrim(str_replace('\\', '/', $directory), '/');
        $prefix = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $prefix) ?: 'tmp_';

        return $directory.'/'.$prefix.bin2hex(random_bytes(8)).$suffix;
    }

    protected function buildTemporaryDirectoryPath(string $directory, string $prefix): string
    {
        return $this->buildTemporaryFilePath($directory, $prefix, '');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function readRequests(): array
    {
        return Website::query()
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Website $website): array => $this->websiteModelToArray($website))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $requests
     */
    protected function writeRequests(array $requests): void
    {
        $this->persistRequestsToDatabase($requests);
    }

    /**
     * @param  array<int, array<string, mixed>>  $requests
     */
    protected function persistRequestsToDatabase(array $requests): void
    {
        $websiteColumns = array_flip(DB::getSchemaBuilder()->getColumnListing('websites'));

        $rows = collect($requests)
            ->filter(fn ($row): bool => is_array($row))
            ->map(function (array $row) use ($websiteColumns): array {
                $id = trim((string) ($row['id'] ?? ''));
                if ($id === '') {
                    $id = (string) str()->uuid();
                }

                $domain = $this->normalizeDomain((string) ($row['domain'] ?? ''));
                $startDirectory = $this->normalizeStartDirectoryAlias((string) ($row['start_directory']));
                $rootPath = $domain !== ''
                    ? $this->normalizeRootPath((string) ($row['root_path'] ?? ''), $domain)
                    : '';
                $projectRoot = $domain !== ''
                    ? $this->deriveProjectRootPath($rootPath, $domain)
                    : $this->normalizeAbsolutePath((string) ($row['project_root'] ?? ''));
                $siteOwner = $rootPath !== ''
                    ? $this->extractSiteOwnerFromRootPath($projectRoot !== '' ? $projectRoot : $rootPath)
                    : (isset($row['site_owner']) ? (string) $row['site_owner'] : null);
                $createdAt = $this->normalizeDatabaseDatetime((string) ($row['created_at'] ?? ''));
                $updatedAt = $this->normalizeDatabaseDatetime((string) ($row['updated_at'] ?? ''), $createdAt);

                return array_intersect_key([
                    'id' => $id,
                    'domain' => $domain,
                    'start_directory' => $startDirectory,
                    'root_path' => $rootPath,
                    'project_root' => $projectRoot,
                    'site_owner' => $siteOwner,
                    'php_version' => (string) ($row['php_version'] ?? ''),
                    'wordpress_db_prefix' => $this->normalizeWordPressDatabasePrefix((string) ($row['wordpress_db_prefix'] ?? ''), $domain),
                    'enable_ssl' => (bool) ($row['enable_ssl'] ?? false),
                    'filemanager_show_hidden' => (bool) ($row['filemanager_show_hidden'] ?? false),
                    'assigned_user_id' => isset($row['assigned_user_id']) && $row['assigned_user_id'] !== '' ? (int) $row['assigned_user_id'] : null,
                    'assigned_reseller_id' => isset($row['assigned_reseller_id']) && $row['assigned_reseller_id'] !== '' ? (int) $row['assigned_reseller_id'] : null,
                    'status' => (string) ($row['status'] ?? 'pending'),
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ], $websiteColumns);
            })
            ->filter(fn (array $row): bool => trim($row['domain']) !== '')
            ->reverse()
            ->unique(fn (array $row): string => strtolower(trim((string) $row['domain'])))
            ->reverse()
            ->values();

        DB::transaction(function () use ($rows, $websiteColumns): void {
            if ($rows->isEmpty()) {
                Website::query()->delete();

                return;
            }

            Website::query()->upsert(
                $rows->all(),
                ['id'],
                array_values(array_filter([
                    'domain',
                    'start_directory',
                    'root_path',
                    'site_owner',
                    'php_version',
                    'wordpress_db_prefix',
                    'enable_ssl',
                    'filemanager_show_hidden',
                    'assigned_user_id',
                    'assigned_reseller_id',
                    'status',
                    'created_at',
                    'updated_at',
                ], fn (string $column): bool => isset($websiteColumns[$column]))),
            );

            $ids = $rows->pluck('id')->all();
            Website::query()->whereNotIn('id', $ids)->delete();
        });
    }

    /**
     * @return array<string,mixed>
     */
    protected function websiteModelToArray(Website $website): array
    {
        $domain = $this->normalizeDomain((string) ($website->domain ?? ''));
        $rootPath = $domain !== ''
            ? $this->normalizeRootPath((string) ($website->root_path ?? ''), $domain)
            : '';
        $projectRoot = $domain !== ''
            ? $this->deriveProjectRootPath($rootPath, $domain)
            : $this->normalizeAbsolutePath((string) ($website->project_root ?? ''));
        $siteOwner = $rootPath !== ''
            ? $this->extractSiteOwnerFromRootPath($projectRoot !== '' ? $projectRoot : $rootPath)
            : ($website->site_owner !== null ? (string) $website->site_owner : null);
        $storedStatus = (string) ($website->status ?? 'pending');
        $isAlias = in_array(strtolower((string) ($website->type ?? '')), ['alis', 'alias'], true);
        $status = $isAlias
            ? 'live'
            : $this->detectRuntimeStatus([
                'domain' => $domain,
                'root_path' => $rootPath,
                'status' => $storedStatus,
            ]);
        if ($website->exists && $status !== $storedStatus) {
            try {
                $website->forceFill(['status' => $status])->saveQuietly();
            } catch (\Throwable $e) {
                // Keep response non-blocking if status sync fails.
            }
        }

        return [
            'id' => (string) $website->id,
            'domain' => $domain,
            'type' => (string) ($website->type ?? 'primary'),
            'parent_id' => $website->parent_id !== null ? (string) $website->parent_id : null,
            'start_directory' => $this->normalizeStartDirectoryAlias((string) ($website->start_directory ?? 'public')),
            'root_path' => $rootPath,
            'project_root' => $projectRoot,
            'site_owner' => $siteOwner,
            'php_version' => (string) ($website->php_version ?? ''),
            'wordpress_db_prefix' => $this->normalizeWordPressDatabasePrefix((string) ($website->wordpress_db_prefix ?? ''), $domain),
            'enable_ssl' => (bool) ($website->enable_ssl ?? false),
            'ssl_wildcard' => (bool) ($website->ssl_wildcard ?? false),
            'ssl_status' => $this->resolveWebsiteSslStatus($domain),
            'filemanager_show_hidden' => (bool) ($website->filemanager_show_hidden ?? false),
            'assigned_user_id' => $website->assigned_user_id,
            'assigned_reseller_id' => $website->assigned_reseller_id,
            'status' => $status,
            'created_at' => $website->created_at?->toIso8601String(),
            'updated_at' => $website->updated_at?->toIso8601String(),
        ];
    }

    protected function resolveWebsiteSslStatus(string $domain): string
    {
        $domain = strtolower(trim($domain));
        if ($domain === '') {
            return 'unknown';
        }

        $certificateStatus = (string) (SslCertificate::query()->where('domain', $domain)->value('status') ?? '');
        if ($certificateStatus !== '') {
            return $certificateStatus;
        }

        $domainStatus = (string) (Domain::query()->where('name', $domain)->value('ssl_status') ?? '');
        if ($domainStatus !== '') {
            return $domainStatus;
        }

        return 'unknown';
    }

    protected function normalizeDatabaseDatetime(string $value, ?string $fallback = null): string
    {
        $value = trim($value);
        if ($value !== '') {
            try {
                return Carbon::parse($value)->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                // fall through to fallback
            }
        }

        if (is_string($fallback) && trim($fallback) !== '') {
            return $fallback;
        }

        return now()->format('Y-m-d H:i:s');
    }

    /**
     * @return array{size_bytes:int,file_count:int,last_modified_at:string|null}
     */
    protected function scanWebsiteFilesystemStats(string $basePath): array
    {
        $sizeBytes = $this->privilegedDirectorySize($basePath);
        $scanSizeBytes = 0;
        $fileCount = 0;
        $latestMtime = null;

        if (! is_dir($basePath)) {
            return [
                'size_bytes' => 0,
                'file_count' => 0,
                'last_modified_at' => null,
            ];
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($basePath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $item) {
                $mtime = $item->getMTime();
                $latestMtime = $latestMtime === null ? $mtime : max($latestMtime, $mtime);

                if ($item->isFile()) {
                    $fileCount++;
                    $scanSizeBytes += $item->getSize();
                }
            }
        } catch (\Throwable $e) {
            // Keep metrics available even if scanning fails.
        }

        return [
            'size_bytes' => $sizeBytes ?? $scanSizeBytes,
            'file_count' => $fileCount,
            'last_modified_at' => $latestMtime ? date('c', (int) $latestMtime) : null,
        ];
    }

    protected function privilegedDirectorySize(string $path): ?int
    {
        if ($path === '' || ! is_dir($path)) {
            return null;
        }

        $command = app(ProcessIdentity::class)->privilegedCommand(['du', '-sb', '--', $path]);

        try {
            $result = Process::timeout(30)->run($command);
            if ($result->successful() && preg_match('/^(\d+)/', trim($result->output()), $matches) === 1) {
                return (int) $matches[1];
            }
        } catch (\Throwable $e) {
            // Fall back to the unprivileged recursive scan below.
        }

        return null;
    }

    protected function detectRuntimeStatus(array $website): string
    {
        $storedStatus = strtolower(trim((string) ($website['status'] ?? 'pending')));
        if ($storedStatus === 'disabled') {
            return 'disabled';
        }

        $domain = $this->normalizeDomain((string) ($website['domain'] ?? ''));

        return $domain !== '' ? 'live' : 'pending';
    }

    protected function rustGatewayHostMatches(string $domain): bool
    {
        if ($domain === '') {
            return false;
        }

        try {
            $gatewayUrl = rtrim((string) config('dpanel.edge_gateway_url', 'http://127.0.0.1'), '/');
            $response = Http::withHeaders(['Host' => $domain])
                ->withoutRedirecting()
                ->timeout(2)
                ->get($gatewayUrl.'/');

            return $response->successful()
                && strcasecmp(trim((string) $response->header('x-site-match')), $domain) === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    protected function countWebsiteCronJobs(string $websiteId): int
    {
        return (int) CronJob::query()
            ->where('website_id', $websiteId)
            ->where('status', 'active')
            ->count();
    }

    protected function countWebsiteDatabases(string $domain): int
    {
        $normalized = strtolower(trim($domain));

        return (int) DatabaseRequest::query()
            ->whereRaw('LOWER(domain) = ?', [$normalized])
            ->count();
    }

    protected function countActiveConnections(string $domain): int
    {
        if ($domain === '') {
            return 0;
        }

        $local = app(LocalCommand::class);
        if (! $local->supports(LocalCommand::LINUX_TOOLS)) {
            return 0;
        }

        // `ss -Htanp | grep -c <domain>`: lines naming the domain.
        $lines = preg_split('/\R/', (string) $local->output(['ss', '-Htanp'])) ?: [];

        return count(array_filter($lines, fn (string $line) => str_contains($line, $domain)));
    }

    /** The host's 1-minute load per core, from drust (D3/D4); 0 when unknown, as on Windows. */
    protected function currentCpuUsagePercent(): float
    {
        $host = app(\App\Services\Platform\SystemOverviewClient::class)->overview() ?? [];
        $load = $host['load'][0] ?? null;
        $cores = max(1, (int) ($host['cpu_cores'] ?? 1));
        if (! is_numeric($load)) {
            return 0.0;
        }

        return round(min(100, max(0, ((float) $load / $cores) * 100)), 2);
    }

    /** Memory in use on the host, from drust (D3/D4) on every OS; 0 when unknown. */
    protected function currentRamUsageMb(): int
    {
        $memory = (app(\App\Services\Platform\SystemOverviewClient::class)->overview() ?? [])['memory'] ?? null;
        if (! isset($memory['total_kb'], $memory['available_kb'])) {
            return 0;
        }

        return (int) floor(max(0, (int) $memory['total_kb'] - (int) $memory['available_kb']) / 1024);
    }

    /**
     * @return array<int, string>
     */
    protected function getPhpVersionsForWebsites(): array
    {
        return $this->templateCatalog->availablePhpVersions();

        try {
            $templateVersions = $this->templateCatalog->availablePhpVersions();
            $installedVersions = [];
            if (DB::getSchemaBuilder()->hasTable(self::PHP_SETTINGS_TABLE)) {
                $row = DB::table(self::PHP_SETTINGS_TABLE)
                    ->where('setting_key', self::PHP_STATE_KEY)
                    ->first();

                if ($row === null || ! isset($row->setting_value) || ! is_string($row->setting_value) || trim($row->setting_value) === '') {
                    DB::table(self::PHP_SETTINGS_TABLE)->updateOrInsert(
                        ['setting_key' => self::PHP_STATE_KEY],
                        [
                            'setting_value' => json_encode(['versions' => $this->templateCatalog->availablePhpVersions() ?: self::FALLBACK_PHP_VERSIONS], JSON_UNESCAPED_SLASHES),
                            'updated_at' => now(),
                            'created_at' => now(),
                        ],
                    );

                    $row = DB::table(self::PHP_SETTINGS_TABLE)
                        ->where('setting_key', self::PHP_STATE_KEY)
                        ->first();
                }

                $decoded = json_decode((string) ($row->setting_value ?? ''), true);
                $installedVersions = collect((array) ($decoded['versions'] ?? []))
                    ->map(fn ($version): string => trim((string) $version))
                    ->filter(fn (string $version): bool => preg_match('/^\d+\.\d+$/', $version) === 1)
                    ->unique()
                    ->sort(fn ($a, $b) => version_compare($b, $a))
                    ->values()
                    ->all();
            }

            $usedVersions = Website::query()
                ->select('php_version')
                ->whereNotNull('php_version')
                ->get()
                ->map(fn ($item): string => trim((string) ($item->php_version ?? '')))
                ->filter(fn (string $version): bool => preg_match('/^\d+\.\d+$/', $version) === 1)
                ->unique()
                ->values()
                ->all();

            $merged = collect([...$templateVersions, ...$installedVersions, ...$usedVersions])
                ->filter(fn (string $version): bool => preg_match('/^\d+\.\d+$/', $version) === 1)
                ->unique()
                ->sort(fn ($a, $b) => version_compare($b, $a))
                ->values()
                ->all();

            $versions = count($merged) > 0 ? $merged : ($this->templateCatalog->availablePhpVersions() ?: self::FALLBACK_PHP_VERSIONS);

            return $versions;
        } catch (\Throwable $e) {
            return $this->templateCatalog->availablePhpVersions() ?: self::FALLBACK_PHP_VERSIONS;
        }
    }

    protected function normalizeWebsitePhpVersion(string $phpVersion): string
    {
        $versions = collect($this->getPhpVersionsForWebsites())
            ->map(fn (string $version): string => trim($version))
            ->filter(fn (string $version): bool => preg_match('/^\d+\.\d+$/', $version) === 1)
            ->values()
            ->all();

        $fallback = (string) ($versions[0] ?? $this->templateCatalog->defaultPhpVersion('starter') ?: self::FALLBACK_PHP_VERSIONS[0]);
        $normalized = strtolower(trim($phpVersion));

        if ($normalized === '' || $normalized === 'latest') {
            return $fallback;
        }

        if (preg_match('/^\d+\.\d+$/', $normalized) === 1) {
            return $normalized;
        }

        return $fallback;
    }

    protected function getDefaultWebsitePhpVersion(string $installer = 'none'): string
    {
        $installer = strtolower(trim($installer));

        return match ($installer) {
            'wordpress' => $this->templateCatalog->defaultPhpVersion('wordpress'),
            default => $this->templateCatalog->defaultPhpVersion('starter'),
        };
    }

    protected function resolveFileManagerBasePath(array $website, string $scopeRoot = ''): string
    {
        $siteOwner = (string) ($website['site_owner'] ?? '');
        $configured = $siteOwner !== '' ? PathService::siteHome($siteOwner) : (string) ($website['project_root'] ?? '');
        $domain = (string) ($website['domain'] ?? 'site');
        $resolvedRoot = $configured !== ''
            ? $this->normalizeAbsolutePath($configured)
            : $this->deriveProjectRootPath((string) ($website['root_path'] ?? ''), $domain);
        $resolvedRoot = str_replace('\\', '/', trim($resolvedRoot));

        if ($resolvedRoot === '') {
            abort(422, 'Website root path is missing. Please set a valid root path first.');
        }

        return str_replace('\\', '/', rtrim($resolvedRoot, '/'));
    }

    /**
     * Resolve a user-typed destination folder to a path relative to the base.
     * Accepts an absolute path inside the base, "./" or "../" relative to the
     * current folder, or a plain path relative to the base. Returns null when
     * an absolute path points outside the base.
     */
    protected function resolveDestinationRelative(string $basePath, string $currentPath, string $destination): ?string
    {
        $destination = str_replace('\\', '/', trim($destination));
        $base = rtrim(str_replace('\\', '/', trim($basePath)), '/');

        if (PathService::isAbsolutePath($destination)) {
            $relative = PathService::relativeTo($destination, $base);

            return $relative === null ? null : $this->sanitizeRelativePath($relative);
        }

        if ($destination === '.' || $destination === '..' || str_starts_with($destination, './') || str_starts_with($destination, '../')) {
            return $this->sanitizeRelativePath($currentPath.'/'.$destination);
        }

        return $this->sanitizeRelativePath($destination);
    }

    protected function relativePathFromBase(string $basePath, string $absolutePath): string
    {
        $base = rtrim(str_replace('\\', '/', trim($basePath)), '/');
        $target = rtrim(str_replace('\\', '/', trim($absolutePath)), '/');

        if ($base === '' || $target === '') {
            return '';
        }

        return $this->sanitizeRelativePath((string) PathService::relativeTo($target, $base));
    }

    /**
     * @return array<string, mixed>
     */
    protected function fileManagerRouteParams(string $id, string $currentPath = '', string $scopeRoot = '', array $extra = []): array
    {
        $params = ['id' => $id];
        $currentPath = $this->sanitizeRelativePath($currentPath);
        $scopeRoot = $this->sanitizeRelativePath($scopeRoot);

        if ($currentPath !== '') {
            $params['path'] = $currentPath;
        }

        if ($scopeRoot !== '') {
            $params['root'] = $scopeRoot;
        }

        foreach ($extra as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $params[$key] = $value;
        }

        return $params;
    }

    protected function sanitizeRelativePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = ltrim($path, '/');

        $parts = [];
        foreach (explode('/', $path) as $part) {
            $part = trim($part);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    protected function resolvePathInsideBase(string $basePath, string $relative): string
    {
        $relative = $this->sanitizeRelativePath($relative);
        $full = rtrim($basePath, '/').($relative !== '' ? '/'.$relative : '');

        return str_replace('\\', '/', $full);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function listDirectoryItems(string $basePath, string $directory, bool $showHidden = false): array
    {
        $entries = @scandir($directory);
        if (! is_array($entries)) {
            return [];
        }

        $items = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (! $showHidden && str_starts_with($entry, '.')) {
                continue;
            }

            $fullPath = rtrim($directory, '/').'/'.$entry;
            $isDir = is_dir($fullPath);
            $relative = $this->sanitizeRelativePath(str_replace(rtrim($basePath, '/').'/', '', str_replace('\\', '/', $fullPath)));

            $items[] = [
                'name' => $entry,
                'path' => $relative,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : (@filesize($fullPath) ?: 0),
                'modified_at' => @filemtime($fullPath) ? date('c', (int) @filemtime($fullPath)) : null,
                'permissions' => $this->formatPermissions($fullPath),
            ];
        }

        usort($items, function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }

            return strcasecmp((string) $a['name'], (string) $b['name']);
        });

        return $items;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildDirectoryTree(string $basePath, string $relative, int $depth, bool $showHidden, string $activePath = ''): array
    {
        if ($depth < 0) {
            return [];
        }

        $activePath = $this->sanitizeRelativePath($activePath);
        $path = $this->resolvePathInsideBase($basePath, $relative);
        $entries = @scandir($path);
        if (! is_array($entries)) {
            return [];
        }

        $tree = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (! $showHidden && str_starts_with($entry, '.')) {
                continue;
            }

            $childRelative = $this->sanitizeRelativePath(trim($relative.'/'.$entry, '/'));
            $childPath = $this->resolvePathInsideBase($basePath, $childRelative);
            if (! is_dir($childPath)) {
                continue;
            }

            $isActiveBranch = $activePath !== '' && (
                $childRelative === $activePath
                || str_starts_with($activePath.'/', $childRelative.'/')
            );

            $children = [];
            if ($depth > 0 && $isActiveBranch) {
                $children = $this->buildDirectoryTree($basePath, $childRelative, $depth - 1, $showHidden, $activePath);
            }

            $tree[] = [
                'name' => $entry,
                'path' => $childRelative,
                'has_children' => count($children) > 0,
                'children' => $children,
            ];
        }

        usort($tree, fn (array $a, array $b) => strcasecmp((string) $a['name'], (string) $b['name']));

        return $tree;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readSelectedFile(string $siteOwner, string $basePath, string $fileRelative, bool $full = false): ?array
    {
        if ($fileRelative === '') {
            return null;
        }

        $filePath = $this->resolvePathInsideBase($basePath, $fileRelative);
        $file = $this->filemanagerService->readTextFile($siteOwner, $filePath, $full);

        return [
            'path' => $fileRelative,
            'name' => basename($filePath),
            'content' => $file['content'],
            'readonly' => $file['readonly'],
            'partial' => $file['partial'],
            'can_load_full' => $file['can_load_full'],
            'size' => $file['size'],
            'message' => $file['message'],
        ];
    }

    protected function deleteDirectoryRecursive(string $directory): void
    {
        $entries = @scandir($directory);
        if (! is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = rtrim($directory, '/').'/'.$entry;
            if (is_dir($full)) {
                $this->deleteDirectoryRecursive($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($directory);
    }

    protected function applyPermissionsRecursively(string $path, int $mode): bool
    {
        if (! @chmod($path, $mode)) {
            return false;
        }

        if (! is_dir($path)) {
            return true;
        }

        $entries = @scandir($path);
        if (! is_array($entries)) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = rtrim($path, '/').'/'.$entry;

            // Do not recurse into links to avoid crossing outside website root.
            if (is_link($fullPath)) {
                continue;
            }

            if (is_dir($fullPath)) {
                if (! $this->applyPermissionsRecursively($fullPath, $mode)) {
                    return false;
                }

                continue;
            }

            if (! @chmod($fullPath, $mode)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Keep the name the user gave the file: an upload, a rename or a copy has
     * to end up with the name they can see and match, so only what would make
     * the name a path or an unusable file is taken out — spaces, brackets,
     * accents and non-Latin scripts all stay.
     *
     * Returns '' when nothing usable is left, which every caller reports as an
     * invalid name.
     */
    protected function sanitizeFilename(string $filename): string
    {
        // A name is one path segment: separators would move the file elsewhere.
        $filename = str_replace(['\\', '/'], '-', $filename);
        // NUL ends the path in every filesystem call; the other control
        // characters make a name no terminal or client can type back. A name
        // that is not valid UTF-8 fails the /u pass, so it is stripped byte by
        // byte instead of being thrown away.
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename)
            ?? (preg_replace('/[\x00-\x1F\x7F]/', '', $filename) ?? '');
        $filename = trim($filename);
        if ($filename === '.' || $filename === '..' || trim($filename, '.') === '') {
            return '';
        }
        // ext4, XFS and APFS all cap one name at 255 bytes, so a long name in
        // a non-Latin script fails at the filesystem rather than silently
        // losing its tail.
        if (strlen($filename) > 255) {
            return '';
        }

        return $filename;
    }

    protected function formatPermissions(string $path): string
    {
        $perms = @fileperms($path);
        if ($perms === false) {
            return '-';
        }

        return substr(sprintf('%o', $perms), -4);
    }

    protected function zipExtensionMissingMessage(): string
    {
        $version = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

        return 'PHP zip extension is not installed on server. Run: sudo apt update && sudo apt install -y php'.$version.'-zip php-zip && sudo systemctl restart php'.$version.'-fpm dpanel';
    }

    protected function addDirectoryToZip(ZipArchive $zip, string $directory, string $prefix): void
    {
        $entries = @scandir($directory);
        if (! is_array($entries)) {
            return;
        }

        $zip->addEmptyDir($prefix);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $fullPath = rtrim($directory, '/').'/'.$entry;
            $zipPath = trim($prefix.'/'.$entry, '/');
            if (is_dir($fullPath)) {
                $this->addDirectoryToZip($zip, $fullPath, $zipPath);
            } else {
                $zip->addFile($fullPath, $zipPath);
            }
        }
    }
}
