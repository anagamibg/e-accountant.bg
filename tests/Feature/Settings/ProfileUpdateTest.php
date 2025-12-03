<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Your own account, read and written from the area you are standing in.
 */
class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_profile_opens_in_the_area_the_reader_is_in(): void
    {
        $this->actingAs(User::factory()->client()->create())
            ->get(route('client.profile.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('settings/profile')
                ->where('links.update', route('client.profile.update'))
            );

        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('accountant.profile.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('links.update', route('accountant.profile.update'))
            );

        $this->actingAs(User::factory()->superadmin()->create())
            ->get(route('superadmin.profile.edit'))
            ->assertOk();
    }

    /** An area belongs to a role, and so does the account screen inside it. */
    #[Test]
    public function a_customer_cannot_open_the_account_screens_of_a_staff_area(): void
    {
        $this->actingAs(User::factory()->client()->create())
            ->get(route('accountant.profile.edit'))
            ->assertForbidden();
    }

    #[Test]
    public function the_old_address_forwards_into_the_reader_s_own_area(): void
    {
        $this->actingAs(User::factory()->client()->create())
            ->get('/settings/security')
            ->assertRedirect('/client/profile/security');

        $this->actingAs(User::factory()->accountant()->create())
            ->get('/settings')
            ->assertRedirect('/accountant/profile');

        $this->actingAs(User::factory()->superadmin()->create())
            ->get('/settings/appearance')
            ->assertRedirect('/superadmin/profile/appearance');
    }

    #[Test]
    public function the_profile_can_be_updated_and_comes_back_to_itself(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs($user)
            ->patch(route('client.profile.update'), [
                'name' => 'Иван Петров',
                'email' => 'ivan@example.test',
                'current_password' => 'password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('client.profile.edit'));

        $user->refresh();

        $this->assertSame('Иван Петров', $user->name);
        $this->assertSame('ivan@example.test', $user->email);
        $this->assertNull($user->email_verified_at, 'A new address is unconfirmed.');
    }

    #[Test]
    public function keeping_the_same_address_keeps_its_confirmation(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs($user)
            ->patch(route('client.profile.update'), [
                'name' => 'Иван Петров',
                'email' => $user->email,
            ])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    /**
     * Accounts belong to the accounting firm, not to the person using them,
     * so there is no self-service deletion to test.
     */
    #[Test]
    public function an_account_cannot_delete_itself(): void
    {
        $this->assertFalse(
            app('router')->has('client.profile.destroy'),
            'Self-service account deletion must stay unavailable.',
        );
    }

    #[Test]
    public function the_interface_language_can_be_changed(): void
    {
        $user = User::factory()->create(['locale' => 'en']);

        $this->actingAs($user)
            ->post(route('locale.update'), ['locale' => 'bg'])
            ->assertSessionHasNoErrors();

        $this->assertSame('bg', $user->refresh()->locale);
    }

    #[Test]
    public function an_unsupported_language_is_refused(): void
    {
        $user = User::factory()->create(['locale' => 'bg']);

        $this->actingAs($user)
            ->post(route('locale.update'), ['locale' => 'de'])
            ->assertSessionHasErrors('locale');

        $this->assertSame('bg', $user->refresh()->locale);
    }
}
