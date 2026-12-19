<?php

declare(strict_types=1);

namespace justinholtweb\addi\console\controllers;

use craft\console\Controller;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Geo;
use Throwable;
use yii\console\ExitCode;

/**
 * The geo database (Pro).
 */
class GeoController extends Controller
{
    /** Which MaxMind database to download. */
    public string $edition = Geo::DEFAULT_EDITION;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'update' ? ['edition'] : []);
    }

    /**
     * Downloads the MaxMind database with the account ID and licence key from settings. Run it
     * weekly from cron; MaxMind updates GeoLite2 twice a week.
     */
    public function actionUpdate(): int
    {
        $plugin = Plugin::getInstance();

        if (!Edition::allowsGeoDatabase($plugin->isPro())) {
            $this->stderr("The geo database is part of Addi Pro.\n");

            return ExitCode::UNAVAILABLE;
        }

        $settings = $plugin->getSettings();
        $configured = Settings::env($settings->geoDatabasePath);

        try {
            $path = $plugin->geo->update(
                Settings::env($settings->maxmindAccountId),
                Settings::env($settings->maxmindLicenseKey),
                $this->edition,
                $configured !== '' ? \Craft::getAlias($configured) ?: null : null,
            );
        } catch (Throwable $e) {
            $this->stderr('Update failed: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Wrote $path\n");

        return ExitCode::OK;
    }

    /**
     * Shows what the database says about one address, for checking the setup.
     */
    public function actionLookup(string $ip): int
    {
        $plugin = Plugin::getInstance();

        if (!Edition::allowsGeoDatabase($plugin->isPro())) {
            $this->stderr("The geo database is part of Addi Pro.\n");

            return ExitCode::UNAVAILABLE;
        }

        $status = $plugin->geo->status();

        if (!$status['ok']) {
            $this->stderr(($status['error'] ?? 'No database.') . "\n");

            return ExitCode::UNAVAILABLE;
        }

        $result = $plugin->geo->lookup($ip);
        $this->stdout(sprintf(
            "%s (%s, built %s)\ncountry: %s\nregion: %s\n",
            $status['path'],
            $status['type'],
            $status['built']?->format('Y-m-d'),
            $result['country'] ?? '—',
            $result['region'] ?? '—',
        ));

        return ExitCode::OK;
    }
}
