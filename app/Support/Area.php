<?php

namespace App\Support;

use App\Enums\UserRole;
use Illuminate\Http\Request;

/**
 * Which hat a screen is being worn under.
 *
 * The company and upload screens are the same work whether a superadmin or an
 * accountant is doing it, so they are mounted under both /superadmin and
 * /accountant. The area is what tells a controller where its redirects go and
 * which links to hand the page, so a screen entered as one role never quietly
 * sends the reader into the other.
 */
enum Area: string
{
    case Superadmin = 'superadmin';
    case Accountant = 'accountant';
    case Client = 'client';

    /** The area the current request was routed through. */
    public static function of(Request $request): self
    {
        $name = (string) ($request->route()?->getName() ?? '');

        return self::tryFrom((string) strtok($name, '.')) ?? self::Accountant;
    }

    /**
     * The area an account belongs to, wherever it happens to be reading.
     *
     * Area::of() answers "which hat is this screen being worn under", which
     * is not the same question: staff reading a company through /client are
     * in the client area but still belong to their own.
     */
    public static function forRole(UserRole $role): self
    {
        return match ($role) {
            UserRole::Superadmin => self::Superadmin,
            UserRole::Accountant => self::Accountant,
            UserRole::Client => self::Client,
        };
    }

    /** A named route inside this area: ->route('companies.show', $company). */
    public function route(string $name, mixed $parameters = []): string
    {
        return route($this->value.'.'.$name, $parameters);
    }

    /** True when this area administers the platform rather than working in it. */
    public function isSuperadmin(): bool
    {
        return $this === self::Superadmin;
    }
}
