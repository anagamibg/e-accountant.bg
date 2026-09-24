<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Document;
use App\Models\Import;
use App\Models\Setting;
use App\Models\User;
use App\Support\DashboardModules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * What the trail has to be able to answer.
 *
 * Who read whose paperwork, and who actually signed in. A record that is
 * missing is a question nobody can answer; a record that is wrong is worse,
 * because somebody will answer it anyway.
 */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        $this->company = Company::factory()->create();
        $this->client = User::factory()->client()->create();
        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
    }

    /** A whole month can be pulled out in one click and that is logged; so is one file. */
    #[Test]
    public function downloading_one_document_is_recorded(): void
    {
        $document = $this->file();

        $this->actingAs($this->client)
            ->get(route('client.documents.download', [$this->company, $document]))
            ->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'event' => 'document.downloaded',
            'causer_id' => $this->client->getKey(),
            'subject_id' => $this->company->getKey(),
        ]);
    }

    /**
     * The trail could say who downloaded a file and who published figures,
     * and nothing at all about who read them — which for a portal holding
     * several firms' books is the question most worth answering.
     */
    #[Test]
    public function opening_a_companys_books_is_recorded(): void
    {
        $this->actingAs($this->client)
            ->get(route('client.overview', $this->company))
            ->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'event' => 'company.viewed',
            'causer_id' => $this->client->getKey(),
            'subject_id' => $this->company->getKey(),
        ]);
    }

    /**
     * Once per company per session. A reader opens the overview, the ledger
     * and the trial balance before they have scrolled anything, and a row
     * for each would answer the question no better.
     */
    #[Test]
    public function the_same_session_reading_on_does_not_record_it_again(): void
    {
        $this->actingAs($this->client);

        foreach (['client.overview', 'client.ledger', 'client.trial-balance', 'client.partners'] as $screen) {
            $this->get(route($screen, $this->company))->assertOk();
        }

        $this->assertSame(1, $this->viewsOf($this->company));
    }

    /** Another company is another answer, and gets its own row. */
    #[Test]
    public function each_company_is_recorded_on_its_own(): void
    {
        $other = Company::factory()->create();
        $other->users()->attach($this->client, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($this->client);
        $this->get(route('client.overview', $this->company))->assertOk();
        $this->get(route('client.overview', $other))->assertOk();

        $this->assertSame(1, $this->viewsOf($this->company));
        $this->assertSame(1, $this->viewsOf($other));
    }

    /** Refused is not read: a 403 leaves nothing behind. */
    #[Test]
    public function a_company_somebody_may_not_open_is_not_recorded(): void
    {
        $outsider = User::factory()->client()->create();

        $this->actingAs($outsider)
            ->get(route('client.overview', $this->company))
            ->assertForbidden();

        $this->assertSame(0, $this->viewsOf($this->company));
    }

    /** The row says when it was the superadmin looking through other eyes. */
    #[Test]
    public function a_reading_made_while_impersonating_says_so(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->post(route('superadmin.users.impersonate', $this->client));
        $this->get(route('client.overview', $this->company))->assertOk();

        $activity = Activity::query()
            ->where('event', 'company.viewed')
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($activity->properties->get('impersonating'));
        $this->assertTrue($this->client->is($activity->causer));
    }

    #[Test]
    public function company_viewed_is_recorded_separately_before_and_during_impersonation(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->get(route('superadmin.overview', $this->company))
            ->assertOk();

        $this->assertSame(1, $this->viewsOf($this->company));

        $this->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect();

        $this->get(route('client.overview', $this->company))
            ->assertOk();

        $views = Activity::query()
            ->with('causer')
            ->where('event', 'company.viewed')
            ->where('subject_id', $this->company->getKey())
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $views);
        $this->assertTrue($superadmin->is($views[0]->causer));
        $this->assertFalse($views[0]->properties->get('impersonating'));

        $this->assertTrue($this->client->is($views[1]->causer));
        $this->assertTrue($views[1]->properties->get('impersonating'));
        $this->assertSame($superadmin->getKey(), $views[1]->properties->get('impersonator_id'));
    }

    #[Test]
    public function company_viewed_is_recorded_separately_after_exiting_impersonation(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect();

        $this->get(route('client.overview', $this->company))->assertOk();

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $this->get(route('superadmin.overview', $this->company))->assertOk();

        $views = Activity::query()
            ->with('causer')
            ->where('event', 'company.viewed')
            ->where('subject_id', $this->company->getKey())
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $views);
        $this->assertTrue($this->client->is($views[0]->causer));
        $this->assertTrue($views[0]->properties->get('impersonating'));

        $this->assertTrue($superadmin->is($views[1]->causer));
        $this->assertFalse($views[1]->properties->get('impersonating'));
    }

    #[Test]
    public function opening_the_staff_company_page_records_company_viewed_and_deduplicates_within_session(): void
    {
        $accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->actingAs($accountant)
            ->get(route('accountant.companies.show', $this->company))
            ->assertOk();

        $this->assertSame(1, $this->viewsOf($this->company));

        $this->get(route('accountant.overview', $this->company))->assertOk();

        $this->assertSame(1, $this->viewsOf($this->company));
    }

    #[Test]
    public function updating_a_company_records_company_updated_with_changed_fields(): void
    {
        $accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $originalName = $this->company->name;
        $originalEik = $this->company->eik;

        $this->actingAs($accountant)
            ->patch(route('accountant.companies.update', $this->company), [
                'name' => 'Обновена Фирма ЕООД',
                'eik' => '206111222',
                'vat_number' => 'BG206111222',
                'city' => 'Пловдив',
                'address' => 'бул. България 10',
                'mol' => 'Петър Петров',
                'notes' => 'Спрян договор',
                'is_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $activity = Activity::query()
            ->where('event', 'company.updated')
            ->where('subject_id', $this->company->getKey())
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($accountant->is($activity->causer));

        $changes = $activity->properties->get('changes');
        $this->assertSame($originalName, $changes['name']['old']);
        $this->assertSame('Обновена Фирма ЕООД', $changes['name']['new']);
        $this->assertSame($originalEik, $changes['eik']['old']);
        $this->assertSame('206111222', $changes['eik']['new']);
        $this->assertTrue($changes['is_active']['old']);
        $this->assertFalse($changes['is_active']['new']);
        $this->assertSame('BG206111222', $changes['vat_number']['new']);
        $this->assertSame('Петър Петров', $changes['mol']['new']);
        $this->assertSame('Спрян договор', $changes['notes']['new']);
    }

    #[Test]
    public function inviting_a_user_records_user_invited_only_when_mail_is_enabled(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $target = User::factory()->client()->create();

        Setting::put('email_enabled', false);

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.invite', $target))
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('activity_log', [
            'event' => 'user.invited',
            'subject_id' => $target->getKey(),
        ]);

        Setting::put('email_enabled', true);

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.invite', $target))
            ->assertSessionHas('success');

        $activity = Activity::query()
            ->where('event', 'user.invited')
            ->where('subject_id', $target->getKey())
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($superadmin->is($activity->causer));
        $this->assertSame($target->email, $activity->properties->get('email'));
        $this->assertFalse($activity->properties->has('token'));
    }

    #[Test]
    public function updating_a_user_records_security_critical_attribute_diffs(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $target = User::factory()->client()->create([
            'email' => 'before@example.test',
            'is_active' => true,
        ]);
        $this->company->users()->attach($target, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update', $target), [
                'name' => $target->name,
                'email' => 'after@example.test',
                'role' => UserRole::Superadmin->value,
                'locale' => $target->locale,
                'is_active' => false,
            ])
            ->assertSessionHasNoErrors();

        $activity = Activity::query()
            ->where('event', 'user.updated')
            ->where('subject_id', $target->getKey())
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertTrue($superadmin->is($activity->causer));

        $changes = $activity->properties->get('changes');
        $this->assertSame(UserRole::Client->value, $changes['role']['old']);
        $this->assertSame(UserRole::Superadmin->value, $changes['role']['new']);
        $this->assertTrue($changes['is_active']['old']);
        $this->assertFalse($changes['is_active']['new']);
        $this->assertSame('before@example.test', $changes['email']['old']);
        $this->assertSame('after@example.test', $changes['email']['new']);
        $this->assertArrayNotHasKey('password', $changes);
        $this->assertSame([$this->company->id], $activity->properties->get('detached_company_ids') ?? []);
    }

    #[Test]
    public function impersonating_two_different_clients_on_the_same_company_records_separate_views(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $secondClient = User::factory()->client()->create();
        $this->company->users()->attach($secondClient, ['role_in_company' => CompanyRole::Client->value]);

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect();
        $this->get(route('client.overview', $this->company))->assertOk();

        $this->delete(route('impersonate.stop'))->assertRedirect();

        $this->post(route('superadmin.users.impersonate', $secondClient))
            ->assertRedirect();
        $this->get(route('client.overview', $this->company))->assertOk();

        $views = Activity::query()
            ->with('causer')
            ->where('event', 'company.viewed')
            ->where('subject_id', $this->company->getKey())
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $views);
        $this->assertTrue($this->client->is($views[0]->causer));
        $this->assertTrue($secondClient->is($views[1]->causer));
        $this->assertTrue($views[0]->properties->get('impersonating'));
        $this->assertTrue($views[1]->properties->get('impersonating'));
    }

    #[Test]
    public function noop_company_and_user_updates_do_not_emit_empty_audit_rows(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->patch(route('superadmin.companies.update', $this->company), [
                'name' => $this->company->name,
                'eik' => $this->company->eik,
                'vat_number' => $this->company->vat_number,
                'city' => $this->company->city,
                'address' => $this->company->address,
                'mol' => $this->company->mol,
                'notes' => $this->company->notes,
                'is_active' => $this->company->is_active,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('activity_log', [
            'event' => 'company.updated',
            'subject_id' => $this->company->getKey(),
        ]);

        $this->actingAs($superadmin)
            ->patch(route('superadmin.users.update', $this->client), [
                'name' => $this->client->name,
                'email' => $this->client->email,
                'role' => $this->client->role->value,
                'locale' => $this->client->locale,
                'is_active' => $this->client->is_active,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('activity_log', [
            'event' => 'user.updated',
            'subject_id' => $this->client->getKey(),
        ]);
    }

    #[Test]
    public function opening_import_preview_records_company_viewed_and_refused_layout_write_does_not(): void
    {
        $accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        // A staff member refused on a client layout mutation must not leave a company.viewed row.
        $this->actingAs($accountant)
            ->put(route('client.dashboard.update', $this->company), [
                'modules' => DashboardModules::defaults(),
            ])
            ->assertForbidden();

        $this->assertSame(0, $this->viewsOf($this->company));

        $import = Import::factory()->for($this->company)->status(ImportStatus::Parsed)->create();

        $this->actingAs($accountant)
            ->get(route('accountant.imports.show', $import))
            ->assertOk();

        $this->assertSame(1, $this->viewsOf($this->company));
    }

    private function viewsOf(Company $company): int
    {
        return DB::table('activity_log')
            ->where('event', 'company.viewed')
            ->where('subject_id', $company->getKey())
            ->count();
    }

    /**
     * Impersonation signs an account in without anybody having typed its
     * password. Recording it as a sign-in writes the superadmin's address
     * onto the customer and makes an account that has never been opened look
     * as though it had.
     */
    #[Test]
    public function impersonation_does_not_count_as_the_customer_signing_in(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect();

        $this->assertNull($this->client->refresh()->last_login_at);
        $this->assertNull($this->client->last_login_ip);
        $this->assertDatabaseMissing('activity_log', [
            'event' => 'auth.login',
            'causer_id' => $this->client->getKey(),
        ]);
        $this->assertDatabaseHas('activity_log', ['event' => 'impersonation.started']);
    }

    /** Nor does coming back from one count as the superadmin signing in again. */
    #[Test]
    public function coming_back_does_not_overwrite_the_superadmins_own_sign_in(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $superadmin->forceFill([
            'last_login_at' => now()->subDays(3),
            'last_login_ip' => '203.0.113.1',
        ])->saveQuietly();

        $signedInAt = $superadmin->refresh()->last_login_at->toDateTimeString();

        $this->actingAs($superadmin)->post(route('superadmin.users.impersonate', $this->client));
        $this->delete(route('impersonate.stop'))->assertRedirect(route('superadmin.users.index'));

        $this->assertAuthenticatedAs($superadmin);
        $this->assertSame($signedInAt, $superadmin->refresh()->last_login_at->toDateTimeString());
        $this->assertSame('203.0.113.1', $superadmin->last_login_ip);
        $this->assertDatabaseHas('activity_log', ['event' => 'impersonation.stopped']);
    }

    /**
     * The way back leads to an account that may no longer be allowed to be
     * there. Signing them into it anyway would leave them wearing the other
     * person's identity until the next request threw them out.
     */
    #[Test]
    public function a_superadmin_demoted_mid_impersonation_is_signed_out_instead(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->post(route('superadmin.users.impersonate', $this->client));

        $superadmin->forceFill(['role' => 'accountant'])->saveQuietly();

        $this->delete(route('impersonate.stop'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[Test]
    public function a_deactivated_impersonator_is_signed_out_instead(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->post(route('superadmin.users.impersonate', $this->client));

        $superadmin->forceFill(['is_active' => false])->saveQuietly();

        $this->delete(route('impersonate.stop'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /**
     * Removing an account is a soft delete precisely so the trail does not
     * forget who did what before they left.
     */
    #[Test]
    public function soft_deleted_users_keep_their_causer_attribution_in_the_audit_screen(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $formerAccountant = User::factory()->accountant()->create(['name' => 'Иван Петров']);

        activity()
            ->causedBy($formerAccountant)
            ->performedOn($this->company)
            ->event('import.published')
            ->log('Published import');

        $this->actingAs($superadmin)
            ->delete(route('superadmin.users.destroy', $formerAccountant))
            ->assertRedirect(route('superadmin.users.index'));

        $this->actingAs($superadmin)
            ->get(route('superadmin.audit.index', ['event' => 'import.published']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('superadmin/audit')
                ->has('activities.data', 1)
                ->where('activities.data.0.causer', 'Иван Петров')
            );
    }

    private function file(): Document
    {
        $this->actingAs($this->client)
            ->post(route('client.documents.store', $this->company), [
                'files' => [UploadedFile::fake()->create('фактура.pdf', 10)],
                'file_count' => 1,
                'type' => DocumentType::Invoice->value,
                'year' => 2026,
                'month' => 6,
            ])
            ->assertSessionHasNoErrors();

        return Document::query()->latest('id')->firstOrFail();
    }
}
