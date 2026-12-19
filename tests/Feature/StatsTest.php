<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Stats;

it('upserts one bucket per ad, site, placement and day', function () {
    $ad = $this->htmlAd('counted');
    $stats = app(Stats::class);

    $stats->record((int) $ad->id, $this->siteId(), '', Stats::KIND_IMPRESSION);
    $stats->record((int) $ad->id, $this->siteId(), '', Stats::KIND_IMPRESSION);
    $stats->record((int) $ad->id, $this->siteId(), '', Stats::KIND_CLICK);

    $rows = DB::table(Tables::STATS)->where('adId', $ad->id)->get();
    $total = DB::table(Tables::ADS)->where('id', $ad->id)->first();

    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->impressions)->toBe(2)
        ->and((int) $rows[0]->clicks)->toBe(1)
        ->and((int) $total->totalImpressions)->toBe(2)
        ->and((int) $total->totalClicks)->toBe(1)
        ->and($stats->record((int) $ad->id, $this->siteId(), '', 'bogus'))->toBeFalse();
});

it('flags an ad exhausted in SQL when its booked cap is reached, and recounts', function () {
    $ad = $this->htmlAd('booked', ['maxImpressions' => 2]);
    $stats = app(Stats::class);

    $stats->record((int) $ad->id, $this->siteId(), '', Stats::KIND_IMPRESSION);
    expect(app(Ads::class)->getAdById((int) $ad->id)->exhausted)->toBeFalse();

    $stats->record((int) $ad->id, $this->siteId(), '', Stats::KIND_IMPRESSION);
    $after = app(Ads::class)->getAdById((int) $ad->id);
    expect($after->exhausted)->toBeTrue()->and($after->getStatus())->toBe('exhausted');

    // Raising the cap puts it back on.
    $after->maxImpressions = 10;
    Elements::saveElement($after);
    expect(app(Ads::class)->getAdById((int) $ad->id)->exhausted)->toBeFalse();

    DB::table(Tables::ADS)->where('id', $ad->id)->update(['totalImpressions' => 0]);
    $stats->recount();
    expect((int) DB::table(Tables::ADS)->where('id', $ad->id)->value('totalImpressions'))->toBe(2);
});

it('clamps report ranges at both ends', function () {
    $stats = app(Stats::class);

    expect($stats->range('2026-01-01', '2099-01-01', 30, '2026-12-19'))->toBe(['2026-11-20', '2026-12-19'])
        ->and($stats->range('2000-01-01', '2026-12-19', null, '2026-12-19'))->toBe(['2025-12-19', '2026-12-19'])
        ->and($stats->range('2026-12-10', '2026-12-01', null, '2026-12-19'))->toBe(['2026-12-01', '2026-12-10'])
        ->and($stats->range('nonsense', null, null, '2026-12-19'))->toBe(['2026-11-20', '2026-12-19']);
});

it('zero-fills the daily series and builds safe CSV rows', function () {
    $ad = $this->htmlAd('series');
    app(Stats::class)->record((int) $ad->id, $this->siteId(), '', Stats::KIND_IMPRESSION);
    $today = app(Stats::class)->today();
    $from = new DateTime($today)->sub(new DateInterval('P2D'))->format('Y-m-d');

    $daily = app(Stats::class)->daily($from, $today);
    expect($daily)->toHaveCount(3)
        ->and($daily[2]['impressions'])->toBe(1)
        ->and($daily[0]['impressions'])->toBe(0)
        ->and(app(Stats::class)->csvRows($from, $today))->toHaveCount(2);
});
