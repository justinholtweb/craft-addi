<?php

declare(strict_types=1);

namespace justinholtweb\addi\console\controllers;

use craft\console\Controller;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\Plugin;
use yii\console\ExitCode;

/**
 * Advertiser report emails (Pro).
 */
class ReportsController extends Controller
{
    /** Pretend today is this date (`Y-m-d`), to send or re-check a past period. */
    public ?string $today = null;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'send' ? ['today'] : []);
    }

    /**
     * Emails every advertiser whose weekly or monthly report is due. Safe to run as often as you
     * like: each period is sent once. Daily from cron is plenty.
     */
    public function actionSend(): int
    {
        $plugin = Plugin::getInstance();

        if (!Edition::allowsEmailReports($plugin->isPro())) {
            $this->stderr("Emailed reports are part of Addi Pro.\n");

            return ExitCode::UNAVAILABLE;
        }

        $result = $plugin->reports->sendDue($this->today);
        $this->stdout("Sent {$result['sent']}, failed {$result['failed']}.\n");

        return $result['failed'] > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }
}
