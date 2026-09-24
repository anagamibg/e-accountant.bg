<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `require_two_factor_for_admins`, once it means something.
 *
 * The switch tells a superadmin that staff must enrol a one-time-code app
 * before working with data. These are the tests that make that true: the
 * accounts that read every customer's books are held at their own security
 * screen until they have, and nobody else is asked for anything.
 */
class TwoFactorRequirementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
    }

    /** Off by default: nothing changes for a firm that has not asked for it. */
    #[Test]
    public function the_switch_is_off_until_the_firm_turns_it_on(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('accountant.companies.index'))
            ->assertOk();
    }

    #[Test]
    public function an_accountant_without_a_second_factor_is_held_at_their_security_screen(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $this->actingAs($accountant)
            ->get(route('accountant.companies.index'))
            ->assertRedirect(route('accountant.security.edit'));

        $this->actingAs($accountant)
            ->get(route('accountant.overview', $this->company))
            ->assertRedirect(route('accountant.security.edit'));
    }

    #[Test]
    public function a_superadmin_without_a_second_factor_is_held_at_their_own(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $this->actingAs(User::factory()->superadmin()->create())
            ->get(route('superadmin.dashboard'))
            ->assertRedirect(route('superadmin.security.edit'));
    }

    /**
     * The staff areas are not the only way to a customer's figures: the six
     * company screens are mounted under /client as well, and the guard would
     * be worth nothing if typing that address walked around it.
     */
    #[Test]
    public function the_client_area_is_no_way_around_it_for_staff(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $this->actingAs($accountant)
            ->get(route('client.overview', $this->company))
            ->assertRedirect(route('accountant.security.edit'));
    }

    /** Enrolment, and the way out, are on the other side of the guard. */
    #[Test]
    public function the_account_screens_stay_open(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $accountant = User::factory()->accountant()->create();

        $this->actingAs($accountant)->get(route('accountant.security.edit'))->assertOk();
        $this->actingAs($accountant)->get(route('accountant.profile.edit'))->assertOk();
        $this->actingAs($accountant)->post(route('logout'))->assertRedirect();
    }

    #[Test]
    public function enrolling_gives_the_companies_back(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $accountant = User::factory()->accountant()->withTwoFactor()->create();

        $this->actingAs($accountant)
            ->get(route('accountant.companies.index'))
            ->assertOk();
    }

    /** The switch is about the accounts that read every company, not customers. */
    #[Test]
    public function a_customer_is_never_asked_for_a_second_factor(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $client = User::factory()->client()->create();
        $this->company->users()->attach($client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        // One company, so the list forwards straight into it.
        $this->actingAs($client)
            ->get(route('client.home'))
            ->assertRedirect(route('client.overview', $this->company));

        $this->actingAs($client)->get(route('client.overview', $this->company))->assertOk();
    }

    /**
     * An impersonated session was authorised by the superadmin who started
     * it, and the person sitting there could not enrol on somebody else's
     * account anyway — least of all stop the impersonation if they were held
     * at a screen belonging to the account they are borrowing.
     */
    #[Test]
    public function an_impersonated_session_is_let_through(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $superadmin = User::factory()->superadmin()->withTwoFactor()->create();
        $accountant = User::factory()->accountant()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))->assertOk();
        $this->delete(route('impersonate.stop'))->assertRedirect(route('superadmin.users.index'));
    }

    /** The screen says why the rest of the portal is closed. */
    #[Test]
    public function the_security_screen_says_the_second_factor_is_owed(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('accountant.security.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('twoFactorRequired', true));

        $this->actingAs(User::factory()->client()->create())
            ->get(route('client.security.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('twoFactorRequired', false));
    }
}
