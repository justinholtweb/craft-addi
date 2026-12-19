<?php

declare(strict_types=1);

use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Helpers\HtmlSplicer;
use JustinHoltWeb\Addi\Http\Controllers\Cp\ReportsController;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Services\Amp;
use JustinHoltWeb\Addi\Services\Geo;
use JustinHoltWeb\Addi\Services\Injector;
use JustinHoltWeb\Addi\Services\Matcher;
use JustinHoltWeb\Addi\Services\Reports;
use JustinHoltWeb\Addi\Services\Rotation;
use JustinHoltWeb\Addi\Services\Stats;
use Symfony\Component\HttpFoundation\Response;

it('orders by weight, deterministically for a given random source', function () {
    $rotation = new Rotation;
    $candidates = [['id' => 'a', 'weight' => 1], ['id' => 'b', 'weight' => 3], ['id' => 'z', 'weight' => 0]];

    $first = $rotation->order($candidates, Group::MODE_RANDOM, fn () => 0.9);
    expect(array_column($first, 'id'))->toBe(['b', 'a', 'z']);

    $first = $rotation->order($candidates, Group::MODE_RANDOM, fn () => 0.1);
    expect($first[0]['id'])->toBe('a')
        ->and(array_column($rotation->order($candidates, Group::MODE_ORDERED), 'id'))->toBe(['a', 'b', 'z']);
});

it('counts slots per mode and downgrades Pro modes', function () {
    $group = new Group;
    $group->mode = Group::MODE_GRID;
    $group->count = 3;

    expect(new Rotation()->slotCount($group, true))->toBe(3)
        ->and(new Rotation()->slotCount($group, false))->toBe(1)
        ->and($group->effectiveMode(false))->toBe(Group::MODE_RANDOM)
        ->and(new Rotation()->slotCount(null, true))->toBe(1);
});

it('draws the edition boundary in one place', function () {
    foreach (['allowsNetworkAdTypes', 'allowsAdvancedGroupModes', 'allowsSticky', 'allowsAdvancedTargeting', 'allowsCampaigns', 'allowsServerDelivery', 'allowsLazyLoading', 'allowsAdblockFallback', 'allowsFullReports', 'allowsGeoDatabase', 'allowsEmailReports', 'allowsAmp', 'allowsRefresh', 'allowsOverlays', 'allowsCommerce'] as $method) {
        expect(Edition::$method(true))->toBeTrue($method)->and(Edition::$method(false))->toBeFalse($method);
    }

    expect(Edition::reportDays(false))->toBe(30)->and(Edition::reportDays(true))->toBeNull();
});

it('finds containers and paragraphs without touching other bytes', function () {
    $html = '<html><head><title>x</title></head><body><main class="a b"><p>1</p><script>"</p>"</script><div><p>2</p></div><p>3</p></main></body></html>';

    [$start, $end] = HtmlSplicer::findContainer($html, 'main');
    $ends = HtmlSplicer::paragraphEnds($html, $start, $end);

    expect($ends)->toHaveCount(3)
        ->and(HtmlSplicer::findContainer($html, '.b'))->toBe([$start, $end])
        ->and(HtmlSplicer::findContainer($html, '#missing'))->toBeNull()
        ->and(HtmlSplicer::openTagPattern('div > p'))->toBeNull()
        ->and(HtmlSplicer::insertAt($html, $ends[0], 'X'))->toContain('<p>1</p>X<script>')
        ->and(HtmlSplicer::beforeBodyEnd('<body><pre></body></pre></body>', 'R'))->toBe('<body><pre></body></pre>R</body>')
        ->and(HtmlSplicer::beforeHeadEnd('<head></head>', 'H'))->toBe('<head>H</head>');
});

it('matches URIs and query strings', function () {
    $matcher = new Matcher;

    expect($matcher->uriMatches('blog/post', 'Blog/*'))->toBeTrue()
        ->and($matcher->uriMatches('blog', 'blog/*'))->toBeFalse()
        ->and($matcher->uriMatches('', '/'))->toBeTrue()
        ->and($matcher->uriMatches('about', ''))->toBeFalse()
        ->and($matcher->queryMatches(['utm_source=news'], ['utm_source' => 'news']))->toBeTrue()
        ->and($matcher->queryMatches(['ref'], ['ref' => '']))->toBeTrue()
        ->and($matcher->queryMatches(['ref=a'], ['ref' => 'b']))->toBeFalse();
});

