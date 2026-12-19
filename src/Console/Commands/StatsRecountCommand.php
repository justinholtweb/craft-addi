<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Addi\Services\Stats;

class StatsRecountCommand extends Command
{
    use CraftCommand;

    protected $signature = 'addi:stats:recount';

    protected $description = 'Rebuilds every ad’s lifetime totals and “exhausted” flag from the daily figures.';

    /** @var list<string> */
    protected $aliases = ['addi/stats/recount'];

    public function handle(Stats $stats): int
    {
        $count = $stats->recount();
        $this->components->info("Recounted $count ads.");

        return self::SUCCESS;
    }
}
