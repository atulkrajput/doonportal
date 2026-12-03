<?php

namespace App\Notifications;

use App\Models\AiRun;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "A discovery run needs a look": sent when a run adds nothing or does not finish as completed.
 */
class DiscoveryRunAlert extends Notification
{
    public function __construct(public readonly AiRun $run, public readonly string $subject, public readonly string $body) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject)->greeting($this->subject);
        foreach (explode("\n", $this->body) as $line) {
            if (trim($line) !== '') {
                $mail->line($line);
            }
        }

        return $mail->action('Open discovery runs', rtrim((string) config('app.url'), '/').'/admin/ai/runs');
    }
}
