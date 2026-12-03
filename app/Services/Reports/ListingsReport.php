<?php

namespace App\Services\Reports;

use App\Enums\AnalyticsEventName;
use App\Enums\ClaimStatus;
use App\Models\AnalyticsEvent;
use App\Models\Business;
use App\Models\BusinessClaim;
use Throwable;

/**
 * Per month (IST): listings added, indexed by Google, visited and claimed.
 *
 *   added    listings created that month (published, and drafts waiting for a description)
 *   indexed  distinct listing pages that showed in Google results (Search Console), or null when not connected
 *   visited  distinct listings opened at least once that month (first-party analytics)
 *   claimed  ownership claims approved that month
 */
class ListingsReport
{
    private const TZ = 'Asia/Kolkata';

    public function __construct(private readonly SearchConsoleClient $searchConsole) {}

    /**
     * @return array{months: list<array<string, mixed>>, search_console: array{connected: bool, error: ?string}}
     */
    public function months(int $count = 6): array
    {
        $count = max(1, min(24, $count));
        $connected = $this->searchConsole->connected();
        $error = null;
        $rows = [];

        for ($i = $count - 1; $i >= 0; $i--) {
            $start = now(self::TZ)->startOfMonth()->subMonthsNoOverflow($i);
            $end = $start->copy()->endOfMonth();
            $range = [$start->copy()->utc(), $end->copy()->utc()];

            $indexed = null;
            if ($connected && $error === null) {
                try {
                    // Search Console has no data for the future or beyond 16 months back.
                    $indexed = $this->searchConsole->listingPagesWithImpressions($start, $end->min(now(self::TZ)));
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
            }

            $added = Business::query()->whereBetween('created_at', $range);
            $rows[] = [
                'month' => $start->format('Y-m'),
                'label' => $start->format('M Y'),
                'added' => (clone $added)->count(),
                'added_drafts' => (clone $added)->where('needs_description', true)->count(),
                'indexed' => $indexed,
                'visited' => AnalyticsEvent::query()->where('name', AnalyticsEventName::BusinessViewed->value)
                    ->whereNotNull('entity_id')->whereBetween('created_at', $range)->distinct()->count('entity_id'),
                'claimed' => BusinessClaim::query()->where('status', ClaimStatus::Approved->value)
                    ->whereBetween('reviewed_at', $range)->count(),
            ];
        }

        return ['months' => $rows, 'search_console' => ['connected' => $connected, 'error' => $error]];
    }
}
