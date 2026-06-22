import { Check, Minus } from 'lucide-react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { formatMonthShort } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { Coverage, ReportType } from '@/types';

const REPORTS: ReportType[] = ['trial_balance', 'analytical_balance', 'ledger'];

/**
 * Year by month grid showing which reports have been published.
 *
 * Gaps are the point of this component: a client should be able to see at a
 * glance that, say, March has no ledger yet.
 */
export function CoverageGrid({ coverage }: { coverage: Coverage }) {
    const { t, locale } = useTrans();

    const months = Object.keys(coverage).sort();

    if (months.length === 0) {
        return null;
    }

    const years = Array.from(
        new Set(months.map((month) => month.slice(0, 4))),
    ).sort();

    return (
        <div className="space-y-4">
            {years.map((year) => (
                <div key={year} className="space-y-2">
                    <p className="text-muted-foreground text-xs font-medium">
                        {year}
                    </p>
                    <div className="grid grid-cols-12 gap-1">
                        {Array.from({ length: 12 }, (_, index) => {
                            const key = `${year}-${String(index + 1).padStart(2, '0')}`;
                            const entry = coverage[key];
                            const present = REPORTS.filter(
                                (report) => entry?.[report],
                            );
                            const complete = present.length === REPORTS.length;
                            const partial = present.length > 0 && !complete;

                            return (
                                <Tooltip key={key}>
                                    <TooltipTrigger asChild>
                                        <div
                                            className={cn(
                                                'flex aspect-square items-center justify-center rounded-[4px] border text-[10px]',
                                                complete &&
                                                    'border-primary/40 bg-primary/15 text-primary',
                                                partial &&
                                                    'border-amber-500/40 bg-amber-500/15 text-amber-700 dark:text-amber-300',
                                                present.length === 0 &&
                                                    'bg-muted/40 text-muted-foreground/50 border-transparent',
                                            )}
                                        >
                                            {present.length > 0 ? (
                                                <Check className="size-3" />
                                            ) : (
                                                <Minus className="size-3" />
                                            )}
                                        </div>
                                    </TooltipTrigger>
                                    <TooltipContent>
                                        <p className="font-medium">
                                            {formatMonthShort(key, locale)}{' '}
                                            {year}
                                        </p>
                                        {present.length === 0 ? (
                                            <p>{t('common.none')}</p>
                                        ) : (
                                            <ul>
                                                {present.map((report) => (
                                                    <li key={report}>
                                                        {t(`reports.${report}`)}
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                    </TooltipContent>
                                </Tooltip>
                            );
                        })}
                    </div>
                </div>
            ))}
        </div>
    );
}
