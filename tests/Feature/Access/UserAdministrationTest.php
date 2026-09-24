<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AccountInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staff and customers are administered on separate screens, and a superadmin
 * can rescue an account whose owner never got the invitation.
 */
class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        // Named, because the listing is ordered by name and the assertions
        // below read the first row.
        $this->superadmin = User::factory()->superadmin()->create(['name' => 'Superadmin Zero']);
    }

    #[Test]
    public function the_users_page_lists_only_staff(): void
    {
        $accountant = User::factory()->accountant()->create(['name' => 'Accountant One']);
        $client = User::factory()->client()->create(['name' => 'Client One']);

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.users.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('superadmin/users')
                ->where('variant', 'staff')
                ->has('users.data', 2) // the accountant and the superadmin
                ->whereContains('users.data.0.name', $accountant->name)
            );

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.users.index'))
            ->assertDontSee($client->name);
    }

    #[Test]
    public function the_clients_page_lists_only_customers(): void
    {
        $client = User::factory()->client()->create(['name' => 'Client One']);
        User::factory()->accountant()->create(['name' => 'Accountant One']);

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.clients.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('superadmin/users')
                ->where('variant', 'clients')
                ->has('users.data', 1)
                ->where('users.data.0.name', $client->name)
            );
    }

    #[Test]
    public function only_a_superadmin_reaches_the_clients_page(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('superadmin.clients.index'))
            ->assertForbidden();
    }

    #[Test]
    public function activating_an_account_verifies_it_and_switches_it_on(): void
    {
        Notification::fake();

        $user = User::factory()->client()->create([
            'email_verified_at' => null,
            'is_active' => false,
        ]);

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.activate', $user))
            ->assertSessionHas('success');

        $user->refresh();

        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->is_active);
        Notification::assertSentTo($user, AccountInvitation::class);
    }

    #[Test]
    public function activation_can_skip_the_invitation(): void
    {
        Notification::fake();

        $user = User::factory()->client()->create(['email_verified_at' => null]);

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.activate', $user), ['invite' => false]);

        $this->assertNotNull($user->refresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    #[Test]
    public function a_new_account_is_verified_when_confirmation_is_switched_off(): void
    {
        Notification::fake();
        Setting::put('require_email_verification', false);

        $this->actingAs($this->superadmin)->post(route('superadmin.users.store'), [
            'name' => 'New Client',
            'email' => 'new@example.test',
            'role' => UserRole::Client->value,
        ]);

        $this->assertNotNull(User::query()->firstWhere('email', 'new@example.test')->email_verified_at);
    }

    #[Test]
    public function a_new_account_must_confirm_when_the_setting_is_on(): void
    {
        Notification::fake();
        Setting::put('require_email_verification', true);

        $this->actingAs($this->superadmin)->post(route('superadmin.users.store'), [
            'name' => 'New Client',
            'email' => 'new@example.test',
            'role' => UserRole::Client->value,
        ]);

        $this->assertNull(User::query()->firstWhere('email', 'new@example.test')->email_verified_at);
    }

    #[Test]
    public function an_unverified_client_still_reads_their_dashboard_when_confirmation_is_off(): void
    {
        Setting::put('require_email_verification', false);

        $client = User::factory()->client()->create(['email_verified_at' => null]);
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($client)
            ->get(route('client.overview', $company))
            ->assertOk();
    }

    /**
     * The page reads a company count that only the list query eager loads,
     * which raised instead of falling back while strict mode was on.
     */
    #[Test]
    public function the_account_page_opens(): void
    {
        $user = User::factory()->client()->create();
        $company = Company::factory()->create();
        $company->users()->attach($user, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.users.show', $user))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('superadmin/user')
                ->where('user.companies_count', 1)
                ->where('mailEnabled', true)
                ->has('assignments', 1)
            );
    }

    #[Test]
    public function a_superadmin_can_set_a_password_for_someone(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update-password', $user), [
                'password' => 'a-carefully-chosen-one',
                'password_confirmation' => 'a-carefully-chosen-one',
            ])
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('a-carefully-chosen-one', $user->refresh()->password));
    }

    #[Test]
    public function a_password_set_for_someone_else_must_be_confirmed(): void
    {
        $user = User::factory()->client()->create();
        $original = $user->password;

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update-password', $user), [
                'password' => 'a-carefully-chosen-one',
                'password_confirmation' => 'a-different-one',
            ])
            ->assertSessionHasErrors('password');

        $this->assertSame($original, $user->refresh()->password);
    }

    #[Test]
    public function only_a_superadmin_may_set_someone_elses_password(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs(User::factory()->accountant()->create())
            ->patch(route('superadmin.users.update-password', $user), [
                'password' => 'a-carefully-chosen-one',
                'password_confirmation' => 'a-carefully-chosen-one',
            ])
            ->assertForbidden();
    }

    #[Test]
    public function an_unverified_client_is_stopped_when_confirmation_is_on(): void
    {
        Setting::put('require_email_verification', true);

        $client = User::factory()->client()->create(['email_verified_at' => null]);
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($client)
            ->get(route('client.overview', $company))
            ->assertRedirect(route('verification.notice'));
    }
}
