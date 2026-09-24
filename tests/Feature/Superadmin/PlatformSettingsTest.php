<?php

namespace Tests\Feature\Superadmin;

use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use App\Support\Platform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlatformSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superadmin = User::factory()->superadmin()->create();
    }

    #[Test]
    public function the_page_shows_the_current_values_and_the_mail_transport(): void
    {
        Setting::put('email_enabled', false);

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.settings.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('superadmin/settings')
                ->where('settings.email_enabled', false)
                ->where('settings.closing_account_prefixes', ['12'])
                ->where('mail.transport', 'array')
                // The test transport keeps mail in memory, which is exactly
                // the situation the page is meant to warn about.
                ->where('mail.delivers', false)
            );
    }

    /**
     * The second-factor switch applies to whoever turns it on, so the page
     * warns a superadmin who has not enrolled that saving will hold them at
     * their own security screen. It reads their state off the shared props.
     */
    #[Test]
    public function the_page_knows_whether_the_reader_has_a_second_factor(): void
    {
        $this->actingAs($this->superadmin)
            ->get(route('superadmin.settings.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.user.two_factor_enabled', false));

        $this->superadmin->forceFill([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($this->superadmin)
            ->get(route('superadmin.settings.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.user.two_factor_enabled', true));
    }

    /**
     * A browser leaves an unchecked box out of the submission entirely, so a
     * switch read from what arrived could be turned on but never off.
     */
    #[Test]
    public function a_toggle_that_is_left_out_of_the_form_is_switched_off(): void
    {
        Setting::put('email_enabled', true);
        Setting::put('require_two_factor_for_admins', true);

        // The switch this test is turning off is the one that would otherwise
        // send this superadmin to their own security screen on the way in.
        $this->superadmin->forceFill([
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.settings.update'), [
                'default_locale' => 'bg',
                'stale_after_days' => 45,
                'closing_account_prefixes' => ['12'],
            ])
            ->assertSessionHas('success');

        $this->assertFalse(Setting::get('email_enabled'));
        $this->assertFalse(Setting::get('require_two_factor_for_admins'));
    }

    #[Test]
    public function a_checked_toggle_is_stored(): void
    {
        Setting::put('email_enabled', false);

        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.settings.update'), [
                'default_locale' => 'en',
                'stale_after_days' => 30,
                'closing_account_prefixes' => ['12', '123'],
                'email_enabled' => '1',
            ]);

        $this->assertTrue(Setting::get('email_enabled'));
        $this->assertSame('en', Setting::get('default_locale'));
        $this->assertSame(30, Setting::get('stale_after_days'));
        $this->assertSame(['12', '123'], Setting::get('closing_account_prefixes'));
    }

    /**
     * A control that changes nothing is worse than a badly named one, so both
     * of the values on this page are followed through to where they are read.
     */
    #[Test]
    public function the_stale_threshold_reaches_the_screens_that_use_it(): void
    {
        Setting::put('stale_after_days', 10);

        $this->actingAs($this->superadmin)
            ->get(route('accountant.companies.index'))
            ->assertInertia(fn ($page) => $page->where('staleAfterDays', 10));

        $this->assertSame(10, Platform::staleAfterDays());
    }

    #[Test]
    public function the_closing_accounts_setting_is_what_a_company_falls_back_to(): void
    {
        Setting::put('closing_account_prefixes', ['123']);

        $this->assertSame(['123'], Company::factory()->create()->closingAccountPrefixes());

        // A company that states its own rule keeps it.
        $own = Company::factory()->create(['closing_account_prefixes' => ['99']]);

        $this->assertSame(['99'], $own->closingAccountPrefixes());
    }

    #[Test]
    public function an_accountant_cannot_change_platform_settings(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('superadmin.settings.edit'))
            ->assertForbidden();
    }

    #[Test]
    public function updating_closing_account_prefixes_increments_company_data_versions(): void
    {
        $companyA = Company::factory()->create(['data_version' => 1]);
        $companyB = Company::factory()->create(['data_version' => 3]);

        // Saving without changing closing_account_prefixes leaves data_version untouched.
        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.settings.update'), [
                'default_locale' => 'bg',
                'stale_after_days' => 45,
                'closing_account_prefixes' => ['12'],
            ])
            ->assertSessionHas('success');

        $this->assertSame(1, $companyA->fresh()->data_version);
        $this->assertSame(3, $companyB->fresh()->data_version);

        // Changing closing_account_prefixes bumps data_version across companies.
        $this->actingAs($this->superadmin)
            ->patch(route('superadmin.settings.update'), [
                'default_locale' => 'bg',
                'stale_after_days' => 45,
                'closing_account_prefixes' => ['12', '123'],
            ])
            ->assertSessionHas('success');

        $this->assertSame(2, $companyA->fresh()->data_version);
        $this->assertSame(4, $companyB->fresh()->data_version);
    }

    #[Test]
    public function default_locale_applies_to_guest_screens_and_new_accounts(): void
    {
        Setting::put('default_locale', 'en');

        $this->assertSame('en', Platform::defaultLocale());

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('locale', 'en'));

        $this->actingAs($this->superadmin)
            ->post(route('superadmin.users.store'), [
                'name' => 'New Client',
                'email' => 'new-client@example.com',
                'role' => 'client',
                'password' => 'correct-horse-battery-staple',
                'password_confirmation' => 'correct-horse-battery-staple',
            ])
            ->assertRedirect();

        $created = User::query()->where('email', 'new-client@example.com')->firstOrFail();
        $this->assertSame('en', $created->locale);
    }
}
