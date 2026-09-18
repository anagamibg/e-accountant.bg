<?php

use App\Http\Controllers\Client\DocumentController;
use App\Http\Controllers\Client\LedgerController;
use App\Http\Controllers\Client\OverviewController;
use App\Http\Controllers\Client\PartnerController;
use App\Http\Controllers\Client\ReportController;
use App\Http\Controllers\Client\TrialBalanceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| One company, read
|--------------------------------------------------------------------------
|
| The figures, the paperwork and the files behind them. Reading a company is
| the same work whoever is doing it, so these routes are mounted three times:
| under /client/{company} for the customer, and under
| /superadmin|/accountant/companies/{company} for staff, who stay in their
| own area rather than being sent into the customer's.
|
| The names are the same in every area — client.ledger, accountant.ledger,
| superadmin.ledger — which is what lets a controller hand its screen every
| link it needs through App\Support\Area without knowing who is reading.
|
| $overview is where the first screen sits, and it is the one thing the areas
| do not agree on: a customer's company *is* its overview, while a staff area
| already keeps the company's own record at that address.
|
| This file is included from routes/web.php and routes/staff.php and must not
| be registered anywhere else.
|
*/

/** @var string $overview */
Route::get($overview, [OverviewController::class, 'show'])
    ->middleware('throttle:company-dashboard')
    ->name('overview');

Route::get('trial-balance', [TrialBalanceController::class, 'index'])
    ->middleware('throttle:company-dashboard')
    ->name('trial-balance');
Route::get('ledger', [LedgerController::class, 'index'])
    ->middleware('throttle:company-dashboard')
    ->name('ledger');
Route::get('partners', [PartnerController::class, 'index'])
    ->middleware('throttle:company-dashboard')
    ->name('partners');

// The accountant's reports, and the customer's own documents. Two folders,
// because one is what the figures were read from and the other is what the
// figures will be made from next month.
Route::get('reports', [ReportController::class, 'index'])->name('reports');
Route::get('reports/{import}/download', [ReportController::class, 'download'])
    ->name('reports.download');

Route::get('documents', [DocumentController::class, 'index'])->name('documents');
Route::get('documents/upload', [DocumentController::class, 'create'])
    ->name('documents.create');
Route::post('documents', [DocumentController::class, 'store'])
    ->middleware('throttle:documents-upload')
    ->name('documents.store');
Route::get('documents/archive', [DocumentController::class, 'archive'])
    ->middleware('throttle:documents-archive')
    ->name('documents.archive');
Route::get('documents/{document}/download', [DocumentController::class, 'download'])
    ->name('documents.download');
Route::delete('documents/{document}', [DocumentController::class, 'destroy'])
    ->name('documents.destroy');
