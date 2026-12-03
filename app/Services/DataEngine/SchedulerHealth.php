<?php

namespace App\Services\DataEngine;

use App\Models\AiRun;
use App\Models\AiRunLog;
use App\Services\AI\AiSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Is the server's cron running Laravel's scheduler, and what has the
 * discovery done today? Shown in Admin > Discovery runs.
 */
class SchedulerHealth
{
    private const TICK_KEY = 'scheduler.last_tick';

    /** The scheduler runs every minute; allow a little slack before warning. */
    private const HEALTHY_WITHIN_MINUTES = 3;

    /** Minutes past the run time limit after which a run that is still "running" is taken to be dead. */
    private const STALE_GRACE_MINUTES = 10;

    private const IMPORT_STALE_HOURS = 24;

    public function __construct(private readonly AiSettings $settings, private readonly WebSearchBudget $searches) {}

    /**
     * Called by the scheduler every minute (routes/console.php).
     */
    public function tick(): void
    {
        Cache::forever(self::TICK_KEY, now()->toIso8601String());
    }

    public function lastTick(): ?Carbon
    {
        $value = Cache::get(self::TICK_KEY);

        return $value ? Carbon::parse($value) : null;
    }

    public function cronHealthy(): bool
    {
        $last = $this->lastTick();

        return $last !== null && $last->gt(now()->subMinutes(self::HEALTHY_WITHIN_MINUTES));
    }

    /**
     * Mark runs the server stopped mid-way (time limit, restart) as failed,
     * so they don't block new runs forever.
     */
    public function closeStaleRuns(): void
    {
        $cutoff = now()->subMinutes((int) $this->settings->get('max_run_minutes') + self::STALE_GRACE_MINUTES);

        // The monthly extract import has no run time limit (it can take long without osmium): only a day-old one is stale.
        $importCutoff = now()->subHours(self::IMPORT_STALE_HOURS);

        AiRun::whereIn('status', [AiRun::RUNNING, AiRun::QUEUED, AiRun::STOPPING])
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('trigger', '!=', 'import')
                    ->where(fn ($q) => $q->where('started_at', '<', $cutoff)->orWhere(fn ($q) => $q->whereNull('started_at')->where('created_at', '<', $cutoff))))
                ->orWhere(fn ($q) => $q->where('trigger', 'import')->where('started_at', '<', $importCutoff)))
            ->get()
            ->each(function (AiRun $run) {
                $run->forceFill([
                    'status' => AiRun::FAILED,
                    'error' => 'Stopped before finishing: the server ended the process (often a hosting time limit). See the run log for the last step. The next run carries on where this one left off.',
                    'finished_at' => now(),
                ])->save();
                AiRunLog::create(['run_id' => $run->id, 'service' => 'run', 'level' => 'error', 'message' => 'Marked failed: no progress within the time limit (the process was ended by the server).']);
            });
    }

    public function todayStart(): Carbon
    {
        return now('Asia/Kolkata')->startOfDay()->utc();
    }

    /**
     * The manual run that used up today's allowance: only one that finished
     * (completed or degraded) counts, so a run that failed or was stopped can
     * be started again.
     */
    public function manualRunToday(): ?AiRun
    {
        return AiRun::where('trigger', 'manual')->whereIn('status', [AiRun::COMPLETED, AiRun::DEGRADED])
            ->where('created_at', '>=', $this->todayStart())->latest('created_at')->first();
    }

    /**
     * Today's most recent manual run, whatever its outcome (shown to staff).
     */
    public function latestManualToday(): ?AiRun
    {
        return AiRun::where('trigger', 'manual')->where('created_at', '>=', $this->todayStart())
            ->latest('created_at')->orderByDesc('id')->first();
    }

    public function activeRun(): ?AiRun
    {
        // An extract import running in the background does not block or show as the discovery run.
        return AiRun::whereIn('status', [AiRun::QUEUED, AiRun::RUNNING, AiRun::STOPPING])->where('trigger', '!=', 'import')
            ->latest('created_at')->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function status(AiSettings $settings): array
    {
        $this->closeStaleRuns();
        $aiTokensToday = (int) AiRun::where('started_at', '>=', $this->todayStart())->sum('ai_tokens');

        $last = $this->lastTick();
        $nightly = AiRun::where('trigger', 'schedule')->latest('created_at')->first();
        $manual = $this->manualRunToday();
        $latestManual = $this->latestManualToday();
        $active = $this->activeRun();
        $next = now('Asia/Kolkata')->setTime(1, 0);
        if ($next->isPast()) {
            $next->addDay();
        }

        $blocked = match (true) {
            $active !== null => 'A discovery run is already in progress.',
            $manual !== null => 'Today’s manual run has completed. It resets at midnight (IST).',
            default => null,
        };

        return [
            'cron' => [
                'healthy' => $this->cronHealthy(),
                'last_seen_at' => $last?->toIso8601String(),
                'command' => '* * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1',
            ],
            'nightly' => [
                'enabled' => (bool) $settings->get('discovery_enabled'),
                'next_at' => $next->toIso8601String(),
                'last' => $nightly ? $this->summary($nightly) : null,
            ],
            'manual' => [
                'can_run' => $blocked === null,
                'reason' => $blocked,
                'today' => $latestManual ? $this->summary($latestManual) : null,
            ],
            'active' => $active ? $this->summary($active) : null,
            'limits' => [
                'max_run_minutes' => (int) $settings->get('max_run_minutes'),
                'web_search' => $this->searches->summary() + [
                    'enabled' => $settings->webSearchBlocker() === null,
                    'blocker' => $settings->webSearchBlocker(),
                    'key_source' => $settings->get('tavily_api_key_source'),
                ],
                'ai_tokens' => ['used_today' => $aiTokensToday, 'daily_limit' => (int) $settings->get('daily_ai_tokens')],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(AiRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status,
            'found_count' => $run->found_count,
            'ai_tokens' => $run->ai_tokens,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
