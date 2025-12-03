import { Form, Head } from '@inertiajs/react';
import { useRef } from 'react';
import InputError from '@/components/input-error';
import ManageTwoFactor from '@/components/manage-two-factor';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/lib/i18n';
import type { Props as ManageTwoFactorProps } from '@/components/manage-two-factor';

// oxfmt-ignore
type Props = {
    passwordRules: string;
    links: { update: string };
} &
    ManageTwoFactorProps;

/**
 * The password and the second factor, on one screen and behind no extra door.
 *
 * Changing the password asks for the current one, which is the check that
 * actually protects it.
 */
export default function Security(props: Props) {
    const { t } = useTrans();
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    return (
        <>
            <Head title={t('settings.security_title')} />

            <Card className="gap-5 py-5">
                <CardHeader className="px-5">
                    <CardTitle className="text-sm font-semibold">
                        {t('settings.password_title')}
                    </CardTitle>
                    <p className="text-muted-foreground text-sm">
                        {t('settings.password_subtitle')}
                    </p>
                </CardHeader>

                <CardContent className="px-5">
                    <Form
                        action={props.links.update}
                        method="put"
                        options={{ preserveScroll: true }}
                        resetOnError={[
                            'password',
                            'password_confirmation',
                            'current_password',
                        ]}
                        resetOnSuccess
                        onError={(errors) => {
                            if (errors.password) {
                                passwordInput.current?.focus();
                            }

                            if (errors.current_password) {
                                currentPasswordInput.current?.focus();
                            }
                        }}
                        className="space-y-5"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="current_password">
                                        {t('settings.current_password')}
                                    </Label>
                                    <PasswordInput
                                        id="current_password"
                                        ref={currentPasswordInput}
                                        name="current_password"
                                        autoComplete="current-password"
                                    />
                                    <InputError
                                        message={errors.current_password}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password">
                                        {t('settings.new_password')}
                                    </Label>
                                    <PasswordInput
                                        id="password"
                                        ref={passwordInput}
                                        name="password"
                                        autoComplete="new-password"
                                        passwordrules={props.passwordRules}
                                    />
                                    <InputError message={errors.password} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="password_confirmation">
                                        {t('settings.confirm_password')}
                                    </Label>
                                    <PasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        autoComplete="new-password"
                                        passwordrules={props.passwordRules}
                                    />
                                    <InputError
                                        message={errors.password_confirmation}
                                    />
                                </div>

                                <Button
                                    disabled={processing}
                                    data-test="update-password-button"
                                >
                                    {t('common.save')}
                                </Button>
                            </>
                        )}
                    </Form>
                </CardContent>
            </Card>

            <ManageTwoFactor
                canManageTwoFactor={props.canManageTwoFactor}
                requiresConfirmation={props.requiresConfirmation}
                twoFactorEnabled={props.twoFactorEnabled}
                twoFactorRequired={props.twoFactorRequired}
            />
        </>
    );
}
