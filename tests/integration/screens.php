<?php
/**
 * Addi screen checks — every control panel screen and the front end, over real HTTP.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/screens.php
 *
 * Compiling a template proves its syntax; only rendering one proves it works. Every CP screen is
 * fetched and must answer 200 with a marker on the page (so Craft's error template answering 200
 * still fails). Then a real site page is rendered with a real placement, to prove the injection:
 * the slot lands after paragraph 2, the runtime is added once and carries the page's CSP nonce,
 * and pages that are not pages — sandboxed frames, JSON — are left alone.
 *
 * Adapts to the installed edition; run it on both (`_edition.php lite|pro` switches).
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

require __DIR__ . '/_http.php';

use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\Plugin;

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Addi is not installed in this environment.\n";
    exit(1);
}

$isPro = $plugin->isPro();
$prefix = 'addiscr';
$elements = Craft::$app->getElements();
echo "Addi screen checks — edition {$plugin->edition}\n";

// Fixture -----------------------------------------------------------------------

foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $stale) {
    $elements->deleteElement($stale, true);
}

echo '  ' . sweepStaleConfig($prefix) . " stale fixture items\n";
$plugin->groups->reset();
$plugin->placements->reset();

$asset = craft\elements\Asset::find()->kind('image')->one();
$house = new Ad(['title' => 'Screen house ad', 'handle' => $prefix . '-house', 'type' => Ad::TYPE_HTML,
    'html' => '<p class="screen-house">House ad <a href="{url}">read more</a></p>', 'url' => 'https://example.com/house', 'enabled' => true, ]);
$elements->saveElement($house);
$image = new Ad(['title' => 'Screen image ad', 'handle' => $prefix . '-image', 'type' => Ad::TYPE_IMAGE, 'assetId' => $asset?->id,
    'url' => 'https://example.com/image', 'enabled' => true, ]);
$elements->saveElement($image);
$code = new Ad(['title' => 'Screen code ad', 'handle' => $prefix . '-code', 'type' => Ad::TYPE_CODE,
    'code' => '<div class="screen-code">code</div>', 'consent' => 'marketing', 'enabled' => true, ]);
$elements->saveElement($code);

$groupUid = craft\helpers\StringHelper::UUID();
$placementUid = craft\helpers\StringHelper::UUID();
$group = new Group(['uid' => $groupUid, 'name' => 'Screen group', 'handle' => $prefix . 'Group', 'mode' => Group::MODE_SPLIT]);
$placement = new Placement([
    'uid' => $placementUid,
    'name' => 'Screen in-article',
    'handle' => $prefix . 'InArticle',
    'type' => Placement::TYPE_AFTER_PARAGRAPH,
    'paragraph' => 2,
    'itemType' => Placement::ITEM_GROUP,
    'itemUid' => $groupUid,
    'selector' => '#addi-screen-content',
]);

withConfigLock(function() use ($plugin, $group, $placement) {
    // Validation off: the handle checks read the memo, and this is a known-good fixture.
    $plugin->groups->saveGroup($group, false);
    $plugin->placements->savePlacement($placement, false);

    return true;
});
persistConfig();
$plugin->ads->setGroupMembers($groupUid, [$house->id, $image->id], [$house->id => 10, $image->id => 10]);

$templates = Craft::getAlias('@templates');
$pageTemplate = $templates . '/addi-screen-check.twig';
file_put_contents($pageTemplate, <<<'TWIG'
{% if craft.app.request.getQueryParam('csp') == 'nonce' %}{% header "Content-Security-Policy: script-src 'self' 'nonce-scr3en'" %}{% endif %}
{% if craft.app.request.getQueryParam('csp') == 'sandbox' %}{% header "Content-Security-Policy: sandbox allow-scripts" %}{% endif %}
<!doctype html><html><head><title>Addi screen check</title></head><body>
<article id="addi-screen-content"><p>One</p><p>Two</p><p>Three</p></article>
<aside>{{ craft.addi.ad('addiscr-house') }}</aside>
</body></html>
TWIG);
$jsonTemplate = $templates . '/addi-screen-check.json.twig';
file_put_contents($jsonTemplate, '{"html": "<html><body><article id=\"addi-screen-content\"><p>1</p><p>2</p><p>3</p></article></body></html>"}');

$advertiser = null;

if ($isPro) {
    $advertiser = new justinholtweb\addi\models\Advertiser(['name' => $prefix . ' Advertiser']);
    $plugin->advertisers->saveAdvertiser($advertiser);
}

resetAdminPassword();
$client = client();
$csrf = login($client, getenv('ADDI_TEST_USER') ?: 'admin', getenv('ADDI_TEST_PASSWORD') ?: 'claudepassword');

if ($csrf === null) {
    echo "\nCould not sign in to the control panel.\n";
    exit(1);
}

// Control panel -------------------------------------------------------------------
section('Control panel');

$screens = [
    ['addi', 'New ad'],
    ['addi/ads', 'New ad'],
    ['addi/ads/new', 'Needs consent'],
    ['addi/ads/new?type=code', 'Needs consent'],
    ['addi/ads/' . $house->id, 'Screen house ad'],
    ['addi/ads/' . $image->id, 'Alt text'],
    ['addi/ads/' . $code->id, 'screen-code'],
    ['addi/groups', 'Screen group'],
    ['addi/groups/new', 'Rotation'],
    ['addi/groups/' . $groupUid, 'Screen image ad'],
    ['addi/placements', 'Screen in-article'],
    ['addi/placements/new', 'Content container'],
    ['addi/placements/' . $placementUid, 'addi-screen-content'],
    ['addi/reports', 'By ad'],
    ['addi/reports/ads/' . $house->id, 'Impressions per day'],
    ['settings/plugins/addi', 'ads.txt'],
];

if ($isPro) {
    $screens[] = ['addi/reports/groups/' . $groupUid, 'Versus the leader'];
    $screens[] = ['addi/advertisers', $prefix . ' Advertiser'];
    $screens[] = ['addi/advertisers/new', 'Email'];
    $screens[] = ['addi/advertisers/' . $advertiser->id, 'Report link'];
    $screens[] = ['addi/advertisers/' . $advertiser->id, 'Email reports'];
    $screens[] = ['addi/placements/new', 'Show a new ad every'];
    $screens[] = ['addi/placements/new', 'When the visitor is about to leave'];
    $screens[] = ['settings/plugins/addi', 'Geo database'];
    $screens[] = ['addi/packages', 'New package'];
    $screens[] = ['addi/packages/new', 'What the buyer gets'];
}

foreach ($screens as [$path, $marker]) {
    check($path, function() use ($client, $path, $marker) {
        [$code, $body] = fetch($client, 'admin/' . $path);

        if ($code !== 200) {
            preg_match('/<h1[^>]*>(.*?)<\/h1>/s', $body, $heading);

            return "HTTP $code" . (isset($heading[1]) ? ': ' . trim(strip_tags($heading[1])) : '');
        }

        return str_contains($body, $marker) ?: "200 but “{$marker}” is not on the page";
    });
}

check('the ads element index lists the fixture', function() use ($client, $csrf) {
    $response = $client->post('admin/actions/element-indexes/get-elements', [
        'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $csrf],
        'json' => ['elementType' => Ad::class, 'source' => '*', 'context' => 'index', 'viewState' => ['static' => false], 'criteria' => ['search' => 'Screen']],
    ]);

    return $response->getStatusCode() === 200 && str_contains((string)$response->getBody(), 'Screen house ad') ?: 'HTTP ' . $response->getStatusCode() . ' ' . substr((string)$response->getBody(), 0, 300);
});

foreach (['type:code', 'group:' . $groupUid] as $source) {
    check("the ads index source $source loads", function() use ($client, $csrf, $source) {
        $response = $client->post('admin/actions/element-indexes/get-elements', [
            'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $csrf],
            'json' => ['elementType' => Ad::class, 'source' => $source, 'context' => 'index', 'viewState' => ['static' => false]],
        ]);

        return $response->getStatusCode() === 200 ?: 'HTTP ' . $response->getStatusCode();
    });
}

if (!$isPro) {
    check('Pro screens are refused on Lite', function() use ($client, $groupUid) {
        [$a] = fetch($client, 'admin/addi/advertisers');
        [$b] = fetch($client, 'admin/addi/reports/groups/' . $groupUid);

        [$c] = fetch($client, 'admin/addi/packages');

        return $a === 403 && $b === 403 && $c === 403 ?: "advertisers $a, split $b, packages $c";
    });
}

check('no CP screen nests a form inside the page form', function() use ($client, $house, $placementUid) {
    foreach (['admin/addi/ads/' . $house->id, 'admin/addi/placements/' . $placementUid, 'admin/addi/groups/new'] as $path) {
        [, $body] = fetch($client, $path);
        preg_match('#<main.*</main>#s', $body, $main);

        if (substr_count($main[0] ?? '', 'name="action"') > 1) {
            return "$path has more than one action input";
        }
    }

    return true;
});

// Front end -----------------------------------------------------------------------
section('Front end');

[$status, $page] = fetch($client, 'addi-screen-check');

check('the test page renders', fn() => $status === 200 && str_contains($page, 'Addi screen check') ?: "HTTP $status");
check('the in-article placement lands after paragraph 2', fn() => preg_match('#<p>Two</p><div class="addi-slot addi-slot--addiscrInArticle"#', $page) === 1 ?: substr($page, (int)strpos($page, '<article'), 1200));
check('it carries both group members as inert candidates', function() use ($page) {
    preg_match('#<div class="addi-slot addi-slot--addiscrInArticle".*?</div>(?=<p>Three)#s', $page, $m);

    return substr_count($m[0] ?? '', 'data-addi-c=') === 2;
});
check('the template tag rendered its slot too', fn() => str_contains($page, 'House ad <a href="'));
check('the runtime is added exactly once, in the body', fn() => substr_count($page, 'addi.js') === 1 && strpos($page, 'addi.js') > strpos($page, '<body>'));
check('the runtime config is a JSON block, not an inline script', fn() => str_contains($page, '<script type="application/json" id="addi-config">'));
check('the page was not given a cookie by Addi', function() use ($client) {
    $anon = client(false);
    [, , $response] = fetch($anon, 'actions/addi/signal/seen');

    return $response->getHeader('Set-Cookie') === [] ?: implode('; ', $response->getHeader('Set-Cookie'));
});

[$status, $noncePage] = fetch($client, 'addi-screen-check?csp=nonce');
check('the runtime carries the page’s CSP nonce', fn() => preg_match('#<script src="[^"]*addi\.js[^"]*"[^>]*nonce="scr3en"#', $noncePage) === 1 ?: 'no nonce on the runtime');

[$status, $sandboxPage] = fetch($client, 'addi-screen-check?csp=sandbox');
check('a sandboxed frame document is left alone', fn() => $status === 200 && !str_contains($sandboxPage, 'addi.js') && !str_contains($sandboxPage, 'addi-slot--addiscrInArticle'));

[$status, $json, $jsonResponse] = fetch($client, 'addi-screen-check.json');
check('a JSON template response is left alone', fn() => !str_contains($json, 'addi-slot') && !str_contains($json, 'addi.js') ?: $json);

check('the runtime script and stylesheet are served', function() use ($client, $page) {
    preg_match('#src="([^"]*addi\.js[^"]*)"#', $page, $js);
    preg_match('#href="([^"]*addi\.css[^"]*)"#', $page, $css);
    $guzzle = client(false);
    $jsCode = isset($js[1]) ? $guzzle->get(html_entity_decode($js[1]))->getStatusCode() : 0;
    $cssCode = isset($css[1]) ? $guzzle->get(html_entity_decode($css[1]))->getStatusCode() : 0;

    return $jsCode === 200 && $cssCode === 200 ?: "js $jsCode css $cssCode";
});

check('ads.txt is not served while switched off', function() {
    [$code] = fetch(client(false), 'actions/addi/ads-txt/index');

    return $code === 404 ?: "HTTP $code";
});

if ($isPro && $advertiser !== null) {
    check('an advertiser’s report opens from their link, with no login', function() use ($plugin, $advertiser) {
        $url = $plugin->advertisers->reportUrl($advertiser);
        $path = substr($url, strpos($url, '/', 8) + 1);
        [$code, $body, $response] = fetch(client(false), $path);

        return $code === 200 && str_contains($body, 'addiscr Advertiser') && preg_match('/noindex|none/', $response->getHeaderLine('X-Robots-Tag')) === 1
            ?: "HTTP $code, robots “{$response->getHeaderLine('X-Robots-Tag')}”, " . substr(strip_tags($body), 0, 200);
    });
}

check('a creative upload link that is not signed is a 404', function() {
    [$code] = fetch(client(false), 'actions/addi/creative/upload?addiToken=nope');

    return $code === 404 ?: "HTTP $code";
});

check('the packages element index loads', function() use ($client, $csrf, $isPro) {
    if (!$isPro) {
        return true;
    }

    $response = $client->post('admin/actions/element-indexes/get-elements', [
        'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $csrf],
        'json' => ['elementType' => justinholtweb\addi\commerce\AdPackage::class, 'source' => '*', 'context' => 'index', 'viewState' => ['static' => false]],
    ]);

    return $response->getStatusCode() === 200 ?: 'HTTP ' . $response->getStatusCode() . ' ' . substr((string)$response->getBody(), 0, 300);
});

// Clean up ---------------------------------------------------------------------------
section('Clean up');

@unlink($pageTemplate);
@unlink($jsonTemplate);

foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $ad) {
    $elements->deleteElement($ad, true);
}

if ($advertiser !== null) {
    $plugin->advertisers->deleteAdvertiserById((int)$advertiser->id);
}

check('the fixture group and placement are removed (fresh process)', function() use ($groupUid, $placementUid) {
    $out = removeConfigInFreshProcess(['addi.placements.' . $placementUid, 'addi.groups.' . $groupUid]);

    return $out === 'ok' ?: $out;
});
check('their membership rows are gone', fn() => !(new craft\db\Query())->from(justinholtweb\addi\records\Table::GROUP_ADS)->where(['groupUid' => $groupUid])->exists());

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
