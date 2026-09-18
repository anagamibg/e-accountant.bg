import { Head } from '@inertiajs/react';
import { ChevronRight, ListTree, Search } from 'lucide-react';
import { Fragment, useMemo, useState } from 'react';
import { Amount } from '@/components/dashboard/amount';
import { DataBanner } from '@/components/dashboard/data-banner';
import { EmptyState } from '@/components/dashboard/empty-state';
import { PageHeader } from '@/components/dashboard/page-header';
import { PeriodPicker } from '@/components/dashboard/period-picker';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { currencySymbol } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type {
    AnalyticalRow,
    CompanyDetail,
    DashboardContext,
    PeriodSelection,
    TrialBalanceRow,
} from '@/types';

type Props = {
    company: CompanyDetail;
    period: PeriodSelection;
    context: DashboardContext;
    rows: (TrialBalanceRow & { class: number })[];
    analytical: AnalyticalRow[];
    snapshot: {
        id: number;
        period_label: string;
        period_to: string | null;
        currency: string;
    } | null;
};

/**
 * The account column takes whatever the figures leave it.
 *
 * `max-w-0` stops a long account name from setting the column's width — it is
 * the reason the table used to be half a screen wider than the window —
 * `w-full` hands it everything the figures do not need, and the minimum keeps
 * it readable when there is nothing to spare.
 */
const ACCOUNT_COLUMN = 'w-full max-w-0 min-w-52';

/**
 * The trial balance, grouped by account class and expandable to the analytic
 * rows the accountant booked against each account.
 */
