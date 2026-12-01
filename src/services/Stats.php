<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateInterval;
use DateTime;
use DateTimeZone;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;
use Throwable;
use yii\db\Expression;

/**
 * The ledger: day buckets, running totals, caps and the reports built on them.
 *
 * Writing is two upserts and one conditional update, and no reads: the bucket for
 * (ad, site, placement, day) and the ad's running total each gain one through an `Expression`, so
 * concurrent hits never overwrite each other. A read-modify-write would lose impressions under
 * exactly the load an ad server lives under.
 *
 * Day buckets use the *site's* local date — "today" is a question about where the person reading
 * the report is standing — and that conversion happens here and nowhere else.
 */
class Stats extends Component
{
    public const KIND_IMPRESSION = 'impressions';
    public const KIND_CLICK = 'clicks';

    /**
     * Adds to an ad's counters. Fails quiet: a counter is never worth an error on somebody's page.
     */
    public function record(int $adId, int $siteId, string $placementUid, string $kind, int $amount = 1): bool
    {
        if (!in_array($kind, [self::KIND_IMPRESSION, self::KIND_CLICK], true) || $amount < 1) {
            return false;
        }

        $totalColumn = $kind === self::KIND_IMPRESSION ? 'totalImpressions' : 'totalClicks';

        try {
            Db::upsert(Table::STATS, [
                'adId' => $adId,
                'siteId' => $siteId,
                'placementUid' => $placementUid,
                'date' => $this->today(),
                $kind => $amount,
            ], [
                $kind => new Expression("[[$kind]] + :addiAmount", [':addiAmount' => $amount]),
            ], [], false);

            $updated = Db::update(Table::ADS, [
                $totalColumn => new Expression("[[$totalColumn]] + :addiTotal", [':addiTotal' => $amount]),
            ], ['id' => $adId], [], false);

            if ($updated > 0) {
                $this->markExhaustedIfCapped($adId);
            }

            return true;
        } catch (Throwable $e) {
            Craft::warning("Could not record $kind for ad $adId: " . $e->getMessage(), Plugin::LOG_CATEGORY);

            return false;
        }
    }

    /**
     * Flags an ad whose booked caps have been met, in one statement.
     *
     * Done in SQL against the columns just incremented, so two concurrent hits cannot both read
     * "one left" and serve two. The flag is what the live status and the delivery endpoint read.
     */
    public function markExhaustedIfCapped(int $adId): void
    {
        $affected = Db::update(Table::ADS, ['exhausted' => true], [
            'and',
            ['id' => $adId, 'exhausted' => false],
            ['or',
                ['and', ['not', ['maxImpressions' => null]], '[[totalImpressions]] >= [[maxImpressions]]'],
                ['and', ['not', ['maxClicks' => null]], '[[totalClicks]] >= [[maxClicks]]'],
            ],
        ], [], false);

        if ($affected > 0) {
            Craft::info("Ad $adId reached its booked cap.", Plugin::LOG_CATEGORY);

            try {
                Craft::$app->getElements()->invalidateCachesForElementType(Ad::class);
            } catch (Throwable) {
            }
        }
    }

    public function capsReached(Ad $ad): bool
    {
        return ($ad->maxImpressions !== null && $ad->totalImpressions >= $ad->maxImpressions)
            || ($ad->maxClicks !== null && $ad->totalClicks >= $ad->maxClicks);
    }

