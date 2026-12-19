<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Addi\Services\Geo;

/**
 * Shows what the geo database says about one address, for checking the setup.
 */
class GeoLookupCommand extends Command
{
    use CraftCommand;

    protected $signature = 'addi:geo:lookup {ip : An IPv4 or IPv6 address.}';

    protected $description = 'Shows the country and region the geo database gives an address.';

    /** @var list<string> */
    protected $aliases = ['addi/geo/lookup'];

    public function handle(Geo $geo): int
    {
        $status = $geo->status();

        if (! $status['ok']) {
            $this->components->error($status['error'] ?? 'No database.');

            return self::FAILURE;
        }

        $result = $geo->lookup((string) $this->argument('ip'));

        $this->components->twoColumnDetail('Database', sprintf('%s (%s, built %s)', $status['path'], $status['type'], $status['built']?->format('Y-m-d')));
        $this->components->twoColumnDetail('Country', $result['country'] ?? '—');
        $this->components->twoColumnDetail('Region', $result['region'] ?? '—');

        return self::SUCCESS;
    }
}
