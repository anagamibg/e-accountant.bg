<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The password and the second factor.
 *
 * The screen is not behind a password wall: being sent to a separate page to
 * type a password before being shown anything is how a security screen stops
 * being opened at all. What still asks for the current password is the one
 * thing that changes the password.
 */
class SecurityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_security_screen_opens_without_asking_for_the_password_again(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $this->actingAs(User::factory()->client()->create())
            ->get(route('client.security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('canManageTwoFactor', true)
                ->where('twoFactorEnabled', false)
                ->where('links.update', route('client.user-password.update'))
            );
    }

    #[Test]
    public function the_screen_renders_without_two_factor_when_the_feature_is_off(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        config(['fortify.features' => []]);

        $this->actingAs(User::factory()->client()->create())
            ->get(route('client.security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('canManageTwoFactor', false)
                ->missing('twoFactorEnabled')
                ->missing('requiresConfirmation')
            );
    }

    #[Test]
    public function the_password_can_be_changed_and_the_reader_stays_where_they_were(): void
    {
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->from(route('accountant.security.edit'))
            ->put(route('accountant.user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('accountant.security.edit'));

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
    }

    /** The check that actually protects the password. */
    #[Test]
    public function the_current_password_has_to_be_right(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs($user)
            ->from(route('client.security.edit'))
            ->put(route('client.user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasErrors('current_password')
            ->assertRedirect(route('client.security.edit'));

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
    }
}
