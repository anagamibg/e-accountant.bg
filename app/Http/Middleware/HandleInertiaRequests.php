<?php

namespace App\Http\Middleware;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props shared with every Inertia response.
     *
     * Translations are deliberately NOT shared here: the frontend loads the
     * JSON file for the active locale as its own cacheable chunk.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user === null ? null : $this->userPayload($user),
                // Both of these cost a query, and share() runs on every
                // request the application answers — a redirect after a form
                // included. As closures they are resolved only when a page is
                // actually being drawn, which is the only time they are read.
                'companies' => fn (): array => $user === null ? [] : $this->companiesPayload($user),
                // The switcher lists every company for a superadmin, so it
                // cannot answer "how many are mine"; the sidebar needs that
                // to know whether they work as an accountant as well.
                'assignments' => fn (): int => $user === null
                    ? 0
                    : $user->companies()
                        ->when($user->isClient(), fn ($query) => $query->where('companies.is_active', true))
                        ->where('company_user.role_in_company', $user->role->companyRole()->value)
                        ->count(),
                'impersonating' => $request->session()->has('impersonator_id'),
            ],
            'locale' => App::getLocale(),
            'locales' => config('app.available_locales'),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'status' => fn () => $request->session()->get('status'),
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'locale' => $user->locale,
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'email_verified_at' => $user->email_verified_at,
        ];
    }

    /**
     * Companies available in the switcher for the signed-in user.
     *
     * @return array<int, array<string, mixed>>
     */
    private function companiesPayload(User $user): array
    {
        if ($user->isSuperadmin()) {
            return Company::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->limit(50)
                ->get(['id', 'name', 'eik'])
                ->map(fn (Company $company): array => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'eik' => $company->eik,
                    'role' => CompanyRole::Accountant->value,
                ])
                ->all();
        }

        return $user->companies()
            ->where('is_active', true)
            ->where('company_user.role_in_company', $user->role->companyRole()->value)
            ->orderBy('name')
            ->get(['companies.id', 'companies.name', 'companies.eik'])
            ->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => $company->name,
                'eik' => $company->eik,
                'role' => (string) $company->getRelationValue('pivot')->getAttribute('role_in_company'),
            ])
            ->all();
    }
}
