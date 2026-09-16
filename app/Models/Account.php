<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account of a company's chart of accounts, discovered from imports.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string|null $name
 * @property int|null $class
 */
class Account extends Model
{
    protected $fillable = ['company_id', 'code', 'name', 'class'];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @param  Builder<Account>  $query
     */
    public function scopeOfClass(Builder $query, int $class): void
    {
        $query->where('class', $class);
    }

    public static function classFor(string $code): ?int
    {
        $first = substr(ltrim($code), 0, 1);

        return ctype_digit($first) ? (int) $first : null;
    }
}
