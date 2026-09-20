import { Head, Link } from '@inertiajs/react';
import {
    AlertTriangle,
    Building2,
    HardDrive,
    LogIn,
    ShieldCheck,
    Upload,
    Users,
} from 'lucide-react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { ChartCard } from '@/components/dashboard/chart-card';
import {
    axisProps,
    colorAt,
    gridProps,
} from '@/components/dashboard/chart-theme';
import { PageHeader } from '@/components/dashboard/page-header';
import { StatTile } from '@/components/dashboard/stat-tile';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    formatDate,
    formatFileSize,
    formatMonthShort,
    formatNumber,
} from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { show } from '@/routes/superadmin/companies';

type Props = {
    stats: {
        users_total: number;
        users_by_role: Record<string, number>;
        companies_active: number;
        uploads_this_month: number;
        logins_30d: number;
        logins_7d: number;
        two_factor_users: number;
        two_factor_share: number;
        failed_imports: number;
        pending_imports: number;
        stale_companies: number;
        storage_bytes: number;
        emails_failed: number;
    };
    uploadsPerMonth: { month: string; total: number }[];
    loginsPerDay: { day: string; total: number }[];
    activeCompanies: { id: number; name: string; uploads: number }[];
    attention: {
        id: number;
        name: string;
        eik: string;
        last_import_at: string | null;
    }[];
    staleAfterDays: number;
};

/**
 * Platform health and usage for the owner of the installation.
 */
