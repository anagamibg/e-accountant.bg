<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Accountant area
|--------------------------------------------------------------------------
|
| What an accountant of the firm sees: the companies assigned to them and the
| upload workflow. A superadmin passes the role check too, and coming here
| shows them the portal exactly as an accountant has it.
|
*/

Route::middleware(['auth', 'verified', 'role:accountant', 'two-factor'])
    ->prefix('accountant')
    ->name('accountant.')
    ->group(function (): void {
        Route::redirect('/', '/accountant/companies')->name('home');

        require __DIR__.'/staff.php';
    });
