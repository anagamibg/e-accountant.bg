import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ChevronRight,
    Download,
    FileImage,
    FileSpreadsheet,
    FileText,
    Folder,
    FolderArchive,
    FolderOpen,
    Trash2,
    Upload,
} from 'lucide-react';
import { useMemo } from 'react';
import { ConfirmDeleteDialog } from '@/components/confirm-delete-dialog';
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
import { formatDateTime, formatFileSize, formatMonthName } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { DOCUMENT_TONE, toneOf, type Tone } from '@/lib/tone';
import { cn } from '@/lib/utils';
import type {
    CompanyDetail,
    DocumentRecord,
    DocumentType,
    PeriodSelection,
} from '@/types';

type FolderEntry = {
    year: number;
    /** Null for a year, which holds months rather than documents. */
    month: number | null;
    files: number;
    bytes: number;
    /** What is inside, most of it first. */
    mix: { type: DocumentType; label: string; count: number }[];
    url: string;
    archive_url: string;
};

type Props = {
    company: CompanyDetail;
    period: PeriodSelection;
    open: { year: number | null; month: number | null };
    folders: FolderEntry[];
    documents: DocumentRecord[];
    total: { files: number; bytes: number };
    can: { upload: boolean };
    links: {
        archive: string;
        root: string;
        year: string | null;
        upload: string;
    };
};

/**
 * The customer's own documents, kept as folders: a year, then a month, then
 * the paperwork.
 *
 * Reading only. Filing something is a screen of its own, one click away,
 * because most visits here are to find a file rather than to add one.
 */
