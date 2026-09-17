<?php

namespace App\Policies;

use App\Models\User;

/**
 * User administration is a superadmin-only area.
 *
 * Every method returns false here; Gate::before grants superadmins access.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return false;
    }

    public function view(User $user, User $target): bool
    {
        return $user->is($target);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, User $target): bool
    {
        return $user->is($target);
    }

    public function delete(User $user, User $target): bool
    {
        return false;
    }

    /** Superadmins may sign in as another account, but never as a superadmin. */
    public function impersonate(User $user, User $target): bool
    {
        return false;
    }
}
