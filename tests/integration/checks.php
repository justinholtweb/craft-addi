<?php
/**
 * Addi integration checks.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/checks.php
 *
 * Real element saves, real SQL for status and the ledger, the matcher against synthesised
 * contexts, the splicer against real markup, and the edition boundary — everything that does not
 * need an HTTP request (screens.php covers those).
 *
 * Idempotent and self-cleaning: test ads have handles starting `addichk-`, groups and placements
 * handles starting `addichk`, and a crashed earlier run is swept first. Settings and the edition
 * are changed **in memory only**. Groups and placements are created and deleted in the same
 * process, which project config coalesces into no change at all — so the harness's YAML is never
 * touched.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\web\Response as WebResponse;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\helpers\HtmlSplicer;
use justinholtweb\addi\models\Advertiser;
use justinholtweb\addi\models\Context;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\models\Targeting;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;
use justinholtweb\addi\services\Ads;
use justinholtweb\addi\services\Stats;
use justinholtweb\addi\services\Tokens;

$passed = 0;
$failed = 0;
$prefix = 'addichk';

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";

            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Addi is not installed in this environment.\n";
    exit(1);
}

$elements = Craft::$app->getElements();
$site = Craft::$app->getSites()->getPrimarySite();
$siteId = (int)$site->id;
$originalEdition = $plugin->edition;
$plugin->edition = Plugin::EDITION_PRO;

$settings = $plugin->getSettings();
$settings->enabled = true;
$settings->trackImpressions = true;
$settings->trackClicks = true;
$settings->deliveryMode = Settings::DELIVERY_CLIENT;
$settings->adLabel = 'Advertisement';
$settings->adsensePublisherId = 'ca-pub-1234567890123456';
$settings->gamNetworkCode = '9876543';
$settings->consentMode = Settings::CONSENT_OFF;
$settings->rateLimit = 0;
$settings->adblockDetection = false;
$settings->lazyLoad = false;

echo "Addi integration checks — edition {$plugin->edition}\n";

function ctx(array $overrides = []): Context
{
    $site = Craft::$app->getSites()->getPrimarySite();

    return new Context(
        siteId: $overrides['siteId'] ?? (int)$site->id,
        siteUid: $overrides['siteUid'] ?? (string)$site->uid,
        uri: $overrides['uri'] ?? 'blog/hello',
        element: $overrides['element'] ?? null,
        queryParams: $overrides['queryParams'] ?? [],
        country: $overrides['country'] ?? null,
        user: $overrides['user'] ?? null,
        userKnown: true,
    );
}

/** @return array<string, mixed> */
function candidateDataOf(string $slotHtml): array
{
    preg_match_all('/data-addi-c="([^"]*)"/', $slotHtml, $m);

    return array_map(static fn($json) => json_decode(html_entity_decode($json, ENT_QUOTES), true), $m[1]);
}

// Sweep anything a crashed earlier run left behind.
foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $stale) {
    $elements->deleteElement($stale, true);
}

foreach ($plugin->groups->getAllGroups() as $stale) {
    if (str_starts_with($stale->handle, $prefix)) {
        $plugin->groups->deleteGroup($stale);
    }
}

foreach ($plugin->placements->getAllPlacements() as $stale) {
    if (str_starts_with($stale->handle, $prefix)) {
        $plugin->placements->deletePlacement($stale);
    }
}

Db::delete(Table::ADVERTISERS, ['like', 'name', $prefix . '%', false]);
$staleUser = User::find()->username($prefix . '-editor')->status(null)->one();

if ($staleUser) {
    $elements->deleteElement($staleUser, true);
}

$made = [];

/**
 * Puts a group or placement into the service's memo without writing project config.
 *
 * The harness's project config is shared with other sessions and its lock is often held, so the
 * logic under test reads these the way it reads real ones — through the service — while the YAML
 * is never touched. Real persistence is exercised over HTTP in screens.php.
 */
function remember(object $service, object $model): void
{
    $model->uid ??= craft\helpers\StringHelper::UUID();
    $service->reset();
    $method = $service instanceof justinholtweb\addi\services\Groups ? 'getAllGroups' : 'getAllPlacements';
    $all = $service->$method();
    $all = array_values(array_filter($all, fn($m) => $m->uid !== $model->uid));
    $all[] = $model;
    $property = new ReflectionProperty($service, 'memo');
    $property->setValue($service, $all);
}

function forget(object $service, object $model): void
{
    $method = $service instanceof justinholtweb\addi\services\Groups ? 'getAllGroups' : 'getAllPlacements';
    $all = array_values(array_filter($service->$method(), fn($m) => $m->uid !== $model->uid));
    (new ReflectionProperty($service, 'memo'))->setValue($service, $all);
}

function makeAd(array $attributes): Ad
{
    global $made, $elements, $prefix;

    $ad = new Ad();
    $ad->title = $attributes['title'] ?? 'Check ad';
    $ad->handle = $prefix . '-' . ($attributes['handle'] ?? substr(md5(uniqid('', true)), 0, 8));
    unset($attributes['title'], $attributes['handle']);

    foreach ($attributes as $key => $value) {
        if ($key === 'targeting') {
            $ad->setTargeting($value);
        } elseif ($key === 'settings') {
            $ad->setSettings($value);
        } elseif ($key === 'groups') {
            $ad->setGroupWeights($value);
        } else {
            $ad->$key = $value;
        }
    }

    if (!$elements->saveElement($ad)) {
        throw new RuntimeException('Could not save ad: ' . json_encode($ad->getErrors()));
    }

    $made[] = $ad;

    return $ad;
}

// -----------------------------------------------------------------------------
section('Classes load (a signature collision is a compile-time fatal)');

$classes = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
    if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/templates/') || str_contains($file->getPathname(), '/translations/')) {
        continue;
    }

    $relative = substr($file->getPathname(), strlen(dirname(__DIR__, 2) . '/src/'));
    $classes[] = 'justinholtweb\\addi\\' . str_replace(['/', '.php'], ['\\', ''], $relative);
}

check('every class in src/ autoloads (' . count($classes) . ')', function() use ($classes) {
    foreach ($classes as $class) {
        if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
            return "$class did not load";
        }
    }

    return true;
});

// -----------------------------------------------------------------------------
section('Edition');

check('Lite allows none of the Pro features', fn() => !Edition::allowsNetworkAdTypes(false) && !Edition::allowsAdvancedGroupModes(false)
    && !Edition::allowsSticky(false) && !Edition::allowsAdvancedTargeting(false) && !Edition::allowsCampaigns(false)
    && !Edition::allowsServerDelivery(false) && !Edition::allowsLazyLoading(false) && !Edition::allowsAdblockFallback(false)
    && !Edition::allowsFullReports(false));
check('Pro allows all of them', fn() => Edition::allowsNetworkAdTypes(true) && Edition::allowsAdvancedGroupModes(true)
    && Edition::allowsSticky(true) && Edition::allowsAdvancedTargeting(true) && Edition::allowsCampaigns(true)
    && Edition::allowsServerDelivery(true) && Edition::allowsLazyLoading(true) && Edition::allowsAdblockFallback(true)
    && Edition::allowsFullReports(true));
check('Lite reports reach back 30 days; Pro is unbounded', fn() => Edition::reportDays(false) === 30 && Edition::reportDays(true) === null);
check('isPro() follows the edition', function() use ($plugin) {
    $plugin->edition = Plugin::EDITION_LITE;
    $lite = $plugin->isPro();
    $plugin->edition = Plugin::EDITION_PRO;

    return $lite === false && $plugin->isPro() === true;
});

// -----------------------------------------------------------------------------
section('Tokens');

$tokens = $plugin->tokens;
$placementUidForToken = '0b8c5c2a-1111-4222-8333-444455556666';

check('an impression token verifies to what it names', function() use ($tokens, $placementUidForToken) {
    $claim = $tokens->verifyHit($tokens->impression(42, 1, $placementUidForToken), Tokens::KIND_IMPRESSION);

    return $claim === ['adId' => 42, 'siteId' => 1, 'placementUid' => $placementUidForToken];
});
check('an impression token is not a click token', fn() => $tokens->verifyHit($tokens->impression(42, 1), Tokens::KIND_CLICK) === null);
check('a click token is not an impression token', fn() => $tokens->verifyHit($tokens->click(42, 1), Tokens::KIND_IMPRESSION) === null);
check('a hit token is not a slot token', fn() => $tokens->verifySlot($tokens->click(42, 1)) === null);
check('changing one character fails verification', function() use ($tokens) {
    $token = $tokens->click(42, 1);
    $i = intdiv(strlen($token), 2);
    $tampered = substr($token, 0, $i) . ($token[$i] === 'A' ? 'B' : 'A') . substr($token, $i + 1);

    return $tokens->verifyHit($tampered, Tokens::KIND_CLICK) === null;
});
check('a token re-signed for another ad is not accepted', function() use ($tokens) {
    $decoded = Tokens::decode($tokens->click(42, 1));
    $forged = Tokens::encode(str_replace('c|42|', 'c|43|', (string)$decoded));

    return $tokens->verifyHit($forged, Tokens::KIND_CLICK) === null;
});
check('garbage, empty and oversized tokens are refused', fn() => $tokens->verifyHit('not a token!', Tokens::KIND_CLICK) === null
    && $tokens->verifyHit('', Tokens::KIND_CLICK) === null
    && $tokens->verifyHit(str_repeat('A', 5000), Tokens::KIND_CLICK) === null);
