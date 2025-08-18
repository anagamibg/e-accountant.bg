<?php

use App\Http\Controllers\Client\DashboardLayoutController;
use App\Http\Controllers\Client\OverviewController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\LocaleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public
|--------------------------------------------------------------------------
|
| The site has no public content: the root URL is the sign-in form and
| everything else requires an account created by a superadmin.
|
*/

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::post('locale', [LocaleController::class, 'update'])->name('locale.update');

// Stopping impersonation must stay outside 'verified' so a superadmin viewing
// an unverified account when email verification is required is never trapped.
Route::middleware('auth')->group(function (): void {
    Route::delete('impersonate', [ImpersonationController::class, 'destroy'])->name('impersonate.stop');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('dashboard', [HomeController::class, 'dashboard'])->name('dashboard');

    /*
    |----------------------------------------------------------------------
    | Client area
    |----------------------------------------------------------------------
    |
    | Read-only dashboards for one company. Accountants and superadmins may
    | open the same screens to see exactly what the customer sees.
    |
    */

    // 'two-factor' guards this area as well, although it is the customer's:
    // the switch is about staff, and a staff member typing /client/{company}
    // would otherwise read the same figures the guard is holding them back
    // from. The middleware lets every customer straight through.
    Route::prefix('client')->name('client.')->middleware('two-factor')->group(function (): void {
        Route::get('/', [OverviewController::class, 'index'])->name('home');

        // Numeric, so that /client/profile is the reader's own account rather
        // than a company nobody has by that name.
        Route::prefix('{company}')->whereNumber('company')->group(function (): void {
            // The customer's own arrangement of the overview. Staff have no
            // arrangement to save, so this is the one company screen that
            // belongs to the client area alone.
            Route::put('dashboard', [DashboardLayoutController::class, 'update'])
                ->name('dashboard.update');
            Route::delete('dashboard', [DashboardLayoutController::class, 'destroy'])
                ->name('dashboard.destroy');

            // A customer's company is its overview; there is nothing else at
            // that address for them.
            $overview = '/';

            require __DIR__.'/company.php';
        });
    });
});

/*
|--------------------------------------------------------------------------
| Where the old addresses went
|--------------------------------------------------------------------------
|
| The areas used to be /admin and /app. Mails that were already sent carry
| those links, and so do bookmarks, so they are forwarded rather than left to
| return a 404. Nothing links here any more.
|
*/

Route::get('admin/{path?}', fn (?string $path = null) => redirect('/accountant/'.($path ?? 'companies')))
    ->where('path', '.*');

Route::get('app/{path?}', fn (?string $path = null) => redirect('/client/'.($path ?? '')))
    ->where('path', '.*');

require __DIR__.'/accountant.php';
require __DIR__.'/superadmin.php';
require __DIR__.'/settings.php';