export default function TrialBalance({
    company,
    period,
    context,
    rows,
    analytical,
    snapshot,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState('');
    const [expanded, setExpanded] = useState<string[]>([]);

    const currency = snapshot?.currency ?? context.currency ?? 'EUR';
    const months = Object.keys(context.coverage ?? {})
        .sort()
        .reverse();

    const analyticsByAccount = useMemo(() => {
        const map = new Map<string, AnalyticalRow[]>();

        for (const row of analytical) {
            const list = map.get(row.account_code) ?? [];
            list.push(row);
            map.set(row.account_code, list);
        }

        return map;
    }, [analytical]);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        if (!term) {
            return rows;
        }

        return rows.filter(
            (row) =>
                row.account_code.toLowerCase().includes(term) ||
                (row.account_name ?? '').toLowerCase().includes(term),
        );
    }, [rows, search]);

    const grouped = useMemo(() => {
        const map = new Map<number, typeof filtered>();

        for (const row of filtered) {
            const list = map.get(row.class) ?? [];
            list.push(row);
            map.set(row.class, list);
        }

        return [...map.entries()].sort((a, b) => a[0] - b[0]);
    }, [filtered]);

    const totals = useMemo(
        () =>
            filtered.reduce(
                (acc, row) => ({
                    opening_debit: acc.opening_debit + row.opening_debit,
                    opening_credit: acc.opening_credit + row.opening_credit,
                    turnover_debit: acc.turnover_debit + row.turnover_debit,
                    turnover_credit: acc.turnover_credit + row.turnover_credit,
                    closing_debit: acc.closing_debit + row.closing_debit,
                    closing_credit: acc.closing_credit + row.closing_credit,
                }),
                {
                    opening_debit: 0,
                    opening_credit: 0,
                    turnover_debit: 0,
                    turnover_credit: 0,
                    closing_debit: 0,
                    closing_credit: 0,
                },
            ),
        [filtered],
    );

    const toggle = (code: string) =>
        setExpanded((current) =>
            current.includes(code)
                ? current.filter((item) => item !== code)
                : [...current, code],
        );

    return (
        <>
            <Head title={`${t('trial_balance.title')} — ${company.name}`} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('trial_balance.title')}
                    subtitle={company.name}
                    actions={
                        months.length > 0 && (
                            <PeriodPicker period={period} months={months} />
                        )
                    }
                >
                    <DataBanner context={context} />
                </PageHeader>

                {rows.length === 0 ? (
                    <EmptyState
                        icon={ListTree}
                        title={t('trial_balance.empty')}
                        description={t('dashboard.no_data_body')}
                    />
                ) : (
                    <Card className="gap-0 overflow-hidden py-0">
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b p-3">
                            <div className="relative w-full max-w-sm">
                                <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                                <Input
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    placeholder={t(
                                        'trial_balance.search_placeholder',
                                    )}
                                    className="pl-9"
                                />
                            </div>

                            {/* Said once here rather than on each of the six
                                figures in every row, which is where the width
                                for the account names comes from. */}
                            <p className="text-muted-foreground text-xs">
                                {t('trial_balance.amounts_in', {
                                    currency: currencySymbol(locale, currency),
                                })}
                            </p>
                        </div>

                        <Table>
                            {/* Grouped over two rows, as the report itself
                                prints it. Spelled out per column, "Начално
                                салдо Кредит" was wider than any figure under
                                it and pushed the last column off the screen. */}
                            <TableHeader>
                                <TableRow>
                                    <TableHead className={ACCOUNT_COLUMN} />
                                    <TableHead
                                        colSpan={2}
                                        className="border-l text-center"
                                    >
                                        {t('accounting.opening_balance')}
                                    </TableHead>
                                    <TableHead
                                        colSpan={2}
                                        className="border-l text-center"
                                    >
                                        {t('accounting.turnover')}
                                    </TableHead>
                                    <TableHead
                                        colSpan={2}
                                        className="border-l text-center"
                                    >
                                        {t('accounting.closing_balance')}
                                    </TableHead>
                                </TableRow>
                                <TableRow>
                                    <TableHead className={ACCOUNT_COLUMN}>
                                        {t('common.account')}
                                    </TableHead>
                                    <TableHead className="border-l text-right">
                                        {t('common.debit')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('common.credit')}
                                    </TableHead>
                                    <TableHead className="border-l text-right">
                                        {t('common.debit')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('common.credit')}
                                    </TableHead>
                                    <TableHead className="border-l text-right">
                                        {t('common.debit')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('common.credit')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>

                            <TableBody>
                                {grouped.map(([accountClass, classRows]) => (
                                    <Fragment key={accountClass}>
                                        <TableRow className="bg-muted/40 hover:bg-muted/40">
                                            <TableCell
                                                colSpan={7}
                                                className="text-muted-foreground py-1.5 text-xs font-medium tracking-wide uppercase"
                                            >
                                                {t(
                                                    `accounting.class.${accountClass}`,
                                                )}
                                            </TableCell>
                                        </TableRow>

                                        {classRows.map((row) => {
                                            const analytics =
                                                analyticsByAccount.get(
                                                    row.account_code,
                                                ) ?? [];
                                            const isOpen = expanded.includes(
                                                row.account_code,
                                            );

                                            return (
                                                <Fragment
                                                    key={row.account_code}
                                                >
                                                    <TableRow
                                                        className={cn(
                                                            analytics.length >
                                                                0 &&
                                                                'cursor-pointer',
                                                        )}
                                                        onClick={() =>
                                                            analytics.length >
                                                                0 &&
                                                            toggle(
                                                                row.account_code,
                                                            )
                                                        }
                                                    >
                                                        <TableCell
                                                            className={cn(
                                                                ACCOUNT_COLUMN,
                                                                'font-medium',
                                                            )}
                                                        >
                                                            <span className="flex items-center gap-1.5">
                                                                {analytics.length >
                                                                0 ? (
                                                                    <ChevronRight
                                                                        className={cn(
                                                                            'text-muted-foreground size-3.5 shrink-0 transition-transform',
                                                                            isOpen &&
                                                                                'rotate-90',
                                                                        )}
                                                                    />
                                                                ) : (
                                                                    <span className="w-3.5 shrink-0" />
                                                                )}
                                                                {/* Wide enough to line the codes up, free to
                                                                    grow past it: an analytic code like 204/10
                                                                    ran straight into the name. */}
                                                                <span className="tabular text-muted-foreground min-w-12 shrink-0">
                                                                    {
                                                                        row.account_code
                                                                    }
                                                                </span>
                                                                <span
                                                                    className="min-w-0 truncate"
                                                                    title={
                                                                        row.account_name ??
                                                                        undefined
                                                                    }
                                                                >
                                                                    {
                                                                        row.account_name
                                                                    }
                                                                </span>
                                                            </span>
                                                        </TableCell>
                                                        <TableCell className="border-l text-right">
                                                            <Amount
                                                                value={
                                                                    row.opening_debit
                                                                }
                                                                currency={
                                                                    currency
                                                                }
                                                                unit={false}
                                                            />
                                                        </TableCell>
                                                        <TableCell className="text-right">
                                                            <Amount
                                                                value={
                                                                    row.opening_credit
                                                                }
                                                                currency={
                                                                    currency
                                                                }
                                                                unit={false}
                                                            />
                                                        </TableCell>
                                                        <TableCell className="border-l text-right">
                                                            <Amount
                                                                value={
                                                                    row.turnover_debit
                                                                }
                                                                currency={
                                                                    currency
                                                                }
                                                                colored
                                                                unit={false}
                                                            />
                                                        </TableCell>
                                                        <TableCell className="text-right">
                                                            <Amount
                                                                value={
                                                                    row.turnover_credit
                                                                }
                                                                currency={
                                                                    currency
                                                                }
                                                                colored
                                                                unit={false}
                                                            />
                                                        </TableCell>
                                                        <TableCell className="border-l text-right font-medium">
                                                            <Amount
                                                                value={
                                                                    row.closing_debit
                                                                }
                                                                currency={
                                                                    currency
                                                                }
                                                                unit={false}
                                                            />
                                                        </TableCell>
                                                        <TableCell className="text-right font-medium">
                                                            <Amount
                                                                value={
                                                                    row.closing_credit
                                                                }
                                                                currency={
                                                                    currency
                                                                }
                                                                unit={false}
                                                            />
                                                        </TableCell>
                                                    </TableRow>

                                                    {isOpen &&
                                                        analytics.map(
                                                            (item, index) => (
                                                                <TableRow
                                                                    key={`${row.account_code}-${index}`}
                                                                    className="bg-muted/20"
                                                                >
                                                                    <TableCell
                                                                        className={cn(
                                                                            ACCOUNT_COLUMN,
                                                                            'text-muted-foreground truncate pl-11 text-xs',
                                                                        )}
                                                                        title={
                                                                            item.analytic_path ??
                                                                            undefined
                                                                        }
                                                                    >
                                                                        {item.analytic_path ??
                                                                            t(
                                                                                'accounting.no_analytic',
                                                                            )}
                                                                    </TableCell>
                                                                    <TableCell className="border-l text-right text-xs">
                                                                        <Amount
                                                                            value={
                                                                                item.opening_debit
                                                                            }
                                                                            currency={
                                                                                currency
                                                                            }
                                                                            unit={
                                                                                false
                                                                            }
                                                                        />
                                                                    </TableCell>
                                                                    <TableCell className="text-right text-xs">
                                                                        <Amount
                                                                            value={
                                                                                item.opening_credit
                                                                            }
                                                                            currency={
                                                                                currency
                                                                            }
                                                                            unit={
                                                                                false
                                                                            }
                                                                        />
                                                                    </TableCell>
                                                                    <TableCell className="border-l text-right text-xs">
                                                                        <Amount
                                                                            value={
                                                                                item.turnover_debit
                                                                            }
                                                                            currency={
                                                                                currency
                                                                            }
                                                                            colored
                                                                            unit={
                                                                                false
                                                                            }
                                                                        />
                                                                    </TableCell>
                                                                    <TableCell className="text-right text-xs">
                                                                        <Amount
                                                                            value={
                                                                                item.turnover_credit
                                                                            }
                                                                            currency={
                                                                                currency
                                                                            }
                                                                            colored
                                                                            unit={
                                                                                false
                                                                            }
                                                                        />
                                                                    </TableCell>
                                                                    <TableCell className="border-l text-right text-xs">
                                                                        <Amount
                                                                            value={
                                                                                item.closing_debit
                                                                            }
                                                                            currency={
                                                                                currency
                                                                            }
                                                                            unit={
                                                                                false
                                                                            }
                                                                        />
                                                                    </TableCell>
                                                                    <TableCell className="text-right text-xs">
                                                                        <Amount
                                                                            value={
                                                                                item.closing_credit
                                                                            }
                                                                            currency={
                                                                                currency
                                                                            }
                                                                            unit={
                                                                                false
                                                                            }
                                                                        />
                                                                    </TableCell>
                                                                </TableRow>
                                                            ),
                                                        )}
                                                </Fragment>
                                            );
                                        })}
                                    </Fragment>
                                ))}
                            </TableBody>

                            <TableFooter>
                                <TableRow>
                                    <TableCell
                                        className={cn(
                                            ACCOUNT_COLUMN,
                                            'font-semibold',
                                        )}
                                    >
                                        {t('common.total')}
                                    </TableCell>
                                    <TableCell className="border-l text-right font-semibold">
                                        <Amount
                                            value={totals.opening_debit}
                                            currency={currency}
                                            muted={false}
                                            unit={false}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right font-semibold">
                                        <Amount
                                            value={totals.opening_credit}
                                            currency={currency}
                                            muted={false}
                                            unit={false}
                                        />
                                    </TableCell>
                                    <TableCell className="border-l text-right font-semibold">
                                        <Amount
                                            value={totals.turnover_debit}
                                            currency={currency}
                                            muted={false}
                                            unit={false}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right font-semibold">
                                        <Amount
                                            value={totals.turnover_credit}
                                            currency={currency}
                                            muted={false}
                                            unit={false}
                                        />
                                    </TableCell>
                                    <TableCell className="border-l text-right font-semibold">
                                        <Amount
                                            value={totals.closing_debit}
                                            currency={currency}
                                            muted={false}
                                            unit={false}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right font-semibold">
                                        <Amount
                                            value={totals.closing_credit}
                                            currency={currency}
                                            muted={false}
                                            unit={false}
                                        />
                                    </TableCell>
                                </TableRow>
                            </TableFooter>
                        </Table>
                    </Card>
                )}
            </div>
        </>
    );
}
