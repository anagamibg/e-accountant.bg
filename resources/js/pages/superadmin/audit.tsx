import { Head, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import { DataPagination, type Paginated } from '@/components/data-pagination';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/format';
import { useTrans } from '@/lib/i18n';

type ActivityRow = {
    id: number;
    event: string | null;
    description: string;
    causer: string | null;
    subject_type: string;
    subject_id: number | null;
    properties: Record<string, unknown> | null;
    created_at: string | null;
};

const ALL = '__all__';

export default function SuperadminAudit({
    activities,
    events,
    filters,
}: {
    activities: Paginated<ActivityRow>;
    events: string[];
    filters: { event?: string; search?: string };
}) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search ?? '');

    const apply = (next: Record<string, string | undefined>) => {
        const params = new URLSearchParams(window.location.search);

        for (const [key, value] of Object.entries(next)) {
            if (!value || value === ALL) {
                params.delete(key);
            } else {
                params.set(key, value);
            }
        }

        params.delete('page');
        router.get(`${window.location.pathname}?${params}`, undefined, {
            preserveState: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title={t('nav.audit')} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader title={t('nav.audit')} />

                <Card className="gap-0 overflow-hidden py-0">
                    <div className="flex flex-wrap items-center gap-2 border-b p-3">
                        <div className="relative min-w-0 flex-1 sm:max-w-sm">
                            <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                            <Input
                                value={search}
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                onKeyDown={(event) =>
                                    event.key === 'Enter' && apply({ search })
                                }
                                placeholder={t('common.search')}
                                className="pl-9"
                            />
                        </div>

                        <Select
                            value={filters.event || ALL}
                            onValueChange={(value) => apply({ event: value })}
                        >
                            <SelectTrigger className="w-[220px]">
                                <SelectValue placeholder={t('common.filter')} />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                {events.map((event) => (
                                    <SelectItem key={event} value={event}>
                                        {event}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    {activities.total === 0 ? (
                        <p className="text-muted-foreground p-8 text-center text-sm">
                            {t('superadmin.audit_empty')}
                        </p>
                    ) : (
                        <>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-40">
                                            {t('common.date')}
                                        </TableHead>
                                        <TableHead className="w-48">
                                            {t('common.actions')}
                                        </TableHead>
                                        <TableHead>
                                            {t('common.name')}
                                        </TableHead>
                                        <TableHead>
                                            {t('common.status')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {activities.data.map((activity) => (
                                        <TableRow key={activity.id}>
                                            <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                                {formatDateTime(
                                                    activity.created_at,
                                                    locale,
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {activity.event && (
                                                    <Badge variant="secondary">
                                                        {activity.event}
                                                    </Badge>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-sm">
                                                {activity.causer ?? '—'}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground text-xs">
                                                {activity.description}
                                                {activity.subject_type && (
                                                    <span className="ml-1">
                                                        ({activity.subject_type}
                                                        {activity.subject_id
                                                            ? ` #${activity.subject_id}`
                                                            : ''}
                                                        )
                                                    </span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>

                            <DataPagination
                                from={activities.from}
                                to={activities.to}
                                total={activities.total}
                                links={activities.links}
                            />
                        </>
                    )}
                </Card>
            </div>
        </>
    );
}