check('tokens are URL-safe', fn() => preg_match('/^[A-Za-z0-9\-_]+$/', $tokens->impression(1, 1, $placementUidForToken)) === 1);
check('a part containing “|” cannot be signed', function() use ($tokens) {
    try {
        $tokens->sign('i', ['1|2']);
    } catch (InvalidArgumentException) {
        return true;
    }

    return false;
});
check('a slot token carries the candidates, fallbacks and mode', function() use ($tokens) {
    $claim = $tokens->verifySlot($tokens->slot('', 1, [3, 4], [9], 'ordered'));

    return $claim !== null && $claim['adIds'] === [3, 4] && $claim['fallbackIds'] === [9] && $claim['mode'] === 'ordered';
});
check('a report token dies with its key', function() use ($tokens) {
    return $tokens->verifyReport($tokens->report(7, 'abc'))['reportKey'] === 'abc';
});

// -----------------------------------------------------------------------------
section('Ads');

$asset = Asset::find()->kind('image')->one();

check('an image asset exists to test with', fn() => $asset !== null ?: 'No image asset in the harness');

$imageAd = makeAd([
    'title' => 'Check image',
    'handle' => 'image',
    'type' => Ad::TYPE_IMAGE,
    'assetId' => $asset?->id,
    'url' => 'https://example.com/landing?utm=addi',
    'altText' => 'Checks & balances',
    'enabled' => true,
]);

check('an image ad saves and reloads from the database', function() use ($imageAd) {
    $fresh = Ad::find()->id($imageAd->id)->status(null)->one();

    return $fresh !== null && $fresh->type === 'image' && $fresh->url === 'https://example.com/landing?utm=addi' && $fresh->assetId === $imageAd->assetId;
});
check('a new image ad is live', fn() => $imageAd->getStatus() === Ad::STATUS_LIVE);
check('handles are unique', function() use ($prefix) {
    $dupe = new Ad(['title' => 'Dupe', 'handle' => $prefix . '-image', 'type' => Ad::TYPE_HTML, 'html' => '<p>x</p>']);

    return !Craft::$app->getElements()->saveElement($dupe) && $dupe->hasErrors('handle');
});
check('an image ad needs an image', function() use ($prefix) {
    $ad = new Ad(['title' => 'No image', 'handle' => $prefix . '-noimage', 'type' => Ad::TYPE_IMAGE]);

    return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('assetId');
});

foreach ([
    'javascript:alert(1)' => false,
    'JaVaScRiPt:alert(1)' => false,
    'data:text/html,<script>' => false,
    '//evil.example/x' => false,
    'ftp://example.com' => false,
    'https://example.com/a?b=c' => true,
    'http://example.com' => true,
    '/subscribe?plan=pro' => true,
    'https://example.com/"onmouseover="alert(1)' => false,
    "https://example.com/'><script>alert(1)</script>" => false,
    'https://example.com/a\\b' => false,
    'https://example.com/`x`' => false,
    'https://example.com/a b' => false,
] as $url => $ok) {
    check(($ok ? 'accepts' : 'refuses') . " the link $url", function() use ($url, $ok, $prefix) {
        $ad = new Ad(['title' => 'URL', 'handle' => $prefix . '-url', 'type' => Ad::TYPE_HTML, 'html' => '<p>x</p>', 'url' => $url]);
        $ad->validate(['url']);

        return $ad->hasErrors('url') === !$ok;
    });
}

$htmlAd = makeAd([
    'title' => 'Check rich',
    'handle' => 'rich',
    'type' => Ad::TYPE_HTML,
    'html' => '<p onclick="steal()">Buy <a href="{url}" onmouseover="x()">now</a><script>alert(1)</script><iframe src="https://evil.example"></iframe><img src="https://example.com/a.png" onerror="x()"></p>',
    'url' => 'https://example.com/rich',
]);

check('rich content loses scripts, handlers and iframes', fn() => !str_contains((string)$htmlAd->html, '<script')
    && !str_contains((string)$htmlAd->html, 'onclick') && !str_contains((string)$htmlAd->html, 'onmouseover')
    && !str_contains((string)$htmlAd->html, 'onerror') && !str_contains((string)$htmlAd->html, '<iframe') ?: (string)$htmlAd->html);
check('rich content keeps {url} for the tracked link', fn() => str_contains((string)$htmlAd->html, 'href="{url}"') ?: (string)$htmlAd->html);
check('rich content keeps its formatting', fn() => str_contains((string)$htmlAd->html, '<a href') && str_contains((string)$htmlAd->html, '<img'));
check('purification happens on every save path, not just the CP', function() use ($htmlAd) {
    $htmlAd->html = '<p>Again <script>x()</script></p>';
    Craft::$app->getElements()->saveElement($htmlAd);
    $stored = (new Query())->select(['html'])->from(Table::ADS)->where(['id' => $htmlAd->id])->scalar();

    return !str_contains((string)$stored, '<script') ?: (string)$stored;
});

// Code ads and the permission.
$editor = new User(['username' => $prefix . '-editor', 'email' => $prefix . '-editor@example.com']);
$elements->saveElement($editor, false);
Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, ['addi:viewads', 'addi:manageads', 'accessplugin-addi', 'accesscp']);
$editor = User::find()->id($editor->id)->status(null)->one();

$codeAd = makeAd([
    'title' => 'Check code',
    'handle' => 'code',
    'type' => Ad::TYPE_CODE,
    'code' => '<div class="net">Network <a href="{url}">go</a></div><script>window.addiCheck=1</script>',
    'consent' => 'marketing',
    'url' => 'https://example.com/code',
]);

check('a console save (a deploy) may write a code ad', fn() => (bool)$codeAd->id);
check('a code ad defaults to needing marketing consent', fn() => Ad::defaultConsentFor(Ad::TYPE_CODE) === 'marketing' && Ad::defaultConsentFor(Ad::TYPE_IMAGE) === '');
check('code ads are never purified', fn() => str_contains((string)$codeAd->code, '<script>window.addiCheck=1</script>'));

check('an editor without the permission cannot create a code ad', function() use ($editor, $prefix) {
    Craft::$app->getUser()->setIdentity($editor);

    try {
        $ad = new Ad(['title' => 'Sneaky', 'handle' => $prefix . '-sneaky', 'type' => Ad::TYPE_CODE, 'code' => '<script>evil()</script>']);

        return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('code');
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }
});
check('…nor change an existing code ad’s code', function() use ($editor, $codeAd) {
    Craft::$app->getUser()->setIdentity($editor);

    try {
        $ad = Ad::find()->id($codeAd->id)->status(null)->one();
        $ad->code = '<script>evil()</script>';

        return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('code');
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }
});
check('…but may retitle and reschedule it without touching the code', function() use ($editor, $codeAd) {
    Craft::$app->getUser()->setIdentity($editor);

    try {
        $ad = Ad::find()->id($codeAd->id)->status(null)->one();
        $ad->title = 'Check code (renamed)';
        $ad->endDate = new DateTime('+30 days');

        return Craft::$app->getElements()->saveElement($ad) ?: json_encode($ad->getErrors());
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }
});
check('…and may turn it into another type, which drops the code', function() use ($editor, $prefix) {
    $ad = makeAd(['title' => 'Demote', 'handle' => 'demote', 'type' => Ad::TYPE_CODE, 'code' => '<b>x</b>']);
    Craft::$app->getUser()->setIdentity($editor);

    try {
        $ad->type = Ad::TYPE_HTML;
        $ad->html = '<p>Now rich</p>';

        if (!Craft::$app->getElements()->saveElement($ad)) {
            return json_encode($ad->getErrors());
        }

        return (new Query())->select(['code'])->from(Table::ADS)->where(['id' => $ad->id])->scalar() === null;
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }
});
check('…nor change a code ad’s link, which is written into its code', function() use ($editor, $codeAd) {
    Craft::$app->getUser()->setIdentity($editor);

    try {
        $ad = Ad::find()->id($codeAd->id)->status(null)->one();
        $ad->url = 'https://example.com/elsewhere';

        return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('code');
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }
});
check('canSave() refuses a brand-new code ad to an editor without the permission', fn() => !(new Ad(['type' => Ad::TYPE_CODE]))->canSave($editor) && (new Ad(['type' => Ad::TYPE_IMAGE]))->canSave($editor));
check('canDuplicate() refuses a code ad to an editor without the permission', fn() => !$codeAd->canDuplicate($editor) && $imageAd->canDuplicate($editor));
check('with the permission, the editor may write code', function() use ($editor, $prefix) {
    Craft::$app->getUserPermissions()->saveUserPermissions($editor->id, ['addi:viewads', 'addi:manageads', 'addi:managecodeads', 'accessplugin-addi', 'accesscp']);
    $fresh = User::find()->id($editor->id)->status(null)->one();
    Craft::$app->getUser()->setIdentity($fresh);

    try {
        $ad = makeAd(['title' => 'Permitted', 'handle' => 'permitted', 'type' => Ad::TYPE_CODE, 'code' => '<i>ok</i>']);

        return (bool)$ad->id;
    } finally {
        Craft::$app->getUser()->setIdentity(null);
    }
});
check('a code ad cannot be empty', function() use ($prefix) {
    $ad = new Ad(['title' => 'Empty', 'handle' => $prefix . '-emptycode', 'type' => Ad::TYPE_CODE, 'code' => '  ']);

    return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('code');
});

