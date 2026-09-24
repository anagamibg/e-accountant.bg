<?php

namespace Tests\Feature\Access;

use App\Enums\CompanyRole;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Services\DashboardMetrics;
use App\Support\CompanyCache;
use App\Support\Period;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Creating and removing companies and the people attached to them.
 */
class CompanyLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * An accountant only sees companies assigned to them, so a company they
     * create has to stay in reach.
     */
    #[Test]
    public function an_accountant_keeps_the_company_they_create(): void
    {
        $accountant = User::factory()->accountant()->create();

        $this->actingAs($accountant)->post(route('accountant.companies.store'), [
            'name' => 'Ново ЕООД',
            'eik' => '206777328',
        ]);

        $company = Company::query()->firstWhere('eik', '206777328');

        $this->assertTrue($accountant->isAccountantFor($company));
    }

    /**
     * A superadmin sees everything already. Attaching them without asking is
     * how one ends up listed as the accountant of every company.
     */
    #[Test]
    public function a_superadmin_is_not_attached_unless_they_ask(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->post(route('accountant.companies.store'), [
            'name' => 'Ново ЕООД',
            'eik' => '206777328',
        ]);

        $this->assertSame(0, Company::query()->firstWhere('eik', '206777328')->users()->count());
    }

    #[Test]
    public function a_superadmin_can_ask_to_be_attached(): void
    {
        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)->post(route('accountant.companies.store'), [
            'name' => 'Ново ЕООД',
            'eik' => '206777328',
            'assign_me' => '1',
        ]);

        $company = Company::query()->firstWhere('eik', '206777328');

        $this->assertTrue($superadmin->isAccountantFor($company));
    }

    #[Test]
    public function a_new_account_can_be_given_companies_and_a_password(): void
    {
        $first = Company::factory()->create();
        $second = Company::factory()->create();

        $this->actingAs(User::factory()->superadmin()->create())
            ->post(route('superadmin.users.store'), [
                'name' => 'Иван Иванов',
                'email' => 'ivan@example.test',
                'role' => UserRole::Client->value,
                'company_ids' => [$first->id, $second->id],
                'password' => 'a-carefully-chosen-one',
                'password_confirmation' => 'a-carefully-chosen-one',
            ])
            ->assertSessionHas('success', __('superadmin.user_created_with_password'));

        $user = User::query()->firstWhere('email', 'ivan@example.test');

        $this->assertTrue(Hash::check('a-carefully-chosen-one', $user->password));
        $this->assertSame(2, $user->companies()->count());
        $this->assertSame(
            CompanyRole::Client->value,
            $user->companies()->first()->getRelationValue('pivot')->getAttribute('role_in_company'),
        );
    }

    /** Staff upload, so they are attached as accountants rather than clients. */
    #[Test]
    public function an_accountant_is_attached_in_the_role_they_work_in(): void
    {
        $company = Company::factory()->create();

        $this->actingAs(User::factory()->superadmin()->create())
            ->post(route('superadmin.users.store'), [
                'name' => 'Колега',
                'email' => 'colleague@example.test',
                'role' => UserRole::Accountant->value,
                'company_ids' => [$company->id],
            ]);

        $user = User::query()->firstWhere('email', 'colleague@example.test');

        $this->assertSame(
            CompanyRole::Accountant->value,
            $user->companies()->first()->getRelationValue('pivot')->getAttribute('role_in_company'),
        );
    }

    #[Test]
    public function deleting_a_company_needs_its_name_typed_back(): void
    {
        $company = Company::factory()->create(['name' => 'Орбитал Софт ЕООД']);

        $this->actingAs(User::factory()->superadmin()->create())
            ->delete(route('superadmin.companies.destroy', $company), ['confirm' => 'something else'])
            ->assertSessionHasErrors('confirm');

        $this->assertNotNull(Company::query()->find($company->getKey()));
    }

    #[Test]
    public function deleting_a_company_takes_its_data_and_its_files(): void
    {
        Storage::fake('private');

        $company = Company::factory()->create(['name' => 'Орбитал Софт ЕООД']);
        $client = User::factory()->client()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        Storage::disk('private')->put("companies/{$company->id}/imports/1/report.xls", 'x');

        $this->actingAs(User::factory()->superadmin()->create())
            ->delete(route('superadmin.companies.destroy', $company), ['confirm' => 'Орбитал Софт ЕООД'])
            ->assertRedirect(route('superadmin.companies.index'));

        // Gone for good, not hidden: the figures and the spreadsheets behind
        // them should not outlive the company they belong to.
        $this->assertNull(Company::withTrashed()->find($company->getKey()));
        $this->assertSame(0, $client->companies()->count());
        Storage::disk('private')->assertDirectoryEmpty("companies/{$company->id}");
    }

    #[Test]
    public function an_accountant_cannot_delete_a_company(): void
    {
        $company = Company::factory()->create();

        $this->actingAs(User::factory()->accountant()->create())
            ->delete(route('superadmin.companies.destroy', $company), ['confirm' => $company->name])
            ->assertForbidden();
    }

    #[Test]
    public function deleting_a_company_purges_its_cached_aggregates_without_touching_other_companies(): void
    {
        $originalDefault = config('cache.default');
        $originalPath = config('cache.stores.file.path');
        $originalLockPath = config('cache.stores.file.lock_path');
        $cachePath = storage_path('framework/testing/company-erase-cache-'.uniqid('', true));
        File::ensureDirectoryExists($cachePath);

        try {
            config([
                'cache.default' => 'file',
                'cache.stores.file.path' => $cachePath,
                'cache.stores.file.lock_path' => $cachePath,
            ]);
            Cache::forgetDriver('file');
            Cache::setDefaultDriver('file');

            $target = Company::factory()->create(['name' => 'Изтрита ЕООД']);
            $other = Company::factory()->create(['name' => 'Активна ЕООД']);
            $period = Period::month(2026, 6);

            $metrics = app(DashboardMetrics::class);
            $metrics->summary($target, $period);
            $metrics->summary($other, $period);
            CompanyCache::remember($target, 'doc_types', now()->addHours(6), static fn (): array => ['Фактура']);

            $locale = app()->getLocale();
            $targetV1Summary = $target->cacheKey($locale.':summary:'.$period->key());
            $targetV1DocTypes = $target->cacheKey('doc_types');

            // Bump version and populate v2 as well to confirm multi-version purge.
            $target->bumpDataVersion();
            $metrics->summary($target, $period);
            $targetV2Summary = $target->cacheKey($locale.':summary:'.$period->key());
            $otherKey = $other->cacheKey($locale.':summary:'.$period->key());
            $indexKey = "company:{$target->id}:keys";

            $this->assertTrue(Cache::store('file')->has($targetV1Summary));
            $this->assertTrue(Cache::store('file')->has($targetV1DocTypes));
            $this->assertTrue(Cache::store('file')->has($targetV2Summary));
            $this->assertTrue(Cache::store('file')->has($indexKey));
            $this->assertTrue(Cache::store('file')->has($otherKey));

            $this->actingAs(User::factory()->superadmin()->create())
                ->delete(route('superadmin.companies.destroy', $target), ['confirm' => 'Изтрита ЕООД'])
                ->assertRedirect(route('superadmin.companies.index'));

            $this->assertFalse(Cache::store('file')->has($targetV1Summary));
            $this->assertFalse(Cache::store('file')->has($targetV1DocTypes));
            $this->assertFalse(Cache::store('file')->has($targetV2Summary));
            $this->assertFalse(Cache::store('file')->has($indexKey));
            $this->assertTrue(Cache::store('file')->has($otherKey));
        } finally {
            config([
                'cache.default' => $originalDefault,
                'cache.stores.file.path' => $originalPath,
                'cache.stores.file.lock_path' => $originalLockPath,
            ]);
            Cache::forgetDriver('file');
            Cache::setDefaultDriver((string) $originalDefault);
            File::deleteDirectory($cachePath);
        }
    }

    #[Test]
    public function deleting_a_company_purges_its_database_cache_entries(): void
    {
        $originalDefault = config('cache.default');

        try {
            config(['cache.default' => 'database']);
            Cache::forgetDriver('database');
            Cache::setDefaultDriver('database');

            $target = Company::factory()->create(['name' => 'БД Изтрита ЕООД']);
            $other = Company::factory()->create(['name' => 'БД Активна ЕООД']);
            $period = Period::month(2026, 6);

            $metrics = app(DashboardMetrics::class);
            $metrics->summary($target, $period);
            $metrics->summary($other, $period);
            CompanyCache::remember($target, 'doc_types', now()->addHours(6), static fn (): array => ['Фактура']);

            $locale = app()->getLocale();
            $targetV1Key = $target->cacheKey($locale.':summary:'.$period->key());
            $targetDocTypesKey = $target->cacheKey('doc_types');

            $target->bumpDataVersion();
            $metrics->summary($target, $period);
            $targetV2Key = $target->cacheKey($locale.':summary:'.$period->key());

            // Also seed a legacy untracked key under the company prefix to verify
            // DatabaseStore prefix cleanup catches pre-index entries too.
            $legacyKey = $target->cacheKey('legacy_untracked');
            Cache::store('database')->put($legacyKey, ['secret' => 42], now()->addHours(6));

            $otherKey = $other->cacheKey($locale.':summary:'.$period->key());

            $this->assertTrue(Cache::store('database')->has($targetV1Key));
            $this->assertTrue(Cache::store('database')->has($targetDocTypesKey));
            $this->assertTrue(Cache::store('database')->has($targetV2Key));
            $this->assertTrue(Cache::store('database')->has($legacyKey));
            $this->assertTrue(Cache::store('database')->has($otherKey));

            $this->actingAs(User::factory()->superadmin()->create())
                ->delete(route('superadmin.companies.destroy', $target), ['confirm' => 'БД Изтрита ЕООД'])
                ->assertRedirect(route('superadmin.companies.index'));

            $this->assertFalse(Cache::store('database')->has($targetV1Key));
            $this->assertFalse(Cache::store('database')->has($targetDocTypesKey));
            $this->assertFalse(Cache::store('database')->has($targetV2Key));
            $this->assertFalse(Cache::store('database')->has($legacyKey));
            $this->assertFalse(Cache::store('database')->has("company:{$target->id}:keys"));
            $this->assertTrue(Cache::store('database')->has($otherKey));
        } finally {
            config(['cache.default' => $originalDefault]);
            Cache::forgetDriver('database');
            Cache::setDefaultDriver((string) $originalDefault);
        }
    }

    #[Test]
    public function company_cache_persists_null_results_without_recomputing(): void
    {
        $company = Company::factory()->create();
        $calls = 0;

        $first = CompanyCache::remember($company, 'covers:202606', now()->addHours(6), function () use (&$calls): ?array {
            $calls++;

            return null;
        });

        $second = CompanyCache::remember($company, 'covers:202606', now()->addHours(6), function () use (&$calls): ?array {
            $calls++;

            return ['unexpected'];
        });

        $this->assertNull($first);
        $this->assertNull($second);
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function creating_a_user_rejects_soft_deleted_companies_and_handles_null_locale(): void
    {
        $trashed = Company::factory()->create();
        $trashed->delete();

        $superadmin = User::factory()->superadmin()->create();

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.store'), [
                'name' => 'Trashed Company Client',
                'email' => 'trashed-company@example.test',
                'role' => UserRole::Client->value,
                'company_ids' => [$trashed->id],
            ])
            ->assertSessionHasErrors('company_ids.0');

        $this->actingAs($superadmin)
            ->post(route('superadmin.users.store'), [
                'name' => 'Null Locale Client',
                'email' => 'null-locale@example.test',
                'role' => UserRole::Client->value,
                'locale' => null,
            ])
            ->assertSessionHasNoErrors();

        $created = User::query()->firstWhere('email', 'null-locale@example.test');
        $this->assertNotNull($created);
        $this->assertSame('bg', $created->locale);
    }
}
