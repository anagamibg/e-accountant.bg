/**
 * How a company says who it is, under its name.
 *
 * A nine-digit number on its own is not self-explanatory — it is an
 * identifier in the commercial register, and the VAT number beside it is a
 * different number entirely. Both are labelled, and the VAT one is only
 * there when the company has one.
 */
export function companyIdentity(
    company: { eik: string; vat_number?: string | null },
    t: (key: string) => string,
): string {
    const parts = [`${t('common.eik')} ${company.eik}`];

    if (company.vat_number) {
        parts.push(`${t('common.vat')} ${company.vat_number}`);
    }

    return parts.join(' · ');
}
