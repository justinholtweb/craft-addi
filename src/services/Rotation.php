<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use craft\base\Component;
use justinholtweb\addi\models\Group;

/**
 * How a group chooses — on the server.
 *
 * In client delivery the same algorithm runs in `addi.js`; here it serves server delivery and
 * tests. A weighted *shuffle* rather than a single pick, because the browser still has the last
 * word on consent and visitor rules: it walks the order and takes the first candidates it may
 * show, so a visitor who has not consented gets the next ad down rather than a hole.
 */
class Rotation extends Component
{
    /**
     * Candidates in the order they should be tried.
     *
     * @template T of array{weight: int}
     * @param T[] $candidates
     * @param callable(): float|null $random A source in [0, 1); injectable for tests.
     * @return T[]
     */
    public function order(array $candidates, string $mode, ?callable $random = null): array
    {
        if ($mode === Group::MODE_ORDERED || count($candidates) < 2) {
            return array_values($candidates);
        }

        $random ??= static fn(): float => mt_rand() / (mt_getrandmax() + 1);

        $pool = array_values($candidates);
        $ordered = [];

        while ($pool) {
            $total = array_sum(array_map(static fn($c) => max(0, (int)$c['weight']), $pool));

            if ($total <= 0) {
                // Only zero weights left: they never win a draw, so keep their order at the end.
                array_push($ordered, ...$pool);
                break;
            }

            $roll = $random() * $total;
            $index = 0;

            foreach ($pool as $i => $candidate) {
                $roll -= max(0, (int)$candidate['weight']);

                if ($roll < 0) {
                    $index = $i;
                    break;
                }
            }

            $ordered[] = $pool[$index];
            array_splice($pool, $index, 1);
        }

        return $ordered;
    }

    /** How many ads a slot shows in this mode. */
    public function slotCount(?Group $group, bool $isPro): int
    {
        if ($group === null) {
            return 1;
        }

        return match ($group->effectiveMode($isPro)) {
            Group::MODE_GRID, Group::MODE_SLIDER => max(1, $group->count),
            default => 1,
        };
    }
}
