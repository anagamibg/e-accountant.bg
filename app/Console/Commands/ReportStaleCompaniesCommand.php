<?php

namespace App\Console\Commands;

use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Notifications\StaleCompaniesDigest;
use App\Support\Platform;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Weekly reminder of the companies whose data has gone quiet.
 *
 * A client who stops receiving updates rarely complains; they simply stop
 * opening the portal. This makes the gap visible to the firm instead.
 */
class ReportStaleCompaniesCommand extends Command
{
    protected $signature = 'companies:report-stale';

    protected $description = 'Email accountants about companies with no recent data';

    public function handle(): int
    {
        $days = Platform::staleAfterDays();

        $staleCount = $this->staleCompanies($days)->count();

        if ($staleCount === 0) {
            $this->info('Every active company has recent data.');

            return self::SUCCESS;
        }

        $recipients = User::query()
            ->active()
            ->whereIn('role', [UserRole::Accountant->value, UserRole::Superadmin->value])
            ->get();

        if ($recipients->isEmpty()) {
            $this->warn('No accountants to notify.');

            return self::SUCCESS;
        }

        $notified = 0;

        foreach ($recipients as $recipient) {
            // Scope per recipient through Company::visibleTo() so each
            // accountant only hears about the firms assigned to them while
            // superadmins still receive the firm-wide digest. Pass only IDs
            // into the queued notification so erased firms never linger in
            // jobs.payload.
            /** @var array<int, int> $companyIds */
            $companyIds = $this->staleCompanies($days)
                ->visibleTo($recipient)
                ->orderBy('name')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($companyIds === []) {
                continue;
            }

            $recipient->notify(new StaleCompaniesDigest($companyIds, $days));
            $notified++;
        }

        $this->info(sprintf(
            'Reported %d stale companies to %d recipients.',
            $staleCount,
            $notified,
        ));

        return self::SUCCESS;
    }

    /**
     * @return Builder<Company>
     */
    private function staleCompanies(int $days): Builder
    {
        return Company::query()
            ->where('is_active', true)
            ->whereDoesntHave('imports', function ($query) use ($days): void {
                $query->where('status', ImportStatus::Imported->value)
                    ->where('imported_at', '>=', now()->subDays($days));
            });
    }
}
