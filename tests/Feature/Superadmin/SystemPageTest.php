<?php

namespace Tests\Feature\Superadmin;

use App\Models\User;
use App\Services\DependencyReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The system screen: which build is live and what is behind on updates.
 */
class SystemPageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_reports_the_running_build(): void
    {
        $this->actingAs(User::factory()->superadmin()->create())
            ->get(route('superadmin.system.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('superadmin/system')
                ->has('system.app.name')
                ->has('system.runtime.php')
                ->has('system.storage.disk_free_bytes')
                ->has('system.queue.failed')
                // Nothing is checked until somebody asks: the check makes
                // some sixty requests to two package registries.
                ->where('dependencies', null)
            );
    }

    #[Test]
    public function an_accountant_may_not_open_it(): void
    {
        $this->actingAs(User::factory()->accountant()->create())
            ->get(route('superadmin.system.index'))
            ->assertForbidden();
    }

    #[Test]
    public function the_update_check_compares_installed_versions_with_the_registries(): void
    {
        Http::fake([
            'repo.packagist.org/*' => Http::response([
                'packages' => [
                    'laravel/framework' => [
                        ['version' => 'v99.0.0'],
                        ['version' => 'v98.0.0'],
                    ],
                ],
            ]),
            'registry.npmjs.org/*' => Http::response(['version' => '99.0.0']),
        ]);

        $this->actingAs(User::factory()->superadmin()->create())
            ->post(route('superadmin.system.updates'))
            ->assertRedirect();

        $report = app(DependencyReport::class)->cached();

        $this->assertNotNull($report);

        $framework = collect($report['php'])->firstWhere('name', 'laravel/framework');

        $this->assertSame('99.0.0', $framework['latest']);
        $this->assertTrue($framework['outdated']);
        $this->assertTrue($framework['major']);
    }

    /** A pre-release is not something to be told about. */
    #[Test]
    public function it_ignores_unstable_releases(): void
    {
        Http::fake([
            'repo.packagist.org/*' => Http::response([
                'packages' => [
                    'laravel/framework' => [
                        ['version' => 'v99.0.0-beta.1'],
                        ['version' => 'v0.0.1'],
                    ],
                ],
            ]),
            'registry.npmjs.org/*' => Http::response(['version' => '0.0.1']),
        ]);

        $this->actingAs(User::factory()->superadmin()->create())
            ->post(route('superadmin.system.updates'));

        $report = app(DependencyReport::class)->cached();
        $framework = collect($report['php'])->firstWhere('name', 'laravel/framework');

        $this->assertSame('0.0.1', $framework['latest']);
        $this->assertFalse($framework['outdated']);
    }
}
