<?php

namespace App\Support;

use App\Models\Company;
use App\Services\ActiveDataQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Turns the period picker's query string into a Period.
 *
 * When nothing is requested it falls back to the latest month that actually
 * has published data, so a client opening the portal always lands on figures
 * rather than on an empty screen.
 */
class PeriodResolver
{
    public function __construct(private readonly ActiveDataQuery $data) {}

    public function resolve(Request $request, Company $company): Period
    {
        $rawPeriod = $request->query('period');
        $type = is_string($rawPeriod) ? $rawPeriod : 'month';
        [$defaultYear, $defaultMonth] = $this->defaultMonth($company);

        $minYear = Period::minAllowedYear();
        $maxYear = Period::latestSelectableYear();
        $defaultYear = max($minYear, min($maxYear, $defaultYear));

        $year = $this->queryInt($request->query('year'), $defaultYear);

        if ($year < $minYear || $year > $maxYear) {
            $year = $defaultYear;
        }

        $month = max(1, min(12, $this->queryInt($request->query('month'), $defaultMonth)));

        return match ($type) {
            'quarter' => Period::quarter(
                $year,
                max(1, min(4, $this->queryInt($request->query('quarter'), (int) ceil($month / 3)))),
            ),
            'year' => Period::year($year),
            'ytd' => Period::yearToDate($year, $month),
            'custom' => $this->custom($request, $year, $month, $minYear, $maxYear),
            default => Period::month($year, $month),
        };
    }

    /**
     * Month the dashboards open on: the newest one with data, else today.
     *
     * @return array{0: int, 1: int}
     */
    public function defaultMonth(Company $company): array
    {
        $latest = $this->data->latestMonth($company);

        if ($latest === null) {
            $now = CarbonImmutable::now();

            return [(int) $now->year, (int) $now->month];
        }

        [$year, $month] = explode('-', $latest);

        return [(int) $year, (int) $month];
    }

    private function custom(Request $request, int $year, int $month, int $minYear, int $maxYear): Period
    {
        $from = $this->parse($request->query('from'));
        $to = $this->parse($request->query('to'));

        if ($from === null || $to === null || $from->greaterThan($to)) {
            return Period::month($year, $month);
        }

        if ((int) $from->year < $minYear || (int) $from->year > $maxYear
            || (int) $to->year < $minYear || (int) $to->year > $maxYear) {
            return Period::month($year, $month);
        }

        // Count touched calendar months in O(1) before anything loops over
        // Period::months() and queries snapshots per month.
        $maxMonths = max(1, (int) config('accounting.periods.max_custom_months', 60));
        $monthsTouched = (((int) $to->year - (int) $from->year) * 12)
            + ((int) $to->month - (int) $from->month)
            + 1;

        if ($monthsTouched > $maxMonths) {
            return Period::month($year, $month);
        }

        return new Period($from, $to, 'custom');
    }

    private function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        if ($parsed === null || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed->startOfDay();
    }

    private function queryInt(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return $default;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || preg_match('/^-?\d+$/', $trimmed) !== 1) {
            return $default;
        }

        if (strlen(ltrim($trimmed, '-')) > 9) {
            return $default;
        }

        return (int) $trimmed;
    }
}
