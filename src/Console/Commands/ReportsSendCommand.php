<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Reports;

/**
 * Advertiser report emails (Pro). The plugin schedules this daily; run it by hand (or from cron
 * on a site without the Laravel scheduler) as often as you like — each period is sent once.
 */
class ReportsSendCommand extends Command
{
    use CraftCommand;

    protected $signature = 'addi:reports:send {--today= : Pretend today is this date (Y-m-d), to send or re-check a past period.}';

    protected $description = 'Emails every advertiser whose weekly or monthly report is due.';

    /** @var list<string> */
    protected $aliases = ['addi/reports/send'];

    public function handle(Reports $reports): int
    {
        if (! Edition::allowsEmailReports(Plugin::getInstance()->isPro())) {
            $this->components->error('Emailed reports are part of Addi Pro.');

            return self::FAILURE;
        }

        $today = $this->option('today');

        if ($today !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $today)) {
            $this->components->error('--today must be a date like 2026-12-01.');

            return self::INVALID;
        }

        $result = $reports->sendDue($today !== null ? (string) $today : null);
        $this->components->info("Sent {$result['sent']}, failed {$result['failed']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
