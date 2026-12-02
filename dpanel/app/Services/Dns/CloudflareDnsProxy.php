<?php

namespace App\Services\Dns;

use App\Services\Ssl\WildcardDnsTarget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CloudflareDnsProxy
{
    private const API = 'https://api.cloudflare.com/client/v4/';

    /**
     * @param  list<string>  $domains
     */
    public function enableForDomains(array $domains): void
    {
        $token = trim((string) config('services.cloudflare.api_token', ''));
        if ($token === '') {
            throw new \RuntimeException('Cloudflare DDoS protection needs CLOUDFLARE_API_TOKEN configured.');
        }

        $updates = [];
        foreach (array_unique($domains) as $domain) {
            $domain = strtolower(trim($domain, " \t\n\r\0\x0B."));
            $zoneId = null;
            foreach (WildcardDnsTarget::zoneCandidates($domain) as $candidate) {
                $response = $this->request($token, 'GET', 'zones', ['name' => $candidate, 'per_page' => 1]);
                $zone = $response['result'][0] ?? null;
                if (is_array($zone) && strtolower((string) ($zone['name'] ?? '')) === $candidate && is_string($zone['id'] ?? null)) {
                    $zoneId = $zone['id'];
                    break;
                }
            }
            if ($zoneId === null) {
                throw new \RuntimeException("No Cloudflare zone was found for {$domain}.");
            }

            $records = $this->request($token, 'GET', "zones/{$zoneId}/dns_records", ['name' => $domain, 'per_page' => 500])['result'] ?? [];
            $proxyable = collect(is_array($records) ? $records : [])
                ->filter(fn ($record) => is_array($record)
                    && strtolower(rtrim((string) ($record['name'] ?? ''), '.')) === $domain
                    && in_array(strtoupper((string) ($record['type'] ?? '')), ['A', 'AAAA', 'CNAME'], true)
                    && is_string($record['id'] ?? null))
                ->values();

            if ($proxyable->isEmpty()) {
                throw new \RuntimeException("No A, AAAA or CNAME Cloudflare DNS record exists for {$domain}.");
            }

            foreach ($proxyable as $record) {
                if (($record['proxied'] ?? false) !== true) {
                    $updates[] = [$zoneId, $record['id']];
                }
            }
        }

        try {
            foreach ($updates as [$zoneId, $recordId]) {
                $this->request($token, 'PATCH', "zones/{$zoneId}/dns_records/{$recordId}", [], ['proxied' => true]);
            }
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException('Cloudflare proxy activation may be partial: '.$exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @param  array<string, int|string>  $query
     * @param  array<string, bool|string|int>  $payload
     * @return array<string, mixed>
     */
    private function request(string $token, string $method, string $uri, array $query = [], array $payload = []): array
    {
        $request = Http::withToken($token)->acceptJson()->asJson()->timeout(20);

        try {
            $response = $method === 'GET'
                ? $request->get(self::API.$uri, $query)
                : $request->send($method, self::API.$uri, ['json' => $payload]);
        } catch (ConnectionException $exception) {
            throw new \RuntimeException('Cannot reach Cloudflare: '.$exception->getMessage(), previous: $exception);
        }

        $data = $response->json();
        if (! is_array($data) || ! $response->successful() || ! (bool) ($data['success'] ?? false)) {
            $message = data_get($data, 'errors.0.message');
            throw new \RuntimeException(is_string($message) && $message !== '' ? $message : 'Cloudflare rejected the DNS proxy update.');
        }

        return $data;
    }
}
