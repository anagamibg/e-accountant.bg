<?php

namespace App\Notifications;

use App\Models\Company;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Weekly list of companies that have not received data for a while.
 *
 * Only company primary keys travel through the queue payload: company names,
 * EIKs, active status, and recipient visibility are re-resolved from MariaDB
 * at delivery time so erased, deactivated, or detached firms are never leaked.
 */
class StaleCompaniesDigest extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    /**
     * @var array<int, int>
     */
    private readonly array $companyIds;

    /**
     * Transient delivery-time caches (keyed by user ID) populated in
     * shouldSend() and reused by toMail() and toArray() so a concurrent
     * erasure cannot turn a passed shouldSend() into an empty digest mail.
     *
     * @var array<int|string, EloquentCollection<int, Company>>
     */
    private array $resolvedCompanies = [];

    /**
     * @var array<int|string, bool>
     */
    private array $resolvedIsSuperadmin = [];

    /**
     * @param  array<int, int>  $companyIds
     */
    public function __construct(
        array $companyIds,
        private readonly int $days,
    ) {
        $this->companyIds = array_values(array_unique(array_filter(
            array_map('intval', $companyIds),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * Never serialize transient EloquentCompany caches into queue payloads.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        $values = parent::__serialize();
        unset(
            $values["\0".self::class."\0resolvedCompanies"],
            $values["\0".self::class."\0resolvedIsSuperadmin"],
        );

        return $values;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! $notifiable instanceof User || $notifiable->trashed() || ! $notifiable->is_active) {
            return false;
        }

        $freshUser = User::query()->whereKey($notifiable->getKey())->first();

        if ($freshUser === null || ! $freshUser->is_active || $freshUser->isClient()) {
            return false;
        }

        $companies = $this->queryCompanies($freshUser);
        $this->resolvedCompanies[$freshUser->getKey()] = $companies;
        $this->resolvedIsSuperadmin[$freshUser->getKey()] = $freshUser->isSuperadmin();

        return $companies->isNotEmpty();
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
        $companies = $this->companiesFor($notifiable);
        $isSuperadmin = $this->resolvedIsSuperadmin[$notifiable->getKey()] ?? $notifiable->isSuperadmin();

        $message = (new MailMessage)
            ->subject(__('mail.stale.subject', ['count' => $companies->count()]))
            ->greeting(__('mail.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.stale.intro', ['days' => $this->days]));

        foreach ($companies as $company) {
            $message->line("• {$company->name} ({$company->eik})");
        }

        return $message
            ->action(
                __('mail.stale.action'),
                route($isSuperadmin ? 'superadmin.companies.index' : 'accountant.companies.index'),
            )
            ->salutation(__('mail.salutation', ['app' => config('app.name')]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'type' => 'companies.stale',
            'count' => $this->companiesFor($notifiable)->count(),
        ];
    }

    /**
     * @return EloquentCollection<int, Company>
     */
    private function companiesFor(User $notifiable): EloquentCollection
    {
        $key = $notifiable->getKey();

        if (array_key_exists($key, $this->resolvedCompanies)) {
            return $this->resolvedCompanies[$key];
        }

        return $this->queryCompanies($notifiable);
    }

    /**
     * @return EloquentCollection<int, Company>
     */
    private function queryCompanies(User $notifiable): EloquentCollection
    {
        if ($this->companyIds === []) {
            return new EloquentCollection;
        }

        return Company::query()
            ->visibleTo($notifiable)
            ->where('is_active', true)
            ->whereIn('id', $this->companyIds)
            ->orderBy('name')
            ->get(['id', 'name', 'eik']);
    }
}
