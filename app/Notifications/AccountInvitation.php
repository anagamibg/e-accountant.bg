<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Password;
use SensitiveParameter;

/**
 * Invitation mail with a link to choose a password.
 *
 * There is no public sign-up: every account starts with this message.
 * Encrypted on the queue so the plaintext password-setup token never sits
 * readable at rest in jobs.payload, failed_jobs.payload, or SQL dumps.
 */
class AccountInvitation extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(#[SensitiveParameter] private readonly string $token) {}

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || $notifiable->trashed() || ! $notifiable->is_active) {
            return false;
        }

        $fresh = User::query()->whereKey($notifiable->getKey())->first();

        if ($fresh === null || ! $fresh->is_active) {
            return false;
        }

        // Verify the password-setup token still belongs to this user's current
        // email and has neither been redeemed, rotated, invalidated by an email
        // change/deactivation, nor expired while waiting in failed_jobs.
        return Password::broker()->tokenExists($fresh, $this->token);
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
        $link = route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->email,
        ]);

        return (new MailMessage)
            ->subject(__('mail.invitation.subject', ['app' => config('app.name')]))
            ->greeting(__('mail.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.invitation.intro', ['app' => config('app.name')]))
            ->action(__('mail.invitation.action'), $link)
            ->line(__('mail.invitation.expiry', [
                'count' => config('auth.passwords.users.expire', 60),
            ]))
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return ['type' => 'account.invitation'];
    }
}
