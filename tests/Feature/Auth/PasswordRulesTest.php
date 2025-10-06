<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the portal asks of a password.
 *
 * Length and a breach check, nothing else: composition rules are what make
 * people write the password on a note next to the screen.
 */
class PasswordRulesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function eight_plain_characters_are_enough(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $person = User::factory()->client()->create();

        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update-password', $person), [
                'password' => 'parolata',
                'password_confirmation' => 'parolata',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('parolata', $person->fresh()->password));
    }

    #[Test]
    public function a_shorter_password_is_refused(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $person = User::factory()->client()->create();

        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update-password', $person), [
                'password' => 'kratka',
                'password_confirmation' => 'kratka',
            ])
            ->assertSessionHasErrors('password');
    }

    /**
     * Laravel ships English validation messages only, so a Bulgarian screen
     * used to answer in English the moment anything was wrong.
     */
    #[Test]
    public function the_refusal_is_written_in_the_readers_language(): void
    {
        $superadmin = User::factory()->superadmin()->create(['locale' => 'bg']);
        $person = User::factory()->client()->create();

        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update-password', $person), [
                'password' => 'kratka',
                'password_confirmation' => 'kratka',
            ])
            ->assertSessionHasErrors([
                'password' => 'Паролата трябва да бъде поне 8 знака.',
            ]);
    }
}
