<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One customer's arrangement of one company's overview.
 *
 * @property int $user_id
 * @property int $company_id
 * @property array<int, array<string, mixed>> $modules
 */
class DashboardLayout extends Model
{
    protected $fillable = ['user_id', 'company_id', 'modules'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['modules' => 'array'];
    }
}
