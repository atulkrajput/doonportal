<?php

namespace App\Services\Reports;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Search Console, read with a service account (no Google SDK needed:
 * the service account signs a JWT and swaps it for an access token).
 *
 * "Indexed" listing pages for a month = distinct /business/... pages that
 * appeared in Google results (at least one impression) that month. That is
 * what the Search Analytics API can answer in one call; per-URL index
 * inspection is limited to 2,000 URLs a day, so it is not used.
 */
class SearchConsoleClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

    public function connected(): bool
    {
        return $this->credentials() !== null && filled(config('services.search_console.site'));
    }

    /**
     * Distinct listing pages with impressions between the dates (inclusive), or null when not connected.
     */
    public function listingPagesWithImpressions(Carbon $from, Carbon $to): ?int
    {
        if (! $this->connected()) {
            return null;
        }
        $site = (string) config('services.search_console.site');
        $key = 'search-console:listing-pages:'.sha1($site).':'.$from->toDateString().':'.$to->toDateString();

        // Past months do not change; the current month is refreshed every few hours.
        $ttl = $to->isPast() ? now()->addDays(7) : now()->addHours(6);

        return Cache::remember($key, $ttl, function () use ($site, $from, $to) {
            $response = Http::withToken($this->accessToken())->timeout(30)
                ->post('https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query', [
                    'startDate' => $from->toDateString(),
                    'endDate' => $to->toDateString(),
                    'dimensions' => ['page'],
                    'dimensionFilterGroups' => [['filters' => [['dimension' => 'page', 'operator' => 'contains', 'expression' => '/business/']]]],
                    'rowLimit' => 25000,
                ]);
            if (! $response->successful()) {
                throw new RuntimeException('Search Console answered HTTP '.$response->status().': '.($response->json('error.message') ?? 'error'));
            }

            return collect($response->json('rows') ?? [])->pluck('keys.0')->filter()->unique()->count();
        });
    }

    private function accessToken(): string
    {
        $credentials = $this->credentials();

        return Cache::remember('search-console:token:'.sha1($credentials['client_email']), now()->addMinutes(50), function () use ($credentials) {
            $now = time();
            $segments = [
                self::base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                self::base64url(json_encode([
                    'iss' => $credentials['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])),
            ];
            if (! openssl_sign(implode('.', $segments), $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign with the Search Console service account key.');
            }
            $segments[] = self::base64url($signature);

            $response = Http::asForm()->timeout(20)->post($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => implode('.', $segments),
            ]);
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException('Google refused the Search Console service account (HTTP '.$response->status().').');
            }

            return $response->json('access_token');
        });
    }

    /**
     * @return array{client_email: string, private_key: string, token_uri?: string}|null
     */
    private function credentials(): ?array
    {
        $path = (string) config('services.search_console.credentials');
        if ($path === '' || ! is_readable($path)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($path), true);

        return is_array($json) && filled($json['client_email'] ?? null) && filled($json['private_key'] ?? null) ? $json : null;
    }

    private static function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
