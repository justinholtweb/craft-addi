<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Settings;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Geo;
use Throwable;

/**
 * Downloads the MaxMind database (Pro). MaxMind updates GeoLite2 twice a week; schedule this weekly.
 */
class GeoUpdateCommand extends Command
{
    use CraftCommand;

    protected $signature = 'addi:geo:update {--edition=GeoLite2-City : Which MaxMind database to download.}';

    protected $description = 'Downloads the MaxMind geo database with the account ID and licence key from settings.';

    /** @var list<string> */
    protected $aliases = ['addi/geo/update'];

    public function handle(Geo $geo): int
    {
        $plugin = Plugin::getInstance();

        if (! Edition::allowsGeoDatabase($plugin->isPro())) {
            $this->components->error('The geo database is part of Addi Pro.');

            return self::FAILURE;
        }

        $settings = $plugin->getSettings();
        $configured = Settings::env($settings->geoDatabasePath);

        try {
            $path = $geo->update(
                Settings::env($settings->maxmindAccountId),
                Settings::env($settings->maxmindLicenseKey),
                (string) $this->option('edition'),
                $configured !== '' ? $configured : null,
            );
        } catch (Throwable $e) {
            $this->components->error('Update failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Wrote $path");

        return self::SUCCESS;
    }
}
