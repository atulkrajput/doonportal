<?php

namespace App\Services\DataEngine\Alerts;

use App\Models\AiRun;

/**
 * One way of telling staff that a discovery run needs attention. Register
 * a channel by adding its name (or class name) to config('discovery.alerts.channels').
 * WhatsApp is meant to plug in here once a provider is configured:
 * implement send() with the provider's API and list the class.
 */
interface AlertChannel
{
    /**
     * @param  string  $subject  one line, e.g. "Discovery run degraded: 0 added"
     * @param  string  $body  plain text, a few lines
     */
    public function send(AiRun $run, string $subject, string $body): void;
}
