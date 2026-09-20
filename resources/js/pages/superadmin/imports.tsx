import { Head, Link, router } from '@inertiajs/react';
import { Search, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDeleteDialog } from '@/components/confirm-delete-dialog';
import { PageHeader } from '@/components/dashboard/page-header';
import { DataPagination, type Paginated } from '@/components/data-pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { formatDateTime, formatFileSize, formatNumber } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { IMPORT_STATUS_TONE, toneOf } from '@/lib/tone';
import type { ImportStatus } from '@/types';

type ImportRow = {
    id: number;
    company: { id: number; name: string; url: string };
    report_label: string;
    status: ImportStatus;
    status_label: string;
    period_label: string;
    original_filename: string;
    file_size: number;
    row_count: number;
    uploader: string | null;
    error_message: string | null;
    created_at: string | null;
    url: string;
    delete_url: string | null;
};

const ALL = '__all__';
const STATUSES = [
    'queued',
    'parsing',
    'parsed',
    'imported',
    'failed',
    'superseded',
];

export default function SuperadminImports({
    imports,
    filters,
}: {
    imports: Paginated<ImportRow>;
    filters: { status?: string; search?: string };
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
            <Head title={t('imports.title')} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader title={t('imports.title')} />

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
                            value={filters.status || ALL}
                            onValueChange={(value) => apply({ status: value })}
                        >
                            <SelectTrigger className="w-[190px]">
                                <SelectValue placeholder={t('common.status')} />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('common.all')}
                                </SelectItem>
                                {STATUSES.map((status) => (
                                    <SelectItem key={status} value={status}>
                                        {t(`imports.status.${status}`)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="min-w-44">
                                    {t('common.company')}
                                </TableHead>
                                <TableHead>{t('common.name')}</TableHead>
                                <TableHead>{t('common.period')}</TableHead>
                                <TableHead>{t('common.status')}</TableHead>
                                <TableHead className="text-right">
                                    {t('imports.row_count')}
                                </TableHead>
                                <TableHead>
                                    {t('documents.uploaded_at')}
                                </TableHead>
                                <TableHead className="w-12" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {imports.data.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell>
                                        <Link
                                            href={item.company.url}
                                            className="hover:underline"
                                        >
                                            {item.company.name}
                                        </Link>
                                    </TableCell>
                                    <TableCell>
                                        {item.report_label}
                                        <p className="text-muted-foreground truncate text-xs">
                                            {item.original_filename} ·{' '}
                                            {formatFileSize(
                                                item.file_size,
                                                locale,
                                            )}
                                        </p>
                                        {item.error_message && (
                                            <p className="text-negative truncate text-xs">
                                                {item.error_message}
                                            </p>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-xs whitespace-nowrap">
                                        {item.period_label}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant="outline"
                                            className={
                                                toneOf(
                                                    IMPORT_STATUS_TONE[
                                                        item.status
                                                    ],
                                                ).badge
                                            }
                                        >
                                            {item.status_label}
                                        </Badge>
                                    </TableCell>
                                    <TableCell className="tabular text-right text-xs">
                                        {formatNumber(
                                            item.row_count,
                                            locale,
                                            0,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                        {formatDateTime(
                                            item.created_at,
                                            locale,
                                        )}
                                        {item.uploader && (
                                            <span className="block">
                                                {item.uploader}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {item.delete_url && (
                                            <ConfirmDeleteDialog
                                                trigger={
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8"
                                                        aria-label={t(
                                                            'common.delete',
                                                        )}
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                }
                                                title={t(
                                                    'imports.delete_title',
                                                )}
                                                description={t(
                                                    'imports.delete_hint',
                                                )}
                                                consequences={[
                                                    `${item.company.name} · ${item.report_label} · ${item.period_label}`,
                                                    item.original_filename,
                                                ]}
                                                onConfirm={() =>
                                                    router.delete(
                                                        item.delete_url as string,
                                                    )
                                                }
                                            />
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>

                    <DataPagination
                        from={imports.from}
                        to={imports.to}
                        total={imports.total}
                        links={imports.links}
                    />
                </Card>
            </div>
        </>
    );
}
