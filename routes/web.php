<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Addi\Http\Controllers\AdsTxtController;

// `/ads.txt` lives at the root of a host, so a site base path never applies. 404 while it's off.
Route::withLazySession()->group(function () {
    Route::get('ads.txt', AdsTxtController::class)->name('addi.ads-txt');
});
