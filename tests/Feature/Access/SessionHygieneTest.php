<?php

namespace Tests\Feature\Access;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\EmailChanged;
use App\Support\TwoFactorChallenge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * What a session is worth once the account behind it has changed.
 *
 * Changing a password is what somebody does when they think a session of
 * theirs was taken; a deactivated account should never have got one at all.
 */
class SessionHygieneTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function changing_your_password_ends_your_other_sessions(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->accountant()->create();
        $elsewhere = 'a-session-somewhere-else';

        DB::table('sessions')->insert([
            [
                'id' => $elsewhere,
                'user_id' => $user->getKey(),
                'ip_address' => '203.0.113.7',
                'user_agent' => 'stolen',
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ],
            [
                'id' => 'a-session-of-somebody-elses',
                'user_id' => User::factory()->client()->create()->getKey(),
                'ip_address' => '203.0.113.8',
                'user_agent' => 'innocent',
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ],
        ]);

        $this->actingAs($user)
            ->from(route('accountant.security.edit'))
            ->put(route('accountant.user-password.update'), [
                'current_password' => 'password',
                'password' => 'a-brand-new-password',
                'password_confirmation' => 'a-brand-new-password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => $elsewhere]);
        $this->assertDatabaseHas('sessions', ['id' => 'a-session-of-somebody-elses']);
    }

    /**
     * EnsureAccountIsActive ejects a deactivated account on its next request,
     * which is one request too late: by then it has a session, a login stamp
     * and an entry in the trail the firm reads to answer whether somebody has
     * ever used the portal.
     */
    #[Test]
    public function a_deactivated_account_never_finishes_signing_in(): void
    {
        $user = User::factory()->accountant()->inactive()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull($user->refresh()->last_login_at);
        $this->assertDatabaseMissing('activity_log', ['event' => 'auth.login']);
    }

    #[Test]
    public function a_live_account_still_signs_in(): void
    {
        $user = User::factory()->accountant()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->refresh()->last_login_at);
    }

    #[Test]
    public function a_wrong_password_is_still_refused(): void
    {
        $user = User::factory()->accountant()->create();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'not-the-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    /**
     * Recovering a forgotten or compromised password must end every open
     * session for that account, just like changing it from security settings
     * or having a superadmin replace it.
     */
    #[Test]
    public function resetting_a_password_ends_all_active_sessions(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->accountant()->create();
        $other = User::factory()->client()->create();

        DB::table('sessions')->insert([
            [
                'id' => 'stolen-victim-session',
                'user_id' => $user->getKey(),
                'ip_address' => '203.0.113.10',
                'user_agent' => 'attacker',
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ],
            [
                'id' => 'unrelated-other-session',
                'user_id' => $other->getKey(),
                'ip_address' => '203.0.113.11',
                'user_agent' => 'innocent',
                'payload' => '',
                'last_activity' => now()->getTimestamp(),
            ],
        ]);

        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'a-fresh-password-123',
            'password_confirmation' => 'a-fresh-password-123',
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $this->assertDatabaseMissing('sessions', ['id' => 'stolen-victim-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'unrelated-other-session']);
    }

    /**
     * Deactivating an account must invalidate its remember-me token as well as
     * its database sessions. Otherwise presenting the old recaller cookie logs
     * the deactivated user in long enough to stamp last_login_at and write
     * auth.login, and silently signs them back in if the account is later
     * re-enabled.
     */
    #[Test]
    public function deactivating_an_account_invalidates_its_remember_me_cookie(): void
    {
        $user = User::factory()->accountant()->create();
        $superadmin = User::factory()->superadmin()->create();

        $loginResponse = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertSessionHasNoErrors();

        $recallerName = Auth::guard('web')->getRecallerName();
        $recallerCookie = collect($loginResponse->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === $recallerName);

        $this->assertNotNull($recallerCookie, 'Remember-me sign-in should issue a recaller cookie.');

        // Clear the login evidence from the legitimate sign-in so we can detect
        // whether replaying the recaller after deactivation pollutes them.
        $user->forceFill(['last_login_at' => null, 'last_login_ip' => null])->saveQuietly();
        DB::table('activity_log')->where('event', 'auth.login')->delete();

        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'locale' => $user->locale,
                'is_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($user->refresh()->remember_token);

        // Replay only the stolen/retained remember-me cookie without a session.
        $this->actingAsGuest();
        $this->flushSession();

        $this->withUnencryptedCookie($recallerName, (string) $recallerCookie->getValue())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull($user->refresh()->last_login_at);
        $this->assertDatabaseMissing('activity_log', [
            'event' => 'auth.login',
            'causer_id' => $user->getKey(),
        ]);

        // Even if the account is later re-activated, the pre-suspension cookie
        // must not silently authenticate the user without password and 2FA.
        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'locale' => $user->locale,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAsGuest();
        $this->flushSession();

        $this->withUnencryptedCookie($recallerName, (string) $recallerCookie->getValue())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /**
     * Defence in depth: even if a deactivated account still holds an older
     * remember_token in the database, RecordSuccessfulLogin must never stamp
     * last_login_at or write an auth.login row for it.
     */
    #[Test]
    public function a_deactivated_account_with_a_stale_remember_token_does_not_pollute_login_records(): void
    {
        $user = User::factory()->accountant()->create();

        $loginResponse = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertSessionHasNoErrors();

        $recallerName = Auth::guard('web')->getRecallerName();
        $recallerCookie = collect($loginResponse->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === $recallerName);

        $this->assertNotNull($recallerCookie);

        // Simulate a user deactivated directly without clearing remember_token.
        $user->forceFill([
            'is_active' => false,
            'last_login_at' => null,
            'last_login_ip' => null,
        ])->saveQuietly();
        DB::table('activity_log')->where('event', 'auth.login')->delete();

        $this->actingAsGuest();
        $this->flushSession();

        $this->withUnencryptedCookie($recallerName, (string) $recallerCookie->getValue())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull($user->refresh()->last_login_at);
        $this->assertDatabaseMissing('activity_log', [
            'event' => 'auth.login',
            'causer_id' => $user->getKey(),
        ]);
    }

    /**
     * A stolen session must not be able to swap the account email without the
     * current password, otherwise the attacker can reset the password to one
     * they control and defeat two-factor confirmation.
     */
    #[Test]
    public function changing_the_profile_email_requires_the_current_password(): void
    {
        Notification::fake();

        $user = User::factory()->accountant()->withTwoFactor()->create();
        $originalEmail = $user->email;

        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'attacker@example.test',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertSame($originalEmail, $user->refresh()->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseMissing('activity_log', ['event' => 'profile.email_changed']);
        Notification::assertNothingSent();

        // A wrong password is also refused.
        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'attacker@example.test',
                'current_password' => 'wrong-password',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertSame($originalEmail, $user->refresh()->email);
    }

    #[Test]
    public function changing_the_profile_email_with_the_current_password_is_audited_and_notifies_the_old_address(): void
    {
        Notification::fake();

        $user = User::factory()->accountant()->create();
        $previousEmail = $user->email;

        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'new-address@example.test',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('accountant.profile.edit'));

        $this->assertSame('new-address@example.test', $user->refresh()->email);
        $this->assertNull($user->email_verified_at);

        $activity = Activity::query()
            ->where('event', 'profile.email_changed')
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($user->is($activity->causer));
        $this->assertTrue($user->is($activity->subject));
        $this->assertSame($previousEmail, $activity->properties->get('old_email'));
        $this->assertSame('new-address@example.test', $activity->properties->get('new_email'));

        Notification::assertSentTo(
            new AnonymousNotifiable,
            EmailChanged::class,
            fn (EmailChanged $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === $previousEmail,
        );
    }

    #[Test]
    public function updating_only_the_profile_name_does_not_ask_for_the_current_password(): void
    {
        Notification::fake();

        $user = User::factory()->client()->create();

        $this->actingAs($user)
            ->patch(route('client.profile.update'), [
                'name' => 'Ново Име',
                'email' => $user->email,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('client.profile.edit'));

        $this->assertSame('Ново Име', $user->refresh()->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseMissing('activity_log', ['event' => 'profile.email_changed']);
        Notification::assertNothingSent();
    }

    /**
     * AuthenticateSession catches a password reset even outside the database
     * session driver (or if a session row survived in flight).
     */
    #[Test]
    public function an_existing_session_is_logged_out_after_a_password_reset(): void
    {
        $user = User::factory()->accountant()->create();

        // Populate password_hash_web in the active session via a real visit.
        $this->actingAs($user)
            ->get(route('accountant.companies.index'))
            ->assertOk();

        // Simulate a password reset from another browser/guest client.
        $user->forceFill(['password' => Hash::make('replaced-via-reset')])->save();

        $this->get(route('accountant.companies.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /**
     * With AuthenticateSession enabled, impersonating a user with a different
     * password hash must still transition cleanly in both directions.
     */
    #[Test]
    public function impersonation_works_across_accounts_with_different_passwords(): void
    {
        $superadmin = User::factory()->superadmin()->create([
            'password' => Hash::make('superadmin-secret-1'),
        ]);
        $accountant = User::factory()->accountant()->create([
            'password' => Hash::make('accountant-secret-2'),
        ]);

        $this->actingAs($superadmin)
            ->get(route('superadmin.users.index'))
            ->assertOk();

        $this->post(route('superadmin.users.impersonate', $accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))
            ->assertOk();

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $this->get(route('superadmin.users.index'))
            ->assertOk();
    }

    #[Test]
    public function email_change_alert_is_logged_in_notification_logs_and_respects_mail_switch(): void
    {
        Mail::fake();

        $user = User::factory()->accountant()->create();
        $previousEmail = $user->email;

        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'second@example.test',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $log = NotificationLog::query()->where('type', 'profile.email_changed')->sole();
        $this->assertSame($user->getKey(), $log->user_id);
        $this->assertSame($previousEmail, $log->recipient);
        $this->assertSame(NotificationLog::STATUS_SENT, $log->status);

        Setting::put('email_enabled', false);

        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'third@example.test',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, NotificationLog::query()->where('type', 'profile.email_changed')->count());
    }

    #[Test]
    public function profile_updates_are_throttled(): void
    {
        $user = User::factory()->accountant()->create();

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->actingAs($user)
                ->patch(route('accountant.profile.update'), [
                    'name' => $user->name,
                    'email' => "attempt{$attempt}@example.test",
                    'current_password' => 'wrong-password',
                ])
                ->assertSessionHasErrors('current_password');
        }

        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'attempt7@example.test',
                'current_password' => 'wrong-password',
            ])
            ->assertStatus(429);
    }

    /**
     * A pending 2FA challenge started with an older password must be rejected
     * once the password is changed (via superadmin override or self-service
     * update) or 2FA is reset — for both TOTP and recovery codes, HTML and JSON,
     * GET and POST — without consuming recovery codes or creating a session or
     * recaller cookie.
     */
    #[Test]
    public function a_pending_two_factor_challenge_does_not_survive_password_override_or_change(): void
    {
        config(['session.driver' => 'database']);

        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $superadmin = User::factory()->superadmin()->create();
        $user = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-a', 'recovery-code-b'])),
            'two_factor_confirmed_at' => now(),
            'remember_token' => null,
        ]);

        // Step 1: pass password verification with remember=true to populate login.id.
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
        $this->assertSame($user->getKey(), session('login.id'));

        // Capture the pending guest session keys so we can execute the real
        // superadmin HTTP override in a separate session and replay the pending
        // guest challenge afterward.
        $pendingSession = [
            'login.id' => session('login.id'),
            'login.remember' => session('login.remember'),
            TwoFactorChallenge::PASSWORD_HASH_KEY => session(TwoFactorChallenge::PASSWORD_HASH_KEY),
            TwoFactorChallenge::EXPIRES_AT_KEY => session(TwoFactorChallenge::EXPIRES_AT_KEY),
        ];

        $this->flushSession();
        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update-password', $user), [
                'password' => 'brand-new-secret-password',
                'password_confirmation' => 'brand-new-secret-password',
            ])
            ->assertSessionHas('success');

        // Step 2: submit a valid TOTP code from the pending guest session.
        $this->actingAsGuest();
        $this->flushSession();
        $challengeResponse = $this->withSession($pendingSession)
            ->post(route('two-factor.login.store'), [
                'code' => $google2fa->getCurrentOtp($secret),
            ]);

        $challengeResponse->assertRedirect(route('login'));
        $challengeResponse->assertSessionHasErrors(Fortify::username());
        $this->assertGuest();
        $this->assertNull(session('login.id'));
        $this->assertNull(session('login.remember'));
        $this->assertNull(session(TwoFactorChallenge::PASSWORD_HASH_KEY));
        $this->assertNull(session(TwoFactorChallenge::EXPIRES_AT_KEY));
        $this->assertNull($user->refresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->getKey()]);

        $recallerName = Auth::guard('web')->getRecallerName();
        $recallerCookie = collect($challengeResponse->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === $recallerName);
        $this->assertNull($recallerCookie);

        // Repeat with a real self-service password change and a valid recovery code,
        // verifying the recovery code is never consumed.
        $this->flushSession();
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'brand-new-secret-password',
            'remember' => 'on',
        ])->assertRedirect(route('two-factor.login'));

        $secondPendingSession = [
            'login.id' => session('login.id'),
            'login.remember' => session('login.remember'),
            TwoFactorChallenge::PASSWORD_HASH_KEY => session(TwoFactorChallenge::PASSWORD_HASH_KEY),
            TwoFactorChallenge::EXPIRES_AT_KEY => session(TwoFactorChallenge::EXPIRES_AT_KEY),
        ];

        $this->flushSession();
        $this->actingAs($user)
            ->from(route('accountant.security.edit'))
            ->put(route('accountant.user-password.update'), [
                'current_password' => 'brand-new-secret-password',
                'password' => 'third-secret-password',
                'password_confirmation' => 'third-secret-password',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAsGuest();
        $this->flushSession();
        $this->withSession($secondPendingSession)
            ->post(route('two-factor.login.store'), [
                'recovery_code' => 'recovery-code-a',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(Fortify::username());

        $this->assertGuest();
        $this->assertNull($user->refresh()->remember_token);
        $this->assertContains('recovery-code-a', $user->recoveryCodes());

        // GET /two-factor-challenge with an invalidated pending session redirects
        // cleanly to /login without validation errors and clears all 4 keys.
        $this->flushSession();
        $this->withSession($secondPendingSession)
            ->get(route('two-factor.login'))
            ->assertRedirect(route('login'))
            ->assertSessionHasNoErrors();

        $this->assertNull(session('login.id'));
        $this->assertNull(session(TwoFactorChallenge::PASSWORD_HASH_KEY));
        $this->assertNull(session(TwoFactorChallenge::EXPIRES_AT_KEY));

        // JSON POST /two-factor-challenge returns 422 validation error on email.
        $this->flushSession();
        $this->withSession($secondPendingSession)
            ->postJson(route('two-factor.login.store'), [
                'code' => $google2fa->getCurrentOtp($secret),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(Fortify::username());
        $this->assertGuest();

        // Tampered session with only login.id (missing fingerprint/expiry) fails closed.
        $this->flushSession();
        $this->withSession(['login.id' => $user->getKey()])
            ->post(route('two-factor.login.store'), [
                'code' => $google2fa->getCurrentOtp($secret),
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(Fortify::username());
        $this->assertGuest();

        // Resetting 2FA via superadmin while a challenge is pending also invalidates it.
        $this->flushSession();
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'third-secret-password',
        ])->assertRedirect(route('two-factor.login'));

        $thirdPendingSession = [
            'login.id' => session('login.id'),
            'login.remember' => session('login.remember'),
            TwoFactorChallenge::PASSWORD_HASH_KEY => session(TwoFactorChallenge::PASSWORD_HASH_KEY),
            TwoFactorChallenge::EXPIRES_AT_KEY => session(TwoFactorChallenge::EXPIRES_AT_KEY),
        ];

        $this->flushSession();
        $this->actingAs($superadmin)
            ->delete(route('superadmin.users.reset-two-factor', $user))
            ->assertSessionHas('success');

        $this->actingAsGuest();
        $this->flushSession();
        $this->withSession($thirdPendingSession)
            ->post(route('two-factor.login.store'), [
                'code' => $google2fa->getCurrentOtp($secret),
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(Fortify::username());
        $this->assertGuest();
    }

    /**
     * Deactivating, soft-deleting, or letting a 2FA challenge expire past its
     * TTL must reject the challenge without creating an authenticated session
     * or minting a remember_token / recaller cookie, while valid challenges
     * within the TTL succeed for both TOTP and recovery codes (with and without
     * remember-me) and clear challenge metadata from the session.
     */
    #[Test]
    public function a_pending_two_factor_challenge_does_not_survive_deactivation_or_expiry(): void
    {
        config(['session.driver' => 'database']);

        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $user = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1', 'recovery-code-2'])),
            'two_factor_confirmed_at' => now(),
            'remember_token' => null,
        ]);

        // Deactivation case.
        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertRedirect(route('two-factor.login'));

        $user->forceFill(['is_active' => false])->save();

        $response = $this->post(route('two-factor.login.store'), [
            'code' => $google2fa->getCurrentOtp($secret),
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors(Fortify::username());
        $this->assertGuest();
        $this->assertNull($user->refresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->getKey()]);

        $recallerName = Auth::guard('web')->getRecallerName();
        $this->assertNull(
            collect($response->headers->getCookies())
                ->first(fn ($cookie): bool => $cookie->getName() === $recallerName),
        );

        // Re-activate and test TTL boundary: 10m + 1s fails, 9m succeeds.
        $user->forceFill(['is_active' => true])->save();

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertRedirect(route('two-factor.login'));

        $this->travel(TwoFactorChallenge::TTL_SECONDS + 1)->seconds();

        $expiredResponse = $this->post(route('two-factor.login.store'), [
            'code' => $google2fa->getCurrentOtp($secret),
        ]);
        $expiredResponse->assertRedirect(route('login'))
            ->assertSessionHasErrors(Fortify::username());
        $this->assertGuest();
        $this->assertNull(session('login.id'));
        $this->assertNull($user->refresh()->remember_token);
        $this->assertNull(
            collect($expiredResponse->headers->getCookies())
                ->first(fn ($cookie): bool => $cookie->getName() === $recallerName),
        );

        $this->travelBack();

        // Soft-deletion case with remember=true on a fresh user.
        $this->flushSession();
        $softDeletedUser = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-3'])),
            'two_factor_confirmed_at' => now(),
            'remember_token' => null,
        ]);

        $this->post(route('login.store'), [
            'email' => $softDeletedUser->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertRedirect(route('two-factor.login'));

        $softDeletedUser->delete();

        $deletedResponse = $this->post(route('two-factor.login.store'), [
            'code' => $google2fa->getCurrentOtp($secret),
        ]);
        $deletedResponse->assertRedirect(route('login'))
            ->assertSessionHasErrors(Fortify::username());

        $this->assertGuest();
        $this->assertNull(session('login.id'));
        $this->assertNull($softDeletedUser->refresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $softDeletedUser->getKey()]);
        $this->assertNull(
            collect($deletedResponse->headers->getCookies())
                ->first(fn ($cookie): bool => $cookie->getName() === $recallerName),
        );
    }

    /**
     * A valid 2FA challenge within the TTL succeeds with a recovery code and
     * remember=true, issues a recaller cookie, rotates the recovery code, and
     * clears challenge metadata from the session.
     */
    #[Test]
    public function a_valid_two_factor_challenge_within_ttl_succeeds_with_recovery_code_and_remember_me(): void
    {
        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $user = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1', 'recovery-code-2'])),
            'two_factor_confirmed_at' => now(),
            'remember_token' => null,
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertRedirect(route('two-factor.login'));

        $this->travel(9)->minutes();

        $rememberedResponse = $this->post(route('two-factor.login.store'), [
            'recovery_code' => 'recovery-code-1',
        ]);
        $rememberedResponse->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session(TwoFactorChallenge::PASSWORD_HASH_KEY));
        $this->assertNull(session(TwoFactorChallenge::EXPIRES_AT_KEY));
        $this->assertNotNull($user->refresh()->remember_token);

        $recallerName = Auth::guard('web')->getRecallerName();
        $this->assertNotNull(
            collect($rememberedResponse->headers->getCookies())
                ->first(fn ($cookie): bool => $cookie->getName() === $recallerName),
        );
        $this->assertNotContains('recovery-code-1', $user->recoveryCodes());

        $this->travelBack();
    }

    /**
     * Failed 2FA challenge guesses must be audited alongside auth.failed and
     * auth.password_confirm_failed without leaking the submitted code, and a
     * valid TOTP code with remember=false signs in without issuing a recaller.
     */
    #[Test]
    public function failed_two_factor_challenge_attempts_are_recorded_in_the_audit_log(): void
    {
        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $user = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
            'remember_token' => null,
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), [
            'code' => '000000',
        ])->assertSessionHasErrors('code');

        $activity = Activity::query()
            ->where('event', 'auth.two_factor_failed')
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($user->is($activity->causer));
        $this->assertSame($user->email, $activity->properties->get('email'));
        $this->assertNotEmpty($activity->properties->get('ip'));
        $this->assertStringNotContainsString('000000', (string) json_encode($activity->properties));

        // Valid TOTP code with remember=false signs the user in cleanly without
        // setting a remember_token or recaller cookie.
        $loginResponse = $this->post(route('two-factor.login.store'), [
            'code' => $google2fa->getCurrentOtp($secret),
        ]);
        $loginResponse->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->refresh()->remember_token);
        $this->assertNull(session(TwoFactorChallenge::PASSWORD_HASH_KEY));
        $this->assertNull(session(TwoFactorChallenge::EXPIRES_AT_KEY));
        $recallerName = Auth::guard('web')->getRecallerName();
        $this->assertNull(
            collect($loginResponse->headers->getCookies())
                ->first(fn ($cookie): bool => $cookie->getName() === $recallerName),
        );
    }

    /**
     * Self-service password/email changes, superadmin password/email overrides,
     * deactivations, and deletions must revoke any outstanding reset or
     * invitation tokens so old links cannot overwrite the rotated credential.
     */
    #[Test]
    public function password_reset_tokens_are_revoked_on_password_change_override_deactivation_and_deletion(): void
    {
        Notification::fake();

        $superadmin = User::factory()->superadmin()->create();
        $user = User::factory()->accountant()->create();

        // 1. Self-service password change revokes outstanding token.
        $tokenAfterSelfChange = Password::broker()->createToken($user);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);

        $this->actingAs($user)
            ->from(route('accountant.security.edit'))
            ->put(route('accountant.user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-self-password-1',
                'password_confirmation' => 'new-self-password-1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $tokenAfterSelfChange,
            'email' => $user->email,
            'password' => 'attacker-password-1',
            'password_confirmation' => 'attacker-password-1',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('new-self-password-1', $user->refresh()->password));

        // 2. Self-service email change revokes token bound to the previous email.
        $previousEmail = $user->email;
        $tokenBeforeSelfEmailChange = Password::broker()->createToken($user);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $previousEmail]);

        $this->flushSession();
        $this->actingAs($user)
            ->patch(route('accountant.profile.update'), [
                'name' => $user->name,
                'email' => 'renamed-self@example.test',
                'current_password' => 'new-self-password-1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $previousEmail]);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $tokenBeforeSelfEmailChange,
            'email' => $previousEmail,
            'password' => 'attacker-password-email-1',
            'password_confirmation' => 'attacker-password-email-1',
        ])->assertSessionHasErrors('email');

        // 3. Superadmin email change (keeping is_active=true) revokes old email token.
        $user->refresh();
        $emailBeforeAdminRename = $user->email;
        $tokenBeforeAdminRename = Password::broker()->createToken($user);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $emailBeforeAdminRename]);

        $this->flushSession();
        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update', $user), [
                'name' => $user->name,
                'email' => 'renamed-admin@example.test',
                'role' => $user->role->value,
                'locale' => $user->locale,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $emailBeforeAdminRename]);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $tokenBeforeAdminRename,
            'email' => $emailBeforeAdminRename,
            'password' => 'attacker-password-email-2',
            'password_confirmation' => 'attacker-password-email-2',
        ])->assertSessionHasErrors('email');

        // 4. Superadmin password override revokes outstanding token.
        $user->refresh();
        $tokenAfterAdminOverride = Password::broker()->createToken($user);

        $this->flushSession();
        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update-password', $user), [
                'password' => 'admin-chosen-password-2',
                'password_confirmation' => 'admin-chosen-password-2',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $tokenAfterAdminOverride,
            'email' => $user->email,
            'password' => 'attacker-password-2',
            'password_confirmation' => 'attacker-password-2',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('admin-chosen-password-2', $user->refresh()->password));

        // 5. Superadmin deactivation revokes outstanding token.
        $tokenBeforeDeactivation = Password::broker()->createToken($user);

        $this->flushSession();
        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update', $user), [
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'locale' => $user->locale,
                'is_active' => false,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $tokenBeforeDeactivation,
            'email' => $user->email,
            'password' => 'attacker-password-3',
            'password_confirmation' => 'attacker-password-3',
        ])->assertSessionHasErrors('email');

        // 6. Superadmin deletion revokes outstanding token and rejects redemption.
        $toDelete = User::factory()->client()->create();
        $tokenBeforeDelete = Password::broker()->createToken($toDelete);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $toDelete->email]);

        $this->flushSession();
        $this->actingAs($superadmin)
            ->delete(route('superadmin.users.destroy', $toDelete))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $toDelete->email]);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $tokenBeforeDelete,
            'email' => $toDelete->email,
            'password' => 'attacker-password-4',
            'password_confirmation' => 'attacker-password-4',
        ])->assertSessionHasErrors('email');
    }

    /**
     * A deactivated account must never be able to request a new password reset
     * token, receive an invitation, or redeem an existing token; POST /forgot-password
     * must return the exact same response as for a nonexistent address (no new
     * enumeration oracle), and ResetUserPassword::reset() enforces defense in depth.
     */
    #[Test]
    public function deactivated_accounts_cannot_request_or_redeem_password_reset_tokens(): void
    {
        Notification::fake();

        $superadmin = User::factory()->superadmin()->create();
        $inactive = User::factory()->client()->inactive()->create([
            'remember_token' => null,
        ]);
        $originalPassword = $inactive->password;

        // Compare forgot-password response (status, redirect Location, status flash,
        // and exact email error messages) for nonexistent vs inactive account.
        $nonexistentResponse = $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => 'does-not-exist@example.test']);
        $nonexistentResponse->assertSessionHasErrors('email');
        $nonexistentStatus = $nonexistentResponse->getStatusCode();
        $nonexistentLocation = $nonexistentResponse->headers->get('Location');
        $nonexistentFlashStatus = session('status');
        $nonexistentErrors = session('errors');

        $this->flushSession();

        $inactiveResponse = $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $inactive->email]);
        $inactiveResponse->assertSessionHasErrors('email');

        $this->assertSame($nonexistentStatus, $inactiveResponse->getStatusCode());
        $this->assertSame($nonexistentLocation, $inactiveResponse->headers->get('Location'));
        $this->assertSame($nonexistentFlashStatus, session('status'));
        $this->assertEquals($nonexistentErrors, session('errors'));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $inactive->email]);
        Notification::assertNothingSent();

        // Superadmin cannot send an invitation to a deactivated account.
        $this->flushSession();
        $this->actingAs($superadmin)
            ->post(route('superadmin.users.invite', $inactive))
            ->assertForbidden();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $inactive->email]);
        Notification::assertNothingSent();

        // Even if a token row already exists in password_reset_tokens for a
        // deactivated user, POST /reset-password must refuse it without mutating
        // users.password or users.remember_token.
        $token = Password::broker()->createToken($inactive);

        $this->actingAsGuest();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $inactive->email,
            'password' => 'attempted-takeover-password',
            'password_confirmation' => 'attempted-takeover-password',
        ])->assertSessionHasErrors('email');

        $inactive->refresh();
        $this->assertSame($originalPassword, $inactive->password);
        $this->assertNull($inactive->remember_token);

        // Defense in depth: invoking ResetUserPassword::reset() directly on a
        // deactivated or soft-deleted user also refuses to mutate credentials.
        $resetter = app(ResetUserPassword::class);

        try {
            $resetter->reset($inactive, [
                'password' => 'direct-reset-attempt',
                'password_confirmation' => 'direct-reset-attempt',
            ]);
            $this->fail('Expected ValidationException when resetting password for an inactive user.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertSame($originalPassword, $inactive->refresh()->password);

        $deleted = User::factory()->client()->create();
        $deletedOriginalPassword = $deleted->password;
        $deleted->delete();

        try {
            $resetter->reset($deleted, [
                'password' => 'direct-reset-attempt',
                'password_confirmation' => 'direct-reset-attempt',
            ]);
            $this->fail('Expected ValidationException when resetting password for a soft-deleted user.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('email', $exception->errors());
        }

        $this->assertSame($deletedOriginalPassword, $deleted->refresh()->password);
    }

    /**
     * All auth, impersonation, and Fortify routes must remain serializable for
     * production `php artisan route:cache`.
     */
    #[Test]
    public function registered_auth_and_impersonation_routes_are_cache_serializable(): void
    {
        foreach (['login', 'login.store', 'logout', 'two-factor.login', 'two-factor.login.store', 'impersonate.stop'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "Expected route [{$name}] to be registered.");

            $clone = clone $route;
            $clone->prepareForSerialization();
            $this->assertIsString(serialize($clone));
        }
    }
}
