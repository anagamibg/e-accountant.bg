<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A company can be handed to its customer at the moment it is created, which
 * is the common case: one client, one company.
 */
class CompanyAssignmentTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_accountant_can_assign_an_existing_client_of_theirs_while_creating_a_company(): void
    {
        $accountant = User::factory()->accountant()->create();
        $client = User::factory()->client()->create();
        $existing = Company::factory()->create();
        $existing->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $existing->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($accountant)->post(route('accountant.companies.store'), [
            'name' => 'Acme EOOD',
            'eik' => '123456789',
            'client_id' => $client->id,
        ])->assertSessionHasNoErrors();

        $company = Company::query()->firstWhere('eik', '123456789');

        $this->assertSame(
            CompanyRole::Client->value,
            $company->users()->whereKey($client->id)->sole()->pivot->role_in_company,
        );

        $this->assertSame(
            CompanyRole::Accountant->value,
            $company->users()->whereKey($accountant->id)->sole()->pivot->role_in_company,
        );
    }

    #[Test]
    public function the_client_is_optional(): void
    {
        $accountant = User::factory()->accountant()->create();

        $this->actingAs($accountant)->post(route('accountant.companies.store'), [
            'name' => 'Acme EOOD',
            'eik' => '123456789',
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, Company::query()->sole()->users()->count());
    }

    #[Test]
    public function only_a_client_account_can_be_assigned_as_the_client(): void
    {
        $accountant = User::factory()->accountant()->create();
        $other = User::factory()->accountant()->create();

        $this->actingAs($accountant)->post(route('accountant.companies.store'), [
            'name' => 'Acme EOOD',
            'eik' => '123456789',
            'client_id' => $other->id,
        ])->assertSessionHasErrors('client_id');

        $this->assertSame(0, Company::query()->count());
    }

    #[Test]
    public function the_assigned_client_immediately_sees_the_company(): void
    {
        $accountant = User::factory()->accountant()->create();
        $client = User::factory()->client()->create();
        $existing = Company::factory()->create();
        $existing->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $existing->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($accountant)->post(route('accountant.companies.store'), [
            'name' => 'Acme EOOD',
            'eik' => '123456789',
            'client_id' => $client->id,
        ])->assertSessionHasNoErrors();

        $this->actingAs($client)
            ->get(route('client.overview', Company::query()->firstWhere('eik', '123456789')))
            ->assertOk();
    }

    #[Test]
    public function a_superadmin_can_assign_the_client_too(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $client = User::factory()->client()->create();

        $this->actingAs($superadmin)->post(route('superadmin.companies.store'), [
            'name' => 'Acme EOOD',
            'eik' => '123456789',
            'client_id' => $client->id,
        ])->assertSessionHasNoErrors();

        $this->assertTrue(
            Company::query()->sole()->clients()->whereKey($client->id)->exists(),
        );
    }

    #[Test]
    public function an_accountant_does_not_receive_the_global_client_directory_when_creating_a_company(): void
    {
        $unassignedAccountant = User::factory()->accountant()->create();
        $accountantA = User::factory()->accountant()->create();
        $accountantB = User::factory()->accountant()->create();

        $clientA = User::factory()->client()->create(['name' => 'Client Alpha']);
        $clientB = User::factory()->client()->create(['name' => 'Client Beta']);
        $unattachedClient = User::factory()->client()->create(['name' => 'Client Unattached']);

        $companyA = Company::factory()->create();
        $companyA->users()->attach($accountantA, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyA->users()->attach($clientA, ['role_in_company' => CompanyRole::Client->value]);

        $companyB = Company::factory()->create();
        $companyB->users()->attach($accountantB, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyB->users()->attach($clientB, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($unassignedAccountant)
            ->get(route('accountant.companies.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/company-form')
                ->has('clients', 0)
            );

        $this->actingAs($accountantA)
            ->get(route('accountant.companies.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/company-form')
                ->has('clients', 1)
                ->where('clients.0.id', $clientA->id)
                ->where('clients.0.email', $clientA->email)
            );

        // Superadmin still gets the full active client list.
        $superadmin = User::factory()->superadmin()->create();
        $this->actingAs($superadmin)
            ->get(route('superadmin.companies.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('staff/company-form')
                ->has('clients', 3)
                ->where('clients', fn ($clients) => collect($clients)->pluck('id')->sort()->values()->all()
                    === collect([$clientA->id, $clientB->id, $unattachedClient->id])->sort()->values()->all())
            );
    }

    #[Test]
    public function an_accountant_cannot_attach_an_unrelated_client_when_creating_a_company(): void
    {
        $accountantA = User::factory()->accountant()->create();
        $accountantB = User::factory()->accountant()->create();

        $foreignClient = User::factory()->client()->create();
        $unattachedClient = User::factory()->client()->create();

        $companyB = Company::factory()->create();
        $companyB->users()->attach($accountantB, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyB->users()->attach($foreignClient, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($accountantA)
            ->post(route('accountant.companies.store'), [
                'name' => 'Probe One EOOD',
                'eik' => '111111111',
                'client_id' => $foreignClient->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->actingAs($accountantA)
            ->post(route('accountant.companies.store'), [
                'name' => 'Probe Two EOOD',
                'eik' => '222222222',
                'client_id' => $unattachedClient->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertDatabaseMissing('companies', ['eik' => '111111111']);
        $this->assertDatabaseMissing('companies', ['eik' => '222222222']);
    }

    #[Test]
    public function creating_a_company_rejects_soft_deleted_and_inactive_clients(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $accountant = User::factory()->accountant()->create();

        $trashedClient = User::factory()->client()->create();
        $inactiveClient = User::factory()->client()->create(['is_active' => false]);

        // Even if the client was attached to one of the accountant's companies
        // beforehand, soft-deleted or deactivated accounts must be rejected.
        $existing = Company::factory()->create();
        $existing->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $existing->users()->attach($trashedClient, ['role_in_company' => CompanyRole::Client->value]);
        $existing->users()->attach($inactiveClient, ['role_in_company' => CompanyRole::Client->value]);
        $trashedClient->delete();

        $this->actingAs($accountant)
            ->post(route('accountant.companies.store'), [
                'name' => 'Trashed By Accountant EOOD',
                'eik' => '333333331',
                'client_id' => $trashedClient->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->actingAs($accountant)
            ->post(route('accountant.companies.store'), [
                'name' => 'Inactive By Accountant EOOD',
                'eik' => '333333332',
                'client_id' => $inactiveClient->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->actingAs($superadmin)
            ->post(route('superadmin.companies.store'), [
                'name' => 'Trashed By Superadmin EOOD',
                'eik' => '333333333',
                'client_id' => $trashedClient->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->actingAs($superadmin)
            ->post(route('superadmin.companies.store'), [
                'name' => 'Inactive By Superadmin EOOD',
                'eik' => '333333334',
                'client_id' => $inactiveClient->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertSame(1, Company::query()->count());
    }

    #[Test]
    public function unassigned_accountant_cannot_probe_existing_eiks_via_invalid_payloads_or_unauthorized_updates(): void
    {
        $accountantA = User::factory()->accountant()->create();
        $accountantB = User::factory()->accountant()->create();
        $foreignClient = User::factory()->client()->create();

        $companyA = Company::factory()->create(['eik' => '123456789']);
        $companyA->users()->attach($accountantA, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyA->users()->attach($foreignClient, ['role_in_company' => CompanyRole::Client->value]);

        $companyB = Company::factory()->create(['eik' => '555555555']);
        $companyB->users()->attach($accountantB, ['role_in_company' => CompanyRole::Accountant->value]);

        $trashedCompany = Company::factory()->create(['eik' => '777777777']);
        $trashedCompany->delete();

        // 1. Unauthorized PATCH against another accountant's company must fail
        // at CompanyRequest::authorize() with 403, never 422 EIK oracle.
        $this->actingAs($accountantB)
            ->patchJson(route('accountant.companies.update', $companyA), [
                'name' => 'Probe EOOD',
                'eik' => '555555555',
                'is_active' => true,
            ])
            ->assertForbidden();

        // 2. Submitting an empty name with an existing vs non-existing EIK must
        // never leak errors.eik on store or update.
        $this->actingAs($accountantB)
            ->postJson(route('accountant.companies.store'), [
                'name' => '',
                'eik' => '123456789',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name'])
            ->assertJsonMissingValidationErrors(['eik']);

        $this->actingAs($accountantB)
            ->postJson(route('accountant.companies.store'), [
                'name' => '',
                'eik' => '987654321',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name'])
            ->assertJsonMissingValidationErrors(['eik']);

        // 3. Valid name + invalid/foreign client_id must also stop before EIK uniqueness.
        $this->actingAs($accountantB)
            ->postJson(route('accountant.companies.store'), [
                'name' => 'Probe With Foreign Client EOOD',
                'eik' => '123456789',
                'client_id' => $foreignClient->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['client_id'])
            ->assertJsonMissingValidationErrors(['eik']);

        $this->actingAs($accountantB)
            ->patchJson(route('accountant.companies.update', $companyB), [
                'name' => '',
                'eik' => '123456789',
                'is_active' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name'])
            ->assertJsonMissingValidationErrors(['eik']);

        // 4. Non-scalar eik fails validation cleanly instead of throwing 500.
        $this->actingAs($accountantB)
            ->postJson(route('accountant.companies.store'), [
                'name' => 'Array EIK EOOD',
                'eik' => ['123456789'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['eik']);

        // 5. Valid form with existing active or soft-deleted EIK still enforces uniqueness.
        $this->actingAs($accountantB)
            ->postJson(route('accountant.companies.store'), [
                'name' => 'Valid Company EOOD',
                'eik' => '123456789',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['eik']);

        $this->actingAs($accountantB)
            ->postJson(route('accountant.companies.store'), [
                'name' => 'Trashed EIK Company EOOD',
                'eik' => '777777777',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['eik']);

        // 6. Updating own company: keeping own EIK succeeds; switching to another's EIK fails 422.
        $this->actingAs($accountantB)
            ->patchJson(route('accountant.companies.update', $companyB), [
                'name' => 'Renamed Own Company EOOD',
                'eik' => '555555555',
                'is_active' => true,
            ])
            ->assertRedirect();

        $this->actingAs($accountantB)
            ->patchJson(route('accountant.companies.update', $companyB), [
                'name' => 'Duplicate EIK On Update EOOD',
                'eik' => '123456789',
                'is_active' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['eik']);
    }

    #[Test]
    public function company_store_and_update_share_the_companies_write_rate_limiter(): void
    {
        $accountant = User::factory()->accountant()->create();
        $company = Company::factory()->create(['eik' => '555555555']);
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        // 10 store attempts + 10 update attempts fill the 20/min shared write bucket.
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($accountant)
                ->postJson(route('accountant.companies.store'), [
                    'name' => '',
                    'eik' => '987654321',
                ])
                ->assertStatus(422);
        }

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($accountant)
                ->patchJson(route('accountant.companies.update', $company), [
                    'name' => '',
                    'eik' => '555555555',
                    'is_active' => true,
                ])
                ->assertStatus(422);
        }

        $this->actingAs($accountant)
            ->postJson(route('accountant.companies.store'), [
                'name' => '',
                'eik' => '987654321',
            ])
            ->assertStatus(429);

        $this->actingAs($accountant)
            ->patchJson(route('accountant.companies.update', $company), [
                'name' => '',
                'eik' => '555555555',
                'is_active' => true,
            ])
            ->assertStatus(429);
    }

    #[Test]
    public function store_revalidates_client_under_lock_and_rolls_back_on_concurrent_ineligibility(): void
    {
        $accountant = User::factory()->accountant()->create();
        $client = User::factory()->client()->create();
        $existing = Company::factory()->create();
        $existing->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $existing->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        // Simulate a concurrent deactivation occurring after FormRequest validation
        // succeeds and immediately before the store() transaction locks the row.
        $mutated = false;
        DB::beforeExecuting(function (string $query) use (&$mutated, $client): void {
            if (! $mutated && str_contains(strtolower($query), 'for update') && str_contains($query, '`users`')) {
                $mutated = true;
                DB::table('users')->where('id', $client->id)->update(['is_active' => false]);
            }
        });

        $this->actingAs($accountant)
            ->post(route('accountant.companies.store'), [
                'name' => 'Raced Company EOOD',
                'eik' => '206999888',
                'client_id' => $client->id,
            ])
            ->assertSessionHasErrors('client_id');

        $this->assertTrue($mutated);
        $this->assertDatabaseMissing('companies', ['eik' => '206999888']);
    }
}
