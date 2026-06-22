import type { ReactNode } from 'react';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/**
 * Frame shared by every chart, so headings, empty states and spacing stay
 * identical across the dashboard.
 */
export function ChartCard({
    title,
    description,
    action,
    isEmpty = false,
    className,
    children,
}: {
    title: string;
    description?: string;
    action?: ReactNode;
    isEmpty?: boolean;
    className?: string;
    children: ReactNode;
}) {
    const { t } = useTrans();

    return (
        <Card className={cn('gap-4 py-5', className)}>
            <CardHeader className="flex flex-row items-start justify-between gap-2 px-5">
                <div className="min-w-0">
                    <CardTitle className="text-sm font-semibold">
                        {title}
                    </CardTitle>
                    {description && (
                        <CardDescription className="mt-1 text-xs">
                            {description}
                        </CardDescription>
                    )}
                </div>
                {action}
            </CardHeader>
            {/* Grows with the card, so that when one is stretched to match a
                taller neighbour the note that there is nothing to chart sits
                in the middle of the space rather than at the top of it. */}
            <CardContent className="grow px-2 sm:px-4">
                {isEmpty ? (
                    <div className="text-muted-foreground flex h-full min-h-48 items-center justify-center text-sm">
                        {t('common.no_results')}
                    </div>
                ) : (
                    children
                )}
            </CardContent>
        </Card>
    );
}
