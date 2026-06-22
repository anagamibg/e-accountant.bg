import { TrendingDown, TrendingUp } from 'lucide-react';
import type { ReactNode } from 'react';
import { Card } from '@/components/ui/card';
import { formatMoney, formatPercent } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { toneOf, type Tone } from '@/lib/tone';
import { cn } from '@/lib/utils';
import type { Metric } from '@/types';

/**
 * One headline figure with its change against the comparable period.
 *
 * `positiveIsGood` flips the colour of the change for figures where growth is
 * unwelcome, such as expenses or payables. `tone` is a different thing
 * entirely: it names the figure, so a row of cards can be read by colour
 * before it is read by label.
 */
export function MetricCard({
    label,
    metric,
    currency,
    positiveIsGood = true,
    icon,
    tone,
    hint,
}: {
    label: string;
    metric: Metric | undefined;
    currency: string;
    positiveIsGood?: boolean;
    icon?: ReactNode;
    tone?: Tone;
    hint?: string;
}) {
    const { t, locale } = useTrans();
    const value = metric?.value ?? 0;
    const change = metric?.change ?? null;
    const isUp = (change ?? 0) > 0;
    const isGood = positiveIsGood ? isUp : !isUp;

    return (
        <Card className="gap-3 p-4">
            <div className="flex items-start gap-2.5">
                {icon && (
                    <span
                        className={cn(
                            'flex size-8 shrink-0 items-center justify-center rounded-md',
                            toneOf(tone).chip,
                        )}
                    >
                        {icon}
                    </span>
                )}
                <p className="text-muted-foreground min-w-0 pt-1.5 text-xs font-medium text-balance">
                    {label}
                </p>
            </div>

            {/* Deliberately packed at the top rather than spread over the
                card: a figure stays level with the figures beside it, which
                is the point of a row of them. A card stretched to a taller
                neighbour gains its space at the bottom. */}
            <p className="tabular text-xl font-semibold tracking-tight sm:text-2xl">
                {formatMoney(value, locale, currency)}
            </p>

            {change !== null ? (
                <p
                    className={cn(
                        'flex items-center gap-1 text-xs',
                        isGood ? 'text-positive' : 'text-negative',
                    )}
                >
                    {isUp ? (
                        <TrendingUp className="size-3.5" />
                    ) : (
                        <TrendingDown className="size-3.5" />
                    )}
                    <span className="tabular font-medium">
                        {formatPercent(change, locale)}
                    </span>
                    <span className="text-muted-foreground">
                        {t('common.previous_period')}
                    </span>
                </p>
            ) : hint ? (
                <p className="text-muted-foreground text-xs">{hint}</p>
            ) : null}
        </Card>
    );
}
