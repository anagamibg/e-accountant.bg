import { CalendarClock, Info } from 'lucide-react';
import { formatDate, formatDateTime } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import type { DashboardContext } from '@/types';

/**
 * Tells the client exactly how current the figures are and where they stop.
 */
export function DataBanner({ context }: { context: DashboardContext }) {
    const { t, locale } = useTrans();

    return (
        <div className="text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
            {context.snapshot_date && (
                <span className="flex items-center gap-1.5">
                    <CalendarClock className="size-3.5" />
                    {t('dashboard.data_as_of', {
                        date: formatDate(context.snapshot_date, locale),
                    })}
                </span>
            )}

            {context.last_import_at && (
                <span>
                    {t('dashboard.last_upload', {
                        date: formatDateTime(context.last_import_at, locale),
                    })}
                </span>
            )}

            {context.flows_period && (
                <span className="flex items-center gap-1.5 text-amber-600 dark:text-amber-400">
                    <Info className="size-3.5" />
                    {t('dashboard.flows_cumulative', {
                        from: formatDate(context.flows_period.from, locale),
                        to: formatDate(context.flows_period.to, locale),
                    })}
                </span>
            )}

            {context.snapshot_date && !context.snapshot_exact && (
                <span className="flex items-center gap-1.5 text-amber-600 dark:text-amber-400">
                    <Info className="size-3.5" />
                    {t('dashboard.no_snapshot', {
                        date: formatDate(context.snapshot_date, locale),
                    })}
                </span>
            )}
        </div>
    );
}
