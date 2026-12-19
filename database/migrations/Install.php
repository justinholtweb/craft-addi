<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Database\Migrations;

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;

/**
 * Addi's schema — the final shape of Addi 5's, so a site upgrading from 5.x (which
 * `$minVersionRequired` guarantees) already has every table, and each is only created when it's
 * missing.
 *
 * Counters live in day buckets (`addi_stats`), never a row per hit: a hit log grows without bound
 * on exactly the sites that need it most, holds addresses nobody should be keeping, and answers
 * no question a daily bucket does not.
 *
 * `addi_packages` and the ads' Commerce columns are kept although this line doesn't sell yet:
 * they hold a 5.x site's packages and bought ads until selling returns.
 */
class Install extends Migration
{
    /** Element types this plugin owns, current and Addi 5 class names, for uninstalling. */
    public const array ELEMENT_TYPES = [
        Ad::class,
        'justinholtweb\\addi\\elements\\Ad',
        'justinholtweb\\addi\\commerce\\AdPackage',
    ];

    public function up(): void
    {
        if (! Schema::hasTable(Tables::ADVERTISERS)) {
            Schema::create(Tables::ADVERTISERS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('name', 255);
                $table->string('email', 255)->nullable();
                $table->text('notes')->nullable();
                $table->char('reportKey', 32);
                $table->string('reportFrequency', 16)->default('never');
                $table->date('lastReportedThrough')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');
            });
        }

        if (! Schema::hasTable(Tables::ADS)) {
            Schema::create(Tables::ADS, function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->string('handle', 255);
                $table->string('type', 16)->default('image');
                $table->text('url')->nullable();
                $table->boolean('newWindow')->default(false);
                $table->string('rel', 64)->default('sponsored noopener');
                $table->integer('assetId')->nullable();
                $table->string('altText', 255)->nullable();
                $table->integer('width')->nullable();
                $table->integer('height')->nullable();
                $table->mediumText('html')->nullable();
                $table->mediumText('code')->nullable();
                $table->text('settings')->nullable();
                $table->text('targeting')->nullable();
                $table->string('consent', 32)->default('');
                $table->integer('weight')->default(10);
                $table->dateTime('startDate')->nullable();
                $table->dateTime('endDate')->nullable();
                $table->unsignedInteger('maxImpressions')->nullable();
                $table->unsignedInteger('maxClicks')->nullable();
                $table->boolean('exhausted')->default(false);
                $table->integer('advertiserId')->nullable();
                $table->unsignedBigInteger('totalImpressions')->default(0);
                $table->unsignedBigInteger('totalClicks')->default(0);
                $table->text('notes')->nullable();
                // Pro + Commerce. Plain integers, not foreign keys: Commerce may be uninstalled.
                $table->integer('packageId')->nullable();
                $table->integer('orderId')->nullable();
                $table->integer('lineItemId')->nullable();
                $table->boolean('awaitingCreative')->default(false);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->index(['handle']);
                $table->index(['type']);
                $table->index(['lineItemId']);
                $table->index(['startDate', 'endDate']);
                $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
                $table->foreign('assetId')->references('id')->on(Table::ASSETS)->nullOnDelete();
                $table->foreign('advertiserId')->references('id')->on(Tables::ADVERTISERS)->nullOnDelete();
            });
        }

        if (! Schema::hasTable(Tables::PACKAGES)) {
            Schema::create(Tables::PACKAGES, function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->char('groupUid', 36)->nullable();
                $table->integer('groupWeight')->default(10);
                $table->unsignedInteger('maxImpressions')->nullable();
                $table->unsignedInteger('maxClicks')->nullable();
                $table->unsignedInteger('durationDays')->nullable();
                $table->unsignedInteger('creativeWidth')->nullable();
                $table->unsignedInteger('creativeHeight')->nullable();
                $table->boolean('autoApprove')->default(false);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->foreign('id')->references('id')->on(Table::ELEMENTS)->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable(Tables::GROUP_ADS)) {
            Schema::create(Tables::GROUP_ADS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->char('groupUid', 36);
                $table->integer('adId');
                $table->integer('weight')->default(10);
                $table->smallInteger('sortOrder')->default(0);
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique(['groupUid', 'adId']);
                $table->foreign('adId')->references('id')->on(Tables::ADS)->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable(Tables::STATS)) {
            Schema::create(Tables::STATS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('adId');
                $table->integer('siteId');
                $table->string('placementUid', 36)->default('');
                $table->date('date');
                $table->unsignedInteger('impressions')->default(0);
                $table->unsignedInteger('clicks')->default(0);

                $table->unique(['adId', 'siteId', 'placementUid', 'date']);
                $table->index(['date']);
                $table->foreign('adId')->references('id')->on(Tables::ADS)->cascadeOnDelete();
                $table->foreign('siteId')->references('id')->on(Table::SITES)->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Uninstalling doesn't touch elements; the plugin's own must go, or they'd outlive their
        // tables. Deleting the element rows cascades into addi_ads and addi_packages.
        $ids = DB::table(Table::ELEMENTS)->whereIn('type', self::ELEMENT_TYPES)->pluck('id')->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ([Table::SEARCHINDEX, Table::SEARCHINDEXQUEUE] as $searchTable) {
                if (Schema::hasTable($searchTable)) {
                    DB::table($searchTable)->whereIn('elementId', $chunk)->delete();
                }
            }

            DB::table(Table::ELEMENTS)->whereIn('id', $chunk)->delete();
        }

        Schema::dropIfExists(Tables::STATS);
        Schema::dropIfExists(Tables::GROUP_ADS);
        Schema::dropIfExists(Tables::ADS);
        Schema::dropIfExists(Tables::PACKAGES);
        Schema::dropIfExists(Tables::ADVERTISERS);
    }
}
