<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\ProjectConfig\Events\ConfigEvent;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Str;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Models\Group;

/**
 * Groups, in project config at `addi.groups.<uid>` — the same key as Addi 5.
 *
 * There is no mirrored table: nothing has a foreign key to a group except membership rows, which
 * key on the uid and are swept when the group goes.
 */
class Groups
{
    public const string CONFIG_KEY = 'addi.groups';

    /** @var Group[]|null */
    private ?array $memo = null;

    /** @return Group[] Sorted by name. */
    public function getAllGroups(): array
    {
        if ($this->memo === null) {
            $this->memo = [];

            foreach ((array) ProjectConfig::get(self::CONFIG_KEY) as $uid => $config) {
                if (is_array($config)) {
                    $this->memo[] = $this->fromConfig((string) $uid, $config);
                }
            }

            usort($this->memo, static fn (Group $a, Group $b) => strcasecmp($a->name, $b->name));
        }

        return $this->memo;
    }

    public function getGroupByUid(?string $uid): ?Group
    {
        foreach ($this->getAllGroups() as $group) {
            if ($group->uid === $uid) {
                return $group;
            }
        }

        return null;
    }

    public function getGroupByHandle(string $handle): ?Group
    {
        foreach ($this->getAllGroups() as $group) {
            if ($group->handle === $handle) {
                return $group;
            }
        }

        return null;
    }

    public function saveGroup(Group $group, bool $runValidation = true): bool
    {
        if ($runValidation && ! $group->validate()) {
            return false;
        }

        $group->uid ??= (string) Str::uuid();

        ProjectConfig::set(self::CONFIG_KEY.'.'.$group->uid, $group->getConfig(), "Save Addi group “{$group->handle}”");
        $this->memo = null;

        return true;
    }

    public function deleteGroup(Group $group): bool
    {
        ProjectConfig::remove(self::CONFIG_KEY.'.'.$group->uid, "Delete Addi group “{$group->handle}”");

        // Directly as well as from the handler: project config can coalesce an add and a remove in
        // one request into nothing, and fire no handler at all (family gotcha).
        $this->deleteMemberships((string) $group->uid);
        $this->memo = null;

        return true;
    }

    public function handleChanged(ConfigEvent $event): void
    {
        $this->memo = null;
        app(Ads::class)->resetMemo();
    }

    public function handleDeleted(ConfigEvent $event): void
    {
        $this->deleteMemberships((string) ($event->tokenMatches[0] ?? ''));
        $this->memo = null;
        app(Ads::class)->resetMemo();
    }

    private function deleteMemberships(string $uid): void
    {
        if ($uid !== '') {
            DB::table(Tables::GROUP_ADS)->where('groupUid', $uid)->delete();
        }
    }

    /** @param array<array-key, mixed> $config */
    private function fromConfig(string $uid, array $config): Group
    {
        $group = new Group;
        $group->uid = $uid;
        $group->name = (string) ($config['name'] ?? '');
        $group->handle = (string) ($config['handle'] ?? '');
        $group->mode = (string) ($config['mode'] ?? Group::MODE_RANDOM);
        $group->count = max(1, (int) ($config['count'] ?? 3));
        $group->interval = max(2, (int) ($config['interval'] ?? 8));

        return $group;
    }

    /**
     * Puts a group in this request's memo without writing project config — for tests, which must
     * not race other agents for the shared harness's config lock.
     */
    public function remember(Group $group): void
    {
        $this->getAllGroups();
        $this->memo = array_values(array_filter($this->memo ?? [], static fn (Group $g) => $g->uid !== $group->uid));
        $this->memo[] = $group;
    }

    public function reset(): void
    {
        $this->memo = null;
    }
}
