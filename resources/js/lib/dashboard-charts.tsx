import { useState, type ReactNode } from 'react';
import {
    Area,
    AreaChart,
    Bar,
    BarChart,
    CartesianGrid,
    Legend,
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
    CHART_COLORS,
    colorAt,
    gridProps,
    NEGATIVE,
    POSITIVE,
} from '@/components/dashboard/chart-theme';
import { MoneyTooltip } from '@/components/dashboard/chart-tooltip';
import type { ModuleContext } from '@/lib/dashboard-modules';
import { formatMoney, formatShare } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { BreakdownSlice } from '@/types';

/**
 * Every block of the overview that draws a chart.
 *
 * Kept apart from the rest of the library on purpose. Recharts and the d3
 * packages under it are a hundred kilobytes gzipped — more than the rest of
 * a dashboard put together — and the figures at the top of the screen are
 * what somebody opens it to read. They are drawn from the page's own chunk;
 * this one arrives behind them.
 *
 * The keys here are stored in saved layouts and mirrored in
 * App\Support\DashboardModules; CHART_KEYS in dashboard-modules.tsx is the
 * list the library is built from, and the two must agree.
 */
const CHARTS: Record<string, (context: ModuleContext) => ReactNode> = {
    revenue_vs_expenses: ({ t, monthly, currency, monthLabel, compact }) => (
        <ChartCard
            title={t('dashboard.revenue_vs_expenses')}
            isEmpty={monthly.length === 0}
        >
            <ResponsiveContainer width="100%" height={260}>
                <BarChart data={monthly}>
                    <CartesianGrid {...gridProps} />
                    <XAxis
                        dataKey="month"
                        tickFormatter={monthLabel}
                        {...axisProps}
                    />
                    <YAxis tickFormatter={compact} width={64} {...axisProps} />
                    <Tooltip
                        cursor={{ fill: 'var(--muted)', opacity: 0.4 }}
                        content={
                            <MoneyTooltip
                                currency={currency}
                                labelFormatter={monthLabel}
                            />
                        }
                    />
                    <Legend
                        iconType="circle"
                        iconSize={8}
                        wrapperStyle={{ fontSize: 12 }}
                    />
                    <Bar
                        dataKey="revenue"
                        name={t('dashboard.revenue')}
                        fill={colorAt(0)}
                        radius={[4, 4, 0, 0]}
                        maxBarSize={36}
                    />
                    <Bar
                        dataKey="expenses"
                        name={t('dashboard.expenses')}
                        fill={colorAt(3)}
                        radius={[4, 4, 0, 0]}
                        maxBarSize={36}
                    />
                </BarChart>
            </ResponsiveContainer>
        </ChartCard>
    ),

    cumulative_profit: ({ t, monthly, currency, monthLabel, compact }) => (
        <ChartCard
            title={t('dashboard.cumulative_profit')}
            isEmpty={monthly.length === 0}
        >
            <ResponsiveContainer width="100%" height={260}>
                <AreaChart data={monthly}>
                    <defs>
                        <linearGradient
                            id="profitFill"
                            x1="0"
                            y1="0"
                            x2="0"
                            y2="1"
                        >
                            <stop
                                offset="0%"
                                stopColor={colorAt(0)}
                                stopOpacity={0.35}
                            />
                            <stop
                                offset="100%"
                                stopColor={colorAt(0)}
                                stopOpacity={0.02}
                            />
                        </linearGradient>
                    </defs>
                    <CartesianGrid {...gridProps} />
                    <XAxis
                        dataKey="month"
                        tickFormatter={monthLabel}
                        {...axisProps}
                    />
                    <YAxis tickFormatter={compact} width={64} {...axisProps} />
                    <Tooltip
                        content={
                            <MoneyTooltip
                                currency={currency}
                                labelFormatter={monthLabel}
                            />
                        }
                    />
                    <Area
                        type="monotone"
                        dataKey="cumulative_profit"
                        name={t('dashboard.profit')}
                        stroke={colorAt(0)}
                        strokeWidth={2}
                        fill="url(#profitFill)"
                    />
                </AreaChart>
            </ResponsiveContainer>
        </ChartCard>
    ),

    expense_elements: ({ t, expenseElements, currency, compact }) => (
        <ChartCard
            title={t('dashboard.expense_elements')}
            description={t('dashboard.expense_elements_hint')}
            isEmpty={expenseElements.length === 0}
        >
            <RankedBars
                data={expenseElements}
                name={t('dashboard.expenses')}
                color={colorAt(3)}
                currency={currency}
                compact={compact}
            />
        </ChartCard>
    ),

    revenue_elements: ({ t, revenueElements, currency, compact }) => (
        <ChartCard
            title={t('dashboard.revenue_elements')}
            description={t('dashboard.revenue_elements_hint')}
            isEmpty={revenueElements.length === 0}
        >
            <RankedBars
                data={revenueElements}
                name={t('dashboard.revenue')}
                color={colorAt(0)}
                currency={currency}
                compact={compact}
            />
        </ChartCard>
    ),

    expense_structure: ({ t, expenseBreakdown, currency }) => (
        <ChartCard
            title={t('dashboard.expense_structure')}
            isEmpty={expenseBreakdown.length === 0}
        >
            <Composition
                data={expenseBreakdown}
                otherLabel={t('dashboard.other')}
                totalLabel={t('common.total')}
                currency={currency}
            />
        </ChartCard>
    ),

    revenue_by_customer: ({ t, revenueByCustomer, currency, compact }) => (
        <ChartCard
            title={t('dashboard.revenue_by_customer')}
            isEmpty={revenueByCustomer.length === 0}
        >
            <RankedBars
                data={revenueByCustomer}
                name={t('dashboard.revenue')}
                color={colorAt(1)}
                currency={currency}
                compact={compact}
            />
        </ChartCard>
    ),

    top_suppliers: ({ t, topSuppliers, currency, compact }) => (
        <ChartCard
            title={t('dashboard.top_suppliers')}
            isEmpty={topSuppliers.length === 0}
        >
            <RankedBars
                data={topSuppliers}
                name={t('dashboard.expenses')}
                color={colorAt(4)}
                currency={currency}
                compact={compact}
            />
        </ChartCard>
    ),

    cash_flow: ({ t, cashFlow, currency, monthLabel, compact }) => (
        <ChartCard
            title={t('dashboard.cash_flow')}
            isEmpty={cashFlow.length === 0}
        >
            <ResponsiveContainer width="100%" height={260}>
                <LineChart data={cashFlow}>
                    <CartesianGrid {...gridProps} />
                    <XAxis
                        dataKey="month"
                        tickFormatter={monthLabel}
                        {...axisProps}
                    />
                    <YAxis tickFormatter={compact} width={64} {...axisProps} />
                    <Tooltip
                        content={
                            <MoneyTooltip
                                currency={currency}
                                labelFormatter={monthLabel}
                            />
                        }
                    />
                    <Legend
                        iconType="circle"
                        iconSize={8}
                        wrapperStyle={{ fontSize: 12 }}
                    />
                    <Line
                        type="monotone"
                        dataKey="inflow"
                        name={t('dashboard.inflow')}
                        stroke={POSITIVE}
                        strokeWidth={2}
                        dot={false}
                    />
                    <Line
                        type="monotone"
                        dataKey="outflow"
                        name={t('dashboard.outflow')}
                        stroke={NEGATIVE}
                        strokeWidth={2}
                        dot={false}
                    />
                    <Line
                        type="monotone"
                        dataKey="net"
                        name={t('dashboard.net')}
                        stroke={colorAt(0)}
                        strokeWidth={2}
                        strokeDasharray="4 3"
                        dot={false}
                    />
                </LineChart>
            </ResponsiveContainer>
        </ChartCard>
    ),
};

