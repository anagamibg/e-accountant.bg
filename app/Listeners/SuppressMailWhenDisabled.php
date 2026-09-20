<?php

namespace App\Listeners;

use App\Support\Emails;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * Honours the platform mail switch.
 *
 * Both events are dispatched with halting, so returning false cancels the
 * send. Notifications are caught first: stopping them there means no
 * NotificationSent event fires either, and the delivery log does not record a
 * mail that never left.
 */
class SuppressMailWhenDisabled
{
    public function notification(NotificationSending $event): bool
    {
        return Emails::enabled();
    }

    /**
     * Catches anything sent as a plain mailable rather than a notification.
     */
    public function message(MessageSending $event): bool
    {
        return Emails::enabled();
    }
}
