<?php

declare(strict_types=1);

use CraftCms\Cms\Http\Controllers\Elements\ElementTypeIndexController;
use CraftCms\Cms\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Http\Controllers\Cp\AdsController;
use JustinHoltWeb\Addi\Http\Controllers\Cp\AdvertisersController;
use JustinHoltWeb\Addi\Http\Controllers\Cp\GroupsController;
use JustinHoltWeb\Addi\Http\Controllers\Cp\PlacementsController;
use JustinHoltWeb\Addi\Http\Controllers\Cp\ReportsController;
use JustinHoltWeb\Addi\Plugin;

use function CraftCms\Cms\cp_url;

// The CP group already applies `web`, `auth`, `can:accessCp` and the cpTrigger prefix. Every route
// also needs access to Addi, as Craft 5 did; each then checks the permission it needs.

Route::middleware('can:accessPlugin-addi')->group(function () {
    // Route::redirect() would drop the cpTrigger prefix, so redirect through cp_url().
    Route::get('addi', fn () => redirect(cp_url('addi/ads')))->name('addi');

    Route::middleware('can:'.Plugin::PERMISSION_VIEW_ADS)->group(function () {
        Route::get('addi/ads', ElementTypeIndexController::class)
            ->defaults('elementType', Ad::class)
            ->defaults('newElementRoute', 'addi.ads.new')
            ->name('addi.ads');
        Route::get('addi/ads/new', [AdsController::class, 'create'])->name('addi.ads.new');
        Route::get('addi/ads/{adId}', [AdsController::class, 'edit'])->whereNumber('adId')->name('addi.ads.edit');
        Route::post('addi/ads/ui', [AdsController::class, 'refresh'])->name('addi.ads.refresh');
        Route::post('addi/ads', [AdsController::class, 'save'])->middleware('can:'.Plugin::PERMISSION_MANAGE_ADS)->name('addi.ads.save');
        Route::delete('addi/ads/{adId}', [AdsController::class, 'destroy'])->whereNumber('adId')->middleware('can:'.Plugin::PERMISSION_DELETE_ADS)->name('addi.ads.destroy');
    });

    // Groups and placements are project config: administrators only, and saving also needs
    // `allowAdminChanges` (checked in the controllers, which show a read-only screen otherwise).
    Route::middleware(RequireAdmin::class)->group(function () {
        Route::get('addi/groups', [GroupsController::class, 'index'])->name('addi.groups');
        Route::get('addi/groups/new', [GroupsController::class, 'create'])->name('addi.groups.new');
        Route::get('addi/groups/{groupUid}', [GroupsController::class, 'edit'])->whereUuid('groupUid')->name('addi.groups.edit');
        Route::post('addi/groups', [GroupsController::class, 'save'])->name('addi.groups.save');
        Route::delete('addi/groups/{groupUid}', [GroupsController::class, 'destroy'])->whereUuid('groupUid')->name('addi.groups.destroy');

        Route::get('addi/placements', [PlacementsController::class, 'index'])->name('addi.placements');
        Route::get('addi/placements/new', [PlacementsController::class, 'create'])->name('addi.placements.new');
        Route::get('addi/placements/{placementUid}', [PlacementsController::class, 'edit'])->whereUuid('placementUid')->name('addi.placements.edit');
        Route::post('addi/placements/ui', [PlacementsController::class, 'refresh'])->name('addi.placements.refresh');
        Route::post('addi/placements', [PlacementsController::class, 'save'])->name('addi.placements.save');
        Route::delete('addi/placements/{placementUid}', [PlacementsController::class, 'destroy'])->whereUuid('placementUid')->name('addi.placements.destroy');
    });

    Route::middleware('can:'.Plugin::PERMISSION_VIEW_REPORTS)->group(function () {
        Route::get('addi/reports', [ReportsController::class, 'index'])->name('addi.reports');
        Route::get('addi/reports/ads/{adId}', [ReportsController::class, 'ad'])->whereNumber('adId')->name('addi.reports.ad');
        Route::get('addi/reports/groups/{groupUid}', [ReportsController::class, 'group'])->whereUuid('groupUid')->name('addi.reports.group');
        Route::get('addi/reports/export', [ReportsController::class, 'export'])->middleware('can:'.Plugin::PERMISSION_EXPORT_REPORTS)->name('addi.reports.export');
    });

    Route::middleware('can:'.Plugin::PERMISSION_MANAGE_ADVERTISERS)->group(function () {
        Route::get('addi/advertisers', [AdvertisersController::class, 'index'])->name('addi.advertisers');
        Route::get('addi/advertisers/new', [AdvertisersController::class, 'create'])->name('addi.advertisers.new');
        Route::get('addi/advertisers/{advertiserId}', [AdvertisersController::class, 'edit'])->whereNumber('advertiserId')->name('addi.advertisers.edit');
        Route::post('addi/advertisers', [AdvertisersController::class, 'save'])->name('addi.advertisers.save');
        Route::post('addi/advertisers/{advertiserId}/rotate-key', [AdvertisersController::class, 'rotateKey'])->whereNumber('advertiserId')->name('addi.advertisers.rotate');
        Route::post('addi/advertisers/{advertiserId}/send-report', [AdvertisersController::class, 'sendReport'])->whereNumber('advertiserId')->name('addi.advertisers.send');
        Route::delete('addi/advertisers/{advertiserId}', [AdvertisersController::class, 'destroy'])->whereNumber('advertiserId')->name('addi.advertisers.destroy');
    });
});
