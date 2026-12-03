<?php

namespace App\Services\DataEngine\Alerts;

use App\Enums\PermissionName;
use App\Models\Admin;
use App\Models\AiRun;
use App\Notifications\DiscoveryRunAlert;
use Illuminate\Support\Facades\Notification;

/**
 * Emails the alert to DISCOVERY_ALERT_EMAIL, or else to active staff who manage AI.
 */
class MailAlertChannel implements AlertChannel
{
    public function send(AiRun $run, string $subject, string $body): void
    {
        $to = $this->recipients();
        if ($to === []) {
            return;
        }

        Notification::route('mail', $to)->notify(new DiscoveryRunAlert($run, $subject, $body));
    }

    /**
     * @return list<string>
     */
    public function recipients(): array
    {
        $configured = (array) config('discovery.alerts.mail_to');
        if ($configured !== []) {
            return array_values($configured);
        }

        return Admin::query()->where('is_active', true)->whereNotNull('email')->get()
            ->filter(fn (Admin $a) => $a->hasPermission(PermissionName::ManageAi))
            ->pluck('email')->values()->all();
    }
}
