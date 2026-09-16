<?php

namespace App\Models;

use App\Enums\CompanyRole;
use App\Enums\UserRole;
use App\Support\Emails;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserRole $role
 * @property string $locale
 * @property bool $is_active
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $invited_at
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Company> $companies
 */
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * The role is deliberately not mass assignable: it may only be changed
     * through the superadmin user management screens.
     *
     * @var list<string>
     */
    protected $fillable = ['name', 'email', 'password', 'locale'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'invited_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'role' => UserRole::class,
        ];
    }

    /**
     * Companies this user is attached to, in either company role.
     *
     * @return BelongsToMany<Company, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)
            ->withPivot('role_in_company')
            ->withTimestamps();
    }

    /**
     * @return HasMany<Import, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(Import::class, 'uploaded_by');
    }

    public function isSuperadmin(): bool
    {
        return $this->role === UserRole::Superadmin;
    }

    public function isAccountant(): bool
    {
        return $this->role === UserRole::Accountant;
    }

    public function isClient(): bool
    {
        return $this->role === UserRole::Client;
    }

    /** True when the account can upload files for the given company. */
    public function isAccountantFor(Company $company): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isSuperadmin()) {
            return true;
        }

        if (! $this->isAccountant()) {
            return false;
        }

        return $this->companies()
            ->wherePivot('role_in_company', CompanyRole::Accountant->value)
            ->whereKey($company->getKey())
            ->exists();
    }

    /**
     * Constrain a users-table query to clients the given staff member is
     * allowed to attach while creating a company.
     *
     * Superadmins see every active client; accountants only see clients
     * already attached to a company they look after, so the create screen
     * never turns into a platform-wide customer directory.
     *
     * @param  Builder<User>|QueryBuilder  $query
     */
    public static function constrainAssignableClients(Builder|QueryBuilder $query, User $actor): void
    {
        if ($actor->isSuperadmin()) {
            return;
        }

        $query->whereExists(function (QueryBuilder $sub) use ($actor): void {
            $sub->selectRaw('1')
                ->from('company_user as client_membership')
                ->join('company_user as staff_membership', 'staff_membership.company_id', '=', 'client_membership.company_id')
                ->join('companies', 'companies.id', '=', 'client_membership.company_id')
                ->whereColumn('client_membership.user_id', 'users.id')
                ->where('client_membership.role_in_company', CompanyRole::Client->value)
                ->where('staff_membership.user_id', $actor->getKey())
                ->where('staff_membership.role_in_company', CompanyRole::Accountant->value)
                ->whereNull('companies.deleted_at');
        });
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeRole(Builder $query, UserRole $role): void
    {
        $query->where('role', $role->value);
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * The account can confirm its address, but whether the portal insists on
     * it is a setting; see EnsureEmailIsVerifiedIfRequired.
     */
    public function requiresEmailVerification(): bool
    {
        return Emails::verificationRequired();
    }

    /**
     * Laravel renders every queued notification in this language, so mails
     * always arrive in the language the recipient chose.
     */
    public function preferredLocale(): string
    {
        return $this->locale;
    }
}
