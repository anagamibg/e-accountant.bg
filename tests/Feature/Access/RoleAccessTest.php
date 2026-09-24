<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The access matrix: who may open which area, and who may see whose figures.
 *
 * These are the tests that stop one customer's accounts appearing in another
 * customer's dashboard.
 */
class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    /** The landing page is the only thing a guest is shown. */
    #[Test]
    public function guests_are_sent_to_the_sign_in_screen(): void
    {
        $this->get(route('accountant.companies.index'))->assertRedirect(route('login'));
        $this->get(route('superadmin.dashboard'))->assertRedirect(route('login'));
        $this->get(route('client.home'))->assertRedirect(route('login'));
    }

    #[Test]
    public function a_client_cannot_open_the_accountant_area(): void
    {
        $this->actingAs(User::factory()->client()->create())
            ->get(route('accountant.companies.index'))
            ->assertForbidden();
    }

    #[Test]
    public function a_client_cannot_open_the_administration_area(): void
    {
        $this->actingAs(User::factory()->client()->create())
            ->get(route('superadmin.dashboard'))
            ->assertForbidden();
    }

    #[Test]
    public function an_accountant_cannot_open_the_administration_area(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('superadmin.users.index'))
            ->assertForbidden();
    }

    #[Test]
    public function a_superadmin_may_open_every_area(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->get(route('superadmin.dashboard'))->assertOk();
        $this->actingAs($superadmin)->get(route('accountant.companies.index'))->assertOk();
    }

    #[Test]
    public function a_client_cannot_read_a_company_they_are_not_attached_to(): void
    {
        $client = User::factory()->client()->create();
        $other = Company::factory()->create();

        $this->actingAs($client)
            ->get(route('client.overview', $other))
            ->assertForbidden();
    }

    #[Test]
    public function a_client_reads_the_company_they_are_attached_to(): void
    {
        [$client, $company] = $this->clientWithCompany();

        $this->actingAs($client)
            ->get(route('client.overview', $company))
            ->assertOk();
    }

    #[Test]
    public function an_accountant_only_sees_companies_assigned_to_them(): void
    {
        $accountant = User::factory()->accountant()->create();
        $mine = Company::factory()->create();
        $theirs = Company::factory()->create();

        $mine->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->actingAs($accountant)
            ->get(route('accountant.companies.show', $mine))
            ->assertOk();

        $this->actingAs($accountant)
            ->get(route('accountant.companies.show', $theirs))
            ->assertForbidden();
    }

    #[Test]
    public function a_client_attached_to_a_company_may_not_upload_to_it(): void
    {
        [$client, $company] = $this->clientWithCompany();

        $this->actingAs($client)
            ->get(route('accountant.imports.create', $company))
            ->assertForbidden();
    }

    #[Test]
    public function a_deactivated_account_is_signed_out(): void
    {
        [$client, $company] = $this->clientWithCompany();
        $client->forceFill(['is_active' => false])->save();

        $this->actingAs($client)
            ->get(route('client.overview', $company))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    #[Test]
    public function a_superadmin_may_not_impersonate_another_superadmin(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $target = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $target))
            ->assertForbidden();
    }

    #[Test]
    public function impersonation_switches_the_session_and_can_be_reversed(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        [$client, $company] = $this->clientWithCompany();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $client))
            ->assertRedirect(route('client.home'));

        $this->assertAuthenticatedAs($client);
        $this->assertSame($superadmin->id, session('impersonator_id'));

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertAuthenticatedAs($superadmin);
        $this->assertNull(session('impersonator_id'));
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function clientWithCompany(): array
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();

        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        return [$client, $company];
    }
}
