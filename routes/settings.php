<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Your own account
|--------------------------------------------------------------------------
|
| Your name, your password, your second factor and how the portal looks to
| you. Accounts are created and removed by a superadmin, so there is no
| self-service deletion here.
|
| These screens belong to the person rather than to an area, but the person
| is always in one, so they are mounted in all three — /client/profile,
| /accountant/profile, /superadmin/profile — and keep the sidebar and the
| colour of the area the reader came from.
|
| Only 'auth' guards them, deliberately: a customer whose address is not
| confirmed yet is bounced out of their area by 'verified', and the profile
| screen is where they ask for the confirmation mail to be sent again.
|
*/

$account = function (): void {
    Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('profile', [ProfileController::class, 'update'])
        ->middleware('throttle:profile-update')
        ->name('profile.update');

    Route::get('profile/security', [SecurityController::class, 'edit'])->name('security.edit');
    Route::put('profile/password', [SecurityController::class, 'update'])
        ->middleware('throttle:password-update')
        ->name('user-password.update');

    Route::inertia('profile/appearance', 'settings/appearance')->name('appearance.edit');
};

Route::middleware('auth')->prefix('client')->name('client.')->group($account);

Route::middleware(['auth', 'role:accountant'])
    ->prefix('accountant')->name('accountant.')->group($account);

Route::middleware(['auth', 'role:superadmin'])
    ->prefix('superadmin')->name('superadmin.')->group($account);

/*
 * Where the account screens used to live. Mails and bookmarks carry the old
 * addresses, so they are forwarded into the reader's own area rather than
 * left to 404.
 */
Route::middleware('auth')->group(function (): void {
    Route::get('settings/{screen?}', function (?string $screen = null): RedirectResponse {
        $area = request()->user()->isClient()
            ? 'client'
            : (request()->user()->isSuperadmin() ? 'superadmin' : 'accountant');

        return redirect()->to(match ($screen) {
            'security', 'appearance' => "/{$area}/profile/{$screen}",
            default => "/{$area}/profile",
        });
    })->where('screen', '[a-z-]*');
});
