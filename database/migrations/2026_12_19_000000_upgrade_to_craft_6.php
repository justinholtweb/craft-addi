<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Addi\Elements\Ad;

/**
 * Brings an Addi 5 install onto Addi 6.
 *
 * The schema is unchanged; only the element class moved, from `justinholtweb\addi\elements\Ad`
 * to `JustinHoltWeb\Addi\Elements\Ad`. Craft stores that name in `elements.type` and keys the ads
 * index's source settings by it in project config, so both are renamed (core does the same for
 * its own classes). Groups, placements and settings keep their project-config keys and need
 * nothing.
 *
 * Ad packages (`justinholtweb\addi\commerce\AdPackage`) are left as they are: they wait, with
 * their table, for the release that brings selling to Commerce for Craft 6.
 *
 * Running it again changes nothing, and on a fresh install there is nothing to change.
 */
return new class extends Migration
{
    private const string LEGACY_AD = 'justinholtweb\\addi\\elements\\Ad';

    public function up(): void
    {
        $renamed = DB::table(Table::ELEMENTS)->where('type', self::LEGACY_AD)->update(['type' => Ad::class]);
        $renamed += DB::table(Table::FIELDLAYOUTS)->where('type', self::LEGACY_AD)->update(['type' => Ad::class]);

        $projectConfig = app(ProjectConfig::class);
        $legacyPath = ProjectConfig::PATH_ELEMENT_SOURCES.'.'.self::LEGACY_AD;
        $sources = $projectConfig->get($legacyPath);

        if ($sources !== null) {
            $muteEvents = $projectConfig->muteEvents;
            $projectConfig->muteEvents = true;

            try {
                $projectConfig->set(ProjectConfig::PATH_ELEMENT_SOURCES.'.'.Ad::class, $sources, 'Rename Addi’s ad sources for Craft 6');
                $projectConfig->remove($legacyPath, 'Rename Addi’s ad sources for Craft 6');
                $projectConfig->saveModifiedConfigData();
            } finally {
                $projectConfig->muteEvents = $muteEvents;
            }

            $renamed++;
        }

        if ($renamed > 0) {
            Log::info("Addi: renamed the Addi 5 ad class in {$renamed} places.");
        }
    }

    public function down(): void
    {
        DB::table(Table::ELEMENTS)->where('type', Ad::class)->update(['type' => self::LEGACY_AD]);
        DB::table(Table::FIELDLAYOUTS)->where('type', Ad::class)->update(['type' => self::LEGACY_AD]);
    }
};
