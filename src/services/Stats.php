<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\ElementCaches;
use CraftCms\Cms\Support\Facades\Sites;
use DateInterval;
use DateTime;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Plugin;
use Throwable;

/**
 * The ledger: day buckets, running totals, caps and the reports built on them.
 *
 * Writing is one upsert, one increment and one conditional update, and no reads: the bucket for
 * (ad, site, placement, day) and the ad's running total each gain one in SQL, so concurrent hits
 * never overwrite each other. A read-modify-write would lose impressions under exactly the load
 * an ad server lives under.
 *
 * Day buckets use the *system's* local date — "today" is a question about where the person
 * reading the report is standing — and that conversion happens here and nowhere else.
 */
class Stats
{
    public const string KIND_IMPRESSION = 'impressions';

    public const string KIND_CLICK = 'clicks';

    /** The longest span one report may cover, whatever the edition. */
    public const int MAX_SPAN_DAYS = 366;

    /**
     * Adds to an ad's counters. Fails quiet: a counter is never worth an error on somebody's page.
     */
    public function record(int $adId, int $siteId, string $placementUid, string $kind, int $amount = 1): bool
    {
        if (! in_array($kind, [self::KIND_IMPRESSION, self::KIND_CLICK], true) || $amount < 1) {
            return false;
        }

        $totalColumn = $kind === self::KIND_IMPRESSION ? 'totalImpressions' : 'totalClicks';
        $grammar = DB::getQueryGrammar();

        try {
            DB::table(Tables::STATS)->upsert(
                [[
                    'adId' => $adId,
                    'siteId' => $siteId,
                    'placementUid' => $placementUid,
                    'date' => $this->today(),
                    'impressions' => $kind === self::KIND_IMPRESSION ? $amount : 0,
                    'clicks' => $kind === self::KIND_CLICK ? $amount : 0,
                ]],
                ['adId', 'siteId', 'placementUid', 'date'],
                [$kind => DB::raw($grammar->wrap(Tables::STATS.'.'.$kind).' + '.(int) $amount)],
            );

            $updated = DB::table(Tables::ADS)->where('id', $adId)->increment($totalColumn, $amount);

            if ($updated > 0) {
                $this->markExhaustedIfCapped($adId);
            }

            return true;
        } catch (Throwable $e) {
            Log::warning("Addi could not record $kind for ad $adId: ".$e->getMessage());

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
        $affected = DB::table(Tables::ADS)
            ->where('id', $adId)
            ->whereBool('exhausted', false)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->whereNotNull('maxImpressions')->whereColumn('totalImpressions', '>=', 'maxImpressions'))
                ->orWhere(fn (Builder $q) => $q->whereNotNull('maxClicks')->whereColumn('totalClicks', '>=', 'maxClicks')))
            ->update(['exhausted' => true]);

