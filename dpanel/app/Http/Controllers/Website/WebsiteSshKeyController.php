<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\IpAddress;
use App\Models\Website;
use App\Services\ActivityLogService;
use App\Services\Platform\DrustApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteSshKeyController extends Controller
{
    public function __construct(
        private readonly DrustApi $drust,
        private readonly ActivityLogService $activity,
    ) {}

    public function index(Request $request, string $token, string $id): Response
    {
        $website = $this->website($request, $id);
        $ipAddress = $website->ipAddress ?? $website->parent?->ipAddress ?? IpAddress::query()->where('is_main', true)->first();
        $status = $this->sshStatus((string) $website->site_owner);

        return Inertia::render('Websites/SshKeyGenerator', [
            'website' => $website,
            'sshHost' => $ipAddress?->dnsAddress(),
            // The port sshd really listens on, which is often not 22.
            'sshPort' => (int) ($status['ssh_port'] ?? 22) ?: 22,
            'sshStatus' => $status,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sshStatus(string $owner): array
    {
        if ($owner === '') {
            return ['user' => '', 'exists' => false, 'shell' => null, 'can_login' => false, 'keys' => []];
        }

        try {
            return $this->drust->data('/api/v1/ssh-key/status', ['site_owner' => $owner]);
        } catch (\Throwable $e) {
            report($e);
        }

        return ['user' => $owner, 'exists' => false, 'shell' => null, 'can_login' => false, 'keys' => [], 'unavailable' => true];
    }

    public function generate(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->website($request, $id);
        if (blank($website->site_owner)) {
            return response()->json(['message' => 'This website does not have a system user.'], 422);
        }
        $validated = $request->validate([
            'comment' => ['nullable', 'string', 'max:120', 'regex:/^[^\r\n]+$/'],
        ]);

        try {
            $key = $this->drust->data('/api/v1/ssh-key/generate', [
                'site_owner' => (string) $website->site_owner,
                'comment' => trim((string) ($validated['comment'] ?? '')) ?: 'github-actions@'.$website->domain,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Unable to generate SSH key.'], 422);
        }

        $this->activity->log('website.ssh_key.generate', $website, [
            'site_owner' => (string) $website->site_owner,
            'fingerprint' => (string) ($key['fingerprint'] ?? ''),
        ], $request);

        return response()->json([
            'message' => 'SSH key generated and installed for '.$website->site_owner.'.',
            'key' => $key,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Takes one installed public key out of the account's authorized_keys, so
     * a leaked deploy key can be stopped from the panel instead of by hand on
     * the server.
     */
    public function revoke(Request $request, string $token, string $id): JsonResponse
    {
        $website = $this->website($request, $id);
        if (blank($website->site_owner)) {
            return response()->json(['message' => 'This website does not have a system user.'], 422);
        }
        $validated = $request->validate([
            'fingerprint' => ['nullable', 'string', 'max:255', 'regex:/^[^\r\n]+$/'],
            'public_key' => ['nullable', 'string', 'max:16384', 'regex:/^[^\r\n]+$/'],
        ]);
        if (blank($validated['fingerprint'] ?? null) && blank($validated['public_key'] ?? null)) {
            return response()->json(['message' => 'Name the key to revoke by its fingerprint or its public key.'], 422);
        }

        try {
            $result = $this->drust->data('/api/v1/ssh-key/revoke', [
                'site_owner' => (string) $website->site_owner,
                'fingerprint' => $validated['fingerprint'] ?? null,
                'public_key' => $validated['public_key'] ?? null,
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Unable to revoke SSH key.'], 422);
        }

        $this->activity->log('website.ssh_key.revoke', $website, [
            'site_owner' => (string) $website->site_owner,
            'fingerprint' => (string) ($validated['fingerprint'] ?? ''),
            'revoked' => (int) ($result['revoked'] ?? 0),
        ], $request);

        return response()->json([
            'message' => 'SSH key revoked for '.$website->site_owner.'.',
            'revoked' => (int) ($result['revoked'] ?? 0),
            'keys' => $result['keys'] ?? [],
        ]);
    }

    private function website(Request $request, string $id): Website
    {
        return Website::query()->visibleTo($request->user())->findOrFail($id);
    }
}
