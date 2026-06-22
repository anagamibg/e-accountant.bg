import type { ReactNode } from 'react';

/**
 * Consistent page heading: title, optional subtitle and a right-hand slot for
 * controls such as the period picker.
 */
export function PageHeader({
    title,
    subtitle,
    actions,
    children,
}: {
    title: string;
    subtitle?: ReactNode;
    actions?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 space-y-1">
                    <h1 className="truncate text-xl font-semibold tracking-tight sm:text-2xl">
                        {title}
                    </h1>
                    {subtitle && (
                        <div className="text-muted-foreground text-sm">
                            {subtitle}
                        </div>
                    )}
                </div>
                {actions && (
                    <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto sm:shrink-0">
                        {actions}
                    </div>
                )}
            </div>
            {children}
        </div>
    );
}
