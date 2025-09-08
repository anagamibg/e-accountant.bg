import { usePage } from '@inertiajs/react';
import {
    Building2,
    Eye,
    FileSpreadsheet,
    FolderOpen,
    LayoutGrid,
    ListTree,
    Mail,
    ScrollText,
    Server,
    Settings,
    ShieldCheck,
    Upload,
    UserCog,
    Users,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useMemo } from 'react';
import { useActiveCompany } from '@/hooks/use-active-company';
import { useTrans } from '@/lib/i18n';
import { toUrl } from '@/lib/utils';
import * as accountant from '@/routes/accountant';
import * as accountantAppearance from '@/routes/accountant/appearance';
import * as accountantProfile from '@/routes/accountant/profile';
import * as accountantSecurity from '@/routes/accountant/security';
import * as accountantCompanies from '@/routes/accountant/companies';
import * as accountantImports from '@/routes/accountant/imports';
import * as client from '@/routes/client';
import * as clientAppearance from '@/routes/client/appearance';
import * as clientProfile from '@/routes/client/profile';
import * as clientSecurity from '@/routes/client/security';
import * as superadmin from '@/routes/superadmin';
import * as superadminAppearance from '@/routes/superadmin/appearance';
import * as superadminProfile from '@/routes/superadmin/profile';
import * as superadminSecurity from '@/routes/superadmin/security';
import * as superadminAudit from '@/routes/superadmin/audit';
import * as superadminClients from '@/routes/superadmin/clients';
import * as superadminCompanies from '@/routes/superadmin/companies';
import * as superadminImports from '@/routes/superadmin/imports';
import * as superadminNotifications from '@/routes/superadmin/notifications';
import * as superadminSettings from '@/routes/superadmin/settings';
import * as superadminSystem from '@/routes/superadmin/system';
import * as superadminUsers from '@/routes/superadmin/users';
import type { BreadcrumbItem, NavItem } from '@/types';

export type AreaKey = 'superadmin' | 'accountant' | 'client';

export type NavGroup = {
    label?: string;
    items: NavItem[];
    /**
     * Shortcuts into the record already on screen. They are not places of
     * their own, so the breadcrumb ignores them.
     */
    contextual?: boolean;
};

/**
 * One company's screens in one area. Every area names them the same, which is
 * what lets this file stay the only place that knows the list.
 */
type CompanyScreen = (id: number) => NavItem['href'];

type CompanyRoutes = {
    /** The company's own record — staff areas only. */
    show: CompanyScreen;
    upload: CompanyScreen;
    overview: CompanyScreen;
    trialBalance: CompanyScreen;
    ledger: CompanyScreen;
    partners: CompanyScreen;
    reports: CompanyScreen;
    documents: CompanyScreen;
};

/**
 * Your own account, in whichever area you are standing in.
 *
 * The screens belong to the person rather than to an area, but the person is
 * always in one: opening your profile should not change the colour of the
 * sidebar or lose you the menu you were using.
 */
export type AccountRoutes = {
    profile: () => NavItem['href'];
    security: () => NavItem['href'];
    appearance: () => NavItem['href'];
};

const ACCOUNT_ROUTES: Record<AreaKey, AccountRoutes> = {
    client: {
        profile: clientProfile.edit,
        security: clientSecurity.edit,
        appearance: clientAppearance.edit,
    },
    accountant: {
        profile: accountantProfile.edit,
        security: accountantSecurity.edit,
        appearance: accountantAppearance.edit,
    },
    superadmin: {
        profile: superadminProfile.edit,
        security: superadminSecurity.edit,
        appearance: superadminAppearance.edit,
    },
};

export type Area = {
    key: AreaKey;
    /** What the area is called in the rail and the breadcrumb. */
    title: string;
    /** One line saying what you do here, shown under the title. */
    hint: string;
    icon: LucideIcon;
    home: NavItem['href'];
    groups: NavGroup[];
    /** URL prefixes that belong to this area. */
    prefixes: string[];
};

/**
 * One area per role, and the URL says which one you are in.
 *
 * /superadmin administers the portal, /accountant is an accountant's own
 * workload, /client is what a customer sees. The rail switches between the
 * ones you may enter, so "as what am I acting" has an answer on screen
 * instead of being inferred from which list of companies is longer.
 *
 * A client has exactly one area and never sees the switcher.
 */
