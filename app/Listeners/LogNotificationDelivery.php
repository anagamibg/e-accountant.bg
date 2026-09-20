<?php

namespace App\Listeners;

use App\Imports\Exceptions\ImportException;
use App\Models\Company;
use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use PDOException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Records the outcome of every mail the portal sends.
 *
 * Logging happens after the attempt rather than before it, so an entry marked
 * as sent really was handed to the mail server. The question this answers is
 * "did the client get told?", and a log that guesses is worse than none.
 */
class LogNotificationDelivery
{
    public function sent(NotificationSent $event): void
    {
        $this->record($event->notifiable, $event->notification, NotificationLog::STATUS_SENT);
    }

    public function failed(NotificationFailed $event): void
    {
        $this->record(
            $event->notifiable,
            $event->notification,
            NotificationLog::STATUS_FAILED,
            $this->extractError($event->data),
        );
    }

    private function record(
        object $notifiable,
        object $notification,
        string $status,
        ?string $error = null,
    ): void {
        $userId = null;
        $recipient = null;

        if ($notifiable instanceof User) {
            $userId = $notifiable->getKey();
            $recipient = $notifiable->email;
        } elseif ($notifiable instanceof AnonymousNotifiable) {
            $route = $notifiable->routeNotificationFor('mail');
            $recipient = is_string($route) ? $route : null;
        }

        if ($recipient === null) {
            return;
        }

        $payload = [];

        if (method_exists($notification, 'toArray')) {
            try {
                $result = $notification->toArray($notifiable);
                $payload = is_array($result) ? $result : [];
            } catch (Throwable $payloadException) {
                // Never let a payload lookup failure turn a completed SMTP
                // hand-off into a retried job and duplicate mail.
                Log::warning('Failed to build notification delivery log payload', [
                    'notification' => class_basename($notification),
                    'status' => $status,
                    'exception' => class_basename($payloadException),
                ]);
            }
        }

        $attributes = [
            'user_id' => $userId ?? ($payload['user_id'] ?? null),
            'company_id' => $payload['company_id'] ?? null,
            'type' => $payload['type'] ?? class_basename($notification),
            'recipient' => $recipient,
            'status' => $status,
            'error' => $error === null ? null : mb_substr($error, 0, 2000),
            'sent_at' => $status === NotificationLog::STATUS_SENT ? now() : null,
        ];

        try {
            NotificationLog::create($attributes);
        } catch (QueryException $exception) {
            // A concurrent hard delete (e.g. CompanyEraser::erase() completing
            // while SMTP hand-off was in flight) can invalidate company_id or
            // user_id. Retry with the missing foreign key cleared so the
            // delivery is still audited and the already-sent mail is not retried.
            if (! $this->isForeignKeyViolation($exception) || ($attributes['company_id'] === null && $attributes['user_id'] === null)) {
                Log::warning('Failed to record notification delivery log', [
                    'type' => $attributes['type'],
                    'status' => $status,
                    'exception' => class_basename($exception),
                ]);

                return;
            }

            $clearedAny = false;

            if ($attributes['company_id'] !== null && ! Company::withTrashed()->whereKey($attributes['company_id'])->exists()) {
                $attributes['company_id'] = null;
                $clearedAny = true;
            }

            if ($attributes['user_id'] !== null && ! User::withTrashed()->whereKey($attributes['user_id'])->exists()) {
                $attributes['user_id'] = null;
                $clearedAny = true;
            }

            if (! $clearedAny) {
                Log::warning('Failed to record notification delivery log', [
                    'type' => $attributes['type'],
                    'status' => $status,
                    'exception' => class_basename($exception),
                ]);

                return;
            }

            try {
                NotificationLog::create($attributes);
            } catch (Throwable $retryException) {
                Log::warning('Failed to record notification delivery log after foreign-key retry', [
                    'type' => $attributes['type'],
                    'status' => $status,
                    'exception' => class_basename($retryException),
                ]);
            }
        } catch (Throwable $exception) {
            Log::warning('Failed to record notification delivery log', [
                'type' => $attributes['type'],
                'status' => $status,
                'exception' => class_basename($exception),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractError(array $data): ?string
    {
        $exception = $data['exception'] ?? null;

        if ($exception instanceof Throwable) {
            if ($this->containsDatabaseException($exception)) {
                return class_basename($exception);
            }

            if ($exception instanceof ImportException) {
                $message = $this->sanitiseMessage($exception->getMessage());

                return $message !== '' ? $message : class_basename($exception);
            }

            if ($exception instanceof TransportExceptionInterface) {
                $message = $this->sanitiseMessage($exception->getMessage());

                return $message !== ''
                    ? class_basename($exception).': '.$message
                    : class_basename($exception);
            }

            return class_basename($exception);
        }

        if (is_string($data['message'] ?? null)) {
            $message = $this->sanitiseMessage($data['message']);

            return $message !== '' ? $message : null;
        }

        return null;
    }

    private function containsDatabaseException(Throwable $exception): bool
    {
        $current = $exception;

        for ($depth = 0; $depth < 20 && $current !== null; $depth++) {
            if ($current instanceof QueryException || $current instanceof PDOException) {
                return true;
            }

            $current = $current->getPrevious();
        }

        return false;
    }

    private function sanitiseMessage(string $message): string
    {
        foreach (array_unique(array_filter([base_path(), realpath(base_path()) ?: null])) as $root) {
            $message = str_replace($root, '[app]', $message);
        }

        // Scrub DSN/URL credentials, auth tokens, SQL tails, and host paths
        // outside base_path() before persisting to notification_logs.
        $patterns = [
            '#([a-z][a-z0-9+.-]*://)([^/\s@:]+)(?::[^/\s@]*)?@#i' => '$1[redacted]@',
            '#\bBearer\s+\S+#i' => 'Bearer [redacted]',
            '#\b(password|passwd|secret|token|api[_-]?key)\s*([:=])\s*\S+#i' => '$1$2[redacted]',
            '#\bSQLSTATE\[[^\]]+\].*#is' => '[database error]',
            '#\(SQL:.*#is' => '',
            '#(^|[\s\'"(=,:])/(?:home|var|etc|tmp|usr|opt|srv|private|Users)/[^\s\'",;:\)\]]+#u' => '$1[path]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $message = preg_replace($pattern, $replacement, $message) ?? $message;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($message)) ?? trim($message);

        return mb_substr($collapsed, 0, 500);
    }

    private function isForeignKeyViolation(QueryException $exception): bool
    {
        $driverCode = $exception->errorInfo[1] ?? null;

        return $driverCode !== null
            ? (int) $driverCode === 1452
            : (string) $exception->getCode() === '23000';
    }
}
