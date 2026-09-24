<?php

namespace Tests\Feature\Superadmin;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Import;
use App\Models\TrialBalanceLine;
use App\Models\User;
use App\Services\ImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReportFixture;
use Tests\TestCase;

/**
 * A superadmin can clear up an upload without going through the accountant's
 * own screens — the same rules, from the platform-wide list.
 */
class ImportRemovalTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->company = Company::factory()->create([
            'name' => ReportFixture::COMPANY,
            'eik' => ReportFixture::EIK,
        ]);

        $this->accountant = User::factory()->accountant()->create();
        $this->company->users()->attach($this->accountant, [
            'role_in_company' => CompanyRole::Accountant->value,
        ]);
    }

    #[Test]
    public function a_superadmin_removes_an_upload_and_the_figures_with_it(): void
    {
        $import = $this->published();

        $this->actingAs(User::factory()->superadmin()->create())
            ->from(route('superadmin.imports.index'))
            ->delete(route('superadmin.imports.destroy', $import))
            ->assertSessionHas('success');

        $this->assertNull(Import::query()->find($import->getKey()));
        $this->assertSame(0, TrialBalanceLine::query()->where('import_id', $import->getKey())->count());
    }

    /**
     * The screen an upload was deleted from is taken from the Referer, which
     * is the browser's word and nothing else. An address on another site is
     * not somewhere to send an accountant who has just deleted something.
     */
    #[Test]
    public function the_way_back_is_never_off_this_site(): void
    {
        $import = $this->published();

        $this->actingAs(User::factory()->superadmin()->create())
            ->from('https://evil.example/x')
            ->delete(route('superadmin.imports.destroy', $import))
            ->assertRedirect(route('superadmin.companies.show', $this->company));
    }

    /**
     * Removing one from the middle of a chain would leave the company showing
     * a version that had already been replaced.
     */
    #[Test]
    public function a_superseded_upload_cannot_be_removed(): void
    {
        $first = $this->published();
        $this->published();

        $this->actingAs(User::factory()->superadmin()->create())
            ->delete(route('superadmin.imports.destroy', $first))
            ->assertForbidden();
    }

    #[Test]
    public function a_client_cannot_remove_an_upload(): void
    {
        $import = $this->published();

        $this->actingAs(User::factory()->client()->create())
            ->delete(route('superadmin.imports.destroy', $import))
            ->assertForbidden();
    }

    private function published(): Import
    {
        $service = app(ImportService::class);
        $path = ReportFixture::trialBalance();

        $import = $service->store(
            $this->company,
            $this->accountant,
            new UploadedFile($path, basename($path), null, null, true),
            2026,
            6,
        );

        return $service->confirm($service->parse($import));
    }
}
