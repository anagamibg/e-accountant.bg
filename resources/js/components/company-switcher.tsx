import { Link, usePage } from '@inertiajs/react';
import { Building2, Check, ChevronsUpDown } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useActiveCompany } from '@/hooks/use-active-company';
import { companyIdentity } from '@/lib/company';
import { useSidebar } from '@/components/ui/sidebar';
import { useTrans } from '@/lib/i18n';
import { useCompanyHome } from '@/lib/navigation';

/**
 * Lets a client with more than one company move between them without losing
 * their place in the navigation.
 */
export function CompanySwitcher() {
    const { auth } = usePage().props;
    const active = useActiveCompany();
    const { t } = useTrans();
    const companies = auth.companies ?? [];
    const { setOpenMobile } = useSidebar();
    const home = useCompanyHome();

    if (companies.length === 0) {
        return null;
    }

    if (companies.length === 1 && active) {
        return (
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" asChild>
                        <Link
                            href={home(active.id)}
                            onClick={() => setOpenMobile(false)}
                        >
                            <div className="bg-sidebar-primary/10 text-sidebar-primary flex aspect-square size-8 items-center justify-center rounded-md">
                                <Building2 className="size-4" />
                            </div>
                            <div className="grid flex-1 text-left">
                                <span className="truncate text-sm leading-tight font-medium">
                                    {active.name}
                                </span>
                                <span className="text-muted-foreground truncate text-[11px] leading-tight">
                                    {companyIdentity(active, t)}
                                </span>
                            </div>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        );
    }

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton size="lg">
                            <div className="bg-sidebar-primary/10 text-sidebar-primary flex aspect-square size-8 items-center justify-center rounded-md">
                                <Building2 className="size-4" />
                            </div>
                            <div className="grid flex-1 text-left">
                                <span className="truncate text-sm leading-tight font-medium">
                                    {active?.name ?? t('common.companies')}
                                </span>
                                <span className="text-muted-foreground truncate text-[11px] leading-tight">
                                    {active
                                        ? `${t('common.eik')} ${active.eik}`
                                        : companies.length}
                                </span>
                            </div>
                            <ChevronsUpDown className="ml-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="start"
                        className="w-(--radix-dropdown-menu-trigger-width) min-w-64"
                    >
                        <DropdownMenuLabel className="text-muted-foreground text-xs">
                            {t('common.companies')}
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        {companies.map((company) => (
                            <DropdownMenuItem key={company.id} asChild>
                                <Link
                                    href={home(company.id)}
                                    onClick={() => setOpenMobile(false)}
                                    className="flex cursor-pointer items-center gap-2"
                                >
                                    <span className="flex-1 truncate">
                                        {company.name}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {t('common.eik')} {company.eik}
                                    </span>
                                    {active?.id === company.id && (
                                        <Check className="size-4" />
                                    )}
                                </Link>
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
