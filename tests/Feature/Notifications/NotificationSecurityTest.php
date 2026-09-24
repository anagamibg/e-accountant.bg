<?php

namespace Tests\Feature\Notifications;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Jobs\ParseImportJob;
use App\Models\Company;
use App\Models\Import;
use App\Models\NotificationLog;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Notifications\DocumentsUploaded;
use App\Notifications\ImportFailed;
use App\Notifications\NewDataAvailable;
use App\Services\CompanyEraser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Queued notifications can wait on the database queue before cron drains them.
 * Access revocation, account deactivation/deletion, company erasure, and
 * payload encryption must hold at delivery time — not only when enqueued.
 */
class NotificationSecurityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function account_invitation_encrypts_reset_token_in_database_queue_payload(): void
    {
        config(['mail.default' => 'array', 'queue.default' => 'database']);

        $user = User::factory()->client()->create();
        $secretToken = Password::broker()->createToken($user);

        $user->notify(new AccountInvitation($secretToken));

        $payload = (string) DB::table('jobs')->value('payload');

        $this->assertNotSame('', $payload);
        $this->assertStringNotContainsString(
            $secretToken,
            $payload,
            'Plaintext password-setup token must be encrypted in jobs.payload.',
        );

        $deliveredBodies = [];
        Event::listen(MessageSent::class, function (MessageSent $event) use (&$deliveredBodies): void {
            $deliveredBodies[] = $event->message->getHtmlBody() ?: (string) $event->message->getTextBody();
        });

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertCount(1, $deliveredBodies);
        $this->assertStringContainsString($secretToken, $deliveredBodies[0]);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(1, NotificationLog::query()->where('status', NotificationLog::STATUS_SENT)->count());
    }

    #[Test]
    public function new_data_available_is_not_delivered_after_revocation_or_deactivation(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $activeCompany = Company::factory()->create(['is_active' => true]);
        $deactivatedCompany = Company::factory()->create(['is_active' => true]);

        $controlClient = User::factory()->client()->create();
        $deactivatedClient = User::factory()->client()->create();
        $deletedClient = User::factory()->client()->create();
        $detachedClient = User::factory()->client()->create();
        $demotedUser = User::factory()->client()->create();
        $inactiveCompanyClient = User::factory()->client()->create();

        foreach ([$controlClient, $deactivatedClient, $deletedClient, $detachedClient, $demotedUser] as $client) {
            $activeCompany->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);
            $client->notify(new NewDataAvailable($activeCompany, '01.01.2026 – 31.01.2026', ['Trial balance']));
        }

        $deactivatedCompany->users()->attach($inactiveCompanyClient, ['role_in_company' => CompanyRole::Client->value]);
        $inactiveCompanyClient->notify(new NewDataAvailable($deactivatedCompany, '01.01.2026 – 31.01.2026', ['Trial balance']));

        // Revoke access after enqueueing, before the worker drains the queue.
        $deactivatedClient->forceFill(['is_active' => false])->save();
        $deletedClient->delete();
        $activeCompany->users()->detach($detachedClient);
        $demotedUser->forceFill(['role' => UserRole::Accountant])->save();
        $deactivatedCompany->update(['is_active' => false]);

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $recipients = NotificationLog::query()
            ->where('status', NotificationLog::STATUS_SENT)
            ->pluck('recipient')
            ->all();

        $this->assertSame([$controlClient->email], $recipients);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function documents_uploaded_is_not_delivered_after_accountant_revocation(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $company = Company::factory()->create(['is_active' => true]);
        $uploader = User::factory()->client()->create();
        $company->users()->attach($uploader, ['role_in_company' => CompanyRole::Client->value]);

        $controlAccountant = User::factory()->accountant()->create();
        $deactivatedAccountant = User::factory()->accountant()->create();
        $deletedAccountant = User::factory()->accountant()->create();
        $detachedAccountant = User::factory()->accountant()->create();
        $demotedAccountant = User::factory()->accountant()->create();

        foreach ([$controlAccountant, $deactivatedAccountant, $deletedAccountant, $detachedAccountant, $demotedAccountant] as $accountant) {
            $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
            $accountant->notify(new DocumentsUploaded($company, $uploader, 2, '2026-01', 'Invoices'));
        }

        $deactivatedAccountant->forceFill(['is_active' => false])->save();
        $deletedAccountant->delete();
        $company->users()->detach($detachedAccountant);
        $demotedAccountant->forceFill(['role' => UserRole::Client])->save();

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $recipients = NotificationLog::query()
            ->where('status', NotificationLog::STATUS_SENT)
            ->pluck('recipient')
            ->all();

        $this->assertSame([$controlAccountant->email], $recipients);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function import_failed_is_not_delivered_after_uploader_revocation(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $company = Company::factory()->create(['is_active' => true]);

        $controlAccountant = User::factory()->accountant()->create();
        $deactivatedAccountant = User::factory()->accountant()->create();
        $deletedAccountant = User::factory()->accountant()->create();
        $detachedAccountant = User::factory()->accountant()->create();
        $demotedAccountant = User::factory()->accountant()->create();
        $superadmin = User::factory()->superadmin()->create();

        foreach ([$controlAccountant, $deactivatedAccountant, $deletedAccountant, $detachedAccountant, $demotedAccountant] as $accountant) {
            $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);
            $import = Import::factory()->for($company)->status(ImportStatus::Failed)->create([
                'uploaded_by' => $accountant->getKey(),
                'error_message' => 'Parse error',
            ]);
            $accountant->notify(new ImportFailed($import));
        }

        $superadminImport = Import::factory()->for($company)->status(ImportStatus::Failed)->create([
            'uploaded_by' => $superadmin->getKey(),
            'error_message' => 'Parse error',
        ]);
        $superadmin->notify(new ImportFailed($superadminImport));

        $deactivatedAccountant->forceFill(['is_active' => false])->save();
        $deletedAccountant->delete();
        $company->users()->detach($detachedAccountant);
        $demotedAccountant->forceFill(['role' => UserRole::Client])->save();

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $recipients = NotificationLog::query()
            ->where('status', NotificationLog::STATUS_SENT)
            ->pluck('recipient')
            ->sort()
            ->values()
            ->all();

        $expected = collect([$controlAccountant->email, $superadmin->email])->sort()->values()->all();
        $this->assertSame($expected, $recipients);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function account_invitation_is_not_delivered_to_deactivated_deleted_or_invalidated_token_user(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $activeUser = User::factory()->client()->create();
        $deactivatedUser = User::factory()->client()->create();
        $deletedUser = User::factory()->client()->create();
        $rotatedUser = User::factory()->client()->create();
        $emailChangedUser = User::factory()->client()->create();

        $activeUser->notify(new AccountInvitation(Password::broker()->createToken($activeUser)));
        $deactivatedUser->notify(new AccountInvitation(Password::broker()->createToken($deactivatedUser)));
        $deletedUser->notify(new AccountInvitation(Password::broker()->createToken($deletedUser)));
        $rotatedUser->notify(new AccountInvitation(Password::broker()->createToken($rotatedUser)));
        $emailChangedUser->notify(new AccountInvitation(Password::broker()->createToken($emailChangedUser)));

        $deactivatedUser->forceFill(['is_active' => false])->save();
        $deletedUser->delete();
        // Rotating the token invalidates the older queued invitation.
        Password::broker()->createToken($rotatedUser);
        // Changing the user's email invalidates tokens minted for the previous address.
        Password::broker()->deleteToken($emailChangedUser);
        $emailChangedUser->forceFill(['email' => 'changed-address@example.test'])->save();

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $recipients = NotificationLog::query()
            ->where('status', NotificationLog::STATUS_SENT)
            ->pluck('recipient')
            ->all();

        $this->assertSame([$activeUser->email], $recipients);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function staff_notifications_link_superadmins_and_accountants_to_their_own_area(): void
    {
        $company = Company::factory()->create(['is_active' => true]);
        $client = User::factory()->client()->create();
        $accountant = User::factory()->accountant()->create();
        $superadmin = User::factory()->superadmin()->create();

        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $docsNotification = new DocumentsUploaded($company, $client, 2, '2026-01', 'Invoices');
        $this->assertSame(route('accountant.documents', $company), $docsNotification->toMail($accountant)->actionUrl);
        $this->assertSame(route('superadmin.documents', $company), $docsNotification->toMail($superadmin)->actionUrl);

        $import = Import::factory()->for($company)->status(ImportStatus::Failed)->create([
            'uploaded_by' => $accountant->getKey(),
            'error_message' => 'Parse error',
        ]);

        $importNotification = new ImportFailed($import);
        $this->assertSame(route('accountant.companies.show', $company), $importNotification->toMail($accountant)->actionUrl);
        $this->assertSame(route('superadmin.companies.show', $company), $importNotification->toMail($superadmin)->actionUrl);
    }

    #[Test]
    public function queued_parse_import_job_on_imports_queue_does_not_block_default_queue_notifications(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $company = Company::factory()->create();
        $uploader = User::factory()->accountant()->create();
        $import = Import::factory()->for($company)->status(ImportStatus::Queued)->create([
            'uploaded_by' => $uploader->getKey(),
        ]);

        ParseImportJob::dispatch($import->getKey());

        $user = User::factory()->client()->create();
        $user->notify(new AccountInvitation(Password::broker()->createToken($user)));

        $this->assertSame(1, DB::table('jobs')->where('queue', 'imports')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count());

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertSame(1, NotificationLog::query()->where('status', NotificationLog::STATUS_SENT)->count());
        $this->assertSame(0, DB::table('jobs')->where('queue', 'default')->count());
        $this->assertSame(1, DB::table('jobs')->where('queue', 'imports')->count());
    }

    #[Test]
    public function erasing_a_company_silently_drops_pending_queued_notifications_without_failed_jobs(): void
    {
        Mail::fake();
        config(['queue.default' => 'database']);

        $company = Company::factory()->create(['is_active' => true]);
        $client = User::factory()->client()->create();
        $accountant = User::factory()->accountant()->create();

        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);
        $company->users()->attach($accountant, ['role_in_company' => CompanyRole::Accountant->value]);

        $import = Import::factory()->for($company)->status(ImportStatus::Failed)->create([
            'uploaded_by' => $accountant->getKey(),
            'error_message' => 'Parse error',
        ]);

        $client->notify(new NewDataAvailable($company, '01.01.2026 – 31.01.2026', ['Trial balance']));
        $accountant->notify(new DocumentsUploaded($company, $client, 1, '2026-01', 'Invoices'));
        $accountant->notify(new ImportFailed($import));

        $this->assertSame(3, DB::table('jobs')->count());

        app(CompanyEraser::class)->erase($company);

        $this->artisan('queue:work', [
            '--queue' => 'default',
            '--stop-when-empty' => true,
            '--tries' => 1,
        ])->assertSuccessful();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, NotificationLog::query()->count());
    }
}
