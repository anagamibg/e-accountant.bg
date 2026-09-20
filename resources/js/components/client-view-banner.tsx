import { Link, usePage } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useActiveCompany } from '@/hooks/use-active-company';
import { useTrans } from '@/lib/i18n';
import { useAreas } from '@/lib/navigation';
import * as accountantCompanies from '@/routes/accountant/companies';
import * as superadminCompanies from '@/routes/superadmin/companies';

/**
 * Says out loud that these figures belong to a customer.
 *
 * The client screens look the same whoever opens them, and an accountant who
 * forgets whose numbers are on screen is one step away from telling the wrong
 * person the wrong thing. The way back is part of the banner.
 */
export function ClientViewBanner() {
    const { auth } = usePage().props;
    const company = useActiveCompany();
    const { current } = useAreas();
    const { t } = useTrans();

    const role = auth.user?.role;

    // Only on the dashboards themselves. An accountant looking at a company's
    // own administration screen is not pretending to be its client.
    if (current?.key !== 'client' || company === null) {
        return null;
    }

    if (role !== 'accountant' && role !== 'superadmin') {
        return null;
    }

    // Impersonation has a banner of its own; two would be noise.
    if (auth.impersonating) {
        return null;
    }

    return (
        <div className="bg-primary/10 text-primary dark:text-primary-foreground">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 text-sm md:px-6">
                <Eye className="size-4 shrink-0" />
                <span className="font-medium">
                    {t('companies.view_as_client_banner', {
                        company: company.name,
                    })}
                </span>
                <Button
                    size="sm"
                    variant="outline"
                    className="border-primary/30 ml-auto h-7 bg-transparent"
                    asChild
                >
                    <Link
                        href={
                            // Back to the company under the hat you wear, not
                            // to the other area's copy of the same screen.
                            role === 'superadmin'
                                ? superadminCompanies.show(company.id)
                                : accountantCompanies.show(company.id)
                        }
                    >
                        {t('companies.back_to_company')}
                    </Link>
                </Button>
            </div>
        </div>
    );
}
