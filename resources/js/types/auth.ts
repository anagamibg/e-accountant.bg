export type UserRole = 'superadmin' | 'accountant' | 'client';

export type CompanyRole = 'client' | 'accountant';

export type User = {
    id: number;
    name: string;
    email: string;
    role: UserRole;
    locale: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    [key: string]: unknown;
};

export type CompanySummary = {
    id: number;
    name: string;
    eik: string;
    role: CompanyRole;
    /**
     * Whether this reader may upload reports for the company. It comes from
     * the page rather than from the shared props, which list the companies
     * but not what may be done with each of them.
     */
    can_upload?: boolean;
};

export type Auth = {
    user: User | null;
    companies: CompanySummary[];
    /**
     * How many companies this account is personally assigned to. A superadmin
     * sees every company, so the switcher cannot answer this and the sidebar
     * needs it to decide whether they also work as an accountant.
     */
    assignments: number;
    impersonating: boolean;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