    /** The site's local date, as the bucket key. */
    public function today(?DateTime $now = null): string
    {
        $now = $now ? clone $now : new DateTime('now', new DateTimeZone('UTC'));
        $now->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()));

        return $now->format('Y-m-d');
    }

    /** The longest span one report may cover, whatever the edition. */
    public const MAX_SPAN_DAYS = 366;

    /**
     * A date range clamped to what this edition may report on.
     *
     * Clamped at both ends for every caller (CP reports, exports, the advertiser page): `to` never
     * passes today, `from` never reaches further back than the edition allows, and no span is longer
     * than {@see MAX_SPAN_DAYS} — so neither a far-future `to` nor a decade-wide range can get
     * round the Lite window or turn one request into a scan of the whole ledger.
     *
     * @return array{0: string, 1: string} Inclusive `Y-m-d` bounds.
     */
    public function range(?string $from, ?string $to, ?int $maxDays = null): array
    {
        $today = $this->today();
        $to = min($this->validDate($to) ?? $today, $today);
        $from = min($this->validDate($from) ?? (new DateTime($to))->sub(new DateInterval('P29D'))->format('Y-m-d'), $today);

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $span = min($maxDays ?? self::MAX_SPAN_DAYS, self::MAX_SPAN_DAYS);
        $spanFloor = (new DateTime($to))->sub(new DateInterval('P' . ($span - 1) . 'D'))->format('Y-m-d');
        $from = max($from, $spanFloor);

        if ($maxDays !== null) {
            $floor = (new DateTime($today))->sub(new DateInterval('P' . ($maxDays - 1) . 'D'))->format('Y-m-d');
            $from = max($from, $floor);
            $to = max($to, $from);
        }

        return [$from, $to];
    }

    private function validDate(?string $value): ?string
    {
        if ($value === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = DateTime::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * @param int[]|null $adIds
     * @return array{impressions: int, clicks: int}
     */
    public function totals(string $from, string $to, ?array $adIds = null, ?string $placementUid = null): array
    {
        $query = (new Query())
            ->select(['impressions' => 'SUM([[impressions]])', 'clicks' => 'SUM([[clicks]])'])
            ->from(Table::STATS)
            ->where(['between', 'date', $from, $to]);

        if ($adIds !== null) {
            $query->andWhere(['adId' => $adIds ?: [0]]);
        }

        if ($placementUid !== null) {
            $query->andWhere(['placementUid' => $placementUid]);
        }

        $row = $query->one() ?: [];

        return ['impressions' => (int)($row['impressions'] ?? 0), 'clicks' => (int)($row['clicks'] ?? 0)];
    }

    /**
     * One row per day in the range, zero-filled, so a chart has no gaps that read as missing data.
     *
     * @param int[]|null $adIds
     * @return array<int, array{date: string, impressions: int, clicks: int}>
     */
    public function daily(string $from, string $to, ?array $adIds = null): array
    {
        $query = (new Query())
            ->select(['date', 'impressions' => 'SUM([[impressions]])', 'clicks' => 'SUM([[clicks]])'])
            ->from(Table::STATS)
            ->where(['between', 'date', $from, $to])
            ->groupBy(['date']);

        if ($adIds !== null) {
            $query->andWhere(['adId' => $adIds ?: [0]]);
        }

        $rows = [];

        foreach ($query->all() as $row) {
            $rows[substr((string)$row['date'], 0, 10)] = $row;
        }

        $series = [];
        $day = new DateTime($from);
        $end = new DateTime($to);

        while ($day <= $end) {
            $key = $day->format('Y-m-d');
            $series[] = [
                'date' => $key,
                'impressions' => (int)($rows[$key]['impressions'] ?? 0),
                'clicks' => (int)($rows[$key]['clicks'] ?? 0),
            ];
            $day->add(new DateInterval('P1D'));
        }

        return $series;
    }

    /**
     * Per-ad totals in the range, busiest first.
     *
     * @param int[]|null $adIds
     * @return array<int, array{adId: int, impressions: int, clicks: int, ctr: float}>
     */
    public function byAd(string $from, string $to, ?array $adIds = null): array
    {
        $query = (new Query())
            ->select(['adId', 'impressions' => 'SUM([[impressions]])', 'clicks' => 'SUM([[clicks]])'])
            ->from(Table::STATS)
            ->where(['between', 'date', $from, $to])
            ->groupBy(['adId'])
            ->orderBy(['impressions' => SORT_DESC]);

        if ($adIds !== null) {
            $query->andWhere(['adId' => $adIds ?: [0]]);
        }

        return array_map(fn(array $row) => [
            'adId' => (int)$row['adId'],
            'impressions' => (int)$row['impressions'],
            'clicks' => (int)$row['clicks'],
            'ctr' => $this->ctr((int)$row['clicks'], (int)$row['impressions']),
        ], $query->all());
    }

    /**
     * Per-placement totals in the range (Pro report).
     *
     * @param int[]|null $adIds
     * @return array<int, array{placementUid: string, impressions: int, clicks: int, ctr: float}>
     */
    public function byPlacement(string $from, string $to, ?array $adIds = null): array
    {
        $query = (new Query())
            ->select(['placementUid', 'impressions' => 'SUM([[impressions]])', 'clicks' => 'SUM([[clicks]])'])
            ->from(Table::STATS)
            ->where(['between', 'date', $from, $to])
            ->groupBy(['placementUid'])
            ->orderBy(['impressions' => SORT_DESC]);

        if ($adIds !== null) {
            $query->andWhere(['adId' => $adIds ?: [0]]);
        }

        return array_map(fn(array $row) => [
            'placementUid' => (string)$row['placementUid'],
            'impressions' => (int)$row['impressions'],
            'clicks' => (int)$row['clicks'],
            'ctr' => $this->ctr((int)$row['clicks'], (int)$row['impressions']),
        ], $query->all());
    }

    /** Click-through rate as a percentage. Always a float — `/` hands back an int when exact. */
    public function ctr(int $clicks, int $impressions): float
    {
        return $impressions > 0 ? (float)round($clicks / $impressions * 100, 2) : 0.0;
    }

    /**
     * A split test's result: each variant's rate, and whether the leader's lead is more than noise.
     *
     * A two-proportion z-test of the leader against each other variant. |z| ≥ 1.96 is 95%
     * confidence. It is a guide, not a verdict: it assumes independent impressions, which repeated
     * views from one visitor are not, so the report says "likely" rather than "proven".
     *
     * @param int[] $adIds
     * @return array{variants: array<int, array{adId: int, impressions: int, clicks: int, ctr: float, z: float|null, significant: bool}>, leaderId: int|null, enough: bool}
     */
    public function splitTest(array $adIds, string $from, string $to): array
    {
        $rows = [];

        foreach ($adIds as $id) {
            $rows[$id] = ['adId' => $id, 'impressions' => 0, 'clicks' => 0, 'ctr' => 0.0, 'z' => null, 'significant' => false];
        }

        foreach ($this->byAd($from, $to, $adIds) as $row) {
            $rows[$row['adId']] = array_merge($rows[$row['adId']], $row);
        }

        $leaderId = null;
        $best = -1.0;

        foreach ($rows as $id => $row) {
            $rate = $row['impressions'] > 0 ? $row['clicks'] / $row['impressions'] : 0.0;

            if ($row['impressions'] > 0 && $rate > $best) {
                $best = $rate;
                $leaderId = $id;
            }
        }

        $enough = true;

        foreach ($rows as $id => $row) {
            if ($row['impressions'] < 100) {
                $enough = false;
            }

            if ($leaderId === null || $id === $leaderId) {
                continue;
            }

            $z = self::zScore($rows[$leaderId]['clicks'], $rows[$leaderId]['impressions'], $row['clicks'], $row['impressions']);
            $rows[$id]['z'] = $z;
            $rows[$id]['significant'] = $z !== null && abs($z) >= 1.96;
        }

        return ['variants' => array_values($rows), 'leaderId' => $leaderId, 'enough' => $enough];
    }

    public static function zScore(int $clicksA, int $viewsA, int $clicksB, int $viewsB): ?float
    {
        if ($viewsA === 0 || $viewsB === 0) {
            return null;
        }

        $pA = $clicksA / $viewsA;
        $pB = $clicksB / $viewsB;
        $pooled = ($clicksA + $clicksB) / ($viewsA + $viewsB);
        $se = sqrt($pooled * (1 - $pooled) * (1 / $viewsA + 1 / $viewsB));

        return $se > 0 ? (float)round(($pA - $pB) / $se, 3) : null;
    }

    /**
     * Rebuilds every ad's running totals and `exhausted` flag from the buckets.
     *
     * For after a restore, a hand-edited table or a prune: the totals are a cache of the buckets,
     * and this is how the cache is rebuilt.
     */
    public function recount(): int
    {
        $sums = (new Query())
            ->select(['adId', 'impressions' => 'SUM([[impressions]])', 'clicks' => 'SUM([[clicks]])'])
            ->from(Table::STATS)
            ->groupBy(['adId'])
            ->indexBy('adId')
            ->all();

        $ids = (new Query())->select(['id'])->from(Table::ADS)->column();

        foreach ($ids as $id) {
            Db::update(Table::ADS, [
                'totalImpressions' => (int)($sums[$id]['impressions'] ?? 0),
                'totalClicks' => (int)($sums[$id]['clicks'] ?? 0),
                'exhausted' => false,
            ], ['id' => $id], [], false);
            $this->markExhaustedIfCapped((int)$id);
        }

        return count($ids);
    }

    /**
     * Drops day buckets older than the retention setting. Totals are left alone — they are the
     * lifetime figure, and caps are measured against them.
     */
    public function prune(?int $days = null): int
    {
        $days ??= Plugin::getInstance()->getSettings()->retentionDays;

        if ($days <= 0) {
            return 0;
        }

        $cutoff = (new DateTime($this->today()))->sub(new DateInterval('P' . $days . 'D'))->format('Y-m-d');

        return Db::delete(Table::STATS, ['<', 'date', $cutoff]);
    }

    /**
     * CSV rows for a range: one per ad, placement and day.
     *
     * @param int[]|null $adIds
     * @return array<int, array<int, string|int>>
     */
    public function csvRows(string $from, string $to, ?array $adIds = null): array
    {
        $query = (new Query())
            ->select(['s.date', 's.adId', 's.siteId', 's.placementUid', 's.impressions', 's.clicks', 'a.handle'])
            ->from(['s' => Table::STATS])
            ->innerJoin(['a' => Table::ADS], '[[a.id]] = [[s.adId]]')
            ->where(['between', 's.date', $from, $to])
            ->orderBy(['s.date' => SORT_ASC, 's.adId' => SORT_ASC]);

        if ($adIds !== null) {
            $query->andWhere(['s.adId' => $adIds ?: [0]]);
        }

        $placements = Plugin::getInstance()->placements;
        $sites = Craft::$app->getSites();
        $rows = [['date', 'ad', 'site', 'placement', 'impressions', 'clicks', 'ctr']];

        foreach ($query->all() as $row) {
            $rows[] = [
                substr((string)$row['date'], 0, 10),
                (string)$row['handle'],
                (string)($sites->getSiteById((int)$row['siteId'])?->handle ?? $row['siteId']),
                $row['placementUid'] !== '' ? ($placements->getPlacementByUid((string)$row['placementUid'])?->handle ?? $row['placementUid']) : '',
                (int)$row['impressions'],
                (int)$row['clicks'],
                number_format($this->ctr((int)$row['clicks'], (int)$row['impressions']), 2, '.', ''),
            ];
        }

        return $rows;
    }

    /** @param Group[] $groups */
    public function groupAdIds(array $groups): array
    {
        $uids = array_map(static fn(Group $g) => $g->uid, $groups);

        return array_map('intval', (new Query())->select(['adId'])->distinct()->from(Table::GROUP_ADS)->where(['groupUid' => $uids ?: ['']])->column());
    }
}
