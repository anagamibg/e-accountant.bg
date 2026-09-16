<?php

namespace App\Enums;

/**
 * Relationship of a user to a single company.
 */
enum CompanyRole: string
{
    /** Customer-side viewer of the company dashboards. */
    case Client = 'client';

    /** Accountant responsible for uploading data for the company. */
    case Accountant = 'accountant';

    public function label(): string
    {
        return match ($this) {
            self::Client => __('roles.company_client'),
            self::Accountant => __('roles.company_accountant'),
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Global user roles permitted to hold this role on a company.
     *
     * @return list<UserRole>
     */
    public function allowedUserRoles(): array
    {
        return match ($this) {
            self::Client => [UserRole::Client],
            self::Accountant => [UserRole::Accountant, UserRole::Superadmin],
        };
    }

    /** @return list<string> */
    public function allowedUserRoleValues(): array
    {
        return array_map(static fn (UserRole $role): string => $role->value, $this->allowedUserRoles());
    }
}