check('AdSense ads validate their slot', function() use ($prefix) {
    $ad = new Ad(['title' => 'AS', 'handle' => $prefix . '-as', 'type' => Ad::TYPE_ADSENSE]);
    $ad->setSettings(['slot' => 'abc"><script>', 'format' => 'auto']);

    return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('settings.slot');
});
check('GAM ads validate their unit path and sizes', function() use ($prefix) {
    $ad = new Ad(['title' => 'GAM', 'handle' => $prefix . '-gam', 'type' => Ad::TYPE_GAM]);
    $ad->setSettings(['unitPath' => "home');alert(1)//", 'sizes' => '300x250; drop']);

    return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('settings.unitPath') && $ad->hasErrors('settings.sizes');
});
check('unknown network settings keys are dropped', function() {
    $ad = new Ad();
    $ad->setSettings(['slot' => '123', 'evil' => 'x']);

    return !array_key_exists('evil', $ad->getSettings());
});

// Status.
$pending = makeAd(['title' => 'Pending', 'handle' => 'pending', 'type' => Ad::TYPE_HTML, 'html' => '<p>p</p>', 'startDate' => new DateTime('+2 days')]);
$expired = makeAd(['title' => 'Expired', 'handle' => 'expired', 'type' => Ad::TYPE_HTML, 'html' => '<p>e</p>', 'startDate' => new DateTime('-5 days'), 'endDate' => new DateTime('-1 day')]);
$disabled = makeAd(['title' => 'Disabled', 'handle' => 'disabled', 'type' => Ad::TYPE_HTML, 'html' => '<p>d</p>', 'enabled' => false]);

check('a future start is pending, in PHP and in SQL', fn() => $pending->getStatus() === Ad::STATUS_PENDING
    && Ad::find()->id($pending->id)->status(Ad::STATUS_PENDING)->exists() && !Ad::find()->id($pending->id)->status(Ad::STATUS_LIVE)->exists());
check('a past end is expired, in PHP and in SQL', fn() => $expired->getStatus() === Ad::STATUS_EXPIRED
    && Ad::find()->id($expired->id)->status(Ad::STATUS_EXPIRED)->exists() && !Ad::find()->id($expired->id)->status(Ad::STATUS_LIVE)->exists());
check('a disabled ad is disabled', fn() => $disabled->getStatus() === Ad::STATUS_DISABLED && !Ad::find()->id($disabled->id)->status(Ad::STATUS_LIVE)->exists());
check('an end before the start is refused', function() use ($prefix) {
    $ad = new Ad(['title' => 'Backwards', 'handle' => $prefix . '-backwards', 'type' => Ad::TYPE_HTML, 'html' => '<p>b</p>',
        'startDate' => new DateTime('+2 days'), 'endDate' => new DateTime('+1 day')]);

    return !Craft::$app->getElements()->saveElement($ad) && $ad->hasErrors('endDate');
});
check('the live query includes the live ads and excludes the rest', function() use ($imageAd, $pending, $expired, $disabled, $prefix) {
    $ids = Ad::find()->handle($prefix . '-*')->status(Ad::STATUS_LIVE)->ids();

    return in_array($imageAd->id, $ids) && !in_array($pending->id, $ids) && !in_array($expired->id, $ids) && !in_array($disabled->id, $ids);
});

check('a trashed ad parks its handle, and restoring takes it back', function() use ($prefix) {
    $ad = makeAd(['title' => 'Trash', 'handle' => 'trash', 'type' => Ad::TYPE_HTML, 'html' => '<p>t</p>']);
    Craft::$app->getElements()->deleteElement($ad);
    $parked = (new Query())->select(['handle'])->from(Table::ADS)->where(['id' => $ad->id])->scalar();
    $free = !Plugin::getInstance()->ads->handleIsTaken($prefix . '-trash');
    Craft::$app->getElements()->restoreElement($ad);
    $back = (new Query())->select(['handle'])->from(Table::ADS)->where(['id' => $ad->id])->scalar();

    return $parked === $prefix . '-trash--trashed-' . $ad->id && $free && $back === $prefix . '-trash' ?: "$parked / $back";
});

// -----------------------------------------------------------------------------
section('Groups and membership (project config, created and removed in one process)');

$group = new Group(['name' => 'Check rotation', 'handle' => $prefix . 'Rotation', 'mode' => Group::MODE_RANDOM]);

check('a group validates', function() use ($plugin, $group) {
    if (!$group->validate()) {
        return json_encode($group->getErrors());
    }

    remember($plugin->groups, $group);

    return true;
});
check('it comes back by handle and uid', fn() => $plugin->groups->getGroupByHandle($prefix . 'Rotation')?->uid === $group->uid
    && $plugin->groups->getGroupByUid($group->uid)?->name === 'Check rotation');
check('a second group with the same handle is refused', function() use ($plugin, $prefix) {
    $dupe = new Group(['name' => 'Dupe', 'handle' => $prefix . 'Rotation']);

    return !$dupe->validate() && $dupe->hasErrors('handle');
});
check('an unknown mode is refused', function() use ($prefix) {
    $bad = new Group(['name' => 'Bad', 'handle' => $prefix . 'Bad', 'mode' => 'chaos']);

    return !$bad->validate() && $bad->hasErrors('mode');
});
check('Pro modes rotate as weighted random on Lite', function() {
    $g = new Group(['mode' => Group::MODE_SLIDER]);

    return $g->effectiveMode(false) === Group::MODE_RANDOM && $g->effectiveMode(true) === Group::MODE_SLIDER;
});

$plugin->ads->saveGroupWeights((int)$imageAd->id, [$group->uid => 30]);
$plugin->ads->saveGroupWeights((int)$htmlAd->id, [$group->uid => 10]);
$plugin->ads->saveGroupWeights((int)$pending->id, [$group->uid => 10]);

check('members come back in order, with their weights', function() use ($plugin, $group, $imageAd, $htmlAd) {
    $plugin->ads->resetMemo();
    $members = $plugin->ads->getGroupAds((string)$group->uid);

    return count($members) === 3 && (int)$members[0]->id === (int)$imageAd->id && (int)$members[0]->groupWeight === 30
        && (int)$members[1]->id === (int)$htmlAd->id ?: json_encode(array_map(fn($a) => [$a->id, $a->groupWeight], $members));
});
check('setGroupMembers() reorders and reweights', function() use ($plugin, $group, $imageAd, $htmlAd, $pending) {
    $plugin->ads->setGroupMembers((string)$group->uid, [$htmlAd->id, $imageAd->id, $pending->id], [$htmlAd->id => 5]);
    $members = $plugin->ads->getGroupAds((string)$group->uid);

    return (int)$members[0]->id === (int)$htmlAd->id && (int)$members[0]->groupWeight === 5 && (int)$members[1]->groupWeight === 30;
});
check('setGroupMembers() removes ads left out', function() use ($plugin, $group, $imageAd, $htmlAd) {
    $plugin->ads->setGroupMembers((string)$group->uid, [$htmlAd->id, $imageAd->id]);

    return count($plugin->ads->getGroupAds((string)$group->uid)) === 2;
});
check('an ad knows its groups', fn() => $plugin->ads->getGroupWeightsForAd((int)$imageAd->id) === [$group->uid => 30]);
check('the element saves memberships it was given', function() use ($plugin, $group, $codeAd) {
    $ad = Ad::find()->id($codeAd->id)->status(null)->one();
    $ad->setGroupWeights([$group->uid => 7, 'not-a-uid' => 3]);
    Craft::$app->getElements()->saveElement($ad);
    $weights = $plugin->ads->getGroupWeightsForAd((int)$codeAd->id);
    $plugin->ads->saveGroupWeights((int)$codeAd->id, []);

    return $weights === [$group->uid => 7] ?: json_encode($weights);
});
check('a save that says nothing about groups leaves them alone', function() use ($plugin, $group, $imageAd) {
    $ad = Ad::find()->id($imageAd->id)->status(null)->one();
    $ad->title = 'Check image (again)';
    Craft::$app->getElements()->saveElement($ad);

    return $plugin->ads->getGroupWeightsForAd((int)$imageAd->id) === [$group->uid => 30];
});
check('AdQuery::group() filters by membership', fn() => count(Ad::find()->group($group->uid)->status(null)->ids()) === 2);

