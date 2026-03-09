import { Head, Link } from '@inertiajs/react';
import {
    ArrowRight,
    CheckCircle2,
    Clock3,
    Globe,
    Lock,
    Smartphone,
    Sparkles,
    Upload,
    Users,
} from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { FaqList } from '@/components/landing/faq-list';
import { LandingNav } from '@/components/landing/landing-nav';
import { AppDemo } from '@/components/landing/app-demo';
import { Reveal } from '@/components/landing/reveal';
import { ScreenScroller } from '@/components/landing/screen-scroller';
import { TwoFactorArt } from '@/components/landing/two-factor-art';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/lib/i18n';
import { toneOf, type Tone } from '@/lib/tone';
import { cn } from '@/lib/utils';
import { login } from '@/routes';

/**
 * The three steps, in the colours the portal already gives them.
 *
 * Not decoration: this is the lifecycle of an upload, and the lifecycle has
 * tones — a file arriving, a file read and waiting for a person, figures
 * live. IMPORT_STATUS_TONE draws the same three states inside the portal,
 * and a reader who signs in later meets the colours again.
 */
const STEPS: { key: string; icon: typeof Upload; tone: Tone }[] = [
    { key: 'one', icon: Upload, tone: 'blue' },
    { key: 'two', icon: CheckCircle2, tone: 'amber' },
    { key: 'three', icon: Sparkles, tone: 'positive' },
];

/** Four guarantees, told apart the same way. */
const GUARANTEES: { key: string; icon: typeof Users; tone: Tone }[] = [
    { key: 'scope', icon: Users, tone: 'indigo' },
    { key: 'files', icon: Lock, tone: 'teal' },
    { key: 'readonly', icon: CheckCircle2, tone: 'emerald' },
    { key: 'language', icon: Globe, tone: 'amber' },
];

/** Three promises that are three different things, so three hues. */
const PROMISES: { key: string; icon: typeof Clock3; tone: Tone }[] = [
    { key: 'always', icon: Clock3, tone: 'sky' },
    { key: 'devices', icon: Smartphone, tone: 'violet' },
    { key: 'source', icon: Lock, tone: 'teal' },
];

/**
 * The only public page the portal has.
 *
 * It says what the thing is and sends every route to the sign-in form. The
 * product is drawn rather than photographed — see ProductMock and
 * ScreenPreview — so the page carries no customer's figures and almost no
 * bytes, and follows light and dark without a second set of assets.
 */
