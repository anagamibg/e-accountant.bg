import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Card } from '@/components/ui/card';

export function EmptyState({
    icon: Icon,
    title,
    description,
    action,
}: {
    icon: LucideIcon;
    title: string;
    description?: string;
    action?: ReactNode;
}) {
    return (
        <Card className="items-center gap-3 px-6 py-14 text-center">
            <div className="bg-muted text-muted-foreground flex size-12 items-center justify-center rounded-full">
                <Icon className="size-6" />
            </div>
            <p className="font-medium">{title}</p>
            {description && (
                <p className="text-muted-foreground max-w-md text-sm text-balance">
                    {description}
                </p>
            )}
            {action}
        </Card>
    );
}
