<?php

namespace App\Services\DataEngine\Osm;

use App\Enums\CategoryType;
use App\Models\AiDiscovery;
use App\Models\AiRun;
use App\Models\Category;
use App\Services\AuditLogger;
use App\Services\DataEngine\Alerts\DiscoveryAlerts;
use App\Services\DataEngine\DuplicateFinder;
use App\Services\DataEngine\RunLog;
use App\Services\DataEngine\RunOutcome;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Imports businesses from an OpenStreetMap extract (.osm.pbf) into the
 * review queue, replacing the daily Overpass queries. Only named places
 * inside Dehradun's bounding box that carry one of the category tags in
 * config/discovery.php are taken. Each is deduplicated against what we
 * already have: by OpenStreetMap id (queued before in any status, or a
 * listing created from it), then by phone or a similar name close by.
 *
 * No AI is used here: the nightly run writes descriptions for the queued
 * finds a batch at a time, and nothing is published without one.
 */
class OsmImport
{
    public function __construct(
        private readonly PbfReader $reader,
        private readonly OsmCandidate $candidates,
        private readonly DuplicateFinder $duplicates,
        private readonly RunLog $log,
        private readonly AuditLogger $audit,
        private readonly DiscoveryAlerts $alerts,
    ) {}

    /**
     * @param  bool  $dryRun  count what would be queued, write nothing (no run is recorded)
     * @return array{run: ?AiRun, stats: array<string, array<string, mixed>>, read: array<string, int>, queued: int, skipped_known: int, skipped_existing: int}
     */
    public function import(string $path, bool $dryRun = false, ?string $note = null): array
    {
        $run = null;
        if (! $dryRun) {
            $run = new AiRun(['trigger' => 'import']);
            $run->forceFill(['status' => AiRun::RUNNING, 'started_at' => now()])->save();
            $this->log->forRun($run);
            $this->log->write('run', 'Started: OpenStreetMap extract import from '.basename($path).($note ? " ({$note})" : '').'.');
        }

        $categories = $this->categoryTags();
        $stats = [];
        $totals = ['queued' => 0, 'skipped_known' => 0, 'skipped_existing' => 0];
        $read = [];
        $error = null;

        try {
            if ($categories === []) {
                throw new \RuntimeException('No active business categories have OpenStreetMap tags (config/discovery.php).');
            }
            $read = $this->reader->read($path, config('discovery.bbox'),
                fn (array $tags) => filled($tags['name'] ?? null) && $this->categoryFor($tags, $categories) !== null,
                function (array $element) use ($categories, $run, $dryRun, &$stats, &$totals) {
                    $category = $this->categoryFor($element['tags'], $categories);
                    $stat = &$stats[$category['slug']];
                    $stat ??= ['queued' => 0, 'osm' => 0, 'web' => 0, 'skipped_known' => 0, 'skipped_existing' => 0, 'errors' => []];

                    $candidate = $this->candidates->fromElement($element);
                    if ($candidate === null) {
                        return;
                    }
                    if ($this->duplicates->knownOsmId($candidate['external_id'])) {
                        $stat['skipped_known']++;
                        $totals['skipped_known']++;

                        return;
                    }
                    $facts = $candidate['data'] + ['name' => $candidate['name'], 'osm_id' => $candidate['external_id']];
                    if ($this->duplicates->existingBusiness($facts) !== null) {
                        $stat['skipped_existing']++;
                        $totals['skipped_existing']++;

                        return;
                    }

                    $id = $dryRun ? (string) Str::ulid() : $this->queue($run, $category['id'], $category['slug'], $candidate);
                    $this->duplicates->remember($id, $facts);
                    $stat['queued']++;
                    $stat['osm']++;
                    $totals['queued']++;
                });
        } catch (Throwable $e) {
            Log::error('OpenStreetMap import failed', ['run' => $run?->id, 'error' => $e->getMessage()]);
            $this->log->write('run', 'Failed: '.$e->getMessage(), 'error');
            $error = Str::limit($e->getMessage(), 1000);
        }

        if ($run) {
            $run->forceFill([
                'status' => RunOutcome::status($error !== null, false, false, 0),
                'error' => $error,
                'stats' => $stats,
                'found_count' => $totals['queued'],
                'finished_at' => now(),
            ])->save();
            $this->log->write('run', sprintf('Finished (%s): %d places read, %d queued, %d already queued or listed by OpenStreetMap id, %d already listed (name nearby or phone).',
                $run->status, $read['emitted'] ?? 0, $totals['queued'], $totals['skipped_known'], $totals['skipped_existing']));
            $this->log->forRun(null);
            $this->audit->log('ai.osm_import', $run, null, ['status' => $run->status, 'found' => $run->found_count, 'file' => basename($path)]);
            $this->alerts->afterRun($run);
        }

        return ['run' => $run, 'stats' => $stats, 'read' => $read, ...$totals, 'error' => $error];
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function queue(AiRun $run, string $categoryId, string $slug, array $candidate): string
    {
        $sensitive = in_array($slug, config('discovery.sensitive_categories'), true);
        $discovery = new AiDiscovery([
            'source' => 'osm',
            'external_id' => $candidate['external_id'],
            'category_id' => $categoryId,
            'name' => $candidate['name'],
            'data' => $candidate['data'] + ['image' => null],
            'evidence' => $candidate['evidence'],
            'ai' => ['flags' => $sensitive ? ['healthcare'] : [], 'imported_from' => 'extract'],
        ]);
        $discovery->run()->associate($run);
        $discovery->save();

        return $discovery->id;
    }

    /**
     * Active business categories with their OpenStreetMap tags, in config order.
     *
     * @return list<array{id: string, slug: string, tags: list<string>}>
     */
    private function categoryTags(): array
    {
        $map = (array) config('discovery.categories');
        $ids = Category::query()->where('type', CategoryType::Business->value)->active()
            ->whereIn('slug', array_keys($map))->pluck('id', 'slug');

        $out = [];
        foreach ($map as $slug => $where) {
            if (isset($ids[$slug]) && ! empty($where['osm'])) {
                $out[] = ['id' => $ids[$slug], 'slug' => $slug, 'tags' => $where['osm']];
            }
        }

        return $out;
    }

    /**
     * The first category (in config order) whose tags the element carries.
     *
     * @param  array<string, string>  $tags
     * @param  list<array{id: string, slug: string, tags: list<string>}>  $categories
     * @return array{id: string, slug: string, tags: list<string>}|null
     */
    private function categoryFor(array $tags, array $categories): ?array
    {
        foreach ($categories as $category) {
            foreach ($category['tags'] as $tag) {
                [$key, $value] = explode('=', $tag, 2) + [1 => null];
                if (($tags[$key] ?? null) === $value) {
                    return $category;
                }
            }
        }

        return null;
    }
}
