<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a client that fresh figures are available for one of their companies.
 */
class NewDataAvailable extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @param  array<int, string>  $reportLabels
     */
    public function __construct(
        private readonly Company $company,
        private readonly string $periodLabel,
        private readonly array $reportLabels,
    ) {}

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || $notifiable->trashed() || ! $notifiable->is_active) {
            return false;
        }

        $freshUser = User::query()->whereKey($notifiable->getKey())->first();

        if ($freshUser === null || ! $freshUser->is_active || ! $freshUser->isClient()) {
            return false;
        }

        $freshCompany = Company::query()->whereKey($this->company->getKey())->first();

        if ($freshCompany === null || ! $freshCompany->is_active) {
            return false;
        }

        return $freshUser->can('viewDashboard', $freshCompany);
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
        return (new MailMessage)
            ->subject(__('mail.new_data.subject', [
                'company' => $this->company->name,
                'period' => $this->periodLabel,
            ]))
            ->greeting(__('mail.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.new_data.intro', [
                'company' => $this->company->name,
                'period' => $this->periodLabel,
            ]))
            ->line(__('mail.new_data.reports', ['reports' => implode(', ', $this->reportLabels)]))
            ->action(__('mail.new_data.action'), route('client.overview', $this->company))
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'type' => 'company.new_data',
            'company_id' => $this->company->getKey(),
        ];
    }
}
