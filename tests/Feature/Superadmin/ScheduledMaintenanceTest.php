<?php

namespace Tests\Feature\Superadmin;

use App\Enums\ImportStatus;
use App\Imports\Exceptions\ImportException;
use App\Jobs\ParseImportJob;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use App\Notifications\JobFailedAlert;
use App\Services\ImportService;
use Illuminate\Cache\FileStore;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The work nobody watches.
 *
 * The host has cron and no process manager, so everything that keeps the
 * database from growing without end is a scheduled entry. These check that
 * the entries exist and that the one written by hand does what it says.
 */
class ScheduledMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Neither store removes an expired entry on its own: both drop one when
     * that exact key is read a second time, and a metric key carries the
     * company's data_version — so every key of the previous version becomes
     * something that will never be read and therefore never be removed.
     */
    #[Test]
    public function the_sweep_removes_database_rows_nothing_will_ever_read_again(): void
    {
        config(['cache.default' => 'database']);

        DB::table('cache')->insert([
            ['key' => 'company:1:v1:summary', 'value' => 'old', 'expiration' => now()->subDay()->getTimestamp()],
            ['key' => 'company:1:v2:summary', 'value' => 'live', 'expiration' => now()->addHours(6)->getTimestamp()],
        ]);

        $this->artisan('cache:prune-expired')->assertSuccessful();

        $this->assertDatabaseMissing('cache', ['key' => 'company:1:v1:summary']);
        $this->assertDatabaseHas('cache', ['key' => 'company:1:v2:summary']);
    }

    /** The same problem on disk, where it costs inodes instead of rows. */
    #[Test]
    public function the_sweep_removes_cache_files_nothing_will_ever_read_again(): void
    {
        $path = storage_path('framework/testing/cache-'.Str::random(8));

        config(['cache.default' => 'file', 'cache.stores.file.path' => $path]);

        File::ensureDirectoryExists($path.'/aa/bb');
        File::put($path.'/aa/bb/stale', now()->subDay()->getTimestamp().'s:3:"old";');
        File::put($path.'/aa/bb/live', now()->addHours(6)->getTimestamp().'s:4:"live";');

        $this->artisan('cache:prune-expired')->assertSuccessful();

        $this->assertFileDoesNotExist($path.'/aa/bb/stale');
        $this->assertFileExists($path.'/aa/bb/live');

        // And once the last file of a folder goes, so does the folder.
        File::delete($path.'/aa/bb/live');
        File::put($path.'/aa/bb/stale', now()->subDay()->getTimestamp().'s:3:"old";');

        $this->artisan('cache:prune-expired')->assertSuccessful();

        $this->assertDirectoryDoesNotExist($path.'/aa/bb');

        File::deleteDirectory($path);
    }

    /** A cache that lives somewhere else is not this command's business. */
    #[Test]
    public function the_sweep_leaves_another_store_alone(): void
    {
        config(['cache.default' => 'array']);

        DB::table('cache')->insert([
            ['key' => 'stale', 'value' => 'x', 'expiration' => now()->subDay()->getTimestamp()],
        ]);

        $this->artisan('cache:prune-expired')->assertSuccessful();

        $this->assertDatabaseHas('cache', ['key' => 'stale']);
    }

    /**
     * Interrupted archive builds can leave ea-documents-* files in the private
     * temp directory; cache:prune-expired sweeps anything older than an hour
     * while leaving fresh builds and unrelated files untouched.
     */
    #[Test]
    public function the_sweep_removes_stale_temporary_document_archives(): void
    {
        Storage::fake('private');
        config(['cache.default' => 'array']);

        $tmpDir = Storage::disk('private')->path('tmp');
        File::ensureDirectoryExists($tmpDir, 0700, true);

        $staleArchive = $tmpDir.'/ea-documents-stale';
        $freshArchive = $tmpDir.'/ea-documents-fresh';
        $unrelated = $tmpDir.'/keep-me.tmp';

        File::put($staleArchive, 'old');
        File::put($freshArchive, 'fresh');
        File::put($unrelated, 'other');

        touch($staleArchive, now()->subHours(2)->getTimestamp());
        touch($freshArchive, now()->subMinutes(10)->getTimestamp());
        touch($unrelated, now()->subHours(2)->getTimestamp());

        $this->artisan('cache:prune-expired')->assertSuccessful();

        $this->assertFileDoesNotExist($staleArchive);
        $this->assertFileExists($freshArchive);
        $this->assertFileExists($unrelated);
    }

    /**
     * Lightweight notifications and heavy import parses must run on separate
     * scheduled workers so a large upload never head-of-line blocks invitations
     * or alerts for other tenants. The imports worker must pass
     * `-d memory_limit=1G` as well as `--memory=`, and its overlap lock and
     * database retry_after must exceed its job timeout.
     */
    #[Test]
    public function the_queue_is_drained_with_isolated_workers_and_a_memory_ceiling(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'queue:work'))
            ->values();

        $this->assertCount(2, $events, 'Notifications (default) and imports must be drained by separate workers.');

        $defaultWorker = $events->first(fn (Event $event): bool => str_contains((string) $event->command, '--queue=default'));
        $importsWorker = $events->first(fn (Event $event): bool => str_contains((string) $event->command, '--queue=imports'));

        $this->assertNotNull($defaultWorker, 'Expected a dedicated default-queue worker for notifications.');
        $this->assertNotNull($importsWorker, 'Expected a dedicated imports-queue worker for ParseImportJob.');

        $defaultCommand = (string) $defaultWorker->command;
        $importsCommand = (string) $importsWorker->command;

        $this->assertStringContainsString('-d memory_limit=256M', $defaultCommand);
        $this->assertStringContainsString('--stop-when-empty', $defaultCommand);
        $this->assertStringContainsString('--backoff=30', $defaultCommand);
        $this->assertStringContainsString('--timeout=60', $defaultCommand);
        $this->assertStringContainsString('--memory=200', $defaultCommand);
        $this->assertTrue($defaultWorker->withoutOverlapping);
        $this->assertGreaterThanOrEqual(2, $defaultWorker->expiresAt);
        $this->assertLessThanOrEqual(5, $defaultWorker->expiresAt);

        $this->assertStringContainsString('-d memory_limit=1G', $importsCommand);
        $this->assertStringContainsString('--stop-when-empty', $importsCommand);
        $this->assertStringContainsString('--timeout=600', $importsCommand);
        $this->assertStringContainsString('--memory=900', $importsCommand);
        $this->assertTrue($importsWorker->withoutOverlapping);
        $this->assertGreaterThanOrEqual(12, $importsWorker->expiresAt);

        $this->assertNotSame($defaultWorker->mutexName(), $importsWorker->mutexName());

        $retryAfter = (int) config('queue.connections.database.retry_after');
        $this->assertGreaterThan(600, $retryAfter);
        $this->assertLessThan($retryAfter, $importsWorker->expiresAt * 60);
    }

    #[Test]
    public function parse_import_job_routes_to_the_dedicated_imports_queue(): void
    {
        Queue::fake();

        ParseImportJob::dispatch(42);

        Queue::assertPushedOn('imports', ParseImportJob::class);
    }

    #[Test]
    public function deploy_scripts_check_pcntl_extension_and_signal_functions_with_valid_shell_syntax(): void
    {
        foreach (['deploy/bootstrap-server.sh', 'deploy.sh'] as $script) {
            $contents = (string) file_get_contents(base_path($script));

            $this->assertStringContainsString('extension_loaded("pcntl")', $contents, "{$script} must check extension_loaded('pcntl').");
            $this->assertStringContainsString('pcntl_async_signals', $contents, "{$script} must check pcntl_async_signals.");
            $this->assertStringContainsString('pcntl_alarm', $contents, "{$script} must check pcntl_alarm.");
            $this->assertStringContainsString('pcntl_signal', $contents, "{$script} must check pcntl_signal.");

            $syntaxCheck = new Process(['bash', '-n', base_path($script)]);
            $syntaxCheck->run();
            $this->assertTrue($syntaxCheck->isSuccessful(), "{$script} has invalid bash syntax: {$syntaxCheck->getErrorOutput()}");
        }
    }

    #[Test]
    public function smtp_mailer_configures_an_explicit_bounded_timeout(): void
    {
        $previous = getenv('MAIL_TIMEOUT');

        $cases = [
            'unset' => [null, 10],
            'empty' => ['', 10],
            'zero' => ['0', 10],
            'negative' => ['-5', 10],
            'non_numeric' => ['abc', 10],
            'valid_15' => ['15', 15],
            'clamped_high' => ['120', 30],
        ];

        try {
            foreach ($cases as $name => [$raw, $expected]) {
                if ($raw === null) {
                    putenv('MAIL_TIMEOUT');
                    unset($_ENV['MAIL_TIMEOUT'], $_SERVER['MAIL_TIMEOUT']);
                } else {
                    putenv("MAIL_TIMEOUT={$raw}");
                    $_ENV['MAIL_TIMEOUT'] = $raw;
                    $_SERVER['MAIL_TIMEOUT'] = $raw;
                }

                /** @var array{mailers: array{smtp: array{timeout: int}}} $mailConfig */
                $mailConfig = require base_path('config/mail.php');
                $this->assertSame($expected, $mailConfig['mailers']['smtp']['timeout'], "Unexpected MAIL_TIMEOUT resolution for [{$name}].");
            }
        } finally {
            if ($previous === false) {
                putenv('MAIL_TIMEOUT');
                unset($_ENV['MAIL_TIMEOUT'], $_SERVER['MAIL_TIMEOUT']);
            } else {
                putenv("MAIL_TIMEOUT={$previous}");
                $_ENV['MAIL_TIMEOUT'] = $previous;
                $_SERVER['MAIL_TIMEOUT'] = $previous;
            }
        }
    }

    /**
     * Unconditional hourly `queue:retry all` re-queues poison jobs forever.
     * Instead, jobs rely on `--tries=3` and failed_jobs are pruned on a 7-day
     * window.
     */
    #[Test]
    public function failed_jobs_are_pruned_instead_of_indefinitely_retried(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn (Event $event): string => (string) $event->command);

        $this->assertFalse(
            $commands->contains(fn (string $command): bool => str_contains($command, 'queue:retry')),
            'Unbounded queue:retry must not be scheduled.',
        );

        $this->assertTrue(
            $commands->contains(fn (string $command): bool => str_contains($command, 'queue:prune-failed --hours=168')),
            'Failed jobs should be pruned on a 168-hour retention window.',
        );
    }

    /**
     * A retried or stale ParseImportJob must never re-arm an already failed
     * (or finished) import, while still processing queued and in-flight parses.
     */
    #[Test]
    public function parse_import_job_skips_already_failed_and_finished_imports(): void
    {
        $company = Company::factory()->create();
        $uploader = User::factory()->accountant()->create();

        foreach ([
            ImportStatus::Failed,
            ImportStatus::Parsed,
            ImportStatus::Imported,
            ImportStatus::Superseded,
        ] as $status) {
            $import = Import::factory()->create([
                'company_id' => $company->getKey(),
                'uploaded_by' => $uploader->getKey(),
                'status' => $status,
            ]);

            $service = Mockery::mock(ImportService::class);
            $service->shouldNotReceive('parse');

            (new ParseImportJob($import->getKey()))->handle($service);
        }

        foreach ([ImportStatus::Queued, ImportStatus::Parsing] as $status) {
            $import = Import::factory()->create([
                'company_id' => $company->getKey(),
                'uploaded_by' => $uploader->getKey(),
                'status' => $status,
            ]);

            $service = Mockery::mock(ImportService::class);
            $service->shouldReceive('parse')
                ->once()
                ->with(Mockery::on(fn (Import $arg): bool => $arg->is($import)))
                ->andReturn($import);

            (new ParseImportJob($import->getKey()))->handle($service);
        }
    }

    /**
     * ReportFailedJob runs before WorkCommand::logFailedJob() on JobFailed.
     * A mail outage during synchronous alert delivery must be caught so
     * subsequent listeners still persist the row in failed_jobs.
     */
    #[Test]
    public function report_failed_job_catches_mail_errors_so_downstream_listeners_still_run(): void
    {
        User::factory()->superadmin()->create(['is_active' => true]);

        Notification::shouldReceive('send')
            ->once()
            ->andThrow(new RuntimeException('SMTP connection refused'));

        Log::shouldReceive('error')->twice();

        $downstreamCalled = false;
        EventFacade::listen(JobFailed::class, function () use (&$downstreamCalled): void {
            $downstreamCalled = true;
        });

        $job = Mockery::mock(QueueJob::class);
        $job->shouldReceive('resolveName')->andReturn('App\\Notifications\\ImportReady');

        $previousEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            EventFacade::dispatch(new JobFailed('database', $job, new RuntimeException('Original failure')));
        } finally {
            $this->app['env'] = $previousEnv;
        }

        $this->assertTrue($downstreamCalled, 'Downstream JobFailed listener (WorkCommand::logFailedJob) must still execute.');
    }

    #[Test]
    public function report_failed_job_deduplicates_alerts_and_sanitises_raw_sql_and_paths(): void
    {
        Notification::fake();
        Log::spy();
        Cache::flush();

        $superadminA = User::factory()->superadmin()->create(['is_active' => true, 'locale' => 'en']);
        $superadminB = User::factory()->superadmin()->create(['is_active' => true, 'locale' => 'bg']);

        $parseJob = Mockery::mock(QueueJob::class);
        $parseJob->shouldReceive('resolveName')->andReturn('App\\Jobs\\ParseImportJob');

        $otherJob = Mockery::mock(QueueJob::class);
        $otherJob->shouldReceive('resolveName')->andReturn('App\\Notifications\\NewDataAvailable');

        $importJob = Mockery::mock(QueueJob::class);
        $importJob->shouldReceive('resolveName')->andReturn('App\\Jobs\\ImportCheckJob');

        $queryException = new QueryException(
            'mariadb',
            'select * from companies where eik = ? and path = ?',
            ['SECRET-EIK-999', '/home/anagami/e-accountant-app/storage/app/private/secret.xlsx'],
            new RuntimeException('SQLSTATE[42S02]: table missing'),
        );

        $runtimeWithPath = new RuntimeException('Failed reading /home/anagami/e-accountant-app/.env');
        $safeImportError = new ImportException('The file could not be read cleanly.');

        $previousEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            // 5 bursts for the same job class coalesce into 1 alert per superadmin.
            for ($i = 0; $i < 5; $i++) {
                EventFacade::dispatch(new JobFailed('database', $parseJob, $queryException));
            }

            // A different job class still alerts immediately with RuntimeException path stripped.
            EventFacade::dispatch(new JobFailed('database', $otherJob, $runtimeWithPath));

            // ImportException surfaces its safe localised message.
            EventFacade::dispatch(new JobFailed('database', $importJob, $safeImportError));

            // After the 15-minute cooldown expires, the same job class alerts again.
            $this->travel(16)->minutes();
            EventFacade::dispatch(new JobFailed('database', $parseJob, new RuntimeException('Wrapped DB failure', 0, $queryException)));
        } finally {
            $this->app['env'] = $previousEnv;
        }

        // 1 initial ParseImportJob + 1 NewDataAvailable + 1 ImportCheckJob + 1 post-cooldown ParseImportJob = 4 alerts each.
        Notification::assertSentToTimes($superadminA, JobFailedAlert::class, 4);
        Notification::assertSentToTimes($superadminB, JobFailedAlert::class, 4);

        Notification::assertSentTo($superadminA, JobFailedAlert::class, function (JobFailedAlert $alert) use ($superadminA): bool {
            $mail = $alert->toMail($superadminA);
            $body = implode("\n", $mail->introLines);

            return str_contains($body, QueryException::class)
                && ! str_contains($body, 'SECRET-EIK-999')
                && ! str_contains($body, 'select * from companies')
                && ! str_contains($body, '/home/anagami/');
        });

        Notification::assertSentTo($superadminA, JobFailedAlert::class, function (JobFailedAlert $alert) use ($superadminA): bool {
            $mail = $alert->toMail($superadminA);
            $body = implode("\n", $mail->introLines);

            return str_contains($body, 'NewDataAvailable')
                && str_contains($body, RuntimeException::class)
                && ! str_contains($body, '/home/anagami/e-accountant-app/.env');
        });

        Notification::assertSentTo($superadminA, JobFailedAlert::class, function (JobFailedAlert $alert) use ($superadminA): bool {
            $mail = $alert->toMail($superadminA);
            $body = implode("\n", $mail->introLines);

            return str_contains($body, ImportException::class)
                && str_contains($body, 'The file could not be read cleanly.');
        });

        // Neither direct nor wrapped QueryException SQL/bindings may reach laravel.log.
        Log::shouldNotHaveReceived('error', function (string $message, array $context = []): bool {
            $serialised = json_encode($context) ?: '';

            return str_contains($serialised, 'SECRET-EIK-999')
                || str_contains($serialised, 'select * from companies');
        });
    }

    #[Test]
    public function report_failed_job_suppresses_alerts_for_mail_transport_and_mail_timeout_failures(): void
    {
        Notification::fake();
        Cache::flush();

        User::factory()->superadmin()->create(['is_active' => true]);

        $job = Mockery::mock(QueueJob::class);
        $job->shouldReceive('resolveName')->andReturn('App\\Notifications\\AccountInvitation');
        $job->shouldReceive('resolveQueuedJobClass')->andReturn(SendQueuedNotifications::class);

        $directTransport = new TransportException('Connection to smtp.example.test timed out');
        $wrappedTransport = new RuntimeException('Mail failed', 0, $directTransport);
        $mailTimeout = new TimeoutExceededException('App\\Notifications\\AccountInvitation has timed out.');

        $previousEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            EventFacade::dispatch(new JobFailed('database', $job, $directTransport));
            EventFacade::dispatch(new JobFailed('database', $job, $wrappedTransport));
            EventFacade::dispatch(new JobFailed('database', $job, $mailTimeout));
        } finally {
            $this->app['env'] = $previousEnv;
        }

        Notification::assertNothingSent();
    }

    /**
     * Backups must enforce owner-only permissions (0700 dir, 0600 archives)
     * and honour config('backup.keep_days') rather than a hardcoded 14 days.
     */
    #[Test]
    public function backup_command_enforces_owner_only_permissions_and_configured_retention(): void
    {
        $tmpBase = storage_path('framework/testing/backup-ok-'.Str::random(8));
        $backupDir = $tmpBase.'/backups';
        $binDir = $tmpBase.'/bin';
        File::ensureDirectoryExists($binDir, 0755, true);
        File::ensureDirectoryExists($backupDir, 0755, true);

        $companiesDir = storage_path('app/private/companies');
        $createdCompaniesDir = ! File::isDirectory($companiesDir);
        $sentinelDir = $companiesDir.'/backup-test-'.Str::random(8);
        File::ensureDirectoryExists($sentinelDir, 0700, true);
        File::put($sentinelDir.'/sample.txt', 'private');

        // Pre-existing backups: 20 days old (kept under keep_days=30) and 40 days old (pruned).
        $keptFile = $backupDir.'/db-2026-01-20_023000.sql.gz';
        $prunedFile = $backupDir.'/db-2026-01-01_023000.sql.gz';
        File::put($keptFile, 'kept');
        File::put($prunedFile, 'pruned');
        touch($keptFile, now()->subDays(20)->getTimestamp());
        touch($prunedFile, now()->subDays(40)->getTimestamp());

        $mysqldumpStub = $binDir.'/mysqldump';
        File::put($mysqldumpStub, "#!/usr/bin/env bash\necho '-- synthetic sql dump'\n");
        chmod($mysqldumpStub, 0755);

        $originalPath = (string) getenv('PATH');
        putenv("PATH={$binDir}:{$originalPath}");
        config(['backup.path' => $backupDir, 'backup.keep_days' => 30]);

        try {
            $this->artisan('backup:run')->assertSuccessful();

            clearstatcache();
            $this->assertSame(0700, fileperms($backupDir) & 0777);

            $dumps = glob($backupDir.'/db-*.sql.gz') ?: [];
            $newDumps = array_values(array_diff($dumps, [$keptFile, $prunedFile]));
            $this->assertCount(1, $newDumps);
            $this->assertSame(0600, fileperms($newDumps[0]) & 0777);

            $archives = glob($backupDir.'/files-*.tar.gz') ?: [];
            $this->assertCount(1, $archives);
            $this->assertSame(0600, fileperms($archives[0]) & 0777);

            $this->assertFileExists($keptFile);
            $this->assertFileDoesNotExist($prunedFile);
        } finally {
            putenv("PATH={$originalPath}");
            File::deleteDirectory($sentinelDir);
            if ($createdCompaniesDir) {
                File::deleteDirectory($companiesDir);
            }
            File::deleteDirectory($tmpBase);
        }
    }

    /**
     * Under pipefail, a mysqldump failure must not be masked by gzip exiting 0:
     * the command fails, removes the empty/partial dump, and never prunes valid
     * older backups.
     */
    #[Test]
    public function backup_command_fails_under_pipefail_and_does_not_prune_when_mysqldump_fails(): void
    {
        $tmpBase = storage_path('framework/testing/backup-dump-fail-'.Str::random(8));
        $backupDir = $tmpBase.'/backups';
        $binDir = $tmpBase.'/bin';
        File::ensureDirectoryExists($binDir, 0755, true);
        File::ensureDirectoryExists($backupDir, 0700, true);

        $olderBackup = $backupDir.'/db-2025-01-01_023000.sql.gz';
        File::put($olderBackup, 'valid-old-backup');
        touch($olderBackup, now()->subDays(40)->getTimestamp());

        $mysqldumpStub = $binDir.'/mysqldump';
        File::put($mysqldumpStub, "#!/usr/bin/env bash\necho 'Access denied' >&2\nexit 2\n");
        chmod($mysqldumpStub, 0755);

        $originalPath = (string) getenv('PATH');
        putenv("PATH={$binDir}:{$originalPath}");
        config(['backup.path' => $backupDir, 'backup.keep_days' => 14]);
        Log::spy();

        try {
            $this->artisan('backup:run')->assertFailed();

            $this->assertSame([$olderBackup], glob($backupDir.'/*') ?: []);
            Log::shouldHaveReceived('error')
                ->once()
                ->with('Database backup dump failed', Mockery::on(
                    fn (array $context): bool => ($context['exit_code'] ?? null) === 2
                        && str_contains((string) ($context['error'] ?? ''), 'Access denied'),
                ));
        } finally {
            putenv("PATH={$originalPath}");
            File::deleteDirectory($tmpBase);
        }
    }

    /**
     * A tar failure must remove the partial archive, skip pruning older valid
     * backups, and exit with failure.
     */
    #[Test]
    public function backup_command_fails_and_does_not_prune_when_tar_fails(): void
    {
        $tmpBase = storage_path('framework/testing/backup-tar-fail-'.Str::random(8));
        $backupDir = $tmpBase.'/backups';
        $binDir = $tmpBase.'/bin';
        File::ensureDirectoryExists($binDir, 0755, true);
        File::ensureDirectoryExists($backupDir, 0700, true);

        $companiesDir = storage_path('app/private/companies');
        $createdCompaniesDir = ! File::isDirectory($companiesDir);
        $sentinelDir = $companiesDir.'/backup-tar-test-'.Str::random(8);
        File::ensureDirectoryExists($sentinelDir, 0700, true);
        File::put($sentinelDir.'/sample.txt', 'private');

        $olderBackup = $backupDir.'/files-2025-01-01_023000.tar.gz';
        File::put($olderBackup, 'valid-old-archive');
        touch($olderBackup, now()->subDays(40)->getTimestamp());

        $mysqldumpStub = $binDir.'/mysqldump';
        File::put($mysqldumpStub, "#!/usr/bin/env bash\necho '-- synthetic sql dump'\n");
        chmod($mysqldumpStub, 0755);

        $tarStub = $binDir.'/tar';
        File::put($tarStub, "#!/usr/bin/env bash\n# Write partial output to the -f target then fail\nprintf 'partial' > \"\$2\"\necho 'tar disk full' >&2\nexit 2\n");
        chmod($tarStub, 0755);

        $originalPath = (string) getenv('PATH');
        putenv("PATH={$binDir}:{$originalPath}");
        config(['backup.path' => $backupDir, 'backup.keep_days' => 14]);
        Log::spy();

        try {
            $this->artisan('backup:run')->assertFailed();

            $this->assertFileExists($olderBackup);
            $this->assertSame([$olderBackup], glob($backupDir.'/files-*.tar.gz') ?: []);
            Log::shouldHaveReceived('error')
                ->once()
                ->with('File backup archive failed', Mockery::on(
                    fn (array $context): bool => ($context['exit_code'] ?? null) === 2
                        && str_contains((string) ($context['error'] ?? ''), 'tar disk full'),
                ));
        } finally {
            putenv("PATH={$originalPath}");
            File::deleteDirectory($sentinelDir);
            if ($createdCompaniesDir) {
                File::deleteDirectory($companiesDir);
            }
            File::deleteDirectory($tmpBase);
        }
    }

    /**
     * The cron line raises the CLI limit, and both the first-time setup and
     * every release install it from the same place — a limit sitting in a
     * file nothing applies is a limit nobody has.
     */
    #[Test]
    public function the_installed_cron_line_raises_the_command_line_limit(): void
    {
        $this->assertStringContainsString(
            '-d memory_limit=',
            (string) file_get_contents(base_path('deploy/install-cron.sh')),
        );

        foreach (['deploy/bootstrap-server.sh', 'deploy.sh'] as $script) {
            $this->assertStringContainsString(
                'deploy/install-cron.sh',
                (string) file_get_contents(base_path($script)),
                "{$script} does not install the cron entry.",
            );
        }
    }

    /**
     * A command that asks "are you sure?" in production has nobody to answer
     * it on a schedule: it cancels, returns 1 and does nothing, weekly and
     * silently. activitylog:clean did exactly that from the day the site went
     * live, so the audit trail was never once pruned.
     */
    #[Test]
    public function no_scheduled_command_is_left_waiting_for_a_confirmation(): void
    {
        foreach (app(Schedule::class)->events() as $event) {
            $command = (string) $event->command;

            if (! preg_match("/artisan'? (\S+)/", $command, $matches)) {
                continue;
            }

            $definition = Artisan::all()[$matches[1]] ?? null;

            // ConfirmableTrait is the mechanism, not the --force option:
            // queue:work has one too and it means something else entirely.
            if ($definition === null
                || ! in_array(ConfirmableTrait::class, class_uses_recursive($definition), true)) {
                continue;
            }

            $this->assertStringContainsString(
                '--force',
                $command,
                "The scheduled [{$matches[1]}] asks for confirmation and nothing answers it.",
            );
        }
    }

    /**
     * The upload limits must reach the web document root (.user.ini) on both
     * bootstrap and every release, and rsync --delete must not wipe .user.ini.
     */
    #[Test]
    public function every_release_applies_the_php_limits_to_the_document_root(): void
    {
        $deploy = (string) file_get_contents(base_path('deploy.sh'));
        $bootstrap = (string) file_get_contents(base_path('deploy/bootstrap-server.sh'));

        $this->assertStringContainsString('cp deploy/php.ini "${DOC_ROOT}/.user.ini"', $deploy);
        $this->assertStringContainsString('--exclude .user.ini', $deploy);
        $this->assertStringNotContainsString('cp deploy/php.ini php.ini', $deploy);

        $this->assertStringContainsString('cp deploy/php.ini "$DOC_ROOT/.user.ini"', $bootstrap);
        $this->assertStringContainsString('--exclude .user.ini', $bootstrap);
        $this->assertStringNotContainsString('cp deploy/php.ini php.ini', $bootstrap);
    }

    /**
     * Both bootstrap and deploy must fail closed when production .env retains
     * unsafe development flags (APP_ENV=local, APP_DEBUG=true, or
     * SESSION_SECURE_COOKIE=false/unset).
     */
    #[Test]
    public function deploy_env_check_fails_closed_on_unsafe_production_flags(): void
    {
        $tmpDir = storage_path('framework/testing/env-check-'.Str::random(8));
        File::ensureDirectoryExists($tmpDir, 0700, true);

        $cases = [
            'local_env' => ["APP_ENV=local\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\n", false],
            'debug_true' => ["APP_ENV=production\nAPP_DEBUG=true\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\n", false],
            'debug_spaced_override' => ["APP_ENV=production\nAPP_DEBUG=false\nAPP_DEBUG = true\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\n", false],
            'insecure_cookie' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=false\nAPP_URL=https://e-accountant.bg\n", false],
            'empty_cookie' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=\nAPP_URL=https://e-accountant.bg\n", false],
            'missing_app_url' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\n", false],
            'http_app_url' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=http://e-accountant.bg\n", false],
            'bare_https_app_url' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://\n", false],
            'app_url_trailing_token' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=\"https://e-accountant.bg extra\"\n", false],
            'app_url_fragment_in_host' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=\"https://e-accountant.bg#bad\"\n", false],
            'inertia_encrypt_false' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=false\n", false],
            'inertia_encrypt_spaced_false' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY = false\n", false],
            'inertia_encrypt_paren_false' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=(false)\n", false],
            'inertia_encrypt_off' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=off\n", false],
            'inertia_encrypt_zero' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=0\n", false],
            'inertia_encrypt_empty' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=\n", false],
            'inertia_encrypt_paren_empty' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=(empty)\n", false],
            'inertia_encrypt_null' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=null\n", false],
            'inertia_encrypt_last_wins_false' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=true\nINERTIA_ENCRYPT_HISTORY=false\n", false],
            'valid_prod' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\n", true],
            'valid_explicit_inertia_true' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg # prod\nINERTIA_ENCRYPT_HISTORY=true\n", true],
            'valid_explicit_inertia_one' => ["export APP_ENV=production\r\nAPP_DEBUG=false\r\nSESSION_SECURE_COOKIE=true\r\nAPP_URL=\"HTTPS://E-ACCOUNTANT.BG\" # live\r\nINERTIA_ENCRYPT_HISTORY=1\r\n", true],
            'valid_explicit_inertia_paren_true' => ["APP_ENV=production\nAPP_DEBUG=false\nSESSION_SECURE_COOKIE=true\nAPP_URL=https://e-accountant.bg\nINERTIA_ENCRYPT_HISTORY=(true)\n", true],
            'quoted_valid' => ["APP_ENV=\"production\" # live\nAPP_DEBUG='false' # no debug\nSESSION_SECURE_COOKIE=true # https\nAPP_URL=\"https://e-accountant.bg\"\nINERTIA_ENCRYPT_HISTORY='true'\n", true],
        ];

        try {
            foreach ($cases as $name => [$contents, $shouldPass]) {
                $envFile = "{$tmpDir}/{$name}.env";
                File::put($envFile, $contents);

                $process = new Process(['bash', base_path('deploy/check-env.sh'), $envFile]);
                $process->run();

                $this->assertSame(
                    $shouldPass,
                    $process->isSuccessful(),
                    "Unexpected check-env.sh result for case [{$name}]: {$process->getErrorOutput()}",
                );
            }

            $missingProcess = new Process(['bash', base_path('deploy/check-env.sh'), "{$tmpDir}/nonexistent.env"]);
            $missingProcess->run();
            $this->assertFalse($missingProcess->isSuccessful(), 'check-env.sh must fail closed when the env file does not exist.');
        } finally {
            File::deleteDirectory($tmpDir);
        }

        foreach (['deploy/bootstrap-server.sh', 'deploy.sh'] as $script) {
            $this->assertStringContainsString(
                'deploy/check-env.sh',
                (string) file_get_contents(base_path($script)),
                "{$script} must run fail-closed production .env validation.",
            );
        }
    }

    /**
     * Bootstrap instructions must clone into ~/e-accountant-app (never into the
     * live document root), lock down .env and private/backup directories, and
     * .env.example must leave SESSION_SECURE_COOKIE empty so config/session.php
     * resolves it to null (HTTPS auto-detection).
     */
    #[Test]
    public function bootstrap_and_env_example_enforce_safe_layout_and_defaults(): void
    {
        $bootstrap = (string) file_get_contents(base_path('deploy/bootstrap-server.sh'));
        $envExample = (string) file_get_contents(base_path('.env.example'));

        $this->assertStringContainsString('~/e-accountant-app', $bootstrap);
        $this->assertStringNotContainsString('git clone https://github.com/FileSubmit/e-accountant.bg.git ~/e-accountant.bg', $bootstrap);
        $this->assertStringNotContainsString('bash ~/e-accountant.bg/deploy/bootstrap-server.sh', $bootstrap);
        $this->assertStringContainsString('chmod 600 .env', $bootstrap);
        $this->assertStringContainsString('chmod 700 storage/app/private storage/logs "$HOME/backups"', $bootstrap);

        $this->assertMatchesRegularExpression('/^SESSION_SECURE_COOKIE=\s*$/m', $envExample);
        $this->assertStringNotContainsString('SESSION_SECURE_COOKIE=false', $envExample);
        $this->assertMatchesRegularExpression('/^LOG_STACK=daily\s*$/m', $envExample);
        $this->assertMatchesRegularExpression('/^LOG_DAILY_DAYS=14\s*$/m', $envExample);

        $previousLogStack = getenv('LOG_STACK');
        putenv('LOG_STACK');
        unset($_ENV['LOG_STACK'], $_SERVER['LOG_STACK']);

        try {
            /** @var array{channels: array{stack: array{channels: array<int, string>}, daily: array{max_files: int|string}}} $loggingConfig */
            $loggingConfig = require base_path('config/logging.php');
            $this->assertSame(['daily'], $loggingConfig['channels']['stack']['channels']);
            $this->assertSame(14, (int) $loggingConfig['channels']['daily']['max_files']);
        } finally {
            if ($previousLogStack !== false) {
                putenv("LOG_STACK={$previousLogStack}");
                $_ENV['LOG_STACK'] = $previousLogStack;
                $_SERVER['LOG_STACK'] = $previousLogStack;
            }
        }

        // Verify config/session.php maps an empty SESSION_SECURE_COOKIE= to null
        // so Symfony Cookie honors HTTPS via setSecureDefault(true).
        $previous = getenv('SESSION_SECURE_COOKIE');
        putenv('SESSION_SECURE_COOKIE=');
        $_ENV['SESSION_SECURE_COOKIE'] = '';
        $_SERVER['SESSION_SECURE_COOKIE'] = '';

        try {
            /** @var array{secure: ?bool} $sessionConfig */
            $sessionConfig = require base_path('config/session.php');
            $this->assertNull($sessionConfig['secure']);

            $cookie = new Cookie('test', 'value', 0, '/', null, $sessionConfig['secure']);
            $cookie->setSecureDefault(true);
            $this->assertTrue($cookie->isSecure());
        } finally {
            if ($previous === false) {
                putenv('SESSION_SECURE_COOKIE');
                unset($_ENV['SESSION_SECURE_COOKIE'], $_SERVER['SESSION_SECURE_COOKIE']);
            } else {
                putenv("SESSION_SECURE_COOKIE={$previous}");
                $_ENV['SESSION_SECURE_COOKIE'] = $previous;
                $_SERVER['SESSION_SECURE_COOKIE'] = $previous;
            }
        }
    }

    /**
     * deploy/.htaccess must deny dotfiles (.git, .env, .user.ini), *.ini, *.log
     * and storage/ with [R=404,L] for OpenLiteSpeed, while keeping ACME HTTP-01
     * challenges working.
     */
    #[Test]
    public function deploy_htaccess_blocks_sensitive_paths_with_404(): void
    {
        $htaccess = (string) file_get_contents(base_path('deploy/.htaccess'));

        $this->assertStringContainsString('RewriteRule (^|/)\. - [R=404,L]', $htaccess);
        $this->assertStringContainsString('RewriteRule \.(ini|log)$ - [R=404,L,NC]', $htaccess);
        $this->assertStringContainsString('RewriteRule ^/?storage(/|$) - [R=404,L,NC]', $htaccess);

        // Evaluate the exact patterns against sensitive paths.
        foreach (['.git/HEAD', '.env', '.user.ini', 'sub/.env'] as $dotPath) {
            $this->assertSame(1, preg_match('#(^|/)\.#', $dotPath), "{$dotPath} must match dotfile deny rule.");
        }

        foreach (['php.ini', '.user.ini', 'laravel.log', 'storage/logs/laravel.log'] as $extPath) {
            $this->assertSame(1, preg_match('#\.(ini|log)$#i', $extPath), "{$extPath} must match ini/log deny rule.");
        }

        foreach (['storage', 'storage/', 'storage/logs/laravel.log', '/storage/app/private/x'] as $storagePath) {
            $this->assertSame(1, preg_match('#^/?storage(/|$)#i', $storagePath), "{$storagePath} must match storage deny rule.");
        }

        $this->assertSame(1, preg_match('#^/\.well-known/acme-challenge/[A-Za-z0-9_-]+$#', '/.well-known/acme-challenge/abc_123-XYZ'));
        $this->assertSame(0, preg_match('#^/\.well-known/acme-challenge/[A-Za-z0-9_-]+$#', '/.well-known/acme-challenge/.env'));
    }

    /**
     * deploy.sh must verify a clean working tree and exact HEAD == origin/main
     * match before building assets, stage assets outside live public/build, and
     * reset the server to the pinned commit SHA rather than a mutable branch ref.
     */
    #[Test]
    public function deploy_script_binds_built_assets_to_a_verified_pinned_commit(): void
    {
        $deploy = (string) file_get_contents(base_path('deploy.sh'));

        $this->assertStringContainsString('git status --porcelain', $deploy);
        $this->assertStringContainsString('DEPLOY_COMMIT="$(git rev-parse HEAD)"', $deploy);
        $this->assertStringContainsString('REMOTE_COMMIT="$(git rev-parse "origin/${BRANCH}")"', $deploy);
        $this->assertStringContainsString('git reset --hard "${DEPLOY_COMMIT}"', $deploy);
        $this->assertStringNotContainsString('git reset --hard "origin/${BRANCH}"', $deploy);
    }

    /**
     * CI actions must be pinned to 40-char commit SHAs (and the MariaDB image
     * to a digest), and the frontend build must use locally locked fonts
     * instead of fetching remote CSS/binaries from fonts.bunny.net at build time.
     */
    #[Test]
    public function supply_chain_pins_ci_actions_and_eliminates_remote_build_time_fonts(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/tests.yml'));

        preg_match_all('/^\s*uses:\s*([^\s#]+)/m', $workflow, $matches);
        $this->assertNotEmpty($matches[1], 'Expected GitHub Actions uses directives in tests.yml.');

        foreach ($matches[1] as $actionRef) {
            $this->assertMatchesRegularExpression(
                '/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/',
                $actionRef,
                "GitHub Action [{$actionRef}] must be pinned to a full 40-character commit SHA.",
            );
        }

        $this->assertMatchesRegularExpression(
            '/image:\s*mariadb:11\.8@sha256:[0-9a-f]{64}/',
            $workflow,
            'MariaDB service image should be pinned to an OCI digest.',
        );

        $viteConfig = (string) file_get_contents(base_path('vite.config.ts'));
        $blade = (string) file_get_contents(base_path('resources/views/app.blade.php'));
        $css = (string) file_get_contents(base_path('resources/css/app.css'));

        $this->assertStringNotContainsString('bunny', $viteConfig);
        $this->assertStringNotContainsString('fonts.bunny.net', $viteConfig);
        $this->assertStringNotContainsString('@fonts', $blade);
        $this->assertStringContainsString('@fontsource/onest/400.css', $css);
    }

    /**
     * On a shared VPS, the file cache store must restrict permissions so
     * sibling accounts cannot read cached multi-tenant dashboard aggregates,
     * while keeping FileStore's two-level hash directories traversable (0700).
     */
    #[Test]
    public function file_cache_store_enforces_owner_only_permissions_while_remaining_usable(): void
    {
        $permission = config('cache.stores.file.permission');

        $this->assertIsInt($permission, 'cache.stores.file.permission must be configured explicitly.');
        $this->assertSame(0700, $permission, 'FileStore applies one mode to both subdirectories and files; 0700 blocks go-rwx while preserving directory traversal.');
        $this->assertSame(0, $permission & 0077, 'File cache permissions must grant zero group/other access.');

        $path = storage_path('framework/testing/file-cache-perm-'.Str::random(8));
        $previousPath = config('cache.stores.file.path');
        $previousLockPath = config('cache.stores.file.lock_path');
        $previousUmask = umask(0022);

        File::ensureDirectoryExists($path, 0700, true);
        config([
            'cache.stores.file.path' => $path,
            'cache.stores.file.lock_path' => $path,
        ]);
        Cache::purge('file');

        try {
            $store = Cache::store('file');
            $innerStore = $store->getStore();
            $this->assertInstanceOf(FileStore::class, $innerStore);

            $this->assertTrue($store->put('tenant:metric', ['revenue' => '1234.56'], 60));
            $this->assertSame(['revenue' => '1234.56'], $store->get('tenant:metric'));

            $lock = $innerStore->lock('tenant:lock', 10);
            $this->assertTrue($lock->get());
            $lockPath = $innerStore->path('file-store-lock:tenant:lock');

            $filePath = $innerStore->path($store->getPrefix().'tenant:metric');
            clearstatcache();

            $this->assertFileExists($filePath);
            $this->assertFileExists($lockPath);
            $this->assertSame(0, fileperms($filePath) & 0077, 'Cache entry file must not be group/world accessible.');
            $this->assertSame(0, fileperms($lockPath) & 0077, 'Cache lock file must not be group/world accessible.');
            $this->assertSame(0, fileperms(dirname($filePath)) & 0077, 'Leaf cache directory must not be group/world accessible.');
            $this->assertSame(0, fileperms(dirname(dirname($filePath))) & 0077, 'Top cache shard directory must not be group/world accessible.');

            $lock->release();
        } finally {
            umask($previousUmask);
            config([
                'cache.stores.file.path' => $previousPath,
                'cache.stores.file.lock_path' => $previousLockPath,
            ]);
            Cache::purge('file');
            File::deleteDirectory($path);
        }
    }

    /**
     * Both deploy.sh and deploy/bootstrap-server.sh must create cached config
     * under umask 077 and explicitly remove group/other permissions from
     * bootstrap/cache, bootstrap/cache/config.php, and storage/framework/cache.
     */
    #[Test]
    public function deploy_and_bootstrap_scripts_lock_down_config_and_file_cache_permissions(): void
    {
        foreach (['deploy.sh', 'deploy/bootstrap-server.sh'] as $script) {
            $contents = (string) file_get_contents(base_path($script));

            $this->assertMatchesRegularExpression(
                '/\(\s*umask 077\b[^)]*?artisan config:cache/',
                $contents,
                "{$script} must execute artisan config:cache inside a umask 077 subshell.",
            );
            $this->assertStringContainsString(
                'chmod -R go-rwx bootstrap/cache storage/framework/cache',
                $contents,
                "{$script} must remove group/other permissions on bootstrap/cache and storage/framework/cache.",
            );
            $this->assertStringContainsString(
                'chmod 700 bootstrap/cache storage/framework/cache storage/framework/cache/data',
                $contents,
                "{$script} must restrict cache directories to 0700.",
            );
            $this->assertStringContainsString(
                "find bootstrap/cache -maxdepth 1 -type f -name '*.php' -exec chmod 600 {} +",
                $contents,
                "{$script} must remove execute bits from all cached PHP files in bootstrap/cache.",
            );

            $configCachePos = strpos($contents, 'artisan config:cache');
            $chmodConfigPos = strpos($contents, 'chmod 600 bootstrap/cache/config.php');
            $this->assertNotFalse($configCachePos);
            $this->assertNotFalse($chmodConfigPos, "{$script} must restrict bootstrap/cache/config.php to 0600.");
            $this->assertGreaterThan($configCachePos, $chmodConfigPos, "{$script} must chmod 600 bootstrap/cache/config.php after config:cache.");
        }

        // Behavioral verification of why umask 077 is required: Laravel's
        // Filesystem::replace() (used by config:cache) chmods tempnam() files
        // to (0777 - umask()), exposing secrets under umask 022 but blocking
        // all group/other bits under umask 077.
        $tmpDir = storage_path('framework/testing/replace-umask-'.Str::random(8));
        File::ensureDirectoryExists($tmpDir, 0700, true);
        $filesystem = new Filesystem;
        $previousUmask = umask(0022);

        try {
            $under022 = "{$tmpDir}/config-022.php";
            $filesystem->replace($under022, "<?php return ['key' => 'secret'];\n");

            umask(0077);
            $under077 = "{$tmpDir}/config-077.php";
            $filesystem->replace($under077, "<?php return ['key' => 'secret'];\n");

            clearstatcache();
            $this->assertNotSame(0, fileperms($under022) & 0077, 'Baseline sanity check: Filesystem::replace() leaks group/other bits under umask 022.');
            $this->assertSame(0, fileperms($under077) & 0077, 'Filesystem::replace() must grant zero group/other bits under umask 077.');
        } finally {
            umask($previousUmask);
            File::deleteDirectory($tmpDir);
        }
    }

    /**
     * deploy.sh must sync local vendor/ before Wayfinder asset generation,
     * reject --skip-tests, run composer/npm vulnerability audits before
     * installs, pin remote Composer to REMOTE_PHP (escaped inside the SSH
     * heredoc), and never bring the app back up from an EXIT trap after a
     * failed env check or migration.
     */
    #[Test]
    public function deploy_script_hardens_release_provenance_remote_composer_and_maintenance_trap(): void
    {
        $deploy = (string) file_get_contents(base_path('deploy.sh'));
        $bootstrap = (string) file_get_contents(base_path('deploy/bootstrap-server.sh'));

        $this->assertStringNotContainsString('--skip-tests', $deploy, 'deploy.sh must not allow bypassing checks via --skip-tests.');
        $this->assertStringNotContainsString('--no-audit', $deploy, 'deploy.sh must not suppress npm audit.');

        $rejectArg = new Process(['bash', base_path('deploy.sh'), '--skip-tests']);
        $rejectArg->run();
        $this->assertFalse($rejectArg->isSuccessful(), 'deploy.sh must refuse unexpected flags such as --skip-tests.');
        $this->assertStringContainsString(
            'Unexpected arguments',
            $rejectArg->getOutput().$rejectArg->getErrorOutput(),
            'deploy.sh must fail specifically at the CLI argument guard, not on git state.',
        );

        $composerAuditPos = strpos($deploy, 'composer audit --locked --no-dev');
        $npmAuditPos = strpos($deploy, 'npm audit --omit=dev --audit-level=moderate');
        $composerInstallPos = strpos($deploy, 'composer install --no-interaction');
        $npmCiPos = strpos($deploy, 'npm ci --no-fund');
        $npmBuildPos = strpos($deploy, 'npm run build');

        $this->assertNotFalse($composerAuditPos);
        $this->assertNotFalse($npmAuditPos);
        $this->assertNotFalse($composerInstallPos, 'deploy.sh must sync local vendor/ with composer.lock before building assets.');
        $this->assertNotFalse($npmCiPos);
        $this->assertNotFalse($npmBuildPos);
        $this->assertLessThan($composerInstallPos, $composerAuditPos, 'composer audit must gate local composer install.');
        $this->assertLessThan($npmCiPos, $npmAuditPos, 'npm audit must gate local npm ci.');
        $this->assertLessThan($npmBuildPos, $composerInstallPos, 'Local composer install must run before npm run build (Wayfinder codegen).');

        // Remote Composer must resolve on the remote host (escaped \$) without silent set -e abort, and run under REMOTE_PHP.
        $this->assertStringContainsString('COMPOSER_BIN="\$(command -v composer || true)"', $deploy);
        $this->assertStringContainsString('"${REMOTE_PHP}" "\${COMPOSER_BIN}" install --no-dev --optimize-autoloader --no-interaction --quiet', $deploy);
        $this->assertDoesNotMatchRegularExpression('/^\s*composer install --no-dev/m', $deploy);
        $this->assertStringNotContainsString('artisan down --retry=30 || true', $deploy, 'artisan down must fail closed rather than masking maintenance-mode failures.');

        // Bootstrap script must also expose ~/.local/bin and run Composer under $PHP rather than ambient PATH php.
        $this->assertStringContainsString('export PATH="$HOME/.local/bin:$PATH"', $bootstrap);
        $this->assertStringContainsString('"$PHP" "$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction', $bootstrap);
        $this->assertDoesNotMatchRegularExpression('/^\s*composer install --no-dev/m', $bootstrap);

        // EXIT trap cleanup() must never blindly run artisan up on failure.
        $this->assertSame(1, preg_match('/cleanup\(\)\s*\{([\s\S]*?)\n\}/', $deploy, $matches));
        $this->assertArrayHasKey(1, $matches);
        $this->assertStringNotContainsString(
            'artisan up',
            $matches[1],
            'cleanup() EXIT trap must not bring the application out of maintenance mode after a failed deploy step.',
        );

        $configCachePos = strpos($deploy, 'artisan config:cache');
        $artisanUpPos = strpos($deploy, 'artisan up');
        $this->assertNotFalse($configCachePos);
        $this->assertNotFalse($artisanUpPos);
        $this->assertGreaterThan($configCachePos, $artisanUpPos, 'artisan up must run only after env validation, migrations, and caching succeed.');

        // Expand the <<REMOTE heredoc locally and verify both remote syntax and escaping.
        $this->assertSame(1, preg_match('/<<REMOTE\n([\s\S]*?)\nREMOTE\b/', $deploy, $heredocMatches));
        $this->assertArrayHasKey(1, $heredocMatches);

        $tmpDir = storage_path('framework/testing/deploy-heredoc-'.Str::random(8));
        File::ensureDirectoryExists($tmpDir, 0700, true);

        try {
            $renderScript = <<<BASH
APP_DIR="/tmp/app"
DOC_ROOT="/tmp/docroot"
REMOTE_PHP="/usr/bin/php85"
BRANCH="main"
DEPLOY_COMMIT="0123456789abcdef0123456789abcdef01234567"
BUILD_STAGING="{$tmpDir}/staging"
cat <<REMOTE
{$heredocMatches[1]}
REMOTE
BASH;

            $rendered = new Process(['bash', '-c', $renderScript]);
            $rendered->run();
            $this->assertTrue($rendered->isSuccessful(), "Failed to render remote heredoc: {$rendered->getErrorOutput()}");

            $remoteScript = $rendered->getOutput();
            $this->assertStringContainsString('COMPOSER_BIN="$(command -v composer || true)"', $remoteScript);
            $this->assertStringContainsString('"/usr/bin/php85" "${COMPOSER_BIN}" install --no-dev', $remoteScript);

            $remoteFile = "{$tmpDir}/remote.sh";
            File::put($remoteFile, $remoteScript);
            $remoteSyntax = new Process(['bash', '-n', $remoteFile]);
            $remoteSyntax->run();
            $this->assertTrue($remoteSyntax->isSuccessful(), "Rendered remote script failed bash -n: {$remoteSyntax->getErrorOutput()}");

            // Execute the rendered cleanup() trap under a simulated post-down failure.
            $stagingDir = "{$tmpDir}/staging";
            File::ensureDirectoryExists($stagingDir, 0700, true);
            File::put("{$stagingDir}/manifest.json", '{}');

            $this->assertSame(1, preg_match('/(IN_MAINTENANCE=0[\s\S]*?trap cleanup EXIT)/', $remoteScript, $trapMatches));
            $this->assertArrayHasKey(1, $trapMatches);

            $trapHarness = "set -euo pipefail\n{$trapMatches[1]}\nIN_MAINTENANCE=1\nexit 42\n";
            $trapRun = new Process(['bash', '-c', $trapHarness]);
            $trapRun->run();

            $this->assertSame(42, $trapRun->getExitCode());
            $this->assertDirectoryDoesNotExist($stagingDir, 'cleanup() trap must remove staged build directory on failure.');
            $this->assertStringContainsString('site intentionally left in maintenance mode', $trapRun->getErrorOutput());
        } finally {
            File::deleteDirectory($tmpDir);
        }

        foreach (['deploy.sh', 'deploy/bootstrap-server.sh', 'deploy/check-env.sh', 'deploy/install-cron.sh'] as $script) {
            $syntax = new Process(['bash', '-n', base_path($script)]);
            $syntax->run();
            $this->assertTrue($syntax->isSuccessful(), "{$script} failed bash -n: {$syntax->getErrorOutput()}");
        }
    }

    /**
     * CI, Dependabot, and composer.json must continuously audit locked PHP and
     * npm dependencies against vulnerability advisories before installing them.
     */
    #[Test]
    public function ci_dependabot_and_composer_enforce_dependency_advisory_audits(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/tests.yml'));
        $dependabot = (string) file_get_contents(base_path('.github/dependabot.yml'));

        /** @var array{config?: array{audit?: array{'block-insecure'?: bool}}} $composer */
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

        $ciComposerAuditPos = strpos($workflow, 'composer audit --locked --no-dev');
        $ciComposerInstallPos = strpos($workflow, 'composer install --no-interaction');
        $ciNpmAuditPos = strpos($workflow, 'npm audit --omit=dev --audit-level=moderate');
        $ciNpmCiPos = strpos($workflow, 'npm ci');

        $this->assertNotFalse($ciComposerAuditPos);
        $this->assertNotFalse($ciComposerInstallPos);
        $this->assertNotFalse($ciNpmAuditPos);
        $this->assertNotFalse($ciNpmCiPos);
        $this->assertLessThan($ciComposerInstallPos, $ciComposerAuditPos, 'CI must audit composer.lock before composer install.');
        $this->assertLessThan($ciNpmCiPos, $ciNpmAuditPos, 'CI must audit package-lock.json before npm ci.');
        $this->assertMatchesRegularExpression('/^permissions:\s*\n\s+contents:\s*read\s*$/m', $workflow);

        $this->assertStringContainsString('package-ecosystem: "github-actions"', $dependabot);
        $this->assertStringContainsString('package-ecosystem: "composer"', $dependabot);
        $this->assertStringContainsString('package-ecosystem: "npm"', $dependabot);
        $this->assertSame(3, substr_count($dependabot, 'patterns:'), 'Every Dependabot group should explicitly declare patterns.');

        $this->assertTrue(
            $composer['config']['audit']['block-insecure'] ?? false,
            'composer.json must explicitly enable config.audit.block-insecure.',
        );
    }
}
