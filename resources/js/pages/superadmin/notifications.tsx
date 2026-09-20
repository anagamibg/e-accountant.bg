import { Head, router } from '@inertiajs/react';
import { PageHeader } from '@/components/dashboard/page-header';
import { DataPagination, type Paginated } from '@/components/data-pagination';
import { Badge } from '@/components/ui/badge';
import { Card } from '@/components/ui/card';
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

type LogRow = {
    id: number;
    type: string;
    recipient: string;
    status: string;
    error: string | null;
    user: string | null;
    company: string | null;
    sent_at: string | null;
    created_at: string | null;
};

const ALL = '__all__';

export default function SuperadminNotifications({
    logs,
    types,
    filters,
}: {
    logs: Paginated<LogRow>;
    types: string[];
    filters: { status?: string; type?: string };
}) {
    const { t, locale } = useTrans();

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
            <Head title={t('nav.notifications')} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader title={t('nav.notifications')} />

                <Card className="gap-0 overflow-hidden py-0">
                    <div className="flex flex-wrap items-center gap-2 border-b p-3">
                        <Select
                            value={filters.type || ALL}
                            onValueChange={(value) => apply({ type: value })}
                        >
                            <SelectTrigger className="w-[220px]">
                                <SelectValue placeholder={t('common.filter')} />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                {types.map((type) => (
                                    <SelectItem key={type} value={type}>
                                        {type}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <Select
                            value={filters.status || ALL}
                            onValueChange={(value) => apply({ status: value })}
                        >
                            <SelectTrigger className="w-[180px]">
                                <SelectValue placeholder={t('common.status')} />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                {['queued', 'sent', 'failed'].map((status) => (
                                    <SelectItem key={status} value={status}>
                                        {status}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-40">
                                    {t('common.date')}
                                </TableHead>
                                <TableHead>{t('common.email')}</TableHead>
                                <TableHead>{t('common.name')}</TableHead>
                                <TableHead>{t('common.company')}</TableHead>
                                <TableHead>{t('common.status')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {logs.data.map((log) => (
                                <TableRow key={log.id}>
                                    <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                        {formatDateTime(
                                            log.sent_at ?? log.created_at,
                                            locale,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {log.recipient}
                                        <p className="text-muted-foreground text-xs">
                                            {log.type}
                                        </p>
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {log.user ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {log.company ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                log.status === 'failed'
                                                    ? 'destructive'
                                                    : 'secondary'
                                            }
                                        >
                                            {log.status}
                                        </Badge>
                                        {log.error && (
                                            <p className="text-negative mt-1 text-xs">
                                                {log.error}
                                            </p>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>

                    <DataPagination
                        from={logs.from}
                        to={logs.to}
                        total={logs.total}
                        links={logs.links}
                    />
                </Card>
            </div>
        </>
    );
}
