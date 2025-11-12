import { Form, Link } from '@inertiajs/react';
import { Eye, EyeOff, LockKeyhole, RefreshCw } from 'lucide-react';
import { useCallback, useRef, useState } from 'react';
import AlertError from '@/components/alert-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTrans } from '@/lib/i18n';
import { confirm } from '@/routes/password';
import { regenerateRecoveryCodes } from '@/routes/two-factor';

type Props = {
    recoveryCodesList: string[];
    fetchRecoveryCodes: () => Promise<void>;
    needsPasswordConfirmation: boolean;
    errors: string[];
};

export default function TwoFactorRecoveryCodes({
    recoveryCodesList,
    fetchRecoveryCodes,
    needsPasswordConfirmation,
    errors,
}: Props) {
    const { t } = useTrans();
    const [codesAreVisible, setCodesAreVisible] = useState<boolean>(false);
    const codesSectionRef = useRef<HTMLDivElement | null>(null);
    const canRegenerateCodes = recoveryCodesList.length > 0 && codesAreVisible;

    const toggleCodesVisibility = useCallback(async () => {
        if (!codesAreVisible) {
            setCodesAreVisible(true);

            if (!recoveryCodesList.length) {
                await fetchRecoveryCodes();
            }

            setTimeout(() => {
                codesSectionRef.current?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'nearest',
                });
            });

            return;
        }

        setCodesAreVisible(false);
    }, [codesAreVisible, recoveryCodesList.length, fetchRecoveryCodes]);

    const RecoveryCodeIconComponent = codesAreVisible ? EyeOff : Eye;

    return (
        <Card className="bg-muted/40 gap-4 py-4 shadow-none">
            <CardHeader className="px-4">
                <CardTitle className="flex items-center gap-2 text-sm font-semibold">
                    <LockKeyhole className="size-4" aria-hidden="true" />
                    {t('settings.recovery_title')}
                </CardTitle>
                <CardDescription>
                    {t('settings.recovery_subtitle')}
                </CardDescription>
            </CardHeader>
            <CardContent className="px-4">
                {needsPasswordConfirmation ? (
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <p className="text-muted-foreground text-sm">
                            {t('settings.recovery_locked')}
                        </p>
                        <Button asChild variant="outline" className="w-fit">
                            <Link href={confirm().url}>
                                <LockKeyhole className="size-4" />
                                {t('settings.recovery_unlock')}
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <>
                        <div className="flex flex-col gap-3 select-none sm:flex-row sm:items-center sm:justify-between">
                            <Button
                                onClick={toggleCodesVisibility}
                                variant="outline"
                                className="w-fit"
                                aria-expanded={codesAreVisible}
                                aria-controls="recovery-codes-section"
                            >
                                <RecoveryCodeIconComponent
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                {codesAreVisible
                                    ? t('settings.recovery_hide')
                                    : t('settings.recovery_show')}
                            </Button>

                            {canRegenerateCodes && (
                                <Form
                                    {...regenerateRecoveryCodes.form()}
                                    options={{ preserveScroll: true }}
                                    onSuccess={fetchRecoveryCodes}
                                >
                                    {({ processing }) => (
                                        <Button
                                            variant="secondary"
                                            type="submit"
                                            disabled={processing}
                                            aria-describedby="regenerate-warning"
                                        >
                                            <RefreshCw className="size-4" />
                                            {t('settings.recovery_regenerate')}
                                        </Button>
                                    )}
                                </Form>
                            )}
                        </div>
                        {codesAreVisible && (
                            <div
                                id="recovery-codes-section"
                                className="relative overflow-hidden"
                            >
                                <div className="mt-3 space-y-3">
                                    {errors?.length ? (
                                        <AlertError errors={errors} />
                                    ) : (
                                        <>
                                            <div
                                                ref={codesSectionRef}
                                                className="bg-muted grid gap-1 rounded-lg p-4 font-mono text-sm"
                                                role="list"
                                                aria-label={t(
                                                    'settings.recovery_title',
                                                )}
                                            >
                                                {recoveryCodesList.length ? (
                                                    recoveryCodesList.map(
                                                        (code, index) => (
                                                            <div
                                                                key={index}
                                                                role="listitem"
                                                                className="select-text"
                                                            >
                                                                {code}
                                                            </div>
                                                        ),
                                                    )
                                                ) : (
                                                    <div
                                                        className="space-y-2"
                                                        aria-label={t(
                                                            'settings.recovery_loading',
                                                        )}
                                                    >
                                                        {Array.from(
                                                            { length: 8 },
                                                            (_, index) => (
                                                                <div
                                                                    key={index}
                                                                    className="bg-muted-foreground/20 h-4 animate-pulse rounded"
                                                                    aria-hidden="true"
                                                                />
                                                            ),
                                                        )}
                                                    </div>
                                                )}
                                            </div>

                                            <div className="text-muted-foreground text-xs select-none">
                                                <p id="regenerate-warning">
                                                    {t(
                                                        'settings.recovery_used_once',
                                                        {
                                                            action: t(
                                                                'settings.recovery_regenerate',
                                                            ),
                                                        },
                                                    )}
                                                </p>
                                            </div>
                                        </>
                                    )}
                                </div>
                            </div>
                        )}
                    </>
                )}
            </CardContent>
        </Card>
    );
}
