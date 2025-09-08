import AuthLayoutTemplate from '@/layouts/auth/auth-simple-layout';
import { useTrans } from '@/lib/i18n';

/**
 * Pages declare their heading as translation keys so the sign-in screens
 * follow the language switcher.
 */
export default function AuthLayout({
    titleKey,
    descriptionKey,
    title = '',
    description = '',
    children,
}: {
    titleKey?: string;
    descriptionKey?: string;
    title?: string;
    description?: string;
    children: React.ReactNode;
}) {
    const { t } = useTrans();

    return (
        <AuthLayoutTemplate
            title={titleKey ? t(titleKey) : title}
            description={descriptionKey ? t(descriptionKey) : description}
        >
            {children}
        </AuthLayoutTemplate>
    );
}
