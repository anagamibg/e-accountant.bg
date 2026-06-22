import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { formatMoney, formatMonth } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { ComparisonMonth, MonthComparison } from '@/types';

/**
 * Every month of the year in one table, so they can be read against each
 * other.
 *
 * The change column compares each month with the last month that has data
 * rather than with the calendar month before it: a gap in the uploads would
 * otherwise show up as a collapse and then a recovery.
 *
 * A month nothing has been uploaded for shows a dash. Printing 0.00 for it
 * would state that the company did no business that month, which is a
 * different claim from not knowing yet.
 */
export function MonthComparisonTable({
    comparison,
    currency,
}: {
    comparison: MonthComparison;
    currency: string;
}) {
    const { t, locale } = useTrans();
    const money = (value: number, signed = false) =>
        formatMoney(value, locale, currency, {
            signDisplay: signed ? 'always' : 'auto',
        });

    const withData = comparison.months.filter((month) => month.has_data);
    const changes = changesAgainstPreviousMonthWithData(comparison.months);

    return (
        <Card className="gap-4 py-5">
            <CardHeader className="px-5">
                <CardTitle className="text-sm font-semibold">
                    {t('dashboard.month_comparison')}
                </CardTitle>
                <p className="text-muted-foreground mt-1 text-xs">
                    {t('dashboard.month_comparison_hint', {
                        year: comparison.year,
                    })}
                </p>
            </CardHeader>

            {withData.length === 0 ? (
                <p className="text-muted-foreground px-5 text-sm">
                    {t('common.no_results')}
                </p>
            ) : (
                <div className="overflow-x-auto px-5">
                    <table className="w-full min-w-[34rem] text-sm">
                        <thead>
                            <tr className="text-muted-foreground border-b text-xs">
                                <th className="py-2 pr-3 text-left font-medium">
                                    {t('dashboard.period_month')}
                                </th>
                                <th className="py-2 pl-3 text-right font-medium">
                                    {t('dashboard.revenue')}
                                </th>
                                <th className="py-2 pl-3 text-right font-medium">
                                    {t('dashboard.expenses')}
                                </th>
                                <th className="py-2 pl-3 text-right font-medium">
                                    {t('dashboard.profit')}
                                </th>
                                <th className="py-2 pl-3 text-right font-medium">
                                    {t('dashboard.comparison_change')}
                                </th>
                                <th className="hidden py-2 pl-3 text-right font-medium sm:table-cell">
                                    {t('dashboard.comparison_cumulative')}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {comparison.months.map((month) => (
                                <tr
                                    key={month.month}
                                    className={cn(
                                        'border-b last:border-0',
                                        month.in_period && 'bg-muted/50',
                                        !month.has_data &&
                                            'text-muted-foreground',
                                    )}
                                >
                                    <th className="py-2 pr-3 text-left font-normal">
                                        {formatMonth(month.month, locale)}
                                    </th>
                                    {month.has_data ? (
                                        <>
                                            <td className="py-2 pl-3 text-right tabular-nums">
                                                {money(month.revenue)}
                                            </td>
                                            <td className="py-2 pl-3 text-right tabular-nums">
                                                {money(month.expenses)}
                                            </td>
                                            <td
                                                className={cn(
                                                    'py-2 pl-3 text-right font-medium tabular-nums',
                                                    month.profit < 0 &&
                                                        'text-destructive',
                                                )}
                                            >
                                                {money(month.profit)}
                                            </td>
                                            <td className="py-2 pl-3 text-right tabular-nums">
                                                <Change
                                                    value={changes[month.month]}
                                                    format={(value) =>
                                                        money(value, true)
                                                    }
                                                />
                                            </td>
                                            <td className="hidden py-2 pl-3 text-right tabular-nums sm:table-cell">
                                                {money(month.cumulative_profit)}
                                            </td>
                                        </>
                                    ) : (
                                        <td
                                            className="py-2 pl-3 text-right text-xs"
                                            colSpan={5}
                                        >
                                            {t('dashboard.comparison_no_data')}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                        <tfoot>
                            <tr className="border-t-2 font-medium">
                                <th className="py-2 pr-3 text-left">
                                    {t('dashboard.comparison_total', {
                                        year: comparison.year,
                                    })}
                                </th>
                                <td className="py-2 pl-3 text-right tabular-nums">
                                    {money(comparison.totals.revenue)}
                                </td>
                                <td className="py-2 pl-3 text-right tabular-nums">
                                    {money(comparison.totals.expenses)}
                                </td>
                                <td
                                    className={cn(
                                        'py-2 pl-3 text-right tabular-nums',
                                        comparison.totals.profit < 0 &&
                                            'text-destructive',
                                    )}
                                >
                                    {money(comparison.totals.profit)}
                                </td>
                                <td colSpan={2} />
                            </tr>
                        </tfoot>
                    </table>
                </div>
            )}
        </Card>
    );
}

function Change({
    value,
    format,
}: {
    value: number | undefined;
    format: (value: number) => string;
}) {
    if (value === undefined) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <span
            className={cn(
                value > 0 && 'text-emerald-600 dark:text-emerald-400',
                value < 0 && 'text-destructive',
            )}
        >
            {format(value)}
        </span>
    );
}

/**
 * The change in the result from one month with data to the next.
 *
 * @returns the change keyed by month; the first month with data has none.
 */
function changesAgainstPreviousMonthWithData(
    months: ComparisonMonth[],
): Record<string, number> {
    const changes: Record<string, number> = {};
    let previous: number | null = null;

    for (const month of months) {
        if (!month.has_data) {
            continue;
        }

        if (previous !== null) {
            changes[month.month] =
                Math.round((month.profit - previous) * 100) / 100;
        }

        previous = month.profit;
    }

    return changes;
}
