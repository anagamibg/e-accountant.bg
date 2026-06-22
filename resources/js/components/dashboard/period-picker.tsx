import { router } from '@inertiajs/react';
import { CalendarRange, ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMonth } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import type { PeriodSelection } from '@/types';

type PeriodType = PeriodSelection['type'];

/**
 * Period selector shared by every client screen.
 *
 * The selection lives in the query string so a link to a specific month can
 * be shared, bookmarked and reloaded.
 */
export function PeriodPicker({
    period,
    months,
}: {
    period: PeriodSelection;
    /** Months that actually have data, newest first. */
    months: string[];
}) {
    const { t, locale } = useTrans();

    const to = new Date(period.to);
    const year = to.getFullYear();
    const month = to.getMonth() + 1;
    const current = `${year}-${String(month).padStart(2, '0')}`;

    const visit = (params: Record<string, string | number>) => {
        router.get(window.location.pathname, params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const setType = (type: PeriodType) => {
        visit({ period: type, year, month });
    };

    const setMonth = (value: string) => {
        const [nextYear, nextMonth] = value.split('-').map(Number);
        visit({ period: period.type, year: nextYear, month: nextMonth });
    };

    const step = (direction: -1 | 1) => {
        const index = months.indexOf(current);
        const next = months[index - direction];

        if (next) {
            setMonth(next);
        }
    };

    const options: { value: PeriodType; label: string }[] = [
        { value: 'month', label: t('dashboard.period_month') },
        { value: 'quarter', label: t('dashboard.period_quarter') },
        { value: 'ytd', label: t('dashboard.period_ytd') },
        { value: 'year', label: t('dashboard.period_year') },
    ];

    const index = months.indexOf(current);
    const hasOlder = index >= 0 && index < months.length - 1;
    const hasNewer = index > 0;

    return (
        <div className="flex flex-wrap items-center gap-2">
            <Select
                value={period.type}
                onValueChange={(value) => setType(value as PeriodType)}
            >
                <SelectTrigger
                    className="h-9 w-[150px]"
                    aria-label={t('common.period')}
                >
                    <CalendarRange className="size-4 opacity-60" />
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>

            <div className="flex w-full items-center gap-1 sm:w-auto">
                <Button
                    variant="outline"
                    size="icon"
                    className="size-9"
                    disabled={!hasOlder}
                    onClick={() => step(-1)}
                    aria-label={t('common.previous_period')}
                >
                    <ChevronLeft className="size-4" />
                </Button>

                <Select value={current} onValueChange={setMonth}>
                    <SelectTrigger className="h-9 min-w-0 flex-1 sm:w-[150px] sm:flex-none">
                        <SelectValue>
                            {formatMonth(current, locale)}
                        </SelectValue>
                    </SelectTrigger>
                    <SelectContent>
                        {months.map((value) => (
                            <SelectItem key={value} value={value}>
                                {formatMonth(value, locale)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>

                <Button
                    variant="outline"
                    size="icon"
                    className="size-9"
                    disabled={!hasNewer}
                    onClick={() => step(1)}
                    aria-label={t('common.next')}
                >
                    <ChevronRight className="size-4" />
                </Button>
            </div>
        </div>
    );
}
