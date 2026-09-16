<?php

namespace App\Models;

use App\Enums\DocumentType;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One document a customer handed to their accountant.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $uploaded_by
 * @property DocumentType $type
 * @property int $period_year
 * @property int $period_month
 * @property string $original_filename
 * @property string $file_path
 * @property int $file_size
 * @property string $file_hash
 * @property string|null $mime_type
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read User|null $uploader
 */
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    protected $fillable = [
        'company_id', 'uploaded_by', 'type', 'period_year', 'period_month',
        'original_filename', 'file_path', 'file_size', 'file_hash', 'mime_type', 'note',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['type' => DocumentType::class];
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
     * @param  Builder<Document>  $query
     */
    public function scopeForMonth(Builder $query, int $year, ?int $month = null): void
    {
        $query->where('period_year', $year);

        if ($month !== null) {
            $query->where('period_month', $month);
        }
    }

    /** The month this document is filed under, as "2026-06". */
    public function monthKey(): string
    {
        return sprintf('%04d-%02d', $this->period_year, $this->period_month);
    }
}
