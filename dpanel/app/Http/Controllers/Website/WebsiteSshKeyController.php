<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\IpAddress;
use App\Models\Website;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteSshKeyController extends Controller
{
    public function index(Request $request, string $token, string $id): Response
    {
        $website = $this->website($request, $id);
        $ipAddress = $website->ipAddress ?? $website->parent?->ipAddress ?? IpAddress::query()->where('is_main', true)->first();
        return Inertia::render('Websites/SshKeyGenerator', [
            'website' => $website,
            'sshHost' => $ipAddress?->dnsAddress(),
            'sshPort' => 22,
            'sshStatus' => $this->sshStatus((string) $website->site_owner),
        ]);
    }

    private function sshStatus(string $owner): array
    {
        if ($owner === '') return ['user' => '', 'exists' => false, 'shell' => null, 'can_login' => false, 'keys' => []];
        try {
            $client = Http::acceptJson()->asJson()->timeout((int) config('dpanel.execution_api_timeout', 60));
            $apiToken = trim((string) config('dpanel.execution_api_token', ''));
            if ($apiToken !== '') $client = $client->withToken($apiToken);
            $response = $client->post(rtrim((string) config('dpanel.execution_api_base_url'), '/').'/api/v1/ssh-key/status', ['site_owner' => $owner]);
            $json = $response->json();
            if ($response->successful() && ($json['success'] ?? false)) return $json['data'] ?? [];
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

        $client = Http::acceptJson()->asJson()->timeout((int) config('dpanel.execution_api_timeout', 60));
        $apiToken = trim((string) config('dpanel.execution_api_token', ''));
        if ($apiToken !== '') {
            $client = $client->withToken($apiToken);
        }
        $response = $client->post(
            rtrim((string) config('dpanel.execution_api_base_url'), '/').'/api/v1/ssh-key/generate',
            [
                'site_owner' => (string) $website->site_owner,
                'comment' => trim((string) ($validated['comment'] ?? '')) ?: 'github-actions@'.$website->domain,
            ],
        );
        $json = $response->json();
        if (! $response->successful() || ! ($json['success'] ?? false)) {
            return response()->json(['message' => (string) ($json['message'] ?? 'Unable to generate SSH key.')], 422);
        }

        return response()->json([
            'message' => 'SSH key generated and installed for '.$website->site_owner.'.',
            'key' => $json['data'] ?? [],
        ])->header('Cache-Control', 'no-store, private');
    }

    private function website(Request $request, string $id): Website
    {
        return Website::query()->visibleTo($request->user())->findOrFail($id);
    }
}
