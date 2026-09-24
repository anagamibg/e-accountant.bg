<?php

namespace Tests\Feature\Notifications;

use App\Enums\UserRole;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AccountInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The platform-wide mail switch.
 *
 * Neither the mailer nor the notifier is faked: a fake would swallow the send
 * before the listener that cancels it ever runs. The test mailer collects
 * messages in memory instead, so what is asserted is whether a message
 * actually reached a transport.
 */
class MailSwitchTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function mail_goes_out_while_the_switch_is_on(): void
    {
        Setting::put('email_enabled', true);

        $user = User::factory()->client()->create();
        $user->notify(new AccountInvitation(Password::broker()->createToken($user)));

        $this->assertSame(1, $this->sent());
    }

    #[Test]
    public function nothing_is_sent_while_the_switch_is_off(): void
    {
        Setting::put('email_enabled', false);

        $user = User::factory()->client()->create();
        $user->notify(new AccountInvitation(Password::broker()->createToken($user)));

        $this->assertSame(0, $this->sent());
    }

    /**
     * A log that records a mail nobody could have received is worse than no
     * log at all.
     */
    #[Test]
    public function a_suppressed_mail_is_not_logged_as_delivered(): void
    {
        Setting::put('email_enabled', false);

        $user = User::factory()->client()->create();
        $user->notify(new AccountInvitation(Password::broker()->createToken($user)));

        $this->assertSame(0, NotificationLog::query()->count());
    }

    #[Test]
    public function creating_an_account_says_that_no_invitation_went_out(): void
    {
        Setting::put('email_enabled', false);

        $this->actingAs(User::factory()->superadmin()->create())
            ->post(route('superadmin.users.store'), [
                'name' => 'New Client',
                'email' => 'new@example.test',
                'role' => UserRole::Client->value,
            ])
            ->assertSessionHas('success', __('superadmin.user_created_no_mail'));

        $this->assertSame(0, $this->sent());
        $this->assertNotNull(User::query()->firstWhere('email', 'new@example.test'));
    }

    #[Test]
    public function re_inviting_reports_that_mail_is_off(): void
    {
        Setting::put('email_enabled', false);

        $user = User::factory()->client()->create();

        $this->actingAs(User::factory()->superadmin()->create())
            ->post(route('superadmin.users.invite', $user))
            ->assertSessionHas('error', __('superadmin.mail_disabled'));
    }

    /**
     * Confirmation cannot be asked for through a channel that is switched
     * off, or the account is locked out with no way to ask for help.
     */
    #[Test]
    public function confirmation_is_not_demanded_while_mail_is_off(): void
    {
        Setting::put('require_email_verification', true);
        Setting::put('email_enabled', false);

        $client = User::factory()->client()->create(['email_verified_at' => null]);

        $this->actingAs($client)->get(route('dashboard'))->assertRedirect();
        $this->assertFalse($client->requiresEmailVerification());
    }

    /**
     * How many messages the test transport collected.
     */
    private function sent(): int
    {
        $transport = Mail::getSymfonyTransport();

        return $transport instanceof ArrayTransport ? $transport->messages()->count() : -1;
    }
}
