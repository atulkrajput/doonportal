<?php

namespace Tests\Feature\DataEngine;

use App\Models\AiDiscovery;
use App\Models\AiRun;
use App\Models\Business;
use App\Notifications\DiscoveryRunAlert;
use App\Services\DataEngine\Osm\PbfReader;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Support\PbfWriter;

class OsmImportTest extends AdminTestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        config([
            'discovery.categories' => [
                'cafes' => ['osm' => ['amenity=cafe'], 'search' => 'cafes'],
                'clinics' => ['osm' => ['amenity=clinic'], 'search' => 'clinics'],
            ],
            'discovery.import.osmium' => 'definitely-not-installed-osmium',
            'discovery.alerts.mail_to' => ['ops@example.test'],
        ]);
        $this->file = tempnam(sys_get_temp_dir(), 'pbf');
        Notification::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /**
     * Dehradun box is 30.24–30.43 N, 77.92–78.14 E (config/discovery.php).
     */
    private function extract(array $extraNodes = [], array $ways = []): void
    {
        PbfWriter::write($this->file, [
            ['id' => 1, 'lat' => 30.3301, 'lon' => 78.0501, 'tags' => ['amenity' => 'cafe', 'name' => 'Hillside Brew', 'phone' => '098765 43210', 'opening_hours' => 'Mo-Su 09:00-21:00']],
            ['id' => 2, 'lat' => 30.3100, 'lon' => 78.0200, 'tags' => ['amenity' => 'clinic', 'name' => 'Doon Family Clinic']],
            ['id' => 3, 'lat' => 30.3500, 'lon' => 78.0700, 'tags' => ['amenity' => 'cafe']],                          // no name
            ['id' => 4, 'lat' => 29.9450, 'lon' => 78.1640, 'tags' => ['amenity' => 'cafe', 'name' => 'Haridwar Cafe']], // outside Dehradun
            ['id' => 5, 'lat' => 30.3200, 'lon' => 78.0400, 'tags' => ['shop' => 'bakery', 'name' => 'Not A Category Here']],
            // Corners of a building outline drawn as a way.
            ['id' => 10, 'lat' => 30.3400, 'lon' => 78.0600],
            ['id' => 11, 'lat' => 30.3402, 'lon' => 78.0600],
            ['id' => 12, 'lat' => 30.3402, 'lon' => 78.0604],
            ['id' => 13, 'lat' => 30.3400, 'lon' => 78.0604],
            ...$extraNodes,
        ], [
            ['id' => 900, 'refs' => [10, 11, 12, 13, 10], 'tags' => ['amenity' => 'cafe', 'name' => 'Outline Cafe', 'building' => 'yes']],
            ['id' => 901, 'refs' => [10, 11, 12, 13, 10], 'tags' => ['building' => 'yes']],
            ...$ways,
        ]);
    }

    public function test_the_reader_decodes_tagged_nodes_and_places_ways_at_their_centre(): void
    {
        $this->extract();
        $found = [];
        $stats = app(PbfReader::class)->read($this->file, config('discovery.bbox'), fn (array $t) => isset($t['amenity']), function ($e) use (&$found) {
            $found["{$e['type']}/{$e['id']}"] = $e;
        });

        $this->assertSame(['node/1', 'node/2', 'node/3', 'way/900'], array_keys($found), 'Haridwar is outside the box; untagged corners are not emitted');
        $this->assertEqualsWithDelta(30.3301, $found['node/1']['lat'], 1e-7);
        $this->assertEqualsWithDelta(78.0501, $found['node/1']['lon'], 1e-7);
        $this->assertSame('Hillside Brew', $found['node/1']['tags']['name']);
        $this->assertEqualsWithDelta(30.3401, $found['way/900']['lat'], 1e-6, 'average of the four distinct corners');
        $this->assertEqualsWithDelta(78.0602, $found['way/900']['lon'], 1e-6);
        $this->assertSame(9, $stats['nodes']);
        $this->assertSame(2, $stats['ways']);
    }

    public function test_the_reader_refuses_a_file_that_is_not_pbf(): void
    {
        file_put_contents($this->file, '<osm version="0.6"></osm>');

        $this->expectException(\RuntimeException::class);
        app(PbfReader::class)->read($this->file, config('discovery.bbox'), fn () => true, fn () => null);
    }

    public function test_import_queues_new_dehradun_businesses_and_dedupes_by_osm_id_then_name_and_proximity(): void
    {
        $this->extract([
            ['id' => 6, 'lat' => 30.3150, 'lon' => 78.0300, 'tags' => ['amenity' => 'cafe', 'name' => 'Old Town Cafe']],          // listed nearby, same name
            ['id' => 7, 'lat' => 30.4000, 'lon' => 78.1000, 'tags' => ['amenity' => 'cafe', 'name' => 'Old Town Cafe']],          // same name, far away: a different place
            ['id' => 8, 'lat' => 30.3600, 'lon' => 78.0800, 'tags' => ['amenity' => 'cafe', 'name' => 'Phone Twin', 'phone' => '+91 98765 11111']],
            ['id' => 9, 'lat' => 30.3700, 'lon' => 78.0900, 'tags' => ['amenity' => 'cafe', 'name' => 'Was Rejected']],
            ['id' => 14, 'lat' => 30.3800, 'lon' => 78.1100, 'tags' => ['amenity' => 'cafe', 'name' => 'Listed From OSM Before']],
        ]);
        Business::factory()->create(['name' => 'Old Town Cafe', 'latitude' => 30.3151, 'longitude' => 78.0301, 'phone' => null]);
        Business::factory()->create(['name' => 'Someone Else', 'phone' => '+91 98765 11111']);
        Business::factory()->create(['name' => 'Renamed On DoonPortal', 'latitude' => 30.2500, 'longitude' => 77.9300, 'phone' => null])
            ->forceFill(['metadata' => ['osm_id' => 'node/14']])->save();
        AiDiscovery::forceCreate(['source' => 'osm', 'external_id' => 'node/9', 'name' => 'Was Rejected', 'data' => [], 'status' => 'REJECTED']);

        $this->artisan('doon:osm-import', ['file' => $this->file])->assertSuccessful();

        $run = AiRun::where('trigger', 'import')->sole();
        $this->assertSame(AiRun::COMPLETED, $run->status);
        $queued = AiDiscovery::where('status', 'PENDING')->orderBy('name')->get();
        $this->assertSame(['Doon Family Clinic', 'Hillside Brew', 'Old Town Cafe', 'Outline Cafe'], $queued->pluck('name')->all());
        $this->assertSame('node/7', $queued->firstWhere('name', 'Old Town Cafe')->external_id, 'only the far-away one');
        $this->assertSame(4, $run->found_count);
        $this->assertSame(2, $run->stats['cafes']['skipped_known'], 'rejected before, and a listing made from node/14');
        $this->assertSame(2, $run->stats['cafes']['skipped_existing'], 'same name nearby, and same phone');

        $hillside = $queued->firstWhere('name', 'Hillside Brew');
        $this->assertSame('cafes', $hillside->load('category')->category->slug);
        $this->assertSame('+919876543210', $hillside->data['phone']);
        $this->assertCount(7, $hillside->data['hours']);
        $this->assertNull($hillside->data['description'], 'no AI during the import: the nightly run describes');
        $this->assertSame('https://www.openstreetmap.org/node/1', $hillside->evidence['url']);
        $this->assertSame(['healthcare'], $queued->firstWhere('name', 'Doon Family Clinic')->ai['flags']);
        $this->assertSame(0, Business::where('name', 'Hillside Brew')->count(), 'nothing is published by the import');
        Notification::assertNothingSent();
    }

    public function test_the_monthly_refresh_only_adds_new_places_and_alerts_when_nothing_is_new(): void
    {
        $this->extract();
        $this->artisan('doon:osm-import', ['file' => $this->file])->assertSuccessful();
        $this->assertSame(3, AiDiscovery::count(), 'two cafes (one a building outline) and a clinic');

        // Next month: the same file plus one new cafe.
        $this->extract([['id' => 20, 'lat' => 30.3000, 'lon' => 78.0000, 'tags' => ['amenity' => 'cafe', 'name' => 'New This Month']]]);
        $this->artisan('doon:osm-import', ['file' => $this->file])->assertSuccessful();
        $this->assertSame(4, AiDiscovery::count());
        $this->assertSame(1, AiRun::where('trigger', 'import')->latest('created_at')->orderByDesc('id')->first()->found_count);

        // A month with nothing new is completed but alerted on.
        $this->artisan('doon:osm-import', ['file' => $this->file])->assertSuccessful();
        $last = AiRun::where('trigger', 'import')->latest('created_at')->orderByDesc('id')->first();
        $this->assertSame(AiRun::COMPLETED, $last->status);
        $this->assertNotNull($last->alerted_at);
        Notification::assertSentOnDemand(DiscoveryRunAlert::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === ['ops@example.test']
            && str_contains($n->subject, 'OpenStreetMap import added nothing'));
    }

    public function test_a_dry_run_writes_nothing_and_a_broken_file_fails_the_run_with_an_alert(): void
    {
        $this->extract();
        $this->artisan('doon:osm-import', ['file' => $this->file, '--dry-run' => true])
            ->expectsOutputToContain('Would queue 3 new place(s)')->assertSuccessful();
        $this->assertSame(0, AiDiscovery::count());
        $this->assertSame(0, AiRun::count());

        file_put_contents($this->file, substr((string) file_get_contents($this->file), 0, 40));
        $this->artisan('doon:osm-import', ['file' => $this->file])->assertFailed();
        $run = AiRun::sole();
        $this->assertSame(AiRun::FAILED, $run->status);
        $this->assertStringContainsString('Truncated', $run->error);
        Notification::assertSentOnDemand(DiscoveryRunAlert::class, fn ($n) => str_contains($n->subject, 'failed'));
    }

    public function test_download_saves_the_extract_then_imports_it(): void
    {
        $this->extract();
        $bytes = (string) file_get_contents($this->file);
        $target = sys_get_temp_dir().'/doon-osm-test-'.uniqid().'/extract.osm.pbf';
        config(['discovery.import.path' => $target, 'discovery.import.url' => 'https://download.example/central-zone-latest.osm.pbf']);
        Http::fake(['download.example/*' => Http::response($bytes)]);

        $this->artisan('doon:osm-import --download')->assertSuccessful();

        $this->assertFileExists($target);
        $this->assertSame(3, AiDiscovery::count());
        @unlink($target);
        @rmdir(dirname($target));
    }

    public function test_the_scheduled_refresh_is_skipped_while_discovery_is_off(): void
    {
        $this->artisan('doon:osm-import --scheduled')->expectsOutputToContain('monthly import skipped')->assertSuccessful();
        $this->assertSame(0, AiRun::count());
    }
}
