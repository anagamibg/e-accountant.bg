<?php

namespace App\Models;

use App\Enums\CompanyRole;
use App\Enums\UserRole;
use App\Support\Platform;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A customer company whose accounting data is published in the portal.
 *
 * @property int $id
 * @property string $name
 * @property string $eik
 * @property string|null $vat_number
 * @property string|null $city
 * @property string|null $address
 * @property string|null $mol
 * @property string|null $notes
 * @property bool $is_active
 * @property int $data_version
 * @property array<int, string>|null $closing_account_prefixes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, User> $users
 * @property-read Collection<int, Import> $imports
 */
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'eik', 'vat_number', 'city', 'address', 'mol', 'notes',
        'is_active', 'closing_account_prefixes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'closing_account_prefixes' => 'array',
        ];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role_in_company')
            ->withTimestamps();
    }

    /**
     * Accountants responsible for uploading data for this company.
     *
     * @return BelongsToMany<User, $this>
     */
    public function accountants(): BelongsToMany
    {
        return $this->users()
            ->wherePivot('role_in_company', CompanyRole::Accountant->value)
            ->whereIn('users.role', CompanyRole::Accountant->allowedUserRoleValues());
    }

    /**
     * Customer users who read the dashboards.
     *
     * @return BelongsToMany<User, $this>
     */
    public function clients(): BelongsToMany
    {
        return $this->users()
            ->wherePivot('role_in_company', CompanyRole::Client->value)
            ->whereIn('users.role', CompanyRole::Client->allowedUserRoleValues());
    }

    /**
     * @return HasMany<Import, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(Import::class);
    }

    /**
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * Restricts a query to the companies a user may see.
     *
     * This is the single entry point for company visibility: every listing and
     * every route model binding must go through it.
     *
     * @param  Builder<Company>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->is_active) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($user->role === UserRole::Superadmin) {
            return;
        }

        if ($user->isClient()) {
            $query->where('is_active', true);
        }

        $query->whereHas('users', function (Builder $users) use ($user): void {
            $users->whereKey($user->getKey())
                ->where('company_user.role_in_company', $user->role->companyRole()->value);
        });
    }

    /**
     * Restricts a query to the companies a user is personally assigned to.
     *
     * Unlike visibleTo this does not widen for a superadmin: it answers "what
     * am I responsible for", which is what the accountant area is about.
     *
     * @param  Builder<Company>  $query
     */
    public function scopeAssignedTo(Builder $query, User $user): void
    {
        if (! $user->is_active) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereHas('users', function (Builder $users) use ($user): void {
            $users->whereKey($user->getKey())
                ->where('company_user.role_in_company', $user->role->companyRole()->value);
        });
    }

    /**
     * Account code prefixes that closing entries are posted to.
     *
     * Postings whose contra account starts with one of these prefixes are
     * excluded from revenue and expense aggregates, otherwise the year-end
     * close would cancel out the whole profit and loss.
     *
     * @return array<int, string>
     */
    public function closingAccountPrefixes(): array
    {
        $configured = $this->closing_account_prefixes;

        if (is_array($configured) && $configured !== []) {
            return array_values(array_filter(array_map('strval', $configured)));
        }

        return Platform::closingAccountPrefixes();
    }

    /** Invalidate cached dashboard aggregates for this company. */
    public function bumpDataVersion(): void
    {
        $this->newQuery()->whereKey($this->getKey())->increment('data_version');
        $this->refresh();
    }

    public function cacheKey(string $suffix): string
    {
        return "company:{$this->getKey()}:v{$this->data_version}:{$suffix}";
    }
}
