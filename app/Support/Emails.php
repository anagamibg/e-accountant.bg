<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The platform-wide mail switch.
 *
 * Turning mail off is how the firm tries the portal out without writing to
 * real inboxes. Invitations, reset links and upload notices are stopped at
 * the source rather than half-sent, so the delivery log keeps telling the
 * truth about what actually reached someone.
 */
final class Emails
{
    public static function enabled(): bool
    {
        return (bool) Setting::get('email_enabled', true);
    }

    /**
     * Confirmation can only be asked for when mail can reach the person. With
     * the switch off the requirement would lock every new account out with no
     * way to ask for help from inside the portal.
     */
    public static function verificationRequired(): bool
    {
        return self::enabled() && (bool) Setting::get('require_email_verification', false);
    }
}
