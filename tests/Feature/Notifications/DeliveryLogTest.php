<?php

namespace Tests\Feature\Notifications;

use App\Enums\CompanyRole;
use App\Imports\Exceptions\ImportException;
use App\Listeners\LogNotificationDelivery;
use App\Models\Company;
use App\Models\NotificationLog;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Notifications\EmailChanged;
use App\Notifications\NewDataAvailable;
use App\Services\CompanyEraser;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Traits\Localizable;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * The delivery log answers "did the client get told?", so it has to reflect
 * what actually happened rather than what was intended.
 */
class DeliveryLogTest extends TestCase
{
    // The same trait the notification sender uses to scope the locale.
    use Localizable, RefreshDatabase;

    #[Test]
    public function a_sent_invitation_is_recorded(): void
    {
        Mail::fake();

        $user = User::factory()->client()->create();
        $user->notify(new AccountInvitation(Password::broker()->createToken($user)));

        $log = NotificationLog::query()->sole();

        $this->assertSame('account.invitation', $log->type);
        $this->assertSame($user->email, $log->recipient);
        $this->assertSame(NotificationLog::STATUS_SENT, $log->status);
        $this->assertNotNull($log->sent_at);
    }

    #[Test]
    public function a_data_notification_records_the_company_it_was_about(): void
    {
        Mail::fake();

        $client = User::factory()->client()->create();
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $client->notify(new NewDataAvailable($company, '01.01.2026 – 30.06.2026', ['Trial balance']));

        $log = NotificationLog::query()->sole();

        $this->assertSame('company.new_data', $log->type);
        $this->assertSame($company->id, $log->company_id);
    }

    /**
     * Laravel applies the locale in the notification sender, not inside
     * toMail(), so the two halves of the contract are asserted separately:
     * the account reports its preference, and rendering under that preference
     * produces Bulgarian.
     */
    #[Test]
    public function the_mail_is_written_in_the_recipients_language(): void
    {
        Mail::fake();

        $user = User::factory()->client()->create(['locale' => 'bg']);

        $this->assertInstanceOf(HasLocalePreference::class, $user);
        $this->assertSame('bg', $user->preferredLocale());

        $subject = $this->withLocale(
            $user->preferredLocale(),
            fn (): string => (string) (new AccountInvitation('token-123'))->toMail($user)->subject,
        );

        $this->assertStringContainsString('Вашият профил', $subject);
    }

    #[Test]
    public function an_english_speaking_recipient_gets_english(): void
    {
        Mail::fake();

        $user = User::factory()->client()->create(['locale' => 'en']);

        $subject = $this->withLocale(
            $user->preferredLocale(),
            fn (): string => (string) (new AccountInvitation('token-123'))->toMail($user)->subject,
        );

        $this->assertStringContainsString('account', $subject);
    }

    #[Test]
    public function old_notification_logs_are_pruned_while_recent_ones_are_kept(): void
    {
        $old = NotificationLog::create([
            'type' => 'account.invitation',
            'recipient' => 'old@example.test',
            'status' => NotificationLog::STATUS_SENT,
            'sent_at' => now()->subDays(400),
        ]);
        $old->forceFill(['created_at' => now()->subDays(400)])->saveQuietly();

        $recent = NotificationLog::create([
            'type' => 'account.invitation',
            'recipient' => 'recent@example.test',
            'status' => NotificationLog::STATUS_SENT,
            'sent_at' => now()->subDays(10),
        ]);
        $recent->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();

        $this->artisan('model:prune', ['--model' => [NotificationLog::class]])
            ->assertSuccessful();

        $this->assertDatabaseMissing('notification_logs', ['id' => $old->id]);
        $this->assertDatabaseHas('notification_logs', ['id' => $recent->id]);
    }

    #[Test]
    public function notification_log_pruning_is_scheduled(): void
    {
        $scheduled = collect(app(Schedule::class)->events())
            ->map(fn (Event $event): string => (string) $event->command)
            ->contains(fn (string $command): bool => str_contains($command, 'model:prune')
                && str_contains($command, 'NotificationLog'));

        $this->assertTrue($scheduled, 'NotificationLog pruning is not scheduled in routes/console.php.');
    }

    #[Test]
    public function sent_delivery_log_survives_concurrent_company_erasure_without_fk_exception(): void
    {
        $client = User::factory()->client()->create();
        $company = Company::factory()->create();
        $company->users()->attach($client, ['role_in_company' => CompanyRole::Client->value]);

        $notification = new NewDataAvailable($company, '01.01.2026 – 30.06.2026', ['Trial balance']);

        // Simulate CompanyEraser::erase() completing while SMTP hand-off was in flight.
        app(CompanyEraser::class)->erase($company);

        app(LogNotificationDelivery::class)->sent(new NotificationSent($client, $notification, 'mail'));

        $log = NotificationLog::query()->sole();

        $this->assertSame('company.new_data', $log->type);
        $this->assertSame(NotificationLog::STATUS_SENT, $log->status);
        $this->assertSame($client->id, $log->user_id);
        $this->assertNull($log->company_id);
    }

