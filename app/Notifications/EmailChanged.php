<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Alerts the previous email address when a user changes their login email.
 *
 * Sent to the old address so the account holder hears right away if an address
 * was moved unexpectedly.
 */
class EmailChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly int $userId,
        private readonly string $name,
        private readonly string $newEmail,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('mail.email_changed.subject', ['app' => config('app.name')]))
            ->greeting(__('mail.greeting', ['name' => $this->name]))
            ->line(__('mail.email_changed.intro', [
                'app' => config('app.name'),
                'email' => $this->newEmail,
            ]))
            ->line(__('mail.email_changed.notice'))
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'profile.email_changed',
            'user_id' => $this->userId,
        ];
    }
}
