<?php

declare(strict_types=1);

namespace justinholtweb\addi\console\controllers;

use craft\console\Controller;
use justinholtweb\addi\Plugin;
use yii\console\ExitCode;

/**
 * Maintenance for the ledger.
 */
class StatsController extends Controller
{
    /** Days of daily figures to keep; overrides the setting for this run. */
    public ?int $days = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'prune' ? ['days'] : []);
    }

    /**
     * Rebuilds every ad’s lifetime totals and “exhausted” flag from the daily figures.
     */
    public function actionRecount(): int
    {
        $count = Plugin::getInstance()->stats->recount();
        $this->stdout("Recounted $count ads.\n");

        return ExitCode::OK;
    }

    /**
     * Deletes daily figures older than the retention setting (or --days). Lifetime totals stay.
     */
    public function actionPrune(): int
    {
        $days = $this->days ?? Plugin::getInstance()->getSettings()->retentionDays;

        if ($days <= 0) {
            $this->stdout("Retention is “forever”; nothing to prune. Pass --days to override.\n");

            return ExitCode::OK;
        }

        $deleted = Plugin::getInstance()->stats->prune($days);
        $this->stdout("Deleted $deleted day rows older than $days days.\n");

        return ExitCode::OK;
    }
}
