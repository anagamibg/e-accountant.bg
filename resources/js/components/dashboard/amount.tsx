import { formatMoney, formatNumber } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * A monetary cell.
 *
 * Zero renders as a dash so a column of figures is scannable, and negatives
 * are coloured because in an accounting table they usually mean a reversal.
 *
 * `unit` drops the currency symbol, for a table that states it once at the
 * top instead: six columns of figures repeating the same € is a sixth of the
 * width spent saying what the reader already knows.
 */
export function Amount({
    value,
    currency,
    className,
    muted = true,
    colored = false,
    unit = true,
}: {
    value: number | null | undefined;
    currency: string;
    className?: string;
    muted?: boolean;
    colored?: boolean;
    unit?: boolean;
}) {
    const { locale } = useTrans();
    const amount = value ?? 0;

    if (amount === 0) {
        return (
            <span
                className={cn(
                    'tabular',
                    muted && 'text-muted-foreground/40',
                    className,
                )}
            >
                —
            </span>
        );
    }

    return (
        <span
            className={cn(
                'tabular',
                colored && amount < 0 && 'text-negative',
                className,
            )}
        >
            {unit
                ? formatMoney(amount, locale, currency)
                : formatNumber(amount, locale)}
        </span>
    );
}
