import { Head, router } from '@inertiajs/react';
import {
    Check,
    FileBarChart,
    RotateCcw,
    SlidersHorizontal,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { DataBanner } from '@/components/dashboard/data-banner';
import { EmptyState } from '@/components/dashboard/empty-state';
import { ModuleFrame } from '@/components/dashboard/module-frame';
import { ModuleLibrary } from '@/components/dashboard/module-library';
import { PageHeader } from '@/components/dashboard/page-header';
import { PeriodPicker } from '@/components/dashboard/period-picker';
import { Button } from '@/components/ui/button';
import {
    DASHBOARD_MODULES,
    type DashboardLayout,
    type ModuleContext,
    type ModuleWidth,
} from '@/lib/dashboard-modules';
import { formatMoneyCompact, formatMonthShort } from '@/lib/format';
import { companyIdentity } from '@/lib/company';
import { useTrans } from '@/lib/i18n';
import type {
    BreakdownSlice,
    CashFlow,
    CompanyDetail,
    DashboardContext,
    MetricSet,
    MonthComparison,
    MonthlyFlow,
    PeriodSelection,
} from '@/types';

/** The props each block reads; absent when every block that needs one is off. */
type Figures = {
    summary?: MetricSet;
    monthly?: MonthlyFlow[];
    monthComparison?: MonthComparison;
    cashFlow?: CashFlow[];
    expenseElements?: BreakdownSlice[];
    revenueElements?: BreakdownSlice[];
    expenseBreakdown?: BreakdownSlice[];
    revenueByCustomer?: BreakdownSlice[];
    topSuppliers?: BreakdownSlice[];
};

type Props = Figures & {
    company: CompanyDetail;
    period: PeriodSelection;
    context: DashboardContext;
    layout: DashboardLayout;
};

const SOURCES = [
    'summary',
    'monthly',
    'monthComparison',
    'cashFlow',
    'expenseElements',
    'revenueElements',
    'expenseBreakdown',
    'revenueByCustomer',
    'topSuppliers',
];

/**
 * The company's overview, assembled from the blocks the reader has chosen.
 *
 * The arrangement is theirs alone and is saved per company; until they touch
 * it they get the default one, which is also what staff see when they open
 * the client view. Nothing moves outside "arrange" mode.
 */
export default function Overview({
    company,
    period,
    context,
    layout,
    summary,
    monthly,
    monthComparison,
    cashFlow,
    expenseElements,
    revenueElements,
    expenseBreakdown,
    revenueByCustomer,
    topSuppliers,
}: Props) {
    const { t, locale } = useTrans();
    const currency = context.currency ?? 'EUR';
    const months = Object.keys(context.coverage ?? {})
        .sort()
        .reverse();
    const hasData = months.length > 0;

    const [editing, setEditing] = useState(false);
    const [modules, setModules] = useState(layout.modules);
    const [dragIndex, setDragIndex] = useState<number | null>(null);

    // The server is the owner of the arrangement; local edits live only until
    // they are saved or discarded. Comparing the serialised layout keeps a
    // partial reload from throwing away edits in progress.
    const [saved, setSaved] = useState(() => JSON.stringify(layout.modules));
    const incoming = JSON.stringify(layout.modules);

    if (saved !== incoming) {
        setSaved(incoming);
        setModules(layout.modules);
    }

    const moduleContext: ModuleContext = {
        t,
        currency,
        summary,
        monthly: monthly ?? [],
        monthComparison,
        cashFlow: cashFlow ?? [],
        expenseElements: expenseElements ?? [],
        revenueElements: revenueElements ?? [],
        expenseBreakdown: expenseBreakdown ?? [],
        revenueByCustomer: revenueByCustomer ?? [],
        topSuppliers: topSuppliers ?? [],
        coverage: context.coverage,
        monthLabel: (value: string) => formatMonthShort(value, locale),
        compact: (value: number) => formatMoneyCompact(value, locale, currency),
    };

    const startEditing = () => {
        setEditing(true);

        // Blocks that are switched off carry no figures, so fetch the lot:
        // one dragged in from the library has to show real numbers at once.
        router.reload({
            only: SOURCES,
            headers: { 'X-Customising': '1' },
        });
    };

    const discard = () => {
        setModules(layout.modules);
        setEditing(false);
    };

    const save = () =>
        layout.save_url &&
        router.put(
            layout.save_url,
            { modules },
            { preserveScroll: true, onSuccess: () => setEditing(false) },
        );

    const reset = () =>
        layout.reset_url &&
        router.delete(layout.reset_url, {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });

    const setWidth = (index: number, width: ModuleWidth) =>
        setModules((previous) =>
            previous.map((entry, position) =>
                position === index ? { ...entry, width } : entry,
            ),
        );

    const hide = (index: number) =>
        setModules((previous) =>
            previous.map((entry, position) =>
                position === index ? { ...entry, visible: false } : entry,
            ),
        );

    const add = (key: string) =>
        setModules((previous) => {
            const entry = previous.find((item) => item.key === key);

            if (!entry) {
                return previous;
            }

            // Added at the end, where the reader is looking when they add it.
            return [
                ...previous.filter((item) => item.key !== key),
                { ...entry, visible: true },
            ];
        });

    const moveTo = (from: number, to: number) =>
        setModules((previous) => {
            const next = [...previous];
            const [item] = next.splice(from, 1);
            next.splice(to, 0, item);

            return next;
        });

    /** One place along the row, skipping over anything switched off. */
    const step = (index: number, direction: -1 | 1) => {
        let target = index + direction;

        while (
            target >= 0 &&
            target < modules.length &&
            !modules[target].visible
        ) {
            target += direction;
        }

        if (target >= 0 && target < modules.length) {
            moveTo(index, target);
        }
    };

    return (
        <>
            <Head title={`${t('dashboard.title')} — ${company.name}`} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={company.name}
                    subtitle={companyIdentity(company, t)}
                    actions={
                        hasData && (
                            <>
                                {!editing && (
                                    <PeriodPicker
                                        period={period}
                                        months={months}
                                    />
                                )}

                                {layout.can_customise &&
                                    (editing ? (
                                        <>
                                            <ModuleLibrary
                                                modules={modules}
                                                onAdd={add}
                                            />
                                            {layout.is_custom && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={reset}
                                                >
                                                    <RotateCcw className="size-4" />
                                                    {t(
                                                        'dashboard.reset_layout',
                                                    )}
                                                </Button>
                                            )}
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={discard}
                                            >
                                                <X className="size-4" />
                                                {t('common.cancel')}
                                            </Button>
                                            <Button size="sm" onClick={save}>
                                                <Check className="size-4" />
                                                {t('common.save')}
                                            </Button>
                                        </>
                                    ) : (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={startEditing}
                                        >
                                            <SlidersHorizontal className="size-4" />
                                            {t('dashboard.customise')}
                                        </Button>
                                    ))}
                            </>
                        )
                    }
                >
                    {editing ? (
                        <p className="text-muted-foreground text-sm">
                            {t('dashboard.customise_hint')}
                        </p>
                    ) : (
                        <DataBanner context={context} />
                    )}
                </PageHeader>

                {!hasData ? (
                    <EmptyState
                        icon={FileBarChart}
                        title={t('dashboard.no_data_title')}
                        description={t('dashboard.no_data_body')}
                    />
                ) : (
                    <div className="flex flex-wrap items-stretch gap-4">
                        {/* Stretched, so blocks sharing a row end at the same
                            depth: cards of different heights in one row read
                            as a broken grid rather than a set of figures. */}
                        {modules.map((entry, index) => {
                            const definition = DASHBOARD_MODULES[entry.key];

                            if (!definition || !entry.visible) {
                                return null;
                            }

                            return (
                                <ModuleFrame
                                    key={entry.key}
                                    entry={entry}
                                    title={t(definition.title)}
                                    editing={editing}
                                    dragging={dragIndex === index}
                                    onWidth={(width) => setWidth(index, width)}
                                    onRemove={() => hide(index)}
                                    onMove={(direction) =>
                                        step(index, direction)
                                    }
                                    onDragStart={() => setDragIndex(index)}
                                    onDragOver={(event) => {
                                        event.preventDefault();

                                        if (
                                            dragIndex !== null &&
                                            dragIndex !== index
                                        ) {
                                            moveTo(dragIndex, index);
                                            setDragIndex(index);
                                        }
                                    }}
                                    onDrop={() => setDragIndex(null)}
                                    onDragEnd={() => setDragIndex(null)}
                                >
                                    {definition.render(moduleContext)}
                                </ModuleFrame>
                            );
                        })}
                    </div>
                )}
            </div>
        </>
    );
}
