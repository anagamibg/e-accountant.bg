<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\AccountInvitation;
use App\Support\Emails;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Creates or promotes the platform owner account.
 *
 * Run once after the first deployment. The account receives a password setup
 * link by mail; when mail is not configured yet the link is printed instead.
 */
class MakeSuperadminCommand extends Command
{
    protected $signature = 'app:make-superadmin
        {email? : Email address of the account}
        {--name= : Display name for a new account}
        {--print-link : Print the password setup link instead of mailing it}';

    protected $description = 'Create or promote a superadmin account';

    public function handle(): int
    {
        $email = $this->argument('email') ?? config('app.superadmin_email');

        if (! is_string($email) || $email === '') {
            $this->error('No email given and SUPERADMIN_EMAIL is not set.');

            return self::FAILURE;
        }

        $user = User::withTrashed()->firstWhere('email', $email);

        if ($user === null) {
            $user = new User([
                'name' => $this->option('name') ?? Str::headline(Str::before($email, '@')),
                'email' => $email,
                'password' => Str::password(32),
            ]);

            $this->info("Creating new account for {$email}.");
        } else {
            $user->restore();
            $this->info("Promoting existing account {$email}.");
        }

        $user->forceFill([
            'role' => UserRole::Superadmin,
            'is_active' => true,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'invited_at' => now(),
        ])->save();

        $token = Password::broker()->createToken($user);
        $link = route('password.reset', ['token' => $token, 'email' => $user->email]);

        // With the platform mail switch off the invitation would never
        // arrive, so the link is printed instead of quietly dropped.
        if ($this->option('print-link') || ! Emails::enabled()) {
            $this->line('');
            $this->line('Password setup link:');
            $this->line($link);
            $this->line('');
        } else {
            $user->notify(new AccountInvitation($token));
            $this->info("Invitation sent to {$email}.");
        }

        $this->table(['Field', 'Value'], [
            ['ID', $user->id],
            ['Name', $user->name],
            ['Email', $user->email],
            ['Role', $user->role->value],
        ]);

        return self::SUCCESS;
    }
}
