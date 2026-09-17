import { AlertTriangle, Check, Search } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/lib/i18n';

export type CompanyValues = {
    eik: string;
    name: string;
    vat_number: string;
    city: string;
    address: string;
    mol: string;
};

type RegistryAnswer = {
    found: boolean;
    taken?: boolean;
    company?: {
        eik: string;
        name: string | null;
        city: string | null;
        address: string | null;
        mol: string | null;
    };
};

type LookupState =
    | { status: 'idle' }
    | { status: 'searching' }
    | { status: 'found'; name: string; taken: boolean }
    | { status: 'missing' }
    | { status: 'error'; message: string };

const empty: CompanyValues = {
    eik: '',
    name: '',
    vat_number: '',
    city: '',
    address: '',
    mol: '',
};

/** Nine digits for a company, thirteen for a branch. */
const isComplete = (eik: string) => /^\d{9}$|^\d{13}$/.test(eik);

/**
 * The fields of a company record, with the identifier first.
 *
 * Entering the identifier fills the rest in from the commercial register, so
 * the accountant types nine digits instead of copying a name and an address
 * out of another window. Everything stays editable: the register is the
 * source of the legal details, not of what the firm chooses to call a client.
 */
export function CompanyFields({
    lookupUrl,
    defaults,
    errors,
    autoLookup = true,
    readOnly = false,
}: {
    /** Where to ask the register. It differs per area, so it is passed in. */
    lookupUrl: string;
    defaults?: Partial<CompanyValues>;
    errors: Partial<Record<keyof CompanyValues, string>>;
    autoLookup?: boolean;
    readOnly?: boolean;
}) {
    const { t } = useTrans();
    const [values, setValues] = useState<CompanyValues>({
        ...empty,
        ...defaults,
    });
    const [state, setState] = useState<LookupState>({ status: 'idle' });

    // Only the identifier the request was made for may apply its answer: the
    // accountant keeps typing while it is in flight.
    const requested = useRef('');

    // What the last answer wrote into the form. A field still holding one of
    // these values has not been touched since, so a second lookup may replace
    // it; anything else was typed by hand and is left alone.
    const filled = useRef<Partial<CompanyValues>>({});

    const set = (field: keyof CompanyValues, value: string) =>
        setValues((current) => ({ ...current, [field]: value }));

    const search = useCallback(
        async (eik: string) => {
            if (!isComplete(eik)) {
                return;
            }

            requested.current = eik;
            setState({ status: 'searching' });

            try {
                const response = await fetch(
                    `${lookupUrl}?eik=${encodeURIComponent(eik)}`,
                    { headers: { Accept: 'application/json' } },
                );

                if (requested.current !== eik) {
                    return;
                }

                if (!response.ok) {
                    const body = await response.json().catch(() => ({}));

                    setState({
                        status: 'error',
                        message:
                            body.message ?? t('companies.registry_unavailable'),
                    });

                    return;
                }

                const answer: RegistryAnswer = await response.json();

                if (!answer.found || !answer.company) {
                    setState({ status: 'missing' });

                    return;
                }

                const found = answer.company;

                const fill = (
                    current: CompanyValues,
                    field: 'name' | 'city' | 'address' | 'mol',
                ) => {
                    const mine = current[field];

                    if (mine !== '' && mine !== filled.current[field]) {
                        return mine;
                    }

                    return found[field] ?? '';
                };

                setValues((current) => {
                    const next = {
                        ...current,
                        name: fill(current, 'name'),
                        city: fill(current, 'city'),
                        address: fill(current, 'address'),
                        mol: fill(current, 'mol'),
                    };

                    filled.current = next;

                    return next;
                });

                setState({
                    status: 'found',
                    name: found.name ?? '',
                    taken: answer.taken === true,
                });
            } catch {
                if (requested.current === eik) {
                    setState({
                        status: 'error',
                        message: t('companies.registry_unavailable'),
                    });
                }
            }
        },
        [lookupUrl, t],
    );

    // Waiting for a pause in typing keeps one company to one request.
    useEffect(() => {
        if (!autoLookup || !isComplete(values.eik)) {
            setState({ status: 'idle' });

            return;
        }

        const timer = window.setTimeout(() => void search(values.eik), 400);

        return () => window.clearTimeout(timer);
    }, [autoLookup, search, values.eik]);

    const rest: { field: keyof CompanyValues; label: string }[] = [
        { field: 'vat_number', label: t('companies.vat_number') },
        { field: 'city', label: t('companies.city') },
        { field: 'address', label: t('companies.address') },
        { field: 'mol', label: t('companies.mol') },
    ];

    return (
        <>
            <div className="grid gap-2">
                <Label htmlFor="eik">ЕИК</Label>
                <div className="flex gap-2">
                    <Input
                        id="eik"
                        name="eik"
                        value={values.eik}
                        onChange={(event) =>
                            set(
                                'eik',
                                event.target.value
                                    .replace(/\D+/g, '')
                                    .slice(0, 13),
                            )
                        }
                        inputMode="numeric"
                        autoComplete="off"
                        placeholder="000000000"
                        required
                        readOnly={readOnly}
                    />
                    {!readOnly && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => void search(values.eik)}
                            disabled={
                                !isComplete(values.eik) ||
                                state.status === 'searching'
                            }
                        >
                            {state.status === 'searching' ? (
                                <Spinner />
                            ) : (
                                <Search className="size-4" />
                            )}
                            <span className="hidden sm:inline">
                                {t('companies.eik_lookup')}
                            </span>
                        </Button>
                    )}
                </div>

                {!readOnly && <LookupMessage state={state} />}
                <InputError message={errors.eik} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="name">{t('common.name')}</Label>
                <Input
                    id="name"
                    name="name"
                    value={values.name}
                    onChange={(event) => set('name', event.target.value)}
                    required
                    readOnly={readOnly}
                />
                <InputError message={errors.name} />
            </div>

            {rest.map(({ field, label }) => (
                <div key={field} className="grid gap-2">
                    <Label htmlFor={field}>
                        {label}
                        <span className="text-muted-foreground ml-1 text-xs font-normal">
                            ({t('common.optional')})
                        </span>
                    </Label>
                    <Input
                        id={field}
                        name={field}
                        value={values[field]}
                        onChange={(event) => set(field, event.target.value)}
                        readOnly={readOnly}
                    />
                    <InputError message={errors[field]} />
                </div>
            ))}
        </>
    );
}

function LookupMessage({ state }: { state: LookupState }) {
    const { t } = useTrans();

    if (state.status === 'idle') {
        return (
            <p className="text-muted-foreground text-xs">
                {t('companies.eik_hint')}
            </p>
        );
    }

    if (state.status === 'searching') {
        return (
            <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
                <Spinner className="size-3" />
                {t('companies.eik_searching')}
            </p>
        );
    }

    if (state.status === 'found') {
        return (
            <div className="space-y-1">
                <p className="flex items-center gap-1.5 text-xs text-emerald-600 dark:text-emerald-400">
                    <Check className="size-3.5" />
                    {t('companies.eik_found', { name: state.name })}
                </p>
                {state.taken && (
                    <p className="text-destructive flex items-center gap-1.5 text-xs">
                        <AlertTriangle className="size-3.5" />
                        {t('companies.eik_taken')}
                    </p>
                )}
            </div>
        );
    }

    return (
        <p className="text-muted-foreground flex items-center gap-1.5 text-xs">
            <AlertTriangle className="size-3.5" />
            {state.status === 'missing'
                ? t('companies.eik_not_found')
                : state.message}
        </p>
    );
}
