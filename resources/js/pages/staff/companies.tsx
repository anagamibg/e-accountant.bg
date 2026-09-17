import { Head, Link } from '@inertiajs/react';
import {
    AlertTriangle,
    Building2,
    ChevronRight,
    Clock,
    LayoutGrid,
    List,
    Plus,
    Search,
    Upload,
    Users,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { CoverageGrid } from '@/components/dashboard/coverage-grid';
import { EmptyState } from '@/components/dashboard/empty-state';
import { PageHeader } from '@/components/dashboard/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { formatDateTime } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { IMPORT_STATUS_TONE, toneOf } from '@/lib/tone';
import type { Coverage } from '@/types';

type CompanyRow = {
    id: number;
    name: string;
    eik: string;
    city: string | null;
    is_active: boolean;
    people_count: number;
    imported_count: number;
    failed_count: number;
    pending_count: number;
    last_import_at: string | null;
    is_stale: boolean;
    coverage: Coverage;
    url: string;
    upload_url: string;
};

type View = 'grid' | 'list';

const VIEW_KEY = 'companies.view';

/**
 * The companies list, in both staff areas.
 *
 * Under /superadmin it is every company on the platform; under /accountant it
 * is the ones assigned to you. Which of the two you are looking at is said in
 * the subtitle, because the two lists used to look identical.
 */
export default function StaffCompanies({
    area,
    companies,
    staleAfterDays,
    links,
}: {
    area: 'superadmin' | 'accountant';
    companies: CompanyRow[];
    staleAfterDays: number;
    links: { create: string };
}) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState('');
    const [view, setView] = useState<View>('grid');

    // Whichever way they last left it. A list of forty companies and a list of
    // three want different shapes, and only the reader knows which they have.
    useEffect(() => {
        const stored = window.localStorage.getItem(VIEW_KEY);

        if (stored === 'grid' || stored === 'list') {
            setView(stored);
        }
    }, []);

    const choose = (next: View) => {
        setView(next);
        window.localStorage.setItem(VIEW_KEY, next);
    };

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        if (term === '') {
            return companies;
        }

        return companies.filter((company) =>
            `${company.name} ${company.eik} ${company.city ?? ''}`
                .toLowerCase()
                .includes(term),
        );
    }, [companies, search]);

    const isSuperadmin = area === 'superadmin';

    return (
        <>
            <Head
                title={
                    isSuperadmin ? t('nav.all_companies') : t('companies.title')
                }
            />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={
                        isSuperadmin
                            ? t('nav.all_companies')
                            : t('companies.title')
                    }
                    subtitle={
                        isSuperadmin
                            ? t('companies.all_subtitle')
                            : t('companies.subtitle')
                    }
                    actions={
                        <Button asChild size="sm">
                            <Link href={links.create}>
                                <Plus className="size-4" />
                                {t('companies.new_company')}
                            </Link>
                        </Button>
                    }
                >
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="relative w-full sm:max-w-xs">
                            <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                            <Input
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                placeholder={t('companies.search_placeholder')}
                                className="h-9 pl-8"
                                autoComplete="off"
                            />
                        </div>

                        <ToggleGroup
                            type="single"
                            variant="outline"
                            size="sm"
                            value={view}
                            onValueChange={(next) =>
                                next && choose(next as View)
                            }
                        >
                            <ToggleGroupItem
                                value="grid"
                                aria-label={t('common.view_grid')}
                            >
                                <LayoutGrid className="size-4" />
                            </ToggleGroupItem>
                            <ToggleGroupItem
                                value="list"
                                aria-label={t('common.view_list')}
                            >
                                <List className="size-4" />
                            </ToggleGroupItem>
                        </ToggleGroup>

                        <p className="text-muted-foreground ml-auto text-xs">
                            {search.trim() === ''
                                ? t('companies.count', {
                                      count: companies.length,
                                  })
                                : t('companies.count_filtered', {
                                      count: filtered.length,
                                      total: companies.length,
                                  })}
                        </p>
                    </div>
                </PageHeader>

                {filtered.length === 0 ? (
                    <EmptyState
                        icon={Building2}
                        title={
                            search.trim() === ''
                                ? t('companies.no_companies')
                                : t('common.no_results')
                        }
                        action={
                            search.trim() === '' ? (
                                <Button asChild size="sm" className="mt-2">
                                    <Link href={links.create}>
                                        <Plus className="size-4" />
                                        {t('companies.new_company')}
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                ) : view === 'grid' ? (
                    <div className="grid gap-4 lg:grid-cols-2">
                        {filtered.map((company) => (
                            <CompanyCard
                                key={company.id}
                                company={company}
                                staleAfterDays={staleAfterDays}
                            />
                        ))}
                    </div>
                ) : (
                    <Card className="gap-0 overflow-hidden py-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="min-w-56">
                                        {t('common.company')}
                                    </TableHead>
                                    <TableHead className="hidden md:table-cell">
                                        {t('companies.city')}
                                    </TableHead>
                                    <TableHead>
                                        {t('companies.last_upload')}
                                    </TableHead>
                                    {isSuperadmin && (
                                        <TableHead className="hidden text-right lg:table-cell">
                                            {t('superadmin.people')}
                                        </TableHead>
                                    )}
                                    <TableHead className="text-right">
                                        {t('common.actions')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {filtered.map((company) => (
                                    <TableRow key={company.id}>
                                        <TableCell>
                                            <Link
                                                href={company.url}
                                                className="font-medium hover:underline"
                                            >
                                                {company.name}
                                            </Link>
                                            <p className="text-muted-foreground text-xs">
                                                {company.eik}
                                            </p>
                                        </TableCell>
                                        <TableCell className="text-muted-foreground hidden text-sm md:table-cell">
                                            {company.city ?? '—'}
                                        </TableCell>
                                        <TableCell className="text-xs whitespace-nowrap">
                                            {company.last_import_at
                                                ? formatDateTime(
                                                      company.last_import_at,
                                                      locale,
                                                  )
                                                : t('common.never')}
                                            {company.is_stale && (
                                                <AlertTriangle className="ml-1 inline size-3.5 text-amber-600" />
                                            )}
                                        </TableCell>
                                        {isSuperadmin && (
                                            <TableCell className="hidden text-right text-sm lg:table-cell">
                                                {company.people_count}
                                            </TableCell>
                                        )}
                                        <TableCell className="text-right">
                                            <Button
                                                asChild
                                                size="sm"
                                                variant="ghost"
                                            >
                                                <Link href={company.upload_url}>
                                                    <Upload className="size-4" />
                                                    <span className="sr-only">
                                                        {t('common.upload')}
                                                    </span>
                                                </Link>
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}
            </div>
        </>
    );
}

function CompanyCard({
    company,
    staleAfterDays,
}: {
    company: CompanyRow;
    staleAfterDays: number;
}) {
    const { t, locale } = useTrans();

    return (
        <Card className="gap-4 p-4">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <Link
                        href={company.url}
                        className="flex items-center gap-1.5 font-medium hover:underline"
                    >
                        <span className="truncate">{company.name}</span>
                        <ChevronRight className="size-3.5 shrink-0 opacity-60" />
                    </Link>
                    <p className="text-muted-foreground mt-0.5 truncate text-xs">
                        {company.eik}
                        {company.city ? ` · ${company.city}` : ''}
                    </p>
                </div>

                <Button asChild size="sm" variant="outline">
                    <Link href={company.upload_url}>
                        <Upload className="size-4" />
                        <span className="hidden sm:inline">
                            {t('common.upload')}
                        </span>
                    </Link>
                </Button>
            </div>

            <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className="text-muted-foreground flex items-center gap-1">
                    <Clock className="size-3.5" />
                    {t('companies.last_upload')}:{' '}
                    {company.last_import_at
                        ? formatDateTime(company.last_import_at, locale)
                        : t('common.never')}
                </span>

                {company.people_count > 0 && (
                    <span className="text-muted-foreground flex items-center gap-1">
                        <Users className="size-3.5" />
                        {company.people_count}
                    </span>
                )}

                {/* Three things a company can be behind on, in the three
                    colours the upload history already uses for them. */}
                {company.is_stale && (
                    <Badge variant="outline" className={toneOf('amber').badge}>
                        <AlertTriangle className="size-3" />
                        {t('companies.stale', { days: staleAfterDays })}
                    </Badge>
                )}

                {company.pending_count > 0 && (
                    <Badge
                        variant="outline"
                        className={toneOf(IMPORT_STATUS_TONE.parsed).badge}
                    >
                        {company.pending_count} {t('imports.status.parsed')}
                    </Badge>
                )}

                {company.failed_count > 0 && (
                    <Badge
                        variant="outline"
                        className={toneOf(IMPORT_STATUS_TONE.failed).badge}
                    >
                        {company.failed_count} {t('imports.status.failed')}
                    </Badge>
                )}
            </div>

            <div>
                <p className="text-muted-foreground mb-2 text-xs font-medium">
                    {t('companies.coverage')}
                </p>
                <CoverageGrid coverage={company.coverage} />
            </div>
        </Card>
    );
}
