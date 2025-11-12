import { Form } from '@inertiajs/react';
import { ShieldAlert, ShieldCheck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import { useTrans } from '@/lib/i18n';
import { toneOf } from '@/lib/tone';
import { disable, enable } from '@/routes/two-factor';

export type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    /** The firm has made the second factor a condition of working here. */
    twoFactorRequired?: boolean;
};

export default function ManageTwoFactor(props: Props) {
    const { t } = useTrans();
    const requiresConfirmation = props.requiresConfirmation ?? false;
    const twoFactorEnabled = props.twoFactorEnabled ?? false;
    const owed = (props.twoFactorRequired ?? false) && !twoFactorEnabled;

    const {
        qrCodeSvg,
        hasSetupData,
        manualSetupKey,
        clearSetupData,
        clearTwoFactorAuthData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        needsPasswordConfirmation,
        errors,
    } = useTwoFactorAuth();
    const [showSetupModal, setShowSetupModal] = useState<boolean>(false);
    const prevTwoFactorEnabled = useRef(twoFactorEnabled);

    useEffect(() => {
        if (prevTwoFactorEnabled.current && !twoFactorEnabled) {
            clearTwoFactorAuthData();
        }

        prevTwoFactorEnabled.current = twoFactorEnabled;
    }, [twoFactorEnabled, clearTwoFactorAuthData]);

    if (!(props.canManageTwoFactor ?? false)) {
        return null;
    }

    return (
        <Card className="gap-5 py-5">
            <CardHeader className="px-5">
                <div className="flex flex-wrap items-center gap-2">
                    <CardTitle className="text-sm font-semibold">
                        {t('settings.two_factor_title')}
                    </CardTitle>
                    {/* Green means it is on, the same green the portal uses
                        everywhere else for "this is live". */}
                    <Badge
                        variant="outline"
                        className={
                            toneOf(twoFactorEnabled ? 'positive' : 'plain')
                                .badge
                        }
                    >
                        {twoFactorEnabled
                            ? t('settings.two_factor_state_on')
                            : t('settings.two_factor_state_off')}
                    </Badge>
                </div>
                <p className="text-muted-foreground text-sm">
                    {twoFactorEnabled
                        ? t('settings.two_factor_on')
                        : t('settings.two_factor_off')}
                </p>
            </CardHeader>

            <CardContent className="space-y-5 px-5">
                {/* Why the rest of the portal is out of reach, said where
                    the thing that opens it again is. */}
                {owed && (
                    <Alert>
                        <ShieldAlert />
                        <AlertDescription>
                            {t('settings.two_factor_required')}
                        </AlertDescription>
                    </Alert>
                )}

                {twoFactorEnabled ? (
                    <>
                        <Form {...disable.form()}>
                            {({ processing }) => (
                                <Button
                                    variant="outline"
                                    type="submit"
                                    disabled={processing}
                                >
                                    {t('settings.two_factor_disable')}
                                </Button>
                            )}
                        </Form>

                        <TwoFactorRecoveryCodes
                            recoveryCodesList={recoveryCodesList}
                            fetchRecoveryCodes={fetchRecoveryCodes}
                            needsPasswordConfirmation={
                                needsPasswordConfirmation
                            }
                            errors={errors}
                        />
                    </>
                ) : hasSetupData ? (
                    <Button onClick={() => setShowSetupModal(true)}>
                        <ShieldCheck className="size-4" />
                        {t('settings.two_factor_continue')}
                    </Button>
                ) : (
                    <Form
                        {...enable.form()}
                        onSuccess={() => setShowSetupModal(true)}
                    >
                        {({ processing }) => (
                            <Button type="submit" disabled={processing}>
                                <ShieldCheck className="size-4" />
                                {t('settings.two_factor_enable')}
                            </Button>
                        )}
                    </Form>
                )}
            </CardContent>

            <TwoFactorSetupModal
                isOpen={showSetupModal}
                onClose={() => setShowSetupModal(false)}
                requiresConfirmation={requiresConfirmation}
                twoFactorEnabled={twoFactorEnabled}
                qrCodeSvg={qrCodeSvg}
                manualSetupKey={manualSetupKey}
                clearSetupData={clearSetupData}
                fetchSetupData={fetchSetupData}
                errors={errors}
            />
        </Card>
    );
}
