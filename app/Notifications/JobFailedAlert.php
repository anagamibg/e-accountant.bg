<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the platform owner that background work stopped.
 *
 * Deliberately not queued: the queue is what just failed.
 */
class JobFailedAlert extends Notification
{
    public function __construct(
        private readonly string $job,
        private readonly string $exceptionClass,
        private readonly ?string $safeDetail = null,
    ) {}

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $notifiable instanceof User
            && ! $notifiable->trashed()
            && $notifiable->is_active
            && $notifiable->isSuperadmin();
    }

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->error()
            ->subject(__('mail.job_failed.subject', ['app' => config('app.name')]))
            ->greeting(__('mail.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.job_failed.intro', ['job' => $this->job]))
            ->line(__('mail.job_failed.exception', ['exception' => $this->exceptionClass]));

        if ($this->safeDetail !== null && $this->safeDetail !== '') {
            $message->line($this->safeDetail);
        }

        return $message
            ->line(__('mail.job_failed.inspect'))
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return ['type' => 'queue.job_failed', 'job' => $this->job];
    }
}
