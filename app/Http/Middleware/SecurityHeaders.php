<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds baseline security headers to every response.
 *
 * The portal is a private client area, so it must never be indexed and must
 * never be embedded in a third-party frame.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Before the view renders, so the two inline blocks in
        // app.blade.php and everything @vite emits carry the same nonce.
        $nonce = Vite::useCspNonce();

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('Content-Security-Policy', $this->policy($nonce));
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), interest-cohort=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        // Static assets (/build/*) bypass PHP entirely; every response passing
        // through this middleware is dynamic and must never be cached by a CDN.
        $response->headers->set('CDN-Cache-Control', 'no-store');
        $response->headers->set('Cloudflare-CDN-Cache-Control', 'no-store');
        $this->appendVary($response, 'Cookie');

        // Keep authenticated tenant pages, logout/ejection redirects, and
        // token-/credential-bearing guest auth pages out of browser disk caches
        // and bfcache. Checked after the pipeline because this middleware runs
        // globally, before StartSession.
        if ($this->shouldForbidBrowserStorage($request, $response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function shouldForbidBrowserStorage(Request $request, Response $response): bool
    {
        if (Auth::hasUser() || ($request->hasSession() && Auth::check())) {
            return true;
        }

        if ($response->isRedirection() && $request->cookies->has((string) config('session.cookie'))) {
            return true;
        }

        return $request->is(
            'login',
            'logout',
            'impersonate',
            'forgot-password',
            'reset-password',
            'reset-password/*',
            'two-factor-challenge',
            'email/verify',
            'email/verify/*',
            'user/confirm-password',
        ) || $request->routeIs(
            'login',
            'logout',
            'impersonate.stop',
            'password.request',
            'password.reset',
            'two-factor.login',
            'verification.notice',
            'verification.verify',
            'password.confirm',
        );
    }

    /**
     * Merge a header token into Vary without clobbering existing tokens such as
     * Inertia's Vary: X-Inertia.
     */
    private function appendVary(Response $response, string $header): void
    {
        $existing = $response->getVary();

        foreach ($existing as $value) {
            if ($value === '*' || strcasecmp($value, $header) === 0) {
                return;
            }
        }

        $existing[] = $header;
        $response->headers->set('Vary', implode(', ', $existing));
    }

    /**
     * What the portal is allowed to load, and from where.
     *
     * Enforced. It shipped reporting first and reported nothing across every
     * screen in the portal, so switching it on blocks nothing that was ever
     * being loaded — a report-only policy and an enforced one are checked
     * identically; the only difference is what happens after a check fails.
     * If one ever does, this is the one line to put `-Report-Only` back on.
     *
     * The portal loads nothing from anywhere else: the company registry is
     * looked up by the server rather than the browser, the fonts are built
     * into the bundle, and the only request the frontend makes is to here.
     *
     * script-src takes a nonce rather than 'unsafe-inline', which is the
     * point of the whole exercise — an injected <script> has no way to guess
     * it. style-src does carry 'unsafe-inline' and will keep it: the charts
     * set style attributes on the elements they draw, and CSP governs those
     * under style-src, where a nonce cannot reach them.
     *
     * While `composer dev` is running, @vite points at the Vite server on
     * another port and the hot-reload client opens a socket to it. Both are
     * blocked by this, so development adds them back; see the guard below.
     */
    private function policy(string $nonce): string
    {
        // Vite serves the assets from a port of its own while it is hot, and
        // the hot-reload client opens a socket back to it. Only ever true on
        // somebody's own machine: a built deployment has no hot file, so
        // this is empty everywhere it matters.
        $vite = $this->viteOrigins();

        return implode('; ', array_filter([
            "default-src 'self'",
            trim("script-src 'self' 'nonce-{$nonce}' ".implode(' ', $vite)),
            trim("style-src 'self' 'unsafe-inline' ".implode(' ', $vite)),
            "img-src 'self' data:",
            "font-src 'self'",
            trim("connect-src 'self' ".implode(' ', $vite)),
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            "form-action 'self'",
        ]));
    }

    /**
     * Where Vite is serving from, while it is serving.
     *
     * Both the http origin and the websocket the hot-reload client talks
     * back over, named rather than allowed as whole schemes: this is only
     * ever a development machine, but a policy is not worth much if the
     * reason it passes is that it permits everything.
     *
     * @return array<int, string>
     */
    private function viteOrigins(): array
    {
        if (! Vite::isRunningHot()) {
            return [];
        }

        $origin = rtrim((string) Vite::asset(''), '/');
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);

        if (! is_string($host)) {
            return [];
        }

        return [$origin, 'ws://'.$host.($port === null ? '' : ':'.$port)];
    }
}
