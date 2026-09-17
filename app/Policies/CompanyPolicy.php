<?php

namespace App\Policies;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;

/**
 * Access rules for a single company.
 *
 * Superadmins bypass every check through Gate::before, so the methods here
 * only describe what admins (accountants) and clients may do.
 */
class CompanyPolicy
{
    /** Any signed-in account may see the list; the query itself is scoped. */
    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Company $company): bool
    {
        return $this->isAttached($user, $company);
    }

    /** Only the assigned accountants may upload files for the company. */
    public function upload(User $user, Company $company): bool
    {
        return $user->isAccountant() && $this->isAttached($user, $company, CompanyRole::Accountant);
    }

    /**
     * Whether this person may put documents in the company's folder.
     *
     * Wider than upload(): the customer's own invoices and till reports are
     * the point of the folder, so anyone attached to the company may add to
     * it. What may be *parsed into figures* is still an accountant's job.
     */
    public function uploadDocuments(User $user, Company $company): bool
    {
        return $this->isAttached($user, $company);
    }

    /** Creating companies is an accountant or superadmin action. */
    public function create(User $user): bool
    {
        return $user->isAccountant();
    }

    public function update(User $user, Company $company): bool
    {
        return $user->isAccountant() && $this->isAttached($user, $company, CompanyRole::Accountant);
    }

    /** Attaching users to a company is reserved for superadmins. */
    public function attachUsers(User $user, Company $company): bool
    {
        return false;
    }

    public function delete(User $user, Company $company): bool
    {
        return false;
    }

    /** Viewing the client dashboards for the company. */
    public function viewDashboard(User $user, Company $company): bool
    {
        return $this->isAttached($user, $company);
    }

    private function isAttached(User $user, Company $company, ?CompanyRole $role = null): bool
    {
        if (! $user->is_active) {
            return false;
        }

        // Deactivated companies stay open to staff so they can inspect history
        // or switch them back on, while customers lose access completely.
        if ($user->isClient() && ! $company->is_active) {
            return false;
        }

        $query = $company->users()->whereKey($user->getKey());

        if ($role !== null) {
            $query->wherePivot('role_in_company', $role->value);
        } else {
            // Every membership must match the account's global role: a client
            // never rides on a stale accountant pivot, and an accountant never
            // gains read/workspace access through a mismatched client pivot.
            $query->wherePivot('role_in_company', $user->role->companyRole()->value);
        }

        return $query->exists();
    }
}
