import { Head, router } from '@inertiajs/react';
import { ScrollText, Search, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Amount } from '@/components/dashboard/amount';
import { EmptyState } from '@/components/dashboard/empty-state';
import { PageHeader } from '@/components/dashboard/page-header';
import { PeriodPicker } from '@/components/dashboard/period-picker';
import { DataPagination, type Paginated } from '@/components/data-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDate, formatNumber } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import type {
    CompanyDetail,
    DashboardContext,
    LedgerRow,
    PeriodSelection,
} from '@/types';

type Props = {
    company: CompanyDetail;
    period: PeriodSelection;
    context: DashboardContext;
    entries: Paginated<LedgerRow>;
    totals: { debit: number; credit: number; rows: number };
    filters: { account?: string; doc_type?: string; search?: string };
    accounts: { code: string; name: string | null }[];
    docTypes: string[];
};

const ALL = '__all__';

/**
 * Posting-level view with filters, used both for browsing and as the landing
 * place when drilling down from a chart.
 */
export default function Ledger({
    company,
    period,
    context,
    entries,
    totals,
    filters,
    accounts,
    docTypes,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search ?? '');
    const currency = context.currency ?? 'EUR';
    const months = Object.keys(context.coverage ?? {})
        .sort()
        .reverse();

    const apply = (next: Record<string, string | undefined>) => {
        const params = new URLSearchParams(window.location.search);

        for (const [key, value] of Object.entries(next)) {
            if (value === undefined || value === '' || value === ALL) {
                params.delete(key);
            } else {
                params.set(key, value);
            }
        }

        params.delete('page');

        router.get(
            `${window.location.pathname}?${params.toString()}`,
            undefined,
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    };

    // Debounce the free-text search so typing does not fire a request per key.
    useEffect(() => {
        if ((filters.search ?? '') === search) {
            return;
        }

        const timer = setTimeout(() => apply({ search }), 400);

        return () => clearTimeout(timer);
    }, [search]);

    const hasFilters =
        Boolean(filters.account) ||
        Boolean(filters.doc_type) ||
        Boolean(filters.search);

    return (
        <>
            <Head title={`${t('ledger.title')} — ${company.name}`} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('ledger.title')}
                    subtitle={company.name}
                    actions={<PeriodPicker period={period} months={months} />}
                />

                <Card className="gap-0 overflow-hidden py-0">
                    <div className="flex flex-wrap items-center gap-2 border-b p-3">
                        <div className="relative min-w-0 flex-1 sm:max-w-sm">
                            <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                            <Input
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder={t('ledger.search_placeholder')}
                                className="pl-9"
                            />
                        </div>

                        <Select
                            value={filters.account || ALL}
                            onValueChange={(value) => apply({ account: value })}
                        >
                            <SelectTrigger className="w-[190px]">
                                <SelectValue
                                    placeholder={t('ledger.filter_account')}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                {accounts.map((account) => (
                                    <SelectItem
                                        key={account.code}
                                        value={account.code}
                                    >
                                        {account.code} {account.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <Select
                            value={filters.doc_type || ALL}
                            onValueChange={(value) =>
                                apply({ doc_type: value })
                            }
                        >
                            <SelectTrigger className="w-[150px]">
                                <SelectValue
                                    placeholder={t('ledger.filter_doc_type')}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                {docTypes.map((type) => (
                                    <SelectItem key={type} value={type}>
                                        {type}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        {hasFilters && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => {
                                    setSearch('');
                                    apply({
                                        account: undefined,
                                        doc_type: undefined,
                                        search: undefined,
                                    });
                                }}
                            >
                                <X className="size-4" />
                                {t('common.reset')}
                            </Button>
                        )}

                        <Badge variant="secondary" className="ml-auto">
                            {t('ledger.rows', {
                                count: formatNumber(totals.rows, locale, 0),
                            })}
                        </Badge>
                    </div>

                    {entries.data.length === 0 ? (
                        <EmptyState
                            icon={ScrollText}
                            title={t('ledger.empty')}
                        />
                    ) : (
                        <>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-24">
                                            {t('common.date')}
                                        </TableHead>
                                        <TableHead className="w-28">
                                            {t('accounting.document')}
                                        </TableHead>
                                        <TableHead className="w-44">
                                            {t('common.account')}
                                        </TableHead>
                                        <TableHead className="w-28">
                                            {t('accounting.contra_account')}
                                        </TableHead>
                                        {/* The one column that gives way: it
                                            takes what the others leave rather
                                            than a fixed share of its own. */}
                                        <TableHead className="w-full max-w-0 min-w-32">
                                            {t('accounting.analytic')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('common.debit')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('common.credit')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>

                                <TableBody>
                                    {entries.data.map((entry) => (
                                        <TableRow key={entry.id}>
                                            <TableCell className="tabular whitespace-nowrap">
                                                {formatDate(
                                                    entry.entry_date,
                                                    locale,
                                                )}
                                            </TableCell>
                                            <TableCell className="text-xs">
                                                <span className="font-medium">
                                                    {entry.doc_type}
                                                </span>{' '}
                                                <span className="text-muted-foreground tabular">
                                                    {entry.doc_number}
                                                </span>
                                            </TableCell>
                                            <TableCell>
                                                <span className="tabular text-muted-foreground mr-1.5">
                                                    {entry.account_code}
                                                </span>
                                                <span className="text-xs">
                                                    {entry.account_name}
                                                </span>
                                            </TableCell>
                                            <TableCell className="tabular text-muted-foreground text-xs">
                                                {entry.contra_account_code ??
                                                    '—'}
                                            </TableCell>
                                            <TableCell
                                                className="text-muted-foreground w-full max-w-0 truncate text-xs"
                                                title={
                                                    entry.leading_analytic ??
                                                    entry.contra_analytic ??
                                                    entry.comment ??
                                                    undefined
                                                }
                                            >
                                                {entry.leading_analytic ??
                                                    entry.contra_analytic ??
                                                    entry.comment ??
                                                    '—'}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Amount
                                                    value={entry.debit}
                                                    currency={currency}
                                                    colored
                                                />
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Amount
                                                    value={entry.credit}
                                                    currency={currency}
                                                    colored
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>

                                <TableFooter>
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="font-semibold"
                                        >
                                            {t('common.total')}
                                        </TableCell>
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                value={totals.debit}
                                                currency={currency}
                                                muted={false}
                                            />
                                        </TableCell>
                                        <TableCell className="text-right font-semibold">
                                            <Amount
                                                value={totals.credit}
                                                currency={currency}
                                                muted={false}
                                            />
                                        </TableCell>
                                    </TableRow>
                                </TableFooter>
                            </Table>

                            <DataPagination
                                from={entries.from}
                                to={entries.to}
                                total={entries.total}
                                links={entries.links}
                            />
                        </>
                    )}
                </Card>
            </div>
        </>
    );
}
