<?php

declare(strict_types=1);

namespace justinholtweb\addi\elements\db;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use DateTime;
use DateTimeZone;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\records\Table;

/**
 * @method Ad[] all($db = null)
 * @method Ad|null one($db = null)
 * @method Ad|null nth(int $n, $db = null)
 */
class AdQuery extends ElementQuery
{
    /** Typed `mixed`: Craft assigns source criteria straight to the property (family gotcha). */
    public mixed $handle = null;
    public mixed $type = null;
    public mixed $advertiserId = null;

    /** A group uid (or list). Joins membership and orders by the group's own order. */
    public mixed $group = null;

    public function handle(mixed $value): static
    {
        $this->handle = $value;

        return $this;
    }

    public function type(mixed $value): static
    {
        $this->type = $value;

        return $this;
    }

    public function advertiserId(mixed $value): static
    {
        $this->advertiserId = $value;

        return $this;
    }

    public function group(mixed $value): static
    {
        $this->group = $value;

        return $this;
    }

    protected function beforePrepare(): bool
    {
        if (!parent::beforePrepare()) {
            return false;
        }

        $this->joinElementTable('addi_ads');

        $this->query->addSelect([
            'addi_ads.handle',
            'addi_ads.type',
            'addi_ads.url',
            'addi_ads.newWindow',
            'addi_ads.rel',
            'addi_ads.assetId',
            'addi_ads.altText',
            'addi_ads.width',
            'addi_ads.height',
            'addi_ads.html',
            'addi_ads.code',
            'addi_ads.settings as settingsJson',
            'addi_ads.targeting as targetingJson',
            'addi_ads.consent',
            'addi_ads.weight',
            'addi_ads.startDate',
            'addi_ads.endDate',
            'addi_ads.maxImpressions',
            'addi_ads.maxClicks',
            'addi_ads.exhausted',
            'addi_ads.advertiserId',
            'addi_ads.totalImpressions',
            'addi_ads.totalClicks',
            'addi_ads.notes',
            'addi_ads.packageId',
            'addi_ads.orderId',
            'addi_ads.lineItemId',
            'addi_ads.awaitingCreative',
            'addi_ads.approvedAt',
        ]);

        if ($this->handle !== null) {
            $this->subQuery->andWhere(Db::parseParam('addi_ads.handle', $this->handle));
        }

        if ($this->type !== null) {
            $this->subQuery->andWhere(Db::parseParam('addi_ads.type', $this->type));
        }

        if ($this->advertiserId !== null) {
            $this->subQuery->andWhere(Db::parseNumericParam('addi_ads.advertiserId', $this->advertiserId));
        }

        if ($this->group !== null && $this->group !== '' && $this->group !== []) {
            $uids = (array)$this->group;
            // Both halves of the element query get the join (see Odometer's notes on sub-query
            // ordering), so the group's order survives a limit.
            $this->innerJoin(['addi_group_ads' => Table::GROUP_ADS], '[[addi_group_ads.adId]] = [[elements.id]]');
            $this->subQuery->andWhere(['addi_group_ads.groupUid' => $uids]);
            $this->query->addSelect(['addi_group_ads.weight as groupWeight']);
        }

        return true;
    }

    /**
     * Status in SQL, from the denormalised dates and the `exhausted` flag.
     *
     * No start date means "already started", and no end date means "never ends" — so an ad nobody
     * scheduled is simply live.
     */
    protected function statusCondition(string $status): mixed
    {
        $now = Db::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));

        $enabled = ['elements.enabled' => true, 'elements_sites.enabled' => true];
        $started = ['or', ['addi_ads.startDate' => null], ['<=', 'addi_ads.startDate', $now]];
        $notEnded = ['or', ['addi_ads.endDate' => null], ['>', 'addi_ads.endDate', $now]];

        return match ($status) {
            Ad::STATUS_LIVE => ['and', $enabled, $started, $notEnded, ['addi_ads.exhausted' => false]],
            Ad::STATUS_PENDING => ['and', $enabled, ['>', 'addi_ads.startDate', $now]],
            Ad::STATUS_EXPIRED => ['and', $enabled, $started, ['<=', 'addi_ads.endDate', $now]],
            Ad::STATUS_EXHAUSTED => ['and', $enabled, $started, $notEnded, ['addi_ads.exhausted' => true]],
            default => parent::statusCondition($status),
        };
    }
}
