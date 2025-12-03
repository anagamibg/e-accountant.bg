import { Form, Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/lib/i18n';
import { update as updateLocale } from '@/routes/locale';
import { send } from '@/routes/verification';

export default function Profile({
    mustVerifyEmail,
    status,
    links,
}: {
    mustVerifyEmail: boolean;
    status?: string;
    links: { update: string };
}) {
    const { auth, locale, locales } = usePage().props;
    const { t } = useTrans();
    const user = auth.user;
    const [email, setEmail] = useState(user?.email ?? '');

    if (!user) {
        return null;
    }

    const emailChanged = email.trim() !== user.email;

    return (
        <>
            <Head title={t('settings.profile_title')} />

            <Card className="gap-5 py-5">
                <CardHeader className="px-5">
                    <CardTitle className="text-sm font-semibold">
                        {t('settings.profile_title')}
                    </CardTitle>
                    <p className="text-muted-foreground text-sm">
                        {t('settings.profile_subtitle')}
                    </p>
                </CardHeader>

                <CardContent className="space-y-6 px-5">
                    <Form
                        action={links.update}
                        method="patch"
                        options={{ preserveScroll: true }}
                        resetOnError={['current_password']}
                        resetOnSuccess={['current_password']}
                        className="space-y-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="name">
                                        {t('common.name')}
                                    </Label>
                                    <Input
                                        id="name"
                                        defaultValue={user.name}
                                        name="name"
                                        required
                                        autoComplete="name"
                                    />
                                    <InputError message={errors.name} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="email">
                                        {t('auth.email')}
                                    </Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        value={email}
                                        onChange={(event) =>
                                            setEmail(event.target.value)
                                        }
                                        name="email"
                                        required
                                        autoComplete="username"
                                    />
                                    <InputError message={errors.email} />
                                </div>

                                {(emailChanged || errors.current_password) && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="current_password">
                                            {t('settings.current_password')}
                                        </Label>
                                        <PasswordInput
                                            id="current_password"
                                            name="current_password"
                                            required
                                            autoComplete="current-password"
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            {t(
                                                'settings.email_change_password_hint',
                                            )}
                                        </p>
                                        <InputError
                                            message={errors.current_password}
                                        />
                                    </div>
                                )}

                                {mustVerifyEmail &&
                                    user.email_verified_at === null && (
                                        <div className="text-sm">
                                            <p className="text-muted-foreground">
                                                {t('auth.verify_subtitle')}{' '}
                                                <Link
                                                    href={send()}
                                                    as="button"
                                                    className="text-foreground underline underline-offset-4"
                                                >
                                                    {t(
                                                        'auth.resend_verification',
                                                    )}
                                                </Link>
                                            </p>

                                            {status ===
                                                'verification-link-sent' && (
                                                <p className="text-positive mt-2 font-medium">
                                                    {t('auth.verify_sent')}
                                                </p>
                                            )}
                                        </div>
                                    )}

                                <Button
                                    disabled={processing}
                                    data-test="update-profile-button"
                                >
                                    {t('common.save')}
                                </Button>
                            </>
                        )}
                    </Form>

                    <div className="grid max-w-xs gap-2 border-t pt-5">
                        <Label htmlFor="locale">{t('common.language')}</Label>
                        <Select
                            value={locale}
                            onValueChange={(value) =>
                                router.post(
                                    updateLocale().url,
                                    { locale: value },
                                    {
                                        preserveScroll: true,
                                        preserveState: false,
                                    },
                                )
                            }
                        >
                            <SelectTrigger id="locale">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {Object.entries(locales).map(
                                    ([code, label]) => (
                                        <SelectItem key={code} value={code}>
                                            {label}
                                        </SelectItem>
                                    ),
                                )}
                            </SelectContent>
                        </Select>
                    </div>
                </CardContent>
            </Card>
        </>
    );
}
