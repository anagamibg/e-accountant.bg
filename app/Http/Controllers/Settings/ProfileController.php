<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Notifications\EmailChanged;
use App\Support\Area;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Your name, your address and the language the portal speaks to you in.
 *
 * The screen is mounted in all three areas, so it is handed the address to
 * post to rather than working it out: a form that posts into another area
 * would bounce the reader out of the one they are in.
 */
class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $area = Area::of($request);

        return Inertia::render('settings/profile', [
            // Only ask for confirmation when the firm actually requires it.
            'mustVerifyEmail' => $request->user()->requiresEmailVerification(),
            'status' => $request->session()->get('status'),
            'links' => ['update' => $area->route('profile.update')],
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $previousEmail = $user->email;
        $newEmail = (string) $request->validated('email');
        $emailChanged = $newEmail !== $previousEmail;

        if ($emailChanged) {
            // Clear any reset/invitation token minted for the previous address
            // before mutating the email column.
            Password::broker()->deleteToken($user);
        }

        $user->fill($request->safe()->only(['name', 'email']));

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            activity()
                ->causedBy($user)
                ->performedOn($user)
                ->event('profile.email_changed')
                ->withProperties([
                    'old_email' => $previousEmail,
                    'new_email' => $user->email,
                    'ip' => $request->ip(),
                ])
                ->log('Changed email address');

            Notification::route('mail', $previousEmail)->notify(
                (new EmailChanged($user->getKey(), $user->name, $user->email))
                    ->locale($user->preferredLocale()),
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.updated')]);

        return redirect()->to(Area::of($request)->route('profile.edit'));
    }
}
