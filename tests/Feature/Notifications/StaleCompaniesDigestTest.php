<?php

namespace Tests\Feature\Notifications;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Import;
use App\Models\NotificationLog;
use App\Models\User;
use App\Notifications\StaleCompaniesDigest;
use App\Services\CompanyEraser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The weekly stale-companies reminder must respect the same tenant boundaries
 * as the portal itself: each accountant hears only about the firms they look
 * after, never about another accountant's clients.
 */
class StaleCompaniesDigestTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function each_accountant_only_receives_their_own_assigned_stale_companies(): void
    {
        Notification::fake();

        $superadmin = User::factory()->superadmin()->create();
        $accountantA = User::factory()->accountant()->create();
        $accountantB = User::factory()->accountant()->create();
        $accountantUnassigned = User::factory()->accountant()->create();
        $accountantAllFresh = User::factory()->accountant()->create();

        $staleA = Company::factory()->create(['name' => 'Alpha EOOD', 'eik' => '111111111']);
        $freshA = Company::factory()->create(['name' => 'Alpha Fresh EOOD', 'eik' => '111111112']);
        $staleB = Company::factory()->create(['name' => 'Beta OOD', 'eik' => '222222222']);
        $freshD = Company::factory()->create(['name' => 'Delta AD', 'eik' => '444444444']);

        $staleA->users()->attach($accountantA, ['role_in_company' => CompanyRole::Accountant->value]);
        $freshA->users()->attach($accountantA, ['role_in_company' => CompanyRole::Accountant->value]);
        $staleB->users()->attach($accountantB, ['role_in_company' => CompanyRole::Accountant->value]);
        $freshD->users()->attach($accountantAllFresh, ['role_in_company' => CompanyRole::Accountant->value]);

        Import::factory()->for($freshA)->status(ImportStatus::Imported)->create(['imported_at' => now()->subDays(2)]);
        Import::factory()->for($freshD)->status(ImportStatus::Imported)->create(['imported_at' => now()->subDays(2)]);

        $this->artisan('companies:report-stale')->assertSuccessful();

        Notification::assertSentTo($accountantA, StaleCompaniesDigest::class, function (StaleCompaniesDigest $notification) use ($accountantA, $staleA, $staleB, $freshA): bool {
            $mail = $notification->toMail($accountantA);
            $body = implode("\n", $mail->introLines);

            return str_contains($body, $staleA->name)
                && str_contains($body, $staleA->eik)
                && ! str_contains($body, $staleB->name)
                && ! str_contains($body, $staleB->eik)
                && ! str_contains($body, $freshA->name)
                && $mail->actionUrl === route('accountant.companies.index')
                && $notification->toArray($accountantA)['count'] === 1;
        });

        Notification::assertSentTo($accountantB, StaleCompaniesDigest::class, function (StaleCompaniesDigest $notification) use ($accountantB, $staleA, $staleB): bool {
            $body = implode("\n", $notification->toMail($accountantB)->introLines);

            return str_contains($body, $staleB->name)
                && str_contains($body, $staleB->eik)
                && ! str_contains($body, $staleA->name)
                && ! str_contains($body, $staleA->eik)
                && $notification->toArray($accountantB)['count'] === 1;
        });

        Notification::assertNotSentTo($accountantUnassigned, StaleCompaniesDigest::class);
        Notification::assertNotSentTo($accountantAllFresh, StaleCompaniesDigest::class);

        Notification::assertSentTo($superadmin, StaleCompaniesDigest::class, function (StaleCompaniesDigest $notification) use ($superadmin, $staleA, $staleB, $freshA): bool {
            $mail = $notification->toMail($superadmin);
            $body = implode("\n", $mail->introLines);

            return str_contains($body, $staleA->name)
                && str_contains($body, $staleB->name)
                && ! str_contains($body, $freshA->name)
                && $mail->actionUrl === route('superadmin.companies.index')
                && $notification->toArray($superadmin)['count'] === 2;
        });
    }

    #[Test]
    public function inactive_companies_and_inactive_accountants_are_excluded(): void
    {
        Notification::fake();

        $activeAccountant = User::factory()->accountant()->create();
        $inactiveAccountant = User::factory()->accountant()->create(['is_active' => false]);

        $inactiveCompany = Company::factory()->create(['is_active' => false]);
        $activeCompany = Company::factory()->create(['is_active' => true]);

        $inactiveCompany->users()->attach($activeAccountant, ['role_in_company' => CompanyRole::Accountant->value]);
        $activeCompany->users()->attach($inactiveAccountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->artisan('companies:report-stale')->assertSuccessful();

        Notification::assertNotSentTo($activeAccountant, StaleCompaniesDigest::class);
        Notification::assertNotSentTo($inactiveAccountant, StaleCompaniesDigest::class);
    }

    #[Test]
    public function an_accountant_with_mismatched_client_pivot_is_excluded_from_stale_digest(): void
    {
        Notification::fake();

        $accountant = User::factory()->accountant()->create();
        $company = Company::factory()->create(['is_active' => true]);
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Client->value]);

        $this->artisan('companies:report-stale')->assertSuccessful();

        Notification::assertNotSentTo($accountant, StaleCompaniesDigest::class);
    }

    #[Test]
    public function queued_digest_stores_no_raw_company_models_and_excludes_erased_or_revoked_companies_at_delivery(): void
    {
        config(['mail.default' => 'array', 'queue.default' => 'database']);

        $superadmin = User::factory()->superadmin()->create();
        $accountant = User::factory()->accountant()->create();

        $erasedCompany = Company::factory()->create(['name' => 'Alpha Secret EOOD', 'eik' => '111222333']);
        $detachedCompany = Company::factory()->create(['name' => 'Beta Detached OOD', 'eik' => '444555666']);
        $deactivatedCompany = Company::factory()->create(['name' => 'Gamma Paused AD', 'eik' => '777888999']);
        $keptCompany = Company::factory()->create(['name' => 'Delta Active EOOD', 'eik' => '123456789']);

        foreach ([$erasedCompany, $detachedCompany, $deactivatedCompany, $keptCompany] as $company) {
            $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
        }

        $this->artisan('companies:report-stale')->assertSuccessful();

        $payloads = DB::table('jobs')->pluck('payload')->all();
        $this->assertCount(2, $payloads);

        foreach ($payloads as $payload) {
            $this->assertStringNotContainsString('Alpha Secret EOOD', (string) $payload);
            $this->assertStringNotContainsString('111222333', (string) $payload);
            $this->assertStringNotContainsString('Delta Active EOOD', (string) $payload);
        }

        // Mutate state after enqueue, before the queue worker runs.
        app(CompanyEraser::class)->erase($erasedCompany);
        $detachedCompany->users()->detach($accountant);
        $deactivatedCompany->update(['is_active' => false]);

        $deliveredByRecipient = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$deliveredByRecipient): void {
            $to = $event->message->getTo()[0]->getAddress();
            $deliveredByRecipient[$to] = $event->message->getHtmlBody() ?: (string) $event->message->getTextBody();
        });

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertCount(2, $deliveredByRecipient);

        // Accountant sees only Delta Active EOOD and gets the /accountant link.
        $accountantBody = $deliveredByRecipient[$accountant->email];
        $this->assertStringContainsString('Delta Active EOOD', $accountantBody);
        $this->assertStringContainsString('123456789', $accountantBody);
        $this->assertStringContainsString(route('accountant.companies.index'), $accountantBody);
        $this->assertStringNotContainsString('Alpha Secret EOOD', $accountantBody);
        $this->assertStringNotContainsString('Beta Detached OOD', $accountantBody);
        $this->assertStringNotContainsString('Gamma Paused AD', $accountantBody);

        // Superadmin sees both still-active non-erased companies (Beta + Delta) and gets the /superadmin link.
        $superadminBody = $deliveredByRecipient[$superadmin->email];
        $this->assertStringContainsString('Delta Active EOOD', $superadminBody);
        $this->assertStringContainsString('Beta Detached OOD', $superadminBody);
        $this->assertStringContainsString(route('superadmin.companies.index'), $superadminBody);
        $this->assertStringNotContainsString('Alpha Secret EOOD', $superadminBody);
        $this->assertStringNotContainsString('Gamma Paused AD', $superadminBody);

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(2, NotificationLog::query()->where('status', NotificationLog::STATUS_SENT)->count());

        // Serializing an instance after shouldSend() must still strip transient Eloquent caches.
        $digest = new StaleCompaniesDigest([$keptCompany->id, 0, -5], 30);
        $this->assertTrue($digest->shouldSend($accountant, 'mail'));
        $serialised = serialize($digest);
        $this->assertStringNotContainsString('Delta Active EOOD', $serialised);
        $this->assertStringNotContainsString('123456789', $serialised);
    }

    #[Test]
    public function queued_digest_is_suppressed_when_all_companies_are_erased_or_recipient_is_revoked(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $accountantErased = User::factory()->accountant()->create();
        $accountantDeactivated = User::factory()->accountant()->create();
        $accountantDeleted = User::factory()->accountant()->create();
        $accountantDemoted = User::factory()->accountant()->create();

        $companyErased = Company::factory()->create(['name' => 'Only Erased EOOD', 'eik' => '999888777']);
        $companyKept = Company::factory()->create(['name' => 'Shared Active EOOD', 'eik' => '555666777']);

        $companyErased->users()->attach($accountantErased, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyKept->users()->attach($accountantDeactivated, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyKept->users()->attach($accountantDeleted, ['role_in_company' => CompanyRole::Accountant->value]);
        $companyKept->users()->attach($accountantDemoted, ['role_in_company' => CompanyRole::Accountant->value]);

        $this->artisan('companies:report-stale')->assertSuccessful();
        $this->assertSame(4, DB::table('jobs')->count());

        app(CompanyEraser::class)->erase($companyErased);
        $accountantDeactivated->forceFill(['is_active' => false])->save();
        $accountantDeleted->delete();
        $accountantDemoted->forceFill(['role' => UserRole::Client])->save();
        $companyKept->users()->updateExistingPivot($accountantDemoted->getKey(), ['role_in_company' => CompanyRole::Client->value]);

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertSame(0, NotificationLog::query()->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}
