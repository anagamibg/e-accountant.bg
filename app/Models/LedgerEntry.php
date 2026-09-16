<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One posting line of the chronological ledger.
 *
 * A posting appears twice in the source report — once under its own account
 * and once under the contra account — so aggregates always group by
 * account_code and never sum both sides of the same posting.
 *
 * @property int $id
 * @property int $import_id
 * @property int $company_id
 * @property int|null $superseded_by_import_id
 * @property string $account_code
 * @property Carbon $entry_date
 * @property string|null $doc_type
 * @property string|null $doc_number
 * @property string|null $contra_account_code
 * @property string|null $contra_analytic
 * @property string|null $leading_analytic
 * @property string|null $comment
 */
class LedgerEntry extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'import_id', 'company_id', 'superseded_by_import_id', 'account_code', 'entry_date',
        'doc_type', 'doc_number', 'qty_debit', 'qty_credit', 'qty_balance',
        'contra_account_code', 'contra_analytic', 'leading_analytic', 'comment',
        'debit', 'credit', 'running_balance', 'row_no',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'qty_debit' => 'decimal:3',
            'qty_credit' => 'decimal:3',
            'qty_balance' => 'decimal:3',
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
            'running_balance' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /**
     * Rows that currently count towards published figures.
     *
     * @param  Builder<LedgerEntry>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('superseded_by_import_id')
            ->whereHas('import', fn (Builder $import) => $import->active());
    }
}