export default function SuperadminDashboard({
    stats,
    uploadsPerMonth,
    loginsPerDay,
    activeCompanies,
    attention,
    staleAfterDays,
}: Props) {
    const { t, locale } = useTrans();

    const count = (value: number) => formatNumber(value, locale, 0);

    return (
        <>
            <Head title={t('superadmin.title')} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader title={t('superadmin.title')} />

                <section className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <StatTile
                        label={t('superadmin.stats.users')}
                        value={count(stats.users_total)}
                        hint={`${count(stats.users_by_role.client ?? 0)} ${t('roles.client')} · ${count(stats.users_by_role.accountant ?? 0)} ${t('roles.accountant')}`}
                        icon={Users}
                    />
                    <StatTile
                        label={t('superadmin.stats.companies')}
                        value={count(stats.companies_active)}
                        icon={Building2}
                    />
                    <StatTile
                        label={t('superadmin.stats.uploads')}
                        value={count(stats.uploads_this_month)}
                        hint={`${count(stats.pending_imports)} ${t('imports.status.parsed')}`}
                        icon={Upload}
                    />
                    <StatTile
                        label={t('superadmin.stats.logins')}
                        value={count(stats.logins_30d)}
                        hint={`${count(stats.logins_7d)} / 7 ${t('dashboard.period_month')}`}
                        icon={LogIn}
                    />
                </section>

                <section className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <StatTile
                        label={t('superadmin.stats.two_factor')}
                        value={`${count(stats.two_factor_users)} · ${stats.two_factor_share}%`}
                        icon={ShieldCheck}
                    />
                    <StatTile
                        label={t('superadmin.stats.failed_imports')}
                        value={count(stats.failed_imports)}
                        icon={AlertTriangle}
                    />
                    <StatTile
                        label={t('superadmin.stats.stale_companies')}
                        value={count(stats.stale_companies)}
                        hint={t('companies.stale', { days: staleAfterDays })}
                        icon={AlertTriangle}
                    />
                    <StatTile
                        label={t('superadmin.stats.storage')}
                        value={formatFileSize(stats.storage_bytes, locale)}
                        icon={HardDrive}
                    />
                </section>

                <section className="grid gap-4 xl:grid-cols-2">
                    <ChartCard
                        title={t('superadmin.chart.uploads')}
                        isEmpty={uploadsPerMonth.every(
                            (row) => row.total === 0,
                        )}
                    >
                        <ResponsiveContainer width="100%" height={240}>
                            <BarChart data={uploadsPerMonth}>
                                <CartesianGrid {...gridProps} />
                                <XAxis
                                    dataKey="month"
                                    tickFormatter={(value: string) =>
                                        formatMonthShort(value, locale)
                                    }
                                    {...axisProps}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    width={36}
                                    {...axisProps}
                                />
                                <Tooltip
                                    cursor={{
                                        fill: 'var(--muted)',
                                        opacity: 0.4,
                                    }}
                                    contentStyle={{
                                        background: 'var(--popover)',
                                        border: '1px solid var(--border)',
                                        borderRadius: 6,
                                        fontSize: 12,
                                    }}
                                />
                                <Bar
                                    dataKey="total"
                                    name={t('nav.imports')}
                                    fill={colorAt(0)}
                                    radius={[4, 4, 0, 0]}
                                    maxBarSize={32}
                                />
                            </BarChart>
                        </ResponsiveContainer>
                    </ChartCard>

                    <ChartCard
                        title={t('superadmin.chart.logins')}
                        isEmpty={loginsPerDay.every((row) => row.total === 0)}
                    >
                        <ResponsiveContainer width="100%" height={240}>
                            <LineChart data={loginsPerDay}>
                                <CartesianGrid {...gridProps} />
                                <XAxis
                                    dataKey="day"
                                    tickFormatter={(value: string) =>
                                        formatDate(value, locale).slice(0, 5)
                                    }
                                    interval={4}
                                    {...axisProps}
                                />
                                <YAxis
                                    allowDecimals={false}
                                    width={36}
                                    {...axisProps}
                                />
                                <Tooltip
                                    contentStyle={{
                                        background: 'var(--popover)',
                                        border: '1px solid var(--border)',
                                        borderRadius: 6,
                                        fontSize: 12,
                                    }}
                                />
                                <Line
                                    type="monotone"
                                    dataKey="total"
                                    name={t('superadmin.stats.logins')}
                                    stroke={colorAt(1)}
                                    strokeWidth={2}
                                    dot={false}
                                />
                            </LineChart>
                        </ResponsiveContainer>
                    </ChartCard>
                </section>

                <section className="grid gap-4 xl:grid-cols-2">
                    <Card className="gap-0 overflow-hidden py-0">
                        <CardHeader className="border-b px-4 py-3">
                            <CardTitle className="text-sm font-semibold">
                                {t('superadmin.chart.activity')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="p-0">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>
                                            {t('common.company')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('nav.imports')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {activeCompanies.map((company) => (
                                        <TableRow key={company.id}>
                                            <TableCell>
                                                <Link
                                                    href={show(company.id)}
                                                    className="hover:underline"
                                                >
                                                    {company.name}
                                                </Link>
                                            </TableCell>
                                            <TableCell className="tabular text-right">
                                                {count(company.uploads)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>

                    <Card className="gap-0 overflow-hidden py-0">
                        <CardHeader className="border-b px-4 py-3">
                            <CardTitle className="text-sm font-semibold">
                                {t('superadmin.stats.stale_companies')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="p-0">
                            {attention.length === 0 ? (
                                <p className="text-muted-foreground p-6 text-center text-sm">
                                    {t('common.no_results')}
                                </p>
                            ) : (
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t('common.company')}
                                            </TableHead>
                                            <TableHead className="text-right">
                                                {t('companies.last_upload')}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {attention.map((company) => (
                                            <TableRow key={company.id}>
                                                <TableCell>
                                                    <Link
                                                        href={show(company.id)}
                                                        className="hover:underline"
                                                    >
                                                        {company.name}
                                                    </Link>
                                                    <span className="text-muted-foreground ml-2 text-xs">
                                                        {company.eik}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="text-right text-xs">
                                                    {company.last_import_at ? (
                                                        formatDate(
                                                            company.last_import_at,
                                                            locale,
                                                        )
                                                    ) : (
                                                        <Badge variant="outline">
                                                            {t('common.never')}
                                                        </Badge>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            )}
                        </CardContent>
                    </Card>
                </section>
            </div>
        </>
    );
}
