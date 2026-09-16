<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account row of a synthetic trial balance snapshot.
 *
 * @property int $id
 * @property int $import_id
 * @property int $company_id
 * @property string $account_code
 * @property string|null $account_name
 * @property string $opening_debit
 * @property string $opening_credit
 * @property string $turnover_debit
 * @property string $turnover_credit
 * @property string $closing_debit
 * @property string $closing_credit
 */
class TrialBalanceLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'import_id', 'company_id', 'account_code', 'account_name',
        'opening_debit', 'opening_credit', 'turnover_debit', 'turnover_credit',
        'closing_debit', 'closing_credit', 'row_no',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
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
