<?php

namespace App\Console\Commands;

use App\AI\AIProvider;
use App\AI\AIProviderException;
use App\AI\AIResponse;
use App\Models\AiRun;
use App\Models\Business;
use App\Services\AI\AiSettings;
use App\Services\BusinessWriter;
use App\Services\DataEngine\ListingDescriber;
use App\Services\DataEngine\RunLog;
use App\Services\DataEngine\RunOutcome;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Writes descriptions for published listings that went out without one
 * (by default those created last month, IST). Recorded as a run, so its
 * tokens count toward the daily AI budget and its log shows in the admin.
 * With --draft-missing, listings that still get no description are taken
 * offline as drafts; the nightly run retries them and republishes.
 */
class BackfillDescriptions extends Command
{
    protected $signature = 'doon:describe-backfill
        {--month= : YYYY-MM of the listings to fix (default: last month)}
        {--limit=500 : At most this many listings}
        {--dry-run : List what would be described; no AI calls}
        {--draft-missing : Unpublish listings left without a description until the nightly run writes one}';

    protected $description = 'Write AI descriptions for published listings that have none';

    private int $tokens = 0;

    public function handle(AiSettings $settings, ListingDescriber $describer, BusinessWriter $businesses, RunLog $log): int
    {
        $month = (string) ($this->option('month') ?: now('Asia/Kolkata')->subMonthNoOverflow()->format('Y-m'));
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('--month must look like 2026-11.');

            return self::INVALID;
        }
        $from = Carbon::parse("{$month}-01", 'Asia/Kolkata')->startOfMonth();
        $to = $from->copy()->endOfMonth();

        $listings = Business::query()->where('is_published', true)
            ->where(fn ($q) => $q->whereNull('description')->orWhere('description', ''))
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->with('categories:id,name')->orderBy('created_at')->limit(max(1, (int) $this->option('limit')))->get();

        $this->info(sprintf('%d published listing(s) from %s without a description.', $listings->count(), $from->format('F Y')));
        if ($listings->isEmpty()) {
            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->table(['Listing', 'Category', 'Created'], $listings->map(fn (Business $b) => [$b->name, $b->categories->first()?->name, $b->created_at?->toDateString()])->all());

            return self::SUCCESS;
        }
        if (! $settings->aiConfigured()) {
            $this->error('No AI key is set (Admin > AI settings), so no descriptions can be written.');

            return self::FAILURE;
        }

        $run = new AiRun(['trigger' => 'backfill']);
        $run->forceFill(['status' => AiRun::RUNNING, 'started_at' => now()])->save();
        $log->forRun($run);
        $log->write('run', sprintf('Started: descriptions for %d listing(s) from %s.', $listings->count(), $from->format('F Y')));

        $written = $skipped = $drafted = 0;
        $crashed = false;
        try {
            foreach ($listings->groupBy(fn (Business $b) => $b->categories->first()?->name ?? 'Local business') as $category => $group) {
                foreach ($group->chunk(max(1, (int) config('discovery.describe_batch'))) as $chunk) {
                    $chunk = $chunk->values();
                    $result = $this->withinBudget($settings, $run)
                        ? $describer->describe((string) $category, $chunk->map(fn (Business $b) => [
                            'name' => $b->name, 'locality' => $b->locality, 'address' => $b->address_line,
                            'amenities' => $b->amenities ?? [], 'cuisine' => $b->metadata['cuisine'] ?? null,
                        ])->all(), fn ($messages, $purpose) => $this->askAi($log, $messages, $purpose))
                        : null;

                    foreach ($chunk as $i => $business) {
                        $description = $result['items'][$i]['description'] ?? null;
                        if ($description !== null) {
                            $businesses->save($business, ['description' => $description], 'business.description_backfilled');
                            $written++;

                            continue;
                        }
                        if ($result === null) {
                            $skipped++;
                        }
                        if ($this->option('draft-missing')) {
                            $businesses->save($business, ['is_published' => false], 'business.unpublished_until_described');
                            $business->forceFill(['needs_description' => true])->save();
                            $drafted++;
                        }
                    }
                    $run->forceFill(['described_count' => $written, 'ai_tokens' => $this->tokens])->save();
                }
            }
        } catch (Throwable $e) {
            $crashed = true;
            $log->write('run', 'Failed: '.$e->getMessage(), 'error');
            $this->error($e->getMessage());
        }

        $left = $listings->count() - $written;
        $run->forceFill([
            'status' => RunOutcome::status($crashed, false, false, $skipped),
            'described_count' => $written,
            'ai_tokens' => $this->tokens,
            'error' => $left > 0 ? sprintf('%d listing(s) still without a description%s.', $left, $drafted ? " ({$drafted} moved to drafts)" : '') : null,
            'finished_at' => now(),
        ])->save();
        $log->write('run', sprintf('Finished (%s): %d described, %d left, %d moved to drafts, %s AI tokens.', $run->status, $written, $left, $drafted, number_format($this->tokens)));
        $log->forRun(null);

        $this->info(sprintf('%d described, %d still without one%s, %s AI tokens.', $written, $left, $drafted ? " ({$drafted} moved to drafts)" : '', number_format($this->tokens)));
        if ($skipped > 0) {
            $this->warn("{$skipped} skipped: the AI was unavailable or today's token budget is used. Run again later.");
        }

        return $crashed ? self::FAILURE : self::SUCCESS;
    }

    private function withinBudget(AiSettings $settings, AiRun $run): bool
    {
        $spentToday = (int) AiRun::where('started_at', '>=', now('Asia/Kolkata')->startOfDay()->utc())->whereKeyNot($run->id)->sum('ai_tokens');

        return $spentToday + $this->tokens < (int) $settings->get('daily_ai_tokens');
    }

    private function askAi(RunLog $log, array $messages, string $purpose): ?AIResponse
    {
        try {
            $response = $log->call('ai', $purpose, fn () => app(AIProvider::class)->chatJson($messages, ['max_tokens' => 1500]),
                fn (AIResponse $r) => ["{$purpose}: {$r->provider} ({$r->model}) answered", ['tokens' => $r->totalTokens()]]);
            $this->tokens += $response->totalTokens();

            return $response;
        } catch (AIProviderException) {
            return null;
        }
    }
}
