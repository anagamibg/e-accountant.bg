import type { LucideIcon } from 'lucide-react';
import { Card } from '@/components/ui/card';

/**
 * A plain count for the administration dashboard: no currency, no trend.
 */
export function StatTile({
    label,
    value,
    hint,
    icon: Icon,
}: {
    label: string;
    value: string | number;
    hint?: string;
    icon?: LucideIcon;
}) {
    return (
        <Card className="gap-2 p-4">
            <div className="flex items-start justify-between gap-2">
                <p className="text-muted-foreground text-xs font-medium">
                    {label}
                </p>
                {Icon && <Icon className="text-muted-foreground size-4" />}
            </div>
            <p className="tabular text-2xl font-semibold tracking-tight">
                {value}
            </p>
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
        </Card>
    );
}
