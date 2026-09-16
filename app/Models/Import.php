<?php

namespace App\Models;

use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Enums\SourceSystem;
use Database\Factories\ImportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One uploaded Excel report.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $uploaded_by
 * @property SourceSystem|null $source_system
 * @property ReportType|null $report_type
 * @property ImportStatus $status
 * @property int $period_year
 * @property int $period_month
 * @property Carbon|null $period_from
 * @property Carbon|null $period_to
 * @property string|null $detected_company_name
 * @property string|null $detected_eik
 * @property string $currency
 * @property string $original_filename
 * @property string $file_path
 * @property int $file_size
 * @property string $file_hash
 * @property int $parser_version
 * @property int $row_count
 * @property array<string, mixed>|null $summary
 * @property array<string, mixed>|null $header_map
 * @property string|null $error_message
 * @property int|null $superseded_by_id
 * @property Carbon|null $imported_at
 * @property-read Company $company
 * @property-read User|null $uploader
 */
class Import extends Model
{
    /** @use HasFactory<ImportFactory> */
    use HasFactory;

    protected $fillable = [
        'company_id', 'uploaded_by', 'source_system', 'report_type', 'status',
        'period_year', 'period_month', 'period_from', 'period_to',
        'detected_company_name', 'detected_eik', 'currency',
        'original_filename', 'file_path', 'file_size', 'file_hash', 'parser_version',
        'row_count', 'summary', 'header_map', 'error_message', 'imported_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source_system' => SourceSystem::class,
            'report_type' => ReportType::class,
            'status' => ImportStatus::class,
            'period_from' => 'date',
            'period_to' => 'date',
            'imported_at' => 'datetime',
            'summary' => 'array',
            'header_map' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(Import::class, 'superseded_by_id');
    }

    /**
     * @return HasMany<TrialBalanceLine, $this>
     */
    public function trialBalanceLines(): HasMany
    {
        return $this->hasMany(TrialBalanceLine::class);
    }

    /**
     * @return HasMany<AnalyticalBalanceLine, $this>
     */
    public function analyticalBalanceLines(): HasMany
    {
        return $this->hasMany(AnalyticalBalanceLine::class);
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * Imports whose data is currently published.
     *
     * @param  Builder<Import>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', ImportStatus::Imported->value);
    }

    /**
     * @param  Builder<Import>  $query
     */
    public function scopeOfType(Builder $query, ReportType $type): void
    {
        $query->where('report_type', $type->value);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [ImportStatus::Parsed, ImportStatus::Failed], true);
    }

    public function periodLabel(): string
    {
        if ($this->period_from === null || $this->period_to === null) {
            return sprintf('%02d.%d', $this->period_month, $this->period_year);
        }

        return $this->period_from->format('d.m.Y').' – '.$this->period_to->format('d.m.Y');
    }

    /** Storage-relative directory holding the original file. */
    public function directory(): string
    {
        return "companies/{$this->company_id}/imports/{$this->getKey()}";
    }

    /**
     * Preloads whether a ledger import has any partially superseded rows so
     * list screens can call isNewestInChain() without issuing one query per row.
     *
     * @param  Builder<Import>  $query
     */
    public function scopeWithChainPosition(Builder $query): void
    {
        $query->withExists([
            'ledgerEntries as has_superseded_ledger_entries' => fn (Builder $entries) => $entries
                ->whereNotNull('superseded_by_import_id'),
        ]);
    }

    /**
     * Whether this upload may be removed.
     *
     * Only the newest of a period may go. Deleting one that has already been
     * replaced — whole or in part, as when a newer ledger supersedes a subset
     * of its dates — would restore its predecessor alongside the newer upload
     * and double-count published figures.
     */
    public function isNewestInChain(): bool
    {
        if ($this->superseded_by_id !== null) {
            return false;
        }

        if ($this->report_type !== ReportType::Ledger) {
            return true;
        }

        if (array_key_exists('has_superseded_ledger_entries', $this->attributes)) {
            return ! (bool) $this->attributes['has_superseded_ledger_entries'];
        }

        return ! $this->ledgerEntries()
            ->whereNotNull('superseded_by_import_id')
            ->exists();
    }
}
