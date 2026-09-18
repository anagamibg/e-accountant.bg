<?php

namespace Tests\Feature\Dashboards;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\DashboardLayout;
use App\Models\User;
use App\Support\DashboardModules;
use App\Support\Impersonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * How a customer arranges their own overview.
 *
 * The arrangement belongs to the person and to one company. Staff reading the
 * same dashboards get the default one, because the figures are not theirs to
 * rearrange.
 */
class DashboardLayoutTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->client = User::factory()->client()->create();
        $this->company->users()->attach($this->client, [
            'role_in_company' => CompanyRole::Client->value,
        ]);
    }

    #[Test]
    public function the_default_arrangement_is_used_until_something_is_saved(): void
    {
        $this->actingAs($this->client)
            ->get(route('client.overview', $this->company))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('client/overview')
                ->has('layout.modules', count(DashboardModules::keys()))
                ->where('layout.can_customise', true)
                ->where('layout.is_custom', false)
                ->where('layout.modules.0.key', 'revenue')
            );
    }

    #[Test]
    public function a_customer_saves_their_own_arrangement(): void
    {
        $this->actingAs($this->client)
            ->put(route('client.dashboard.update', $this->company), [
                'modules' => [
                    ['key' => 'cash_flow', 'width' => 'full', 'visible' => true],
                    ['key' => 'revenue', 'width' => 'half', 'visible' => false],
                ],
            ])
            ->assertRedirect();

        $response = $this->actingAs($this->client)
            ->get(route('client.overview', $this->company))
            ->assertInertia(fn ($page) => $page
                ->where('layout.is_custom', true)
                ->where('layout.modules.0.key', 'cash_flow')
                ->where('layout.modules.0.width', 'full')
                // Every other block is put in around the two they arranged.
                ->has('layout.modules', count(DashboardModules::keys()))
                ->etc()
            );

        $modules = collect($response->viewData('page')['props']['layout']['modules']);

        $this->assertFalse($modules->firstWhere('key', 'revenue')['visible']);
        $this->assertLessThan(
            $modules->search(fn (array $entry): bool => $entry['key'] === 'revenue'),
            $modules->search(fn (array $entry): bool => $entry['key'] === 'cash_flow'),
            'The order they saved must survive the blocks they never saw.',
        );
    }

    #[Test]
    public function a_block_added_later_lands_beside_the_one_it_belongs_with(): void
    {
        // An arrangement saved before the two breakdown charts existed.
        $keys = collect(DashboardModules::normalise([
            ['key' => 'coverage', 'width' => 'half', 'visible' => true],
            ['key' => 'revenue_vs_expenses', 'width' => 'half', 'visible' => true],
        ]))->pluck('key')->all();

        $position = array_search('expense_elements', $keys, true);

        $this->assertSame(
            'revenue_vs_expenses',
            $keys[$position - 1],
            'A new chart must not be dumped at the end of a page somebody arranged.',
        );
        $this->assertSame('revenue_elements', $keys[$position + 1]);
        $this->assertCount(count(DashboardModules::keys()), $keys);
    }

    /** A block that is switched off costs nothing to leave off. */
    #[Test]
    public function figures_are_computed_only_for_the_blocks_on_screen(): void
    {
        $this->saveLayout($this->onlyShowing('revenue'));

        $this->actingAs($this->client)
            ->get(route('client.overview', $this->company))
            ->assertInertia(fn ($page) => $page
                ->has('summary')
                ->missing('monthly')
                ->missing('cashFlow')
                ->missing('topSuppliers')
                ->etc()
            );
    }

    /**
     * While arranging, a block dragged in from the library has to show real
     * figures at once rather than after the next save.
     */
    #[Test]
    public function every_block_is_computed_while_arranging(): void
    {
        $this->saveLayout($this->onlyShowing('revenue'));

        $this->actingAs($this->client)
            ->withHeader('X-Customising', '1')
            ->get(route('client.overview', $this->company))
            ->assertInertia(fn ($page) => $page
                ->has('summary')
                ->has('monthly')
                ->has('cashFlow')
                ->has('topSuppliers')
                ->etc()
            );
    }

    #[Test]
    public function resetting_removes_the_saved_arrangement(): void
    {
        $this->saveLayout([
            ['key' => 'cash_flow', 'width' => 'full', 'visible' => true],
        ]);

        $this->actingAs($this->client)
            ->delete(route('client.dashboard.destroy', $this->company))
            ->assertRedirect();

        $this->assertSame(0, DashboardLayout::query()->count());
    }

    /** Staff are looking at somebody else's figures, not at their own screen. */
    #[Test]
    public function staff_get_the_default_and_cannot_save_over_it(): void
    {
        $accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);

        $this->actingAs($accountant)
            ->get(route('client.overview', $this->company))
            ->assertInertia(fn ($page) => $page->where('layout.can_customise', false));

        $this->actingAs($accountant)
            ->put(route('client.dashboard.update', $this->company), [
                'modules' => [['key' => 'revenue', 'width' => 'full', 'visible' => true]],
            ])
            ->assertForbidden();
    }

    /** Impersonation is for looking, and this would write to the account. */
    #[Test]
    public function an_impersonated_session_may_not_save(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($this->client)
            ->withSession([
                Impersonation::SESSION_KEY => $superadmin->getKey(),
                Impersonation::PASSWORD_HASH_KEY => Impersonation::passwordFingerprint($superadmin),
            ])
            ->put(route('client.dashboard.update', $this->company), [
                'modules' => [['key' => 'revenue', 'width' => 'full', 'visible' => true]],
            ])
            ->assertForbidden();
    }

    #[Test]
    public function a_block_that_no_longer_exists_is_dropped(): void
    {
        $layout = DashboardModules::normalise([
            ['key' => 'gone_in_a_later_release', 'width' => 'full', 'visible' => true],
            ['key' => 'cash_flow', 'width' => 'nonsense', 'visible' => true],
            ['key' => 'cash_flow', 'width' => 'half', 'visible' => false],
        ]);

        $this->assertSame('cash_flow', $layout[0]['key']);
        // An unusable width falls back to the block's own default.
        $this->assertSame(DashboardModules::DEFAULTS['cash_flow'], $layout[0]['width']);
        $this->assertCount(count(DashboardModules::keys()), $layout);
    }

    #[Test]
    public function an_arrangement_belongs_to_one_company(): void
    {
        $other = Company::factory()->create();
        $other->users()->attach($this->client, ['role_in_company' => CompanyRole::Client->value]);

        $this->saveLayout([['key' => 'cash_flow', 'width' => 'full', 'visible' => true]]);

        $this->actingAs($this->client)
            ->get(route('client.overview', $other))
            ->assertInertia(fn ($page) => $page
                ->where('layout.is_custom', false)
                ->where('layout.modules.0.key', 'revenue')
            );
    }

    /**
     * The whole arrangement with one block left on, which is what the screen
     * sends: every block is listed, switched on or off.
     *
     * @return array<int, array<string, mixed>>
     */
    private function onlyShowing(string $key): array
    {
        return array_map(
            static fn (array $entry): array => [...$entry, 'visible' => $entry['key'] === $key],
            DashboardModules::defaults(),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $modules
     */
    private function saveLayout(array $modules): void
    {
        $this->actingAs($this->client)
            ->put(route('client.dashboard.update', $this->company), ['modules' => $modules])
            ->assertSessionHasNoErrors();
    }
}
