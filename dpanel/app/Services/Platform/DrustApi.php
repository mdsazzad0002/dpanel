<?php

namespace App\Services\Platform;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * One place for the drust execution API's plumbing: its base URL, its bearer
 * token, and the `success`/`data`/`message` envelope every endpoint answers
 * with. Controllers ask for a path and a payload, never for a client.
 */
class DrustApi
{
    /**
     * Call an endpoint and return its `data`.
     *
     * @param  array<string, mixed>|null  $payload  null sends a GET.
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when drust is unconfigured, unreachable, or refuses.
     */
    public function data(string $path, ?array $payload = null, ?int $timeout = null): array
    {
        return (array) ($this->call($path, $payload, $timeout)['data'] ?? []);
    }

    /**
     * Call an endpoint and return its whole envelope, so a caller that needs
     * the message as well as the data does not have to send it twice.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     *
     * @throws \RuntimeException
     */
    public function call(string $path, ?array $payload = null, ?int $timeout = null): array
    {
        $baseUrl = trim((string) config('dpanel.execution_api_base_url', ''));
        if ($baseUrl === '') {
            throw new \RuntimeException('drust API is not configured.');
        }

        $url = rtrim($baseUrl, '/').'/'.ltrim($path, '/');

        try {
            $request = $this->client($timeout);
            $response = $payload === null ? $request->get($url) : $request->post($url, $payload);
        } catch (\Throwable $e) {
            throw new \RuntimeException('drust API request failed: '.$e->getMessage(), previous: $e);
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        if (! $response->successful() || ! (bool) ($json['success'] ?? false)) {
            throw new \RuntimeException((string) ($json['message'] ?? 'drust API failed.'));
        }

        return $json;
    }

    private function client(?int $timeout): PendingRequest
    {
        $request = Http::acceptJson()->asJson()
            ->timeout($timeout ?? (int) config('dpanel.execution_api_timeout', 60));
        $token = trim((string) config('dpanel.execution_api_token', ''));

        return $token === '' ? $request : $request->withToken($token);
    }
}
