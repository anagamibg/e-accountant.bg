import { Link } from '@inertiajs/react';
import AppLogo from '@/components/app-logo';
import AppLogoIcon from '@/components/app-logo-icon';
import { CompanySwitcher } from '@/components/company-switcher';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    useSidebar,
} from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useAreaTheme } from '@/hooks/use-area-theme';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useAreas, type Area } from '@/lib/navigation';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';

/**
 * Navigation in two tiers: which area you are in, then what is in it.
 *
 * The rail only appears for people who have more than one area — staff. A
 * client has a single area and gets the plain list they had before.
 */
export function AppSidebar() {
    const { areas, current } = useAreas();
    const hasRail = areas.length > 1;

    useAreaTheme();

    return (
        <Sidebar collapsible="offcanvas">
            <div className="flex h-full min-h-0">
                {hasRail && <AreaRail areas={areas} current={current} />}

                <div className="flex min-w-0 flex-1 flex-col">
                    <SidebarHeader className="gap-3 pb-1">
                        {/*
                         * The logo lives in the rail for the people who have
                         * one. Either way the area is named here: with a
                         * single area there is nothing to switch, but "as
                         * what am I acting" still deserves an answer.
                         */}
                        {!hasRail && (
                            <Link
                                href={dashboard()}
                                prefetch
                                className="flex items-center gap-2 px-2 py-1"
                            >
                                <AppLogo />
                            </Link>
                        )}

                        {current && <AreaHeading area={current} />}

                        {/*
                         * Under the logo in every area: an accountant works
                         * a company at a time and moves between them all
                         * day, and going back to the list first to do it is
                         * a step that is always in the way.
                         */}
                        <CompanySwitcher />
                    </SidebarHeader>

                    <SidebarContent className="gap-4">
                        {current?.groups.map((group, index) => (
                            <NavMain
                                key={group.label ?? index}
                                label={group.label}
                                items={group.items}
                            />
                        ))}
                    </SidebarContent>

                    <SidebarFooter>
                        <NavUser />
                    </SidebarFooter>
                </div>
            </div>
        </Sidebar>
    );
}

/**
 * The area you are in, named on screen rather than left to be inferred from
 * the URL. This is the answer to "what am I acting as right now".
 */
function AreaHeading({ area }: { area: Area }) {
    return (
        <div className="flex items-start gap-2.5 px-2 pt-1">
            <span className="bg-sidebar-accent text-sidebar-accent-foreground mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-md">
                <area.icon className="size-4" />
            </span>
            <div className="min-w-0">
                <p className="truncate text-sm font-semibold">{area.title}</p>
                <p className="text-muted-foreground text-xs leading-snug">
                    {area.hint}
                </p>
            </div>
        </div>
    );
}

function AreaRail({ areas, current }: { areas: Area[]; current: Area | null }) {
    const { isCurrentUrl } = useCurrentUrl();
    const { setOpenMobile } = useSidebar();

    return (
        <nav
            aria-label="Areas"
            className="border-sidebar-border/60 flex w-12 shrink-0 flex-col items-center gap-1.5 border-r py-2"
        >
            <Link
                href={dashboard()}
                prefetch
                className="mb-1 flex size-9 items-center justify-center"
                aria-label="e-accountant"
            >
                <AppLogoIcon className="size-6" />
            </Link>

            {areas.map((area) => {
                const active = area.key === current?.key;

                return (
                    <Tooltip key={area.key}>
                        <TooltipTrigger asChild>
                            <Link
                                href={area.home}
                                prefetch={!isCurrentUrl(area.home)}
                                aria-current={active ? 'page' : undefined}
                                onClick={() => setOpenMobile(false)}
                                className={cn(
                                    'flex size-9 items-center justify-center rounded-lg transition-colors',
                                    active
                                        ? 'bg-sidebar-primary text-sidebar-primary-foreground'
                                        : 'text-muted-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground',
                                )}
                            >
                                <area.icon className="size-[18px]" />
                                <span className="sr-only">{area.title}</span>
                            </Link>
                        </TooltipTrigger>
                        <TooltipContent side="right">
                            <p className="font-medium">{area.title}</p>
                            <p className="text-xs opacity-80">{area.hint}</p>
                        </TooltipContent>
                    </Tooltip>
                );
            })}
        </nav>
    );
}
