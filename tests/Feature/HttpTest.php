<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Injector;
use JustinHoltWeb\Addi\Services\Tokens;
use Symfony\Component\HttpFoundation\Response;

const ADDI_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 Chrome/131 Safari/537.36';

it('redirects a click to the ad’s stored URL, never the request’s, and counts it', function () {
    $ad = $this->htmlAd('clicky', ['url' => 'https://example.com/landing']);
    $token = app(Tokens::class)->click((int) $ad->id, $this->siteId());

    $this->withHeader('User-Agent', ADDI_UA)
        ->get('/actions/addi/link/follow?'.http_build_query([Tokens::PARAM => $token, 'redirect' => 'https://evil.example', 'url' => 'https://evil.example']))
        ->assertRedirect('https://example.com/landing')
        ->assertHeaderMissing('Set-Cookie');

    expect((int) DB::table(Tables::ADS)->where('id', $ad->id)->value('totalClicks'))->toBe(1);

    // An impression token is not a click: home page, nothing counted.
    $impression = app(Tokens::class)->impression((int) $ad->id, $this->siteId());
    $response = $this->withHeader('User-Agent', ADDI_UA)->get('/actions/addi/link/follow?'.Tokens::PARAM.'='.$impression);
    expect($response->headers->get('Location'))->not->toContain('example.com/landing')
        ->and((int) DB::table(Tables::ADS)->where('id', $ad->id)->value('totalClicks'))->toBe(1);
});

it('counts a beacon once, ignores robots, always answers 204 without a cookie', function () {
    $ad = $this->htmlAd('seen');
    $token = app(Tokens::class)->impression((int) $ad->id, $this->siteId());
    $url = '/actions/addi/signal/seen?'.Tokens::PARAM.'[]='.$token;

    $this->withHeader('User-Agent', ADDI_UA)->get($url)->assertNoContent()->assertHeaderMissing('Set-Cookie');
    $this->withHeader('User-Agent', ADDI_UA)->get($url)->assertNoContent();
    $this->withHeader('User-Agent', 'Googlebot/2.1')->get($url)->assertNoContent();
    $this->withHeader('User-Agent', ADDI_UA)->get('/actions/addi/signal/seen?'.Tokens::PARAM.'[]=forged')->assertNoContent();

    expect((int) DB::table(Tables::ADS)->where('id', $ad->id)->value('totalImpressions'))->toBe(1);
});

it('splices placements and the runtime into a page, once', function () {
    $group = $this->group('spliced', [$this->htmlAd('spliced-ad')]);
    $this->placement('after-first', $group, ['type' => Placement::TYPE_AFTER_PARAGRAPH, 'paragraph' => 1]);
    $this->placement('sticky', $group, ['type' => Placement::TYPE_STICKY]);

    $request = Request::create('https://localhost/blog/post');
    $response = new Response('<html><head></head><body><main><p>One</p><p>Two</p></main></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Content-Length' => '10']);
    app(Injector::class)->inject($request, $response);
    $html = (string) $response->getContent();

    expect($html)->toContain('<p>One</p><div class="addi-slot addi-slot--after-first"')
        ->and($html)->toContain('addi-sticky--bottom')
        ->and(substr_count($html, 'id="addi-config"'))->toBe(1)
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen($html));
});

it('leaves alone everything that is not a site page', function (string $url, array $headers, int $status, string $type, string $body) {
    $this->group('skip', [$this->htmlAd('skip-ad')]);
    $this->placement('skip-before', app(Groups::class)->getGroupByHandle('skip'), ['type' => Placement::TYPE_BEFORE_CONTENT]);

    $request = Request::create($url, 'GET', [], [], [], $headers);
    $response = new Response($body, $status, ['Content-Type' => $type] + (isset($headers['csp']) ? ['Content-Security-Policy' => $headers['csp']] : []));
    app(Injector::class)->inject($request, $response);

    expect($response->getContent())->toBe($body);
})->with([
    'CP' => ['https://localhost/admin/dashboard', [], 200, 'text/html', '<html><body><main></main></body></html>'],
    'action' => ['https://localhost/actions/addi/signal/seen', [], 200, 'text/html', '<html><body><main></main></body></html>'],
    'ajax' => ['https://localhost/page', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], 200, 'text/html', '<html><body><main></main></body></html>'],
    'error' => ['https://localhost/page', [], 404, 'text/html', '<html><body><main></main></body></html>'],
    'json' => ['https://localhost/page.json', [], 200, 'application/json', '{"body":"</body>"}'],
    'amp' => ['https://localhost/amp', [], 200, 'text/html', '<html amp><body><main></main></body></html>'],
    'sandbox' => ['https://localhost/frame', ['csp' => 'sandbox allow-scripts'], 200, 'text/html', '<html><body><main></main></body></html>'],
]);

it('keeps the CP screens behind their permissions', function () {
    $this->actingAs($this->admin())->get(cp_addi('addi/ads'))->assertOk();
    $this->actingAs($this->admin())->get(cp_addi('addi/groups'))->assertOk();
    $this->actingAs($this->admin())->get(cp_addi('addi/reports'))->assertOk();

    $viewer = $this->userWith([Plugin::PERMISSION_VIEW_ADS], 'viewer');
    $this->actingAs($viewer)->get(cp_addi('addi/groups'))->assertForbidden();
    $this->actingAs($viewer)->get(cp_addi('addi/reports'))->assertForbidden();
    $this->actingAs($viewer)->post(cp_addi('addi/ads'), ['title' => 'x'])->assertForbidden();

    $this->useEdition(Plugin::EDITION_LITE);
    $this->actingAs($this->admin())->get(cp_addi('addi/advertisers'))->assertForbidden();
});

function cp_addi(string $path): string
{
    return CraftCms\Cms\cp_url($path);
}
