<?php

namespace App\Providers;

use App\Listeners\LogNotificationDelivery;
use App\Listeners\RecordFailedLogin;
use App\Listeners\RecordFailedTwoFactorChallenge;
use App\Listeners\RecordSuccessfulLogin;
use App\Listeners\SuppressMailWhenDisabled;
use App\Models\Company;
use App\Models\Document;
use App\Models\Import;
use App\Models\User;
use App\Policies\CompanyPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\ImportPolicy;
use App\Policies\UserPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();
        $this->configureAuthProviders();
        $this->configureAuthEvents();
        $this->configureRateLimiting();
    }

    /**
     * Bound high-cost authenticated endpoints (document uploads, synchronous
     * ZIP archiving, uncached custom periods and X-Customising bursts) so one
     * account cannot exhaust disk, inodes or web workers on the shared host.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('companies-lookup', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(30)->by('companies-lookup:'.$key);
        });

        RateLimiter::for('companies-write', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(20)->by('companies-write:'.$key);
        });

        RateLimiter::for('imports-upload', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(10)->by('imports-upload:'.$key);
        });

        RateLimiter::for('imports-confirm', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(20)->by('imports-confirm:'.$key);
        });

        RateLimiter::for('superadmin-users-store', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(10)->by('superadmin-users-store:'.$key);
        });

        RateLimiter::for('system-updates', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(3)->by('system-updates:'.$key);
        });

        RateLimiter::for('profile-update', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(6)->by('profile-update:'.$key);
        });

        RateLimiter::for('password-update', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(6)->by('password-update:'.$key);
        });

        RateLimiter::for('documents-upload', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(10)->by($key);
        });

        RateLimiter::for('documents-archive', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute(6)->by($key);
        });

        RateLimiter::for('company-dashboard', function (Request $request): array {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());
            $limits = [
                Limit::perMinute(60)->by('dashboard:'.$key),
            ];

            if ($request->hasHeader('X-Customising')) {
                $limits[] = Limit::perMinute(10)->by('dashboard-customising:'.$key);
            }

            if ($request->query('period') === 'custom') {
                $limits[] = Limit::perMinute(15)->by('dashboard-custom:'.$key);
            }

            return $limits;
        });
    }

    /**
     * Register custom authentication user providers.
     */
    protected function configureAuthProviders(): void
    {
        Auth::provider('active-eloquent', function ($app, array $config): EloquentUserProvider {
            /** @var class-string<User> $model */
            $model = $config['model'];

            return (new EloquentUserProvider($app['hash'], $model))
                ->withQuery(static function (Builder $query): void {
                    $query->where('is_active', true);
                });
        });
    }

    /**
     * Track sign-ins for the usage statistics and the audit trail, hold mail
     * back while the platform switch is off, record what actually went out,
     * and raise an alarm when background work fails.
     */
    protected function configureAuthEvents(): void
    {
        Event::listen(Login::class, RecordSuccessfulLogin::class);
        Event::listen(Failed::class, RecordFailedLogin::class);
        Event::listen(TwoFactorAuthenticationFailed::class, RecordFailedTwoFactorChallenge::class);

        Event::listen(NotificationSending::class, [SuppressMailWhenDisabled::class, 'notification']);
        Event::listen(MessageSending::class, [SuppressMailWhenDisabled::class, 'message']);

        Event::listen(NotificationSent::class, [LogNotificationDelivery::class, 'sent']);
        Event::listen(NotificationFailed::class, [LogNotificationDelivery::class, 'failed']);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        Model::shouldBeStrict(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        if (app()->isProduction()) {
            URL::forceScheme('https');

            $appUrl = (string) config('app.url');

            if ($appUrl !== '') {
                URL::forceRootUrl($appUrl);
            }
        }

        // Length and a breach check, and nothing else. Demanding an upper
        // case letter, a digit and a symbol is what makes people write the
        // password on a note; NIST dropped composition rules for exactly that
        // reason. uncompromised() asks haveibeenpwned for the hash prefix and
        // passes when the service cannot be reached, so it never locks anyone
        // out. Outside production it is off, or every test would call out.
        Password::defaults(fn (): Password => app()->isProduction()
            ? Password::min(8)->uncompromised()
            : Password::min(8),
        );
    }

    /**
     * Register policies and the superadmin override.
     */
    protected function configureAuthorization(): void
    {
        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(Import::class, ImportPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        // A superadmin administers the whole platform, so every ability is
        // granted before the individual policies are consulted. Deactivated
        // accounts never pass, whatever their role.
        Gate::before(function (User $user): ?bool {
            if (! $user->is_active) {
                return false;
            }

            return $user->isSuperadmin() ? true : null;
        });
    }
}
