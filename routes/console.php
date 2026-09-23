<?php

use App\Console\Commands\BackupDatabaseCommand;
use App\Console\Commands\PruneExpiredCacheCommand;
use App\Console\Commands\PruneFailedImportsCommand;
use App\Console\Commands\ReportStaleCompaniesCommand;
use App\Models\NotificationLog;
use Illuminate\Console\Application;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| The host offers a per-account cron entry but no long-running process
| manager, so the queue is drained by the scheduler once a minute instead of
| by a supervised worker. Each run stops as soon as the queue is empty and
| always finishes inside the minute, so runs never overlap.
|
| Install on the server with:
|   * * * * * cd ~/e-accountant-app && /usr/bin/php85 -d memory_limit=1G artisan schedule:run >> /dev/null 2>&1
|
| PHP does not propagate -d flags from schedule:run to spawned background
| subprocesses, and deploy/php.ini (.user.ini) is read by the web SAPI only.
| So each queue:work entry below passes its own explicit -d memory_limit to its
| child PHP process (against a host CLI default commonly around 128 MB and a
| measured peak of 200-320 MB for a 50,000-row spreadsheet). --memory below
| is a second line of defence checked between jobs.
|
*/

$defaultQueue = preg_replace('/[^A-Za-z0-9_-]/', '', (string) config('queue.connections.database.queue', 'default')) ?: 'default';

// Lightweight notifications (AccountInvitation, EmailChanged, tenant alerts)
// run on their own short-timeout worker with a 30s backoff (so brief SMTP
// blips span multiple cron minutes instead of burning 3 tries in one burst) so
// a slow or OOM-prone >2 MB ParseImportJob on `imports` never blocks them.
Schedule::exec(sprintf(
    '%s -d memory_limit=256M %s queue:work --queue=%s --stop-when-empty --max-time=50 --tries=3 --backoff=30 --timeout=60 --memory=200',
    Application::phpBinary(),
    Application::artisanBinary(),
    $defaultQueue,
))
    ->name('queue:work:default')
    ->everyMinute()
    ->withoutOverlapping(3)
    ->runInBackground();

// Heavy spreadsheet/PDF parses need the 1 GB CLI ceiling and a 600s timeout.
// withoutOverlapping(12) = 720s exceeds max-time (55s) + timeout (600s) = 655s
// while staying below QUEUE_RETRY_AFTER (900s).
Schedule::exec(sprintf(
    '%s -d memory_limit=1G %s queue:work --queue=imports --stop-when-empty --max-time=55 --tries=3 --timeout=600 --memory=900',
    Application::phpBinary(),
    Application::artisanBinary(),
))
    ->name('queue:work:imports')
    ->everyMinute()
    ->withoutOverlapping(12)
    ->runInBackground();

// Jobs already get --tries=3 from the worker above. Never unconditionally
// re-queue failed_jobs on a timer: a poison job (e.g. an OOM parse or invalid
// recipient) would loop every hour, block the single worker, and flood
// superadmin alerts. Instead, keep failed_jobs inspectable for 7 days.
Schedule::command('queue:prune-failed --hours=168')->dailyAt('04:20');

Schedule::command(BackupDatabaseCommand::class)->dailyAt('02:30');

Schedule::command(PruneFailedImportsCommand::class)->dailyAt('03:15');

Schedule::command(ReportStaleCompaniesCommand::class)->weeklyOn(1, '08:00');

// Keep the audit trail useful rather than endless.
//
// --force because the command asks for confirmation in production and the
// scheduler has nobody to answer it: without the flag it cancelled with exit
// code 1 every week, and the trail was never pruned at all.
Schedule::command('activitylog:clean --days=365 --force')->weeklyOn(7, '03:45');

// Keep the mail delivery log bounded on the same retention horizon as the audit trail.
Schedule::command('model:prune', ['--model' => [NotificationLog::class]])->weeklyOn(7, '04:00');

Schedule::command('auth:clear-resets')->daily();

// Expired cache entries, which neither store removes on its own; see the
// command for why a key from a previous data_version is never read again.
Schedule::command(PruneExpiredCacheCommand::class)->dailyAt('04:10');
