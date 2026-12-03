<?php

namespace App\Services\DataEngine;

use App\Models\AiRun;

/**
 * How a finished run is labelled, and whether staff should be alerted.
 *
 *   failed    the run crashed (or could not start its work at all)
 *   stopped   staff pressed Stop
 *   degraded  it finished, but OpenStreetMap was down or descriptions were skipped
 *   completed everything it tried worked
 */
final class RunOutcome
{
    public static function status(bool $crashed, bool $stopped, bool $osmDown, int $descriptionsSkipped): string
    {
        return match (true) {
            $crashed => AiRun::FAILED,
            $stopped => AiRun::STOPPED,
            $osmDown || $descriptionsSkipped > 0 => AiRun::DEGRADED,
            default => AiRun::COMPLETED,
        };
    }

    /**
     * Something new on the site or in the queue: finds queued, descriptions written or drafts published.
     */
    public static function addedSomething(AiRun $run): bool
    {
        return $run->found_count + $run->described_count + $run->published_count > 0;
    }

    /**
     * Alert when a run did not finish as completed, or finished having added nothing.
     * A run staff stopped themselves is not alerted.
     */
    public static function needsAlert(AiRun $run): bool
    {
        if ($run->status === AiRun::STOPPED || ! in_array($run->status, AiRun::ENDED, true)) {
            return false;
        }

        return $run->status !== AiRun::COMPLETED || ! self::addedSomething($run);
    }
}