        if ($affected > 0) {
            Log::info("Addi: ad $adId reached its booked cap.");

            try {
                ElementCaches::invalidateForElementType(Ad::class);
            } catch (Throwable) {
            }
        }
    }

    public function capsReached(Ad $ad): bool
    {
        return ($ad->maxImpressions !== null && $ad->totalImpressions >= $ad->maxImpressions)
            || ($ad->maxClicks !== null && $ad->totalClicks >= $ad->maxClicks);
    }

    /** The system's local date, as the bucket key. */
    public function today(?DateTime $now = null): string
    {
        $now = $now ? clone $now : new DateTime('now', new DateTimeZone('UTC'));
        $now->setTimezone(new DateTimeZone(Cms::systemTimezone()));

        return $now->format('Y-m-d');
    }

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
    public function range(?string $from, ?string $to, ?int $maxDays = null, ?string $today = null): array
    {
        $today ??= $this->today();
        $to = min($this->validDate($to) ?? $today, $today);
        $from = min($this->validDate($from) ?? new DateTime($to)->sub(new DateInterval('P29D'))->format('Y-m-d'), $today);

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $span = min($maxDays ?? self::MAX_SPAN_DAYS, self::MAX_SPAN_DAYS);
        $spanFloor = new DateTime($to)->sub(new DateInterval('P'.($span - 1).'D'))->format('Y-m-d');
        $from = max($from, $spanFloor);

        if ($maxDays !== null) {
            $floor = new DateTime($today)->sub(new DateInterval('P'.($maxDays - 1).'D'))->format('Y-m-d');
            $from = max($from, $floor);
            $to = max($to, $from);
        }

        return [$from, $to];
    }

    private function validDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = DateTime::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * @param  int[]|null  $adIds
     */
    private function ledger(string $from, string $to, ?array $adIds = null): Builder
    {
        return DB::table(Tables::STATS)
            ->whereBetween('date', [$from, $to])
            ->when($adIds !== null, fn (Builder $q) => $q->whereIn('adId', $adIds ?: [0]));
    }

    /**
     * @param  int[]|null  $adIds
     * @return array{impressions: int, clicks: int}
     */
    public function totals(string $from, string $to, ?array $adIds = null, ?string $placementUid = null): array
    {
        $row = $this->ledger($from, $to, $adIds)
            ->when($placementUid !== null, fn (Builder $q) => $q->where('placementUid', $placementUid))
            ->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks')
            ->first();

        return ['impressions' => (int) ($row->impressions ?? 0), 'clicks' => (int) ($row->clicks ?? 0)];
    }

    /**
     * One row per day in the range, zero-filled, so a chart has no gaps that read as missing data.
     *
     * @param  int[]|null  $adIds
     * @return array<int, array{date: string, impressions: int, clicks: int}>
     */
    public function daily(string $from, string $to, ?array $adIds = null): array
    {
        $rows = [];

        foreach ($this->ledger($from, $to, $adIds)->select('date')->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks')->groupBy('date')->get() as $row) {
            $rows[substr((string) $row->date, 0, 10)] = $row;
        }

        $series = [];
        $day = new DateTime($from);
        $end = new DateTime($to);

        while ($day <= $end) {
            $key = $day->format('Y-m-d');
            $series[] = [
                'date' => $key,
                'impressions' => (int) ($rows[$key]->impressions ?? 0),
                'clicks' => (int) ($rows[$key]->clicks ?? 0),
            ];
            $day->add(new DateInterval('P1D'));
        }

        return $series;
    }

    /**
     * Per-ad totals in the range, busiest first.
     *
     * @param  int[]|null  $adIds
     * @return array<int, array{adId: int, impressions: int, clicks: int, ctr: float}>
     */
    public function byAd(string $from, string $to, ?array $adIds = null): array
    {
        return $this->ledger($from, $to, $adIds)
            ->select('adId')->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks')
            ->groupBy('adId')
            ->orderByDesc('impressions')
            ->get()
            ->map(fn ($row) => [
                'adId' => (int) $row->adId,
                'impressions' => (int) $row->impressions,
                'clicks' => (int) $row->clicks,
                'ctr' => $this->ctr((int) $row->clicks, (int) $row->impressions),
            ])
            ->all();
    }

    /**
     * Per-placement totals in the range (Pro report).
     *
     * @param  int[]|null  $adIds
     * @return array<int, array{placementUid: string, impressions: int, clicks: int, ctr: float}>
     */
    public function byPlacement(string $from, string $to, ?array $adIds = null): array
    {
        return $this->ledger($from, $to, $adIds)
            ->select('placementUid')->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks')
            ->groupBy('placementUid')
            ->orderByDesc('impressions')
            ->get()
            ->map(fn ($row) => [
                'placementUid' => (string) $row->placementUid,
                'impressions' => (int) $row->impressions,
                'clicks' => (int) $row->clicks,
                'ctr' => $this->ctr((int) $row->clicks, (int) $row->impressions),
            ])
            ->all();
    }

    /** Click-through rate as a percentage. Always a float. */
    public function ctr(int $clicks, int $impressions): float
    {
        return $impressions > 0 ? (float) round($clicks / $impressions * 100, 2) : 0.0;
    }

    /**
     * A split test's result: each variant's rate, and whether the leader's lead is more than noise.
     *
     * A two-proportion z-test of the leader against each other variant. |z| ≥ 1.96 is 95%
     * confidence. It is a guide, not a verdict: it assumes independent impressions, which repeated
     * views from one visitor are not, so the report says "likely" rather than "proven".
     *
     * @param  int[]  $adIds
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

        return self::splitTestResult($rows);
    }

    /**
     * @param  array<int, array{adId: int, impressions: int, clicks: int, ctr: float, z: float|null, significant: bool}>  $rows
     * @return array{variants: array<int, array{adId: int, impressions: int, clicks: int, ctr: float, z: float|null, significant: bool}>, leaderId: int|null, enough: bool}
     */
    public static function splitTestResult(array $rows): array
    {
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

        return $se > 0 ? (float) round(($pA - $pB) / $se, 3) : null;
    }

    /**
     * Rebuilds every ad's running totals and `exhausted` flag from the buckets.
     *
     * For after a restore, a hand-edited table or a prune: the totals are a cache of the buckets,
     * and this is how the cache is rebuilt.
     */
    public function recount(): int
    {
        $sums = DB::table(Tables::STATS)
            ->select('adId')->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks')
            ->groupBy('adId')
            ->get()
            ->keyBy('adId');

        $ids = DB::table(Tables::ADS)->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($ids as $id) {
            DB::table(Tables::ADS)->where('id', $id)->update([
                'totalImpressions' => (int) ($sums[$id]->impressions ?? 0),
                'totalClicks' => (int) ($sums[$id]->clicks ?? 0),
                'exhausted' => false,
            ]);
            $this->markExhaustedIfCapped($id);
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

        $cutoff = new DateTime($this->today())->sub(new DateInterval('P'.$days.'D'))->format('Y-m-d');

        return DB::table(Tables::STATS)->where('date', '<', $cutoff)->delete();
    }

    /**
     * CSV rows for a range: one per ad, placement and day.
     *
     * @param  int[]|null  $adIds
     * @return array<int, array<int, string|int>>
     */
    public function csvRows(string $from, string $to, ?array $adIds = null): array
    {
        $query = DB::table(Tables::STATS.' as s')
            ->join(Tables::ADS.' as a', 'a.id', '=', 's.adId')
            ->select(['s.date', 's.adId', 's.siteId', 's.placementUid', 's.impressions', 's.clicks', 'a.handle'])
            ->whereBetween('s.date', [$from, $to])
            ->when($adIds !== null, fn (Builder $q) => $q->whereIn('s.adId', $adIds ?: [0]))
            ->orderBy('s.date')
            ->orderBy('s.adId');

        $placements = app(Placements::class);
        $rows = [['date', 'ad', 'site', 'placement', 'impressions', 'clicks', 'ctr']];

        foreach ($query->get() as $row) {
            $rows[] = [
                substr((string) $row->date, 0, 10),
                (string) $row->handle,
                (string) (Sites::getSiteById((int) $row->siteId)->handle ?? $row->siteId),
                $row->placementUid !== '' ? ($placements->getPlacementByUid((string) $row->placementUid)->handle ?? (string) $row->placementUid) : '',
                (int) $row->impressions,
                (int) $row->clicks,
                number_format($this->ctr((int) $row->clicks, (int) $row->impressions), 2, '.', ''),
            ];
        }

        return $rows;
    }

    /**
     * @param  Group[]  $groups
     * @return int[]
     */
    public function groupAdIds(array $groups): array
    {
        $uids = array_map(static fn (Group $g) => (string) $g->uid, $groups);

        return DB::table(Tables::GROUP_ADS)
            ->whereIn('groupUid', $uids ?: [''])
            ->distinct()
            ->pluck('adId')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
