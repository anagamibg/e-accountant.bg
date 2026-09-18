<?php

namespace Tests\Feature;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The portal has no shared landing screen: every account is sent to the area
 * that matches its role.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function guests_are_redirected_to_the_sign_in_page(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    #[Test]
    public function a_client_lands_in_their_company_area(): void
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($client)
            ->get(route('dashboard'))
            ->assertRedirect(route('client.home'));
    }

    #[Test]
    public function an_accountant_lands_on_their_company_list(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('dashboard'))
            ->assertRedirect(route('accountant.companies.index'));
    }

    #[Test]
    public function a_superadmin_lands_on_the_administration_dashboard(): void
    {
        $this->actingAs(User::factory()->superadmin()->create())
            ->get(route('dashboard'))
            ->assertRedirect(route('superadmin.dashboard'));
    }

    #[Test]
    public function a_client_with_one_company_is_taken_straight_to_its_overview(): void
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($client)
            ->get(route('client.home'))
            ->assertRedirect(route('client.overview', $company));
    }

    #[Test]
    public function a_client_with_several_companies_is_asked_to_choose(): void
    {
        $client = User::factory()->client()->create();

        foreach (Company::factory()->count(2)->create() as $company) {
            $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);
        }

        $this->actingAs($client)
            ->get(route('client.home'))
            ->assertOk();
    }
}
