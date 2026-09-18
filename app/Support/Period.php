<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A closed date range the dashboards are calculated for.
 *
 * Periods are always whole days and inclusive on both ends, which matches how
 * the source reports state their own coverage ("01.01.2026 - 30.06.2026").
 */
final readonly class Period
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $type = 'custom',
    ) {
        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException('Period start must not be after its end.');
        }
    }

    public static function month(int $year, int $month): self
    {
        $from = CarbonImmutable::create($year, $month, 1)->startOfDay();

        return new self($from, $from->endOfMonth()->startOfDay(), 'month');
    }

    public static function quarter(int $year, int $quarter): self
    {
        $from = CarbonImmutable::create($year, ($quarter - 1) * 3 + 1, 1)->startOfDay();

        return new self($from, $from->addMonths(2)->endOfMonth()->startOfDay(), 'quarter');
    }

    public static function year(int $year): self
    {
        $from = CarbonImmutable::create($year, 1, 1)->startOfDay();

        return new self($from, $from->endOfYear()->startOfDay(), 'year');
    }

    /** Year to date, ending with the given month. */
    public static function yearToDate(int $year, int $month): self
    {
        return new self(
            CarbonImmutable::create($year, 1, 1)->startOfDay(),
            CarbonImmutable::create($year, $month, 1)->endOfMonth()->startOfDay(),
            'ytd',
        );
    }

    /**
     * The years an upload form may offer, newest first.
     *
     * From the first year the portal keeps books for to the year the clock is
     * in. It moves with the clock rather than ending at a year somebody typed
     * in once: on 1 January the new year is simply there, and nobody has to
     * remember to add it.
     *
     * It does not reach into the future. Both forms file work that has
     * happened — a report for a month that has closed, an invoice that has
     * been issued — and a list of years nobody will pick is a list that makes
     * the right one harder to find.
     *
     * @return array<int, int>
     */
    public static function selectableYears(): array
    {
        return range(self::latestSelectableYear(), self::firstSelectableYear());
    }

    /** The newest year a form may offer, and the highest one it accepts. */
    public static function latestSelectableYear(): int
    {
        return (int) now()->year;
    }

    /** The oldest, from config, and never past the year we are in. */
    public static function firstSelectableYear(): int
    {
        return min(
            (int) config('accounting.periods.first_year', 2025),
            self::latestSelectableYear(),
        );
    }

    /** The earliest calendar year accepted by period filters and upload rules. */
    public static function minAllowedYear(): int
    {
        return min(
            (int) config('accounting.periods.min_year', 2000),
            self::firstSelectableYear(),
        );
    }

    /**
     * Standard picker periods within allowed calendar bounds have a small,
     * finite key space and are safe to persist in eviction-free cache stores.
     * Arbitrary custom date ranges do not and must never write cache files.
     */
    public function isCacheable(): bool
    {
        if (! in_array($this->type, ['month', 'quarter', 'ytd', 'year'], true)) {
            return false;
        }

        return (int) $this->from->year >= self::minAllowedYear()
            && (int) $this->to->year <= self::latestSelectableYear();
    }

    /** The period of the same length immediately before this one. */
    public function previous(): self
    {
        return match ($this->type) {
            'month' => self::month(
                (int) $this->from->subMonth()->year,
                (int) $this->from->subMonth()->month,
            ),
            'quarter' => self::quarter(
                (int) $this->from->subMonths(3)->year,
                (int) $this->from->subMonths(3)->quarter,
            ),
            'year' => self::year((int) $this->from->subYear()->year),
            'ytd' => self::yearToDate((int) $this->from->subYear()->year, (int) $this->to->month),
            default => new self(
                $this->from->subDays($this->lengthInDays()),
                $this->to->subDays($this->lengthInDays()),
                'custom',
            ),
        };
    }

    public function lengthInDays(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /** True when the period covers whole calendar months only. */
    public function isWholeMonths(): bool
    {
        return $this->from->isSameDay($this->from->startOfMonth())
            && $this->to->isSameDay($this->to->endOfMonth()->startOfDay());
    }

    /**
     * Calendar months touched by the period, as "YYYY-MM" keys.
     *
     * @return array<int, string>
     */
    public function months(): array
    {
        $months = [];
        $cursor = $this->from->startOfMonth();

        while ($cursor->lessThanOrEqualTo($this->to)) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->addMonth();
        }

        return $months;
    }

    public function contains(CarbonImmutable $date): bool
    {
        return $date->betweenIncluded($this->from, $this->to);
    }

    public function overlaps(self $other): bool
    {
        return $this->from->lessThanOrEqualTo($other->to)
            && $this->to->greaterThanOrEqualTo($other->from);
    }

    public function equals(self $other): bool
    {
        return $this->from->isSameDay($other->from) && $this->to->isSameDay($other->to);
    }

    public function key(): string
    {
        return $this->from->format('Ymd').'-'.$this->to->format('Ymd');
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
        ];
    }
}
