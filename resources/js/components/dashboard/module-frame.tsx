import { ChevronLeft, ChevronRight, GripVertical, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import {
    WIDTH_CLASS,
    WIDTH_LABEL,
    WIDTHS,
    type LayoutEntry,
    type ModuleWidth,
} from '@/lib/dashboard-modules';
import { cn } from '@/lib/utils';

/**
 * One block of the overview, with the controls that appear while arranging.
 *
 * Outside that mode this is a plain wrapper: nothing moves, nothing can be
 * removed by accident, and the block is exactly what it was before.
 */
export function ModuleFrame({
    entry,
    title,
    editing,
    dragging,
    onWidth,
    onRemove,
    onMove,
    onDragStart,
    onDragOver,
    onDrop,
    onDragEnd,
    children,
}: {
    entry: LayoutEntry;
    title: string;
    editing: boolean;
    dragging: boolean;
    onWidth: (width: ModuleWidth) => void;
    onRemove: () => void;
    onMove: (direction: -1 | 1) => void;
    onDragStart: () => void;
    onDragOver: (event: React.DragEvent) => void;
    onDrop: () => void;
    onDragEnd: () => void;
    children: ReactNode;
}) {
    const { t } = useTrans();

    // The row stretches its blocks, so the card inside has to fill the frame
    // it was given rather than stopping at its own content.
    if (!editing) {
        return (
            <div className={cn(WIDTH_CLASS[entry.width], '*:h-full')}>
                {children}
            </div>
        );
    }

    return (
        <div
            draggable
            onDragStart={onDragStart}
            onDragOver={onDragOver}
            onDrop={onDrop}
            onDragEnd={onDragEnd}
            className={cn(
                'ring-primary/40 ring-offset-background flex flex-col rounded-lg ring-2 ring-offset-2 transition-opacity',
                WIDTH_CLASS[entry.width],
                dragging && 'opacity-40',
            )}
        >
            {/* The controls drop to a second line on a narrow block rather
                than squeezing the name out of existence. */}
            <div className="bg-card flex flex-wrap items-center gap-x-1 gap-y-1 rounded-t-lg border-b px-2 py-1.5">
                <GripVertical className="text-muted-foreground size-4 shrink-0 cursor-grab" />
                <span className="min-w-16 flex-1 truncate text-xs font-medium">
                    {title}
                </span>

                <div className="ml-auto flex items-center gap-0.5">
                    <Button
                        variant="ghost"
                        size="icon"
                        className="size-6"
                        aria-label={t('dashboard.move_earlier')}
                        onClick={() => onMove(-1)}
                    >
                        <ChevronLeft className="size-3.5" />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        className="size-6"
                        aria-label={t('dashboard.move_later')}
                        onClick={() => onMove(1)}
                    >
                        <ChevronRight className="size-3.5" />
                    </Button>

                    {/* Width means nothing on a phone, where every block
                        fills the row; offering it there would be a control
                        that does nothing. */}
                    <div className="bg-muted mx-1 hidden items-center rounded-sm p-0.5 sm:flex">
                        {WIDTHS.map((width) => (
                            <button
                                key={width}
                                type="button"
                                onClick={() => onWidth(width)}
                                aria-label={t(`dashboard.width_${width}`)}
                                aria-pressed={entry.width === width}
                                className={cn(
                                    'w-6 rounded-sm py-0.5 text-[11px] leading-4',
                                    entry.width === width
                                        ? 'bg-background font-semibold shadow-sm'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {WIDTH_LABEL[width]}
                            </button>
                        ))}
                    </div>

                    <Button
                        variant="ghost"
                        size="icon"
                        className="hover:text-destructive size-6"
                        aria-label={t('dashboard.remove_module')}
                        onClick={onRemove}
                    >
                        <X className="size-3.5" />
                    </Button>
                </div>
            </div>

            {/* The block itself is inert while arranging: a chart that reacts
                to the pointer makes it impossible to drag. */}
            <div className="pointer-events-none grow *:h-full">{children}</div>
        </div>
    );
}
