<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Warns the accountant that a file could not be read.
 */
class ImportFailed extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * Transient delivery-time caches so toMail() reuses the company and role
     * verified in shouldSend() without lazy-loading or racing concurrent deletes.
     *
     * @var array<int|string, bool>
     */
    private array $resolvedIsSuperadmin = [];

    private ?Company $resolvedCompany = null;

    public function __construct(private readonly Import $import) {}

    /**
     * Exclude transient delivery-time caches from queue payloads while keeping
     * SerializesModels' ModelIdentifier conversion intact.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $values = parent::__serialize();
        unset(
            $values["\0".self::class."\0resolvedIsSuperadmin"],
            $values["\0".self::class."\0resolvedCompany"],
        );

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

        $freshImport = Import::query()->whereKey($this->import->getKey())->first();

        if ($freshImport === null) {
            return false;
        }

        $freshCompany = Company::query()->whereKey($freshImport->company_id)->first();

        if ($freshCompany === null) {
            return false;
        }

        $this->resolvedCompany = $freshCompany;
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
        $company = $this->resolvedCompany
            ?? ($this->import->relationLoaded('company') ? $this->import->company : Company::query()->whereKey($this->import->company_id)->firstOrFail());

        $isSuperadmin = $this->resolvedIsSuperadmin[$notifiable->getKey()] ?? $notifiable->isSuperadmin();

        return (new MailMessage)
            ->error()
            ->subject(__('mail.import_failed.subject', ['file' => $this->import->original_filename]))
            ->greeting(__('mail.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.import_failed.intro', [
                'file' => $this->import->original_filename,
                'company' => $company->name,
            ]))
            ->line($this->import->error_message ?? '')
            ->action(
                __('mail.import_failed.action'),
                route($isSuperadmin ? 'superadmin.companies.show' : 'accountant.companies.show', $company),
            )
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return ['type' => 'import.failed', 'import_id' => $this->import->getKey()];
    }
}
