<?php

namespace App\Http\Controllers;

use App\Jobs\DatabaseExportJob;
use App\Models\DatabaseRequest as DatabaseRequestModel;
use App\Models\Website;
use App\Services\Backup\QuickExportJobStatus;
use App\Services\MongoAdminClient;
use App\Services\MongodbServiceManager;
use App\Services\PgAdminSsoService;
use App\Services\PostgresqlServiceManager;
use App\Services\ResourceQuotaService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class DatabaseController extends Controller
{
    private const LEGACY_MIGRATION_FLAG_FILE = 'database-requests.migrated';

    public function __construct(
        private readonly ResourceQuotaService $quotas,
        private readonly PostgresqlServiceManager $postgresql,
        private readonly PgAdminSsoService $pgAdmin,
        private readonly MongodbServiceManager $mongodb,
        private readonly MongoAdminClient $mongoAdmin,
        private readonly \App\Services\Filemanager\FilemanagerService $filemanager,
    ) {
    }

    /**
     * Show database create form.
     */
    public function create(): Response
    {
        $this->migrateLegacyJsonRequests();

        $websites = Website::query()
            ->visibleTo(request()->user())
            ->whereNotNull('domain')
            ->orderBy('domain')
            ->get(['domain', 'site_owner']);

        return Inertia::render('Databases/Create', [
            'websiteDomains' => $websites->pluck('domain')->filter()->values()->all(),
            'databasePrefixes' => $websites
                ->filter(fn (Website $website): bool => trim((string) $website->domain) !== '')
                ->mapWithKeys(fn (Website $website): array => [
                    strtolower(trim((string) $website->domain)) => $this->sanitizeDatabasePrefix((string) $website->site_owner),
                ])
                ->all(),
            'postgresql' => $this->postgresqlAvailability(),
            'mongodb' => $this->mongodbAvailability(),
            // SQLite is a file inside the site's own root, so it needs no server.
            'sqlite' => ['installed' => true, 'active' => true],
        ]);
    }

    /**
     * List created database requests.
     */
    public function index(Request $request): Response
    {
        $this->migrateLegacyJsonRequests();
        $actor = $request->user();
        $nameFilter = trim((string) $request->query('name', ''));
        $websiteFilter = strtolower(trim((string) $request->query('website', '')));
        $userFilter = trim((string) $request->query('user', ''));

        $requests = DatabaseRequestModel::query()
            ->visibleTo($actor)
            ->with('assignedUser:id,name,email')
            ->orderByDesc('created_at')
            ->get();

        $websiteOptions = $requests
            ->pluck('domain')
            ->filter(fn ($domain) => is_string($domain) && trim((string) $domain) !== '')
            ->map(fn ($domain) => strtolower(trim((string) $domain)))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $userOptions = $requests
            ->map(function (DatabaseRequestModel $request): ?array {
                if (! $request->assignedUser) {
                    return null;
                }

                return [
                    'value' => (string) $request->assignedUser->id,
                    'label' => trim(implode(' ', array_filter([
                        $request->assignedUser->name ?: null,
                        $request->assignedUser->email ? '('.$request->assignedUser->email.')' : null,
                    ]))) ?: ('User #'.$request->assignedUser->id),
                    'email' => $request->assignedUser->email,
                ];
            })
            ->filter()
            ->unique('value')
            ->sortBy('label')
            ->values()
            ->all();

        $requests = $requests
            ->filter(function (DatabaseRequestModel $request) use ($nameFilter, $websiteFilter, $userFilter): bool {
                if ($nameFilter !== '' && ! Str::contains((string) $request->database_name, $nameFilter, true)) {
                    return false;
                }

                if ($websiteFilter !== '' && strtolower(trim((string) $request->domain)) !== $websiteFilter) {
                    return false;
                }

                if ($userFilter !== '') {
                    $assignedUserId = (string) ($request->assigned_user_id ?? '');
                    if ($assignedUserId !== $userFilter) {
                        return false;
                    }
                }

                return true;
            })
            ->map(fn (DatabaseRequestModel $request): array => $this->databaseRequestToArray($request))
            ->values()
            ->all();

        // Link each database to its website's Manage page, when this user can open it.
        $websiteIds = Website::query()
            ->visibleTo($actor)
            ->get(['id', 'domain'])
            ->mapWithKeys(fn (Website $website): array => [strtolower(trim((string) $website->domain)) => (string) $website->id]);
        $requests = array_map(fn (array $item): array => $item + [
            'website_id' => $websiteIds[strtolower(trim($item['domain']))] ?? null,
        ], $requests);

        return Inertia::render('Databases/List', [
            'databaseRequests' => $requests,
            'websiteOptions' => $websiteOptions,
            'userOptions' => $userOptions,
            'filters' => [
                'name' => $nameFilter,
                'website' => $websiteFilter,
                'user' => $userFilter,
            ],
        ]);
    }

    /**
     * Store database request and sync database/user on server.
     */
    public function store(Request $request): RedirectResponse
    {
        ['engine' => $engine, 'sync' => $syncResult] = $this->provision($request);

        if ($syncResult['success']) {
            return redirect()->route('databases.list')->with('success', 'Database created and synced to '.$this->engineLabel($engine).' successfully.');
        }

        if ($syncResult['ran']) {
            return redirect()->route('databases.list')->with('error', 'Database request saved, but server sync failed: '.$syncResult['output']);
        }

        return redirect()->route('databases.list')->with('error', 'Database request saved as pending. Server sync did not run on this environment.');
    }

    /**
     * Creates a database (and its user) for a website the user can see, and
     * syncs it to the server. Shared by the form above and the public API (U1).
     *
     * @return array{record: DatabaseRequestModel, engine: string, sync: array{ran: bool, success: bool, output: string}}
     */
    public function provision(Request $request): array
    {
        $this->migrateLegacyJsonRequests();

        $input = $request->all();
        $engine = $this->engineFrom($input);
        $isSqlite = $engine === DatabaseRequestModel::ENGINE_SQLITE;
        $suffixes = Validator::make($input, array_filter([
            'database_name' => ['required', 'string', 'max:31', 'regex:/^[A-Za-z0-9_]+$/'],
            // A SQLite database is a file; it has no user to create.
            'database_user' => $isSqlite ? null : ['required', 'string', 'max:31', 'regex:/^[A-Za-z0-9_]+$/'],
        ]))->validate();
        $domain = strtolower(trim((string) ($input['domain'] ?? '')));
        $website = Website::query()->visibleTo($request->user())->whereRaw('LOWER(domain) = ?', [$domain])->first();
        abort_if($website === null || trim((string) $website->site_owner) === '', 422, 'Select a website with a system owner before creating a database.');
        $ownerPrefix = $this->sanitizeDatabasePrefix((string) $website->site_owner).'_';
        $maxLength = $this->maxIdentifierLength($engine);
        $input['database_name'] = substr($ownerPrefix, 0, $maxLength - strlen($suffixes['database_name'])).$suffixes['database_name'];
        if ($isSqlite) {
            $input['database_user'] = '';
            $input['database_password'] = '';
            $input['database_host'] = $this->sqliteFilePathFor($website, (string) $input['database_name']);
        } else {
            $input['database_user'] = substr($ownerPrefix, 0, $maxLength - strlen($suffixes['database_user'])).$suffixes['database_user'];
        }
        $prepared = $this->preparePayload($input, $request->user(), $engine);
        $validated = $this->normalizePayload($this->validatePayload($prepared, $engine));
        $owner = $this->quotas->ownerForDomain((string) $validated['domain']);
        if ($owner !== null) {
            $this->quotas->assertDatabaseAllowed($owner);
        }
        $syncResult = $this->syncDatabaseToServer($validated, $engine);
        $status = $syncResult['success'] ? 'active' : ($syncResult['ran'] ? 'failed' : 'pending');

        $record = DatabaseRequestModel::query()->create([
            'id' => (string) str()->uuid(),
            'engine' => $engine,
            'domain' => $validated['domain'],
            'database_name' => $validated['database_name'],
            'database_user' => $validated['database_user'],
            'database_password' => $validated['database_password'],
            'database_host' => $validated['database_host'],
            'charset' => $validated['charset'],
            'collation' => $validated['collation'],
            'status' => $status,
            'assigned_user_id' => $owner?->id ?? $request->user()?->id,
        ]);

        return ['record' => $record, 'engine' => $engine, 'sync' => $syncResult];
    }

    /**
     * Show edit form.
     */
    public function edit(string $token, string $id): Response
    {
        $this->migrateLegacyJsonRequests();
        $actor = request()->user();

        $requestItem = DatabaseRequestModel::query()
            ->visibleTo($actor)
            ->find($id);
        abort_if($requestItem === null, 404);

        return Inertia::render('Databases/Edit', [
            'databaseRequest' => $this->databaseRequestToArray($requestItem),
            'websiteDomains' => $this->readWebsiteDomains(),
        ]);
    }

    /**
     * Update a database request.
     */
    public function update(Request $request, string $token, string $id): RedirectResponse
    {
        $this->migrateLegacyJsonRequests();
        $actor = $request->user();

        $requestItem = DatabaseRequestModel::query()
            ->visibleTo($actor)
            ->find($id);
        if (! $requestItem) {
            return redirect()->route('databases.list')->with('error', 'Database request not found.');
        }

        // The engine is fixed at creation; moving data between engines isn't supported.
        $engine = (string) ($requestItem->engine ?: DatabaseRequestModel::ENGINE_MARIADB);
        if ($engine === DatabaseRequestModel::ENGINE_SQLITE) {
            // A SQLite database is its file: there is no name, user or host to
            // change here, and renaming the file would break the project.
            return redirect()->route('databases.list')->with('error', 'A SQLite database cannot be edited. Delete it and create a new one, or rename its file in the File Manager.');
        }
        $prepared = $this->preparePayload($request->all(), $actor, $engine);
        $validated = $this->normalizePayload($this->validatePayload($prepared, $engine));

        $syncResult = $this->syncDatabaseToServer($validated, $engine);
        $status = $syncResult['success'] ? 'active' : ($syncResult['ran'] ? 'failed' : 'pending');

        $requestItem->fill([
            'database_name' => $validated['database_name'],
            'database_user' => $validated['database_user'],
            'database_password' => $validated['database_password'],
            'database_host' => $validated['database_host'],
            'domain' => $validated['domain'],
            'charset' => $validated['charset'],
            'collation' => $validated['collation'],
            'status' => $status,
            'assigned_user_id' => $request->user()?->id,
        ]);
        $requestItem->save();

        if ($syncResult['success']) {
            return redirect()->route('databases.list')->with('success', 'Database request updated and synced successfully.');
        }

        if ($syncResult['ran']) {
            return redirect()->route('databases.list')->with('error', 'Request updated, but server sync failed: '.$syncResult['output']);
        }

        return redirect()->route('databases.list')->with('error', 'Request updated as pending. Server sync did not run on this environment.');
    }

    /**
     * Delete a database request.
     */
    /**
     * Queue an export of one database. Bulk export on the Databases page
     * calls this once per selected database, so each dump downloads as soon
     * as it is ready instead of after all of them are zipped together.
     */
    public function export(Request $request, string $token, string $id): JsonResponse
    {
        $database = DatabaseRequestModel::query()->visibleTo($request->user())->find($id);
        if ($database === null) {
            return response()->json(['ok' => false, 'message' => 'Database not found.'], 404);
        }
        if ($database->status !== 'active') {
            return response()->json(['ok' => false, 'message' => "{$database->database_name} is not active yet."], 422);
        }

        $exportId = (string) Str::uuid();
        $userId = (int) $request->user()->id;
        QuickExportJobStatus::set($exportId, ['stage' => 'queued', 'user_id' => $userId, 'database_id' => $database->id]);
        DatabaseExportJob::dispatch($exportId, (string) $database->id, $userId);

        return response()->json(['ok' => true, 'export_id' => $exportId]);
    }

    public function exportStatus(Request $request, string $token, string $exportId): JsonResponse
    {
        $status = QuickExportJobStatus::get($exportId);
        if ($status === null || (int) ($status['user_id'] ?? 0) !== (int) $request->user()->id) {
            return response()->json(['ok' => false, 'message' => 'Export not found.'], 404);
        }
        unset($status['user_id']);

        return response()->json(['ok' => true, ...$status]);
    }

    public function destroy(Request $request, string $token, string $id): RedirectResponse
    {
        $this->migrateLegacyJsonRequests();

        $database = DatabaseRequestModel::query()
            ->visibleTo($request->user())
            ->where('id', $id)
            ->first();
        if ($database === null) {
            return redirect()->route('databases.list')->with('error', 'Database request not found.');
        }

        // Only when the admin ticked it is the database dropped from its server too.
        $dropped = null;
        if ($request->boolean('drop_from_server')) {
            try {
                $dropped = app(\App\Services\Database\DatabaseServerRemover::class)->drop($database);
            } catch (\Throwable $e) {
                return redirect()->route('databases.list')->with('error', 'The database could not be dropped from the server, so it was kept: '.$e->getMessage());
            }
        }
        $database->delete();

        return redirect()->route('databases.list')->with('success', $dropped !== null
            ? 'Database deleted. '.$dropped.'.'
            : 'Database removed from the panel. It is still on the server.');
    }

    /**
     * Open phpMyAdmin with selected database credentials and preselected DB.
     */
    public function openPhpMyAdmin(Request $request, string $token, string $id)
    {
        $requestItem = DatabaseRequestModel::query()
            ->visibleTo($request->user())
            ->find($id);
        abort_if($requestItem === null, 404);

        if ($requestItem->isPostgresql()) {
            return redirect()->route('databases.pgadmin.autologin', ['id' => $requestItem->id]);
        }
        if ($requestItem->isMongodb()) {
            return redirect()->route('databases.mongodb.admin', ['scope' => $requestItem->id]);
        }

        return $this->renderPhpMyAdminAutologin(
            (string) $requestItem->database_user,
            (string) $requestItem->database_password,
            (string) ($requestItem->database_host ?: '127.0.0.1'),
            (string) $requestItem->database_name,
        );
    }

    /**
     * Open phpMyAdmin with admin/root-level database credentials and preselected DB.
     */
    public function openPhpMyAdminRoot(Request $request, string $token, string $id)
    {
        $requestItem = DatabaseRequestModel::query()
            ->visibleTo($request->user())
            ->find($id);
        abort_if($requestItem === null, 404);

        if ($requestItem->isPostgresql()) {
            return redirect()->route('databases.postgresql.pgadmin');
        }
        if ($requestItem->isMongodb()) {
            return redirect()->route('databases.mongodb.admin', ['db' => $requestItem->database_name]);
        }

        $username = trim((string) config('app.phpmyadmin_admin_username', ''));
        $password = (string) config('app.phpmyadmin_admin_password', '');
        $host = trim((string) config('app.phpmyadmin_admin_host', '127.0.0.1'));

        abort_if($username === '' || $password === '', 503, 'phpMyAdmin admin login is not configured.');

        return $this->renderPhpMyAdminAutologin(
            $username,
            $password,
            $host !== '' ? $host : '127.0.0.1',
            (string) $requestItem->database_name,
            true,
        );
    }

    /**
     * Open phpMyAdmin with admin/root-level database credentials.
     */
    public function openPhpMyAdminRootGlobal(Request $request, string $token)
    {
        $username = trim((string) config('app.phpmyadmin_admin_username', ''));
        $password = (string) config('app.phpmyadmin_admin_password', '');
        $host = trim((string) config('app.phpmyadmin_admin_host', '127.0.0.1'));

        abort_if($username === '' || $password === '', 503, 'phpMyAdmin admin login is not configured.');

        return $this->renderPhpMyAdminAutologin(
            $username,
            $password,
            $host !== '' ? $host : '127.0.0.1',
            '',
            true,
        );
    }

    /**
     * Open pgAdmin signed in as this database's own role.
     */
    public function openPgAdmin(Request $request, string $token, string $id): RedirectResponse
    {
        $requestItem = DatabaseRequestModel::query()
            ->visibleTo($request->user())
            ->find($id);
        abort_if($requestItem === null, 404);

        if (! $requestItem->isPostgresql()) {
            // Sends MongoDB on to Mongo Admin.
            return redirect()->route('databases.phpmyadmin.autologin', ['id' => $requestItem->id]);
        }

        try {
            return redirect()->to($this->pgAdmin->urlForDatabase($requestItem));
        } catch (\RuntimeException $e) {
            return redirect()->route('databases.list')->with('error', 'Could not open pgAdmin: '.$e->getMessage());
        }
    }

    private function renderPhpMyAdminAutologin(string $username, string $password, string $host, string $database, bool $allowRoot = false)
    {
        $helperUrl = trim((string) config('app.phpmyadmin_helper_url', ''));
        abort_if($helperUrl === '', 503, 'phpMyAdmin sign-on is not configured.');

        return response()
            ->view('phpmyadmin.autologin', [
                'helperUrl' => $helperUrl,
                'username' => $username,
                'password' => $password,
                'host' => $host,
                'database' => $database,
                'allowRoot' => $allowRoot,
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    private function isWebtoolsSeparateMode(): bool
    {
        return filter_var((string) config('app.webtools_separate_ports', false), FILTER_VALIDATE_BOOL);
    }

    private function normalizePort(int $value, int $fallback): int
    {
        return $value >= 1 && $value <= 65535 ? $value : $fallback;
    }

    private function tryIssuePhpMyAdminToken(string $helperUrl, array $payload): ?string
    {
        $secret = trim((string) config('app.phpmyadmin_signon_issue_secret', ''));
        if ($secret === '') {
            return null;
        }

        $issueUrl = $helperUrl.(str_contains($helperUrl, '?') ? '&' : '?').'action=issue';

        try {
            $response = Http::asJson()
                ->acceptJson()
                ->timeout(3)
                ->withHeaders([
                    'Authorization' => 'Bearer '.$secret,
                    'X-ServerPanel-Signon' => $secret,
                ])
                ->post($issueUrl, $payload);

            if (! $response->ok()) {
                return null;
            }

            $json = $response->json();
            if (! is_array($json) || ! ($json['success'] ?? false)) {
                return null;
            }

            $token = (string) ($json['token'] ?? '');
            return $token !== '' ? $token : null;
        } catch (\Throwable $e) {
            Log::debug('phpMyAdmin token issue failed: '.$e->getMessage());
            return null;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function normalizePayload(array $payload): array
    {
        $host = trim((string) ($payload['database_host'] ?? '127.0.0.1'));
        if (str_starts_with($host, '/')) {
            // A SQLite record keeps its file path here, not a server host.
            $payload['database_host'] = $host;
            $payload['domain'] = strtolower(trim((string) ($payload['domain'] ?? '')));

            return $payload;
        }
        if ($host === '' || strcasecmp($host, 'localhost') === 0) {
            $host = '127.0.0.1';
        }
        $payload['database_host'] = $host;
        $payload['domain'] = strtolower(trim((string) ($payload['domain'] ?? '')));

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function validatePayload(array $payload, string $engine = DatabaseRequestModel::ENGINE_MARIADB): array
    {
        if ($engine === DatabaseRequestModel::ENGINE_SQLITE) {
            return Validator::make($payload, [
                'domain' => ['required', 'string', 'max:255'],
                'database_name' => ['required', 'string', 'max:63', 'regex:/^[A-Za-z0-9_]+$/'],
                'database_user' => ['present', 'string', 'max:64'],
                'database_password' => ['present', 'string', 'max:255'],
                // Absolute path of the .sqlite file inside the site's root.
                'database_host' => ['required', 'string', 'max:255', 'regex:/^\/[A-Za-z0-9._\/-]+\.sqlite$/'],
                'charset' => ['required', 'string', 'max:32'],
                'collation' => ['required', 'string', 'max:64'],
            ])->validate();
        }

        $max = 'max:'.$this->maxIdentifierLength($engine);
        // PostgreSQL identifiers may not start with a digit.
        $pattern = $engine === DatabaseRequestModel::ENGINE_POSTGRESQL ? 'regex:/^[A-Za-z_][A-Za-z0-9_]*$/' : 'regex:/^[A-Za-z0-9_]+$/';

        return Validator::make($payload, [
            'domain' => ['required', 'string', 'max:255'],
            'database_name' => ['required', 'string', $max, $pattern],
            'database_user' => ['required', 'string', $max, $pattern, Rule::notIn(['postgres', 'root', 'admin'])],
            'database_password' => ['required', 'string', 'max:255'],
            'database_host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._%-]+$/'],
            'charset' => ['required', 'string', 'max:32'],
            'collation' => ['required', 'string', 'max:64'],
        ])->validate();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function preparePayload(array $input, ?\App\Models\User $user = null, string $engine = DatabaseRequestModel::ENGINE_MARIADB): array
    {
        $domain = strtolower(trim((string) ($input['domain'] ?? '')));
        $host = trim((string) ($input['database_host'] ?? '127.0.0.1'));
        $charset = trim((string) ($input['charset'] ?? 'utf8mb4'));
        $collation = trim((string) ($input['collation'] ?? 'utf8mb4_unicode_ci'));
        if ($engine === DatabaseRequestModel::ENGINE_POSTGRESQL) {
            // Local server only; databases are always created UTF8 with the
            // server's default collation.
            $host = '127.0.0.1';
            $charset = 'UTF8';
            $collation = 'default';
        }
        if ($engine === DatabaseRequestModel::ENGINE_MONGODB) {
            // Local server only; MongoDB stores everything as UTF-8 BSON.
            $host = '127.0.0.1';
            $charset = 'UTF-8';
            $collation = 'default';
        }
        if ($engine === DatabaseRequestModel::ENGINE_SQLITE) {
            // A file in the site's root: no login, and SQLite text is UTF-8.
            $charset = 'UTF-8';
            $collation = 'default';

            return [
                'domain' => $domain,
                'database_name' => trim((string) ($input['database_name'] ?? '')),
                'database_user' => '',
                'database_password' => '',
                'database_host' => trim((string) ($input['database_host'] ?? '')),
                'charset' => $charset,
                'collation' => $collation,
            ];
        }

        $prefix = $this->databasePrefixFromDomain($domain, $user);

        $databaseName = trim((string) ($input['database_name'] ?? ''));
        if ($databaseName === '') {
            $databaseName = $this->makeDatabaseIdentifier($prefix, 'db');
        }

        $databaseUser = trim((string) ($input['database_user'] ?? ''));
        if ($databaseUser === '') {
            $databaseUser = $this->makeDatabaseIdentifier($prefix, 'user');
        }

        $databasePassword = trim((string) ($input['database_password'] ?? ''));
        if ($databasePassword === '') {
            $databasePassword = $this->generateDatabasePassword();
        }

        return [
            'domain' => $domain,
            'database_name' => $databaseName,
            'database_user' => $databaseUser,
            'database_password' => $databasePassword,
            'database_host' => $host !== '' ? $host : '127.0.0.1',
            'charset' => $charset !== '' ? $charset : 'utf8mb4',
            'collation' => $collation !== '' ? $collation : 'utf8mb4_unicode_ci',
        ];
    }

    private function databasePrefixFromDomain(string $domain, ?\App\Models\User $user = null): string
    {
        $siteOwner = Website::query()
            ->whereRaw('LOWER(domain) = ?', [strtolower($domain)])
            ->value('site_owner');
        $ownerPrefix = $this->sanitizeDatabasePrefix((string) $siteOwner);
        if ($ownerPrefix !== '') {
            return $ownerPrefix;
        }

        $segment = '';
        if ($domain !== '') {
            $segment = (string) Str::of(explode('.', $domain)[0] ?? '')
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_')
                ->limit(20, '');
        }

        if ($segment === '' && $user?->name) {
            $segment = (string) Str::of($user->name)
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_')
                ->limit(20, '');
        }

        return $segment !== '' ? $segment : 'dpanel';
    }

    private function sanitizeDatabasePrefix(string $value): string
    {
        return (string) Str::of($value)
            ->lower()
            ->replaceMatches('/[^a-z0-9_]+/', '_')
            ->trim('_')
            ->limit(48, '');
    }

    private function makeDatabaseIdentifier(string $prefix, string $suffix): string
    {
        $identifier = trim($prefix.'_'.$suffix, '_');
        $identifier = preg_replace('/[^A-Za-z0-9_]/', '_', $identifier) ?? $identifier;

        return substr($identifier, 0, 64);
    }

    private function generateDatabasePassword(): string
    {
        try {
            return bin2hex(random_bytes(16)).'!A1';
        } catch (\Throwable $e) {
            return Str::random(24).'!A1';
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ran: bool, success: bool, output: string}
     */
    private function syncDatabaseToServer(array $payload, string $engine = DatabaseRequestModel::ENGINE_MARIADB): array
    {
        if ($engine === DatabaseRequestModel::ENGINE_MONGODB) {
            return $this->syncMongodbUser($payload);
        }
        if ($engine === DatabaseRequestModel::ENGINE_SQLITE) {
            return $this->createSqliteFile($payload);
        }

        $apiUrl = trim((string) config('dpanel.database_api_url', ''));
        if ($apiUrl === '') {
            return ['ran' => false, 'success' => false, 'output' => 'Database API is not configured. Set dPanel_DATABASE_API_URL.'];
        }

        $token = trim((string) config('dpanel.database_api_token', ''));

        $request = Http::acceptJson()
            ->asJson()
            ->timeout((int) config('dpanel.execution_api_timeout', 60));

        if ($token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post($apiUrl, [
                'action' => 'create',
                'engine' => $engine,
                'database_name' => (string) $payload['database_name'],
                'database_user' => (string) $payload['database_user'],
                'database_password' => (string) $payload['database_password'],
                'database_host' => (string) $payload['database_host'],
                'charset' => (string) $payload['charset'],
                'collation' => (string) $payload['collation'],
            ]);

            $json = $response->json();
            $success = (bool) ($json['success'] ?? false);
            $message = trim((string) ($json['message'] ?? ''));

            if (! $success) {
                Log::warning('Database API sync failed', [
                    'url' => $apiUrl,
                    'status' => $response->status(),
                    'output' => $message,
                    'payload' => [
                        'engine' => $engine,
                        'database_name' => (string) $payload['database_name'],
                        'database_user' => (string) $payload['database_user'],
                        'database_host' => (string) $payload['database_host'],
                        'charset' => (string) $payload['charset'],
                        'collation' => (string) $payload['collation'],
                        'domain' => (string) $payload['domain'],
                    ],
                ]);
            }

            return [
                'ran' => true,
                'success' => $success,
                'output' => $message !== '' ? $message : ($success ? 'Database sync completed.' : 'Database sync failed.'),
            ];
        } catch (\Throwable $e) {
            Log::warning('Database API request failed', [
                'url' => $apiUrl,
                'error' => $e->getMessage(),
            ]);

            return [
                'ran' => true,
                'success' => false,
                'output' => $e->getMessage(),
            ];
        }
    }

    /**
     * Where a website's SQLite database file lives: database/<name>.sqlite
     * inside the site's own root, the path Laravel and CodeIgniter expect.
     */
    private function sqliteFilePathFor(Website $website, string $databaseName): string
    {
        $root = rtrim((string) $website->root_path, '/');
        abort_if($root === '', 422, 'The website has no root path, so a SQLite file cannot be created for it.');

        return $root.'/database/'.$databaseName.'.sqlite';
    }

    /**
     * Creates the empty .sqlite file as the site's own user (a zero-byte file
     * is a valid empty SQLite database). dRust keeps the write inside that
     * user's home, and refuses to touch an existing file.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ran: bool, success: bool, output: string}
     */
    private function createSqliteFile(array $payload): array
    {
        $path = (string) $payload['database_host'];
        $owner = (string) Website::query()
            ->whereRaw('LOWER(domain) = ?', [strtolower((string) $payload['domain'])])
            ->value('site_owner');
        if ($owner === '') {
            return ['ran' => false, 'success' => false, 'output' => 'The website has no system owner, so the SQLite file could not be created.'];
        }

        try {
            if ($this->filemanager->fileExists($path)) {
                return ['ran' => true, 'success' => false, 'output' => 'A file already exists at '.$path.'.'];
            }
            $this->filemanager->ensureDirectoryExists($owner, dirname($path));
            $this->filemanager->writeTextFile($owner, $path, '');
        } catch (\Throwable $e) {
            Log::warning('SQLite database file creation failed', ['path' => $path, 'error' => $e->getMessage()]);

            return ['ran' => true, 'success' => false, 'output' => $e->getMessage()];
        }

        return ['ran' => true, 'success' => true, 'output' => 'SQLite database file created at '.$path.'.'];
    }

    /**
     * MongoDB creates a database on first write, so syncing only creates the
     * database's own user (dbOwner of it), or resets its password.
     *
     * @param array<string, mixed> $payload
     * @return array{ran: bool, success: bool, output: string}
     */
    private function syncMongodbUser(array $payload): array
    {
        $result = $this->mongoAdmin->run([
            'action' => 'provision_user',
            'db' => (string) $payload['database_name'],
            'user' => (string) $payload['database_user'],
            'password' => (string) $payload['database_password'],
        ]);
        if (! $result['success']) {
            Log::warning('MongoDB user sync failed', [
                'output' => $result['message'],
                'database_name' => (string) $payload['database_name'],
                'database_user' => (string) $payload['database_user'],
            ]);
        }

        return [
            'ran' => true,
            'success' => $result['success'],
            'output' => $result['message'] !== '' ? $result['message'] : ($result['success'] ? 'Database sync completed.' : 'Database sync failed.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function engineFrom(array $input): string
    {
        return Validator::make($input, [
            'engine' => ['nullable', Rule::in([DatabaseRequestModel::ENGINE_MARIADB, DatabaseRequestModel::ENGINE_POSTGRESQL, DatabaseRequestModel::ENGINE_MONGODB, DatabaseRequestModel::ENGINE_SQLITE])],
        ])->validate()['engine'] ?? DatabaseRequestModel::ENGINE_MARIADB;
    }

    private function maxIdentifierLength(string $engine): int
    {
        // PostgreSQL truncates identifiers at 63 bytes; MongoDB database names must be under 64.
        if ($engine === DatabaseRequestModel::ENGINE_SQLITE) {
            // The name becomes a file name, kept short and shell-safe.
            return 48;
        }

        return $engine === DatabaseRequestModel::ENGINE_MARIADB ? 64 : 63;
    }

    private function engineLabel(string $engine): string
    {
        return match ($engine) {
            DatabaseRequestModel::ENGINE_POSTGRESQL => 'PostgreSQL',
            DatabaseRequestModel::ENGINE_MONGODB => 'MongoDB',
            DatabaseRequestModel::ENGINE_SQLITE => 'SQLite',
            default => 'MySQL/MariaDB',
        };
    }

    /**
     * @return array{installed: bool, active: bool}
     */
    private function postgresqlAvailability(): array
    {
        $service = $this->postgresql->statuses()['postgresql'] ?? null;

        return [
            'installed' => (bool) ($service['installed'] ?? false),
            'active' => (bool) ($service['active'] ?? false),
        ];
    }

    /**
     * @return array{installed: bool, active: bool}
     */
    private function mongodbAvailability(): array
    {
        $service = $this->mongodb->statuses()['mongodb'] ?? null;

        return [
            'installed' => (bool) ($service['installed'] ?? false),
            'active' => (bool) ($service['active'] ?? false),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function readWebsiteDomains(): array
    {
        try {
            if (! DB::getSchemaBuilder()->hasTable('websites')) {
                return [];
            }

            return Website::query()
                ->pluck('domain')
                ->filter(fn ($domain) => is_string($domain) && trim((string) $domain) !== '')
                ->map(fn ($domain) => strtolower(trim((string) $domain)))
                ->unique()
                ->sort()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseRequestToArray(DatabaseRequestModel $request): array
    {
        return [
            'id' => (string) $request->id,
            'engine' => (string) ($request->engine ?: DatabaseRequestModel::ENGINE_MARIADB),
            'domain' => (string) $request->domain,
            'database_name' => (string) $request->database_name,
            'database_user' => (string) $request->database_user,
            'database_password' => (string) $request->database_password,
            'database_host' => (string) $request->database_host,
            'charset' => (string) $request->charset,
            'collation' => (string) $request->collation,
            'status' => (string) ($request->status ?? 'pending'),
            'sqlite_path' => $request->sqliteFilePath(),
            'assigned_user_id' => $request->assigned_user_id ? (int) $request->assigned_user_id : null,
            'assigned_user_name' => $request->assignedUser?->name,
            'assigned_user_email' => $request->assignedUser?->email,
            'created_at' => optional($request->created_at)->toIso8601String(),
            'updated_at' => optional($request->updated_at)->toIso8601String(),
        ];
    }

    private function migrateLegacyJsonRequests(): void
    {
        try {
            if (! DB::getSchemaBuilder()->hasTable('database_requests')) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        if (Storage::exists(self::LEGACY_MIGRATION_FLAG_FILE)) {
            return;
        }

        $legacyFiles = ['database-requests.json', 'private/database-requests.json'];
        $imported = 0;

        foreach ($legacyFiles as $legacyFile) {
            if (! Storage::exists($legacyFile)) {
                continue;
            }

            $decoded = json_decode((string) Storage::get($legacyFile), true);
            if (! is_array($decoded)) {
                continue;
            }

            foreach ($decoded as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $id = trim((string) ($item['id'] ?? ''));
                $domain = trim((string) ($item['domain'] ?? ''));
                $databaseName = trim((string) ($item['database_name'] ?? ''));
                $databaseUser = trim((string) ($item['database_user'] ?? ''));

                if ($domain === '' || $databaseName === '' || $databaseUser === '') {
                    continue;
                }

                DatabaseRequestModel::query()->updateOrCreate(
                    ['id' => $id !== '' ? $id : (string) str()->uuid()],
                    [
                        'domain' => strtolower($domain),
                        'database_name' => $databaseName,
                        'database_user' => $databaseUser,
                        'database_password' => (string) ($item['database_password'] ?? ''),
                        'database_host' => (string) ($item['database_host'] ?? 'localhost'),
                        'charset' => (string) ($item['charset'] ?? 'utf8mb4'),
                        'collation' => (string) ($item['collation'] ?? 'utf8mb4_unicode_ci'),
                        'status' => (string) ($item['status'] ?? 'pending'),
                        'created_at' => $this->normalizeLegacyDatetime((string) ($item['created_at'] ?? '')),
                        'updated_at' => $this->normalizeLegacyDatetime((string) ($item['updated_at'] ?? '')),
                    ],
                );
                $imported++;
            }
        }

        Storage::put(self::LEGACY_MIGRATION_FLAG_FILE, json_encode([
            'migrated_at' => now()->toIso8601String(),
            'rows_imported' => $imported,
        ], JSON_PRETTY_PRINT));
    }

    private function normalizeLegacyDatetime(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return now()->toDateTimeString();
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable $e) {
            return now()->toDateTimeString();
        }
    }
}
