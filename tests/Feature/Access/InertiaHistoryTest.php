<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Support\SessionKey;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Browser history state and HTTP caching across session boundaries.
 *
 * Tenant accounting figures live inside Inertia's page payloads, so history
 * encryption keeps them unreadable after sign-out, clearHistory drops the
 * decryption key at every identity transition, and Cache-Control: no-store
 * prevents bfcache from restoring authenticated screens.
 */
class InertiaHistoryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function authenticated_inertia_pages_encrypt_history_and_forbid_caching(): void
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $response = $this->actingAs($client)
            ->get(route('client.overview', $company))
            ->assertOk();

        $page = $response->viewData('page');

        $this->assertTrue($page['encryptHistory'] ?? false, 'Authenticated Inertia pages must set encryptHistory.');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
    }

    #[Test]
    public function unauthenticated_public_pages_do_not_force_no_store_caching(): void
    {
        $response = $this->get('/')->assertOk();
        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringNotContainsString('no-store', $cacheControl);
    }

    #[Test]
    public function signing_out_clears_inertia_history_on_the_next_page(): void
    {
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertRedirect('/');

        $this->assertTrue(
            (bool) session(SessionKey::CLEAR_HISTORY),
            'LogoutResponse itself must flag Inertia history for clearing.',
        );

        $response = $this->get('/')->assertOk();
        $page = $response->viewData('page');

        $this->assertTrue($page['clearHistory'] ?? false, 'Logout must instruct Inertia to clear history.');
    }

    #[Test]
    public function ejecting_a_deactivated_account_clears_inertia_history(): void
    {
        $user = User::factory()->accountant()->inactive()->create();

        $this->actingAs($user)
            ->get(route('accountant.companies.index'))
            ->assertRedirect(route('login'));

        $this->assertTrue(
            (bool) session(SessionKey::CLEAR_HISTORY),
            'Deactivation ejection itself must flag Inertia history for clearing.',
        );

        $response = $this->get(route('login'))->assertOk();
        $page = $response->viewData('page');

        $this->assertTrue($page['clearHistory'] ?? false, 'Deactivation ejection must clear Inertia history.');
    }

    #[Test]
    public function starting_and_stopping_impersonation_clears_inertia_history(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $accountant = User::factory()->accountant()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $accountant))
            ->assertRedirect(route('accountant.companies.index'));

        $impersonatedPage = $this->get(route('accountant.companies.index'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue($impersonatedPage['clearHistory'] ?? false, 'Starting impersonation must clear Inertia history.');

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('superadmin.users.index'));

        $returnedPage = $this->get(route('superadmin.users.index'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue($returnedPage['clearHistory'] ?? false, 'Stopping impersonation must clear Inertia history.');
    }

    #[Test]
    public function ejecting_a_revoked_impersonator_clears_inertia_history(): void
    {
        $superadmin = User::factory()->superadmin()->create();
        $accountant = User::factory()->accountant()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.impersonate', $accountant))
            ->assertRedirect();

        // Consume the start-impersonation clearHistory flag so we test the stop path cleanly.
        $this->get(route('accountant.companies.index'))->assertOk();

        $superadmin->forceFill(['is_active' => false])->saveQuietly();

        $this->delete(route('impersonate.stop'))
            ->assertRedirect(route('login'));

        $this->assertTrue(
            (bool) session(SessionKey::CLEAR_HISTORY),
            'Impersonation::terminateSession() itself must flag Inertia history for clearing.',
        );

        $loginPage = $this->get(route('login'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue($loginPage['clearHistory'] ?? false, 'Ejecting a revoked impersonator must clear Inertia history.');
    }

    /**
     * Passive session expiry, AuthenticateSession revocation, or cross-tab
     * logout land the browser on /login (or another guest auth/landing page)
     * without going through LogoutResponse. Rendering those views must emit
     * clearHistory: true on both full-page HTML and X-Inertia SPA visits.
     */
    #[Test]
    public function rendering_the_login_page_always_clears_inertia_history(): void
    {
        // Direct guest visit (mirrors idle timeout / cross-tab logout redirect).
        $loginPage = $this->get(route('login'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue($loginPage['clearHistory'] ?? false, 'GET /login must always set clearHistory: true.');

        // SPA XHR redirect visit with X-Inertia header.
        $version = $loginPage['version'] ?? '';
        $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
        ])
            ->get(route('login'))
            ->assertOk()
            ->assertJsonPath('clearHistory', true);

        $this->flushHeaders();

        // Other guest landing/auth pages also clear any surviving tab historyKey.
        $this->assertTrue(($this->get('/')->assertOk()->viewData('page'))['clearHistory'] ?? false);
        $this->assertTrue(($this->get(route('password.request'))->assertOk()->viewData('page'))['clearHistory'] ?? false);
        $this->assertTrue(($this->get(route('password.reset', 'dummy-token'))->assertOk()->viewData('page'))['clearHistory'] ?? false);

        // AuthenticateSession ejection after a password reset from another client.
        $user = User::factory()->accountant()->create();

        $this->actingAs($user)
            ->get(route('accountant.companies.index'))
            ->assertOk();

        $user->forceFill(['password' => Hash::make('changed-elsewhere')])->save();

        $this->get(route('accountant.companies.index'))
            ->assertRedirect(route('login'));

        $afterRevocationLoginPage = $this->get(route('login'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue(
            $afterRevocationLoginPage['clearHistory'] ?? false,
            'Reaching /login after AuthenticateSession ejection must emit clearHistory: true.',
        );
    }

    /**
     * Signing in — with or without a second factor — must also emit
     * clearHistory: true on the first authenticated screen so a second user
     * signing in on a shared tab can never decrypt the prior user's history.
     */
    #[Test]
    public function signing_in_with_or_without_two_factor_clears_inertia_history(): void
    {
        $accountant = User::factory()->accountant()->create();

        $this->post(route('login.store'), [
            'email' => $accountant->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))
            ->assertRedirect(route('accountant.companies.index'));

        $landingPage = $this->get(route('accountant.companies.index'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue($landingPage['clearHistory'] ?? false, 'LoginResponse must clear Inertia history.');

        // Repeat through the 2FA login path.
        $this->actingAsGuest();
        $this->flushSession();

        $google2fa = app(Google2FA::class);
        $secret = $google2fa->generateSecretKey();
        $twoFactorAccountant = User::factory()->accountant()->create([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
            'two_factor_confirmed_at' => now(),
        ]);

        $this->post(route('login.store'), [
            'email' => $twoFactorAccountant->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), [
            'code' => $google2fa->getCurrentOtp($secret),
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))
            ->assertRedirect(route('accountant.companies.index'));

        $twoFactorLandingPage = $this->get(route('accountant.companies.index'))
            ->assertOk()
            ->viewData('page');

        $this->assertTrue($twoFactorLandingPage['clearHistory'] ?? false, 'TwoFactorLoginResponse must clear Inertia history.');
    }
}
