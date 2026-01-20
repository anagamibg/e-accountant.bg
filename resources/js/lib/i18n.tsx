import { usePage } from '@inertiajs/react';
import { useCallback, useMemo } from 'react';

/**
 * Minimal translation layer over Laravel's JSON language files.
 *
 * `lang/en.json` and `lang/bg.json` are the single source of truth: PHP reads
 * them through `__()` for mails and validation, and the frontend bundles the
 * same files. Nothing is shipped with every Inertia response.
 *
 * One language at a time. Bundling both put the other one's strings — tens of
 * kilobytes of them — in front of every visitor who would never read a word.
 * The load still finishes before anything is drawn: app.tsx waits for it
 * before mounting, and the switcher waits for it before changing anything, so
 * nothing ever flashes an untranslated key.
 *
 * The active locale is read straight from the page props on every render.
 * An earlier version kept it in state and listened for Inertia's navigate
 * event, which never fires when the language switch redirects back to the
 * same page, so the interface only changed after a manual reload.
 */

export type Translations = Record<string, string>;

const modules = import.meta.glob<{ default: Translations }>(
    '../../../lang/*.json',
);

const dictionaries: Record<string, Translations> = {};

export const fallbackLocale = 'en';

/**
 * Loads one language's strings, once.
 *
 * Called before the application mounts for the locale the server rendered
 * with, and by the language switcher for the one it is about to change to —
 * so the strings are always in hand before anything is drawn with them.
 */
export async function loadTranslations(locale: string): Promise<void> {
    if (dictionaries[locale] !== undefined) {
        return;
    }

    const path = Object.keys(modules).find((candidate) =>
        candidate.endsWith(`/${locale}.json`),
    );

    if (path === undefined) {
        return;
    }

    const module = await modules[path]!();

    dictionaries[locale] =
        module.default ?? (module as unknown as Translations);
}

export function translationsFor(locale: string): Translations {
    return dictionaries[locale] ?? dictionaries[fallbackLocale] ?? {};
}

/**
 * Replaces `:name` placeholders the same way Laravel does, so a string can be
 * moved between a mail template and a React component untouched.
 *
 * Longer names are substituted first, otherwise replacing `:to` in
 * "Showing :from–:to of :total" would eat the start of `:total`.
 */
function replace(line: string, values: Record<string, string | number>) {
    return Object.entries(values)
        .sort(([a], [b]) => b.length - a.length)
        .reduce(
            (result, [key, value]) =>
                result.replaceAll(`:${key}`, String(value)),
            line,
        );
}

export function useTrans() {
    const locale =
        (usePage().props.locale as string | undefined) ?? fallbackLocale;

    const translations = useMemo(() => translationsFor(locale), [locale]);

    const t = useCallback(
        (key: string, values: Record<string, string | number> = {}) =>
            replace(translations[key] ?? key, values),
        [translations],
    );

    return { t, locale };
}

/** Locale tag used for Intl formatting. */
export function intlLocale(locale: string): string {
    return locale === 'bg' ? 'bg-BG' : 'en-GB';
}
