export type ReportType =
    | 'trial_balance'
    | 'analytical_balance'
    | 'ledger'
    | 'payroll';

export type ImportStatus =
    | 'queued'
    | 'parsing'
    | 'parsed'
    | 'imported'
    | 'failed'
    | 'superseded';

export type CheckLevel = 'ok' | 'warning' | 'blocking';

export type ImportCheck = {
    key: string;
    level: CheckLevel;
    message: string;
    context: Record<string, unknown>;
};

export type ImportRecord = {
    id: number;
    report_type: ReportType | null;
    report_label: string;
    status: ImportStatus;
    status_label: string;
    source_system: string | null;
    period_year: number;
    period_month: number;
    period_label: string;
    original_filename: string;
    file_size: number;
    row_count: number;
    uploader: string | null;
    imported_at: string | null;
    created_at: string;
    error_message?: string | null;
    checks?: ImportCheck[];
    blocking?: boolean;
    detected_company_name?: string | null;
    detected_eik?: string | null;
    currency?: string;
    /**
     * Where the original file is served from. The same screen is mounted in
     * three areas, so the address is built on the server rather than guessed
     * at in the browser.
     */
    download_url?: string;
};

export type DocumentType =
    | 'invoice'
    | 'cash_report'
    | 'receipt'
    | 'contract'
    | 'employment_contract'
    | 'other';

/** A document the customer uploaded for their accountant. */
export type DocumentRecord = {
    id: number;
    type: DocumentType;
    type_label: string;
    period_year: number;
    period_month: number;
    original_filename: string;
    file_size: number;
    note: string | null;
    uploader: string | null;
    created_at: string | null;
    download_url: string;
    /** Null when the reader may see the document but not remove it. */
    delete_url: string | null;
};

export type Metric = {
    value: number;
    previous: number | null;
    change: number | null;
};

export type MetricSet = Record<string, Metric>;

export type MonthlyFlow = {
    month: string;
    revenue: number;
    expenses: number;
    profit: number;
    cumulative_profit: number;
    source: 'trial_balance' | 'ledger' | null;
};

export type ComparisonMonth = {
    month: string;
    revenue: number;
    expenses: number;
    profit: number;
    cumulative_profit: number;
    /** False when nothing has been uploaded for the month at all. */
    has_data: boolean;
    /** True when the month falls inside the period shown on screen. */
    in_period: boolean;
};

export type MonthComparison = {
    year: number;
    months: ComparisonMonth[];
    totals: { revenue: number; expenses: number; profit: number };
};

export type CashFlow = {
    month: string;
    inflow: number;
    outflow: number;
    net: number;
};

export type BreakdownSlice = {
    label: string;
    account_code: string | null;
    amount: number;
};

export type Coverage = Record<string, Partial<Record<ReportType, boolean>>>;

export type DashboardContext = {
    snapshot_date: string | null;
    snapshot_exact: boolean;
    /** Set when revenue and expenses span more than the period on screen. */
    flows_period: { from: string; to: string } | null;
    last_import_at: string | null;
    currency: string;
    coverage: Coverage;
};

export type PeriodSelection = {
    type: 'month' | 'quarter' | 'ytd' | 'year' | 'custom';
    from: string;
    to: string;
};

export type CompanyDetail = {
    id: number;
    name: string;
    eik: string;
    vat_number: string | null;
    city: string | null;
    address: string | null;
    mol: string | null;
    is_active: boolean;
};

export type TrialBalanceRow = {
    account_code: string;
    account_name: string | null;
    opening_debit: number;
    opening_credit: number;
    turnover_debit: number;
    turnover_credit: number;
    closing_debit: number;
    closing_credit: number;
};

export type AnalyticalRow = TrialBalanceRow & {
    analytic_path: string | null;
    analytic_group: string | null;
    analytic_name: string | null;
};

export type LedgerRow = {
    id: number;
    account_code: string;
    account_name: string | null;
    entry_date: string;
    doc_type: string | null;
    doc_number: string | null;
    contra_account_code: string | null;
    contra_analytic: string | null;
    leading_analytic: string | null;
    comment: string | null;
    debit: number;
    credit: number;
};

export type PartnerRow = {
    label: string;
    account_code: string;
    turnover_debit: number;
    turnover_credit: number;
    balance: number;
};