it('reads country and region from a MaxMind record', function () {
    expect(Geo::parseRecord(['country' => ['iso_code' => 'US'], 'subdivisions' => [['iso_code' => 'CA']]]))
        ->toBe(['country' => 'US', 'region' => 'US-CA'])
        ->and(Geo::parseRecord(['registered_country' => ['iso_code' => 'DE']]))->toBe(['country' => 'DE', 'region' => null])
        ->and(Geo::parseRecord(['country' => ['iso_code' => 'usa']]))->toBe(['country' => null, 'region' => null])
        ->and(Geo::parseRecord(['country' => ['iso_code' => 'GB'], 'subdivisions' => [['iso_code' => '<x>']]]))->toBe(['country' => 'GB', 'region' => null]);
});

it('works out the last full report period', function () {
    expect(Reports::lastFullPeriod('weekly', '2026-12-16'))->toBe(['2026-12-07', '2026-12-13'])
        ->and(Reports::lastFullPeriod('weekly', '2026-12-13'))->toBe(['2026-11-30', '2026-12-06'])
        ->and(Reports::lastFullPeriod('weekly', '2026-12-14'))->toBe(['2026-12-07', '2026-12-13'])
        ->and(Reports::lastFullPeriod('monthly', '2026-03-01'))->toBe(['2026-02-01', '2026-02-28'])
        ->and(Reports::lastFullPeriod('monthly', '2026-01-15'))->toBe(['2025-12-01', '2025-12-31']);
});

it('scores a split test', function () {
    $result = Stats::splitTestResult([
        1 => ['adId' => 1, 'impressions' => 1000, 'clicks' => 50, 'ctr' => 5.0, 'z' => null, 'significant' => false],
        2 => ['adId' => 2, 'impressions' => 1000, 'clicks' => 20, 'ctr' => 2.0, 'z' => null, 'significant' => false],
        3 => ['adId' => 3, 'impressions' => 50, 'clicks' => 2, 'ctr' => 4.0, 'z' => null, 'significant' => false],
    ]);

    expect($result['leaderId'])->toBe(1)
        ->and($result['enough'])->toBeFalse()
        ->and($result['variants'][1]['significant'])->toBeTrue()
        ->and($result['variants'][2]['significant'])->toBeFalse()
        ->and(Stats::zScore(0, 0, 1, 1))->toBeNull();
});

it('reads the CSP nonce the way a browser falls back', function () {
    $injector = new Injector;
    $response = new Response('', 200, ['Content-Security-Policy' => "default-src 'nonce-def'; script-src 'self' 'nonce-abc123'"]);

    expect($injector->cspNonce($response, 'script'))->toBe('abc123')
        ->and($injector->cspNonce($response, 'style'))->toBe('def')
        ->and($injector->cspNonce(new Response('', 200, ['Content-Security-Policy' => "script-src 'self'; default-src 'nonce-x'"])))->toBeNull()
        ->and($injector->needsRuntime('<div data-addi-slot="{}"></div>'))->toBeTrue()
        ->and($injector->needsRuntime('<div data-addi-slot="{}"></div><script data-addi-runtime></script>'))->toBeFalse();
});

it('recognises AMP documents', function () {
    expect(Amp::isAmpDocument('<!doctype html><html amp lang="en">'))->toBeTrue()
        ->and(Amp::isAmpDocument('<html ⚡>'))->toBeTrue()
        ->and(Amp::isAmpDocument('<html lang="en" class="amped">'))->toBeFalse();
});

it('only accepts web links an attribute cannot be broken out of', function () {
    expect(Ad::isSafeUrl('https://example.com/a?b=c'))->toBeTrue()
        ->and(Ad::isSafeUrl('/about'))->toBeTrue()
        ->and(Ad::isSafeUrl('//evil.example'))->toBeFalse()
        ->and(Ad::isSafeUrl('javascript:alert(1)'))->toBeFalse()
        ->and(Ad::isSafeUrl('https://x.com/"onmouseover=alert(1)'))->toBeFalse()
        ->and(Ad::isSafeUrl('https://x.com/ a'))->toBeFalse()
        ->and(Ad::isSafeUrl('data:text/html,x'))->toBeFalse();
});

it('neutralises spreadsheet formulas in exports', function () {
    expect(ReportsController::csvSafe('=SUM(A1)'))->toBe("'=SUM(A1)")
        ->and(ReportsController::csvSafe('house'))->toBe('house')
        ->and(ReportsController::csvSafe(5))->toBe(5);
});
