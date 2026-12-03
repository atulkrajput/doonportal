<?php

namespace App\Services\DataEngine\Alerts;

use App\Models\AiRun;
use App\Services\DataEngine\RunOutcome;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells staff when a run adds nothing or does not finish as completed,
 * through every configured channel (mail, log, and any added later such
 * as WhatsApp). A failing channel never affects the run or the others.
 */
class DiscoveryAlerts
{
    /** Built-in channel names; any other entry is treated as a class name. */
    private const CHANNELS = [
        'mail' => MailAlertChannel::class,
        'log' => LogAlertChannel::class,
    ];

    /**
     * @return bool whether an alert was sent
     */
    public function afterRun(AiRun $run): bool
    {
        if ($run->alerted_at !== null || ! RunOutcome::needsAlert($run)) {
            return false;
        }

        [$subject, $body] = $this->message($run);
        foreach ($this->channels() as $channel) {
            try {
                $channel->send($run, $subject, $body);
            } catch (Throwable $e) {
                Log::error('Discovery alert channel failed', ['channel' => $channel::class, 'run' => $run->id, 'error' => $e->getMessage()]);
            }
        }
        $run->forceFill(['alerted_at' => now()])->save();

        return true;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function message(AiRun $run): array
    {
        $what = $run->trigger === 'import' ? 'OpenStreetMap import' : 'Discovery run';
        $state = $run->status === AiRun::COMPLETED ? 'added nothing' : $run->status;
        $subject = sprintf('DoonPortal: %s %s (%d added)', $what, $state, $run->found_count + $run->published_count);

        $lines = [
            sprintf('%s %s, started %s IST (%s).', $what, $run->status, $run->started_at?->setTimezone('Asia/Kolkata')->format('j M Y, H:i') ?? 'unknown', $run->trigger),
            sprintf('New finds queued: %d. Descriptions written: %d. Draft listings published: %d. AI tokens: %s.',
                $run->found_count, $run->described_count, $run->published_count, number_format($run->ai_tokens)),
        ];
        if ($run->error) {
            $lines[] = 'Details: '.$run->error;
        }
        $lines[] = 'Run id: '.$run->id;

        return [$subject, implode("\n", $lines)];
    }

    /**
     * @return list<AlertChannel>
     */
    private function channels(): array
    {
        $out = [];
        foreach ((array) config('discovery.alerts.channels') as $name) {
            $class = self::CHANNELS[trim($name)] ?? trim($name);
            if (! class_exists($class) || ! is_subclass_of($class, AlertChannel::class)) {
                Log::warning('Unknown discovery alert channel', ['channel' => $name]);

                continue;
            }
            $out[] = app($class);
        }

        return $out;
    }
}
