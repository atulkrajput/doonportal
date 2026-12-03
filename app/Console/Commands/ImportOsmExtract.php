<?php

namespace App\Console\Commands;

use App\Models\AiRun;
use App\Services\AI\AiSettings;
use App\Services\DataEngine\Osm\OsmImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Imports Dehradun businesses from a Geofabrik OpenStreetMap extract into
 * Admin > AI discoveries. Run once by hand, then monthly from the scheduler
 * (routes/console.php) with --download to pick up new places.
 */
class ImportOsmExtract extends Command
{
    protected $signature = 'doon:osm-import
        {file? : Path to an .osm.pbf extract (default: config discovery.import.path)}
        {--download : Download the latest extract first (config discovery.import.url)}
        {--dry-run : Count what would be queued; write nothing}
        {--scheduled : The monthly refresh; skipped while discovery is switched off}
        {--no-crop : Do not crop with osmium even when it is installed}';

    protected $description = 'Import Dehradun businesses from an OpenStreetMap .osm.pbf extract into the review queue';

    public function handle(OsmImport $import, AiSettings $settings): int
    {
        if ($this->option('scheduled') && ! $settings->get('discovery_enabled')) {
            $this->info('Discovery is switched off (Admin > AI settings); monthly import skipped.');

            return self::SUCCESS;
        }
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $path = (string) ($this->argument('file') ?: config('discovery.import.path'));
        if ($this->option('download')) {
            try {
                $this->download((string) config('discovery.import.url'), $path);
            } catch (Throwable $e) {
                $this->error('Download failed: '.$e->getMessage());

                return self::FAILURE;
            }
        }
        if (! is_file($path)) {
            $this->error("No extract at {$path}. Download one (see README: OpenStreetMap import) or pass --download.");

            return self::FAILURE;
        }

        [$source, $cropped] = $this->option('no-crop') ? [$path, false] : $this->crop($path);
        $this->info('Reading '.$source.' ('.number_format(filesize($source) / 1048576, 1).' MB)'.($cropped ? ', cropped to Dehradun by osmium' : '').'…');

        $started = microtime(true);
        $result = $import->import($source, (bool) $this->option('dry-run'), $cropped ? 'cropped by osmium' : null);
        if ($cropped) {
            @unlink($source);
        }

        $this->table(['Category', 'Queued', 'Known OSM id', 'Already listed'], collect($result['stats'])->sortKeys()
            ->map(fn ($s, $slug) => [$slug, $s['queued'], $s['skipped_known'], $s['skipped_existing']])->values()->all());
        $this->line(sprintf('%s %d new place(s); %d skipped by OpenStreetMap id; %d already listed (name nearby or phone). %d places read in %ds.',
            $this->option('dry-run') ? 'Would queue' : 'Queued', $result['queued'], $result['skipped_known'], $result['skipped_existing'],
            $result['read']['emitted'] ?? 0, (int) (microtime(true) - $started)));

        if ($result['error']) {
            $this->error($result['error']);

            return self::FAILURE;
        }
        if ($result['run'] instanceof AiRun) {
            $this->info("Run {$result['run']->id}: {$result['run']->status}. Descriptions are written by the nightly run; review in Admin > AI discoveries.");
        }

        return self::SUCCESS;
    }

    private function download(string $url, string $path): void
    {
        File::ensureDirectoryExists(dirname($path));
        $partial = $path.'.part';
        $this->info("Downloading {$url}…");
        $response = Http::withHeaders(['User-Agent' => config('discovery.user_agent')])
            ->timeout(3600)->withOptions(['sink' => $partial])->get($url);
        if (! $response->successful()) {
            @unlink($partial);
            throw new \RuntimeException("HTTP {$response->status()}");
        }
        rename($partial, $path);
        $this->info('Saved '.number_format(filesize($path) / 1048576, 1).' MB to '.$path);
    }

    /**
     * Crop the extract to the Dehradun box with osmium-tool when it is installed
     * (seconds, instead of reading the whole region in PHP).
     *
     * @return array{0: string, 1: bool} the file to read, and whether it is a temporary crop
     */
    private function crop(string $path): array
    {
        $binary = (string) config('discovery.import.osmium');
        $resolved = is_file($binary) ? $binary : (new ExecutableFinder)->find($binary);
        if ($resolved === null) {
            $this->line('osmium-tool not found: reading the whole extract in PHP (slower; install osmium-tool to speed this up).');

            return [$path, false];
        }

        [$south, $west, $north, $east] = config('discovery.bbox');
        $out = dirname($path).'/dehradun-crop-'.getmypid().'.osm.pbf';
        $process = new Process([$resolved, 'extract', '--bbox', "{$west},{$south},{$east},{$north}", '--strategy', 'complete_ways', '--overwrite', '-o', $out, $path]);
        $process->setTimeout(1800);
        $process->run();
        if (! $process->isSuccessful() || ! is_file($out)) {
            $this->warn('osmium could not crop the extract ('.trim($process->getErrorOutput()).'); reading the whole file instead.');
            @unlink($out);

            return [$path, false];
        }

        return [$out, true];
    }
}
