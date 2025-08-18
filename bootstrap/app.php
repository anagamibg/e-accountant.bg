<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureEmailIsVerifiedIfRequired;
use App\Http\Middleware\EnsureImpersonationIsReadOnly;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureTwoFactorWhenRequired;
use App\Http\Middleware\EnsureValidTwoFactorChallenge;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NormalizeCloudflareClientIp;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Stateless JSON liveness probe outside the web group (no session
            // creation) so /up never serves Laravel's CDN-backed HTML page.
            Route::get('/up', HealthController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Normalize Cloudflare's single-hop visitor IP before TrustProxies
        // parses X-Forwarded-For, while keeping SecurityHeaders outermost so
        // 400/403/404/405/413/419/503 responses, early redirects and /up all
        // carry CSP and security headers.
        $middleware->prepend(NormalizeCloudflareClientIp::class);
        $middleware->prepend(SecurityHeaders::class);

        $middleware->preventRequestsDuringMaintenance(except: ['/up']);

        // Only the configured portal host may reach the application in
        // non-local environments, blocking direct-to-origin Host spoofing.
        $middleware->trustHosts(
            at: static function (): array {
                $host = parse_url((string) config('app.url'), PHP_URL_HOST);

                return is_string($host) && $host !== ''
                    ? ['^'.preg_quote($host).'$']
                    : [];
            },
            subdomains: false,
        );

        // The site is served through Cloudflare; see config/proxies.php for
        // what breaks when the origin does not trust it. The file is read
        // directly because the config repository is not built yet here.
        // Only FOR and PROTO are trusted: Cloudflare forwards client-supplied
        // X-Forwarded-Host and X-Forwarded-Port headers, which would otherwise
        // poison password-reset and verification URLs.
        $middleware->trustProxies(
            at: (require __DIR__.'/../config/proxies.php')['cloudflare'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);
        $middleware->authenticateSessions();

        $middleware->web(append: [
            HandleAppearance::class,
            EnsureAccountIsActive::class,
            SetLocale::class,
            EnsureValidTwoFactorChallenge::class,
            EnsureImpersonationIsReadOnly::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'role' => EnsureRole::class,
            // Whether email confirmation is enforced is a setting, not a
            // constant; see the middleware for why it defaults to off.
            'verified' => EnsureEmailIsVerifiedIfRequired::class,
            // Whether staff must enrol a second factor is a setting too. It
            // guards the areas that read customer data, never the account
            // screens where the enrolment happens.
            'two-factor' => EnsureTwoFactorWhenRequired::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
