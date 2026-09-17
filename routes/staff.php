<?php

use App\Http\Controllers\Staff\CompanyController;
use App\Http\Controllers\Staff\CompanyLookupController;
use App\Http\Controllers\Staff\ImportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Company workspace
|--------------------------------------------------------------------------
|
| Looking after a company is the same work whichever hat you wear, so these
| routes are mounted twice: under /superadmin and under /accountant. What
| differs is the scope of the list — every company, or the ones assigned to
| you — and that difference is stated on the screen.
|
| This file is included from routes/superadmin.php and routes/accountant.php
| and must not be registered anywhere else.
|
*/

Route::get('companies', [CompanyController::class, 'index'])->name('companies.index');
Route::get('companies/create', [CompanyController::class, 'create'])->name('companies.create');

// Throttled because it forwards to a public service that throttles us back,
// and one company form only needs a handful of answers.
Route::get('companies/lookup', CompanyLookupController::class)
    ->middleware('throttle:companies-lookup')
    ->name('companies.lookup');

Route::post('companies', [CompanyController::class, 'store'])
    ->middleware('throttle:companies-write')
    ->name('companies.store');
Route::get('companies/{company}', [CompanyController::class, 'show'])->name('companies.show');
Route::patch('companies/{company}', [CompanyController::class, 'update'])
    ->middleware('throttle:companies-write')
    ->name('companies.update');

Route::get('companies/{company}/upload', [ImportController::class, 'create'])->name('imports.create');
Route::post('companies/{company}/upload', [ImportController::class, 'store'])
    ->middleware('throttle:imports-upload')
    ->name('imports.store');

Route::get('imports/{import}', [ImportController::class, 'show'])->name('imports.show');
Route::get('imports/{import}/status', [ImportController::class, 'status'])->name('imports.status');
Route::post('imports/{import}/confirm', [ImportController::class, 'confirm'])
    ->middleware('throttle:imports-confirm')
    ->name('imports.confirm');
Route::delete('imports/{import}', [ImportController::class, 'destroy'])->name('imports.destroy');

/*
 * Reading the company, under the hat the reader is already wearing.
 *
 * These are the client screens — the overview, the trial balance, the
 * ledger, the partners, the reports and the customer's documents — mounted
 * here so that an accountant looking at a customer's paperwork is not handed
 * the customer's address bar. Going to /client is a deliberate step, made by
 * pressing "view as client", and the banner there offers the way back.
 */
Route::prefix('companies/{company}')->group(function (): void {
    // The company's own record already sits at companies/{company}, so the
    // figures need an address of their own.
    $overview = 'overview';

    require __DIR__.'/company.php';
});
