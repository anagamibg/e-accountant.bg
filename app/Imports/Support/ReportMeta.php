<?php

namespace App\Imports\Support;

use App\Enums\ReportType;
use App\Enums\SourceSystem;
use Carbon\CarbonImmutable;

/**
 * What a report says about itself in its header block.
 */
final class ReportMeta
{
    public function __construct(
        public readonly SourceSystem $source,
        public readonly ReportType $type,
        public readonly ?string $companyName = null,
        public readonly ?string $eik = null,
        public readonly ?CarbonImmutable $periodFrom = null,
        public readonly ?CarbonImmutable $periodTo = null,
        public readonly string $currency = 'EUR',
        public readonly ?string $title = null,
        /**
         * Whether the currency above was read from the report or assumed.
         *
         * A printed report usually states no currency. Assuming one is the
         * only way forward, but the accountant has to be told, because every
         * figure in the portal is denominated by it.
         */
        public readonly bool $currencyStated = true,
    ) {}

    /**
     * Reads the "Период / Валута / Фирма / ЕИК" block common to Плюс Минус
     * exports. Values are matched by their label, not by row position.
     */
    public static function fromHeader(Grid $grid, SourceSystem $source, ReportType $type, int $rows = 12): self
    {
        $head = $grid->headText($rows);

        return new self(
            source: $source,
            type: $type,
            companyName: self::capture($head, '/Фирма\s*:?\s*(.+)/ui'),
            eik: self::normaliseEik(self::capture($head, '/(?:ЕИК|Булстат|БУЛСТАТ)\s*:?\s*([\d\s]+)/ui')),
            periodFrom: Value::date(self::capture($head, '/Период\s*:?\s*([\d.\/-]+)\s*[-–—]\s*[\d.\/-]+/ui')),
            periodTo: Value::date(self::capture($head, '/Период\s*:?\s*[\d.\/-]+\s*[-–—]\s*([\d.\/-]+)/ui')),
            currency: self::detectCurrency($head),
            title: $grid->text(0, 0),
        );
    }

    public function withType(ReportType $type): self
    {
        return new self(
            $this->source, $type, $this->companyName, $this->eik,
            $this->periodFrom, $this->periodTo, $this->currency, $this->title,
            $this->currencyStated,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source->value,
            'type' => $this->type->value,
            'company_name' => $this->companyName,
            'eik' => $this->eik,
            'period_from' => $this->periodFrom?->toDateString(),
            'period_to' => $this->periodTo?->toDateString(),
            'currency' => $this->currency,
            'currency_stated' => $this->currencyStated,
            'title' => $this->title,
        ];
    }

    private static function capture(string $subject, string $pattern): ?string
    {
        if (preg_match($pattern, $subject, $matches) !== 1) {
            return null;
        }

        return Value::text($matches[1]);
    }

    private static function normaliseEik(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return $digits === '' ? null : $digits;
    }

    private static function detectCurrency(string $head): string
    {
        if (preg_match('/Валута\s*:?\s*(.+)/ui', $head, $matches) !== 1) {
            return 'EUR';
        }

        $value = mb_strtolower($matches[1]);

        return match (true) {
            str_contains($value, 'лев') || str_contains($value, 'bgn') || str_contains($value, 'лв') => 'BGN',
            str_contains($value, 'usd') || str_contains($value, 'долар') => 'USD',
            default => 'EUR',
        };
    }
}