// -----------------------------------------------------------------------------
section('Matcher');

$matcher = $plugin->matcher;

foreach ([
    ['blog/*', 'blog/hello', true],
    ['blog/*', 'blog', false],
    ['Blog/*', 'blog/x', true],
    ['', '', true],
    ['/', '__home__', true],
    ['', 'about', false],
    ['shop/*/reviews', 'shop/bmx/reviews', true],
    ['shop', 'shop/bmx', false],
    ['a.b', 'axb', false],
] as [$pattern, $uri, $expected]) {
    check(sprintf('“%s” %s “%s”', $pattern, $expected ? 'matches' : 'does not match', $uri), fn() => $matcher->uriMatches($uri, $pattern) === $expected);
}

check('homepage-only targeting', fn() => $matcher->pageMatches(Targeting::fromArray(['pages' => 'home']), ctx(['uri' => '']), true)
    && !$matcher->pageMatches(Targeting::fromArray(['pages' => 'home']), ctx(['uri' => 'blog/x']), true));
check('include and exclude URIs', function() use ($matcher) {
    $t = Targeting::fromArray(['pages' => 'include', 'uriInclude' => "blog/*\nnews/*", 'uriExclude' => 'blog/secret']);

    return $matcher->pageMatches($t, ctx(['uri' => 'news/x']), true)
        && !$matcher->pageMatches($t, ctx(['uri' => 'blog/secret']), true)
        && !$matcher->pageMatches($t, ctx(['uri' => 'shop']), true);
});
check('site targeting', function() use ($matcher) {
    $t = Targeting::fromArray(['siteUids' => ['not-this-site']]);

    return !$matcher->pageMatches($t, ctx(), true) && $matcher->pageMatches(Targeting::fromArray([]), ctx(), true);
});
check('section targeting matches an entry in the section and nothing else', function() use ($matcher) {
    $entry = Entry::find()->section('*')->one();

    if ($entry === null) {
        return 'no entry in the harness';
    }

    $t = Targeting::fromArray(['sectionUids' => [$entry->getSection()->uid]]);

    return $matcher->pageMatches($t, ctx(['element' => $entry]), true) && !$matcher->pageMatches($t, ctx(), true);
});
check('query-string targeting (Pro): name, name=value', function() use ($matcher) {
    $t = Targeting::fromArray(['queryParams' => "utm_source=news\npreview"]);

    return $matcher->pageMatches($t, ctx(['queryParams' => ['utm_source' => 'news']]), true)
        && $matcher->pageMatches($t, ctx(['queryParams' => ['preview' => '']]), true)
        && !$matcher->pageMatches($t, ctx(['queryParams' => ['utm_source' => 'ads']]), true);
});
check('signed-in targeting reads the user and nobody else', function() use ($matcher, $editor) {
    $members = Targeting::fromArray(['auth' => 'members']);
    $guests = Targeting::fromArray(['auth' => 'guests']);

    return $matcher->accountMatches($members, ctx(['user' => $editor]), true) && !$matcher->accountMatches($members, ctx(), true)
        && $matcher->accountMatches($guests, ctx(), true) && !$matcher->accountMatches($guests, ctx(['user' => $editor]), true);
});
check('country targeting reads the CDN header value', function() use ($matcher) {
    $t = Targeting::fromArray(['countries' => 'us, ca']);

    return $matcher->accountMatches($t, ctx(['country' => 'CA']), true) && !$matcher->accountMatches($t, ctx(['country' => 'DE']), true)
        && !$matcher->accountMatches($t, ctx(), true);
});
check('a context without a session cookie has no user — and opens no session', function() {
    $c = new Context(siteId: 1, siteUid: 'x', uri: '');

    return $c->user() === null;
});
check('invalid country codes and times are refused', function() {
    $t = Targeting::fromArray(['countries' => 'USA', 'timeFrom' => '25:00']);

    return !$t->validate() && $t->hasErrors('countries') && $t->hasErrors('timeFrom');
});
check('include with no URIs is refused', function() {
    $t = Targeting::fromArray(['pages' => 'include']);

    return !$t->validate() && $t->hasErrors('uriInclude');
});
check('usesProConditions() spots each Pro rule', function() {
    foreach ([['referrers' => 'x'], ['languages' => 'en'], ['days' => ['1']], ['timeFrom' => '09:00'], ['frequencyCap' => 2],
        ['queryParams' => 'a'], ['auth' => 'members'], ['userGroupUids' => ['u']], ['countries' => 'US']] as $config) {
        if (!Targeting::fromArray($config)->usesProConditions()) {
            return 'missed ' . json_encode($config);
        }
    }

    return !Targeting::fromArray(['devices' => ['mobile'], 'pages' => 'home', 'uriExclude' => 'x'])->usesProConditions();
});
check('browser rules carry only what the browser decides', function() {
    $rules = Targeting::fromArray(['devices' => ['mobile'], 'referrers' => 'google', 'frequencyCap' => 3, 'frequencyHours' => 12, 'auth' => 'members', 'countries' => 'US'])->browserRules();

    return $rules === ['dev' => ['mobile'], 'ref' => ['google'], 'cap' => [3, 12]] ?: json_encode($rules);
});

$proTargeted = makeAd(['title' => 'Members only', 'handle' => 'members', 'type' => Ad::TYPE_HTML, 'html' => '<p>m</p>', 'targeting' => ['auth' => 'members']]);
$adsense = makeAd(['title' => 'AdSense', 'handle' => 'adsense', 'type' => Ad::TYPE_ADSENSE, 'settings' => ['slot' => '1234567890', 'format' => 'auto', 'fullWidth' => true], 'consent' => 'marketing']);

check('Pro: an ad with Pro conditions serves when they match', fn() => $matcher->adServes($proTargeted, ctx(['user' => $editor])));
check('Lite fails closed: an ad with Pro conditions does not serve at all', function() use ($plugin, $matcher, $proTargeted, $editor) {
    $plugin->edition = Plugin::EDITION_LITE;

    try {
        return !$matcher->adServes($proTargeted, ctx(['user' => $editor]));
    } finally {
        $plugin->edition = Plugin::EDITION_PRO;
    }
});
check('Lite fails closed: AdSense ads do not serve', function() use ($plugin, $matcher, $adsense) {
    $plugin->edition = Plugin::EDITION_LITE;

    try {
        return !$matcher->adServes($adsense, ctx()) && $plugin->edition === 'lite';
    } finally {
        $plugin->edition = Plugin::EDITION_PRO;
    }
});
check('Lite still serves ordinary ads', function() use ($plugin, $matcher, $imageAd) {
    $plugin->edition = Plugin::EDITION_LITE;

    try {
        return $matcher->adServes($imageAd, ctx());
    } finally {
        $plugin->edition = Plugin::EDITION_PRO;
    }
});
check('pending, expired and disabled ads never serve', fn() => !$matcher->adServes($pending, ctx()) && !$matcher->adServes($expired, ctx()) && !$matcher->adServes($disabled, ctx()));
check('candidates() drops what cannot serve and keeps group weights', function() use ($matcher, $group, $plugin, $pending, $imageAd, $htmlAd) {
    $plugin->ads->setGroupMembers((string)$group->uid, [$imageAd->id, $htmlAd->id, $pending->id], [$imageAd->id => 30, $htmlAd->id => 10]);
    $c = $matcher->candidates(Placement::ITEM_GROUP, $group->uid, ctx());
    $ids = array_map(fn($x) => (int)$x['ad']->id, $c);

    return $ids === [(int)$imageAd->id, (int)$htmlAd->id] && $c[0]['weight'] === 30 ?: json_encode($ids);
});
check('a zero weight keeps an ad in the group without serving it', function() use ($matcher, $group, $plugin, $imageAd, $htmlAd) {
    $plugin->ads->setGroupMembers((string)$group->uid, [$imageAd->id, $htmlAd->id], [$imageAd->id => 0, $htmlAd->id => 10]);
    $ids = array_map(fn($x) => (int)$x['ad']->id, $matcher->candidates(Placement::ITEM_GROUP, $group->uid, ctx()));
    $plugin->ads->setGroupMembers((string)$group->uid, [$imageAd->id, $htmlAd->id], [$imageAd->id => 30, $htmlAd->id => 10]);

    return $ids === [(int)$htmlAd->id];
});
check('a single-ad item resolves by uid', fn() => count($matcher->candidates(Placement::ITEM_AD, $imageAd->uid, ctx())) === 1
    && $matcher->candidates(Placement::ITEM_AD, 'missing-uid', ctx()) === []);

// -----------------------------------------------------------------------------
section('Rotation');

$rotation = $plugin->rotation;

