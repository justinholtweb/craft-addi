<?php

declare(strict_types=1);

namespace justinholtweb\addi\commerce;

use craft\commerce\elements\db\PurchasableQuery;
use craft\helpers\Db;

/**
 * @method AdPackage[]|array all($db = null)
 * @method AdPackage|array|null one($db = null)
 */
class AdPackageQuery extends PurchasableQuery
{
    public mixed $groupUid = null;

    public function groupUid(mixed $value): static
    {
        $this->groupUid = $value;

        return $this;
    }

    protected function beforePrepare(): bool
    {
        $this->joinElementTable('addi_packages');

        $this->query->select([
            'addi_packages.groupUid',
            'addi_packages.groupWeight',
            'addi_packages.maxImpressions',
            'addi_packages.maxClicks',
            'addi_packages.durationDays',
            'addi_packages.creativeWidth',
            'addi_packages.creativeHeight',
            'addi_packages.autoApprove',
        ]);

        if ($this->groupUid !== null) {
            $this->subQuery->andWhere(Db::parseParam('addi_packages.groupUid', $this->groupUid));
        }

        return parent::beforePrepare();
    }
}
