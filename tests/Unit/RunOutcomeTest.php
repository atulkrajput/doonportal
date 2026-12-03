<?php

namespace Tests\Unit;

use App\Models\AiRun;
use App\Services\DataEngine\RunOutcome;
use PHPUnit\Framework\TestCase;

class RunOutcomeTest extends TestCase
{
    public function test_status_follows_the_worst_thing_that_happened(): void
    {
        $this->assertSame(AiRun::COMPLETED, RunOutcome::status(crashed: false, stopped: false, osmDown: false, descriptionsSkipped: 0));
        $this->assertSame(AiRun::DEGRADED, RunOutcome::status(false, false, osmDown: true, descriptionsSkipped: 0));
        $this->assertSame(AiRun::DEGRADED, RunOutcome::status(false, false, false, descriptionsSkipped: 3));
        $this->assertSame(AiRun::STOPPED, RunOutcome::status(false, stopped: true, osmDown: true, descriptionsSkipped: 3), 'staff stopping it wins over degraded');
        $this->assertSame(AiRun::FAILED, RunOutcome::status(crashed: true, stopped: true, osmDown: true, descriptionsSkipped: 3));
    }

    public function test_alert_when_not_completed_or_nothing_was_added(): void
    {
        $run = fn (string $status, int $found = 0, int $described = 0, int $published = 0) => (new AiRun)->forceFill([
            'status' => $status, 'found_count' => $found, 'described_count' => $described, 'published_count' => $published,
        ]);

        $this->assertFalse(RunOutcome::needsAlert($run(AiRun::COMPLETED, found: 2)));
        $this->assertFalse(RunOutcome::needsAlert($run(AiRun::COMPLETED, described: 1)), 'describing the backlog counts as adding');
        $this->assertFalse(RunOutcome::needsAlert($run(AiRun::COMPLETED, published: 1)));
        $this->assertTrue(RunOutcome::needsAlert($run(AiRun::COMPLETED)), 'completed but added nothing');
        $this->assertTrue(RunOutcome::needsAlert($run(AiRun::DEGRADED, found: 5)));
        $this->assertTrue(RunOutcome::needsAlert($run(AiRun::FAILED, found: 5)));
        $this->assertFalse(RunOutcome::needsAlert($run(AiRun::STOPPED)), 'staff stopped it themselves');
        $this->assertFalse(RunOutcome::needsAlert($run(AiRun::RUNNING)), 'not finished yet');
    }
}
