<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Models\Targeting;

/**
 * Placements, in project config at `addi.placements.<uid>` — the same key as Addi 5.
 */
class Placements
{
    public const string CONFIG_KEY = 'addi.placements';

    /** @var Placement[]|null */
    private ?array $memo = null;

    /** @return Placement[] Sorted by name. */
    public function getAllPlacements(): array
    {
        if ($this->memo === null) {
            $this->memo = [];

            foreach ((array) ProjectConfig::get(self::CONFIG_KEY) as $uid => $config) {
                if (is_array($config)) {
                    $this->memo[] = $this->fromConfig((string) $uid, $config);
                }
            }

            usort($this->memo, static fn (Placement $a, Placement $b) => strcasecmp($a->name, $b->name));
        }

        return $this->memo;
    }

    public function getPlacementByUid(?string $uid): ?Placement
    {
        foreach ($this->getAllPlacements() as $placement) {
            if ($placement->uid === $uid) {
                return $placement;
            }
        }

        return null;
    }

    public function getPlacementByHandle(string $handle): ?Placement
    {
        foreach ($this->getAllPlacements() as $placement) {
            if ($placement->handle === $handle) {
                return $placement;
            }
        }

        return null;
    }

    public function savePlacement(Placement $placement, bool $runValidation = true): bool
    {
        if ($runValidation && ! $placement->validate()) {
            return false;
        }

        $placement->uid ??= (string) Str::uuid();

        ProjectConfig::set(
            self::CONFIG_KEY.'.'.$placement->uid,
            $placement->getConfig(),
            "Save Addi placement “{$placement->handle}”",
        );
        $this->memo = null;

        return true;
    }

    /**
     * Removes the placement. Its day buckets are kept, as an unattributed history — the
     * impressions happened — and drop out of the per-placement report as “(deleted)”.
     */
    public function deletePlacement(Placement $placement): bool
    {
        ProjectConfig::remove(self::CONFIG_KEY.'.'.$placement->uid, "Delete Addi placement “{$placement->handle}”");
        $this->memo = null;

        return true;
    }

    public function handleChanged(ConfigEvent $event): void
    {
        $this->memo = null;
    }

    /** @param array<array-key, mixed> $config */
    public function fromConfig(string $uid, array $config): Placement
    {
        $placement = new Placement;
        $placement->uid = $uid;

        foreach ($placement->getConfig() as $key => $default) {
            if ($key === 'targeting' || ! array_key_exists($key, $config)) {
                continue;
            }

            $value = $config[$key];

            $placement->$key = match (true) {
                is_bool($default) => (bool) $value,
                is_int($default) => (int) $value,
                $key === 'label' => $value === null ? null : (string) $value,
                $key === 'itemUid', $key === 'fallbackUid' => $value ? (string) $value : null,
                default => (string) $value,
            };
        }

        $targeting = $config['targeting'] ?? null;
        $placement->setTargeting(Targeting::fromArray(is_array($targeting) ? $targeting : null));

        return $placement;
    }

    /**
     * Puts a placement in this request's memo without writing project config — for tests.
     */
    public function remember(Placement $placement): void
    {
        $this->getAllPlacements();
        $this->memo = array_values(array_filter($this->memo ?? [], static fn (Placement $p) => $p->uid !== $placement->uid));
        $this->memo[] = $placement;
    }

    public function reset(): void
    {
        $this->memo = null;
    }

    /** Buckets for placements that no longer exist are history; this only reports how many. */
    public function orphanedBucketCount(): int
    {
        $uids = array_map(static fn (Placement $p) => (string) $p->uid, $this->getAllPlacements());

        return DB::table(Tables::STATS)
            ->where('placementUid', '!=', '')
            ->when($uids !== [], fn ($q) => $q->whereNotIn('placementUid', $uids))
            ->count();
    }
}
