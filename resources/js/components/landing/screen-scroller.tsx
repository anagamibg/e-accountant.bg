import { ArrowLeft, ArrowRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
    ScreenPreview,
    type ScreenKind,
} from '@/components/landing/screen-preview';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { toneOf, type Tone } from '@/lib/tone';
import { cn } from '@/lib/utils';

/**
 * Six screens, six hues, taken from the portal's own map rather than from a
 * palette: the colour is what lets a reader say "the one after the blue"
 * about a rail they are pushing through sideways. Where a screen is about a
 * kind of record the tone is that record's — the ledger is the green it is
 * drawn in behind the password.
 */
const SCREENS: { kind: ScreenKind; tone: Tone }[] = [
    { kind: 'figures', tone: 'blue' },
    { kind: 'trial', tone: 'violet' },
    { kind: 'ledger', tone: 'emerald' },
    { kind: 'partners', tone: 'sky' },
    { kind: 'reports', tone: 'amber' },
    { kind: 'documents', tone: 'teal' },
];

/**
 * The six screens, side by side, scrolled rather than stacked.
 *
 * Six cards in a grid say the same thing six times; a rail you push through
 * says "there is more of this", which is the actual claim. Native scrolling
 * with snap points does the work — a phone swipes it, a trackpad swipes it,
 * the arrows are for a mouse, and the keyboard gets them through the buttons.
 */
export function ScreenScroller() {
    const { t } = useTrans();
    const rail = useRef<HTMLDivElement>(null);
    const [at, setAt] = useState({ start: true, end: false });
    const [active, setActive] = useState(0);

    const measure = useCallback(() => {
        const node = rail.current;

        if (!node) {
            return;
        }

        const { scrollLeft, scrollWidth, clientWidth } = node;

        setAt({
            start: scrollLeft < 8,
            end: scrollLeft + clientWidth >= scrollWidth - 8,
        });

        const card = node.firstElementChild as HTMLElement | null;

        if (card) {
            setActive(Math.round(scrollLeft / (card.offsetWidth + 16)));
        }
    }, []);

    useEffect(() => {
        measure();
        window.addEventListener('resize', measure);

        return () => window.removeEventListener('resize', measure);
    }, [measure]);

    const step = (direction: -1 | 1) => {
        const node = rail.current;
        const card = node?.firstElementChild as HTMLElement | null;

        if (!node || !card) {
            return;
        }

        node.scrollBy({
            left: direction * (card.offsetWidth + 16),
            behavior: 'smooth',
        });
    };

    const goTo = (index: number) => {
        const node = rail.current;
        const card = node?.firstElementChild as HTMLElement | null;

        if (!node || !card) {
            return;
        }

        node.scrollTo({
            left: index * (card.offsetWidth + 16),
            behavior: 'smooth',
        });
    };

    return (
        <div className="relative">
            <div
                ref={rail}
                onScroll={measure}
                className="-mx-4 flex snap-x snap-mandatory scrollbar-none gap-4 overflow-x-auto scroll-smooth px-4 pb-2 sm:-mx-6 sm:px-6"
            >
                {SCREENS.map(({ kind, tone }) => (
                    <article
                        key={kind}
                        className="border-border bg-card group relative w-[min(86vw,460px)] shrink-0 snap-start overflow-hidden rounded-[10px] border shadow-sm transition-shadow hover:shadow-md"
                    >
                        {/* Which screen this is, said once at the top edge,
                            so the rail is six things rather than six of the
                            same thing. */}
                        <div
                            aria-hidden="true"
                            className={cn('h-1', toneOf(tone).bar)}
                        />

                        <div className="border-border bg-muted/50 flex items-center gap-1.5 border-b px-4 py-2.5">
                            <span className="size-2 rounded-full bg-rose-400/70" />
                            <span className="size-2 rounded-full bg-amber-400/70" />
                            <span className="size-2 rounded-full bg-emerald-400/70" />
                            <span className="text-muted-foreground ml-2 truncate text-[11px]">
                                e-accountant.bg/client
                            </span>
                        </div>

                        <div className="bg-background px-4 pt-4">
                            <ScreenPreview kind={kind} />
                        </div>

                        <div className="p-5">
                            <div className="flex items-center gap-2">
                                <span
                                    className={cn(
                                        'size-2 rounded-full',
                                        toneOf(tone).bar,
                                    )}
                                />
                                <h3 className="text-base font-semibold">
                                    {t(`home.features.${kind}`)}
                                </h3>
                            </div>
                            <p className="text-muted-foreground mt-2 text-sm text-pretty">
                                {t(`home.features.${kind}_body`)}
                            </p>
                        </div>
                    </article>
                ))}
            </div>

            <div className="mt-6 flex items-center justify-between gap-4">
                <div className="flex items-center gap-1.5">
                    {SCREENS.map((screen, index) => (
                        <button
                            key={screen.kind}
                            type="button"
                            onClick={() => goTo(index)}
                            aria-label={t(`home.features.${screen.kind}`)}
                            aria-current={index === active ? 'true' : undefined}
                            className={cn(
                                'h-1.5 rounded-full transition-all',
                                index === active
                                    ? cn('w-6', toneOf(screen.tone).bar)
                                    : 'bg-border hover:bg-muted-foreground/40 w-1.5',
                            )}
                        />
                    ))}
                </div>

                <div className="flex gap-2">
                    <Button
                        variant="outline"
                        size="icon"
                        className="bg-card"
                        onClick={() => step(-1)}
                        disabled={at.start}
                        aria-label={t('common.back')}
                    >
                        <ArrowLeft className="size-4" />
                    </Button>
                    <Button
                        variant="outline"
                        size="icon"
                        className="bg-card"
                        onClick={() => step(1)}
                        disabled={at.end}
                        aria-label={t('common.next')}
                    >
                        <ArrowRight className="size-4" />
                    </Button>
                </div>
            </div>
        </div>
    );
}
