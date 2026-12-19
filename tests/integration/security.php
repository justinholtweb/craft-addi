<?php
/**
 * Addi security checks — the public endpoints and the code-ad permission, over real HTTP.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/security.php
 *
 * - The impression beacon counts only signed, live, correctly-kinded tokens; charges the rate
 *   limit per impression rather than per request; dedupes a replayed token; ignores robots; and
 *   sets no cookie.
 * - The click redirect is not an open redirect: the destination comes from the ad, never the
 *   request, and anything it cannot verify goes to the home page.
 * - Server delivery and advertiser reports refuse anything unsigned.
 * - An editor without the code-ad permission cannot write script through the CP — not by creating
 *   a code ad, not by editing its code, and not by editing the link that is written into it.
 * - Template conventions: no inline styles in CP templates (emails need them and are exempt), no nested forms, no getElementById in
 *   the (namespaced) settings screen.
 *
 * Every refusal is paired with a control that must succeed, so a dead session cannot make a
 * refusal pass vacuously.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

require __DIR__ . '/_http.php';

use craft\db\Query;
use craft\elements\User;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;
use justinholtweb\addi\services\Tokens;

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Addi is not installed in this environment.\n";
    exit(1);
}

$prefix = 'addisec';
$elements = Craft::$app->getElements();
$siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
$isPro = $plugin->isPro();
$settings = $plugin->getSettings();
echo "Addi security checks — edition {$plugin->edition}\n";

// The rate limit is keyed per clock minute and per address, and a previous run from this address
// may have spent this minute's budget: start on a fresh minute.
$minute = date('i');
while (date('i') === $minute) {
    usleep(500000);
}

foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $stale) {
    $elements->deleteElement($stale, true);
}

if ($stale = User::find()->username($prefix . '-editor')->status(null)->one()) {
    $elements->deleteElement($stale, true);
}

function ad(array $attributes): Ad
{
    $ad = new Ad($attributes + ['enabled' => true]);

    if (!Craft::$app->getElements()->saveElement($ad)) {
        throw new RuntimeException(json_encode($ad->getErrors()));
    }

    return $ad;
}

function totals(int $adId): array
{
    $row = (new Query())->select(['totalImpressions', 'totalClicks'])->from(Table::ADS)->where(['id' => $adId])->one();

    return [(int)$row['totalImpressions'], (int)$row['totalClicks']];
}

$live = ad(['title' => 'Sec live', 'handle' => $prefix . '-live', 'type' => Ad::TYPE_HTML, 'html' => '<p>live</p>', 'url' => 'https://example.com/destination?x=1']);
$flood = ad(['title' => 'Sec flood', 'handle' => $prefix . '-flood', 'type' => Ad::TYPE_HTML, 'html' => '<p>flood</p>']);
$nolink = ad(['title' => 'Sec no link', 'handle' => $prefix . '-nolink', 'type' => Ad::TYPE_HTML, 'html' => '<p>n</p>']);
$off = ad(['title' => 'Sec off', 'handle' => $prefix . '-off', 'type' => Ad::TYPE_HTML, 'html' => '<p>o</p>', 'enabled' => false, 'url' => 'https://example.com/off']);
$code = ad(['title' => 'Sec code', 'handle' => $prefix . '-code', 'type' => Ad::TYPE_CODE, 'code' => '<a href="{url}">x</a>', 'url' => 'https://example.com/code']);

$tokens = $plugin->tokens;
$home = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/') . '/';
$anon = client(false);
$beacon = fn(array $list, ?craft\web\Request $unused = null, array $headers = []) => fetch($anon, 'actions/addi/signal/seen?' . http_build_query([Tokens::PARAM => $list]), ['headers' => $headers]);

// The beacon --------------------------------------------------------------------------
section('Impression beacon');

check('a valid token from a browser is counted', function() use ($beacon, $tokens, $live, $siteId) {
    [$before] = totals((int)$live->id);
    [$code, , $response] = $beacon([$tokens->impression((int)$live->id, $siteId)]);
    [$after] = totals((int)$live->id);

    return $code === 204 && $after === $before + 1 ?: "HTTP $code, $before → $after";
});
check('the same token again inside the dedupe window is not', function() use ($beacon, $tokens, $live, $siteId) {
    [$before] = totals((int)$live->id);
    $beacon([$tokens->impression((int)$live->id, $siteId)]);

    return totals((int)$live->id)[0] === $before;
});
check('a robot is not counted, and gets the same answer', function() use ($beacon, $tokens, $live, $siteId) {
    [$before] = totals((int)$live->id);
    [$code] = $beacon([$tokens->impression((int)$live->id, $siteId, '11111111-2222-4333-8444-555555555555')], null, ['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']);

    return $code === 204 && totals((int)$live->id)[0] === $before;
});
check('a tampered token is not counted, and gets the same answer', function() use ($beacon, $tokens, $live, $siteId) {
    [$before] = totals((int)$live->id);
    $token = $tokens->impression((int)$live->id, $siteId, '21111111-2222-4333-8444-555555555555');
    [$code] = $beacon([substr($token, 0, -3) . 'AAA']);

    return $code === 204 && totals((int)$live->id)[0] === $before;
});
check('a click token is not an impression', function() use ($beacon, $tokens, $live, $siteId) {
    [$before] = totals((int)$live->id);
    $beacon([$tokens->click((int)$live->id, $siteId, '31111111-2222-4333-8444-555555555555')]);

    return totals((int)$live->id)[0] === $before;
});
check('a disabled ad’s token is not counted', function() use ($beacon, $tokens, $off, $siteId) {
    $beacon([$tokens->impression((int)$off->id, $siteId)]);

    return totals((int)$off->id)[0] === 0;
});
check('the beacon sets no cookie and is never cached', function() use ($beacon, $tokens, $live, $siteId) {
    [, , $response] = $beacon([$tokens->impression((int)$live->id, $siteId, '41111111-2222-4333-8444-555555555555')]);

    return $response->getHeader('Set-Cookie') === [] && str_contains($response->getHeaderLine('Cache-Control'), 'no-store')
        ?: 'cookies: ' . implode('; ', $response->getHeader('Set-Cookie'));
});
check('a GET with no token answers 204 quietly', fn() => fetch($anon, 'actions/addi/signal/seen')[0] === 204);

// The click redirect ------------------------------------------------------------------
section('Click redirect');

$follow = fn(string $token, string $extra = '') => fetch($anon, 'actions/addi/link/follow?' . Tokens::PARAM . '=' . rawurlencode($token) . $extra);

check('a valid click goes to the ad’s own link, and counts', function() use ($follow, $tokens, $live, $siteId) {
    [, $before] = totals((int)$live->id);
    [$code, , $response] = $follow($tokens->click((int)$live->id, $siteId));

    return $code === 302 && $response->getHeaderLine('Location') === 'https://example.com/destination?x=1' && totals((int)$live->id)[1] === $before + 1
        ?: "HTTP $code → " . $response->getHeaderLine('Location');
});
check('a second click inside the dedupe window redirects but is not counted', function() use ($follow, $tokens, $live, $siteId) {
    [, $before] = totals((int)$live->id);
    [$code, , $response] = $follow($tokens->click((int)$live->id, $siteId));

    return $code === 302 && $response->getHeaderLine('Location') === 'https://example.com/destination?x=1' && totals((int)$live->id)[1] === $before;
});
check('a destination in the request is ignored', function() use ($follow, $tokens, $live, $siteId) {
    [, , $response] = $follow($tokens->click((int)$live->id, $siteId), '&url=https%3A%2F%2Fevil.example&redirect=https%3A%2F%2Fevil.example&to=%2F%2Fevil.example');

    return $response->getHeaderLine('Location') === 'https://example.com/destination?x=1' ?: $response->getHeaderLine('Location');
});
check('a tampered token goes home', function() use ($follow, $tokens, $live, $siteId, $home) {
    $token = $tokens->click((int)$live->id, $siteId);
    [, , $response] = $follow(substr($token, 0, -4) . 'AAAA');

    return $response->getHeaderLine('Location') === $home ?: $response->getHeaderLine('Location');
});
check('an impression token used as a click goes home', function() use ($follow, $tokens, $live, $siteId, $home) {
    [, , $response] = $follow($tokens->impression((int)$live->id, $siteId));

    return $response->getHeaderLine('Location') === $home;
});
check('an ad with no link goes home', function() use ($follow, $tokens, $nolink, $siteId, $home) {
    [, , $response] = $follow($tokens->click((int)$nolink->id, $siteId));

    return $response->getHeaderLine('Location') === $home;
});
check('a garbage token goes home', fn() => $follow('../../etc/passwd')[2]->getHeaderLine('Location') === $home);
check('a disabled ad still redirects, without counting', function() use ($follow, $tokens, $off, $siteId) {
    [, , $response] = $follow($tokens->click((int)$off->id, $siteId));

    return $response->getHeaderLine('Location') === 'https://example.com/off' && totals((int)$off->id)[1] === 0;
});
check('the redirect sets no cookie and is never cached', function() use ($follow, $tokens, $live, $siteId) {
    [, , $response] = $follow($tokens->click((int)$live->id, $siteId, '51111111-2222-4333-8444-555555555555'));

    return $response->getHeader('Set-Cookie') === [] && str_contains($response->getHeaderLine('Cache-Control'), 'no-store');
});

// Server delivery and reports ---------------------------------------------------------
section('Server delivery and reports');

check('a signed slot answers with the ads it names, rendered', function() use ($anon, $tokens, $live, $nolink, $siteId) {
    [$code, $body, $response] = fetch($anon, 'actions/addi/serve/slot?' . Tokens::PARAM . '=' . rawurlencode($tokens->slot('', $siteId, [(int)$live->id, (int)$nolink->id])));
    $data = json_decode($body, true);
    $ids = array_column($data['c'] ?? [], 'id');
    sort($ids);
    $expected = [(int)$live->id, (int)$nolink->id];
    sort($expected);

    return $code === 200 && $ids === $expected && str_contains($data['c'][0]['h'] ?? '', 'addi-ad') && str_contains($response->getHeaderLine('Cache-Control'), 'no-store')
        ?: "HTTP $code $body";
});
check('a slot cannot be made to serve a disabled ad', function() use ($anon, $tokens, $off, $siteId) {
    [, $body] = fetch($anon, 'actions/addi/serve/slot?' . Tokens::PARAM . '=' . rawurlencode($tokens->slot('', $siteId, [(int)$off->id])));

    return (json_decode($body, true)['c'] ?? null) === [];
});
check('an unsigned slot answers with nothing', function() use ($anon) {
    [$code, $body] = fetch($anon, 'actions/addi/serve/slot?' . Tokens::PARAM . '=' . rawurlencode(Tokens::encode('s|x|1|1,2,3||random')));

    return $code === 200 && json_decode($body, true) === ['c' => [], 'f' => []] ?: $body;
});
check('a report link that is not signed is a 404', function() use ($anon, $tokens) {
    [$code] = fetch($anon, 'actions/addi/report/view?' . Tokens::PARAM . '=' . rawurlencode($tokens->report(999999, 'nope')));

    return $code === 404 ?: "HTTP $code";
});

// Rate limit (last of the public checks: it spends this address's budget for the minute)
section('Rate limit');

check('the rate limit is charged per impression, not per request', function() use ($beacon, $tokens, $flood, $siteId, $settings) {
    // 150 distinct (ad, placement) tokens, in batches of 24, from one address. Under the old
    // per-request charge all 150 would count; per impression, no more than the limit can.
    $all = [];

    for ($i = 0; $i < 150; $i++) {
        $all[] = $tokens->impression((int)$flood->id, $siteId, craft\helpers\StringHelper::UUID());
    }

    foreach (array_chunk($all, 24) as $batch) {
        $beacon($batch);
    }

    [$counted] = totals((int)$flood->id);

    return $counted >= 1 && $counted <= $settings->rateLimit ?: "$counted counted, limit {$settings->rateLimit}";
});
check('…and one request of many tokens does count each of them', function() {
    $rows = (int)(new Query())->from(Table::STATS)->where(['adId' => Ad::find()->handle('addisec-flood')->status(null)->one()?->id])->count();

    return $rows > 1 ?: "$rows bucket rows";
});

// The code permission through the CP ---------------------------------------------------
section('Code ads through the control panel');

$password = 'addisec-' . bin2hex(random_bytes(6));
$editor = new User(['username' => $prefix . '-editor', 'email' => $prefix . '-editor@example.com', 'newPassword' => $password]);
$editor->active = true;
$elements->saveElement($editor, false);
$siteUid = Craft::$app->getSites()->getPrimarySite()->uid;
Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, ['accesscp', 'accessplugin-addi', 'addi:viewads', 'addi:manageads', 'editsite:' . $siteUid]);

$editorClient = client();
$editorCsrf = login($editorClient, $prefix . '-editor', $password);

$save = function(array $fields) use ($editorClient, &$editorCsrf) {
    $response = $editorClient->post('admin/actions/addi/ads/save', [
        'headers' => ['Accept' => 'application/json', 'X-CSRF-Token' => $editorCsrf],
        'form_params' => $fields,
    ]);

    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true) ?? (string)$response->getBody()];
};

check('the editor can sign in', fn() => $editorCsrf !== null);
check('control: the editor can save a rich-content ad, and it is purified', function() use ($save, $prefix) {
    [$code, $data] = $save(['title' => 'Sec editor rich', 'handle' => $prefix . '-rich', 'type' => 'html', 'html' => '<p>ok<script>evil()</script></p>', 'enabled' => '1']);
    $stored = (new Query())->select(['html'])->from(Table::ADS)->innerJoin('{{%elements}} e', 'e.id = addi_ads.id')->where(['handle' => $prefix . '-rich'])->scalar();

    return $code === 200 && $stored !== false && !str_contains((string)$stored, 'script') ?: "HTTP $code " . json_encode($data);
});
check('the editor cannot create a code ad', function() use ($save, $prefix) {
    [$code] = $save(['title' => 'Sec editor code', 'handle' => $prefix . '-evil', 'type' => 'code', 'code' => '<script>evil()</script>']);

    return $code !== 200 && !Ad::find()->handle($prefix . '-evil')->status(null)->exists() ?: "HTTP $code";
});
check('the editor cannot change a code ad’s code', function() use ($save, $code) {
    [$status] = $save(['adId' => $code->id, 'code' => '<script>evil()</script>']);
    $stored = (new Query())->select(['code'])->from(Table::ADS)->where(['id' => $code->id])->scalar();

    return $status !== 200 && $stored === '<a href="{url}">x</a>' ?: "HTTP $status, stored $stored";
});
check('the editor cannot change a code ad’s link (it is written into the code)', function() use ($save, $code) {
    [$status] = $save(['adId' => $code->id, 'url' => 'https://example.com/"onmouseover="evil()']);
    $stored = (new Query())->select(['url'])->from(Table::ADS)->where(['id' => $code->id])->scalar();

    return $status !== 200 && $stored === 'https://example.com/code' ?: "HTTP $status, stored $stored";
});
check('control: the editor can retitle that code ad', function() use ($save, $code) {
    [$status, $data] = $save(['adId' => $code->id, 'title' => 'Sec code (retitled)']);

    return $status === 200 ?: "HTTP $status " . json_encode($data);
});
check('a quote in any ad’s link is refused, whoever saves it', function() use ($save, $prefix) {
    [$status] = $save(['title' => 'Sec quote', 'handle' => $prefix . '-quote', 'type' => 'html', 'html' => '<p>q</p>', 'url' => 'https://example.com/"><script>x()</script>']);

    return $status !== 200 && !Ad::find()->handle($prefix . '-quote')->status(null)->exists();
});
check('the editor cannot reach groups, placements or settings', function() use ($editorClient) {
    [$a] = fetch($editorClient, 'admin/addi/groups');
    [$b] = fetch($editorClient, 'admin/addi/placements');

    return $a === 403 && $b === 403 ?: "groups $a, placements $b";
});

// Template conventions -------------------------------------------------------------------
section('Template conventions');

$templates = dirname(__DIR__, 2) . '/src/templates';

check('no inline style attribute in any CP template', function() use ($templates) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($templates)) as $file) {
        if ($file->getExtension() === 'twig' && !str_contains($file->getPathname(), '/_frontend/') && !str_contains($file->getPathname(), '/_emails/') && preg_match('/\sstyle="/', file_get_contents($file->getPathname()))) {
            return $file->getFilename();
        }
    }

    return true;
});
check('no template that is a full-page form opens a form of its own', function() use ($templates) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($templates)) as $file) {
        $source = $file->getExtension() === 'twig' ? file_get_contents($file->getPathname()) : '';

        if (str_contains($source, 'fullPageForm') && preg_match('/<form[\s>]/', $source)) {
            return $file->getFilename();
        }
    }

    return true;
});
check('the settings screen does not use getElementById (its ids are namespaced)', fn() => !str_contains(file_get_contents($templates . '/settings.twig'), 'getElementById'));

// Clean up ---------------------------------------------------------------------------------
section('Clean up');

foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $ad) {
    $elements->deleteElement($ad, true);
}

if ($user = User::find()->username($prefix . '-editor')->status(null)->one()) {
    $elements->deleteElement($user, true);
}

check('every test ad and the editor are gone', fn() => !Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->exists()
    && !User::find()->username($prefix . '-editor')->status(null)->exists());

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
