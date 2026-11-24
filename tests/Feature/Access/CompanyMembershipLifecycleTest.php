<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use App\Notifications\DocumentsUploaded;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The company_user pivot must stay aligned with each account's global role and
 * lifecycle: downgrading, promoting, deleting, or attaching a user cannot leave
 * stale or contradictory company memberships behind.
 */
class CompanyMembershipLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        $this->superadmin = User::factory()->superadmin()->create();
    }

    #[Test]
    public function downgrading_an_accountant_to_client_detaches_company_memberships_and_stops_notifications(): void
    {
        $accountant = User::factory()->accountant()->create();
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();

        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $accountant), [
                'name' => $accountant->name,
                'email' => $accountant->email,
                'role' => UserRole::Client->value,
                'locale' => $accountant->locale,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $accountant->refresh();

        $this->assertDatabaseMissing('company_user', [
            'company_id' => $company->id,
            'user_id' => $accountant->id,
        ]);
        $this->assertFalse($accountant->isAccountantFor($company));

        $this->actingAs($accountant)
            ->get(route('client.overview', $company))
            ->assertForbidden();

        $this->actingAs($client)
            ->post(route('client.documents.store', $company), [
                'files' => [UploadedFile::fake()->create('invoice.pdf', 10)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasNoErrors();

        Notification::assertNotSentTo($accountant, DocumentsUploaded::class);
    }

    #[Test]
    public function promoting_a_client_to_accountant_detaches_previous_client_memberships(): void
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();

        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $client), [
                'name' => $client->name,
                'email' => $client->email,
                'role' => UserRole::Accountant->value,
                'locale' => $client->locale,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('company_user', [
            'company_id' => $company->id,
            'user_id' => $client->id,
        ]);
    }

    #[Test]
    public function moving_between_accountant_and_superadmin_keeps_accountant_assignments(): void
    {
        $accountant = User::factory()->accountant()->create();
        $company = Company::factory()->create();

        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $accountant), [
                'name' => $accountant->name,
                'email' => $accountant->email,
                'role' => UserRole::Superadmin->value,
                'locale' => $accountant->locale,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('company_user', [
            'company_id' => $company->id,
            'user_id' => $accountant->id,
            'role_in_company' => CompanyRole::Accountant->value,
        ]);
    }

    #[Test]
    public function soft_deleting_a_user_detaches_their_company_memberships(): void
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();

        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($this->superadmin)
            ->delete(route('superadmin.users.destroy', $client))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertSoftDeleted('users', ['id' => $client->id]);
        $this->assertDatabaseMissing('company_user', [
            'company_id' => $company->id,
            'user_id' => $client->id,
        ]);
    }

    #[Test]
    public function attaching_a_user_rejects_soft_deleted_inactive_and_role_mismatched_accounts(): void
    {
        $company = Company::factory()->create();

        $trashedClient = User::factory()->client()->create();
        $trashedClient->delete();

        $inactiveClient = User::factory()->client()->create(['is_active' => false]);
        $activeClient = User::factory()->client()->create();
        $activeAccountant = User::factory()->accountant()->create();
        $otherSuperadmin = User::factory()->superadmin()->create();

        $this->actingAs($this->superadmin);

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $trashedClient->id,
            'role_in_company' => CompanyRole::Client->value,
        ])->assertSessionHasErrors('user_id');

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $inactiveClient->id,
            'role_in_company' => CompanyRole::Client->value,
        ])->assertSessionHasErrors('user_id');

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $activeClient->id,
            'role_in_company' => CompanyRole::Accountant->value,
        ])->assertSessionHasErrors('user_id');

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $activeAccountant->id,
            'role_in_company' => CompanyRole::Client->value,
        ])->assertSessionHasErrors('user_id');

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $otherSuperadmin->id,
            'role_in_company' => CompanyRole::Client->value,
        ])->assertSessionHasErrors('user_id');

        $this->assertDatabaseCount('company_user', 0);

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $activeClient->id,
            'role_in_company' => CompanyRole::Client->value,
        ])->assertSessionHasNoErrors();

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $activeAccountant->id,
            'role_in_company' => CompanyRole::Accountant->value,
        ])->assertSessionHasNoErrors();

        $this->post(route('superadmin.companies.users.attach', $company), [
            'user_id' => $otherSuperadmin->id,
            'role_in_company' => CompanyRole::Accountant->value,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('company_user', 3);
    }

    #[Test]
    public function company_accountants_and_is_accountant_for_ignore_legacy_mismatched_client_pivots(): void
    {
        $clientWithStalePivot = User::factory()->client()->create();
        $realClient = User::factory()->client()->create();
        $company = Company::factory()->create();

        // Simulate a legacy mismatched row already in the database.
        $company->users()->attach($clientWithStalePivot, ['role_in_company' => CompanyRole::Accountant->value]);
        $company->users()->attach($realClient, ['role_in_company' => CompanyRole::Client->value]);

        $this->assertFalse($company->accountants()->whereKey($clientWithStalePivot->id)->exists());
        $this->assertFalse($clientWithStalePivot->isAccountantFor($company));

        $this->actingAs($realClient)
            ->post(route('client.documents.store', $company), [
                'files' => [UploadedFile::fake()->create('invoice.pdf', 10)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasNoErrors();

        Notification::assertNotSentTo($clientWithStalePivot, DocumentsUploaded::class);
    }

    #[Test]
    public function an_accountant_attached_as_client_cannot_view_unconfirmed_or_superseded_imports(): void
    {
        $accountant = User::factory()->accountant()->create();
        $company = Company::factory()->create();

        // Simulate a legacy mismatched row where a staff user sits in the client pivot role.
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Client->value]);

        $parsed = Import::factory()->for($company)->status(ImportStatus::Parsed)->create();
        $failed = Import::factory()->for($company)->status(ImportStatus::Failed)->create();
        $queued = Import::factory()->for($company)->status(ImportStatus::Queued)->create();
        $superseded = Import::factory()->for($company)->status(ImportStatus::Superseded)->create();
        $imported = Import::factory()->for($company)->status(ImportStatus::Imported)->create();

        $this->actingAs($accountant);

        foreach ([$parsed, $failed, $queued, $superseded, $imported] as $import) {
            $this->assertFalse($accountant->can('view', $import));
            $this->get(route('accountant.imports.show', $import))->assertForbidden();
            $this->get(route('accountant.imports.status', $import))->assertForbidden();
        }
    }

    #[Test]
    public function an_accountant_with_mismatched_client_pivot_is_denied_company_workspace_imports_and_inactive_access(): void
    {
        $accountant = User::factory()->accountant()->create();
        $activeCompany = Company::factory()->create(['is_active' => true]);
        $inactiveCompany = Company::factory()->create(['is_active' => false]);

        $activeCompany->users()->attach($accountant, ['role_in_company' => CompanyRole::Client->value]);
        $inactiveCompany->users()->attach($accountant, ['role_in_company' => CompanyRole::Client->value]);

        Import::factory()->for($activeCompany)->status(ImportStatus::Parsed)->create();
        Import::factory()->for($activeCompany)->status(ImportStatus::Failed)->create([
            'error_message' => 'Sensitive parser failure details',
        ]);
        Import::factory()->for($activeCompany)->status(ImportStatus::Queued)->create();
        Import::factory()->for($activeCompany)->status(ImportStatus::Superseded)->create();
        Import::factory()->for($activeCompany)->status(ImportStatus::Imported)->create();

        $this->assertSame(0, Company::query()->visibleTo($accountant)->count());
        $this->assertSame(0, Company::query()->assignedTo($accountant)->count());

        $this->actingAs($accountant);

        $this->get(route('accountant.companies.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('companies', 0)
                ->has('auth.companies', 0)
                ->where('auth.assignments', 0)
            );

        $this->get(route('accountant.companies.show', $activeCompany))->assertForbidden();
        $this->get(route('accountant.companies.show', $inactiveCompany))->assertForbidden();
        $this->get(route('accountant.overview', $activeCompany))->assertForbidden();
        $this->get(route('accountant.overview', $inactiveCompany))->assertForbidden();
    }

    #[Test]
    public function superadmin_cannot_demote_or_deactivate_self_or_last_active_superadmin(): void
    {
        // Self-demotion is rejected.
        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $this->superadmin), [
                'name' => $this->superadmin->name,
                'email' => $this->superadmin->email,
                'role' => UserRole::Accountant->value,
                'locale' => $this->superadmin->locale,
                'is_active' => true,
            ])
            ->assertForbidden();

        // Self-deactivation is rejected.
        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $this->superadmin), [
                'name' => $this->superadmin->name,
                'email' => $this->superadmin->email,
                'role' => UserRole::Superadmin->value,
                'locale' => $this->superadmin->locale,
                'is_active' => false,
            ])
            ->assertForbidden();

        $this->superadmin->refresh();
        $this->assertSame(UserRole::Superadmin, $this->superadmin->role);
        $this->assertTrue($this->superadmin->is_active);

        // Editing own name/locale while keeping superadmin + active still works.
        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $this->superadmin), [
                'name' => 'Updated Superadmin',
                'email' => $this->superadmin->email,
                'role' => UserRole::Superadmin->value,
                'locale' => 'en',
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Updated Superadmin', $this->superadmin->refresh()->name);

        // With a second active superadmin, demoting/deactivating the other succeeds.
        $second = User::factory()->superadmin()->create();

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $second), [
                'name' => $second->name,
                'email' => $second->email,
                'role' => UserRole::Accountant->value,
                'locale' => $second->locale,
                'is_active' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(UserRole::Accountant, $second->refresh()->role);
    }

    #[Test]
    public function superadmin_cannot_delete_self_or_remove_last_active_superadmin_under_concurrent_race(): void
    {
        // Self-deletion is always refused.
        $this->actingAs($this->superadmin)
            ->delete(route('superadmin.users.destroy', $this->superadmin))
            ->assertForbidden();

        // Deleting a second superadmin succeeds while another active superadmin exists.
        $second = User::factory()->superadmin()->create();
        $company = Company::factory()->create();
        $company->users()->attach($second, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->actingAs($this->superadmin)
            ->delete(route('superadmin.users.destroy', $second))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertSoftDeleted('users', ['id' => $second->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $second->id]);

        // Race simulation on update(): two active superadmins try to demote each other;
        // if actor loses superadmin standing right before lockForUpdate(), demoting
        // the remaining active superadmin must abort 403.
        $other = User::factory()->superadmin()->create();
        $racedUpdate = false;

        DB::beforeExecuting(function (string $query) use (&$racedUpdate): void {
            if (! $racedUpdate && str_contains(strtolower($query), 'for update') && str_contains($query, '`users`')) {
                $racedUpdate = true;
                DB::table('users')->where('id', $this->superadmin->id)->update(['role' => UserRole::Accountant->value]);
            }
        });

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.users.update', $other), [
                'name' => $other->name,
                'email' => $other->email,
                'role' => UserRole::Accountant->value,
                'locale' => $other->locale,
                'is_active' => true,
            ])
            ->assertForbidden();

        $this->assertTrue($racedUpdate);
        $this->assertSame(UserRole::Superadmin, $other->refresh()->role);

        // Restore superadmin role on actor, then simulate the same concurrent race on destroy().
        DB::table('users')->where('id', $this->superadmin->id)->update(['role' => UserRole::Superadmin->value]);
        $this->superadmin->refresh();

        $racedDelete = false;
        DB::beforeExecuting(function (string $query) use (&$racedDelete): void {
            if (! $racedDelete && str_contains(strtolower($query), 'for update') && str_contains($query, '`users`')) {
                $racedDelete = true;
                DB::table('users')->where('id', $this->superadmin->id)->update(['is_active' => false]);
            }
        });

        $this->actingAs($this->superadmin)
            ->delete(route('superadmin.users.destroy', $other))
            ->assertForbidden();

        $this->assertTrue($racedDelete);
        $this->assertFalse($other->refresh()->trashed());
    }

    #[Test]
    public function attach_user_revalidates_target_role_under_lock_on_concurrent_role_change(): void
    {
        $company = Company::factory()->create();
        $client = User::factory()->client()->create();

        // Simulate a concurrent promotion from Client to Accountant after
        // $request->validate() passes and right before lockForUpdate() runs.
        $promoted = false;
        DB::beforeExecuting(function (string $query) use (&$promoted, $client): void {
            if (! $promoted && str_contains(strtolower($query), 'for update') && str_contains($query, '`users`')) {
                $promoted = true;
                DB::table('users')->where('id', $client->id)->update(['role' => UserRole::Accountant->value]);
            }
        });

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.companies.users.attach', $company), [
                'user_id' => $client->id,
                'role_in_company' => CompanyRole::Client->value,
            ])
            ->assertSessionHasErrors('user_id');

        $this->assertTrue($promoted);
        $this->assertDatabaseCount('company_user', 0);
    }

    #[Test]
    public function staff_company_show_filters_unpublished_imports_and_masks_errors_when_upload_is_denied(): void
    {
        $accountant = User::factory()->accountant()->create();
        $company = Company::factory()->create();
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        Import::factory()->for($company)->status(ImportStatus::Parsed)->create();
        Import::factory()->for($company)->status(ImportStatus::Failed)->create([
            'error_message' => 'Internal failure message',
        ]);
        Import::factory()->for($company)->status(ImportStatus::Queued)->create();
        Import::factory()->for($company)->status(ImportStatus::Superseded)->create();
        $imported = Import::factory()->for($company)->status(ImportStatus::Imported)->create([
            'error_message' => 'Should never be shown without upload rights',
        ]);

        // Exercise the defense-in-depth status filter directly by denying only `upload`.
        Gate::before(function (User $user, string $ability) use ($accountant): ?bool {
            if ($user->is($accountant) && $ability === 'upload') {
                return false;
            }

            return null;
        });

        $this->actingAs($accountant)
            ->get(route('accountant.companies.show', $company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('can.upload', false)
                ->has('imports', 1)
                ->where('imports.0.id', $imported->id)
                ->where('imports.0.status', ImportStatus::Imported->value)
                ->where('imports.0.error_message', null)
            );
    }

    #[Test]
    public function data_cleanup_migration_removes_legacy_mismatched_and_trashed_company_user_rows_idempotently(): void
    {
        $validClient = User::factory()->client()->create();
        $inactiveValidClient = User::factory()->client()->create(['is_active' => false]);
        $validAccountant = User::factory()->accountant()->create();
        $validSuperadmin = User::factory()->superadmin()->create();
        $mismatchedAccountant = User::factory()->accountant()->create();
        $mismatchedClient = User::factory()->client()->create();
        $mismatchedSuperadmin = User::factory()->superadmin()->create();
        $unknownRoleUser = User::factory()->client()->create();
        $trashedClient = User::factory()->client()->create();

        $company = Company::factory()->create();
        $trashedCompany = Company::factory()->create();

        $company->users()->attach($validClient, ['role_in_company' => CompanyRole::Client->value]);
        $company->users()->attach($inactiveValidClient, ['role_in_company' => CompanyRole::Client->value]);
        $company->users()->attach($validAccountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $company->users()->attach($validSuperadmin, ['role_in_company' => CompanyRole::Accountant->value]);
        $company->users()->attach($mismatchedAccountant, ['role_in_company' => CompanyRole::Client->value]);
        $company->users()->attach($mismatchedClient, ['role_in_company' => CompanyRole::Accountant->value]);
        $company->users()->attach($mismatchedSuperadmin, ['role_in_company' => CompanyRole::Client->value]);
        $company->users()->attach($unknownRoleUser, ['role_in_company' => CompanyRole::Client->value]);
        $company->users()->attach($trashedClient, ['role_in_company' => CompanyRole::Client->value]);
        $trashedCompany->users()->attach($validClient, ['role_in_company' => CompanyRole::Client->value]);

        // Inject raw legacy unknown role and soft-deleted records.
        DB::table('users')->where('id', $unknownRoleUser->id)->update(['role' => 'legacy']);
        $trashedClient->delete();
        $trashedCompany->delete();

        $migration = require database_path('migrations/2026_11_24_000000_prune_mismatched_company_user_rows.php');

        // Running up() twice verifies idempotency; down() must be a safe no-op.
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertDatabaseHas('company_user', ['company_id' => $company->id, 'user_id' => $validClient->id]);
        $this->assertDatabaseHas('company_user', ['company_id' => $company->id, 'user_id' => $inactiveValidClient->id]);
        $this->assertDatabaseHas('company_user', ['company_id' => $company->id, 'user_id' => $validAccountant->id]);
        $this->assertDatabaseHas('company_user', ['company_id' => $company->id, 'user_id' => $validSuperadmin->id]);

        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $mismatchedAccountant->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $mismatchedClient->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $mismatchedSuperadmin->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $unknownRoleUser->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $company->id, 'user_id' => $trashedClient->id]);
        $this->assertDatabaseMissing('company_user', ['company_id' => $trashedCompany->id, 'user_id' => $validClient->id]);
    }
}
