import * as React from 'react';

import { cn } from '@/lib/utils';

function Table({ className, ...props }: React.ComponentProps<'table'>) {
    const viewport = React.useRef<HTMLDivElement>(null);
    const [more, setMore] = React.useState({ before: false, after: false });

    const measure = React.useCallback(() => {
        const element = viewport.current;

        if (!element) {
            return;
        }

        const left = Math.round(element.scrollLeft);
        const hidden = element.scrollWidth - element.clientWidth;

        setMore({ before: left > 1, after: hidden - left > 1 });
    }, []);

    // The table changes width when the window does and when rows are filtered,
    // and neither resizes the viewport it sits in.
    React.useEffect(() => {
        const element = viewport.current;

        if (!element) {
            return;
        }

        measure();

        const observer = new ResizeObserver(measure);
        observer.observe(element);

        if (element.firstElementChild) {
            observer.observe(element.firstElementChild);
        }

        return () => observer.disconnect();
    }, [measure]);

    return (
        <div data-slot="table-container" className="relative w-full">
            <div
                ref={viewport}
                onScroll={measure}
                className="scrollbar-x w-full overflow-x-auto"
            >
                <table
                    data-slot="table"
                    className={cn('w-full caption-bottom text-sm', className)}
                    {...props}
                />
            </div>

            {/* A table wider than the card it sits in has to say so; cut off
                at the edge it reads as a table that simply ends there. */}
            {more.before && (
                <div
                    aria-hidden
                    className="from-card pointer-events-none absolute inset-y-0 left-0 w-8 bg-gradient-to-r to-transparent"
                />
            )}
            {more.after && (
                <div
                    aria-hidden
                    className="from-card pointer-events-none absolute inset-y-0 right-0 w-8 bg-gradient-to-l to-transparent"
                />
            )}
        </div>
    );
}

function TableHeader({ className, ...props }: React.ComponentProps<'thead'>) {
    return (
        <thead
            data-slot="table-header"
            className={cn('[&_tr]:border-b', className)}
            {...props}
        />
    );
}

function TableBody({ className, ...props }: React.ComponentProps<'tbody'>) {
    return (
        <tbody
            data-slot="table-body"
            className={cn('[&_tr:last-child]:border-0', className)}
            {...props}
        />
    );
}

function TableFooter({ className, ...props }: React.ComponentProps<'tfoot'>) {
    return (
        <tfoot
            data-slot="table-footer"
            className={cn(
                'bg-muted/40 border-t font-medium [&>tr]:last:border-b-0',
                className,
            )}
            {...props}
        />
    );
}

function TableRow({ className, ...props }: React.ComponentProps<'tr'>) {
    return (
        <tr
            data-slot="table-row"
            className={cn(
                'hover:bg-muted/40 data-[state=selected]:bg-muted border-b transition-colors',
                className,
            )}
            {...props}
        />
    );
}

function TableHead({ className, ...props }: React.ComponentProps<'th'>) {
    return (
        <th
            data-slot="table-head"
            className={cn(
                'text-muted-foreground h-10 px-3 text-left align-middle text-xs font-medium whitespace-nowrap',
                className,
            )}
            {...props}
        />
    );
}

function TableCell({ className, ...props }: React.ComponentProps<'td'>) {
    return (
        <td
            data-slot="table-cell"
            className={cn('px-3 py-2 align-middle', className)}
            {...props}
        />
    );
}

function TableCaption({
    className,
    ...props
}: React.ComponentProps<'caption'>) {
    return (
        <caption
            data-slot="table-caption"
            className={cn('text-muted-foreground mt-4 text-sm', className)}
            {...props}
        />
    );
}

export {
    Table,
    TableBody,
    TableCaption,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
};
