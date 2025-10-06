<?php

namespace App\Providers;

use App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\TwoFactorLoginResponse;
use App\Models\User;
use App\Support\Impersonation;
use App\Support\Referrer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable as RedirectsIfTwoFactorAuthenticatableContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController as FortifyAuthenticatedSessionController;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureResponses();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->configureFortifyThrottling();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        $this->app->scoped(RedirectsIfTwoFactorAuthenticatableContract::class, RedirectIfTwoFactorAuthenticatable::class);
        $this->app->bind(FortifyAuthenticatedSessionController::class, AuthenticatedSessionController::class);
        $this->configureAuthentication();
    }

    /**
     * Clear Inertia's encrypted history key on logout and login so the Back
     * button can never re-render signed-out or previous-user tenant screens,
     * even after passive session expiry, AuthenticateSession revocation, or
     * cross-tab logout.
     */
    private function configureResponses(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
    }

    /**
     * A deactivated account does not finish signing in.
     *
     * EnsureAccountIsActive ejects one on its next request, which is late:
     * by then it has a session row, a last_login_at stamp and an auth.login
     * entry in the audit trail — in the two records the firm reads to answer
     * whether somebody has ever used the portal. The wrong-credentials
     * message is the same either way, so the form still says nothing about
     * whether the address exists.
     */
    private function configureAuthentication(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $rawEmail = $request->input(Fortify::username());
            $rawPassword = $request->input('password');

            if (! is_string($rawEmail) || ! is_string($rawPassword)) {
                return null;
            }

            $user = User::query()
                ->where('email', $rawEmail)
                ->first();

            if ($user === null || ! $user->is_active) {
                return null;
            }

            return Hash::check($rawPassword, $user->password) ? $user : null;
        });

        // SessionGuard::validate() does not emit Failed, so Fortify's default
        // confirmation path leaves repeated wrong guesses invisible to the
        // audit trail. Logging here catches every failed step-up attempt.
        Fortify::confirmPasswordsUsing(function (User $user, ?string $password): bool {
            if (Impersonation::isActive(request())) {
                return false;
            }

            $valid = $user->is_active && $password !== null && Hash::check($password, $user->password);

            if (! $valid) {
                activity()
                    ->causedBy($user)
                    ->event('auth.password_confirm_failed')
                    ->withProperties([
                        'email' => $user->email,
                        'ip' => request()->ip(),
                    ])
                    ->log('Failed password confirmation attempt');
            }

            return $valid;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        // Passive session expiry, AuthenticateSession revocation, and cross-tab
        // logout land on guest auth screens without going through LogoutResponse,
        // so rendering any guest auth view drops the tab's encrypted history key
        // and prefetch cache immediately.
        Fortify::loginView(function (Request $request) {
            Inertia::clearHistory();

            return Inertia::render('auth/login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::resetPasswordView(function (Request $request) {
            Inertia::clearHistory();

            return Inertia::render('auth/reset-password', [
                'email' => $request->email,
                'token' => $request->route('token'),
                'passwordRules' => Password::defaults()->toPasswordRulesString(),
            ]);
        });

        Fortify::requestPasswordResetLinkView(function (Request $request) {
            Inertia::clearHistory();

            return Inertia::render('auth/forgot-password', [
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(function () {
            Inertia::clearHistory();

            return Inertia::render('auth/two-factor-challenge');
        });

        Fortify::confirmPasswordView(function (Request $request) {
            // The security screen asks for its recovery codes over XHR, which
            // gets a 423 rather than the redirect that would have recorded
            // where to return to. Remember the screen that sent them here, or
            // confirming a password lands on the dashboard instead.
            if (! $request->session()->has('url.intended')) {
                $request->session()->put('url.intended', Referrer::within(
                    $request,
                    (string) config('fortify.home', '/dashboard'),
                ));
            }

            return Inertia::render('auth/confirm-password');
        });
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by((string) ($request->session()->get('login.id') ?? 'ip:'.$request->ip()));
        });

        RateLimiter::for('login', function (Request $request): array {
            $rawEmail = $request->input(Fortify::username());
            $email = is_string($rawEmail) ? Str::transliterate(Str::lower(trim($rawEmail))) : '';
            $ip = (string) $request->ip();

            $limits = [
                Limit::perMinute(5)->by($email.'|'.$ip),
                // Cap single-IP credential spraying across arbitrary emails
                // (bounds bcrypt CPU and auth.failed activity_log writes).
                Limit::perMinute(20)->by('login:ip:'.$ip),
            ];

            // Cap distributed password guessing against one account across IPs.
            if ($email !== '') {
                $limits[] = Limit::perMinute(15)->by('login:email:'.$email);
            }

            return $limits;
        });

        // Asking for a reset link costs the site an email each time, and the
        // address is the attacker's to choose, so the brake is on the caller
        // rather than on the account. Redeeming a token is bounded for the
        // same reason, and so is a superadmin's invitation, which mints one.
        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perMinute(6)->by((string) $request->ip());
        });

        // Step-up confirmation sits directly in front of the TOTP secret,
        // recovery codes and disabling 2FA, so guessing it is bounded both
        // per user+IP and per account across IPs.
        RateLimiter::for('password-confirm', function (Request $request) {
            $userId = $request->user()?->getAuthIdentifier();

            if ($userId === null) {
                return Limit::perMinute(5)->by((string) $request->ip());
            }

            return [
                Limit::perMinute(5)->by($userId.'|'.$request->ip()),
                Limit::perMinute(5)->by('password-confirm:user:'.$userId),
            ];
        });
    }

    /**
     * Throttle the routes Fortify registers without a limiter of their own.
     *
     * Fortify reads a limiter from its config for signing in and for the
     * second factor, but hard-codes the middleware on the password reset and
     * password confirmation routes, so the limiters are attached by name.
     * This waits for the application to finish booting because the route name
     * lookup is only built once every provider has registered its routes.
     */
    private function configureFortifyThrottling(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $this->app->booted(function (): void {
            $routes = Route::getRoutes();
            $routes->refreshNameLookups();

            foreach (['password.email', 'password.update'] as $name) {
                $routes->getByName($name)?->middleware('throttle:password-reset');
            }

            $routes->getByName('password.confirm.store')?->middleware('throttle:password-confirm');
        });
    }
}
