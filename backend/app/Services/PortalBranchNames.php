<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Branch names as the portal currently has them, keyed by each application's host, so a renamed branch
 * shows its new name here within a few minutes. Signs in to the portal with this app's own SSO client.
 */
class PortalBranchNames
{
    private const CACHE_KEY = 'portal-branch-names';

    private const LAST_GOOD_KEY = 'portal-branch-names:last-good';

    public const FRESH_SECONDS = 300;

    /** @return array<string, string> branch name by lower-case host; empty when the portal was never reachable */
    public function byHost(): array
    {
        $issuer = (string) config('sbm-sso.issuer');
        $id = (string) config('sbm-sso.client_id');
        $secret = (string) config('sbm-sso.client_secret');
        if ($issuer === '' || $id === '' || $secret === '') {
            return [];
        }
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::acceptJson()->withBasicAuth($id, $secret)->connectTimeout(3)->timeout(4)->get($issuer.'/api/sso/branches');
            $branches = $response->successful() ? $response->json('data') : null;
        } catch (ConnectionException) {
            $response = $branches = null;
        }
        if (! is_array($branches)) {
            Log::warning('Portal branch names unavailable', ['status' => $response?->status()]);
            $names = Cache::get(self::LAST_GOOD_KEY, []);
            Cache::put(self::CACHE_KEY, $names, 60); // try the portal again in a minute

            return $names;
        }

        $names = [];
        foreach ($branches as $branch) {
            if (! is_string($branch['name'] ?? null) || ! is_array($branch['applications'] ?? null)) {
                continue;
            }
            foreach ($branch['applications'] as $application) {
                if ($host = self::host($application['url'] ?? null)) {
                    $names[$host] = $branch['name'];
                }
            }
        }
        Cache::put(self::CACHE_KEY, $names, self::FRESH_SECONDS);
        Cache::forever(self::LAST_GOOD_KEY, $names);

        return $names;
    }

    public static function host(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }
}
