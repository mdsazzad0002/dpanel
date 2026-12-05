<?php

namespace App\Http\Controllers\Security;

use App\Http\Controllers\Controller;
use App\Models\IpAddress;
use App\Services\ActivityLogService;
use App\Services\Platform\DrustApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Linux accounts that can log in to the server (root and uid >= 1000), read
 * and changed through drust: login shell, password lock, password, sessions.
 * Root-level account control, so only the first panel user (id 1) may use it.
 */
class LoginUserController extends Controller
{
    public function __construct(
        private readonly ActivityLogService $activity,
        private readonly DrustApi $drust,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeOwner($request);

        return Inertia::render('Security/LoginUsers/Index', [
            'sshHost' => IpAddress::query()->where('is_main', true)->first()?->dnsAddress(),
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        try {
            return response()->json(['ok' => true, ...$this->loginUsers()]);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 502);
        }
    }

    public function control(Request $request): JsonResponse
    {
        $this->authorizeOwner($request);

        $validated = $request->validate([
            'action' => ['required', 'in:set_shell,lock,unlock,set_password,end_sessions,generate_ssh_key,list_ssh_keys,revoke_ssh_key'],
            'user' => ['required', 'string', 'max:32', 'regex:/^[a-z_][a-z0-9_.-]*\$?$/i'],
            'shell' => ['required_if:action,set_shell', 'nullable', 'string', 'max:128', 'regex:#^/[A-Za-z0-9/_.-]+$#'],
            'password' => ['required_if:action,set_password', 'nullable', 'string', 'min:6', 'max:128'],
            'comment' => ['required_if:action,generate_ssh_key', 'nullable', 'string', 'max:120', 'regex:/^[^\r\n]+$/'],
            'fingerprint' => ['nullable', 'string', 'max:255', 'regex:/^[^\r\n]+$/'],
            'public_key' => ['nullable', 'string', 'max:16384', 'regex:/^[^\r\n]+$/'],
        ]);
        if ($validated['action'] === 'revoke_ssh_key'
            && blank($validated['fingerprint'] ?? null) && blank($validated['public_key'] ?? null)) {
            return response()->json(['ok' => false, 'message' => 'Name the key to revoke by its fingerprint or its public key.'], 422);
        }

        $payload = array_filter([
            'action' => $validated['action'],
            'user' => $validated['user'],
            'shell' => $validated['shell'] ?? null,
            'password' => $validated['password'] ?? null,
            'comment' => $validated['comment'] ?? null,
            'fingerprint' => $validated['fingerprint'] ?? null,
            'public_key' => $validated['public_key'] ?? null,
        ], fn ($value) => $value !== null);

        try {
            $result = $this->loginUsers($payload);
        } catch (\RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        if ($validated['action'] !== 'list_ssh_keys') {
            $this->activity->log('login_user.'.$validated['action'], null, array_filter([
                'user' => $validated['user'],
                'shell' => $validated['shell'] ?? null,
                'fingerprint' => $validated['fingerprint'] ?? null,
            ]), $request);
        }

        return response()->json(['ok' => true, 'message' => $result['message'], ...($result['key'] ?? [])])->header('Cache-Control', 'no-store, private');
    }

    private function authorizeOwner(Request $request): void
    {
        abort_unless((int) $request->user()?->id === 1, 403, 'Only the primary panel user can manage server login users.');
    }

    /**
     * @param  array<string, string>|null  $payload
     * @return array<string, mixed>
     */
    private function loginUsers(?array $payload = null): array
    {
        $json = $this->drust->call('/api/v1/login-users', $payload, 30);

        return $payload === null ? (array) ($json['data'] ?? []) : [
            'message' => (string) ($json['message'] ?? 'Done.'),
            'key' => in_array($payload['action'] ?? '', ['generate_ssh_key', 'list_ssh_keys', 'revoke_ssh_key'], true)
                ? (array) ($json['data'] ?? [])
                : null,
        ];
    }
}
