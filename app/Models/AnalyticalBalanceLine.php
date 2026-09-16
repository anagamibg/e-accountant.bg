<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One analytic row of a trial balance broken down by analytic dimension.
 *
 * @property int $id
 * @property int $import_id
 * @property int $company_id
 * @property string $account_code
 * @property string|null $analytic_path
 * @property array<int, string>|null $analytic_levels
 * @property string|null $analytic_group
 * @property string|null $analytic_name
 */
class AnalyticalBalanceLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'import_id', 'company_id', 'account_code', 'analytic_path', 'analytic_levels',
        'analytic_group', 'analytic_name',
        'opening_debit', 'opening_credit', 'turnover_debit', 'turnover_credit',
        'closing_debit', 'closing_credit', 'row_no',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'analytic_levels' => 'array',
            'opening_debit' => 'decimal:2',
            'opening_credit' => 'decimal:2',
            'turnover_debit' => 'decimal:2',
            'turnover_credit' => 'decimal:2',
            'closing_debit' => 'decimal:2',
            'closing_credit' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }
}
