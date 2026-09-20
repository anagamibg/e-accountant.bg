<?php

namespace App\Listeners;

use App\Enums\UserRole;
use App\Imports\Exceptions\ImportException;
use App\Models\User;
use App\Notifications\JobFailedAlert;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use PDOException;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerExceptionInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Raises an alarm when a queued job gives up.
 *
 * The queue drains from a cron entry, so nobody is watching a worker log; a
 * failure that goes unreported would simply mean a client never hears that
 * their data is ready. Alerts are rate-limited per job class, suppressed when
 * the failure itself is a mail-transport outage, and stripped of raw SQL or
 * server paths before leaving the host.
 */
class ReportFailedJob
{
    private const int ALERT_COOLDOWN_MINUTES = 15;

    public function handle(JobFailed $event): void
    {
        $jobName = $event->job->resolveName();

        Log::error('Queued job failed', [
            'job' => $jobName,
            'connection' => $event->connectionName,
            'exception_class' => $event->exception::class,
            'exception' => $this->loggableMessage($event->exception),
        ]);

        if (! app()->isProduction()) {
            return;
        }

        // If the job failed because outbound SMTP is down or a queued mail job
        // timed out on a tarpit SMTP host, synchronously emailing superadmins
        // would only compound worker blocking.
        if ($this->shouldSuppressMailAlert($event)) {
            return;
        }

        // This listener is registered at boot, before WorkCommand attaches its
        // own JobFailed listener that persists the row into failed_jobs. An
        // uncaught cache or mail transport error here would abort event
        // propagation and silently drop the failed job.
        try {
            $cooldownKey = 'alerts:job-failed:'.sha1($jobName);

            if (! Cache::add($cooldownKey, true, now()->addMinutes(self::ALERT_COOLDOWN_MINUTES))) {
                return;
            }

            $recipients = User::query()
                ->active()
                ->where('role', UserRole::Superadmin->value)
                ->get();

            if ($recipients->isEmpty()) {
                return;
            }

            $safeDetail = $event->exception instanceof ImportException
                ? $event->exception->getMessage()
                : null;

            Notification::send($recipients, new JobFailedAlert(
                $jobName,
                $event->exception::class,
                $safeDetail,
            ));
        } catch (Throwable $exception) {
            Log::error('Failed to deliver queued job failure alert', [
                'job' => $jobName,
                'connection' => $event->connectionName,
                'exception_class' => $exception::class,
                'exception' => $this->loggableMessage($exception),
            ]);
        }
    }

    private function shouldSuppressMailAlert(JobFailed $event): bool
    {
        if ($this->isMailTransportFailure($event->exception)) {
            return true;
        }

        return $event->exception instanceof TimeoutExceededException
            && $event->job->resolveQueuedJobClass() === SendQueuedNotifications::class;
    }

    private function isMailTransportFailure(Throwable $exception): bool
    {
        $current = $exception;

        for ($depth = 0; $depth < 20 && $current !== null; $depth++) {
            // Transport and mailer DSN/scheme exceptions cannot deliver alerts
            // either; Symfony\Component\Mime\Exception\RfcComplianceException
            // sits outside Mailer's ExceptionInterface so bad recipient data
            // still alerts once per cooldown window.
            if ($current instanceof TransportExceptionInterface || $current instanceof MailerExceptionInterface) {
                return true;
            }

            $current = $current->getPrevious();
        }

        return false;
    }

    private function loggableMessage(Throwable $exception): string
    {
        $current = $exception;

        for ($depth = 0; $depth < 20 && $current !== null; $depth++) {
            if ($current instanceof QueryException || $current instanceof PDOException) {
                return sprintf('SQLSTATE[%s]: database query failed', (string) $current->getCode());
            }

            $current = $current->getPrevious();
        }

        return mb_substr($exception->getMessage(), 0, 500);
    }
}
