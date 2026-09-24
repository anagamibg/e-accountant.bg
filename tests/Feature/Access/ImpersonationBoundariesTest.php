<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\DocumentType;
use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\Company;
use App\Models\DashboardLayout;
use App\Models\Document;
use App\Models\Import;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Boundaries around impersonation: step-up isolation, live revocation, and
 * enforced read-only mode.
 *
 * Impersonation exists so a superadmin can see what a client or accountant
 * sees. It must never carry password confirmation across identities, outlive
 * the superadmin's own standing, or silently write under somebody else's name.
 */
class ImpersonationBoundariesTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    private User $accountant;

    private User $client;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();

        $this->superadmin = User::factory()->superadmin()->withTwoFactor()->create();
        $this->accountant = User::factory()->accountant()->withTwoFactor()->create();
        $this->client = User::factory()->client()->create();
        $this->company = Company::factory()->create();

        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);
        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
    }

    /**
     * Forward 2FA bypass: a superadmin whose session already confirmed their
     * own password must not carry auth.password_confirmed_at into an
     * impersonated session to read the target's TOTP secret/recovery codes or
     * disable their second factor.
     */
    #[Test]
    public function forward_two_factor_bypass_is_blocked_when_superadmin_has_confirmed_password(): void
    {
        $this->actingAs($this->superadmin)
            ->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(session('auth.password_confirmed_at'));

        $this->post(route('superadmin.users.impersonate', $this->accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->assertNull(session('auth.password_confirmed_at'));

        $this->getJson(route('two-factor.secret-key'))->assertForbidden();
        $this->getJson(route('two-factor.qr-code'))->assertForbidden();
        $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();
        $this->delete(route('two-factor.disable'))->assertForbidden();
        $this->post(route('two-factor.enable'))->assertForbidden();
        $this->post(route('two-factor.confirm'), ['code' => '123456'])->assertForbidden();
        $this->post(route('two-factor.regenerate-recovery-codes'))->assertForbidden();
        $this->get(route('password.confirm'))->assertForbidden();
        $this->getJson(route('password.confirmation'))->assertForbidden();
        $this->post(route('password.confirm.store'), ['password' => 'password'])->assertForbidden();

        $this->assertNull(session('auth.password_confirmed_at'));
        $this->assertTrue($this->accountant->refresh()->hasTwoFactorEnabled());
    }

    /**
     * Reverse 2FA bypass: a stolen superadmin session without password
     * confirmation must not be able to confirm a known target's password while
     * impersonating and carry auth.password_confirmed_at back to the superadmin.
     */
    #[Test]
    public function reverse_two_factor_bypass_is_blocked_and_stopping_impersonation_clears_confirmation(): void
    {
        $this->actingAs($this->superadmin)
            ->getJson(route('two-factor.secret-key'))
            ->assertStatus(423);

        $this->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect(route('client.home'));

        $this->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertForbidden();

        $this->assertNull(session('auth.password_confirmed_at'));

        // Defence in depth: even if the confirmation timestamp somehow existed
        // in the session during impersonation, 2FA routes stay blocked and
        // stopping impersonation clears it before restoring the superadmin.
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->getJson(route('two-factor.secret-key'))
            ->assertForbidden();

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertAuthenticatedAs($this->superadmin);
        $this->assertNull(session('auth.password_confirmed_at'));

        $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
        $this->delete(route('two-factor.disable'))->assertRedirect(route('password.confirm'));
        $this->assertTrue($this->superadmin->refresh()->hasTwoFactorEnabled());
    }

    /**
     * Opening the target's security page during impersonation must not trigger
     * Fortify's InteractsWithTwoFactorState cleanup against an unconfirmed
     * enrolment in progress.
     */
    #[Test]
    public function viewing_security_screen_while_impersonating_does_not_wipe_pending_two_factor_setup(): void
    {
        $pending = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt('pending-secret'),
            'two_factor_recovery_codes' => encrypt(json_encode(['code-1'])),
            'two_factor_confirmed_at' => null,
        ]);

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $pending))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.security.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canManageTwoFactor', false));

        $this->assertNotNull($pending->refresh()->two_factor_secret);
    }

    /**
     * Deactivating a superadmin while they hold an active impersonation session
     * must terminate that session on the very next request rather than letting
     * them keep browsing as the impersonated accountant or client.
     */
    #[Test]
    public function deactivating_the_impersonator_terminates_their_active_impersonation_session(): void
    {
        $targetRememberToken = $this->accountant->remember_token;

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))->assertOk();

        $this->superadmin->forceFill(['is_active' => false])->save();

        $this->get(route('accountant.companies.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull(session('impersonator_id'));
        $this->assertSame($targetRememberToken, $this->accountant->refresh()->remember_token);
    }

    #[Test]
    public function soft_deleting_the_impersonator_terminates_their_active_impersonation_session(): void
    {
        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.overview', $this->company))->assertOk();

        $this->superadmin->delete();

        $this->get(route('accountant.overview', $this->company))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull(session('impersonator_id'));
    }

    #[Test]
    public function demoting_the_impersonator_terminates_their_active_impersonation_session(): void
    {
        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect(route('client.home'));

        $this->get(route('client.overview', $this->company))->assertOk();

        $this->superadmin->forceFill(['role' => UserRole::Accountant])->save();

        $this->get(route('client.overview', $this->company))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull(session('impersonator_id'));
    }

    #[Test]
    public function resetting_the_impersonators_password_terminates_their_active_impersonation_session(): void
    {
        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))->assertOk();

        $this->superadmin->forceFill(['password' => Hash::make('replaced-secret')])->save();

        $this->get(route('accountant.companies.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNull(session('impersonator_id'));
    }

    /**
     * EnsureTwoFactorWhenRequired must itself re-validate the impersonator
     * rather than blindly trusting session()->has('impersonator_id').
     */
    #[Test]
    public function two_factor_middleware_revalidates_the_impersonator_independently(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $accountantWithoutTwoFactor = User::factory()->accountant()->create();
        $this->company->users()->attach($accountantWithoutTwoFactor, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $accountantWithoutTwoFactor))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))->assertOk();

        $this->superadmin->forceFill(['is_active' => false])->save();

        $this->withoutMiddleware(EnsureAccountIsActive::class)
            ->get(route('accountant.companies.index'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    #[Test]
    public function resetting_the_impersonators_two_factor_stops_the_two_factor_bypass(): void
    {
        Setting::put('require_two_factor_for_admins', true);

        $accountantWithoutTwoFactor = User::factory()->accountant()->create();

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $accountantWithoutTwoFactor))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))->assertOk();

        $this->superadmin->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->get(route('accountant.companies.index'))
            ->assertRedirect(route('accountant.security.edit'));
    }

    /**
     * Impersonated sessions are advertised as read-only: mutating endpoints
     * under the client area and account settings must all be rejected with 403.
     */
    #[Test]
    public function impersonated_client_session_blocks_all_mutations(): void
    {
        $document = Document::factory()->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->client->getKey(),
        ]);
        Storage::disk('private')->put($document->file_path, 'pdf-content');

        $originalName = $this->client->name;
        $originalEmail = $this->client->email;
        $originalPassword = $this->client->password;

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect(route('client.home'));

        // Read-only screens remain accessible.
        $this->get(route('client.overview', $this->company))->assertOk();
        $this->get(route('client.documents', $this->company))->assertOk();
        $this->get(route('client.profile.edit'))->assertOk();

        // Profile & password mutations are refused.
        $this->patch(route('client.profile.update'), [
            'name' => 'Tampered Name',
            'email' => $originalEmail,
        ])->assertForbidden();

        $this->put(route('client.user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertForbidden();

        // Dashboard layout writes are refused.
        $this->put(route('client.dashboard.update', $this->company), [
            'modules' => [['key' => 'revenue', 'width' => 'full', 'visible' => true]],
        ])->assertForbidden();

        $this->delete(route('client.dashboard.destroy', $this->company))->assertForbidden();

        // Document uploads and deletions are refused.
        $this->post(route('client.documents.store', $this->company), [
            'files' => [UploadedFile::fake()->create('invoice.pdf', 10)],
            'file_count' => 1,
            'type' => DocumentType::Invoice->value,
            'year' => 2026,
            'month' => 6,
        ])->assertForbidden();

        $this->delete(route('client.documents.destroy', [$this->company, $document]))
            ->assertForbidden();

        // Verification mail and GET verification link are refused.
        $this->post(route('verification.send'))->assertForbidden();

        $unverifiedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(10),
            ['id' => $this->client->getKey(), 'hash' => sha1($this->client->getEmailForVerification())],
        );
        $this->get($unverifiedUrl)->assertForbidden();

        $this->client->refresh();
        $this->assertSame($originalName, $this->client->name);
        $this->assertSame($originalEmail, $this->client->email);
        $this->assertSame($originalPassword, $this->client->password);
        $this->assertSame(0, DashboardLayout::query()->count());
        $this->assertSame(1, Document::query()->count());
        $this->assertDatabaseMissing('activity_log', ['event' => 'documents.uploaded']);
        $this->assertDatabaseMissing('activity_log', ['event' => 'documents.deleted']);
    }

    /**
     * Impersonating an accountant must likewise refuse company, import,
     * document, and account mutations so nothing is written or audited under
     * the accountant's identity.
     */
    #[Test]
    public function impersonated_accountant_session_blocks_all_mutations(): void
    {
        $import = Import::factory()->status(ImportStatus::Parsed)->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->accountant->getKey(),
            'imported_at' => null,
        ]);

        $document = Document::factory()->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->client->getKey(),
        ]);
        Storage::disk('private')->put($document->file_path, 'pdf-content');

        $originalCompanyName = $this->company->name;

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $this->get(route('accountant.companies.index'))->assertOk();
        $this->get(route('accountant.companies.show', $this->company))->assertOk();

        $this->post(route('accountant.companies.store'), [
            'name' => 'Unauthorized Co',
            'eik' => '123456789',
        ])->assertForbidden();

        $this->patch(route('accountant.companies.update', $this->company), [
            'name' => 'Mutated Co',
            'eik' => $this->company->eik,
        ])->assertForbidden();

        $this->post(route('accountant.imports.store', $this->company), [
            'files' => [UploadedFile::fake()->create('report.xls', 10)],
            'year' => 2026,
            'month' => 6,
        ])->assertForbidden();

        $this->post(route('accountant.imports.confirm', $import))->assertForbidden();
        $this->delete(route('accountant.imports.destroy', $import))->assertForbidden();

        $this->post(route('accountant.documents.store', $this->company), [
            'files' => [UploadedFile::fake()->create('invoice.pdf', 10)],
            'file_count' => 1,
            'type' => DocumentType::Invoice->value,
            'year' => 2026,
            'month' => 6,
        ])->assertForbidden();

        $this->delete(route('accountant.documents.destroy', [$this->company, $document]))
            ->assertForbidden();

        $this->patch(route('accountant.profile.update'), [
            'name' => 'Tampered Accountant',
            'email' => $this->accountant->email,
        ])->assertForbidden();

        $this->put(route('accountant.user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertForbidden();

        $this->assertSame(1, Company::query()->count());
        $this->assertSame($originalCompanyName, $this->company->refresh()->name);
        $this->assertSame(ImportStatus::Parsed, $import->refresh()->status);
        $this->assertDatabaseHas('imports', ['id' => $import->getKey()]);
        $this->assertDatabaseHas('documents', ['id' => $document->getKey()]);
        $this->assertDatabaseMissing('activity_log', ['event' => 'import.published']);
        $this->assertDatabaseMissing('activity_log', ['event' => 'import.deleted']);
    }

    /**
     * Exiting impersonation, logging out, and switching the viewing language
     * remain available — and switching language must stay session-only without
     * mutating the target user's stored locale.
     */
    #[Test]
    public function impersonated_session_allows_exit_logout_and_session_only_locale_switch(): void
    {
        $this->client->forceFill(['locale' => 'bg'])->save();

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect(route('client.home'));

        $this->from(route('client.overview', $this->company))
            ->post(route('locale.update'), ['locale' => 'en'])
            ->assertRedirect(route('client.overview', $this->company));

        // The target user's persisted preference must never change.
        $this->assertSame('bg', $this->client->refresh()->locale);

        // The viewing session itself renders in the chosen language.
        $this->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('locale', 'en'));

        // Stopping impersonation works, restores the superadmin, and drops the
        // temporary viewing locale.
        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertAuthenticatedAs($this->superadmin);
        $this->assertNull(session('impersonation_locale'));
        $this->get(route('superadmin.users.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('locale', $this->superadmin->locale));

        // Logging out directly while impersonating also works.
        $this->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect(route('client.home'));

        $this->post(route('logout'))
            ->assertRedirect('/');

        $this->assertGuest();
    }

    /**
     * Read-only downloads and views during impersonation must record both
     * impersonating=true and impersonator_id so the audit trail never
     * misattributes them solely to the target user.
     */
    #[Test]
    public function read_only_audit_events_during_impersonation_record_impersonator_metadata(): void
    {
        $document = Document::factory()->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->client->getKey(),
        ]);
        Storage::disk('private')->put($document->file_path, 'pdf-content');

        $import = Import::factory()->status(ImportStatus::Imported)->create([
            'company_id' => $this->company->getKey(),
            'uploaded_by' => $this->accountant->getKey(),
        ]);
        Storage::disk('private')->put($import->file_path, 'xls-content');

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $this->client))
            ->assertRedirect(route('client.home'));

        $this->get(route('client.overview', $this->company))->assertOk();
        $this->get(route('client.documents.download', [$this->company, $document]))->assertOk();
        $this->get(route('client.documents.archive', $this->company))->assertOk();
        $this->get(route('client.reports.download', [$this->company, $import]))->assertOk();

        foreach (['company.viewed', 'document.downloaded', 'documents.archived', 'import.downloaded'] as $event) {
            $activity = Activity::query()->where('event', $event)->latest('id')->first();

            $this->assertNotNull($activity, "Expected audit event {$event} to be recorded.");
            $this->assertTrue($activity->properties->get('impersonating'), "Event {$event} must record impersonating=true.");
            $this->assertSame(
                $this->superadmin->getKey(),
                $activity->properties->get('impersonator_id'),
                "Event {$event} must record impersonator_id.",
            );
        }
    }

    /**
     * POST /logout while impersonating must preserve the innocent target user's
     * remember_token (read-only boundary) while rotating the impersonating
     * superadmin's remember_token so prior superadmin recaller cookies stop working.
     */
    #[Test]
    public function logging_out_during_impersonation_preserves_target_remember_token_and_rotates_impersonators(): void
    {
        $superadmin = User::factory()->superadmin()->create([
            'password' => Hash::make('superadmin-unique-pass'),
        ]);
        $client = User::factory()->client()->create([
            'password' => Hash::make('client-unique-pass'),
            'remember_token' => 'client-existing-remember-token-1234567890',
        ]);
        $this->company->users()->attach($client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);

        // Sign in as superadmin with remember=true so a real recaller cookie exists.
        $loginResponse = $this->post(route('login.store'), [
            'email' => $superadmin->email,
            'password' => 'superadmin-unique-pass',
            'remember' => 'on',
        ])->assertSessionHasNoErrors();

        // Populate AuthenticateSession password_hash_web before impersonation.
        $this->get(route('superadmin.users.index'))->assertOk();

        $recallerName = Auth::guard('web')->getRecallerName();
        $superadminRecaller = collect($loginResponse->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === $recallerName);

        $this->assertNotNull($superadminRecaller);

        $originalSuperadminToken = $superadmin->refresh()->remember_token;
        $originalClientToken = $client->refresh()->remember_token;
        $this->assertNotEmpty($originalSuperadminToken);
        $this->assertSame('client-existing-remember-token-1234567890', $originalClientToken);

        // Start impersonation and log out directly.
        $this->post(route('superadmin.users.impersonate', $client))
            ->assertRedirect(route('client.home'));

        $this->post(route('logout'))
            ->assertRedirect('/');

        $this->assertGuest();

        // Client's remember_token must remain completely untouched.
        $this->assertSame($originalClientToken, $client->refresh()->remember_token);

        // Superadmin's remember_token must be rotated.
        $rotatedSuperadminToken = $superadmin->refresh()->remember_token;
        $this->assertNotEmpty($rotatedSuperadminToken);
        $this->assertNotSame($originalSuperadminToken, $rotatedSuperadminToken);

        // Audit trail records the impersonation stop via logout.
        $activity = Activity::query()
            ->where('event', 'impersonation.stopped')
            ->latest('id')
            ->first();
        $this->assertNotNull($activity);
        $this->assertTrue($superadmin->is($activity->causer));
        $this->assertTrue($client->is($activity->subject));

        // The next page carries Inertia clearHistory: true.
        $homePage = $this->get('/')->assertOk()->viewData('page');
        $this->assertTrue($homePage['clearHistory'] ?? false);

        // Replaying the superadmin's pre-logout recaller cookie must not authenticate.
        $this->actingAsGuest();
        $this->flushSession();

        $this->withUnencryptedCookie($recallerName, (string) $superadminRecaller->getValue())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /**
     * Explicit POST /logout during impersonation must still rotate the
     * impersonator's remember_token (and leave the target's untouched) even if
     * the target was deactivated or the impersonator was demoted right before
     * logout was clicked.
     */
    #[Test]
    public function logging_out_during_impersonation_still_rotates_impersonator_token_after_target_deactivation_or_demotion(): void
    {
        // Case 1: target deactivated before explicit POST /logout.
        $superadmin = User::factory()->superadmin()->create([
            'remember_token' => 'superadmin-token-before-target-deactivation',
        ]);
        $client = User::factory()->client()->create([
            'remember_token' => 'client-token-before-deactivation',
        ]);

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $client))
            ->assertRedirect(route('client.home'));

        $client->forceFill(['is_active' => false])->saveQuietly();

        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
        $this->assertSame('client-token-before-deactivation', $client->refresh()->remember_token);
        $this->assertNotSame('superadmin-token-before-target-deactivation', $superadmin->refresh()->remember_token);

        // Case 2: impersonator demoted before explicit POST /logout.
        $this->flushSession();
        $demotedAdmin = User::factory()->superadmin()->create([
            'remember_token' => 'superadmin-token-before-demotion',
        ]);
        $secondClient = User::factory()->client()->create([
            'remember_token' => 'second-client-token',
        ]);

        $this->actingAs($demotedAdmin)
            ->post(route('superadmin.users.impersonate', $secondClient))
            ->assertRedirect(route('client.home'));

        $demotedAdmin->forceFill(['role' => UserRole::Accountant])->saveQuietly();

        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
        $this->assertSame('second-client-token', $secondClient->refresh()->remember_token);
        $this->assertNotSame('superadmin-token-before-demotion', $demotedAdmin->refresh()->remember_token);
    }

    /**
     * Normal (non-impersonated) POST /logout must continue rotating the signed-out
     * user's remember_token and invalidating prior recaller cookies.
     */
    #[Test]
    public function normal_logout_still_rotates_remember_token_and_invalidates_recaller(): void
    {
        $user = User::factory()->accountant()->create();

        $loginResponse = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
            'remember' => 'on',
        ])->assertSessionHasNoErrors();

        $recallerName = Auth::guard('web')->getRecallerName();
        $recallerCookie = collect($loginResponse->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === $recallerName);
        $this->assertNotNull($recallerCookie);

        $originalToken = $user->refresh()->remember_token;

        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
        $this->assertNotSame($originalToken, $user->refresh()->remember_token);

        $this->actingAsGuest();
        $this->flushSession();

        $this->withUnencryptedCookie($recallerName, (string) $recallerCookie->getValue())
            ->get(route('dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /**
     * DELETE /impersonate must stay outside the verified middleware so a
     * superadmin impersonating an unverified user while email verification is
     * required can still exit impersonation instead of being trapped on
     * verification.notice.
     */
    #[Test]
    public function superadmin_can_exit_impersonation_of_unverified_user_when_verification_is_required(): void
    {
        Setting::put('require_email_verification', true);

        $unverifiedClient = User::factory()->client()->unverified()->create();

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.impersonate', $unverifiedClient))
            ->assertRedirect(route('client.home'));

        // Prove the verified middleware is actively enforcing verification on
        // the impersonated session while DELETE /impersonate still escapes it.
        $this->get(route('client.home'))
            ->assertRedirect(route('verification.notice'));

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $this->assertAuthenticatedAs($this->superadmin);
    }

    /**
     * Impersonation::resolveValidImpersonator() must fail closed when the
     * session holds impersonator_id with a missing, empty, or non-string
     * impersonator_password_hash — both on normal requests and on DELETE /impersonate.
     */
    #[Test]
    public function impersonation_fails_closed_when_password_fingerprint_is_missing_from_session(): void
    {
        foreach ([null, '', ['not-a-string'], 12345] as $invalidHash) {
            $session = ['impersonator_id' => $this->superadmin->getKey()];

            if ($invalidHash !== null) {
                $session['impersonator_password_hash'] = $invalidHash;
            }

            $this->actingAs($this->client)
                ->withSession($session)
                ->get(route('client.overview', $this->company))
                ->assertRedirect(route('login'));

            $this->assertGuest();
            $this->flushSession();
        }

        // Direct DELETE /impersonate without a valid fingerprint must terminate
        // the session as guest rather than restoring the superadmin.
        $this->actingAs($this->client)
            ->withSession(['impersonator_id' => $this->superadmin->getKey()])
            ->delete(route('impersonate.stop'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }
}
