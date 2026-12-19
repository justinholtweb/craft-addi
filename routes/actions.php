<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Addi\Http\Controllers\LinkController;
use JustinHoltWeb\Addi\Http\Controllers\ReportController;
use JustinHoltWeb\Addi\Http\Controllers\ServeController;
use JustinHoltWeb\Addi\Http\Controllers\SignalController;

// Addi 5's action paths, unchanged: `actions/addi/signal/seen`, `actions/addi/serve/slot`,
// `actions/addi/link/follow`, `actions/addi/report/view`. Pages cached before an upgrade keep
// counting, and report links already handed out keep working. Action routes, not web routes, so
// they also answer on sites with a base path.
//
// Public on purpose (a signed token is the credential) and GET only, so no CSRF token is needed
// in cached HTML. A lazy session: a visitor without a session cookie never gets one from Addi.
Route::withLazySession()->group(function () {
    Route::get('signal/seen', SignalController::class)->name('addi.signal.seen');
    Route::get('serve/slot', ServeController::class)->name('addi.serve.slot');
    Route::get('link/follow', LinkController::class)->name('addi.link.follow');
    Route::get('report/view', ReportController::class)->name('addi.report.view');
});
