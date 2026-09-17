import { Head, Link, router, useForm } from '@inertiajs/react';
import { FileSpreadsheet, Upload, X } from 'lucide-react';
import { useRef, useState, type DragEvent } from 'react';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/dashboard/page-header';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { companyIdentity } from '@/lib/company';
import { formatFileSize, formatMonthName } from '@/lib/format';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type Props = {
    company: { id: number; name: string; eik: string };
    limits: {
        max_files: number;
        max_size_kb: number;
        extensions: string[];
    };
    defaults: { year: number; month: number };
    years: number[];
    links: { store: string; company: string };
};

/**
 * Upload step: pick the files and say which month they report on.
 *
 * Nothing is published here — the next screen shows what the portal read and
 * asks for confirmation.
 */
export default function UploadPage({
    company,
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
        year: number;
        month: number;
        notify: boolean;
    }>({
        files: [],
        year: defaults.year,
        month: defaults.month,
        notify: true,
    });

    const accept = limits.extensions.map((ext) => `.${ext}`).join(',');

    const addFiles = (list: FileList | null) => {
        if (!list) {
            return;
        }

        const next = [...form.data.files, ...Array.from(list)].slice(
            0,
            limits.max_files,
        );

        form.setData('files', next);
    };

    const removeFile = (index: number) => {
        form.setData(
            'files',
            form.data.files.filter((_, position) => position !== index),
        );
    };

    const onDrop = (event: DragEvent<HTMLDivElement>) => {
        event.preventDefault();
        setDragging(false);
        addFiles(event.dataTransfer.files);
    };

    const submit = () => {
        router.post(links.store, form.data as never, {
            forceFormData: true,
            onError: (errors) => form.setError(errors as never),
            onStart: () => form.clearErrors(),
        });
    };

    return (
        <>
            <Head title={t('imports.upload_title')} />

            <div className="mx-auto max-w-3xl space-y-6 p-4 md:p-6">
                <PageHeader
                    title={t('imports.upload_title')}
                    subtitle={
                        <Link
                            href={links.company}
                            className="hover:text-foreground hover:underline"
                        >
                            {company.name} · {companyIdentity(company, t)}
                        </Link>
                    }
                />

                <Card className="gap-5 p-5">
                    <div
                        onDragOver={(event) => {
                            event.preventDefault();
                            setDragging(true);
                        }}
                        onDragLeave={() => setDragging(false)}
                        onDrop={onDrop}
                        onClick={() => inputRef.current?.click()}
                        className={cn(
                            'flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 border-dashed px-6 py-10 text-center transition-colors',
                            dragging
                                ? 'border-primary bg-primary/5'
                                : 'border-border hover:border-primary/50',
                        )}
                    >
                        <div className="bg-primary/10 text-primary flex size-11 items-center justify-center rounded-full">
                            <Upload className="size-5" />
                        </div>
                        <p className="text-sm font-medium">
                            {t('imports.choose_files')}
                        </p>
                        <p className="text-muted-foreground text-xs text-balance">
                            {t('imports.upload_hint', {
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

                    {form.data.files.length > 0 && (
                        <ul className="space-y-2">
                            {form.data.files.map((file, index) => (
                                <li
                                    key={`${file.name}-${index}`}
                                    className="bg-muted/40 flex items-center gap-3 rounded-md px-3 py-2"
                                >
                                    <FileSpreadsheet className="text-muted-foreground size-4 shrink-0" />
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
                                            removeFile(index);
                                        }}
                                    >
                                        <X className="size-4" />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}

                    <InputError message={form.errors.files} />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label>{t('imports.reporting_month')}</Label>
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
                                                    {formatMonthName(
                                                        `2026-${String(index + 1).padStart(2, '0')}`,
                                                        locale,
                                                    )}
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

                        <div className="flex items-end">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.notify}
                                    onCheckedChange={(checked) =>
                                        form.setData('notify', checked === true)
                                    }
                                />
                                {t('imports.notify_client')}
                            </label>
                        </div>
                    </div>

                    <div className="flex justify-end">
                        <Button
                            onClick={submit}
                            disabled={
                                form.processing || form.data.files.length === 0
                            }
                        >
                            {form.processing && <Spinner />}
                            {t('common.next')}
                        </Button>
                    </div>
                </Card>
            </div>
        </>
    );
}
