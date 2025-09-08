import { AppearanceToggle } from '@/components/appearance-toggle';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { LanguageSwitcher } from '@/components/language-switcher';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useBreadcrumbs } from '@/lib/navigation';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

/**
 * The trail is derived from the navigation rather than passed in by each
 * screen; a page that names its own location eventually names the wrong one.
 */
export function AppSidebarHeader({
    breadcrumbs,
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const derived = useBreadcrumbs();
    const trail = breadcrumbs?.length ? breadcrumbs : derived;

    return (
        <header className="border-sidebar-border/50 bg-background/80 sticky top-0 z-20 flex h-14 shrink-0 items-center gap-2 border-b px-4 backdrop-blur transition-[width,height] ease-linear md:px-6">
            <div className="flex min-w-0 items-center gap-2">
                <SidebarTrigger className="-ml-1" />
                <Breadcrumbs breadcrumbs={trail} />
            </div>
            <div className="ml-auto flex items-center gap-1">
                <AppearanceToggle />
                <LanguageSwitcher />
            </div>
        </header>
    );
}