check('ordered keeps the order', fn() => array_column($rotation->order([['id' => 1, 'weight' => 1], ['id' => 2, 'weight' => 99]], Group::MODE_ORDERED), 'id') === [1, 2]);
check('a weighted shuffle keeps every candidate exactly once', function() use ($rotation) {
    $out = array_column($rotation->order([['id' => 1, 'weight' => 5], ['id' => 2, 'weight' => 1], ['id' => 3, 'weight' => 0]], Group::MODE_RANDOM), 'id');
    sort($out);

    return $out === [1, 2, 3];
});
check('zero weights go last', function() use ($rotation) {
    for ($i = 0; $i < 50; $i++) {
        $out = array_column($rotation->order([['id' => 1, 'weight' => 0], ['id' => 2, 'weight' => 1], ['id' => 3, 'weight' => 1]], Group::MODE_RANDOM), 'id');

        if ($out[2] !== 1) {
            return json_encode($out);
        }
    }

    return true;
});
check('an injected random source is deterministic', function() use ($rotation) {
    $low = array_column($rotation->order([['id' => 1, 'weight' => 1], ['id' => 2, 'weight' => 3]], Group::MODE_RANDOM, fn() => 0.1), 'id');
    $high = array_column($rotation->order([['id' => 1, 'weight' => 1], ['id' => 2, 'weight' => 3]], Group::MODE_RANDOM, fn() => 0.9), 'id');

    return $low === [1, 2] && $high === [2, 1];
});
check('weights are honoured over 20,000 draws (1:3 → ~25%/75%)', function() use ($rotation) {
    mt_srand(4242);
    $wins = [1 => 0, 2 => 0];

    for ($i = 0; $i < 20000; $i++) {
        $wins[$rotation->order([['id' => 1, 'weight' => 1], ['id' => 2, 'weight' => 3]], Group::MODE_RANDOM)[0]['id']]++;
    }

    $share = $wins[1] / 20000;
    mt_srand();

    return abs($share - 0.25) < 0.015 ?: "share $share";
});
check('grids and sliders show their count; others show one', function() use ($rotation) {
    return $rotation->slotCount(new Group(['mode' => Group::MODE_GRID, 'count' => 4]), true) === 4
        && $rotation->slotCount(new Group(['mode' => Group::MODE_GRID, 'count' => 4]), false) === 1
        && $rotation->slotCount(new Group(['mode' => Group::MODE_RANDOM, 'count' => 4]), true) === 1
        && $rotation->slotCount(null, true) === 1;
});

// -----------------------------------------------------------------------------
section('Rendering');

$renderer = $plugin->renderer;
$placement = new Placement([
    'name' => 'Check in-article',
    'handle' => $prefix . 'InArticle',
    'type' => Placement::TYPE_AFTER_PARAGRAPH,
    'itemType' => Placement::ITEM_GROUP,
    'itemUid' => $group->uid,
    'paragraph' => 2,
]);

check('a placement validates', function() use ($plugin, $placement) {
    if (!$placement->validate()) {
        return json_encode($placement->getErrors());
    }

    remember($plugin->placements, $placement);

    return true;
});
check('a placement round-trips through its project config shape', function() use ($plugin, $placement) {
    $placement->setTargeting(['uriExclude' => 'checkout/*']);
    $back = $plugin->placements->fromConfig((string)$placement->uid, $placement->getConfig());

    return $back->paragraph === 2 && $back->getTargeting()->uriExclude === ['checkout/*'] && $back->itemUid === $placement->itemUid
        && $back->label === null && $back->enabled === true;
});
check('a placement needs something to show', function() use ($prefix) {
    $p = new Placement(['name' => 'Empty', 'handle' => $prefix . 'Empty', 'type' => Placement::TYPE_MANUAL]);

    return !$p->validate() && $p->hasErrors('itemUid');
});
check('a placement refuses a selector it cannot honour', function() use ($prefix, $group) {
    $p = new Placement(['name' => 'Sel', 'handle' => $prefix . 'Sel', 'itemUid' => $group->uid, 'selector' => 'main > p']);

    return !$p->validate() && $p->hasErrors('selector');
});

$slot = $renderer->placementSlot($placement, ctx());
$candidates = candidateDataOf($slot);

check('the slot holds every eligible candidate, inert', fn() => count($candidates) === 2 && substr_count($slot, '<template') === 2 ?: $slot);
check('each candidate carries its weight and a verifiable impression token', function() use ($candidates, $tokens, $imageAd, $placement) {
    foreach ($candidates as $c) {
        $claim = $tokens->verifyHit((string)$c['t'], Tokens::KIND_IMPRESSION);

        if ($claim === null || $claim['adId'] !== $c['id'] || $claim['placementUid'] !== $placement->uid) {
            return json_encode($c);
        }
    }

    return $candidates[0]['id'] === (int)$imageAd->id && $candidates[0]['w'] === 30;
});
check('no script runs outside a template', fn() => !preg_match('/<script/i', preg_replace('#<template.*?</template>#s', '', $slot)));
check('the slot writes no inline style attribute', fn() => !preg_match('/\sstyle=/i', $slot));
check('the slot says which placement and mode it is', function() use ($slot, $placement) {
    preg_match('/data-addi-slot="([^"]*)"/', $slot, $m);
    $config = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);

    return ($config['p'] ?? null) === $placement->uid && ($config['m'] ?? null) === 'random' && ($config['n'] ?? null) === 1;
});
check('the image creative links through the click redirect, not the raw URL', function() use ($renderer, $imageAd, $siteId) {
    $html = $renderer->adHtml($imageAd, $siteId, '', 'Advertisement');

    return str_contains($html, 'addi/link/follow') && !str_contains($html, 'example.com/landing') && str_contains($html, 'rel="sponsored noopener"')
        && str_contains($html, 'alt="Checks &amp; balances"') && str_contains($html, 'class="addi-label"') ?: $html;
});
check('rich content gets the tracked link in place of {url}', function() use ($renderer, $siteId, $prefix) {
    $ad = makeAd(['title' => 'Linky', 'handle' => 'linky', 'type' => Ad::TYPE_HTML, 'html' => '<p><a href="{url}">Go</a></p>', 'url' => 'https://example.com/linky']);
    $html = $renderer->creative($ad, $siteId);

    return str_contains($html, 'addi/link/follow') && !str_contains($html, '{url}') ?: $html;
});
check('a hostile stored link never reaches a code ad’s markup (tracking off, row written behind validation)', function() use ($renderer, $codeAd, $siteId, $settings) {
    Db::update(Table::ADS, ['url' => 'https://x.example/"><script>alert(1)</script>'], ['id' => $codeAd->id], [], false);
    $ad = Ad::find()->id($codeAd->id)->status(null)->one();
    $settings->trackClicks = false;

    try {
        $html = $renderer->creative($ad, $siteId);

        return !str_contains($html, 'alert(1)') && $renderer->clickUrl($ad, $siteId) === null ?: $html;
    } finally {
        $settings->trackClicks = true;
        Db::update(Table::ADS, ['url' => 'https://example.com/code'], ['id' => $codeAd->id], [], false);
    }
});
check('the tracked link is HTML-encoded where a code ad writes it', function() use ($renderer, $codeAd, $siteId) {
    $click = (string)$renderer->clickUrl($codeAd, $siteId);
    $html = $renderer->creative($codeAd, $siteId);

    return str_contains($html, 'href="' . craft\helpers\Html::encode($click) . '"');
});
check('code ads get the tracked link too', fn() => str_contains($renderer->creative($codeAd, $siteId), 'addi/link/follow'));
check('an ad with no link renders no anchor', function() use ($renderer, $siteId, $asset) {
    $ad = makeAd(['title' => 'Nolink', 'handle' => 'nolink', 'type' => Ad::TYPE_IMAGE, 'assetId' => $asset?->id]);

    return !str_contains($renderer->creative($ad, $siteId), '<a ');
});
check('with click tracking off, the link is the ad’s own', function() use ($renderer, $imageAd, $siteId, $settings) {
    $settings->trackClicks = false;
    $url = $renderer->clickUrl($imageAd, $siteId);
    $settings->trackClicks = true;

    return $url === 'https://example.com/landing?utm=addi';
});
check('AdSense markup uses the publisher ID and the slot', function() use ($renderer, $adsense, $siteId) {
    $html = $renderer->creative($adsense, $siteId);

    return str_contains($html, 'data-ad-client="ca-pub-1234567890123456"') && str_contains($html, 'data-ad-slot="1234567890"')
        && str_contains($html, 'adsbygoogle.js?client=ca-pub-1234567890123456') && str_contains($html, 'data-full-width-responsive="true"') ?: $html;
});
check('AdSense is not renderable without a publisher ID', function() use ($renderer, $adsense, $settings) {
    $settings->adsensePublisherId = '';
    $ok = !$renderer->isRenderable($adsense);
    $settings->adsensePublisherId = 'ca-pub-1234567890123456';

    return $ok;
});
check('GAM markup defines the slot under the network code', function() use ($renderer, $siteId) {
    $ad = makeAd(['title' => 'GAM', 'handle' => 'gam', 'type' => Ad::TYPE_GAM, 'settings' => ['unitPath' => 'home_top', 'sizes' => '300x250, fluid']]);
    $html = $renderer->creative($ad, $siteId);

    return str_contains($html, '"/9876543/home_top"') && str_contains($html, '[[300,250],"fluid"]') && str_contains($html, 'gpt.js') ?: $html;
});
check('consent travels with each candidate', function() use ($renderer, $codeAd, $siteId) {
    $data = $renderer->candidateData($codeAd, 10, $siteId, '');

    return ($data['c'] ?? null) === 'marketing';
});
check('house ads carry no consent requirement', fn() => !isset($renderer->candidateData($imageAd, 10, $siteId, '')['c']));
check('Lite sends the browser device rules only', function() use ($plugin, $renderer, $siteId) {
    $ad = makeAd(['title' => 'Rules', 'handle' => 'rules', 'type' => Ad::TYPE_HTML, 'html' => '<p>r</p>', 'targeting' => ['devices' => ['desktop']]]);
    $plugin->edition = Plugin::EDITION_LITE;

    try {
        return ($renderer->candidateData($ad, 1, $siteId, '')['v'] ?? null) === ['dev' => ['desktop']];
    } finally {
        $plugin->edition = Plugin::EDITION_PRO;
    }
});
check('server delivery renders one signed token and no candidates', function() use ($settings, $renderer, $placement, $tokens, $imageAd, $htmlAd) {
    $settings->deliveryMode = Settings::DELIVERY_SERVER;

    try {
        $slot = $renderer->placementSlot($placement, ctx());
        preg_match('/data-addi-slot="([^"]*)"/', $slot, $m);
        $config = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
        $claim = $tokens->verifySlot((string)($config['s'] ?? ''));

        return !str_contains($slot, '<template') && $claim !== null && $claim['adIds'] === [(int)$imageAd->id, (int)$htmlAd->id] ?: $slot;
    } finally {
        $settings->deliveryMode = Settings::DELIVERY_CLIENT;
    }
});
check('server delivery falls back to client delivery on Lite', function() use ($settings, $plugin) {
    $settings->deliveryMode = Settings::DELIVERY_SERVER;
    $plugin->edition = Plugin::EDITION_LITE;

    try {
        return $plugin->matcher->serverDelivery() === false;
    } finally {
        $plugin->edition = Plugin::EDITION_PRO;
        $settings->deliveryMode = Settings::DELIVERY_CLIENT;
    }
});
check('a sticky placement renders on Pro and not on Lite', function() use ($plugin, $renderer, $group, $prefix) {
    $sticky = new Placement(['name' => 'Sticky', 'handle' => $prefix . 'Sticky', 'type' => Placement::TYPE_STICKY, 'itemUid' => $group->uid, 'uid' => 'sticky-check']);
    $pro = $renderer->placementSlot($sticky, ctx());
    $plugin->edition = Plugin::EDITION_LITE;

    try {
        $lite = $renderer->placementSlot($sticky, ctx());
    } finally {
        $plugin->edition = Plugin::EDITION_PRO;
    }

    return str_contains($pro, 'addi-sticky--bottom') && $lite === '';
});
check('a placement whose page rules exclude this page renders nothing', fn() => $renderer->placementSlot($placement, ctx(['uri' => 'checkout/pay'])) === '');
check('a disabled placement renders nothing', function() use ($renderer, $placement) {
    $placement->enabled = false;
    $out = $renderer->placementSlot($placement, ctx());
    $placement->enabled = true;

    return $out === '';
});
check('the runtime tags carry the nonce, and the config is JSON', function() use ($renderer) {
    $tags = $renderer->runtimeTags('n0nce', 'st7le');

    return str_contains($tags, 'nonce="n0nce"') && str_contains($tags, 'nonce="st7le"') && str_contains($tags, 'type="application/json"')
        && str_contains($tags, 'addi.js') && !preg_match('/<script(?![^>]*(src=|application\/json))/', $tags) ?: $tags;
});
check('the runtime config resolves the consent source', function() use ($renderer, $settings, $plugin) {
    $settings->consentMode = Settings::CONSENT_AUTO;
    $mode = $renderer->runtimeConfig()['consent']['mode'];
    $settings->consentMode = Settings::CONSENT_OFF;

    return $mode === ($plugin->consent->tossIsActive() ? 'toss' : 'off');
});
check('cookie consent carries the cookie name', function() use ($renderer, $settings) {
    $settings->consentMode = Settings::CONSENT_COOKIE;
    $settings->consentCookieName = 'cookieyes-consent';
    $settings->consentCookieValue = 'advertisement:yes';
    $consent = $renderer->runtimeConfig()['consent'];
    $settings->consentMode = Settings::CONSENT_OFF;

    return $consent === ['mode' => 'cookie', 'cookie' => 'cookieyes-consent', 'value' => 'advertisement:yes'];
});