    #[Test]
    public function failed_delivery_log_extracts_sanitised_error_from_event_exception(): void
    {
        $user = User::factory()->client()->create();
        $notification = new AccountInvitation('token-123');
        $listener = app(LogNotificationDelivery::class);

        $listener->failed(new NotificationFailed($user, $notification, 'mail', [
            'exception' => new TransportException(
                'Connection refused for smtps://mailer:s3cr3t@smtp.example.test using '.base_path().'/storage/app/private/file.xlsx and /etc/ssl/certs/ca.pem',
            ),
        ]));

        $queryException = new QueryException(
            'mariadb',
            'select * from companies where eik = ?',
            ['SECRET-EIK-999'],
            new RuntimeException('SQLSTATE[42S02]: table missing'),
        );

        $listener->failed(new NotificationFailed($user, $notification, 'mail', [
            'exception' => $queryException,
        ]));

        $listener->failed(new NotificationFailed($user, $notification, 'mail', [
            'exception' => new RuntimeException('Wrapper failed', 0, $queryException),
        ]));

        $listener->failed(new NotificationFailed($user, $notification, 'mail', [
            'exception' => new RuntimeException('Leaked internal path /home/anagami/secret'),
        ]));

        $listener->failed(new NotificationFailed($user, $notification, 'mail', [
            'exception' => new ImportException('Safe localised import error'),
        ]));

        $logs = NotificationLog::query()->orderBy('id')->get();
        $this->assertCount(5, $logs);

        $this->assertSame(NotificationLog::STATUS_FAILED, $logs[0]->status);
        $this->assertNotNull($logs[0]->error);
        $this->assertStringContainsString('Connection refused', (string) $logs[0]->error);
        $this->assertStringContainsString('smtps://[redacted]@smtp.example.test', (string) $logs[0]->error);
        $this->assertStringNotContainsString('s3cr3t', (string) $logs[0]->error);
        $this->assertStringContainsString('[app]/storage/app/private/file.xlsx', (string) $logs[0]->error);
        $this->assertStringNotContainsString(base_path(), (string) $logs[0]->error);
        $this->assertStringNotContainsString('/etc/ssl/certs/ca.pem', (string) $logs[0]->error);

        $this->assertSame(NotificationLog::STATUS_FAILED, $logs[1]->status);
        $this->assertSame('QueryException', $logs[1]->error);
        $this->assertStringNotContainsString('SECRET-EIK-999', (string) $logs[1]->error);
        $this->assertStringNotContainsString('select * from companies', (string) $logs[1]->error);

        $this->assertSame('RuntimeException', $logs[2]->error);
        $this->assertStringNotContainsString('SECRET-EIK-999', (string) $logs[2]->error);

        $this->assertSame('RuntimeException', $logs[3]->error);
        $this->assertStringNotContainsString('/home/anagami/secret', (string) $logs[3]->error);

        $this->assertSame('Safe localised import error', $logs[4]->error);
    }

    #[Test]
    public function delivery_log_recovers_from_missing_user_fk_and_swallows_throwing_to_array_or_non_fk_errors(): void
    {
        $listener = app(LogNotificationDelivery::class);

        // Missing user_id FK (e.g. EmailChanged referencing a non-existent user ID).
        $notifiable = (new AnonymousNotifiable)->route('mail', 'former@example.test');
        $listener->sent(new NotificationSent($notifiable, new EmailChanged(999999, 'Former User', 'new@example.test'), 'mail'));

        $log = NotificationLog::query()->sole();
        $this->assertNull($log->user_id);
        $this->assertSame('profile.email_changed', $log->type);
        $this->assertSame(NotificationLog::STATUS_SENT, $log->status);

        // A throwing toArray() must be caught and still record the delivery without rethrowing.
        Log::spy();
        $brokenPayloadNotification = new class extends BaseNotification
        {
            /** @return array<string, mixed> */
            public function toArray(object $notifiable): array
            {
                throw new RuntimeException('Transient DB error inside toArray');
            }
        };

        $user = User::factory()->client()->create();
        $listener->sent(new NotificationSent($user, $brokenPayloadNotification, 'mail'));
        $this->assertSame(2, NotificationLog::query()->count());

        // Non-FK QueryException (e.g. overlong type column) must be swallowed and logged as warning.
        $overlongTypeNotification = new class extends BaseNotification
        {
            /** @return array<string, mixed> */
            public function toArray(object $notifiable): array
            {
                return ['type' => str_repeat('x', 120)];
            }
        };

        $listener->sent(new NotificationSent($user, $overlongTypeNotification, 'mail'));
        Log::shouldHaveReceived('warning')->atLeast()->twice();
    }
}
