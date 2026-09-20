<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\StoreUserRequest;
use App\Http\Requests\Superadmin\UpdatePasswordRequest;
use App\Http\Requests\Superadmin\UpdateUserRequest;
use App\Models\Company;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Support\CompanyReadAudit;
use App\Support\Emails;
use App\Support\Impersonation;
use App\Support\Platform;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Account administration.
 *
 * There is no public sign-up: accounts are created here and the person
 * receives an invitation mail to choose their own password.
 */
class UserController extends Controller
{
    /**
     * The firm's own people: accountants and other superadmins.
     */
    public function index(Request $request): Response
    {
        return $this->listing($request, 'staff', [UserRole::Superadmin, UserRole::Accountant]);
    }

    /**
     * The customers who read the dashboards.
     *
     * Kept apart from staff because the two lists answer different questions:
     * for a client what matters is which companies they can see, for an
     * accountant it is what they may do.
     */
    public function clients(Request $request): Response
    {
        return $this->listing($request, 'clients', [UserRole::Client]);
    }

    /**
     * @param  array<int, UserRole>  $roles
     */
    private function listing(Request $request, string $variant, array $roles): Response
    {
        $allowed = array_map(static fn (UserRole $role): string => $role->value, $roles);

        $users = User::query()
            ->withCount('companies')
            ->whereIn('role', $allowed)
            ->when($request->query('role'), fn ($query, $role) => $query->where('role', $role))
            ->when($request->query('status'), function ($query, $status): void {
                match ($status) {
                    'pending' => $query->whereNull('last_login_at'),
                    'unverified' => $query->whereNull('email_verified_at'),
                    'inactive' => $query->where('is_active', false),
                    default => null,
                };
            })
            ->when($request->string('search')->trim()->value(), function ($query, string $search): void {
                $term = '%'.trim($search).'%';
                $query->where(fn ($inner) => $inner->where('name', 'like', $term)->orWhere('email', 'like', $term));
            })
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $users->through(fn (User $user): array => $this->payload($user));

        return Inertia::render('superadmin/users', [
            'variant' => $variant,
            'users' => $users,
            'filters' => [
                'role' => $request->query('role'),
                'status' => $request->query('status'),
                'search' => $request->query('search'),
            ],
            'roles' => $this->roleOptions($roles),
            // Offered on the creation form so an account can be assigned in
            // the same step it is created.
            'companies' => Company::query()
                ->orderBy('name')
                ->get(['id', 'name', 'eik'])
                ->map(fn (Company $company): array => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'eik' => $company->eik,
                ])
                ->all(),
            'mailEnabled' => Emails::enabled(),
            'pendingCount' => User::query()
                ->whereIn('role', $allowed)
                ->where(fn ($query) => $query->whereNull('email_verified_at')->orWhere('is_active', false))
                ->count(),
        ]);
    }

    /**
     * Confirms an account the person has not activated themselves.
     *
     * People lose the invitation mail, or it lands in spam. Rather than
     * leaving them stuck, a superadmin can vouch for the address, switch the
     * account on and send the invitation again.
     */
    public function activate(Request $request, User $user): RedirectResponse
    {
        /** @var array{0: User, 1: bool} $result */
        $result = DB::transaction(function () use ($user): array {
            $locked = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->first();

            abort_if($locked === null || $locked->trashed(), 404);

            $needsActivation = ! $locked->is_active || $locked->email_verified_at === null;

            if ($needsActivation) {
                $locked->forceFill([
                    'email_verified_at' => $locked->email_verified_at ?? now(),
                    'is_active' => true,
                ])->save();
            }

            return [$locked, $needsActivation];
        });

        [$activated, $wasActivated] = $result;

        // Already active and verified: stay strictly idempotent so repeated
        // requests never mint extra reset tokens or re-send invitations (the
        // explicit invite endpoint exists for resending invitations).
        if (! $wasActivated) {
            return Referrer::back($request, route('superadmin.users.show', $activated))
                ->with('success', __('superadmin.activated'));
        }

        if ($request->boolean('invite', true) && $this->sendInvitation($activated)) {
            $activated->forceFill(['invited_at' => now()])->save();
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($activated)
            ->event('user.activated')
            ->log('Verified and activated account');

        return Referrer::back($request, route('superadmin.users.show', $activated))
            ->with('success', __('superadmin.activated'));
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        /** @var string|null $password */
        $password = $request->validated('password');

        /** @var array<int, int|string> $rawCompanyIds */
        $rawCompanyIds = $request->validated('company_ids', []);
        $companyIds = array_values(array_unique(array_map('intval', $rawCompanyIds)));
        sort($companyIds);

        /** @var User $user */
        $user = DB::transaction(function () use ($request, $password, $companyIds): User {
            if ($companyIds !== []) {
                // Lock requested non-trashed companies in ascending PK order so a
                // concurrent CompanyEraser::erase() or soft-delete cannot cause
                // an orphan user or attach to a deleted company.
                $existingIds = Company::query()
                    ->whereIn('id', $companyIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                if (count($existingIds) !== count($companyIds)) {
                    $label = __('validation.attributes.company_ids');
                    $attribute = $label === 'validation.attributes.company_ids' ? 'company_ids' : $label;

                    throw ValidationException::withMessages([
                        'company_ids' => __('validation.exists', ['attribute' => $attribute]),
                    ]);
                }
            }

            $user = new User([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                // Without a chosen password the account still needs one it cannot
                // be signed in with, until the invitation link replaces it.
                'password' => $password ?? Str::password(32),
                'locale' => $request->validated('locale') ?: Platform::defaultLocale(),
            ]);

            // When confirmation is switched off in settings, the account counts as
            // verified from the start and the invitation link is the only step.
            $user->forceFill([
                'role' => UserRole::from($request->validated('role')),
                'is_active' => true,
                'email_verified_at' => Emails::verificationRequired() ? null : now(),
                'invited_at' => now(),
            ])->save();

            $this->assignCompanies($user, $companyIds);

            return $user;
        });

        // Someone handed a password does not need to be asked to choose one.
        $invited = $password === null && $this->sendInvitation($user);

        activity()
            ->causedBy($request->user())
            ->performedOn($user)
            ->event('user.created')
            ->withProperties([
                'role' => $user->role->value,
                'company_ids' => $companyIds,
                'invited' => $invited,
                'with_password' => $password !== null,
            ])
            ->log('Created user');

        $message = match (true) {
            $password !== null => 'superadmin.user_created_with_password',
            $invited => 'superadmin.user_created',
            default => 'superadmin.user_created_no_mail',
        };

        return redirect()
            ->route('superadmin.users.show', $user)
            ->with('success', __($message));
    }

    /**
     * Attaches the new account to the companies picked on the form.
     *
     * The company role follows from the account's own: a client reads, an
     * accountant uploads. Asking for it twice only invites a mismatch.
     *
     * @param  array<int, int|string>  $companyIds
     */
    private function assignCompanies(User $user, array $companyIds): void
    {
        if ($companyIds === []) {
            return;
        }

        $role = $user->role->companyRole();

        $user->companies()->syncWithoutDetaching(
            collect($companyIds)
                ->mapWithKeys(fn ($id): array => [(int) $id => ['role_in_company' => $role->value]])
                ->all(),
        );
    }

    public function show(User $user): Response
    {
        $user->loadCount('companies');

        return Inertia::render('superadmin/user', [
            'user' => $this->payload($user),
            'assignments' => $user->companies()
                ->orderBy('name')
                ->get(['companies.id', 'companies.name', 'companies.eik'])
                ->map(fn (Company $company): array => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'eik' => $company->eik,
                    'role_in_company' => (string) $company->getRelationValue('pivot')->getAttribute('role_in_company'),
                ])
                ->all(),
            'companies' => Company::query()
                ->orderBy('name')
                ->get(['id', 'name', 'eik'])
                ->all(),
            'roles' => $this->roleOptions(),
            'locales' => config('app.available_locales'),
            // Whether an invitation would reach this person at all decides
            // which of the two ways into the account the page recommends.
            'mailEnabled' => Emails::enabled(),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $newRole = UserRole::from($request->validated('role'));
        $isActive = $request->boolean('is_active');
        $newName = (string) $request->validated('name');
        $newEmail = (string) $request->validated('email');

        // A superadmin cannot demote or deactivate themselves; doing so would
        // risk locking the firm out of administration altogether.
        abort_if(
            $user->is($request->user()) && ($newRole !== UserRole::Superadmin || ! $isActive),
            403,
        );

        /** @var array{changes: array<string, array{old: mixed, new: mixed}>, detached_company_ids: list<int>} $outcome */
        $outcome = DB::transaction(function () use ($request, $user, $newName, $newEmail, $newRole, $isActive): array {
            $mayRemoveSuperadmin = $newRole !== UserRole::Superadmin || ! $isActive;

            // Resolve candidate PKs first, then lock strictly via PRIMARY KEY
            // in ascending id order so InnoDB never uses index_merge or a full
            // table scan for FOR UPDATE.
            $lockIds = [$user->getKey()];

            if ($mayRemoveSuperadmin) {
                $lockIds = User::query()
                    ->where('role', UserRole::Superadmin->value)
                    ->where('is_active', true)
                    ->pluck('id')
                    ->push($user->getKey())
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
            }

            $lockedRows = User::query()
                ->whereIn('id', $lockIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var User $lockedUser */
            $lockedUser = $lockedRows->firstWhere('id', $user->getKey()) ?? abort(404);

            if ($lockedUser->isSuperadmin() && $lockedUser->is_active && $mayRemoveSuperadmin) {
                $otherActiveSuperadmins = $lockedRows
                    ->filter(static fn (User $row): bool => $row->getKey() !== $lockedUser->getKey()
                        && $row->isSuperadmin()
                        && $row->is_active)
                    ->count();

                abort_if($otherActiveSuperadmins === 0, 403);
            }

            $previousRole = $lockedUser->role;
            $previousActive = $lockedUser->is_active;
            $previousEmail = $lockedUser->email;
            $previousName = $lockedUser->name;
            $previousLocale = $lockedUser->locale;
            $newLocale = (string) ($request->validated('locale') ?: $previousLocale);

            // Purge any outstanding reset/invitation token tied to the previous
            // address before mutating email; deactivation purges the current email below.
            if ($previousEmail !== $newEmail) {
                Password::broker()->deleteToken($lockedUser);
            }

            $lockedUser->fill([
                'name' => $newName,
                'email' => $newEmail,
                'locale' => $newLocale,
            ]);

            $lockedUser->forceFill([
                'role' => $newRole,
                'is_active' => $isActive,
                // Clear the remember token when deactivating so an older
                // remember-me cookie cannot authenticate through the recaller
                // path (nor silently sign back in if the account is re-enabled).
                ...(! $isActive ? ['remember_token' => null] : []),
            ])->save();

            // Reconcile company memberships when the account's global role changes.
            // Crossing the staff/client boundary detaches every existing company so
            // a former accountant cannot keep reading firms they used to service
            // (and a promoted client does not retain stale client pivots).
            $detachedCompanyIds = [];

            if ($previousRole !== $newRole) {
                if ($previousRole->companyRole() !== $newRole->companyRole()) {
                    $detachedCompanyIds = DB::table('company_user')
                        ->where('user_id', $lockedUser->getKey())
                        ->pluck('company_id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->values()
                        ->all();
                    $lockedUser->companies()->detach();
                } else {
                    $detachedCompanyIds = DB::table('company_user')
                        ->where('user_id', $lockedUser->getKey())
                        ->where('role_in_company', '!=', $newRole->companyRole()->value)
                        ->pluck('company_id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->values()
                        ->all();
                    DB::table('company_user')
                        ->where('user_id', $lockedUser->getKey())
                        ->where('role_in_company', '!=', $newRole->companyRole()->value)
                        ->delete();
                }
            }

            // A deactivated account must lose its open sessions and any pending
            // reset tokens immediately.
            if (! $isActive) {
                Password::broker()->deleteToken($lockedUser);
                DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $lockedUser->getKey())
                    ->delete();
            }

            $changes = [];

            if ($previousRole !== $newRole) {
                $changes['role'] = ['old' => $previousRole->value, 'new' => $newRole->value];
            }

            if ($previousActive !== $isActive) {
                $changes['is_active'] = ['old' => $previousActive, 'new' => $isActive];
            }

            if ($previousEmail !== $newEmail) {
                $changes['email'] = ['old' => $previousEmail, 'new' => $newEmail];
            }

            if ($previousName !== $newName) {
                $changes['name'] = ['old' => $previousName, 'new' => $newName];
            }

            if ($previousLocale !== $newLocale) {
                $changes['locale'] = ['old' => $previousLocale, 'new' => $newLocale];
            }

            return [
                'changes' => $changes,
                'detached_company_ids' => $detachedCompanyIds,
            ];
        });

        if ($outcome['changes'] !== [] || $outcome['detached_company_ids'] !== []) {
            $properties = ['changes' => $outcome['changes']];

            if ($outcome['detached_company_ids'] !== []) {
                $properties['detached_company_ids'] = $outcome['detached_company_ids'];
            }

            activity()
                ->causedBy($request->user())
                ->performedOn($user)
                ->event('user.updated')
                ->withProperties($properties)
                ->log('Updated user');
        }

        return Referrer::back($request, route('superadmin.users.show', $user))
            ->with('success', __('superadmin.user_updated'));
    }

    /**
     * Sets a password on behalf of someone who cannot receive mail.
     *
     * The alternative is an invitation link, which is useless while the
     * platform mail switch is off or while an address bounces. Whoever was
     * signed in with the old password loses their session, so an account
     * handed over this way is not left open somewhere else.
     */
    public function updatePassword(UpdatePasswordRequest $request, User $user): RedirectResponse
    {
        $user->forceFill([
            'password' => $request->validated('password'),
            'remember_token' => null,
        ])->save();

        Password::broker()->deleteToken($user);
        DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();

        activity()
            ->causedBy($request->user())
            ->performedOn($user)
            ->event('user.password_set')
            ->log('Set a new password');

        return Referrer::back($request, route('superadmin.users.show', $user))
            ->with('success', __('superadmin.password_set'));
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 403);

        DB::transaction(function () use ($user): void {
            $lockIds = User::query()
                ->where('role', UserRole::Superadmin->value)
                ->where('is_active', true)
                ->pluck('id')
                ->push($user->getKey())
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $lockedRows = User::query()
                ->whereIn('id', $lockIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var User $lockedUser */
            $lockedUser = $lockedRows->firstWhere('id', $user->getKey()) ?? abort(404);

            if ($lockedUser->isSuperadmin() && $lockedUser->is_active) {
                $otherActiveSuperadmins = $lockedRows
                    ->filter(static fn (User $row): bool => $row->getKey() !== $lockedUser->getKey()
                        && $row->isSuperadmin()
                        && $row->is_active)
                    ->count();

                abort_if($otherActiveSuperadmins === 0, 403);
            }

            $lockedUser->forceFill(['remember_token' => null])->saveQuietly();
            Password::broker()->deleteToken($lockedUser);
            DB::table(config('session.table', 'sessions'))->where('user_id', $lockedUser->getKey())->delete();
            $lockedUser->companies()->detach();
            $lockedUser->delete();
        });

        activity()
            ->causedBy($request->user())
            ->performedOn($user)
            ->event('user.deleted')
            ->log('Deleted user');

        return redirect()
            ->route('superadmin.users.index')
            ->with('success', __('superadmin.user_deleted'));
    }

    public function invite(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->is_active, 403);

        if (! $this->sendInvitation($user)) {
            return Referrer::back($request, route('superadmin.users.show', $user))
                ->with('error', __('superadmin.mail_disabled'));
        }

        $user->forceFill(['invited_at' => now()])->save();

        activity()
            ->causedBy($request->user())
            ->performedOn($user)
            ->event('user.invited')
            ->withProperties(['email' => $user->email])
            ->log('Sent account invitation');

        return Referrer::back($request, route('superadmin.users.show', $user))
            ->with('success', __('superadmin.invited'));
    }

    public function resetTwoFactor(Request $request, User $user): RedirectResponse
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        activity()
            ->causedBy($request->user())
            ->performedOn($user)
            ->event('user.two_factor_reset')
            ->log('Reset two-factor authentication');

        return Referrer::back($request, route('superadmin.users.show', $user))
            ->with('success', __('superadmin.two_factor_reset'));
    }

    /**
     * Signs the superadmin in as another account to reproduce a report.
     *
     * The original identity is kept in the session so the banner can offer a
     * way back, and impersonated sessions never reach a superadmin account.
     */
    public function impersonate(Request $request, User $user): RedirectResponse
    {
        abort_if($user->isSuperadmin(), 403);
        abort_unless($user->is_active, 403);

        $impersonator = $request->user();

        $request->session()->put(Impersonation::SESSION_KEY, $impersonator->getKey());
        $request->session()->put(Impersonation::PASSWORD_HASH_KEY, Impersonation::passwordFingerprint($impersonator));
        // Never carry a prior step-up password confirmation, viewing locale, or
        // company-view deduplication cache across an impersonation boundary.
        $request->session()->forget([
            'auth.password_confirmed_at',
            Impersonation::LOCALE_KEY,
        ]);
        CompanyReadAudit::forget($request);

        activity()
            ->causedBy($impersonator)
            ->performedOn($user)
            ->event('impersonation.started')
            ->log('Started impersonating user');

        Auth::login($user);
        Inertia::clearHistory();

        return redirect()
            ->route($user->role->homeRoute())
            ->with('success', __('impersonation.started', ['name' => $user->name]));
    }

    /**
     * Sends the link that lets the person choose their own password.
     *
     * Reports back whether it went out: with the platform mail switch off the
     * token would be minted and never delivered, and the superadmin needs to
     * know that setting a password by hand is now the only way in.
     */
    private function sendInvitation(User $user): bool
    {
        if (! Emails::enabled()) {
            return false;
        }

        $user->notify(new AccountInvitation(Password::broker()->createToken($user)));

        return true;
    }

    /**
     * @param  array<int, UserRole>|null  $roles
     * @return array<int, array<string, string>>
     */
    private function roleOptions(?array $roles = null): array
    {
        return array_values(array_map(
            static fn (UserRole $role): array => ['value' => $role->value, 'label' => $role->label()],
            $roles ?? UserRole::cases(),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'locale' => $user->locale,
            'is_active' => $user->is_active,
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            // Present when the caller listed users with the count eager
            // loaded. Reading it through getAttribute() would raise under
            // strict mode instead of falling through to the query.
            'companies_count' => (int) ($user->getAttributes()['companies_count'] ?? $user->companies()->count()),
            'email_verified' => $user->email_verified_at !== null,
            // "Pending" means invited but never signed in, which is the state
            // a superadmin usually needs to act on.
            'is_pending' => $user->last_login_at === null,
            'invited_at' => $user->invited_at?->toIso8601String(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