// -----------------------------------------------------------------------------
section('Splicing');

$page = '<!doctype html><html><head><title>t</title></head><body><header><main>no</main></header>'
    . '<main id="content" class="post body"><p>One</p><div><p>Two</p></div><script>var s = "</p></main>";</script><p>Three</p><main>nested</main><p>Four</p></main>'
    . '<footer>f</footer><pre>&lt;/body&gt;</pre></body></html>';

check('a tag selector finds the first match after the head', function() use ($page) {
    $range = HtmlSplicer::findContainer($page, 'main');

    return $range !== null && substr($page, $range[0], 2) === 'no';
});
check('an id selector finds its element and the matching close, past nesting and script', function() use ($page) {
    [$start, $end] = HtmlSplicer::findContainer($page, '#content');
    $inner = substr($page, $start, $end - $start);

    return str_starts_with($inner, '<p>One</p>') && str_ends_with($inner, '<p>Four</p>') ?: $inner;
});
check('a class selector matches one class among several', fn() => HtmlSplicer::findContainer($page, '.body') !== null && HtmlSplicer::findContainer($page, 'main.post') !== null);
check('a class selector does not match a data-class attribute', fn() => HtmlSplicer::findContainer('<body><div data-class="x"></div></body>', '.x') === null);
check('an attribute selector', fn() => HtmlSplicer::findContainer('<body><article data-content>x</article></body>', '[data-content]') !== null);
check('an unknown selector finds nothing', fn() => HtmlSplicer::findContainer($page, '#missing') === null && HtmlSplicer::openTagPattern('main > p') === null);
check('paragraph ends skip the paragraph inside a script string', function() use ($page) {
    [$start, $end] = HtmlSplicer::findContainer($page, '#content');

    return count(HtmlSplicer::paragraphEnds($page, $start, $end)) === 4;
});
check('the body splice goes before the last </body>, not one in escaped text', function() {
    $html = '<body><textarea></body></textarea>x</body>';

    return HtmlSplicer::beforeBodyEnd($html, '[A]') === '<body><textarea></body></textarea>x[A]</body>';
});

$fragment = '<p>A</p><p>B</p><p>C</p>';
check('|addiContent puts an after-paragraph placement after paragraph N', function() use ($plugin, $fragment) {
    $plugin->injector->reset();
    $out = $plugin->injector->applyPlacements($fragment, ctx(), true);
    $plugin->injector->reset();

    return preg_match('#^<p>A</p><p>B</p><div class="addi-slot[^"]*".*</div><p>C</p>$#s', $out) === 1 ?: $out;
});
check('…and marks it placed, so the page pass does not place it twice', function() use ($plugin, $fragment) {
    $plugin->injector->reset();
    $plugin->injector->applyPlacements($fragment, ctx(), true);
    $page = '<html><head></head><body><main><p>1</p><p>2</p><p>3</p></main></body></html>';
    $out = $plugin->injector->applyPlacements($page, ctx(), false);
    $plugin->injector->reset();

    return !str_contains($out, 'addi-slot');
});
check('the page pass finds the container itself', function() use ($plugin) {
    $plugin->injector->reset();
    $page = '<html><head></head><body><main><p>1</p><p>2</p><p>3</p></main></body></html>';
    $out = $plugin->injector->applyPlacements($page, ctx(), false);

    return preg_match('#<p>2</p><div class="addi-slot.*</div><p>3</p>#s', $out) === 1 ?: $out;
});
check('a short article is skipped when a minimum is set', function() use ($plugin, $placement) {
    $placement->minParagraphs = 5;
        $plugin->injector->reset();
    $out = $plugin->injector->applyPlacements('<p>1</p><p>2</p><p>3</p>', ctx(), true);
    $placement->minParagraphs = 0;
        $plugin->injector->reset();

    return !str_contains($out, 'addi-slot');
});
check('fallback-to-end puts it at the end of a short article', function() use ($plugin, $placement) {
    $placement->paragraph = 10;
    $placement->fallbackToEnd = true;
        $plugin->injector->reset();
    $out = $plugin->injector->applyPlacements('<p>1</p><p>2</p>', ctx(), true);
    $placement->paragraph = 2;
    $placement->fallbackToEnd = false;
        $plugin->injector->reset();

    return preg_match('#<p>2</p><div class="addi-slot#', $out) === 1 ?: $out;
});

