import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';

export type PaginatedLinks = {
    url: string | null;
    label: string;
    active: boolean;
}[];

export type Paginated<T> = {
    data: T[];
    links: PaginatedLinks;
    from: number | null;
    to: number | null;
    total: number;
};

function cleanLabel(label: string): string {
    return label.replace(/&laquo;|&raquo;|«|»/g, '').trim();
}

export function DataPagination({
    from,
    to,
    total,
    links,
}: {
    from: number | null;
    to: number | null;
    total: number;
    links: PaginatedLinks;
}) {
    const { t } = useTrans();

    if (total === 0) {
        return null;
    }

    const lastIndex = links.length - 1;

    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t p-3">
            <p className="text-muted-foreground text-xs">
                {t('common.showing', {
                    from: from ?? 0,
                    to: to ?? 0,
                    total,
                })}
            </p>
            <div className="flex flex-wrap gap-1">
                {links.map((link, index) => {
                    const isPrevious = index === 0 && links.length >= 2;
                    const isNext = index === lastIndex && links.length >= 2;
                    const text = cleanLabel(link.label);

                    return (
                        <Button
                            key={index}
                            variant={link.active ? 'default' : 'outline'}
                            size="sm"
                            className="h-8 min-w-8 px-2"
                            disabled={!link.url}
                            onClick={() =>
                                link.url &&
                                router.get(link.url, undefined, {
                                    preserveState: true,
                                    preserveScroll: true,
                                })
                            }
                        >
                            {isPrevious && (
                                <ChevronLeft
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                            )}
                            <span>{text}</span>
                            {isNext && (
                                <ChevronRight
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                            )}
                        </Button>
                    );
                })}
            </div>
        </div>
    );
}