/**
 * One block of the overview, drawn once its charts have arrived.
 *
 * A component rather than an exported record, because React.lazy resolves a
 * component and the library needs one thing to wait for rather than eight.
 */
export default function DashboardChart({
    moduleKey,
    context,
}: {
    moduleKey: string;
    context: ModuleContext;
}) {
    return CHARTS[moduleKey]?.(context) ?? null;
}

/** The two "who did we trade most with" charts differ only in colour. */
function RankedBars({
    data,
    name,
    color,
    currency,
    compact,
}: {
    data: BreakdownSlice[];
    name: string;
    color: string;
    currency: string;
    compact: (value: number) => string;
}) {
    return (
        <ResponsiveContainer width="100%" height={260}>
            <BarChart
                data={data}
                layout="vertical"
                margin={{ left: 8, right: 16 }}
            >
                <CartesianGrid {...gridProps} horizontal={false} vertical />
                <XAxis type="number" tickFormatter={compact} {...axisProps} />
                {/* Every bar is labelled. Left to itself the axis drops the
                    ticks it thinks will not fit, and a bar with no name on it
                    answers nothing. */}
                <YAxis
                    type="category"
                    dataKey="label"
                    width={130}
                    interval={0}
                    tickFormatter={(value: string) =>
                        value.length > 18 ? `${value.slice(0, 17)}…` : value
                    }
                    {...axisProps}
                />
                <Tooltip
                    cursor={{ fill: 'var(--muted)', opacity: 0.4 }}
                    content={<MoneyTooltip currency={currency} />}
                />
                <Bar
                    dataKey="amount"
                    name={name}
                    fill={color}
                    radius={[0, 4, 4, 0]}
                    maxBarSize={22}
                />
            </BarChart>
        </ResponsiveContainer>
    );
}

