<?php

namespace App\Services\DataEngine;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reads named places from OpenStreetMap through the Overpass API. The public
 * servers are shared and often busy (about one run in three failed), so a run
 * asks once for every category, retries each server with exponential backoff,
 * falls back to mirrors and caches answers. Off by default since the monthly
 * extract import (doon:osm-import) replaced the daily queries. Data © OpenStreetMap contributors (ODbL):
 * listings built from it credit OSM.
 */
class OverpassClient
{
    public function __construct(private readonly RunLog $log) {}

    /**
     * Named elements carrying any of the tags, inside the bounding box.
     *
     * @param  list<string>  $tags  "key=value"
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox  south, west, north, east
     * @return list<array{type: string, id: int, lat: ?float, lon: ?float, tags: array<string, string>}>
     */
    public function find(array $tags, array $bbox, int $max = 5000, ?\DateTimeInterface $deadline = null): array
    {
        $tags = array_values(array_unique($tags));
        if ($tags === []) {
            return [];
        }

        $box = implode(',', array_map(fn ($v) => (float) $v, $bbox));
        $clauses = collect($tags)->map(function (string $tag) use ($box) {
            [$key, $value] = array_pad(explode('=', $tag, 2), 2, null);
            if (! preg_match('/^[a-z_:]+$/', $key) || ! preg_match('/^[a-z_]+$/', (string) $value)) {
                throw new RuntimeException("Invalid OpenStreetMap tag [{$tag}] in config/discovery.php.");
            }

            return "nwr[\"{$key}\"=\"{$value}\"][\"name\"]({$box});";
        })->implode("\n");

        $query = "[out:json][timeout:180];\n(\n{$clauses}\n);\nout center tags {$max};";
        $response = $this->post($query, count($tags), $deadline);

        return collect($response['elements'] ?? [])
            ->filter(fn ($e) => is_array($e) && filled($e['tags']['name'] ?? null))
            ->map(fn (array $e) => [
                'type' => (string) $e['type'],
                'id' => (int) $e['id'],
                'lat' => isset($e['lat']) ? (float) $e['lat'] : (isset($e['center']['lat']) ? (float) $e['center']['lat'] : null),
                'lon' => isset($e['lon']) ? (float) $e['lon'] : (isset($e['center']['lon']) ? (float) $e['center']['lon'] : null),
                'tags' => array_map('strval', $e['tags']),
            ])
            ->values()->all();
    }

    /**
     * Does an element carry one of these "key=value" tags?
     *
     * @param  array{tags: array<string, string>}  $element
     * @param  list<string>  $tags
     */
    public static function matches(array $element, array $tags): bool
    {
        foreach ($tags as $tag) {
            [$key, $value] = array_pad(explode('=', $tag, 2), 2, null);
            if (($element['tags'][$key] ?? null) === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * A cached answer when there is one; otherwise each server in turn, each
     * retried with exponential backoff while it is busy.
     *
     * @return array<string, mixed>
     */
    private function post(string $query, int $tagCount, ?\DateTimeInterface $deadline): array
    {
        $hours = (int) config('discovery.overpass.cache_hours', 0);
        $cacheKey = 'overpass:'.sha1($query);
        if ($hours > 0 && is_array($cached = Cache::get($cacheKey))) {
            $this->log->write('osm', count($cached['elements'] ?? []).' places from the cached answer (under '.$hours.' hours old)');

            return $cached;
        }

        $json = $this->fetch($query, $tagCount, $deadline);
        if ($hours > 0) {
            Cache::put($cacheKey, $json, now()->addHours($hours));
        }

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $query, int $tagCount, ?\DateTimeInterface $deadline): array
    {
        $errors = [];
        $attempts = max(1, (int) config('discovery.overpass.attempts', 3));
        $pause = (int) config('discovery.pause_ms');
        foreach ((array) config('discovery.overpass_urls') as $i => $url) {
            $host = parse_url($url, PHP_URL_HOST);
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                // Backoff: pause, 2x, 4x... before each retry, and before moving to the next server.
                if ($attempt > 1 || $i > 0) {
                    usleep($pause * 1000 * (2 ** ($attempt - 1)));
                }
                // Never wait past the run's time limit.
                $timeout = 200;
                if ($deadline) {
                    $timeout = min($timeout, now()->diffInSeconds($deadline, false));
                    if ($timeout < 10) {
                        $errors[] = 'time limit reached';
                        $this->log->write('osm', "Skipped {$host}: the run's time limit is nearly up.", 'warning');

                        break 2;
                    }
                }
                $try = $attempts > 1 ? " (try {$attempt} of {$attempts})" : '';
                $started = hrtime(true);
                try {
                    $response = Http::timeout((int) $timeout)
                        ->withHeaders(['User-Agent' => config('discovery.user_agent')])
                        ->asForm()
                        ->post($url, ['data' => $query]);
                } catch (ConnectionException $e) {
                    $errors[] = "{$host}: no response";
                    $this->log->write('osm', "{$host}: no response{$try} (".Str::limit($e->getMessage(), 150).')', 'error', ['duration_ms' => $this->ms($started)]);

                    continue;
                }

                $json = $response->successful() ? $response->json() : null;
                if (is_array($json) && array_key_exists('elements', $json)) {
                    $this->log->write('osm', "{$host}: ".count($json['elements'])." places for {$tagCount} tag(s)", 'info',
                        ['http_status' => $response->status(), 'duration_ms' => $this->ms($started)]);

                    return $json;
                }
                $errors[] = "{$host}: HTTP {$response->status()}";
                $this->log->write('osm', "{$host}: HTTP {$response->status()}{$try} (server busy or error)", 'error',
                    ['http_status' => $response->status(), 'duration_ms' => $this->ms($started)]);
                // A refused query will not succeed on retry: try the next server.
                if ($response->status() === 400) {
                    break;
                }
            }
        }

        throw new RuntimeException('OpenStreetMap servers are busy ('.implode('; ', array_unique($errors)).').');
    }

    private function ms(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
