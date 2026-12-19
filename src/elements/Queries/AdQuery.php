<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Elements\Queries;

use Closure;
use CraftCms\Cms\Element\Enums\ElementQueryParamType;
use CraftCms\Cms\Element\Queries\Attributes\ElementQueryParam;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Support\Query;
use DateTime;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;
use Override;

/**
 * @extends ElementQuery<Ad>
 */
class AdQuery extends ElementQuery
{
    #[Override]
    protected string $table = Tables::ADS;

    public mixed $handle = null;

    public mixed $type = null;

    public mixed $advertiserId = null;

    /** A group uid (or list). Joins membership, so a group's ads carry their weight in it. */
    public mixed $group = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        parent::__construct(Ad::class, $config);

        $this->query->addSelect([
            'addi_ads.handle as handle',
            'addi_ads.type as type',
            'addi_ads.url as url',
            'addi_ads.newWindow as newWindow',
            'addi_ads.rel as rel',
            'addi_ads.assetId as assetId',
            'addi_ads.altText as altText',
            'addi_ads.width as width',
            'addi_ads.height as height',
            'addi_ads.html as html',
            'addi_ads.code as code',
            'addi_ads.settings as settingsJson',
            'addi_ads.targeting as targetingJson',
            'addi_ads.consent as consent',
            'addi_ads.weight as weight',
            'addi_ads.startDate as startDate',
            'addi_ads.endDate as endDate',
            'addi_ads.maxImpressions as maxImpressions',
            'addi_ads.maxClicks as maxClicks',
            'addi_ads.exhausted as exhausted',
            'addi_ads.advertiserId as advertiserId',
            'addi_ads.totalImpressions as totalImpressions',
            'addi_ads.totalClicks as totalClicks',
            'addi_ads.notes as notes',
            'addi_ads.packageId as packageId',
            'addi_ads.orderId as orderId',
            'addi_ads.lineItemId as lineItemId',
            'addi_ads.awaitingCreative as awaitingCreative',
        ]);

        $this->beforeQuery(static function (self $query) {
            if ($query->handle !== null) {
                $query->whereParam('addi_ads.handle', $query->handle);
            }

            if ($query->type !== null) {
                $query->whereParam('addi_ads.type', $query->type);
            }

            if ($query->advertiserId !== null) {
                $query->whereNumericParam('addi_ads.advertiserId', $query->advertiserId);
            }

            if ($query->group !== null && $query->group !== '' && $query->group !== []) {
                $query->join(Tables::GROUP_ADS.' as addi_group_ads', 'addi_group_ads.adId', '=', 'elements.id');
                $query->whereIn('addi_group_ads.groupUid', (array) $query->group);
                $query->query->addSelect('addi_group_ads.weight as groupWeight');
            }
        });
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the ads’ handles.')]
    public function handle(mixed $value): static
    {
        $this->handle = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results based on the ads’ types (image, html, code, adsense, gam).')]
    public function type(mixed $value): static
    {
        $this->type = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::IntOrInts, 'Narrows the query results based on the advertiser IDs.')]
    public function advertiserId(mixed $value): static
    {
        $this->advertiserId = $value;

        return $this;
    }

    #[ElementQueryParam(ElementQueryParamType::StringOrStrings, 'Narrows the query results to the members of a group, by group UID.')]
    public function group(mixed $value): static
    {
        $this->group = $value;

        return $this;
    }

    /**
     * Status in SQL, from the denormalised dates and the `exhausted` flag.
     *
     * No start date means "already started", and no end date means "never ends" — so an ad nobody
     * scheduled is simply live.
     */
    #[Override]
    protected function statusCondition(string $status): Closure
    {
        $now = (string) Query::prepareDateForDb(new DateTime('now', new DateTimeZone('UTC')));

        $enabled = fn (Builder $q) => $q->whereBool('elements.enabled', true)->whereBool('elements_sites.enabled', true);
        $started = fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('addi_ads.startDate')->orWhere('addi_ads.startDate', '<=', $now));
        $notEnded = fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('addi_ads.endDate')->orWhere('addi_ads.endDate', '>', $now));

        return match (strtolower($status)) {
            Ad::STATUS_LIVE => fn (Builder $q) => $notEnded($started($enabled($q)))->whereBool('addi_ads.exhausted', false),
            Ad::STATUS_PENDING => fn (Builder $q) => $enabled($q)->where('addi_ads.startDate', '>', $now),
            Ad::STATUS_EXPIRED => fn (Builder $q) => $started($enabled($q))->whereNotNull('addi_ads.endDate')->where('addi_ads.endDate', '<=', $now),
            Ad::STATUS_EXHAUSTED => fn (Builder $q) => $notEnded($started($enabled($q)))->whereBool('addi_ads.exhausted', true),
            default => parent::statusCondition($status),
        };
    }
}
