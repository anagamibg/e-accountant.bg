import { Check, Search, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type PickerEntity = {
    id: number;
    /** What the row is called — a person's name or a company's. */
    title: string;
    /** The second line: an email address, an identifier. */
    subtitle?: string | null;
};

type Props = {
    entities: PickerEntity[];
    selected: number[];
    onChange: (ids: number[]) => void;
    multiple?: boolean;
    /** Posts the selection with a plain form submission when given. */
    name?: string;
    placeholder?: string;
    emptyText?: string;
    /** Rows shown before the list scrolls. */
    rows?: number;
};

/**
 * Picks people or companies out of a list by typing part of what you know.
 *
 * A native select is fine for five options and useless for fifty: it cannot
 * be searched, it hides the second line that tells two similar names apart,
 * and on a long list the thing you want is never on screen. This searches
 * both lines, so a company is found by name or identifier and a person by
 * name or address.
 */
export function EntityPicker({
    entities,
    selected,
    onChange,
    multiple = false,
    name,
    placeholder,
    emptyText,
    rows = 5,
}: Props) {
    const { t } = useTrans();
    const [query, setQuery] = useState('');

    const matches = useMemo(() => {
        const needle = query.trim().toLocaleLowerCase();

        if (needle === '') {
            return entities;
        }

        return entities.filter((entity) =>
            `${entity.title} ${entity.subtitle ?? ''}`
                .toLocaleLowerCase()
                .includes(needle),
        );
    }, [entities, query]);

    const toggle = (id: number) => {
        if (!multiple) {
            onChange(selected.includes(id) ? [] : [id]);

            return;
        }

        onChange(
            selected.includes(id)
                ? selected.filter((current) => current !== id)
                : [...selected, id],
        );
    };

    if (entities.length === 0) {
        return (
            <p className="text-muted-foreground rounded-md border border-dashed px-3 py-4 text-center text-xs">
                {emptyText ?? t('common.no_results')}
            </p>
        );
    }

    const chosen = entities.filter((entity) => selected.includes(entity.id));

    return (
        <div className="space-y-2">
            {name !== undefined &&
                selected.map((id) => (
                    <input key={id} type="hidden" name={name} value={id} />
                ))}

            {multiple && chosen.length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {chosen.map((entity) => (
                        <Badge
                            key={entity.id}
                            variant="secondary"
                            className="gap-1 pr-1"
                        >
                            {entity.title}
                            <button
                                type="button"
                                onClick={() => toggle(entity.id)}
                                className="hover:text-destructive"
                                aria-label={t('common.delete')}
                            >
                                <X className="size-3" />
                            </button>
                        </Badge>
                    ))}
                </div>
            )}

            <div className="relative">
                <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                <Input
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder={placeholder ?? t('common.search')}
                    className="pl-9"
                    autoComplete="off"
                />
            </div>

            <div
                className="divide-y overflow-y-auto rounded-md border"
                style={{ maxHeight: `${rows * 3.25}rem` }}
            >
                {matches.length === 0 ? (
                    <p className="text-muted-foreground px-3 py-4 text-center text-xs">
                        {t('common.no_results')}
                    </p>
                ) : (
                    matches.map((entity) => {
                        const isSelected = selected.includes(entity.id);

                        return (
                            <button
                                key={entity.id}
                                type="button"
                                onClick={() => toggle(entity.id)}
                                aria-pressed={isSelected}
                                className={cn(
                                    'flex w-full items-center gap-2 px-3 py-2 text-left text-sm transition-colors',
                                    isSelected
                                        ? 'bg-primary/5'
                                        : 'hover:bg-muted/60',
                                )}
                            >
                                {multiple ? (
                                    <Checkbox
                                        checked={isSelected}
                                        className="pointer-events-none"
                                        tabIndex={-1}
                                    />
                                ) : (
                                    <Check
                                        className={cn(
                                            'text-primary size-4 shrink-0',
                                            !isSelected && 'opacity-0',
                                        )}
                                    />
                                )}
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate font-medium">
                                        {entity.title}
                                    </span>
                                    {entity.subtitle && (
                                        <span className="text-muted-foreground block truncate text-xs">
                                            {entity.subtitle}
                                        </span>
                                    )}
                                </span>
                            </button>
                        );
                    })
                )}
            </div>
        </div>
    );
}
