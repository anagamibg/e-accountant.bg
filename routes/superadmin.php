<?php

use App\Http\Controllers\Superadmin\AuditController;
use App\Http\Controllers\Superadmin\CompanyController;
use App\Http\Controllers\Superadmin\DashboardController;
use App\Http\Controllers\Superadmin\ImportController;
use App\Http\Controllers\Superadmin\NotificationLogController;
use App\Http\Controllers\Superadmin\SettingsController;
use App\Http\Controllers\Superadmin\SystemController;
use App\Http\Controllers\Superadmin\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Superadmin area
|--------------------------------------------------------------------------
|
| Platform administration: accounts, companies, assignments, usage
| statistics, the audit trail and the mail delivery log.
|
*/

Route::middleware(['auth', 'verified', 'role:superadmin', 'two-factor'])
    ->prefix('superadmin')
    ->name('superadmin.')
    ->group(function (): void {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

        // The company screens themselves are the shared ones: a superadmin
        // looks after every company from the same pages an accountant uses,
        // and the list here is simply not filtered by assignment.
        require __DIR__.'/staff.php';

        // Staff and customers are administered separately: they are different
        // jobs, and mixing them made the list hard to scan.
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('clients', [UserController::class, 'clients'])->name('clients.index');
        Route::post('users', [UserController::class, 'store'])
            ->middleware('throttle:superadmin-users-store')
            ->name('users.store');
        Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::patch('users/{user}/password', [UserController::class, 'updatePassword'])
            ->name('users.update-password');
        // Mints and mails a password reset token, so both invite and activate
        // share the same limiter as asking for a reset from the sign-in screen.
        Route::post('users/{user}/invite', [UserController::class, 'invite'])
            ->middleware('throttle:password-reset')
            ->name('users.invite');
        Route::post('users/{user}/activate', [UserController::class, 'activate'])
            ->middleware('throttle:password-reset')
            ->name('users.activate');
        Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])
            ->name('users.reset-two-factor');
        Route::post('users/{user}/impersonate', [UserController::class, 'impersonate'])
            ->name('users.impersonate');

        Route::delete('companies/{company}', [CompanyController::class, 'destroy'])->name('companies.destroy');
        Route::post('companies/{company}/users', [CompanyController::class, 'attachUser'])
            ->name('companies.users.attach');
        Route::delete('companies/{company}/users/{user}', [CompanyController::class, 'detachUser'])
            ->name('companies.users.detach');

        Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
        Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
        Route::get('notifications', [NotificationLogController::class, 'index'])->name('notifications.index');

        Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::patch('settings', [SettingsController::class, 'update'])->name('settings.update');

        Route::get('system', [SystemController::class, 'index'])->name('system.index');
        Route::post('system/updates', [SystemController::class, 'updates'])
            ->middleware('throttle:system-updates')
            ->name('system.updates');
    });
