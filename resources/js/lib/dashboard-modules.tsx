import {
    Banknote,
    CircleDollarSign,
    Landmark,
    Receipt,
    TrendingDown,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-react';
import { lazy, Suspense, type ReactNode } from 'react';
import { ChartCard } from '@/components/dashboard/chart-card';
import { CoverageGrid } from '@/components/dashboard/coverage-grid';
import { MonthComparisonTable } from '@/components/dashboard/month-comparison';
import { MetricCard } from '@/components/dashboard/metric-card';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { FIGURE_TONE } from '@/lib/tone';
import type {
    BreakdownSlice,
    CashFlow,
    Coverage,
    MetricSet,
    MonthComparison,
    MonthlyFlow,
} from '@/types';

/**
 * Recharts and the d3 packages under it, fetched when a chart is first drawn
 * rather than before the screen appears. They are a hundred kilobytes
 * gzipped, and the figures along the top of the overview — which is what
 * most people open it for — do not need a single byte of them.
 */
const DashboardChart = lazy(() => import('@/lib/dashboard-charts'));

export type ModuleWidth = 'quarter' | 'third' | 'half' | 'full';

export type LayoutEntry = {
    key: string;
    width: ModuleWidth;
    visible: boolean;
};

export type DashboardLayout = {
    modules: LayoutEntry[];
    can_customise: boolean;
    is_custom: boolean;
    /**
     * Null for anyone who has no arrangement of their own — staff reading a
     * customer's figures, or an impersonated session. There is nowhere for
     * them to save it, so they are handed no address rather than a dead one.
     */
    save_url: string | null;
    reset_url: string | null;
};

/** Everything a block may need to draw itself. */
export type ModuleContext = {
    t: (key: string, values?: Record<string, string | number>) => string;
    currency: string;
    summary?: MetricSet;
    monthly: MonthlyFlow[];
    monthComparison?: MonthComparison;
    cashFlow: CashFlow[];
    expenseElements: BreakdownSlice[];
    revenueElements: BreakdownSlice[];
    expenseBreakdown: BreakdownSlice[];
    revenueByCustomer: BreakdownSlice[];
    topSuppliers: BreakdownSlice[];
    coverage: Coverage;
    monthLabel: (value: string) => string;
    compact: (value: number) => string;
};

type ModuleDefinition = {
    /** Which shelf it sits on in the library. */
    group: 'figures' | 'charts' | 'data';
    /** Translation key for the name shown in the library and while arranging. */
    title: string;
    render: (context: ModuleContext) => ReactNode;
};

/** How much of a row each width takes; below md everything is a full row. */
export const WIDTH_CLASS: Record<ModuleWidth, string> = {
    quarter: 'w-full md:w-[calc(25%-0.75rem)]',
    third: 'w-full md:w-[calc(33.333%-0.667rem)]',
    half: 'w-full md:w-[calc(50%-0.5rem)]',
    full: 'w-full',
};

export const WIDTHS: ModuleWidth[] = ['quarter', 'third', 'half', 'full'];

/** The fraction shown on the width buttons while arranging. */
export const WIDTH_LABEL: Record<ModuleWidth, string> = {
    quarter: '¼',
    third: '⅓',
    half: '½',
    full: '1',
};

const figure = (
    key: string,
    title: string,
    icon: ReactNode,
    positiveIsGood = true,
): ModuleDefinition => ({
    group: 'figures',
    title,
    render: ({ t, summary, currency }) => (
        <MetricCard
            label={t(title)}
            metric={summary?.[key]}
            currency={currency}
            positiveIsGood={positiveIsGood}
            icon={icon}
            // Named by FIGURE_TONE rather than by the block, so the same
            // figure is the same colour wherever it is drawn.
            tone={FIGURE_TONE[key]}
        />
    ),
});

/**
 * A block whose drawing lives in the chart module.
 *
 * The name and the shelf stay here, because the library lists a block long
 * before anybody asks to see it drawn; only the drawing waits.
 */
const chart = (
    key: string,
    title: string,
): Record<string, ModuleDefinition> => ({
    [key]: {
        group: 'charts',
        title,
        render: (context) => (
            <Suspense
                fallback={
                    <ChartCard title={context.t(title)}>
                        <div className="bg-muted/50 h-[260px] animate-pulse rounded-md" />
                    </ChartCard>
                }
            >
                <DashboardChart moduleKey={key} context={context} />
            </Suspense>
        ),
    },
});

/**
 * Every block the overview can show.
 *
 * The keys are stored in the database and mirrored in
 * App\Support\DashboardModules, which decides what has to be computed for
 * them. Adding a block means adding it in both places.
 */
export const DASHBOARD_MODULES: Record<string, ModuleDefinition> = {
    revenue: figure(
        'revenue',
        'dashboard.revenue',
        <TrendingUp className="size-4" />,
    ),
    expenses: figure(
        'expenses',
        'dashboard.expenses',
        <TrendingDown className="size-4" />,
        false,
    ),
    profit: figure(
        'profit',
        'dashboard.profit',
        <CircleDollarSign className="size-4" />,
    ),
    payroll: figure(
        'payroll',
        'dashboard.payroll',
        <Users className="size-4" />,
        false,
    ),
    cash: figure('cash', 'dashboard.cash', <Wallet className="size-4" />),
    receivables: figure(
        'receivables',
        'dashboard.receivables',
        <Banknote className="size-4" />,
    ),
    payables: figure(
        'payables',
        'dashboard.payables',
        <Receipt className="size-4" />,
    ),
    vat: figure('vat', 'dashboard.vat', <Landmark className="size-4" />),
    taxes: figure('taxes', 'dashboard.taxes', <Landmark className="size-4" />),

    ...chart('revenue_vs_expenses', 'dashboard.revenue_vs_expenses'),
    ...chart('cumulative_profit', 'dashboard.cumulative_profit'),
    ...chart('expense_elements', 'dashboard.expense_elements'),
    ...chart('revenue_elements', 'dashboard.revenue_elements'),
    ...chart('expense_structure', 'dashboard.expense_structure'),
    ...chart('revenue_by_customer', 'dashboard.revenue_by_customer'),
    ...chart('top_suppliers', 'dashboard.top_suppliers'),
    ...chart('cash_flow', 'dashboard.cash_flow'),

    month_comparison: {
        group: 'data',
        title: 'dashboard.month_comparison',
        render: ({ monthComparison, currency }) =>
            monthComparison === undefined ? null : (
                <MonthComparisonTable
                    comparison={monthComparison}
                    currency={currency}
                />
            ),
    },

    coverage: {
        group: 'data',
        title: 'dashboard.coverage',
        render: ({ t, coverage }) => (
            <Card className="gap-4 py-5">
                <CardHeader className="px-5">
                    <CardTitle className="text-sm font-semibold">
                        {t('dashboard.coverage')}
                    </CardTitle>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {t('dashboard.coverage_hint')}
                    </p>
                </CardHeader>
                <CardContent className="px-5">
                    <CoverageGrid coverage={coverage} />
                </CardContent>
            </Card>
        ),
    },
};
