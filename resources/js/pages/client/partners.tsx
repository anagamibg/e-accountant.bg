import { Head } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { Amount } from '@/components/dashboard/amount';
import { DataBanner } from '@/components/dashboard/data-banner';
import { EmptyState } from '@/components/dashboard/empty-state';
import { PageHeader } from '@/components/dashboard/page-header';
import { PeriodPicker } from '@/components/dashboard/period-picker';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/lib/i18n';
import type {
    CompanyDetail,
    DashboardContext,
    PartnerRow,
    PeriodSelection,
} from '@/types';

type Props = {
    company: CompanyDetail;
    period: PeriodSelection;
    context: DashboardContext;
    customers: PartnerRow[];
    suppliers: PartnerRow[];
};

function PartnerTable({
    rows,
    title,
    currency,
}: {
    rows: PartnerRow[];
    title: string;
    currency: string;
}) {
    const { t } = useTrans();

    const totals = rows.reduce(
        (acc, row) => ({
            debit: acc.debit + row.turnover_debit,
            credit: acc.credit + row.turnover_credit,
            balance: acc.balance + row.balance,
        }),
        { debit: 0, credit: 0, balance: 0 },
    );

    return (
        <Card className="gap-0 overflow-hidden py-0">
            <CardHeader className="border-b px-4 py-3">
                <CardTitle className="text-sm font-semibold">{title}</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
                {rows.length === 0 ? (
                    <p className="text-muted-foreground p-6 text-center text-sm">
                        {t('partners.empty')}
                    </p>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {/* Gives way to the figures rather than
                                    claiming a fixed share of a half-width
                                    card and pushing the balance out of it. */}
                                <TableHead className="w-full max-w-0 min-w-32">
                                    {t('common.name')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.debit')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.credit')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('partners.balance')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row, index) => (
                                <TableRow key={`${row.account_code}-${index}`}>
                                    <TableCell
                                        className="w-full max-w-0 truncate"
                                        title={row.label}
                                    >
                                        {row.label}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            value={row.turnover_debit}
                                            currency={currency}
                                            colored
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Amount
                                            value={row.turnover_credit}
                                            currency={currency}
                                            colored
                                        />
                                    </TableCell>
                                    <TableCell className="text-right font-medium">
                                        <Amount
                                            value={row.balance}
                                            currency={currency}
                                            colored
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                        <TableFooter>
                            <TableRow>
                                <TableCell className="w-full max-w-0 font-semibold">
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
                                <TableCell className="text-right font-semibold">
                                    <Amount
                                        value={totals.balance}
                                        currency={currency}
                                        muted={false}
                                    />
                                </TableCell>
                            </TableRow>
                        </TableFooter>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}

/**
 * Customers and suppliers, with what they owe and what is owed to them.
 */
export default function Partners({
    company,
    period,
    context,
    customers,
    suppliers,
}: Props) {
    const { t } = useTrans();
    const currency = context.currency ?? 'EUR';
    const months = Object.keys(context.coverage ?? {})
        .sort()
        .reverse();
    const isEmpty = customers.length === 0 && suppliers.length === 0;

    return (
        <>
            <Head title={`${t('partners.title')} — ${company.name}`} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('partners.title')}
                    subtitle={company.name}
                    actions={
                        months.length > 0 && (
                            <PeriodPicker period={period} months={months} />
                        )
                    }
                >
                    <DataBanner context={context} />
                </PageHeader>

                {isEmpty ? (
                    <EmptyState icon={Users} title={t('partners.empty')} />
                ) : (
                    <div className="grid gap-4 xl:grid-cols-2">
                        <PartnerTable
                            rows={customers}
                            title={t('partners.customers')}
                            currency={currency}
                        />
                        <PartnerTable
                            rows={suppliers}
                            title={t('partners.suppliers')}
                            currency={currency}
                        />
                    </div>
                )}
            </div>
        </>
    );
}
