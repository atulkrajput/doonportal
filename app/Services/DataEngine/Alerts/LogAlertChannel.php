<?php

namespace App\Services\DataEngine\Alerts;

use App\Models\AiRun;
use Illuminate\Support\Facades\Log;

/**
 * Writes the alert to the application log (always available).
 */
class LogAlertChannel implements AlertChannel
{
    public function send(AiRun $run, string $subject, string $body): void
    {
        Log::warning($subject, ['run' => $run->id, 'status' => $run->status, 'details' => $body]);
    }
}