export function useAreas(): {
    areas: Area[];
    current: Area | null;
    path: string;
} {
    const { t } = useTrans();
    const page = usePage();
    const role = page.props.auth?.user?.role;
    const assignments = page.props.auth?.assignments ?? 0;
    const company = useActiveCompany();

    const path = useMemo(
        () =>
            new URL(
                page.url,
                typeof window === 'undefined'
                    ? 'http://localhost'
                    : window.location.origin,
            ).pathname,
        [page.url],
    );

    return useMemo(() => {
        const areas: Area[] = [];
        const isStaff = role === 'accountant' || role === 'superadmin';

        if (role === 'superadmin') {
            areas.push({
                key: 'superadmin',
                title: t('nav.area.superadmin'),
                hint: t('nav.area.superadmin_hint'),
                icon: ShieldCheck,
                home: superadmin.dashboard(),
                prefixes: ['/superadmin'],
                groups: [
                    {
                        items: [
                            {
                                title: t('nav.dashboard'),
                                href: superadmin.dashboard(),
                                icon: LayoutGrid,
                            },
                        ],
                    },
                    {
                        label: t('nav.group.data'),
                        items: [
                            {
                                title: t('nav.all_companies'),
                                href: superadminCompanies.index(),
                                icon: Building2,
                            },
                            {
                                title: t('nav.imports'),
                                href: superadminImports.index(),
                                icon: FileSpreadsheet,
                            },
                        ],
                    },
                    {
                        label: t('nav.group.people'),
                        items: [
                            {
                                title: t('nav.staff'),
                                href: superadminUsers.index(),
                                icon: UserCog,
                            },
                            {
                                title: t('nav.clients'),
                                href: superadminClients.index(),
                                icon: Users,
                            },
                        ],
                    },
                    {
                        label: t('nav.group.system'),
                        items: [
                            {
                                title: t('nav.audit'),
                                href: superadminAudit.index(),
                                icon: ScrollText,
                            },
                            {
                                title: t('nav.notifications'),
                                href: superadminNotifications.index(),
                                icon: Mail,
                            },
                            {
                                title: t('nav.settings'),
                                href: superadminSettings.edit(),
                                icon: Settings,
                            },
                            {
                                title: t('nav.system'),
                                href: superadminSystem.index(),
                                icon: Server,
                            },
                        ],
                    },
                    ...companyGroup(
                        company,
                        path,
                        '/superadmin/companies/',
                        {
                            show: superadminCompanies.show,
                            upload: superadminImports.create,
                            overview: superadmin.overview,
                            trialBalance: superadmin.trialBalance,
                            ledger: superadmin.ledger,
                            partners: superadmin.partners,
                            reports: superadmin.reports,
                            documents: superadmin.documents,
                        },
                        t,
                    ),
                ],
            });
        }

        // A superadmin only gets the accountant area when they actually keep
        // companies of their own. Offering it to everyone put two lists of
        // companies in one rail, which is the confusion this replaced.
        if (
            role === 'accountant' ||
            (role === 'superadmin' && assignments > 0)
        ) {
            areas.push({
                key: 'accountant',
                title: t('nav.area.accountant'),
                hint: t('nav.area.accountant_hint'),
                icon: Building2,
                home: accountantCompanies.index(),
                prefixes: ['/accountant'],
                groups: [
                    {
                        items: [
                            {
                                title: t('companies.title'),
                                href: accountantCompanies.index(),
                                icon: Building2,
                            },
                        ],
                    },
                    ...companyGroup(
                        company,
                        path,
                        '/accountant/companies/',
                        {
                            show: accountantCompanies.show,
                            upload: accountantImports.create,
                            overview: accountant.overview,
                            trialBalance: accountant.trialBalance,
                            ledger: accountant.ledger,
                            partners: accountant.partners,
                            reports: accountant.reports,
                            documents: accountant.documents,
                        },
                        t,
                    ),
                ],
            });
        }

        // Staff reach the dashboards by opening a company, never by default:
        // the figures belong to a customer, and a screen full of someone
        // else's numbers with no explanation is how people lose their place.
        const showsClientArea =
            company !== null && (!isStaff || path.startsWith('/client'));

        if (showsClientArea && company) {
            areas.push({
                key: 'client',
                title: isStaff
                    ? t('nav.area.client_staff')
                    : t('nav.area.client'),
                hint: isStaff
                    ? t('nav.area.client_staff_hint', { company: company.name })
                    : t('nav.area.client_hint'),
                icon: isStaff ? Eye : LayoutGrid,
                home: client.overview(company.id),
                prefixes: ['/client'],
                groups: [
                    {
                        items: [
                            {
                                title: t('nav.overview'),
                                href: client.overview(company.id),
                                icon: LayoutGrid,
                            },
                            {
                                title: t('nav.trial_balance'),
                                href: client.trialBalance(company.id),
                                icon: ListTree,
                            },
                            {
                                title: t('nav.ledger'),
                                href: client.ledger(company.id),
                                icon: ScrollText,
                            },
                            {
                                title: t('nav.partners'),
                                href: client.partners(company.id),
                                icon: Users,
                            },
                            {
                                title: t('nav.reports'),
                                href: client.reports(company.id),
                                icon: FileSpreadsheet,
                            },
                            {
                                title: t('nav.documents'),
                                href: client.documents(company.id),
                                icon: FolderOpen,
                            },
                        ],
                    },
                ],
            });
        }

        const current =
            areas.find((area) =>
                area.prefixes.some((prefix) => path.startsWith(prefix)),
            ) ??
            // Account settings belong to no area. Rather than empty the
            // sidebar, keep the one the person works in.
            areas[0] ??
            null;

        return { areas, current, path };
    }, [assignments, company, path, role, t]);
}