export default function Home() {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('home.hero.title')}>
                <meta name="description" content={t('home.hero.body')} />
            </Head>

            <div id="top" className="bg-background text-foreground min-h-svh">
                <LandingNav />

                {/* ── Hero ─────────────────────────────────────────────── */}
                <section className="relative overflow-hidden px-4 pt-28 pb-14 sm:px-6 sm:pt-36 sm:pb-20">
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-0"
                    >
                        <div className="from-primary/12 via-primary/5 absolute inset-x-0 top-0 h-[780px] bg-gradient-to-b to-transparent" />
                        <div className="grid-backdrop absolute inset-x-0 top-0 h-[780px]" />
                        <div className="bg-primary/20 drift-slow absolute -top-24 left-[10%] size-72 rounded-full blur-3xl" />
                        <div className="drift absolute -top-10 right-[6%] size-80 rounded-full bg-violet-500/15 blur-3xl" />
                        <div className="drift-slow absolute top-64 left-[38%] size-64 rounded-full bg-teal-400/15 blur-3xl" />
                    </div>

                    <div className="relative mx-auto max-w-4xl text-center">
                        <Reveal>
                            <span className="border-primary/20 bg-card/70 text-primary inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-semibold shadow-sm backdrop-blur">
                                <AppLogoIcon className="size-4" />
                                {t('home.hero.badge')}
                            </span>
                        </Reveal>

                        <Reveal delay={60}>
                            <h1 className="mt-6 text-4xl font-semibold tracking-tight text-balance sm:text-5xl lg:text-6xl">
                                {t('home.hero.title')}
                            </h1>
                        </Reveal>

                        <Reveal delay={120}>
                            <p className="text-muted-foreground mx-auto mt-5 max-w-2xl text-base text-pretty sm:text-lg">
                                {t('home.hero.body')}
                            </p>
                        </Reveal>

                        <Reveal delay={180}>
                            <div className="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
                                <Button
                                    asChild
                                    size="lg"
                                    className="w-full sm:w-auto"
                                >
                                    <Link href={login()}>
                                        {t('home.hero.cta')}
                                        <ArrowRight className="size-4" />
                                    </Link>
                                </Button>
                                <Button
                                    asChild
                                    size="lg"
                                    variant="outline"
                                    className="bg-card w-full sm:w-auto"
                                >
                                    <a href="#features">
                                        {t('home.hero.secondary')}
                                    </a>
                                </Button>
                            </div>
                            <p className="text-muted-foreground mt-4 text-xs">
                                {t('home.hero.note')}
                            </p>
                        </Reveal>
                    </div>

                    {/* The portal itself, with two of its own cards lifted
                        clear of the frame. They sit outside it rather than on
                        top of it: the menu underneath is not a drawing any
                        more, and covering it would be covering the point. */}
                    <Reveal
                        delay={240}
                        className="relative mx-auto mt-14 max-w-5xl"
                    >
                        <div
                            aria-hidden="true"
                            className="from-primary/25 absolute -inset-x-6 -top-6 bottom-0 rounded-[10px] bg-gradient-to-b to-transparent blur-2xl"
                        />
                        <div className="relative">
                            <AppDemo />

                            <div className="border-border bg-card drift pointer-events-none absolute top-6 -left-4 hidden -translate-x-full rounded-[10px] border px-4 py-3 shadow-lg min-[1400px]:block">
                                <p className="text-muted-foreground text-[11px]">
                                    {t('home.mock.revenue')}
                                </p>
                                <p className="tabular mt-0.5 text-lg font-semibold">
                                    28 348,54 €
                                </p>
                                <p className="text-positive mt-0.5 text-[11px] font-medium">
                                    +16,8%
                                </p>
                            </div>

                            <div className="border-border bg-card drift-slow pointer-events-none absolute -right-4 bottom-28 hidden translate-x-full rounded-[10px] border px-4 py-3 shadow-lg min-[1400px]:block">
                                <div className="flex items-center gap-2">
                                    <span className="flex size-7 items-center justify-center rounded-md bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">
                                        <CheckCircle2 className="size-4" />
                                    </span>
                                    <div>
                                        <p className="text-xs font-semibold">
                                            {t('home.mock.documents')}
                                        </p>
                                        <p className="text-muted-foreground text-[11px]">
                                            4 · 2026-06
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </Reveal>

                    {/* Three promises, on one rule rather than in three
                        boxes: they are one sentence in three parts. */}
                    <Reveal
                        delay={300}
                        className="relative mx-auto mt-14 max-w-5xl"
                    >
                        <div className="border-border bg-card/70 divide-border grid divide-y rounded-[10px] border shadow-sm backdrop-blur-sm sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                            {PROMISES.map((item) => (
                                <div
                                    key={item.key}
                                    className="flex gap-3.5 px-6 py-5"
                                >
                                    <span
                                        className={cn(
                                            'flex size-9 shrink-0 items-center justify-center rounded-md',
                                            toneOf(item.tone).chip,
                                        )}
                                    >
                                        <item.icon className="size-4.5" />
                                    </span>
                                    <div>
                                        <p className="text-sm font-semibold">
                                            {t(`home.strip.${item.key}`)}
                                        </p>
                                        <p className="text-muted-foreground mt-1 text-sm text-pretty">
                                            {t(`home.strip.${item.key}_body`)}
                                        </p>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </Reveal>
                </section>

                {/* ── The screens themselves ───────────────────────────── */}
                <section
                    id="features"
                    className="band-tint border-border scroll-mt-24 overflow-hidden border-y px-4 py-16 sm:px-6 sm:py-24"
                >
                    <div className="mx-auto max-w-6xl">
                        <Reveal className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                            <div className="max-w-xl">
                                <SectionBadge>
                                    {t('home.features.badge')}
                                </SectionBadge>
                                <h2 className="mt-4 text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                                    {t('home.features.title')}
                                </h2>
                            </div>
                            <p className="text-muted-foreground max-w-sm text-pretty sm:text-right">
                                {t('home.features.body')}
                            </p>
                        </Reveal>

                        <Reveal delay={80} className="mt-10">
                            <ScreenScroller />
                        </Reveal>
                    </div>
                </section>

                {/* ── How it works ─────────────────────────────────────── */}
                <section
                    id="how"
                    className="bg-card border-border scroll-mt-24 border-b px-4 py-16 sm:px-6 sm:py-24"
                >
                    <div className="mx-auto grid max-w-6xl gap-10 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)] lg:gap-16">
                        <Reveal>
                            <SectionBadge>{t('home.how.badge')}</SectionBadge>
                            <h2 className="mt-4 text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                                {t('home.how.title')}
                            </h2>
                            <Button asChild variant="outline" className="mt-8">
                                <Link href={login()}>
                                    {t('home.nav.login')}
                                    <ArrowRight className="size-4" />
                                </Link>
                            </Button>
                        </Reveal>

                        <ol className="relative">
                            <div
                                aria-hidden="true"
                                className="via-border absolute top-4 bottom-4 left-[19px] w-px bg-gradient-to-b from-transparent to-transparent"
                            />
                            {STEPS.map((step, index) => (
                                <Reveal key={step.key} delay={index * 90}>
                                    <li className="relative flex gap-5 pb-10 last:pb-0">
                                        <span
                                            className={cn(
                                                'ring-card relative z-10 flex size-10 shrink-0 items-center justify-center rounded-full ring-4',
                                                toneOf(step.tone).chip,
                                            )}
                                        >
                                            <step.icon className="size-4.5" />
                                        </span>
                                        <div className="pt-1">
                                            <p className="text-muted-foreground text-xs font-semibold tracking-[0.18em] uppercase">
                                                {String(index + 1).padStart(
                                                    2,
                                                    '0',
                                                )}
                                            </p>
                                            <h3 className="mt-1.5 text-xl font-semibold">
                                                {t(`home.how.${step.key}`)}
                                            </h3>
                                            <p className="text-muted-foreground mt-2 max-w-lg text-pretty">
                                                {t(`home.how.${step.key}_body`)}
                                            </p>
                                        </div>
                                    </li>
                                </Reveal>
                            ))}
                        </ol>
                    </div>
                </section>

                {/* ── Access and security ──────────────────────────────── */}
                <section
                    id="security"
                    className="band-ink relative scroll-mt-24 overflow-hidden px-4 py-16 sm:px-6 sm:py-24"
                >
                    <div
                        aria-hidden="true"
                        className="grid-backdrop pointer-events-none absolute inset-0 opacity-60"
                    />
                    <div className="relative mx-auto max-w-6xl">
                        <Reveal className="max-w-2xl">
                            <SectionBadge>
                                {t('home.security.badge')}
                            </SectionBadge>
                            <h2 className="mt-4 text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                                {t('home.security.title')}
                            </h2>
                        </Reveal>

                        <div className="mt-10 grid gap-4 lg:grid-cols-12">
                            <Reveal className="lg:col-span-7">
                                <div className="from-brand to-brand/80 text-brand-foreground relative flex h-full flex-col justify-between gap-6 overflow-hidden rounded-[10px] bg-gradient-to-br p-7 sm:flex-row sm:items-center">
                                    <div
                                        aria-hidden="true"
                                        className="absolute -top-20 -right-16 size-64 rounded-full bg-white/15 blur-2xl"
                                    />
                                    <div className="relative max-w-xs">
                                        <h3 className="text-2xl font-semibold text-balance">
                                            {t('home.security.twofa')}
                                        </h3>
                                        <p className="mt-3 text-sm text-pretty opacity-90">
                                            {t('home.security.twofa_body')}
                                        </p>
                                    </div>
                                    <div className="text-brand-foreground/85 relative shrink-0">
                                        <TwoFactorArt />
                                    </div>
                                </div>
                            </Reveal>

                            <div className="grid gap-4 lg:col-span-5">
                                {GUARANTEES.slice(0, 2).map((item, index) => (
                                    <Reveal
                                        key={item.key}
                                        delay={(index + 1) * 70}
                                    >
                                        <GuaranteeCard item={item} />
                                    </Reveal>
                                ))}
                            </div>

                            {GUARANTEES.slice(2).map((item, index) => (
                                <Reveal
                                    key={item.key}
                                    delay={index * 70}
                                    className="lg:col-span-6"
                                >
                                    <GuaranteeCard item={item} />
                                </Reveal>
                            ))}
                        </div>
                    </div>
                </section>

                {/* ── Questions ────────────────────────────────────────── */}
                <section
                    id="faq"
                    className="band-tint border-border scroll-mt-24 border-b px-4 py-16 sm:px-6 sm:py-24"
                >
                    <div className="mx-auto grid max-w-6xl gap-10 lg:grid-cols-[minmax(0,20rem)_minmax(0,1fr)] lg:gap-16">
                        <Reveal>
                            <SectionBadge>{t('home.faq.badge')}</SectionBadge>
                            <h2 className="mt-4 text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                                {t('home.faq.title')}
                            </h2>
                        </Reveal>

                        <Reveal delay={80}>
                            <FaqList />
                        </Reveal>
                    </div>
                </section>

                {/* ── Last word ────────────────────────────────────────── */}
                <section className="bg-card px-4 py-16 sm:px-6 sm:py-24">
                    <Reveal className="mx-auto max-w-6xl">
                        <div className="from-brand to-brand/80 text-brand-foreground relative overflow-hidden rounded-[10px] bg-gradient-to-br px-6 py-14 text-center sm:px-12">
                            <div
                                aria-hidden="true"
                                className="pointer-events-none absolute -top-24 -right-20 size-80 rounded-full bg-white/15 blur-3xl"
                            />
                            <div
                                aria-hidden="true"
                                className="pointer-events-none absolute -bottom-28 -left-16 size-72 rounded-full bg-violet-400/25 blur-3xl"
                            />
                            <div className="relative">
                                <h2 className="text-3xl font-semibold tracking-tight text-balance sm:text-4xl">
                                    {t('home.cta.title')}
                                </h2>
                                {/* Full strength rather than a step down from
                                    the heading: on a coloured panel the step
                                    is bought out of the contrast the text has
                                    against it, and there is not enough of it
                                    to spend. */}
                                <p className="mx-auto mt-4 max-w-xl text-pretty">
                                    {t('home.cta.body')}
                                </p>
                                {/* The one button on the page that is not the
                                    brand's blue, because it is standing on
                                    it. */}
                                <Button
                                    asChild
                                    size="lg"
                                    variant="secondary"
                                    className="mt-8"
                                >
                                    <Link href={login()}>
                                        {t('home.hero.cta')}
                                        <ArrowRight className="size-4" />
                                    </Link>
                                </Button>
                            </div>
                        </div>
                    </Reveal>
                </section>

                <footer className="band-tint border-border border-t px-4 py-8 sm:px-6">
                    <div className="text-muted-foreground mx-auto flex max-w-6xl flex-col items-center justify-between gap-3 text-sm sm:flex-row">
                        <div className="flex items-center gap-2">
                            <AppLogoIcon className="size-6" />
                            <span className="text-foreground font-semibold">
                                e-accountant
                            </span>
                        </div>
                        <p className="text-center text-xs text-balance">
                            {t('home.footer.rights')}
                        </p>
                        <Link
                            href={login()}
                            className="hover:text-foreground text-sm font-medium"
                        >
                            {t('home.nav.login')}
                        </Link>
                    </div>
                </footer>
            </div>
        </>
    );
}

/** One of the four promises about access, on the dark band. */
function GuaranteeCard({ item }: { item: (typeof GUARANTEES)[number] }) {
    const { t } = useTrans();

    return (
        <div className="border-border bg-card flex h-full gap-4 rounded-[10px] border p-6">
            <span
                className={cn(
                    'flex size-9 shrink-0 items-center justify-center rounded-md',
                    toneOf(item.tone).chip,
                )}
            >
                <item.icon className="size-4.5" />
            </span>
            <div>
                <h3 className="font-semibold">
                    {t(`home.security.${item.key}`)}
                </h3>
                <p className="text-muted-foreground mt-1.5 text-sm text-pretty">
                    {t(`home.security.${item.key}_body`)}
                </p>
            </div>
        </div>
    );
}

function SectionBadge({ children }: { children: string }) {
    return (
        <span className="border-primary/20 bg-primary/10 text-primary inline-flex rounded-full border px-3 py-1 text-xs font-semibold">
            {children}
        </span>
    );
}
