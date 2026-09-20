<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Failed;

/**
 * Records failed sign-in attempts so repeated failures are visible in the
 * audit log rather than only in the web server log.
 */
class RecordFailedLogin
{
    public function handle(Failed $event): void
    {
        activity()
            ->event('auth.failed')
            ->withProperties([
                'email' => $event->credentials['email'] ?? null,
                'ip' => request()->ip(),
            ])
            ->log('Failed sign-in attempt');
    }
}