/**
 * A part-to-whole block: the whole on one rule, and under it the figures.
 *
 * It was a ring with a legend, and the legend was the problem. Ten expense
 * accounts under the names a Bulgarian chart of accounts gives them wrapped
 * over five lines, printed every name in its slice's colour — which is where
 * a label stops being text and becomes a second thing to decode — and stated
 * no amount at all, so the card could be read for a while without answering
 * what anything cost. Here the list does the reading and the rule above it
 * is what makes the two largest shares obvious before it is read.
 *
 * Hovering either one lights the other, which is the whole job the legend
 * was failing at: matching a colour to a name.
 */
function Composition({
    data,
    otherLabel,
    totalLabel,
    currency,
}: {
    data: BreakdownSlice[];
    otherLabel: string;
    totalLabel: string;
    currency: string;
}) {
    const { locale } = useTrans();
    const [active, setActive] = useState<number | null>(null);

    const slices = withinPalette(data, otherLabel);

    // Two denominators on purpose. The figure quoted is the real one, signs
    // and all; the widths and the shares are of the magnitudes, because a
    // correction posted on the other side is still a part of the picture and
    // cannot be drawn as negative width.
    const total = slices.reduce((sum, slice) => sum + slice.amount, 0);
    const scale = slices.reduce(
        (sum, slice) => sum + Math.abs(slice.amount),
        0,
    );
    const shareOf = (amount: number) =>
        scale > 0 ? Math.abs(amount) / scale : 0;

    return (
        <div className="flex h-full flex-col gap-3 px-1.5 pt-0.5">
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-muted-foreground text-xs">
                    {totalLabel}
                </span>
                <span className="tabular text-sm font-semibold">
                    {formatMoney(total, locale, currency)}
                </span>
            </div>

            {/* The whole, once. Aria-hidden because it says nothing the list
                under it does not say in words. */}
            <div
                aria-hidden="true"
                className="bg-muted flex h-2.5 gap-px overflow-hidden rounded-full"
            >
                {slices.map((slice, index) => (
                    <span
                        key={index}
                        onMouseEnter={() => setActive(index)}
                        onMouseLeave={() => setActive(null)}
                        className="min-w-[3px] transition-opacity"
                        style={{
                            flexGrow: Math.max(Math.abs(slice.amount), 0.0001),
                            flexBasis: 0,
                            backgroundColor: colorAt(index),
                            opacity:
                                active === null || active === index ? 1 : 0.25,
                        }}
                    />
                ))}
            </div>

            {/* Keyed by position: two accounts can share a leading analytic
                under different codes, so the name is not a key, and the list
                is a derivation of the prop in a fixed order holding no state
                of its own. */}
            <ul className="min-w-0">
                {slices.map((slice, index) => (
                    <li
                        key={index}
                        onMouseEnter={() => setActive(index)}
                        onMouseLeave={() => setActive(null)}
                        className={cn(
                            'grid grid-cols-[auto_minmax(0,1fr)_auto_auto] items-center gap-x-2 rounded-sm px-1.5 py-[3px] transition-colors',
                            active === index && 'bg-muted',
                        )}
                    >
                        <span
                            aria-hidden="true"
                            className="size-2 shrink-0 rounded-full"
                            style={{ backgroundColor: colorAt(index) }}
                        />
                        {/* The name is what can lose width; the figures beside
                            it cannot be shortened without changing them. */}
                        <span className="truncate text-xs" title={slice.label}>
                            {slice.label}
                        </span>
                        <span className="tabular text-muted-foreground text-[11px]">
                            {formatShare(shareOf(slice.amount), locale)}
                        </span>
                        <span className="tabular text-xs font-medium">
                            {formatMoney(slice.amount, locale, currency)}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * The slices the palette can actually tell apart, with the tail in one row.
 *
 * There are eight hues and a ninth is never invented: cycling printed two
 * accounts in the same blue, and two slices the same colour is worse than
 * one slice that says "everything else". The server already rolls its own
 * tail into "other", so folding again only ever adds to that row.
 */
function withinPalette(
    data: BreakdownSlice[],
    otherLabel: string,
): BreakdownSlice[] {
    if (data.length <= CHART_COLORS.length) {
        return data;
    }

    const kept = data.slice(0, CHART_COLORS.length - 1);
    const rest = data.slice(CHART_COLORS.length - 1);

    return [
        ...kept,
        {
            label: otherLabel,
            account_code: null,
            amount: rest.reduce((sum, slice) => sum + slice.amount, 0),
        },
    ];
}
