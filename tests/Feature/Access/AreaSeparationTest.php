<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The three areas and what each one contains.
 *
 * /superadmin administers the portal, /accountant is one accountant's own
 * workload and /client is the customer's view. The company screens are shared
 * between the two staff areas, so what has to hold is that the same screen
 * says something different depending on which one it was opened from.
 */
class AreaSeparationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_superadmin_area_lists_every_company(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        Company::factory()->count(3)->create();

        $this->actingAs($superadmin)
            ->get(route('superadmin.companies.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/companies')
                ->where('area', 'superadmin')
                ->has('companies', 3)
            );
    }

    /**
     * The accountant area means "what am I responsible for", and that is true
     * of a superadmin as well: seeing every company there was the confusion
     * that made two identical lists of companies out of one portal.
     */
    #[Test]
    public function the_accountant_area_lists_only_assigned_companies(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $mine = Company::factory()->create();
        Company::factory()->count(2)->create();

        $mine->users()->attach($superadmin, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->actingAs($superadmin)
            ->get(route('accountant.companies.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/companies')
                ->where('area', 'accountant')
                ->has('companies', 1)
                ->where('companies.0.name', $mine->name)
            );
    }

    /** The links a page is given belong to the area it was opened from. */
    #[Test]
    public function a_company_page_links_back_into_its_own_area(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $company = Company::factory()->create();

        $this->actingAs($superadmin)
            ->get(route('superadmin.companies.show', $company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/company')
                ->where('links.upload', route('superadmin.imports.create', $company))
                ->where('can.manage_access', true)
            );
    }

    /**
     * A superadmin looks after every company, whoever it is assigned to, and
     * that includes uploading for it.
     */
    #[Test]
    public function a_superadmin_uploads_for_a_company_they_are_not_assigned_to(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $company = Company::factory()->create();

        $this->actingAs($superadmin)
            ->get(route('superadmin.imports.create', $company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/upload')
                ->where('links.store', route('superadmin.imports.store', $company))
                ->has('years')
            );
    }

    /** An accountant sees who else is on a company but cannot change it. */
    #[Test]
    public function an_accountant_is_not_offered_the_access_controls(): void
    {
        $accountant = User::factory()->accountant()->create();
        $company = Company::factory()->create();
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->actingAs($accountant)
            ->get(route('accountant.companies.show', $company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('can.manage_access', false)
                ->where('can.delete', false)
                ->where('candidates', null)
                ->where('links.destroy', null)
            );
    }

    #[Test]
    public function an_accountant_may_not_enter_the_superadmin_area(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('superadmin.companies.index'))
            ->assertForbidden();
    }

    /**
     * A browser omits an unchecked box, so the switch has to be read from the
     * request rather than from the validated data.
     */
    #[Test]
    public function a_company_can_be_switched_off(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $company = Company::factory()->create(['is_active' => true]);

        $this->actingAs($superadmin)->patch(route('superadmin.companies.update', $company), [
            'name' => $company->name,
            'eik' => $company->eik,
        ]);

        $this->assertFalse($company->fresh()->is_active);
    }
}
