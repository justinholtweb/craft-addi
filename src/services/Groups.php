<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\events\ConfigEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\records\Table;

/**
 * Groups, in project config at `addi.groups.<uid>`.
 *
 * There is no mirrored table: nothing has a foreign key to a group except membership rows, which
 * key on the uid and are swept when the group goes.
 */
class Groups extends Component
{
    public const CONFIG_KEY = 'addi.groups';

    /** @var Group[]|null */
    private ?array $memo = null;

    /** @return Group[] Sorted by name. */
    public function getAllGroups(): array
    {
        if ($this->memo === null) {
            $this->memo = [];

            foreach ((array)Craft::$app->getProjectConfig()->get(self::CONFIG_KEY) as $uid => $config) {
                if (!is_array($config)) {
                    continue;
                }

                $this->memo[] = $this->fromConfig((string)$uid, $config);
            }

            usort($this->memo, static fn(Group $a, Group $b) => strcasecmp($a->name, $b->name));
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
        if ($runValidation && !$group->validate()) {
            return false;
        }

        $group->uid ??= StringHelper::UUID();

        Craft::$app->getProjectConfig()->set(self::CONFIG_KEY . '.' . $group->uid, $group->getConfig(), "Save Addi group “{$group->handle}”");
        $this->memo = null;

        return true;
    }

    public function deleteGroup(Group $group): bool
    {
        Craft::$app->getProjectConfig()->remove(self::CONFIG_KEY . '.' . $group->uid, "Delete Addi group “{$group->handle}”");

        // Directly as well as from the handler: project config coalesces an add and a remove in
        // one request into nothing, and fires no handler at all (family gotcha).
        $this->deleteMemberships((string)$group->uid);
        $this->memo = null;

        return true;
    }

    public function handleChanged(ConfigEvent $event): void
    {
        $this->memo = null;
    }

    public function handleDeleted(ConfigEvent $event): void
    {
        $this->deleteMemberships((string)$event->tokenMatches[0]);
        $this->memo = null;
    }

    private function deleteMemberships(string $uid): void
    {
        if ($uid !== '') {
            Db::delete(Table::GROUP_ADS, ['groupUid' => $uid]);
        }
    }

    /** @param array<string, mixed> $config */
    private function fromConfig(string $uid, array $config): Group
    {
        $group = new Group();
        $group->uid = $uid;
        $group->name = (string)($config['name'] ?? '');
        $group->handle = (string)($config['handle'] ?? '');
        $group->mode = (string)($config['mode'] ?? Group::MODE_RANDOM);
        $group->count = max(1, (int)($config['count'] ?? 3));
        $group->interval = max(2, (int)($config['interval'] ?? 8));

        return $group;
    }

    public function reset(): void
    {
        $this->memo = null;
    }
}
