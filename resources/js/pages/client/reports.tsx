import { Head } from '@inertiajs/react';
import { Download, FileSpreadsheet, FolderOpen } from 'lucide-react';
import { Fragment, useMemo } from 'react';
import { DataBanner } from '@/components/dashboard/data-banner';
import { EmptyState } from '@/components/dashboard/empty-state';
import { PageHeader } from '@/components/dashboard/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime, formatFileSize, formatMonthLong } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { IMPORT_STATUS_TONE, REPORT_TONE, toneOf } from '@/lib/tone';
import { cn } from '@/lib/utils';
import type {
    CompanyDetail,
    DashboardContext,
    ImportRecord,
    PeriodSelection,
} from '@/types';

type Props = {
    company: CompanyDetail;
    period: PeriodSelection;
    context: DashboardContext;
    reports: ImportRecord[];
};

/**
 * The source spreadsheets, grouped by reporting month.
 */
export default function Reports({ company, context, reports }: Props) {
    const { t, locale } = useTrans();

    const grouped = useMemo(() => {
        const map = new Map<string, ImportRecord[]>();

        for (const item of reports) {
            const key = `${item.period_year}-${String(item.period_month).padStart(2, '0')}`;
            const list = map.get(key) ?? [];
            list.push(item);
            map.set(key, list);
        }

        return [...map.entries()].sort((a, b) => b[0].localeCompare(a[0]));
    }, [reports]);

    return (
        <>
            <Head title={`${t('reports.title')} — ${company.name}`} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('reports.title')}
                    subtitle={t('reports.subtitle')}
                >
                    <DataBanner context={context} />
                </PageHeader>

                {reports.length === 0 ? (
                    <EmptyState
                        icon={FolderOpen}
                        title={t('reports.empty')}
                        description={t('dashboard.no_data_body')}
                    />
                ) : (
                    <Card className="gap-0 overflow-hidden py-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-full max-w-0 min-w-52">
                                        {t('common.name')}
                                    </TableHead>
                                    <TableHead>{t('common.period')}</TableHead>
                                    <TableHead>{t('common.status')}</TableHead>
                                    <TableHead>
                                        {t('documents.uploaded_by')}
                                    </TableHead>
                                    <TableHead>
                                        {t('documents.uploaded_at')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('common.actions')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {grouped.map(([month, items]) => (
                                    <Fragment key={month}>
                                        <TableRow className="bg-muted/40 hover:bg-muted/40">
                                            <TableCell
                                                colSpan={6}
                                                className="text-muted-foreground py-1.5 text-xs font-medium tracking-wide uppercase"
                                            >
                                                {formatMonthLong(month, locale)}
                                            </TableCell>
                                        </TableRow>

                                        {items.map((item) => (
                                            <TableRow key={item.id}>
                                                <TableCell className="w-full max-w-0">
                                                    <span className="flex items-center gap-2">
                                                        <FileSpreadsheet
                                                            className={cn(
                                                                'size-4 shrink-0',
                                                                toneOf(
                                                                    item.report_type
                                                                        ? REPORT_TONE[
                                                                              item
                                                                                  .report_type
                                                                          ]
                                                                        : undefined,
                                                                ).icon,
                                                            )}
                                                        />
                                                        <span className="min-w-0">
                                                            <span className="block truncate font-medium">
                                                                {
                                                                    item.report_label
                                                                }
                                                            </span>
                                                            <span
                                                                className="text-muted-foreground block truncate text-xs"
                                                                title={
                                                                    item.original_filename
                                                                }
                                                            >
                                                                {
                                                                    item.original_filename
                                                                }
                                                                {' · '}
                                                                {formatFileSize(
                                                                    item.file_size,
                                                                    locale,
                                                                )}
                                                            </span>
                                                        </span>
                                                    </span>
                                                </TableCell>
                                                <TableCell className="text-xs whitespace-nowrap">
                                                    {item.period_label}
                                                </TableCell>
                                                <TableCell>
                                                    {/* Published is the only
                                                        status a client sees
                                                        that means "this is
                                                        what your figures are
                                                        made of". */}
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
                                                <TableCell className="text-muted-foreground text-xs">
                                                    {item.uploader ?? '—'}
                                                </TableCell>
                                                <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                                    {formatDateTime(
                                                        item.imported_at ??
                                                            item.created_at,
                                                        locale,
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    {/* A plain link, not an
                                                        Inertia one: a visit
                                                        expects a page back
                                                        and a file is not
                                                        one, so the click
                                                        would go nowhere. */}
                                                    <Button
                                                        asChild
                                                        variant="ghost"
                                                        size="sm"
                                                    >
                                                        <a
                                                            href={
                                                                item.download_url
                                                            }
                                                        >
                                                            <Download className="size-4" />
                                                            <span className="sr-only sm:not-sr-only">
                                                                {t(
                                                                    'common.download',
                                                                )}
                                                            </span>
                                                        </a>
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </Fragment>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}
            </div>
        </>
    );
}