/**
 * Where the switcher sends you when you pick a company.
 *
 * A customer lands on the figures, because that is all their area holds. A
 * member of staff lands on the company's own page, which is where the work
 * on a company starts and from which every one of its screens is one click
 * away.
 */
export function useCompanyHome(): (id: number) => NavItem['href'] {
    const { current } = useAreas();

    switch (current?.key) {
        case 'superadmin':
            return superadminCompanies.show;
        case 'accountant':
            return accountantCompanies.show;
        default:
            return client.overview;
    }
}

/** The account screens of the area the reader is in. */
export function useAccountRoutes(): AccountRoutes {
    const { current } = useAreas();

    return ACCOUNT_ROUTES[current?.key ?? 'client'];
}

/**
 * The screens of one company, wherever they are read from.
 *
 * An accountant opening the portal is almost always here for one company, so
 * its screens are listed under its name rather than reached by going back to
 * the list first. They are the same screens the customer has, mounted in the
 * staff areas: wearing the accountant's hat and being shown the customer's
 * address bar is how a reader loses track of who they are acting as.
 *
 * The one link that does leave the area is the last one, and it says so.
 */
function companyGroup(
    company: { id: number; name: string; can_upload?: boolean } | null,
    path: string,
    prefix: string,
    routes: CompanyRoutes,
    t: (key: string, replacements?: Record<string, string | number>) => string,
): NavGroup[] {
    if (company === null || !path.startsWith(prefix)) {
        return [];
    }

    const id = company.id;

    return [
        {
            label: company.name,
            contextual: true,
            items: [
                {
                    title: t('nav.company_overview'),
                    href: routes.show(id),
                    icon: Building2,
                },
                {
                    title: t('nav.documents'),
                    href: routes.documents(id),
                    icon: FolderOpen,
                },
                // Only for the accountants of this company. A menu entry
                // that answers 403 is worse than one that is not there.
                ...(company.can_upload
                    ? [
                          {
                              title: t('nav.upload'),
                              href: routes.upload(id),
                              icon: Upload,
                          },
                      ]
                    : []),
            ],
        },
        {
            label: t('nav.group.figures'),
            contextual: true,
            items: [
                {
                    title: t('nav.overview'),
                    href: routes.overview(id),
                    icon: LayoutGrid,
                },
                {
                    title: t('nav.trial_balance'),
                    href: routes.trialBalance(id),
                    icon: ListTree,
                },
                {
                    title: t('nav.ledger'),
                    href: routes.ledger(id),
                    icon: ScrollText,
                },
                {
                    title: t('nav.partners'),
                    href: routes.partners(id),
                    icon: Users,
                },
                {
                    title: t('nav.reports'),
                    href: routes.reports(id),
                    icon: FileSpreadsheet,
                },
                {
                    // Deliberately out of the area: this is the one link that
                    // hands the reader the customer's own address bar, and the
                    // banner waiting there offers the way back.
                    title: t('companies.view_as_client'),
                    href: client.overview(id),
                    icon: Eye,
                },
            ],
        },
    ];
}

/**
 * Where you are, as a trail.
 *
 * Derived from the navigation above rather than passed down by each screen,
 * so a page cannot describe itself as living somewhere it does not. The last
 * step is the record on screen when there is one — a company or a person —
 * which the page already carries in its props.
 */
export function useBreadcrumbs(): BreadcrumbItem[] {
    const { t } = useTrans();
    const { current, path } = useAreas();
    const page = usePage();

    return useMemo(() => {
        if (current === null) {
            return [];
        }

        const trail: BreadcrumbItem[] = [
            { title: current.title, href: current.home },
        ];

        const account = ACCOUNT_ROUTES[current.key];

        if (path.startsWith(toUrl(account.profile()))) {
            trail.push({ title: t('nav.settings'), href: account.profile() });

            return trail;
        }

        const items = current.groups
            .filter((group) => group.contextual !== true)
            .flatMap((group) => group.items);

        // The longest matching entry wins, so /superadmin/users/7 is filed
        // under Users rather than under the area's first screen.
        const match = items
            .filter((item) => path.startsWith(toUrl(item.href)))
            .sort((a, b) => toUrl(b.href).length - toUrl(a.href).length)[0];

        if (match && toUrl(match.href) !== toUrl(current.home)) {
            trail.push({ title: match.title, href: match.href });
        }

        const record = (page.props.company ?? page.props.user) as
            | { name?: string }
            | undefined;

        if (
            record?.name &&
            toUrl(match?.href ?? current.home) !== path &&
            path !== toUrl(current.home)
        ) {
            trail.push({ title: record.name, href: path });
        }

        return trail;
    }, [current, page.props, path, t]);
}
