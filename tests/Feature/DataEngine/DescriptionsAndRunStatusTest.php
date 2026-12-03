<?php

namespace Tests\Feature\DataEngine;

use App\Enums\ClaimStatus;
use App\Enums\RoleName;
use App\Models\AiDiscovery;
use App\Models\AiRun;
use App\Models\AnalyticsEvent;
use App\Models\Business;
use App\Models\BusinessClaim;
use App\Models\Category;
use App\Models\User;
use App\Notifications\DiscoveryRunAlert;
use App\Services\AI\AiSettings;
use App\Services\DataEngine\Alerts\AlertChannel;
use App\Services\DataEngine\OverpassClient;
use Database\Seeders\CategorySeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Admin\AdminTestCase;

class DescriptionsAndRunStatusTest extends AdminTestCase
{
    /** Whether the fake AI answers (false = HTTP 500). */
    private bool $aiUp = true;

    private int $aiCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CategorySeeder::class);
        config([
            'ai.default' => 'groq',
            'discovery.pause_ms' => 0,
            'discovery.categories' => ['cafes' => ['osm' => ['amenity=cafe'], 'search' => 'cafes']],
            'discovery.alerts.mail_to' => ['ops@example.test'],
        ]);
        Notification::fake();
        Http::fake(['api.groq.com/*' => fn (Request $r) => $this->groqReply($r)]);
        Http::preventStrayRequests();
    }

    private function groqReply(Request $request)
    {
        $this->aiCalls++;
        if (! $this->aiUp) {
            return Http::response(['error' => ['message' => 'overloaded']], 500);
        }
        $user = $request['messages'][1]['content'];
        $facts = json_decode(substr($user, strpos($user, '[')), true);

        return Http::response([
            'model' => 'llama-test',
            'choices' => [['message' => ['content' => json_encode(['items' => array_map(fn ($f) => [
                'id' => $f['id'], 'description' => "{$f['name']} is a place in Dehradun.", 'confidence' => 0.8, 'flags' => [],
            ], $facts)])]]],
            'usage' => ['prompt_tokens' => 80, 'completion_tokens' => 20],
        ]);
    }

    private function configure(array $values = []): void
    {
        app(AiSettings::class)->update(array_merge([
            'provider' => 'groq', 'groq_model' => 'llama-test', 'openai_model' => 'gpt-4o-mini',
            'discovery_enabled' => true, 'per_category_limit' => 2, 'use_web_search' => false,
            'groq_api_key' => 'gsk_secret_value_1234',
        ], $values));
    }

    private function pending(string $name, ?string $description = null, string $id = '1'): AiDiscovery
    {
        return AiDiscovery::forceCreate([
            'source' => 'osm', 'external_id' => "node/{$id}", 'name' => $name, 'status' => 'PENDING',
            'category_id' => Category::firstWhere('slug', 'cafes')->id,
            'data' => ['description' => $description, 'locality' => 'Rajpur Road', 'latitude' => 30.33, 'longitude' => 78.05, 'amenities' => []],
            'evidence' => ['url' => "https://www.openstreetmap.org/node/{$id}", 'tags' => ['amenity' => 'cafe', 'name' => $name]],
            'ai' => ['flags' => []],
        ]);
    }

    private function lastRun(): AiRun
    {
        return AiRun::latest('created_at')->orderByDesc('id')->first();
    }

    public function test_a_find_without_a_description_is_approved_as_a_draft_and_published_once_described(): void
    {
        $this->configure();
        $discovery = $this->pending('Quiet Corner Cafe');
        $this->actingAsRole(RoleName::Admin);

        $this->postJson("/api/v1/admin/ai/discoveries/{$discovery->id}/approve")->assertOk();

        $business = Business::firstWhere('name', 'Quiet Corner Cafe');
        $this->assertFalse($business->is_published, 'never published without a description');
        $this->assertTrue($business->needs_description);
        $this->assertStringContainsString('Saved as a draft', $discovery->fresh()->review_notes);
        $this->getJson('/api/v1/businesses')->assertJsonMissing(['name' => 'Quiet Corner Cafe']);

        // The next nightly run writes the description and publishes it.
        $this->artisan('doon:discover --scheduled')->assertSuccessful();

        $business->refresh();
        $this->assertTrue($business->is_published);
        $this->assertFalse($business->needs_description);
        $this->assertSame('Quiet Corner Cafe is a place in Dehradun.', $business->description);
        $run = $this->lastRun();
        $this->assertSame(AiRun::COMPLETED, $run->status);
        $this->assertSame(1, $run->published_count);
        $this->assertNotNull($this->lastAudit('business.published_with_description'));
        Notification::assertNothingSent();
    }

    public function test_described_finds_are_still_published_straight_away(): void
    {
        $this->configure();
        $discovery = $this->pending('Ready Cafe', 'A cafe on Rajpur Road.');
        $this->actingAsRole(RoleName::Admin);

        $this->postJson("/api/v1/admin/ai/discoveries/{$discovery->id}/approve")->assertOk();

        $this->assertTrue(Business::firstWhere('name', 'Ready Cafe')->is_published);
    }

    public function test_the_nightly_run_describes_queued_finds_in_batches_and_retries_when_the_ai_is_down(): void
    {
        $this->configure();
        config(['discovery.describe_batch' => 2]);
        foreach (['Alpha Cafe', 'Beta Cafe', 'Gamma Cafe'] as $i => $name) {
            $this->pending($name, null, (string) ($i + 1));
        }
        $this->pending('Already Described', 'Has one.', '9');

        // AI down: nothing is written, the run is degraded and staff are alerted.
        $this->aiUp = false;
        $this->artisan('doon:discover --scheduled')->assertSuccessful();
        $run = $this->lastRun();
        $this->assertSame(AiRun::DEGRADED, $run->status);
        $this->assertStringContainsString('3 description(s) skipped', $run->error);
        $this->assertNull(AiDiscovery::firstWhere('name', 'Alpha Cafe')->data['description']);
        Notification::assertSentOnDemand(DiscoveryRunAlert::class, fn ($n) => str_contains($n->subject, 'degraded'));

        // Next night the AI is back: all three are described, two calls of up to two.
        $this->aiUp = true;
        $this->aiCalls = 0;
        $this->artisan('doon:discover --scheduled')->assertSuccessful();
        $run = $this->lastRun();
        $this->assertSame(AiRun::COMPLETED, $run->status);
        $this->assertSame(3, $run->described_count);
        $this->assertSame(2, $this->aiCalls);
        $this->assertSame('Gamma Cafe is a place in Dehradun.', AiDiscovery::firstWhere('name', 'Gamma Cafe')->data['description']);
        $this->assertSame('Has one.', AiDiscovery::firstWhere('name', 'Already Described')->data['description']);
    }

    public function test_an_empty_run_makes_no_ai_call_and_alerts_that_it_added_nothing(): void
    {
        $this->configure();

        $this->artisan('doon:discover --scheduled')->assertSuccessful();

        $run = $this->lastRun();
        $this->assertSame(0, $this->aiCalls);
        $this->assertSame(0, $run->ai_tokens);
        $this->assertSame(AiRun::COMPLETED, $run->status);
        $this->assertNotNull($run->alerted_at);
        Notification::assertSentOnDemand(DiscoveryRunAlert::class, function (DiscoveryRunAlert $n, array $channels, $notifiable) {
            return $notifiable->routes['mail'] === ['ops@example.test'] && str_contains($n->subject, 'Discovery run added nothing (0 added)');
        });
    }

    public function test_finds_that_keep_getting_no_description_stop_being_retried(): void
    {
        $this->configure();
        config(['discovery.describe_attempts' => 2]);
        $this->pending('Thin Facts');
        Http::swap(new Factory);
        Http::fake(['api.groq.com/*' => function () {
            $this->aiCalls++;

            return Http::response(['model' => 'm', 'choices' => [['message' => ['content' => json_encode(['items' => [['id' => 1, 'description' => '', 'confidence' => 0.4, 'flags' => []]]])]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]]);
        }]);

        $this->artisan('doon:discover --scheduled');
        $this->artisan('doon:discover --scheduled');
        $this->artisan('doon:discover --scheduled');

        $this->assertSame(2, $this->aiCalls, 'tried twice, then left for staff to write');
        $this->assertSame(2, AiDiscovery::sole()->ai['describe_attempts']);
    }

    public function test_backfill_describes_last_months_listings_that_went_out_without_one(): void
    {
        $this->configure();
        $this->travelTo(Carbon::parse('2026-12-03 10:00', 'Asia/Kolkata'));
        $november = fn (string $name, ?string $description) => Business::factory()->create([
            'name' => $name, 'description' => $description, 'is_published' => true, 'created_at' => Carbon::parse('2026-11-14 12:00', 'Asia/Kolkata'),
        ]);
        $bare = $november('Bare Bakery', null);
        $blank = $november('Blank Books', '');
        $fine = $november('Fine Florist', 'Already described.');
        $october = Business::factory()->create(['name' => 'October Optician', 'description' => null, 'is_published' => true, 'created_at' => Carbon::parse('2026-10-14', 'Asia/Kolkata')]);

        $this->artisan('doon:describe-backfill --dry-run')->expectsOutputToContain('2 published listing(s) from November 2026')->assertSuccessful();
        $this->assertSame(0, $this->aiCalls);

        $this->artisan('doon:describe-backfill')->assertSuccessful();

        $this->assertSame('Bare Bakery is a place in Dehradun.', $bare->fresh()->description);
        $this->assertSame('Blank Books is a place in Dehradun.', $blank->fresh()->description);
        $this->assertSame('Already described.', $fine->fresh()->description);
        $this->assertNull($october->fresh()->description, 'only the chosen month');
        $run = AiRun::where('trigger', 'backfill')->sole();
        $this->assertSame(AiRun::COMPLETED, $run->status);
        $this->assertSame(2, $run->described_count);
        $this->assertSame(100, $run->ai_tokens, 'one batch');
        $this->assertNotNull($this->lastAudit('business.description_backfilled'));
    }

    public function test_backfill_can_take_listings_it_could_not_describe_offline_until_the_nightly_run_does(): void
    {
        $this->configure();
        $listing = Business::factory()->create(['name' => 'Offline Oven', 'description' => null, 'is_published' => true, 'created_at' => Carbon::parse('2026-11-20', 'Asia/Kolkata')]);
        $this->aiUp = false;

        $this->artisan('doon:describe-backfill --month=2026-11 --draft-missing')->assertSuccessful();

        $listing->refresh();
        $this->assertFalse($listing->is_published);
        $this->assertTrue($listing->needs_description);
        $this->assertSame(AiRun::DEGRADED, AiRun::where('trigger', 'backfill')->sole()->status);

        $this->aiUp = true;
        $this->artisan('doon:discover --scheduled')->assertSuccessful();
        $this->assertTrue($listing->fresh()->is_published);
        $this->assertSame('Offline Oven is a place in Dehradun.', $listing->fresh()->description);
    }

    public function test_a_crashed_run_is_failed_and_alerted(): void
    {
        $this->configure();
        config(['discovery.categories' => 'not-an-array']);

        $this->artisan('doon:discover --scheduled')->assertFailed();

        $run = $this->lastRun();
        $this->assertSame(AiRun::FAILED, $run->status);
        Notification::assertSentOnDemand(DiscoveryRunAlert::class, fn ($n) => str_contains($n->subject, 'failed'));
    }

    public function test_alerts_go_to_staff_who_manage_ai_when_no_address_is_configured_and_extra_channels_plug_in(): void
    {
        $this->configure();
        config(['discovery.alerts.mail_to' => [], 'discovery.alerts.channels' => ['mail', 'log', RecordingChannel::class, 'Nope\\Missing']]);
        $admin = $this->userWithRole(RoleName::Admin);
        $this->userWithRole(RoleName::Moderator);
        RecordingChannel::$sent = [];

        $this->artisan('doon:discover --scheduled')->assertSuccessful();

        Notification::assertSentOnDemand(DiscoveryRunAlert::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === [$admin->email]);
        $this->assertCount(1, RecordingChannel::$sent);
        $this->assertStringContainsString('added nothing', RecordingChannel::$sent[0]);
    }

    public function test_overpass_retries_with_backoff_and_caches_its_answer(): void
    {
        config(['discovery.overpass.attempts' => 3, 'discovery.overpass.cache_hours' => 24, 'discovery.overpass_urls' => ['https://overpass-api.de/api/interpreter', 'https://mirror.example/api']]);
        $calls = 0;
        Http::swap(new Factory);
        Http::fake([
            'overpass-api.de/*' => function () use (&$calls) {
                $calls++;

                return $calls < 3 ? Http::response('busy', 504) : Http::response(['elements' => [['type' => 'node', 'id' => 1, 'lat' => 30.3, 'lon' => 78.0, 'tags' => ['amenity' => 'cafe', 'name' => 'Third Try Cafe']]]]);
            },
            'mirror.example/*' => Http::response('should not be needed', 500),
        ]);
        $client = app(OverpassClient::class);

        $first = $client->find(['amenity=cafe'], config('discovery.bbox'));
        $this->assertSame('Third Try Cafe', $first[0]['tags']['name']);
        $this->assertSame(3, $calls, 'the same server, retried');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'mirror.example'));

        $again = $client->find(['amenity=cafe'], config('discovery.bbox'));
        $this->assertSame($first, $again);
        $this->assertSame(3, $calls, 'second answer from the cache');
    }

    public function test_the_listings_report_counts_added_visited_and_claimed_and_says_when_search_console_is_not_connected(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 10:00', 'Asia/Kolkata'));
        $nov = Carbon::parse('2026-11-10 12:00', 'Asia/Kolkata');
        [$a, $b] = Business::factory()->count(2)->create(['created_at' => $nov]);
        Business::factory()->create(['created_at' => $nov])->forceFill(['needs_description' => true])->save();
        Business::factory()->create(['created_at' => Carbon::parse('2026-12-01 09:00', 'Asia/Kolkata')]);
        foreach ([$a, $a, $b] as $visited) {
            AnalyticsEvent::forceCreate(['name' => 'business_viewed', 'entity_type' => 'business', 'entity_id' => $visited->id, 'created_at' => $nov]);
        }
        $user = User::factory()->create();
        BusinessClaim::forceCreate(['business_id' => $a->id, 'user_id' => $user->id, 'status' => ClaimStatus::Approved->value, 'reviewed_at' => $nov, 'claimant_role' => 'Owner']);

        $this->actingAsRole(RoleName::Admin);
        $months = collect($this->getJson('/api/v1/admin/ai/report?months=2')->assertOk()
            ->assertJsonPath('data.search_console.connected', false)
            ->json('data.months'))->keyBy('month');

        $this->assertSame(['2026-11', '2026-12'], $months->keys()->all());
        $this->assertSame(3, $months['2026-11']['added']);
        $this->assertSame(1, $months['2026-11']['added_drafts']);
        $this->assertNull($months['2026-11']['indexed'], 'not connected');
        $this->assertSame(2, $months['2026-11']['visited'], 'distinct listings');
        $this->assertSame(1, $months['2026-11']['claimed']);
        $this->assertSame(1, $months['2026-12']['added']);

        $this->actingAsRole(RoleName::Moderator);
        $this->getJson('/api/v1/admin/ai/report')->assertForbidden();
    }
}

class RecordingChannel implements AlertChannel
{
    /** @var list<string> */
    public static array $sent = [];

    public function send(AiRun $run, string $subject, string $body): void
    {
        self::$sent[] = $subject;
    }
}
