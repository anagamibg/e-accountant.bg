import { Download, FolderOpen, Search, Upload } from 'lucide-react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * What each screen of the portal looks like, in HTML rather than in a
 * picture.
 *
 * Built from the same tokens and the same radii as the real screens, so the
 * demo is not a drawing of the product that drifts away from it: a card here
 * is 10px because a card there is 10px, and dark mode needs no second set of
 * assets. Every figure is invented — a public page carries nobody's numbers.
 */

const MONTHS = [
    { label: '01', revenue: 38, expenses: 24 },
    { label: '02', revenue: 52, expenses: 31 },
    { label: '03', revenue: 44, expenses: 28 },
    { label: '04', revenue: 61, expenses: 36 },
    { label: '05', revenue: 49, expenses: 30 },
    { label: '06', revenue: 72, expenses: 42 },
    { label: '07', revenue: 58, expenses: 34 },
    { label: '08', revenue: 80, expenses: 47 },
];

export function FiguresScreen() {
    const { t } = useTrans();

    const cards = [
        {
            label: t('home.mock.revenue'),
            value: '28 348,54 €',
            change: '+16,8%',
            chip: 'bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400',
        },
        {
            label: t('home.mock.expenses'),
            value: '11 826,26 €',
            change: '−4,1%',
            chip: 'bg-rose-100 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400',
        },
        {
            label: t('home.mock.result'),
            value: '16 522,28 €',
            change: '+30,7%',
            chip: 'bg-blue-100 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400',
        },
    ];

    return (
        <div className="space-y-3">
            <div className="grid grid-cols-3 gap-3">
                {cards.map((card) => (
                    <div
                        key={card.label}
                        className="border-border bg-card min-w-0 rounded-[10px] border p-3"
                    >
                        <div className="flex items-center gap-2">
                            <span
                                className={cn(
                                    'flex size-5 shrink-0 items-center justify-center rounded-md',
                                    card.chip,
                                )}
                            >
                                <span className="size-1.5 rounded-full bg-current" />
                            </span>
                            <p className="text-muted-foreground truncate text-[11px]">
                                {card.label}
                            </p>
                        </div>
                        <p className="tabular mt-2 truncate text-base font-semibold sm:text-lg">
                            {card.value}
                        </p>
                        <p className="text-positive mt-0.5 text-[11px] font-medium">
                            {card.change}
                        </p>
                    </div>
                ))}
            </div>

            <div className="grid gap-3 sm:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
                <div className="border-border bg-card min-w-0 rounded-[10px] border p-3">
                    <p className="truncate text-xs font-semibold">
                        {t('home.mock.chart')}
                    </p>
                    <div className="mt-4 flex h-28 items-end gap-1.5">
                        {MONTHS.map((month, index) => (
                            <div
                                key={month.label}
                                className="flex min-w-0 flex-1 flex-col items-center gap-1"
                            >
                                <div className="flex h-24 w-full items-end justify-center gap-0.5">
                                    <span
                                        className="bar w-1/3 rounded-t-[3px] bg-blue-500"
                                        style={{
                                            height: `${month.revenue}%`,
                                            animationDelay: `${index * 45}ms`,
                                        }}
                                    />
                                    <span
                                        className="bar w-1/3 rounded-t-[3px] bg-amber-400"
                                        style={{
                                            height: `${month.expenses}%`,
                                            animationDelay: `${index * 45 + 60}ms`,
                                        }}
                                    />
                                </div>
                                <span className="text-muted-foreground text-[9px]">
                                    {month.label}
                                </span>
                            </div>
                        ))}
                    </div>
                </div>

                <div className="border-border bg-card hidden min-w-0 rounded-[10px] border p-3 sm:block">
                    <p className="truncate text-xs font-semibold">
                        {t('home.features.documents')}
                    </p>
                    <ul className="mt-3 space-y-2.5">
                        {[
                            {
                                name: 'фактура 1024.pdf',
                                kind: t('home.mock.invoice'),
                                chip: 'bg-blue-100 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400',
                            },
                            {
                                name: 'отчет юни.pdf',
                                kind: t('home.mock.cash_report'),
                                chip: 'bg-violet-100 text-violet-600 dark:bg-violet-500/15 dark:text-violet-400',
                            },
                            {
                                name: 'бележка.jpg',
                                kind: t('home.mock.receipt'),
                                chip: 'bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400',
                            },
                        ].map((file) => (
                            <li
                                key={file.name}
                                className="flex min-w-0 items-center gap-2"
                            >
                                <span
                                    className={cn(
                                        'flex size-6 shrink-0 items-center justify-center rounded-md',
                                        file.chip,
                                    )}
                                >
                                    <span className="h-2.5 w-2 rounded-[2px] bg-current" />
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-[11px] font-medium">
                                        {file.name}
                                    </span>
                                    <span className="text-muted-foreground block truncate text-[10px]">
                                        {file.kind}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </div>
    );
}

export function TrialScreen() {
    const { t } = useTrans();

    const rows = [
        {
            code: '401',
            name: 'Доставчици',
            debit: '1 611,94',
            credit: '1 644,36',
            depth: 0,
        },
        {
            code: '401/1',
            name: 'Аналитичен признак',
            debit: '842,10',
            credit: '860,00',
            depth: 1,
        },
        {
            code: '411',
            name: 'Клиенти',
            debit: '41 055,00',
            credit: '39 330,00',
            depth: 0,
        },
        {
            code: '503',
            name: 'Разплащателна сметка',
            debit: '6 162,52',
            credit: '—',
            depth: 0,
        },
        {
            code: '601',
            name: 'Разходи за материали',
            debit: '2 480,00',
            credit: '—',
            depth: 0,
        },
        {
            code: '702',
            name: 'Приходи от продажби',
            debit: '—',
            credit: '28 348,54',
            depth: 0,
        },
    ];

    return (
        <div className="border-border bg-card overflow-hidden rounded-[10px] border">
            <table className="w-full table-fixed text-[11px]">
                <thead className="text-muted-foreground border-border border-b">
                    <tr>
                        <th className="w-20 px-3 py-2 text-left font-medium">
                            {t('home.demo.code')}
                        </th>
                        <th className="w-full max-w-0 px-3 py-2 text-left font-medium">
                            {t('home.demo.account')}
                        </th>
                        <th className="w-24 px-3 py-2 text-right font-medium">
                            {t('home.demo.debit')}
                        </th>
                        <th className="w-24 px-3 py-2 text-right font-medium">
                            {t('home.demo.credit')}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, index) => (
                        <tr
                            key={row.code}
                            className={cn(
                                'row',
                                index % 2 === 1 && 'bg-muted/40',
                            )}
                            style={{ animationDelay: `${index * 40}ms` }}
                        >
                            <td
                                className={cn(
                                    'truncate px-3 py-2 font-semibold',
                                    row.depth > 0 &&
                                        'text-muted-foreground pl-6 font-normal',
                                )}
                            >
                                {row.code}
                            </td>
                            <td className="text-muted-foreground w-full max-w-0 truncate px-3 py-2">
                                {row.name}
                            </td>
                            <td className="tabular truncate px-3 py-2 text-right">
                                {row.debit}
                            </td>
                            <td className="tabular truncate px-3 py-2 text-right">
                                {row.credit}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function LedgerScreen() {
    const { t } = useTrans();

    const rows = [
        {
            date: '01.06',
            doc: 'ФКС 4821',
            account: '411',
            text: 'Продажба на услуга',
            sum: '1 240,00',
        },
        {
            date: '04.06',
            doc: 'БИ 118',
            account: '503',
            text: 'Банково извлечение',
            sum: '820,45',
        },
        {
            date: '09.06',
            doc: 'ФКС 4822',
            account: '401',
            text: 'Доставка материали',
            sum: '2 100,00',
        },
        {
            date: '17.06',
            doc: 'МО 58',
            account: '601',
            text: 'Мемориален ордер',
            sum: '365,80',
        },
        {
            date: '28.06',
            doc: 'ББ 299',
            account: '421',
            text: 'Ведомост за месеца',
            sum: '4 980,00',
        },
    ];

    return (
        <div className="space-y-3">
            <div className="flex items-center gap-2">
                <div className="border-input bg-card text-muted-foreground flex min-w-0 flex-1 items-center gap-2 rounded-md border px-3 py-1.5">
                    <Search className="size-3.5 shrink-0" />
                    <span className="truncate text-[11px]">
                        {t('home.demo.search')}
                    </span>
                </div>
                <span className="bg-primary/10 text-primary shrink-0 rounded-md px-2.5 py-1.5 text-[11px] font-medium">
                    {t('home.demo.entries', { count: 54 })}
                </span>
            </div>

            <div className="border-border bg-card divide-border divide-y overflow-hidden rounded-[10px] border">
                {rows.map((row, index) => (
                    <div
                        key={row.doc}
                        className="row flex min-w-0 items-center gap-3 px-3 py-2.5"
                        style={{ animationDelay: `${index * 45}ms` }}
                    >
                        <span className="text-muted-foreground w-10 shrink-0 text-[11px]">
                            {row.date}
                        </span>
                        <span className="bg-muted shrink-0 rounded-md px-1.5 py-0.5 text-[10px] font-medium">
                            {row.doc}
                        </span>
                        <span className="w-8 shrink-0 text-[11px] font-semibold">
                            {row.account}
                        </span>
                        <span className="text-muted-foreground min-w-0 flex-1 truncate text-[11px]">
                            {row.text}
                        </span>
                        <span className="tabular shrink-0 text-[11px] font-medium">
                            {row.sum}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

export function PartnersScreen() {
    const { t } = useTrans();

    const rows = [
        {
            name: 'Орбитал Софт ЕООД',
            value: '41 055,00 €',
            share: 95,
            tone: 'bg-blue-500',
        },
        {
            name: 'Виатрикс АД',
            value: '28 430,00 €',
            share: 66,
            tone: 'bg-violet-500',
        },
        {
            name: 'Нордика Трейд ООД',
            value: '19 870,00 €',
            share: 46,
            tone: 'bg-teal-500',
        },
        {
            name: 'Ламбда Студио ЕООД',
            value: '12 240,00 €',
            share: 28,
            tone: 'bg-amber-500',
        },
    ];

    return (
        <div className="border-border bg-card rounded-[10px] border p-3">
            <div className="flex items-center justify-between gap-2">
                <p className="truncate text-xs font-semibold">
                    {t('home.demo.customers')}
                </p>
                <span className="bg-muted text-muted-foreground shrink-0 rounded-md px-2 py-0.5 text-[10px]">
                    {t('home.mock.period')}
                </span>
            </div>

            <ul className="mt-3 space-y-3">
                {rows.map((row, index) => (
                    <li
                        key={row.name}
                        className="row flex min-w-0 items-center gap-3"
                        style={{ animationDelay: `${index * 55}ms` }}
                    >
                        <span
                            className={cn(
                                'flex size-7 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold text-white',
                                row.tone,
                            )}
                        >
                            {row.name.slice(0, 1)}
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="flex items-baseline justify-between gap-3">
                                <span className="truncate text-[11px] font-medium">
                                    {row.name}
                                </span>
                                <span className="tabular shrink-0 text-[11px] font-semibold">
                                    {row.value}
                                </span>
                            </span>
                            <span className="bg-muted mt-1.5 block h-1.5 overflow-hidden rounded-full">
                                <span
                                    className={cn(
                                        'bar block h-full rounded-full',
                                        row.tone,
                                    )}
                                    style={{
                                        width: `${row.share}%`,
                                        animationDelay: `${index * 55}ms`,
                                    }}
                                />
                            </span>
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

export function ReportsScreen() {
    const { t } = useTrans();

    const rows = [
        {
            name: 'Оборотна ведомост',
            file: 'OV-2026-06.xls',
            chip: 'bg-blue-100 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400',
        },
        {
            name: 'Оборотна по сметки',
            file: 'OVS-2026-06.xls',
            chip: 'bg-violet-100 text-violet-600 dark:bg-violet-500/15 dark:text-violet-400',
        },
        {
            name: 'Хронологична ведомост',
            file: 'HV-2026-06.xls',
            chip: 'bg-teal-100 text-teal-600 dark:bg-teal-500/15 dark:text-teal-400',
        },
    ];

    return (
        <div className="space-y-2.5">
            {rows.map((row, index) => (
                <div
                    key={row.file}
                    className="row border-border bg-card flex min-w-0 items-center gap-3 rounded-[10px] border p-3"
                    style={{ animationDelay: `${index * 60}ms` }}
                >
                    <span
                        className={cn(
                            'flex size-8 shrink-0 items-center justify-center rounded-md',
                            row.chip,
                        )}
                    >
                        <span className="h-3.5 w-2.5 rounded-[2px] bg-current" />
                    </span>
                    <span className="min-w-0 flex-1">
                        <span className="block truncate text-[11px] font-semibold">
                            {row.name}
                        </span>
                        <span className="text-muted-foreground block truncate text-[10px]">
                            {row.file}
                        </span>
                    </span>
                    <span className="text-positive bg-positive/10 hidden shrink-0 rounded-md px-2 py-1 text-[10px] font-medium sm:block">
                        {t('home.demo.published')}
                    </span>
                    <span className="text-primary bg-primary/10 flex shrink-0 items-center gap-1 rounded-md px-2 py-1 text-[10px] font-medium">
                        <Download className="size-3" />
                        {t('common.download')}
                    </span>
                </div>
            ))}
        </div>
    );
}

export function DocumentsScreen() {
    const { t } = useTrans();

    const folders = [
        {
            year: '2026',
            files: 18,
            dots: ['bg-blue-500', 'bg-amber-500', 'bg-emerald-500'],
        },
        { year: '2025', files: 42, dots: ['bg-violet-500', 'bg-blue-500'] },
    ];

    const files = [
        {
            name: 'фактура 1024.pdf',
            size: '417 KB',
            kind: t('home.mock.invoice'),
            chip: 'bg-blue-100 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400',
        },
        {
            name: 'отчет юни.pdf',
            size: '47 KB',
            kind: t('home.mock.cash_report'),
            chip: 'bg-violet-100 text-violet-600 dark:bg-violet-500/15 dark:text-violet-400',
        },
    ];

    return (
        <div className="space-y-3">
            <div className="grid grid-cols-3 gap-3">
                {folders.map((folder, index) => (
                    <div
                        key={folder.year}
                        className="row border-border bg-card min-w-0 rounded-[10px] border p-3"
                        style={{ animationDelay: `${index * 60}ms` }}
                    >
                        <FolderOpen className="text-primary size-5" />
                        <p className="mt-2 truncate text-xs font-semibold">
                            {folder.year}
                        </p>
                        <p className="text-muted-foreground truncate text-[10px]">
                            {t('home.demo.files', { count: folder.files })}
                        </p>
                        <span className="mt-2 flex gap-1">
                            {folder.dots.map((dot) => (
                                <span
                                    key={dot}
                                    className={cn('size-1.5 rounded-full', dot)}
                                />
                            ))}
                        </span>
                    </div>
                ))}

                <div className="row border-primary/25 bg-primary/5 text-primary flex min-w-0 flex-col items-center justify-center gap-1.5 rounded-[10px] border border-dashed p-3">
                    <Upload className="size-5" />
                    <p className="truncate text-[11px] font-medium">
                        {t('home.demo.upload')}
                    </p>
                </div>
            </div>

            {files.map((file, index) => (
                <div
                    key={file.name}
                    className="row border-border bg-card flex min-w-0 items-center gap-3 rounded-[10px] border p-2.5"
                    style={{ animationDelay: `${(index + 2) * 60}ms` }}
                >
                    <span
                        className={cn(
                            'flex size-7 shrink-0 items-center justify-center rounded-md',
                            file.chip,
                        )}
                    >
                        <span className="h-3 w-2 rounded-[2px] bg-current" />
                    </span>
                    <span className="min-w-0 flex-1">
                        <span className="block truncate text-[11px] font-medium">
                            {file.name}
                        </span>
                        <span className="text-muted-foreground block truncate text-[10px]">
                            {file.size}
                        </span>
                    </span>
                    <span className="bg-muted text-muted-foreground shrink-0 truncate rounded-md px-2 py-1 text-[10px]">
                        {file.kind}
                    </span>
                </div>
            ))}
        </div>
    );
}
