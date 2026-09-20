<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Import;
use App\Models\NotificationLog;
use App\Models\User;
use App\Support\Platform;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform usage at a glance: who uses the portal, how much data flows
 * through it and what needs attention.
 */
class DashboardController extends Controller
{
    public function index(): Response
    {
        $staleAfter = Platform::staleAfterDays();

        return Inertia::render('superadmin/dashboard', [
            'stats' => $this->stats($staleAfter),
            'uploadsPerMonth' => $this->uploadsPerMonth(),
            'loginsPerDay' => $this->loginsPerDay(),
            'activeCompanies' => $this->mostActiveCompanies(),
            'attention' => $this->needsAttention($staleAfter),
            'staleAfterDays' => $staleAfter,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(int $staleAfter): array
    {
        $users = User::query()
            ->selectRaw('role, COUNT(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');

        $twoFactor = User::query()
            ->whereNotNull('two_factor_confirmed_at')
            ->count();

        $totalUsers = (int) $users->sum();

        return [
            'users_total' => $totalUsers,
            'users_by_role' => [
                UserRole::Superadmin->value => (int) $users->get(UserRole::Superadmin->value, 0),
                UserRole::Accountant->value => (int) $users->get(UserRole::Accountant->value, 0),
                UserRole::Client->value => (int) $users->get(UserRole::Client->value, 0),
            ],
            'companies_active' => Company::query()->where('is_active', true)->count(),
            'uploads_this_month' => Import::query()
                ->whereYear('created_at', now()->year)
                ->whereMonth('created_at', now()->month)
                ->count(),
            'logins_30d' => User::query()
                ->where('last_login_at', '>=', now()->subDays(30))
                ->count(),
            'logins_7d' => User::query()
                ->where('last_login_at', '>=', now()->subDays(7))
                ->count(),
            'two_factor_users' => $twoFactor,
            'two_factor_share' => $totalUsers === 0 ? 0 : round($twoFactor / $totalUsers * 100, 1),
            'failed_imports' => Import::query()->where('status', ImportStatus::Failed->value)->count(),
            'pending_imports' => Import::query()->where('status', ImportStatus::Parsed->value)->count(),
            'stale_companies' => $this->staleCompanyCount($staleAfter),
            'storage_bytes' => (int) Import::query()->sum('file_size'),
            'emails_failed' => NotificationLog::query()
                ->where('status', NotificationLog::STATUS_FAILED)
                ->count(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function uploadsPerMonth(): array
    {
        $rows = Import::query()
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, COUNT(*) as total")
            ->where('created_at', '>=', now()->subMonths(11)->startOfMonth())
            ->groupBy('month')
            ->pluck('total', 'month');

        $result = [];
        $cursor = CarbonImmutable::now()->subMonths(11)->startOfMonth();

        for ($i = 0; $i < 12; $i++) {
            $key = $cursor->format('Y-m');
            $result[] = ['month' => $key, 'total' => (int) ($rows[$key] ?? 0)];
            $cursor = $cursor->addMonth();
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loginsPerDay(): array
    {
        $rows = User::query()
            ->selectRaw('DATE(last_login_at) as day, COUNT(*) as total')
            ->whereNotNull('last_login_at')
            ->where('last_login_at', '>=', now()->subDays(29)->startOfDay())
            ->groupBy('day')
            ->pluck('total', 'day');

        $result = [];
        $cursor = CarbonImmutable::now()->subDays(29)->startOfDay();

        for ($i = 0; $i < 30; $i++) {
            $key = $cursor->toDateString();
            $result[] = ['day' => $key, 'total' => (int) ($rows[$key] ?? 0)];
            $cursor = $cursor->addDay();
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mostActiveCompanies(): array
    {
        return Company::query()
            ->toBase()
            ->select('companies.id', 'companies.name')
            ->selectRaw('COUNT(imports.id) as uploads')
            ->leftJoin('imports', 'imports.company_id', '=', 'companies.id')
            ->whereNull('companies.deleted_at')
            ->where('imports.created_at', '>=', now()->subMonths(6))
            ->groupBy('companies.id', 'companies.name')
            ->orderByDesc('uploads')
            ->limit(10)
            ->get()
            ->map(fn (\stdClass $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'uploads' => (int) $row->uploads,
            ])
            ->all();
    }

    /**
     * Companies whose data has gone stale, so nobody silently stops
     * receiving updates.
     *
     * @return array<int, array<string, mixed>>
     */
    private function needsAttention(int $staleAfter): array
    {
        return Company::query()
            ->toBase()
            ->select('companies.id', 'companies.name', 'companies.eik')
            ->selectRaw('MAX(imports.imported_at) as last_import_at')
            ->leftJoin('imports', function (JoinClause $join): void {
                $join->on('imports.company_id', '=', 'companies.id')
                    ->where('imports.status', '=', ImportStatus::Imported->value);
            })
            ->where('companies.is_active', true)
            ->whereNull('companies.deleted_at')
            ->groupBy('companies.id', 'companies.name', 'companies.eik')
            ->havingRaw('MAX(imports.imported_at) IS NULL OR MAX(imports.imported_at) < ?', [now()->subDays($staleAfter)])
            ->orderByRaw('MAX(imports.imported_at) IS NOT NULL, MAX(imports.imported_at) ASC')
            ->limit(20)
            ->get()
            ->map(fn (\stdClass $row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'eik' => $row->eik,
                'last_import_at' => $row->last_import_at,
            ])
            ->all();
    }

    private function staleCompanyCount(int $staleAfter): int
    {
        return DB::table('companies')
            ->where('companies.is_active', true)
            ->whereNotExists(function (QueryBuilder $query) use ($staleAfter): void {
                $query->select(DB::raw(1))
                    ->from('imports')
                    ->whereColumn('imports.company_id', 'companies.id')
                    ->where('imports.status', ImportStatus::Imported->value)
                    ->where('imports.imported_at', '>=', now()->subDays($staleAfter));
            })
            ->whereNull('companies.deleted_at')
            ->count();
    }
}
