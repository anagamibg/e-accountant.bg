<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an accountant that a customer has filed documents.
 *
 * One mail per upload rather than per file: the accountant needs to know the
 * folder changed, and the folder itself says the rest.
 */
class DocumentsUploaded extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * Transient delivery-time role cache (keyed by user ID) so toMail() agrees
     * with shouldSend() even if invoked with a stale in-memory User instance.
     *
     * @var array<int|string, bool>
     */
    private array $resolvedIsSuperadmin = [];

    public function __construct(
        private readonly Company $company,
        private readonly User $uploader,
        private readonly int $count,
        private readonly string $month,
        private readonly string $typeLabel,
    ) {}

    /**
     * Exclude transient delivery-time caches from queue payloads while keeping
     * SerializesModels' ModelIdentifier conversion intact.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $values = parent::__serialize();
        unset($values["\0".self::class."\0resolvedIsSuperadmin"]);

        return $values;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || $notifiable->trashed() || ! $notifiable->is_active) {
            return false;
        }

        $freshUser = User::query()->whereKey($notifiable->getKey())->first();

        if ($freshUser === null || ! $freshUser->is_active) {
            return false;
        }

        $freshCompany = Company::query()->whereKey($this->company->getKey())->first();

        if ($freshCompany === null) {
            return false;
        }

        $this->resolvedIsSuperadmin[$freshUser->getKey()] = $freshUser->isSuperadmin();

        return $freshUser->can('upload', $freshCompany);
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
        $isSuperadmin = $this->resolvedIsSuperadmin[$notifiable->getKey()] ?? $notifiable->isSuperadmin();

        return (new MailMessage)
            ->subject(__('mail.documents.subject', [
                'company' => $this->company->name,
                'count' => $this->count,
            ]))
            ->greeting(__('mail.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.documents.intro', [
                'name' => $this->uploader->name,
                'company' => $this->company->name,
                'count' => $this->count,
                'month' => $this->month,
            ]))
            ->line(__('mail.documents.type', ['type' => $this->typeLabel]))
            // Into the recipient's own staff area: superadmins work under
            // /superadmin while accountants work under /accountant.
            ->action(
                __('mail.documents.action'),
                route($isSuperadmin ? 'superadmin.documents' : 'accountant.documents', $this->company),
            )
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'type' => 'company.documents_uploaded',
            'company_id' => $this->company->getKey(),
        ];
    }
}
