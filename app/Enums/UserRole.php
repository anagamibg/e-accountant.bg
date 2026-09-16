<?php

namespace App\Enums;

/**
 * Global role of a user account.
 *
 * A user has exactly one global role. Access to individual companies is
 * granted separately through the company_user pivot table.
 */
enum UserRole: string
{
    /** Administers the whole platform: users, companies, settings, audit. */
    case Superadmin = 'superadmin';

    /** An accountant of the firm. Sees and uploads for assigned companies. */
    case Accountant = 'accountant';

    /** An end customer. Reads dashboards for the companies assigned to them. */
    case Client = 'client';

    public function label(): string
    {
        return match ($this) {
            self::Superadmin => __('roles.superadmin'),
            self::Accountant => __('roles.accountant'),
            self::Client => __('roles.client'),
        };
    }

    /** The landing route name for this role after login. */
    public function homeRoute(): string
    {
        return match ($this) {
            self::Superadmin => 'superadmin.dashboard',
            self::Accountant => 'accountant.companies.index',
            self::Client => 'client.home',
        };
    }

    /** The company pivot role that matches this global role. */
    public function companyRole(): CompanyRole
    {
        return match ($this) {
            self::Client => CompanyRole::Client,
            self::Accountant, self::Superadmin => CompanyRole::Accountant,
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