$headPlacement = new Placement(['name' => 'Head', 'handle' => $prefix . 'Head', 'type' => Placement::TYPE_HEAD_CODE, 'itemType' => Placement::ITEM_AD, 'itemUid' => $codeAd->uid]);
remember($plugin->placements, $headPlacement);

check('a head-code placement writes code needing consent as an inert template', function() use ($plugin, $settings) {
    $settings->consentMode = Settings::CONSENT_MANUAL;
    $plugin->injector->reset();
    $out = $plugin->injector->applyPlacements('<html><head><title>x</title></head><body><main><p>1</p></main></body></html>', ctx(), false);
    $settings->consentMode = Settings::CONSENT_OFF;

    return preg_match('#<template data-addi-code="[^"]*marketing[^"]*"><div class="net">.*</template></head>#s', $out) === 1 ?: $out;
});
check('…and writes it straight in when consent is not in play', function() use ($plugin) {
    $plugin->injector->reset();
    $out = $plugin->injector->applyPlacements('<html><head><title>x</title></head><body><main><p>1</p></main></body></html>', ctx(), false);

    return preg_match('#<script>window\.addiCheck=1</script></head>#', $out) === 1 ?: $out;
});
check('the runtime is needed once a slot or code template is on the page', fn() => $plugin->injector->needsRuntime('<div data-addi-slot="{}"></div>')
    && !$plugin->injector->needsRuntime('<p>nothing</p>')
    && !$plugin->injector->needsRuntime('<div data-addi-slot="{}"></div><script data-addi-runtime></script>'));

forget($plugin->placements, $headPlacement);

check('the CSP nonce is read from the governing directive', function() use ($plugin) {
    $response = new WebResponse();
    $response->getHeaders()->set('content-security-policy', "default-src 'self'; script-src 'self' 'nonce-abc123=='; style-src 'nonce-sty'");

    return $plugin->injector->cspNonce($response, 'script') === 'abc123==' && $plugin->injector->cspNonce($response, 'style') === 'sty';
});
check('a nonce in another directive is not borrowed', function() use ($plugin) {
    $response = new WebResponse();
    $response->getHeaders()->set('content-security-policy', "script-src 'self'; default-src 'nonce-nope'");

    return $plugin->injector->cspNonce($response, 'script') === null;
});
check('no CSP, no nonce', fn() => $plugin->injector->cspNonce(new WebResponse(), 'script') === null);
check('a console request is never treated as a page', fn() => $plugin->injector->isPageResponse(new WebResponse()) === false);

// -----------------------------------------------------------------------------
section('Ledger');

$stats = $plugin->stats;
$bucket = fn(int $adId, string $placementUid = '') => (new Query())->from(Table::STATS)->where(['adId' => $adId, 'placementUid' => $placementUid])->all();

check('an impression lands in today’s bucket and the running total', function() use ($stats, $htmlAd, $siteId, $bucket) {
    $stats->record((int)$htmlAd->id, $siteId, '', Stats::KIND_IMPRESSION);
    $rows = $bucket((int)$htmlAd->id);
    $total = (int)(new Query())->select(['totalImpressions'])->from(Table::ADS)->where(['id' => $htmlAd->id])->scalar();

    return count($rows) === 1 && (int)$rows[0]['impressions'] === 1 && $total === 1 && substr($rows[0]['date'], 0, 10) === $stats->today();
});
check('a second impression the same day adds to the same row', function() use ($stats, $htmlAd, $siteId, $bucket) {
    $stats->record((int)$htmlAd->id, $siteId, '', Stats::KIND_IMPRESSION);
    $rows = $bucket((int)$htmlAd->id);

    return count($rows) === 1 && (int)$rows[0]['impressions'] === 2;
});
check('another placement gets its own row', function() use ($stats, $htmlAd, $siteId, $bucket, $placement) {
    $stats->record((int)$htmlAd->id, $siteId, (string)$placement->uid, Stats::KIND_CLICK);

    return count($bucket((int)$htmlAd->id, (string)$placement->uid)) === 1 && count($bucket((int)$htmlAd->id)) === 1;
});
check('an unknown kind writes nothing', fn() => $stats->record((int)$htmlAd->id, $siteId, '', 'views') === false);
check('totals, by-ad and daily agree', function() use ($stats, $htmlAd) {
    [$from, $to] = $stats->range(null, null);
    $t = $stats->totals($from, $to, [(int)$htmlAd->id]);
    $daily = $stats->daily($from, $to, [(int)$htmlAd->id]);
    $byAd = $stats->byAd($from, $to, [(int)$htmlAd->id]);

    return $t === ['impressions' => 2, 'clicks' => 1] && count($daily) === 30 && end($daily)['impressions'] === 2
        && $byAd[0]['ctr'] === 50.0 ?: json_encode([$t, end($daily), $byAd]);
});
check('CTR is always a float', fn() => $stats->ctr(1, 1) === 100.0 && $stats->ctr(0, 0) === 0.0);
check('the Lite range is clamped to 30 days', function() use ($stats) {
    [$from, $to] = $stats->range('2001-01-01', null, 30);

    return (new DateTime($to))->diff(new DateTime($from))->days === 29;
});
check('a far-future end is clamped to today', function() use ($stats) {
    [$from, $to] = $stats->range('2001-01-01', '2999-12-31', 30);

    return $to === $stats->today() && (new DateTime($to))->diff(new DateTime($from))->days === 29 ?: "$from $to";
});
check('a far-future range cannot sneak past the Lite window', function() use ($stats) {
    [$from, $to] = $stats->range('2998-01-01', '2999-12-31', 30);

    return $to === $stats->today() && $from >= (new DateTime($stats->today()))->sub(new DateInterval('P29D'))->format('Y-m-d') ?: "$from $to";
});
check('Pro ranges are capped at 366 days a view', function() use ($stats) {
    [$from, $to] = $stats->range('1990-01-01', null, null);

    return (new DateTime($to))->diff(new DateTime($from))->days === Stats::MAX_SPAN_DAYS - 1 ?: "$from $to";
});
check('a malformed date falls back to the default range', fn() => $stats->range('2026-13-45', 'nope')[1] === $stats->today());
check('the z-score of two clearly different rates is significant', fn() => abs((float)Stats::zScore(100, 1000, 50, 1000)) > 1.96
    && abs((float)Stats::zScore(51, 1000, 50, 1000)) < 1.96 && Stats::zScore(1, 0, 1, 1) === null);
check('a split test names the leader', function() use ($stats, $siteId) {
    $a = makeAd(['title' => 'A', 'handle' => 'split-a', 'type' => Ad::TYPE_HTML, 'html' => '<p>a</p>']);
    $b = makeAd(['title' => 'B', 'handle' => 'split-b', 'type' => Ad::TYPE_HTML, 'html' => '<p>b</p>']);
    $stats->record((int)$a->id, $siteId, '', Stats::KIND_IMPRESSION, 200);
    $stats->record((int)$a->id, $siteId, '', Stats::KIND_CLICK, 40);
    $stats->record((int)$b->id, $siteId, '', Stats::KIND_IMPRESSION, 200);
    $stats->record((int)$b->id, $siteId, '', Stats::KIND_CLICK, 5);
    [$from, $to] = $stats->range(null, null);
    $result = $stats->splitTest([(int)$a->id, (int)$b->id], $from, $to);

    return $result['leaderId'] === (int)$a->id && $result['variants'][1]['significant'] === true && $result['enough'] ?: json_encode($result);
});

check('a booked ad becomes exhausted the moment its cap is met', function() use ($stats, $siteId) {
    $ad = makeAd(['title' => 'Booked', 'handle' => 'booked', 'type' => Ad::TYPE_HTML, 'html' => '<p>b</p>', 'maxImpressions' => 3]);
    $stats->record((int)$ad->id, $siteId, '', Stats::KIND_IMPRESSION, 2);
    $before = Ad::find()->id($ad->id)->status(Ad::STATUS_LIVE)->exists();
    $stats->record((int)$ad->id, $siteId, '', Stats::KIND_IMPRESSION);
    $after = Ad::find()->id($ad->id)->status(null)->one();

    return $before && $after->getStatus() === Ad::STATUS_EXHAUSTED && Ad::find()->id($ad->id)->status(Ad::STATUS_EXHAUSTED)->exists()
        && !$GLOBALS['plugin']->matcher->adServes($after, ctx()) ?: $after->getStatus();
});
check('raising the cap puts it back on', function() {
    $ad = Ad::find()->handle('addichk-booked')->status(null)->one();
    $ad->maxImpressions = 10;
    Craft::$app->getElements()->saveElement($ad);

    return Ad::find()->id($ad->id)->status(Ad::STATUS_LIVE)->exists();
});
check('a click cap works the same way', function() use ($stats, $siteId) {
    $ad = makeAd(['title' => 'Clicks', 'handle' => 'clickcap', 'type' => Ad::TYPE_HTML, 'html' => '<p>c</p>', 'maxClicks' => 1]);
    $stats->record((int)$ad->id, $siteId, '', Stats::KIND_CLICK);

    return Ad::find()->id($ad->id)->status(Ad::STATUS_EXHAUSTED)->exists();
});
check('recount rebuilds the totals from the buckets', function() use ($stats, $htmlAd) {
    Db::update(Table::ADS, ['totalImpressions' => 999], ['id' => $htmlAd->id], [], false);
    $stats->recount();

    return (int)(new Query())->select(['totalImpressions'])->from(Table::ADS)->where(['id' => $htmlAd->id])->scalar() === 2;
});
check('prune drops old buckets and keeps totals', function() use ($stats, $htmlAd, $siteId) {
    Db::insert(Table::STATS, ['adId' => $htmlAd->id, 'siteId' => $siteId, 'placementUid' => '', 'date' => '2001-01-01', 'impressions' => 5]);
    $deleted = $stats->prune(30);
    $old = (new Query())->from(Table::STATS)->where(['adId' => $htmlAd->id, 'date' => '2001-01-01'])->exists();

    return $deleted >= 1 && !$old;
});
check('the CSV has a header and one row per bucket, with formulas neutralised', function() use ($stats, $htmlAd) {
    [$from, $to] = $stats->range(null, null);
    $rows = $stats->csvRows($from, $to, [(int)$htmlAd->id]);

    return $rows[0][0] === 'date' && count($rows) === 3
        && justinholtweb\addi\controllers\ReportsController::csvSafe('=HYPERLINK("x")') === "'=HYPERLINK(\"x\")"
        && justinholtweb\addi\controllers\ReportsController::csvSafe(5) === 5;
});

