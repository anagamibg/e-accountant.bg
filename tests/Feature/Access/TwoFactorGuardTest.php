<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The second factor is the control a stolen session must not be able to undo.
 *
 * The security screen itself opens without a password wall, and changing a
 * password asks for the current one. The routes that read the TOTP secret or
 * switch the factor off have no such check of their own, so they ask for the
 * password to have been confirmed.
 */
class TwoFactorGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    }

    #[Test]
    public function switching_the_second_factor_off_asks_for_the_password(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->delete(route('two-factor.disable'))
            ->assertRedirect(route('password.confirm'));
    }

    #[Test]
    public function switching_the_second_factor_on_asks_for_the_password(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->post(route('two-factor.enable'))
            ->assertRedirect(route('password.confirm'));
    }

    /**
     * The secret and the recovery codes survive a password change, so reading
     * them from a session alone would be persistent access.
     */
    #[Test]
    public function the_secret_and_the_recovery_codes_are_withheld_from_an_unconfirmed_session(): void
    {
        $user = User::factory()->accountant()->create();

        foreach (['two-factor.secret-key', 'two-factor.qr-code', 'two-factor.recovery-codes'] as $name) {
            $this->actingAs($user)
                ->getJson(route($name))
                ->assertStatus(423);
        }
    }

    /** Confirming the password once opens all of them for the session. */
    #[Test]
    public function a_confirmed_password_opens_the_second_factors_own_routes(): void
    {
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->post(route('two-factor.enable'))
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->getJson(route('two-factor.secret-key'))
            ->assertOk()
            ->assertJsonStructure(['secretKey']);
    }

    /**
     * The screen is still opened without being asked for anything: a door in
     * front of the door is how a security screen stops being opened at all.
     */
    #[Test]
    public function the_security_screen_still_opens_without_confirmation(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('accountant.security.edit'))
            ->assertOk();
    }

    /**
     * The recovery codes are asked for over XHR, which is answered with a 423
     * rather than the redirect that records where to return to. The confirm
     * screen remembers it instead, so confirming comes back to the screen
     * that asked rather than to the dashboard.
     */
    #[Test]
    public function confirming_the_password_returns_to_the_screen_that_asked(): void
    {
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->from(route('accountant.security.edit'))
            ->get(route('password.confirm'))
            ->assertOk();

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(route('accountant.security.edit'));
    }

    /** The referrer is the browser's word, so an address off this site is discarded. */
    #[Test]
    public function a_referrer_from_another_host_is_not_redirected_to(): void
    {
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->from('https://example.invalid/phish')
            ->get(route('password.confirm'))
            ->assertOk();

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(config('fortify.home'));
    }

    /**
     * Password confirmation is the sole step-up wall in front of the 2FA
     * secret and disable routes, so guessing it must be rate-limited.
     */
    #[Test]
    public function confirming_the_password_is_throttled(): void
    {
        $user = User::factory()->accountant()->create();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingAs($user)
                ->post(route('password.confirm.store'), ['password' => 'wrong-password'])
                ->assertSessionHasErrors('password');
        }

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'wrong-password'])
            ->assertStatus(429);
    }

    /**
     * Failed password confirmation attempts must appear in the audit trail
     * without ever recording the guessed secret.
     */
    #[Test]
    public function failed_password_confirmation_attempts_are_logged(): void
    {
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->post(route('password.confirm.store'), ['password' => 'super-wrong-guess'])
            ->assertSessionHasErrors('password');

        $activity = Activity::query()
            ->where('event', 'auth.password_confirm_failed')
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($user->is($activity->causer));
        $this->assertSame($user->email, $activity->properties->get('email'));
        $this->assertNotNull($activity->properties->get('ip'));
        $this->assertStringNotContainsString('super-wrong-guess', json_encode($activity->properties));
    }
}
