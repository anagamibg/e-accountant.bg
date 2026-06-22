import { intlLocale } from '@/lib/i18n';

/**
 * Number, money and date formatting.
 *
 * Accounting figures are always shown with two decimals and grouped
 * thousands, and never switch magnitude between rows of the same table.
 */

export function formatMoney(
    value: number | null | undefined,
    locale: string,
    currency = 'EUR',
    options: {
        decimals?: number;
        signDisplay?: 'auto' | 'never' | 'always';
    } = {},
): string {
    const amount = value ?? 0;
    const decimals = options.decimals ?? 2;

    return new Intl.NumberFormat(intlLocale(locale), {
        style: 'currency',
        currency,
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
        signDisplay: options.signDisplay ?? 'auto',
    }).format(amount);
}

/** Compact money for chart axes: 41 296 becomes 41.3k. */
export function formatMoneyCompact(
    value: number | null | undefined,
    locale: string,
    currency = 'EUR',
): string {
    const amount = value ?? 0;

    if (Math.abs(amount) < 1000) {
        return formatMoney(amount, locale, currency, { decimals: 0 });
    }

    return new Intl.NumberFormat(intlLocale(locale), {
        style: 'currency',
        currency,
        notation: 'compact',
        maximumFractionDigits: 1,
    }).format(amount);
}

/**
 * Just the symbol a currency is written with: EUR becomes €.
 *
 * For a table that states its unit once in the corner instead of on every
 * one of its figures.
 */
export function currencySymbol(locale: string, currency = 'EUR'): string {
    const parts = new Intl.NumberFormat(intlLocale(locale), {
        style: 'currency',
        currency,
    }).formatToParts(0);

    return parts.find((part) => part.type === 'currency')?.value ?? currency;
}

export function formatNumber(
    value: number | null | undefined,
    locale: string,
    decimals = 2,
): string {
    return new Intl.NumberFormat(intlLocale(locale), {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    }).format(value ?? 0);
}

/**
 * A slice's share of a whole, from a fraction: 0.183 becomes "18,3%".
 *
 * Apart from formatPercent, which states a direction and so carries a sign.
 * A share has no direction — nothing is "+18,3% of the total" — and a slice
 * too small to round to a tenth is written as a bound rather than as zero,
 * because a row that is drawn is a row that is not nothing.
 */
export function formatShare(value: number, locale: string): string {
    const format = new Intl.NumberFormat(intlLocale(locale), {
        style: 'percent',
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
    });

    if (value > 0 && value < 0.001) {
        return `<${format.format(0.001)}`;
    }

    return format.format(value);
}

export function formatPercent(
    value: number | null | undefined,
    locale: string,
): string {
    if (value === null || value === undefined) {
        return '—';
    }

    return new Intl.NumberFormat(intlLocale(locale), {
        style: 'percent',
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
        signDisplay: 'exceptZero',
    }).format(value / 100);
}

export function formatDate(
    value: string | Date | null | undefined,
    locale: string,
): string {
    if (!value) {
        return '—';
    }

    const date = typeof value === 'string' ? new Date(value) : value;

    return new Intl.DateTimeFormat(intlLocale(locale), {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    }).format(date);
}

export function formatDateTime(
    value: string | Date | null | undefined,
    locale: string,
): string {
    if (!value) {
        return '—';
    }

    const date = typeof value === 'string' ? new Date(value) : value;

    return new Intl.DateTimeFormat(intlLocale(locale), {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
}

/** "2026-06" rendered as "Jun 2026" / "06.2026 г.". */
export function formatMonth(month: string, locale: string): string {
    return monthFormat(month, locale, { month: 'short', year: 'numeric' });
}

export function formatMonthShort(month: string, locale: string): string {
    return monthFormat(month, locale, { month: 'short' });
}

/**
 * The month written out: "September" / "септември".
 *
 * Bulgarian abbreviates a month to its number, which is what a chart axis
 * wants and the wrong answer for a heading or a list of months to choose
 * from — "09" is not what anyone calls September.
 */
export function formatMonthName(month: string, locale: string): string {
    return monthFormat(month, locale, { month: 'long' });
}

/** The month written out with its year: "September 2026" / "септември 2026 г.". */
export function formatMonthLong(month: string, locale: string): string {
    return monthFormat(month, locale, { month: 'long', year: 'numeric' });
}

function monthFormat(
    month: string,
    locale: string,
    options: Intl.DateTimeFormatOptions,
): string {
    const [year, monthIndex] = month.split('-').map(Number);
    const date = new Date(year, (monthIndex ?? 1) - 1, 1);

    return new Intl.DateTimeFormat(intlLocale(locale), options).format(date);
}

export function formatFileSize(bytes: number, locale: string): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB'];
    let size = bytes / 1024;
    let unit = 0;

    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit += 1;
    }

    return `${formatNumber(size, locale, size < 10 ? 1 : 0)} ${units[unit]}`;
}
