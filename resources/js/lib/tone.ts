import type { DocumentType, ImportStatus, ReportType } from '@/types';

/**
 * A colour per kind of record.
 *
 * Colour here is not decoration and not theming: the icon's shape already
 * says what the file is — a photo, a spreadsheet, a print-out — so the
 * colour is free to say what the paperwork is. A month of invoices and one
 * mixed month can then be told apart without reading a single row.
 *
 * Each tone is one hue at four jobs: the icon (600 in light, 400 in dark),
 * the badge it sits in, the chip — the filled square a headline figure is
 * introduced by — and the bar, the one solid step, for a rule or a dot too
 * small to carry a tint. A colour dark enough to read on a white card is too
 * dark to read on a dark one, so every step is stated for both.
 */
export type Tone =
    | 'blue'
    | 'sky'
    | 'indigo'
    | 'violet'
    | 'teal'
    | 'emerald'
    | 'amber'
    | 'orange'
    | 'rose'
    | 'positive'
    | 'plain';

export const TONE: Record<
    Tone,
    { icon: string; badge: string; chip: string; bar: string }
> = {
    blue: {
        icon: 'text-blue-600 dark:text-blue-400',
        badge: 'border-blue-500/20 bg-blue-500/10 text-blue-700 dark:text-blue-300',
        chip: 'bg-blue-100 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400',
        bar: 'bg-blue-500 dark:bg-blue-400',
    },
    sky: {
        icon: 'text-sky-600 dark:text-sky-400',
        badge: 'border-sky-500/20 bg-sky-500/10 text-sky-700 dark:text-sky-300',
        chip: 'bg-sky-100 text-sky-600 dark:bg-sky-500/15 dark:text-sky-400',
        bar: 'bg-sky-500 dark:bg-sky-400',
    },
    indigo: {
        icon: 'text-indigo-600 dark:text-indigo-400',
        badge: 'border-indigo-500/20 bg-indigo-500/10 text-indigo-700 dark:text-indigo-300',
        chip: 'bg-indigo-100 text-indigo-600 dark:bg-indigo-500/15 dark:text-indigo-400',
        bar: 'bg-indigo-500 dark:bg-indigo-400',
    },
    violet: {
        icon: 'text-violet-600 dark:text-violet-400',
        badge: 'border-violet-500/20 bg-violet-500/10 text-violet-700 dark:text-violet-300',
        chip: 'bg-violet-100 text-violet-600 dark:bg-violet-500/15 dark:text-violet-400',
        bar: 'bg-violet-500 dark:bg-violet-400',
    },
    teal: {
        icon: 'text-teal-600 dark:text-teal-400',
        badge: 'border-teal-500/20 bg-teal-500/10 text-teal-700 dark:text-teal-300',
        chip: 'bg-teal-100 text-teal-600 dark:bg-teal-500/15 dark:text-teal-400',
        bar: 'bg-teal-500 dark:bg-teal-400',
    },
    emerald: {
        icon: 'text-emerald-600 dark:text-emerald-400',
        badge: 'border-emerald-500/20 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
        chip: 'bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400',
        bar: 'bg-emerald-500 dark:bg-emerald-400',
    },
    amber: {
        icon: 'text-amber-600 dark:text-amber-400',
        badge: 'border-amber-500/20 bg-amber-500/10 text-amber-700 dark:text-amber-300',
        chip: 'bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400',
        bar: 'bg-amber-500 dark:bg-amber-400',
    },
    orange: {
        icon: 'text-orange-600 dark:text-orange-400',
        badge: 'border-orange-500/20 bg-orange-500/10 text-orange-700 dark:text-orange-300',
        chip: 'bg-orange-100 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400',
        bar: 'bg-orange-500 dark:bg-orange-400',
    },
    rose: {
        icon: 'text-rose-600 dark:text-rose-400',
        badge: 'border-rose-500/20 bg-rose-500/10 text-rose-700 dark:text-rose-300',
        chip: 'bg-rose-100 text-rose-600 dark:bg-rose-500/15 dark:text-rose-400',
        bar: 'bg-rose-500 dark:bg-rose-400',
    },
    // Not a hue but a verdict: the portal's own "this is live" green, the
    // one the figures are drawn in.
    positive: {
        icon: 'text-positive',
        badge: 'border-positive/25 bg-positive/10 text-positive',
        chip: 'bg-positive/10 text-positive',
        bar: 'bg-positive',
    },
    // Everything that is not one thing in particular. It stays grey on
    // purpose: a colour for "other" would compete with the ones that mean
    // something.
    plain: {
        icon: 'text-muted-foreground',
        badge: 'border-border bg-muted text-muted-foreground',
        chip: 'bg-muted text-muted-foreground',
        bar: 'bg-muted-foreground/40',
    },
};
/** What the customer filed. */
export const DOCUMENT_TONE: Record<DocumentType, Tone> = {
    invoice: 'blue',
    cash_report: 'violet',
    receipt: 'amber',
    contract: 'emerald',
    employment_contract: 'rose',
    other: 'plain',
};

/** What the accountant uploaded. */
export const REPORT_TONE: Record<ReportType, Tone> = {
    trial_balance: 'blue',
    analytical_balance: 'violet',
    ledger: 'emerald',
    payroll: 'amber',
};

/**
 * Where an upload has got to.
 *
 * Amber is the one that matters: it means the portal has read the file and is
 * waiting for a person to look at it. Green means the figures are live; grey
 * means the row is history.
 */
export const IMPORT_STATUS_TONE: Record<ImportStatus, Tone> = {
    queued: 'plain',
    parsing: 'blue',
    parsed: 'amber',
    imported: 'positive',
    failed: 'rose',
    superseded: 'plain',
};

/**
 * What each headline figure is called, in colour.
 *
 * Money coming in is green and money going out is red because that is what
 * those two colours already mean; the rest are told apart rather than ranked,
 * so they simply differ from their neighbours on the row.
 */
export const FIGURE_TONE: Record<string, Tone> = {
    revenue: 'emerald',
    expenses: 'rose',
    profit: 'blue',
    payroll: 'violet',
    cash: 'teal',
    receivables: 'sky',
    payables: 'orange',
    vat: 'indigo',
    taxes: 'amber',
};

export function toneOf(tone: Tone | undefined): {
    icon: string;
    badge: string;
    chip: string;
    bar: string;
} {
    return TONE[tone ?? 'plain'];
}
