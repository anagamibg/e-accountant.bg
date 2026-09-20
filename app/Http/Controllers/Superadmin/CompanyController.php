<?php

namespace App\Http\Controllers\Superadmin;

use App\Enums\CompanyRole;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyEraser;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The company actions that belong to the superadmin alone.
 *
 * Looking at a company and editing it is ordinary work and lives in
 * App\Http\Controllers\Staff\CompanyController. Deciding who sees a company,
 * and removing it altogether, is not: it settles which customer sees which
 * figures, so it stays here and is reachable only under /superadmin.
 */
class CompanyController extends Controller
{
    /**
     * Removes a company for good, along with its data and its files.
     *
     * The name has to be typed back: the figures and the original
     * spreadsheets go with it, and there is nothing to restore afterwards.
     */
    public function destroy(Request $request, Company $company, CompanyEraser $eraser): RedirectResponse
    {
        $request->validate([
            'confirm' => ['required', 'string', Rule::in([$company->name])],
        ], [], ['confirm' => __('common.name')]);

        $name = $company->name;
        $eik = $company->eik;
        $summary = $eraser->summary($company);

        $eraser->erase($company);

        activity()
            ->causedBy($request->user())
            ->performedOn($company)
            ->event('company.deleted')
            ->withProperties([
                'name' => $name,
                'eik' => $eik,
                ...$summary,
            ])
            ->log('Deleted company');

        return redirect()
            ->route('superadmin.companies.index')
            ->with('success', __('superadmin.company_deleted', ['name' => $name]));
    }

    public function attachUser(Request $request, Company $company): RedirectResponse
    {
        $rawRole = $request->input('role_in_company');
        $roleInCompany = is_string($rawRole) ? CompanyRole::tryFrom($rawRole) : null;

        $userRule = Rule::exists(User::class, 'id')
            ->withoutTrashed()
            ->where('is_active', true);

        if ($roleInCompany !== null) {
            $userRule->whereIn('role', $roleInCompany->allowedUserRoleValues());
        }

        $validated = $request->validate([
            'role_in_company' => ['required', Rule::in(CompanyRole::values())],
            'user_id' => ['required', 'integer', $userRule],
        ]);

        $targetRole = CompanyRole::from((string) $validated['role_in_company']);
        $userId = (int) $validated['user_id'];

        DB::transaction(function () use ($company, $userId, $targetRole): void {
            // Lock Company first (consistent with ImportService / CompanyEraser),
            // then lock User to serialize against concurrent role changes,
            // deactivations, soft-deletes, or company erasure.
            $lockedCompany = Company::query()
                ->whereKey($company->getKey())
                ->lockForUpdate()
                ->first();

            abort_if($lockedCompany === null, 404);

            $target = User::query()
                ->whereKey($userId)
                ->lockForUpdate()
                ->first();

            if (
                $target === null
                || $target->trashed()
                || ! $target->is_active
                || ! in_array($target->role, $targetRole->allowedUserRoles(), true)
            ) {
                $label = __('validation.attributes.user_id');
                $attribute = $label === 'validation.attributes.user_id' ? 'user_id' : $label;

                throw ValidationException::withMessages([
                    'user_id' => __('validation.exists', ['attribute' => $attribute]),
                ]);
            }

            $lockedCompany->users()->syncWithoutDetaching([
                $target->getKey() => ['role_in_company' => $targetRole->value],
            ]);
        });

        activity()
            ->causedBy($request->user())
            ->performedOn($company)
            ->event('company.user_attached')
            ->withProperties([
                'user_id' => $userId,
                'role_in_company' => $targetRole->value,
            ])
            ->log('Assigned user to company');

        return Referrer::back($request, route('superadmin.companies.show', $company))
            ->with('success', __('superadmin.assigned'));
    }

    public function detachUser(Request $request, Company $company, User $user): RedirectResponse
    {
        DB::transaction(function () use ($company, $user): void {
            // Lock the user row so concurrent Staff\CompanyController::store()
            // assignability checks serialize against this detachment.
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            $company->users()->detach($user->getKey());
        });

        activity()
            ->causedBy($request->user())
            ->performedOn($company)
            ->event('company.user_detached')
            ->withProperties(['user_id' => $user->getKey()])
            ->log('Removed user from company');

        return Referrer::back($request, route('superadmin.companies.show', $company))
            ->with('success', __('superadmin.unassigned'));
    }
}
