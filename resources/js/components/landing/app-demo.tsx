import {
    Building2,
    FileSpreadsheet,
    FolderOpen,
    LayoutGrid,
    ListTree,
    MousePointerClick,
    ScrollText,
    Users,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import {
    DocumentsScreen,
    FiguresScreen,
    LedgerScreen,
    PartnersScreen,
    ReportsScreen,
    TrialScreen,
} from '@/components/landing/demo-screens';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type ScreenKey =
    | 'figures'
    | 'trial'
    | 'ledger'
    | 'partners'
    | 'reports'
    | 'documents';

const SCREENS: { key: ScreenKey; icon: LucideIcon; render: () => ReactNode }[] =
    [
        { key: 'figures', icon: LayoutGrid, render: () => <FiguresScreen /> },
        { key: 'trial', icon: ListTree, render: () => <TrialScreen /> },
        { key: 'ledger', icon: ScrollText, render: () => <LedgerScreen /> },
        { key: 'partners', icon: Users, render: () => <PartnersScreen /> },
        {
            key: 'reports',
            icon: FileSpreadsheet,
            render: () => <ReportsScreen />,
        },
        {
            key: 'documents',
            icon: FolderOpen,
            render: () => <DocumentsScreen />,
        },
    ];

/** How long a screen stays up before the demo moves on by itself. */
const DWELL = 4200;

/**
 * The portal itself, running on the landing page.
 *
 * The menu works: pressing an item changes the screen, exactly as it does
 * behind the password. Until somebody presses one it walks through the six
 * screens on its own, which is what tells a reader the menu is not a picture
 * — a caption saying "this is interactive" never does.
 *
 * It is HTML rather than an image so the radii, the type and the colours are
 * the product's own rather than a copy that drifts, and so a long company
 * name is truncated by the same rules as in the real thing.
 */
export function AppDemo() {
    const { t } = useTrans();
    const [active, setActive] = useState<ScreenKey>('figures');
    const [auto, setAuto] = useState(true);
    const rail = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!auto) {
            return;
        }

        const reduced = window.matchMedia?.(
            '(prefers-reduced-motion: reduce)',
        ).matches;

        if (reduced) {
            return;
        }

        const timer = window.setTimeout(() => {
            setActive((current) => {
                const index = SCREENS.findIndex(
                    (screen) => screen.key === current,
                );

                return SCREENS[(index + 1) % SCREENS.length].key;
            });
        }, DWELL);

        return () => window.clearTimeout(timer);
    }, [active, auto]);

    // On a phone the menu is a row you swipe; keep the current item in view
    // while the demo is walking itself through the screens.
    //
    // By hand rather than through scrollIntoView, which scrolls whichever
    // ancestor it finds. On a wide screen the rail is a column and scrolls
    // nothing, so the browser walked up to the page and pulled the reader
    // back to the hero every few seconds — from wherever they had got to.
    // Here only the rail's own offset is ever touched, and only while it has
    // somewhere to go.
    useEffect(() => {
        const track = rail.current;
        const item = track?.querySelector<HTMLElement>('[aria-current="page"]');

        if (!track || !item || track.scrollWidth <= track.clientWidth) {
            return;
        }

        const trackBox = track.getBoundingClientRect();
        const itemBox = item.getBoundingClientRect();

        track.scrollBy({
            left:
                itemBox.left -
                trackBox.left -
                (trackBox.width - itemBox.width) / 2,
            behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)')
                .matches
                ? 'auto'
                : 'smooth',
        });
    }, [active]);

    const open = (key: ScreenKey) => {
        setAuto(false);
        setActive(key);
    };

    const screen = SCREENS.find((item) => item.key === active) ?? SCREENS[0];

    return (
        <>
            <div className="border-border bg-card/80 rounded-[10px] border p-1.5 shadow-2xl backdrop-blur-sm sm:p-2">
                <div className="bg-background overflow-hidden rounded-[10px]">
                    <div className="flex min-h-[26rem] flex-col md:flex-row">
                        {/* ── The menu, which actually works ───────────────── */}
                        <div className="bg-sidebar border-border shrink-0 border-b md:w-56 md:border-r md:border-b-0">
                            <div className="hidden items-center gap-2 px-4 py-3.5 md:flex">
                                <span className="bg-primary size-6 shrink-0 rounded-full" />
                                <span className="min-w-0">
                                    <span className="block truncate text-[13px] font-semibold">
                                        e-accountant
                                    </span>
                                    <span className="text-muted-foreground block truncate text-[10px]">
                                        by Anagami
                                    </span>
                                </span>
                            </div>

                            <div className="border-border bg-card mx-3 mt-3 hidden items-center gap-2 rounded-md border px-2.5 py-2 md:flex">
                                <Building2 className="text-primary size-4 shrink-0" />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-[11px] font-semibold">
                                        {t('home.mock.company')}
                                    </span>
                                    <span className="text-muted-foreground block truncate text-[10px]">
                                        {t('common.eik')} 200000000
                                    </span>
                                </span>
                            </div>

                            <div
                                ref={rail}
                                className="flex scrollbar-none gap-1 overflow-x-auto p-3 md:mt-1 md:flex-col md:gap-0.5 md:overflow-visible md:p-2"
                            >
                                {SCREENS.map((item) => {
                                    const current = item.key === active;

                                    return (
                                        <button
                                            key={item.key}
                                            type="button"
                                            onClick={() => open(item.key)}
                                            aria-current={
                                                current ? 'page' : undefined
                                            }
                                            className={cn(
                                                'group relative flex shrink-0 items-center gap-2 rounded-md px-2.5 py-2 text-left text-[12px] font-medium whitespace-nowrap transition-colors md:w-full md:whitespace-normal',
                                                current
                                                    ? 'bg-sidebar-accent text-sidebar-accent-foreground'
                                                    : 'text-muted-foreground hover:bg-sidebar-accent/50 hover:text-sidebar-accent-foreground',
                                            )}
                                        >
                                            <item.icon className="size-3.5 shrink-0" />
                                            <span className="truncate">
                                                {t(`home.features.${item.key}`)}
                                            </span>

                                            {/* While the demo is walking itself
                                            through, the active item carries
                                            the countdown to the next one. */}
                                            {current && auto && (
                                                <span
                                                    key={item.key}
                                                    className="bg-primary/70 absolute bottom-0.5 left-2.5 h-0.5 rounded-full"
                                                    style={{
                                                        animation: `demo-progress ${DWELL}ms linear forwards`,
                                                    }}
                                                />
                                            )}
                                        </button>
                                    );
                                })}
                            </div>

                            {auto && (
                                <p className="text-muted-foreground hidden items-center gap-1.5 px-4 pt-1 pb-4 text-[10px] md:flex">
                                    <MousePointerClick className="size-3 shrink-0 animate-pulse" />
                                    <span className="truncate">
                                        {t('home.demo.hint')}
                                    </span>
                                </p>
                            )}
                        </div>

                        {/* ── The screen ───────────────────────────────────── */}
                        <div className="min-w-0 flex-1 p-4 sm:p-5">
                            <div className="flex min-w-0 items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <h3 className="truncate text-base font-semibold sm:text-lg">
                                        {t('home.mock.company')}
                                    </h3>
                                    <p className="text-muted-foreground truncate text-[11px]">
                                        {t('common.eik')} 200000000 ·{' '}
                                        {t('common.vat')} BG200000000
                                    </p>
                                </div>
                                <span className="border-border bg-card text-muted-foreground shrink-0 rounded-md border px-2.5 py-1 text-[11px]">
                                    {t('home.mock.period')}
                                </span>
                            </div>

                            <div key={active} className="screen-in mt-4">
                                {screen.render()}
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {/* What the screen on show is for, changing with it. */}
            <div
                key={`caption-${active}`}
                className="screen-in mx-auto mt-6 max-w-2xl text-center"
            >
                <h3 className="text-lg font-semibold">
                    {t(`home.features.${active}`)}
                </h3>
                <p className="text-muted-foreground mt-1.5 text-sm text-pretty">
                    {t(`home.features.${active}_body`)}
                </p>
            </div>
        </>
    );
}
