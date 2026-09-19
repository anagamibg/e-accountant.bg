import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    FileImage,
    FileSpreadsheet,
    FileText,
    Upload,
    X,
} from 'lucide-react';
import { useRef, useState, type DragEvent } from 'react';
import { PageHeader } from '@/components/dashboard/page-header';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { formatFileSize, formatMonthName } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { DOCUMENT_TONE, toneOf } from '@/lib/tone';
import { cn } from '@/lib/utils';
import type { CompanyDetail, DocumentType, PeriodSelection } from '@/types';

type Props = {
    company: CompanyDetail;
    period: PeriodSelection;
    types: { value: DocumentType; label: string }[];
    limits: {
        max_files: number;
        max_size_kb: number;
        max_total_kb: number;
        extensions: string[];
    };
    defaults: { year: number; month: number };
    years: number[];
    links: { store: string; back: string };
};

/**
 * Filing documents, on a screen of its own.
 *
 * The folder is for reading and this is for writing. A form standing open
 * above the folders asked everyone who came to look at one file to first
 * scroll past something they had not asked for.
 */
export default function DocumentUpload({
    company,
    types,
    limits,
    defaults,
    years,
    links,
}: Props) {
    const { t, locale } = useTrans();
    const inputRef = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);

    const form = useForm<{
        files: File[];
        type: DocumentType;
        year: number;
        month: number;
        note: string;
    }>({
        files: [],
        type: types[0]?.value ?? 'invoice',
        year: defaults.year,
        month: defaults.month,
        note: '',
    });

    const accept = limits.extensions
        .map((extension) => `.${extension}`)
        .join(',');
    const chosen = form.data.files;
    const totalBytes = chosen.reduce((sum, file) => sum + file.size, 0);
    const tone = toneOf(DOCUMENT_TONE[form.data.type]);

    // The browser has to stop an oversized batch: PHP rejects a request over
    // post_max_size before the application sees it, and what comes back then
    // is an empty form and no explanation.
    const tooLarge = totalBytes > limits.max_total_kb * 1024;

    const addFiles = (list: FileList | null) => {
        if (!list) {
            return;
        }

        form.setData(
            'files',
            [...chosen, ...Array.from(list)].slice(0, limits.max_files),
        );
    };

    const submit = () => {
        router.post(
            links.store,
            // How many files were chosen travels with them: PHP truncates the
            // batch to max_file_uploads before the application sees it, and
            // the count is the only way the server can tell that it did.
            { ...form.data, file_count: chosen.length } as never,
            {
                forceFormData: true,
                onStart: () => form.clearErrors(),
                onError: (errors) => form.setError(errors as never),
            },
        );
    };

    const monthName = (month: number) =>
        formatMonthName(
            `${form.data.year}-${String(month).padStart(2, '0')}`,
            locale,
        );

    return (
        <>
            <Head title={`${t('documents.upload_title')} — ${company.name}`} />

            <div className="mx-auto max-w-3xl space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('documents.upload_title')}
                    subtitle={t('documents.upload_subtitle')}
                    actions={
                        <Button asChild variant="outline" size="sm">
                            <Link href={links.back}>
                                <ArrowLeft className="size-4" />
                                {t('documents.back_to_folder')}
                            </Link>
                        </Button>
                    }
                />

                <Card className="gap-5 p-5">
                    <div
                        onDragOver={(event: DragEvent<HTMLDivElement>) => {
                            event.preventDefault();
                            setDragging(true);
                        }}
                        onDragLeave={() => setDragging(false)}
                        onDrop={(event: DragEvent<HTMLDivElement>) => {
                            event.preventDefault();
                            setDragging(false);
                            addFiles(event.dataTransfer.files);
                        }}
                        onClick={() => inputRef.current?.click()}
                        className={cn(
                            'flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 border-dashed px-6 py-10 text-center transition-colors',
                            dragging
                                ? 'border-primary bg-primary/5'
                                : 'border-border hover:border-primary/50 hover:bg-primary/[0.03]',
                        )}
                    >
                        {/* In the colour of what is being filed, so the
                            choice made below is visible where the files are
                            dropped. */}
                        <div
                            className={cn(
                                'flex size-12 items-center justify-center rounded-full border transition-colors',
                                tone.badge,
                            )}
                        >
                            <Upload className="size-5" />
                        </div>
                        <p className="text-sm font-medium">
                            {t('documents.choose_files')}
                        </p>
                        <p className="text-muted-foreground text-xs text-balance">
                            {t('documents.upload_hint', {
                                count: limits.max_files,
                            })}
                        </p>
                        <p className="text-muted-foreground text-xs">
                            {limits.extensions.join(', ').toUpperCase()} ·{' '}
                            {formatFileSize(limits.max_size_kb * 1024, locale)}
                        </p>

                        <input
                            ref={inputRef}
                            type="file"
                            multiple
                            accept={accept}
                            className="hidden"
                            onChange={(event) => addFiles(event.target.files)}
                        />
                    </div>

                    {chosen.length > 0 && (
                        <ul className="space-y-2">
                            {chosen.map((file, index) => (
                                <li
                                    key={`${file.name}-${index}`}
                                    className="bg-muted/40 flex items-center gap-3 rounded-md px-3 py-2"
                                >
                                    {/* In the colour they will be filed
                                        under, so the type chosen below is
                                        visible on the files themselves. */}
                                    <FileIcon
                                        filename={file.name}
                                        className={tone.icon}
                                    />
                                    <span className="min-w-0 flex-1 truncate text-sm">
                                        {file.name}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {formatFileSize(file.size, locale)}
                                    </span>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="size-7"
                                        onClick={(event) => {
                                            event.stopPropagation();
                                            form.setData(
                                                'files',
                                                chosen.filter(
                                                    (_, position) =>
                                                        position !== index,
                                                ),
                                            );
                                        }}
                                    >
                                        <X className="size-4" />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}

                    <InputError message={form.errors.files} />
                    {tooLarge && (
                        <p className="text-destructive text-sm">
                            {t('documents.too_large', {
                                size: formatFileSize(
                                    limits.max_total_kb * 1024,
                                    locale,
                                ),
                            })}
                        </p>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label>{t('documents.type')}</Label>
                            <Select
                                value={form.data.type}
                                onValueChange={(value) =>
                                    form.setData('type', value as DocumentType)
                                }
                            >
                                <SelectTrigger className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {types.map((type) => (
                                        <SelectItem
                                            key={type.value}
                                            value={type.value}
                                        >
                                            <span className="flex items-center gap-2">
                                                <span
                                                    className={cn(
                                                        'size-2 rounded-full bg-current',
                                                        toneOf(
                                                            DOCUMENT_TONE[
                                                                type.value
                                                            ],
                                                        ).icon,
                                                    )}
                                                />
                                                {type.label}
                                            </span>
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={form.errors.type} />
                        </div>

                        <div className="grid gap-2">
                            <Label>{t('documents.month')}</Label>
                            <div className="flex gap-2">
                                <Select
                                    value={String(form.data.month)}
                                    onValueChange={(value) =>
                                        form.setData('month', Number(value))
                                    }
                                >
                                    <SelectTrigger className="flex-1">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Array.from(
                                            { length: 12 },
                                            (_, index) => (
                                                <SelectItem
                                                    key={index + 1}
                                                    value={String(index + 1)}
                                                >
                                                    {monthName(index + 1)}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>

                                <Select
                                    value={String(form.data.year)}
                                    onValueChange={(value) =>
                                        form.setData('year', Number(value))
                                    }
                                >
                                    <SelectTrigger className="w-28">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {years.map((year) => (
                                            <SelectItem
                                                key={year}
                                                value={String(year)}
                                            >
                                                {year}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <InputError
                                message={form.errors.month ?? form.errors.year}
                            />
                        </div>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="note">
                            {t('documents.note')}{' '}
                            <span className="text-muted-foreground font-normal">
                                ({t('common.optional')})
                            </span>
                        </Label>
                        <Textarea
                            id="note"
                            rows={2}
                            value={form.data.note}
                            placeholder={t('documents.note_placeholder')}
                            onChange={(event) =>
                                form.setData('note', event.target.value)
                            }
                        />
                        <InputError message={form.errors.note} />
                    </div>

                    <div className="flex items-center justify-between gap-3">
                        <p className="text-muted-foreground text-xs">
                            {chosen.length > 0 &&
                                `${chosen.length} · ${formatFileSize(totalBytes, locale)}`}
                        </p>
                        <Button
                            onClick={submit}
                            disabled={
                                form.processing ||
                                chosen.length === 0 ||
                                tooLarge
                            }
                        >
                            {form.processing && <Spinner />}
                            {t('documents.send')}
                        </Button>
                    </div>
                </Card>
            </div>
        </>
    );
}

/** The file's format, drawn in the colour of what it is being filed as. */
function FileIcon({
    filename,
    className,
}: {
    filename: string;
    className: string;
}) {
    const extension = filename.split('.').pop()?.toLowerCase() ?? '';
    const classes = cn('size-4 shrink-0 transition-colors', className);

    if (['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'].includes(extension)) {
        return <FileImage className={classes} />;
    }

    if (['xls', 'xlsx', 'ods', 'csv'].includes(extension)) {
        return <FileSpreadsheet className={classes} />;
    }

    return <FileText className={classes} />;
}
