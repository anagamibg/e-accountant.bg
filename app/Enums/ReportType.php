<?php

namespace App\Enums;

/**
 * Kind of accounting report contained in an uploaded file.
 */
enum ReportType: string
{
    /** Synthetic trial balance — one row per account (Оборотна ведомост). */
    case TrialBalance = 'trial_balance';

    /** Trial balance broken down by analytic dimension (ОВ по сметки). */
    case AnalyticalBalance = 'analytical_balance';

    /** Chronological ledger — one row per posting (хронологична ведомост). */
    case Ledger = 'ledger';

    /** Payroll sheet (ведомост за заплати) — planned for a later phase. */
    case Payroll = 'payroll';

    public function label(): string
    {
        return match ($this) {
            self::TrialBalance => __('reports.trial_balance'),
            self::AnalyticalBalance => __('reports.analytical_balance'),
            self::Ledger => __('reports.ledger'),
            self::Payroll => __('reports.payroll'),
        };
    }

    /**
     * Report types a client dashboard can be built from today.
     *
     * @return array<int, self>
     */
    public static function supported(): array
    {
        return [self::TrialBalance, self::AnalyticalBalance, self::Ledger];
    }

    /** True when the report is a point-in-time snapshot rather than dated rows. */
    public function isSnapshot(): bool
    {
        return $this === self::TrialBalance || $this === self::AnalyticalBalance;
    }
}