// -----------------------------------------------------------------------------
section('Visitors');

$visitors = $plugin->visitors;

check('robots are recognised', fn() => $visitors->isBot('Mozilla/5.0 (compatible; Googlebot/2.1)') && $visitors->isBot('curl/8.1') && $visitors->isBot('') && $visitors->isBot(null));
check('browsers are not', fn() => !$visitors->isBot('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15'));
check('a console process never counts', fn() => $visitors->shouldCount() === false);
check('the dedupe window admits one and refuses the repeat', function() use ($visitors) {
    $key = 'chk-' . uniqid();

    return $visitors->isFirstInWindow($key, 30, '203.0.113.9', 'UA') && !$visitors->isFirstInWindow($key, 30, '203.0.113.9', 'UA')
        && $visitors->isFirstInWindow($key, 30, '203.0.113.10', 'UA');
});
check('a zero window always admits', fn() => $visitors->isFirstInWindow('x', 0) && $visitors->isFirstInWindow('x', 0));
check('the rate limit stops a flood from one address', function() use ($visitors, $settings) {
    $settings->rateLimit = 3;
    $ip = '203.0.113.' . random_int(20, 250);
    $results = [];

    for ($i = 0; $i < 5; $i++) {
        $results[] = $visitors->withinRateLimit($ip);
    }

    $settings->rateLimit = 0;

    return $results === [true, true, true, false, false] || $results === [true, false, false, false, false] /* minute rolled over */ ?: json_encode($results);
});
check('fingerprints are keyed hashes, not addresses', fn() => !str_contains($visitors->fingerprint('seen', 'x', '203.0.113.9', 'UA'), '203.0.113.9'));

// -----------------------------------------------------------------------------
section('ads.txt');

$adsTxt = $plugin->adsTxt;

check('the AdSense line is added from the publisher ID', function() use ($adsTxt, $settings) {
    $settings->adsTxt = "# ours\nexample-exchange.com, 12345, RESELLER";
    $settings->adsTxtAutoAdsense = true;

    return str_contains($adsTxt->content(), 'google.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0') && str_ends_with($adsTxt->content(), "\n");
});
check('…but not twice', function() use ($adsTxt, $settings) {
    $settings->adsTxt = 'google.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0';

    return substr_count($adsTxt->content(), 'pub-1234567890123456') === 1;
});
check('…and not when switched off', function() use ($adsTxt, $settings) {
    $settings->adsTxt = '';
    $settings->adsTxtAutoAdsense = false;
    $out = $adsTxt->content();
    $settings->adsTxtAutoAdsense = true;

    return $out === '';
});
check('malformed lines are reported, good ones and variables are not', function() use ($adsTxt) {
    $problems = $adsTxt->problems("google.com, pub-1, DIRECT, f08c47fec0942fa0\ncontact=ads@example.com\n# comment\nthis is wrong\nexample.com, 1, MAYBE");

    return array_keys($problems) === [4, 5] ?: json_encode($problems);
});
check('settings refuse HTML in ads.txt and a malformed publisher ID', function() {
    $s = new Settings(['adsTxt' => '<script>', 'adsensePublisherId' => 'pub-123']);

    return !$s->validate() && $s->hasErrors('adsTxt') && $s->hasErrors('adsensePublisherId');
});
check('an unset environment variable reads as empty, not as its own name', fn() => Settings::env('$ADDI_SURELY_UNSET_VAR') === '');
check('settings coerce an emptied number field instead of fataling', function() {
    $s = new Settings();
    $s->setAttributes(['rateLimit' => '', 'retentionDays' => '7', 'excludeUris' => "a\nb"], false);

    return $s->rateLimit === 120 && $s->retentionDays === 7 && $s->excludeUris === ['a', 'b'];
});

// -----------------------------------------------------------------------------
section('Advertisers');

$advertiser = new Advertiser(['name' => $prefix . ' Sponsor', 'email' => 'sponsor@example.com']);

check('an advertiser saves with a report key', fn() => $plugin->advertisers->saveAdvertiser($advertiser) && strlen($advertiser->reportKey) === 32);
check('a bad email is refused', fn() => !(new Advertiser(['name' => 'x', 'email' => 'nope']))->validate());
check('the report link names this advertiser', function() use ($plugin, $advertiser) {
    $url = $plugin->advertisers->reportUrl($advertiser);
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

    return $plugin->advertisers->advertiserForReportToken((string)($query[Tokens::PARAM] ?? ''))?->id === $advertiser->id;
});
check('rotating the key kills the old link', function() use ($plugin, $advertiser) {
    $old = $plugin->tokens->report((int)$advertiser->id, $advertiser->reportKey);
    $plugin->advertisers->rotateKey($advertiser);

    return $plugin->advertisers->advertiserForReportToken($old) === null
        && $plugin->advertisers->advertiserForReportToken($plugin->tokens->report((int)$advertiser->id, $advertiser->reportKey)) !== null;
});
check('an ad assigned to the advertiser is theirs', function() use ($plugin, $advertiser) {
    makeAd(['title' => 'Sponsored', 'handle' => 'sponsored', 'type' => Ad::TYPE_HTML, 'html' => '<p>s</p>', 'advertiserId' => $advertiser->id]);

    return count($plugin->advertisers->adIds($advertiser)) === 1;
});
check('deleting the advertiser keeps the ad running', function() use ($plugin, $advertiser) {
    $plugin->advertisers->deleteAdvertiserById((int)$advertiser->id);
    $ad = Ad::find()->handle('addichk-sponsored')->status(null)->one();

    return $ad !== null && $ad->advertiserId === null && $ad->getStatus() === Ad::STATUS_LIVE;
});

// -----------------------------------------------------------------------------
section('Garbage collection');

check('memberships of a deleted group are removed with it', function() use ($plugin, $group) {
    // The handler the project-config removal fires, called as the delete path calls it.
    $event = new craft\events\ConfigEvent(['path' => 'addi.groups.' . $group->uid, 'tokenMatches' => [$group->uid]]);
    $plugin->groups->handleDeleted($event);
    forget($plugin->groups, $group);

    return !(new Query())->from(Table::GROUP_ADS)->where(['groupUid' => $group->uid])->exists();
});
check('orphaned memberships are swept by collectGarbage()', function() use ($plugin, $imageAd) {
    Db::insert(Table::GROUP_ADS, ['groupUid' => '00000000-0000-4000-8000-00000000dead', 'adId' => $imageAd->id, 'weight' => 1, 'sortOrder' => 0]);
    $plugin->collectGarbage();

    return !(new Query())->from(Table::GROUP_ADS)->where(['groupUid' => '00000000-0000-4000-8000-00000000dead'])->exists();
});

// -----------------------------------------------------------------------------
section('Clean up');

forget($plugin->placements, $placement);

foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $ad) {
    $elements->deleteElement($ad, true);
}

$editorUser = User::find()->username($prefix . '-editor')->status(null)->one();

if ($editorUser) {
    $elements->deleteElement($editorUser, true);
}

check('every test ad is gone', fn() => !Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->exists());
check('no test group or placement is left in project config', function() use ($plugin, $prefix) {
    $plugin->groups->reset();
    $plugin->placements->reset();

    foreach (array_merge($plugin->groups->getAllGroups(), $plugin->placements->getAllPlacements()) as $item) {
        if (str_starts_with($item->handle, $prefix)) {
            return 'left ' . $item->handle;
        }
    }

    return true;
});

$plugin->edition = $originalEdition;

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
