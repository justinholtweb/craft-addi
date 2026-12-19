<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Stats;

class StatsPruneCommand extends Command
{
    use CraftCommand;

    protected $signature = 'addi:stats:prune {--days= : Days of daily figures to keep; overrides the setting for this run.}';

    protected $description = 'Deletes daily figures older than the retention setting (or --days). Lifetime totals stay.';

    /** @var list<string> */
    protected $aliases = ['addi/stats/prune'];

    public function handle(Stats $stats): int
    {
        $option = $this->option('days');

        if ($option !== null && ! ctype_digit((string) $option)) {
            $this->components->error('--days must be a whole number.');

            return self::INVALID;
        }

        $days = $option !== null ? (int) $option : Plugin::getInstance()->getSettings()->retentionDays;

        if ($days <= 0) {
            $this->components->info('Retention is “forever”; nothing to prune. Pass --days to override.');

            return self::SUCCESS;
        }

        $deleted = $stats->prune($days);
        $this->components->info("Deleted $deleted day rows older than $days days.");

        return self::SUCCESS;
    }
}
