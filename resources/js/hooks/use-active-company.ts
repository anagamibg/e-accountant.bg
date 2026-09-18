import { usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import type { CompanySummary } from '@/types';

/**
 * The company the current screen is about.
 *
 * A screen that is about a company carries it in its props. Only a client
 * falls back to their first company, because those are theirs and the
 * switcher needs a selection; a superadmin can see every company on the
 * platform, and picking one for them made the sidebar claim they were
 * working on a customer they had never opened.
 */
export function useActiveCompany(): CompanySummary | null {
    const page = usePage();
    const companies = page.props.auth?.companies ?? [];
    const role = page.props.auth?.user?.role;
    const fromProps = page.props.company as
        | { id: number; name: string; eik: string; can_upload?: boolean }
        | undefined;

    return useMemo(() => {
        if (fromProps) {
            const known = companies.find((item) => item.id === fromProps.id);

            return {
                id: fromProps.id,
                name: fromProps.name,
                eik: fromProps.eik,
                role: known?.role ?? ('client' as const),
                can_upload: fromProps.can_upload ?? false,
            };
        }

        return role === 'client' ? (companies[0] ?? null) : null;
    }, [companies, fromProps, role]);
}
