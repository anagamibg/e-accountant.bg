import { Head, Link } from '@inertiajs/react';
import { Building2, ChevronRight } from 'lucide-react';
import { EmptyState } from '@/components/dashboard/empty-state';
import { PageHeader } from '@/components/dashboard/page-header';
import { Card } from '@/components/ui/card';
import { useTrans } from '@/lib/i18n';
import { overview } from '@/routes/client';

type CompanyCard = {
    id: number;
    name: string;
    eik: string;
    city: string | null;
};

/**
 * Company picker, shown when a client has access to more than one company.
 */
export default function Companies({ companies }: { companies: CompanyCard[] }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('common.companies')} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader title={t('common.companies')} />

                {companies.length === 0 ? (
                    <EmptyState
                        icon={Building2}
                        title={t('dashboard.no_data_title')}
                        description={t('dashboard.no_data_body')}
                    />
                ) : (
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {companies.map((company) => (
                            <Link key={company.id} href={overview(company.id)}>
                                <Card className="hover:border-primary/50 flex-row items-center gap-3 p-4 transition-colors">
                                    <div className="bg-primary/10 text-primary flex size-10 shrink-0 items-center justify-center rounded-lg">
                                        <Building2 className="size-5" />
                                    </div>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate font-medium">
                                            {company.name}
                                        </p>
                                        <p className="text-muted-foreground truncate text-xs">
                                            {t('common.eik')} {company.eik}
                                            {company.city
                                                ? ` · ${company.city}`
                                                : ''}
                                        </p>
                                    </div>
                                    <ChevronRight className="text-muted-foreground size-4 shrink-0" />
                                </Card>
                            </Link>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}