export default function Documents({
    company,
    open,
    folders,
    documents,
    total,
    can,
    links,
}: Props) {
    const { t, locale } = useTrans();
    const { auth } = usePage().props;

    /** The archive button follows the folder on screen. */
    const archive = useMemo(() => {
        if (open.month !== null) {
            return {
                href: `${links.archive}?year=${open.year}&month=${open.month}`,
                label: t('documents.download_month'),
            };
        }

        if (open.year !== null) {
            return {
                href: `${links.archive}?year=${open.year}`,
                label: t('documents.download_year', { year: open.year }),
            };
        }

        return { href: links.archive, label: t('documents.download_all') };
    }, [links.archive, open.month, open.year, t]);

    const monthName = (year: number, month: number) =>
        formatMonthName(`${year}-${String(month).padStart(2, '0')}`, locale);

    const hasSomethingHere = folders.length > 0 || documents.length > 0;

    // The folder is the customer's, and the copy says so — but an accountant
    // reads the same screen, and telling them their accountant will see the
    // files is telling them about themselves.
    const isCustomer = auth.user?.role === 'client';

    const uploadButton = (
        <Button asChild>
            <Link href={links.upload}>
                <Upload className="size-4" />
                {t('documents.upload_cta')}
            </Link>
        </Button>
    );

    return (
        <>
            <Head title={`${t('documents.title')} — ${company.name}`} />

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('documents.title')}
                    subtitle={
                        isCustomer
                            ? t('documents.subtitle')
                            : t('documents.subtitle_staff')
                    }
                    actions={
                        <>
                            {hasSomethingHere && (
                                <Button asChild variant="outline" size="sm">
                                    <a href={archive.href}>
                                        <FolderArchive className="size-4" />
                                        {archive.label}
                                    </a>
                                </Button>
                            )}
                            {can.upload && uploadButton}
                        </>
                    }
                />

                {/* Where in the folders the reader is. Shown only once they
                    have gone into one: at the top there is nowhere to go up
                    to, and a trail of one step is noise. */}
                {open.year !== null && (
                    <nav className="text-muted-foreground flex items-center gap-1 text-sm">
                        <Link
                            href={links.root}
                            className="hover:text-foreground hover:underline"
                        >
                            {t('documents.all')}
                        </Link>
                        <ChevronRight className="size-3.5 shrink-0" />
                        {open.month === null ? (
                            <span className="text-foreground font-medium">
                                {open.year}
                            </span>
                        ) : (
                            <>
                                <Link
                                    href={links.year ?? links.root}
                                    className="hover:text-foreground hover:underline"
                                >
                                    {open.year}
                                </Link>
                                <ChevronRight className="size-3.5 shrink-0" />
                                <span className="text-foreground font-medium capitalize">
                                    {monthName(open.year, open.month)}
                                </span>
                            </>
                        )}
                    </nav>
                )}

                {folders.length > 0 && (
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {folders.map((folder) => (
                            <Card
                                key={`${folder.year}-${folder.month ?? 'all'}`}
                                className="flex-row items-center gap-1 p-2"
                            >
                                <Link
                                    href={folder.url}
                                    className="hover:bg-muted/50 flex min-w-0 flex-1 items-center gap-3 rounded-md p-2 transition-colors"
                                >
                                    <span className="bg-primary/10 text-primary flex size-9 shrink-0 items-center justify-center rounded-md">
                                        <Folder className="size-4.5" />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate font-medium capitalize">
                                            {folder.month === null
                                                ? folder.year
                                                : monthName(
                                                      folder.year,
                                                      folder.month,
                                                  )}
                                        </span>
                                        <span className="text-muted-foreground block text-xs">
                                            {t('documents.count', {
                                                count: folder.files,
                                            })}
                                            {' · '}
                                            {formatFileSize(
                                                folder.bytes,
                                                locale,
                                            )}
                                        </span>
                                        {/* What is inside, before it is
                                            opened: the same colours the
                                            rows are drawn in. */}
                                        <span className="mt-1.5 flex items-center gap-1">
                                            {folder.mix.map((part) => (
                                                <span
                                                    key={part.type}
                                                    title={`${part.label}: ${part.count}`}
                                                    className={cn(
                                                        'size-1.5 rounded-full bg-current',
                                                        toneOf(
                                                            DOCUMENT_TONE[
                                                                part.type
                                                            ],
                                                        ).icon,
                                                    )}
                                                />
                                            ))}
                                        </span>
                                    </span>
                                    <ChevronRight className="text-muted-foreground size-4 shrink-0" />
                                </Link>

                                <Button
                                    asChild
                                    variant="ghost"
                                    size="icon"
                                    className="text-muted-foreground hover:text-foreground size-9 shrink-0"
                                >
                                    <a
                                        href={folder.archive_url}
                                        title={t('documents.download_folder')}
                                    >
                                        <FolderArchive className="size-4" />
                                        <span className="sr-only">
                                            {t('documents.download_folder')}
                                        </span>
                                    </a>
                                </Button>
                            </Card>
                        ))}
                    </div>
                )}

                {documents.length > 0 && (
                    <Card className="gap-0 overflow-hidden py-0">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-full max-w-0 min-w-52">
                                        {t('common.name')}
                                    </TableHead>
                                    <TableHead>{t('documents.type')}</TableHead>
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
                                {documents.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell className="w-full max-w-0">
                                            <span className="flex items-start gap-2">
                                                <FileIcon
                                                    filename={
                                                        item.original_filename
                                                    }
                                                    tone={
                                                        DOCUMENT_TONE[item.type]
                                                    }
                                                />
                                                <span className="min-w-0">
                                                    <span
                                                        className="block truncate font-medium"
                                                        title={
                                                            item.original_filename
                                                        }
                                                    >
                                                        {item.original_filename}
                                                    </span>
                                                    <span className="text-muted-foreground block text-xs">
                                                        {formatFileSize(
                                                            item.file_size,
                                                            locale,
                                                        )}
                                                    </span>
                                                    {item.note && (
                                                        <span className="mt-1 block text-xs italic">
                                                            {item.note}
                                                        </span>
                                                    )}
                                                </span>
                                            </span>
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant="outline"
                                                className={
                                                    toneOf(
                                                        DOCUMENT_TONE[
                                                            item.type
                                                        ],
                                                    ).badge
                                                }
                                            >
                                                {item.type_label}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="text-muted-foreground text-xs">
                                            {item.uploader ?? '—'}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground text-xs whitespace-nowrap">
                                            {formatDateTime(
                                                item.created_at,
                                                locale,
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap">
                                            <Button
                                                asChild
                                                variant="ghost"
                                                size="sm"
                                            >
                                                <a href={item.download_url}>
                                                    <Download className="size-4" />
                                                    <span className="sr-only sm:not-sr-only">
                                                        {t('common.download')}
                                                    </span>
                                                </a>
                                            </Button>

                                            {item.delete_url && (
                                                <ConfirmDeleteDialog
                                                    trigger={
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            className="text-muted-foreground hover:text-destructive size-8"
                                                        >
                                                            <Trash2 className="size-4" />
                                                        </Button>
                                                    }
                                                    title={t(
                                                        'documents.delete_title',
                                                    )}
                                                    description={t(
                                                        'documents.delete_confirm',
                                                        {
                                                            name: item.original_filename,
                                                        },
                                                    )}
                                                    onConfirm={() =>
                                                        router.delete(
                                                            item.delete_url as string,
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                />
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}

                {!hasSomethingHere &&
                    (total.files === 0 ? (
                        <EmptyState
                            icon={FolderOpen}
                            title={t('documents.empty')}
                            description={
                                isCustomer
                                    ? t('documents.empty_body')
                                    : t('documents.empty_body_staff')
                            }
                            action={can.upload ? uploadButton : undefined}
                        />
                    ) : (
                        <EmptyState
                            icon={FolderOpen}
                            title={t('documents.folder_empty')}
                            action={
                                <Button asChild variant="outline" size="sm">
                                    <Link href={links.root}>
                                        {t('documents.all')}
                                    </Link>
                                </Button>
                            }
                        />
                    ))}
            </div>
        </>
    );
}

/**
 * A scan, a photo and a spreadsheet do not look alike in a list of names.
 *
 * The shape is the file's format and the colour is what the document is, so
 * the two never have to compete for the same glyph.
 */
function FileIcon({ filename, tone }: { filename: string; tone: Tone }) {
    const extension = filename.split('.').pop()?.toLowerCase() ?? '';
    const className = cn('mt-0.5 size-4 shrink-0', toneOf(tone).icon);

    if (['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'].includes(extension)) {
        return <FileImage className={className} />;
    }

    if (['xls', 'xlsx', 'ods', 'csv'].includes(extension)) {
        return <FileSpreadsheet className={className} />;
    }

    return <FileText className={className} />;
}
