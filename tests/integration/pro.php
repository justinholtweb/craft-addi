<?php
/**
 * Checks for the Pro additions: geo database, overlays, refresh, AMP, emailed reports and ad
 * packages sold through Commerce.
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-addi/tests/integration/pro.php
 *
 * Same rules as checks.php: settings and the edition change in memory only, groups and
 * placements go into the services' memos (never project config), fixtures carry the `addipro`
 * prefix and a crashed run is swept first. Mail goes to Yii's file transport, never out.
 * The Commerce section places a real order (a test gateway, no payment) and deletes it again.
 */

$root = '/var/www/html';
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use justinholtweb\addi\commerce\AdPackage;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Advertiser;
use justinholtweb\addi\models\Context;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\models\Targeting;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;
use justinholtweb\addi\services\Amp;
use justinholtweb\addi\services\Geo;
use justinholtweb\addi\services\Reports;
use justinholtweb\addi\services\Tokens;

$passed = 0;
$failed = 0;
$prefix = 'addipro';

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

function remember(object $service, object $model): void
{
    $model->uid ??= StringHelper::UUID();
    $method = $service instanceof justinholtweb\addi\services\Groups ? 'getAllGroups' : 'getAllPlacements';
    $all = array_values(array_filter($service->$method(), fn($m) => $m->uid !== $model->uid));
    $all[] = $model;
    (new ReflectionProperty($service, 'memo'))->setValue($service, $all);
}

function ctx(array $overrides = []): Context
{
    $site = Craft::$app->getSites()->getPrimarySite();

    return new Context(
        siteId: (int)$site->id,
        siteUid: (string)$site->uid,
        uri: $overrides['uri'] ?? 'blog/hello',
        country: $overrides['country'] ?? null,
        user: null,
        userKnown: true,
        region: $overrides['region'] ?? null,
        ip: $overrides['ip'] ?? null,
    );
}

function makeAd(array $attributes): Ad
{
    global $elements, $prefix;

    $ad = new Ad();
    $ad->title = $attributes['title'] ?? 'Pro check ad';
    $ad->handle = $prefix . '-' . ($attributes['handle'] ?? substr(md5(uniqid('', true)), 0, 8));
    unset($attributes['title'], $attributes['handle']);

    foreach ($attributes as $key => $value) {
        match ($key) {
            'targeting' => $ad->setTargeting($value),
            'settings' => $ad->setSettings($value),
            'groups' => $ad->setGroupWeights($value),
            default => $ad->$key = $value,
        };
    }

    if (!$elements->saveElement($ad)) {
        throw new RuntimeException('Could not save ad: ' . json_encode($ad->getErrors()));
    }

    return $ad;
}

/** A real image file of the given size, for upload checks. */
function pngFile(int $w, int $h): string
{
    $path = Craft::$app->getPath()->getTempPath() . '/addipro-' . bin2hex(random_bytes(4)) . '.png';
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 33, 140, 126));
    imagepng($img, $path);
    imagedestroy($img);

    return $path;
}

$plugin = Plugin::getInstance();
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
$settings->consentMode = Settings::CONSENT_OFF;
$settings->adsensePublisherId = 'ca-pub-1234567890123456';
$settings->gamNetworkCode = '9876543';
$settings->adLabel = 'Advertisement';
$settings->lazyLoad = false;
$settings->adblockDetection = false;
$settings->geoDatabasePath = '/nonexistent/addi.mmdb';
$settings->orderNotifyEmails = 'ops@example.com';

// Mail stays on disk.
$mailer = Craft::$app->getMailer();
$mailer->useFileTransport = true;
$mailer->fileTransportPath = Craft::$app->getPath()->getTempPath() . '/addipro-mail';
craft\helpers\FileHelper::removeDirectory($mailer->fileTransportPath);

function mails(): array
{
    $dir = Craft::$app->getMailer()->fileTransportPath;

    return is_dir($dir) ? array_map('file_get_contents', glob($dir . '/*.eml') ?: []) : [];
}

echo "Addi Pro feature checks\n";

// Sweep a crashed run.
foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $stale) {
    $elements->deleteElement($stale, true);
}

Db::delete(Table::ADVERTISERS, ['like', 'email', $prefix . '%', false]);

// A group to put things in.
$asset = Asset::find()->kind('image')->one();
$group = new Group(['name' => 'Pro check', 'handle' => $prefix . 'Group', 'mode' => Group::MODE_RANDOM]);
remember($plugin->groups, $group);

// -----------------------------------------------------------------------------
section('Edition');

check('every new feature is Pro only', function() {
    foreach (['allowsGeoDatabase', 'allowsEmailReports', 'allowsAmp', 'allowsRefresh', 'allowsOverlays', 'allowsCommerce'] as $m) {
        if (Edition::$m(false) || !Edition::$m(true)) {
            return $m;
        }
    }

    return true;
});

// -----------------------------------------------------------------------------
section('Geo');

check('a City record gives country and ISO 3166-2 region', fn() =>
    Geo::parseRecord(['country' => ['iso_code' => 'US'], 'subdivisions' => [['iso_code' => 'CA']]]) === ['country' => 'US', 'region' => 'US-CA']);
check('a Country record gives no region', fn() =>
    Geo::parseRecord(['country' => ['iso_code' => 'DE']]) === ['country' => 'DE', 'region' => null]);
check('registered country is the fallback', fn() =>
    Geo::parseRecord(['registered_country' => ['iso_code' => 'FR']])['country'] === 'FR');
check('junk in a record is not trusted', fn() =>
    Geo::parseRecord(['country' => ['iso_code' => '<x>'], 'subdivisions' => [['iso_code' => 'CA']]]) === ['country' => null, 'region' => null]);
check('no database means no answer, quietly', fn() => $plugin->geo->lookup('8.8.8.8') === null && !$plugin->geo->status()['ok']);
check('private addresses are never looked up', fn() => $plugin->geo->lookup('192.168.1.10') === null && $plugin->geo->lookup('127.0.0.1') === null);
check('the header country wins over the database', fn() => ctx(['country' => 'CA', 'ip' => '8.8.8.8'])->country() === 'CA');
check('region rules validate and normalise', function() {
    $t = Targeting::fromArray(['regions' => 'us-ca, de-by']);
    $bad = Targeting::fromArray(['regions' => 'California']);

    return $t->validate() && $t->regions === ['US-CA', 'DE-BY'] && !$bad->validate();
});
check('region targeting matches on Pro', function() use ($plugin) {
    $t = Targeting::fromArray(['regions' => 'US-CA']);

    return $plugin->matcher->accountMatches($t, ctx(['region' => 'US-CA']), true)
        && !$plugin->matcher->accountMatches($t, ctx(['region' => 'US-NY']), true)
        && !$plugin->matcher->accountMatches($t, ctx(), true);
});
check('a region rule is a Pro condition (fails closed on Lite)', fn() =>
    Targeting::fromArray(['regions' => 'US-CA'])->usesProConditions() && Targeting::fromArray(['regions' => 'US-CA'])->usesAccountConditions());
check('regions survive the project-config round trip', fn() =>
    Targeting::fromArray(Targeting::fromArray(['regions' => 'GB-ENG'])->toArray())->regions === ['GB-ENG']);
check('the update command refuses without credentials', function() use ($plugin) {
    try {
        $plugin->geo->update('', '');
    } catch (RuntimeException) {
        return true;
    }

    return 'no exception';
});

// -----------------------------------------------------------------------------
section('Overlays and refresh');

$houseAd = $asset ? makeAd(['title' => 'House', 'handle' => 'house', 'type' => Ad::TYPE_IMAGE, 'assetId' => $asset->id, 'url' => 'https://example.com/house', 'groups' => [$group->uid => 10]]) : null;
$plugin->ads->resetMemo();

check('a test image asset exists in the harness', fn() => $asset !== null ? true : 'no image asset to use');

$popup = new Placement(['name' => 'Popup', 'handle' => $prefix . 'Popup', 'type' => Placement::TYPE_POPUP, 'itemType' => 'group', 'itemUid' => $group->uid, 'trigger' => 'scroll', 'triggerScroll' => 40, 'overlayHours' => 12]);
$layer = new Placement(['name' => 'Layer', 'handle' => $prefix . 'Layer', 'type' => Placement::TYPE_LAYER, 'itemType' => 'group', 'itemUid' => $group->uid, 'layerPosition' => 'bottom-left', 'trigger' => 'delay', 'triggerDelay' => 3]);
$peel = new Placement(['name' => 'Peel', 'handle' => $prefix . 'Peel', 'type' => Placement::TYPE_PEEL, 'itemType' => 'group', 'itemUid' => $group->uid, 'peelCorner' => 'top-left', 'trigger' => 'exit']);
$refreshing = new Placement(['name' => 'Refreshing', 'handle' => $prefix . 'Refresh', 'type' => Placement::TYPE_MANUAL, 'itemType' => 'group', 'itemUid' => $group->uid, 'refreshSeconds' => 45, 'refreshMax' => 4]);

foreach ([$popup, $layer, $peel, $refreshing] as $p) {
    remember($plugin->placements, $p);
}

function slotConfig(string $html): array
{
    preg_match('/data-addi-slot="([^"]*)"/', $html, $m);

    return json_decode(html_entity_decode($m[1] ?? '{}', ENT_QUOTES), true) ?: [];
}

check('overlay placements validate', fn() => $popup->validate() && $layer->validate() && $peel->validate() ? true : json_encode([$popup->getErrors(), $layer->getErrors(), $peel->getErrors()]));
check('a popup renders hidden, with its trigger and cap', function() use ($plugin, $popup) {
    $html = $plugin->renderer->placementSlot($popup, ctx());
    $cfg = slotConfig($html);

    return str_contains($html, ' hidden') && str_contains($html, 'addi-popup')
        && ($cfg['ov'] ?? null) == ['k' => 'popup', 'tr' => 'scroll', 'tv' => 40, 'h' => 12, 'u' => substr((string)$popup->uid, 0, 8)]
        ?: $html;
});
check('a layer carries its position class and delay', function() use ($plugin, $layer) {
    $html = $plugin->renderer->placementSlot($layer, ctx());

    return str_contains($html, 'addi-layer--bottom-left') && slotConfig($html)['ov']['tv'] === 3 ?: $html;
});
check('a peel always arms on load (its corner is the trigger)', function() use ($plugin, $peel) {
    $html = $plugin->renderer->placementSlot($peel, ctx());

    return str_contains($html, 'addi-peel--top-left') && slotConfig($html)['ov']['tr'] === 'load' ?: $html;
});
check('overlays are spliced before </body>', function() use ($plugin, $popup) {
    $page = '<html><body><main><p>a</p></main><footer>f</footer></body></html>';
    $out = $plugin->injector->applyPlacements($page, ctx(), false);
    $pos = strpos($out, 'addi-popup');

    return $pos !== false && $pos > strpos($out, '</footer>') && $pos < strpos($out, '</body>') ?: $out;
});
check('overlays need Pro to be what they mean', function() use ($plugin, $popup) {
    $plugin->edition = Plugin::EDITION_LITE;
    $html = $plugin->renderer->placementSlot($popup, ctx());
    $plugin->edition = Plugin::EDITION_PRO;

    return $html === '' && $popup->usesPro() ?: $html;
});
check('a refreshing slot carries its interval and limit', fn() => (slotConfig($plugin->renderer->placementSlot($refreshing, ctx()))['rf'] ?? null) === [45, 4]);
check('refresh drops harmlessly on Lite', function() use ($plugin, $refreshing) {
    $plugin->edition = Plugin::EDITION_LITE;
    $cfg = slotConfig($plugin->renderer->placementSlot($refreshing, ctx()));
    $plugin->edition = Plugin::EDITION_PRO;

    return !isset($cfg['rf']) && $cfg !== [] ?: json_encode($cfg);
});
check('refresh faster than 30 seconds is refused', function() {
    $p = new Placement(['name' => 'x', 'handle' => 'addiproFast', 'type' => 'manual', 'itemType' => 'group', 'itemUid' => 'x', 'refreshSeconds' => 10]);
    $p->validate();

    return $p->hasErrors('refreshSeconds');
});
check('network candidates say what they are; house ads do not', function() use ($plugin, $houseAd, $siteId) {
    $adsense = new Ad(['id' => 999999, 'type' => Ad::TYPE_ADSENSE]);

    return ($plugin->renderer->candidateData($adsense, 1, $siteId, '')['k'] ?? null) === 'adsense'
        && !isset($plugin->renderer->candidateData($houseAd, 1, $siteId, '')['k']);
});
check('unknown trigger values are refused', function() {
    $p = new Placement(['name' => 'x', 'handle' => 'addiproBad', 'type' => 'popup', 'itemType' => 'group', 'itemUid' => 'x', 'trigger' => 'whenever']);
    $p->validate();

    return $p->hasErrors('trigger');
});
check('the runtime knows overlays, refresh and AdSense', function() {
    $js = file_get_contents(dirname(__DIR__, 2) . '/src/web/assets/runtime/dist/addi.js');

    return str_contains($js, 'function armOverlay') && str_contains($js, 'function refreshSlot') && str_contains($js, "c.k !== 'adsense'");
});

// -----------------------------------------------------------------------------
section('AMP');

$visitorAd = $asset ? makeAd(['title' => 'Mobile only', 'handle' => 'mobile', 'type' => Ad::TYPE_IMAGE, 'assetId' => $asset->id, 'width' => 300, 'height' => 250, 'url' => 'https://example.com/m', 'targeting' => ['devices' => ['mobile']]]) : null;
$htmlAd = makeAd(['title' => 'Rich', 'handle' => 'rich', 'type' => Ad::TYPE_HTML, 'html' => '<p>Hello</p>']);
$gamAd = makeAd(['title' => 'GAM', 'handle' => 'gam', 'type' => Ad::TYPE_GAM, 'settings' => ['unitPath' => 'sidebar', 'sizes' => '300x250, 300x600'], 'consent' => 'marketing']);

check('AMP documents are recognised', fn() => Amp::isAmpDocument('<!doctype html><html amp lang="en"><head>')
    && Amp::isAmpDocument('<html ⚡>') && !Amp::isAmpDocument('<html lang="en" class="amp-free">') && !Amp::isAmpDocument('<html data-x="amp">'));
check('the injector leaves AMP pages alone', function() use ($plugin) {
    $request = Craft::$app->getRequest();
    $page = '<!doctype html><html amp><head></head><body><main><p>a</p><p>b</p></main></body></html>';

    return Amp::isAmpDocument($page) && !str_contains($plugin->injector->applyPlacements($page, ctx(), false), 'data-addi-runtime');
});
check('ads with visitor rules are left out of AMP', fn() => $visitorAd !== null && !$plugin->amp->ampable($visitorAd));
check('rich-content ads have no AMP form', fn() => !$plugin->amp->ampable($htmlAd));
check('an image ad becomes a linked amp-img with viewable counting', function() use ($plugin, $houseAd, $siteId) {
    $html = $plugin->amp->adMarkup($houseAd, $siteId, '', 'Advertisement');

    return str_contains($html, '<amp-img') && str_contains($html, 'layout="responsive"') && str_contains($html, 'addi%2Flink%2Ffollow') === false
        && str_contains($html, '<amp-analytics>') && str_contains($html, 'visiblePercentageMin') && str_contains($html, 'addiToken%5B%5D=')
        && !str_contains($html, '<script src') ?: $html;
});
check('a GAM ad becomes amp-ad doubleclick with multi-size and consent blocking', function() use ($plugin, $gamAd, $siteId) {
    $plugin->getSettings()->consentMode = Settings::CONSENT_TCF;
    $html = $plugin->amp->adMarkup($gamAd, $siteId);
    $plugin->getSettings()->consentMode = Settings::CONSENT_OFF;

    return str_contains($html, 'type="doubleclick"') && str_contains($html, 'data-slot="/9876543/sidebar"')
        && str_contains($html, 'data-multi-size="300x600"') && str_contains($html, 'data-block-on-consent') ?: $html;
});
check('an AdSense ad becomes the responsive amp-ad unit', function() use ($plugin, $siteId) {
    $ad = new Ad(['id' => 999998, 'type' => Ad::TYPE_ADSENSE, 'settings' => ['slot' => '123', 'format' => 'auto']]);

    return str_contains($html = $plugin->amp->adMarkup($ad, $siteId), 'type="adsense"') && str_contains($html, 'data-auto-format="rspv"') ?: $html;
});
check('the AMP impression token verifies as an impression', function() use ($plugin, $houseAd, $siteId) {
    preg_match('/addiToken%5B%5D=([A-Za-z0-9\-_]+)/', $plugin->amp->adMarkup($houseAd, $siteId), $m);

    return ($plugin->tokens->verifyHit($m[1] ?? '', Tokens::KIND_IMPRESSION)['adId'] ?? null) === (int)$houseAd->id;
});
check('AMP prints nothing on Lite', function() use ($plugin, $group) {
    $plugin->edition = Plugin::EDITION_LITE;
    $html = $plugin->amp->slot('group', $group->uid, ctx()) . $plugin->amp->headTags();
    $plugin->edition = Plugin::EDITION_PRO;

    return $html === '';
});
check('the AMP head tags load amp-ad and amp-analytics', fn() => str_contains($plugin->amp->headTags(), 'custom-element="amp-ad"') && str_contains($plugin->amp->headTags(), 'custom-element="amp-analytics"'));

// -----------------------------------------------------------------------------
section('Emailed reports');

check('a weekly report covers the last full Monday–Sunday', fn() =>
    Reports::lastFullPeriod('weekly', '2026-12-16') === ['2026-12-07', '2026-12-13']
    && Reports::lastFullPeriod('weekly', '2026-12-14') === ['2026-12-07', '2026-12-13']
    && Reports::lastFullPeriod('weekly', '2026-12-20') === ['2026-12-07', '2026-12-13']);
check('a monthly report covers the last calendar month', fn() =>
    Reports::lastFullPeriod('monthly', '2026-03-01') === ['2026-02-01', '2026-02-28']
    && Reports::lastFullPeriod('monthly', '2027-01-15') === ['2026-12-01', '2026-12-31']);

$adv = new Advertiser(['name' => $prefix . ' Buyer', 'email' => $prefix . '-buyer@example.com', 'reportFrequency' => 'weekly']);
$plugin->advertisers->saveAdvertiser($adv);

check('reports need an email address', fn() => !(new Advertiser(['name' => 'x', 'reportFrequency' => 'weekly']))->validate());
check('a due report is found, then not again once sent', function() use ($plugin, $adv, $houseAd) {
    $houseAd->advertiserId = $adv->id;
    Craft::$app->getElements()->saveElement($houseAd);
    $plugin->stats->record((int)$houseAd->id, (int)Craft::$app->getSites()->getPrimarySite()->id, '', 'impressions', 5);

    $due = $plugin->reports->duePeriod($adv, '2026-12-16');

    if ($due !== ['2026-12-07', '2026-12-13']) {
        return 'due: ' . json_encode($due);
    }

    if (!$plugin->reports->send($adv, $due[0], $due[1])) {
        return 'not sent';
    }

    $fresh = $plugin->advertisers->getAdvertiserById((int)$adv->id);

    return $fresh->lastReportedThrough === '2026-12-13' && $plugin->reports->duePeriod($fresh, '2026-12-16') === null
        && $plugin->reports->duePeriod($fresh, '2026-12-21') === ['2026-12-14', '2026-12-20'];
});
check('the email carries the numbers and the private link', function() {
    $mail = implode("\n", mails());

    return str_contains($mail, 'addipro-buyer@example.com') && str_contains($mail, 'report/view') ?: 'mail: ' . substr($mail, 0, 400);
});
check('never-frequency advertisers are skipped', fn() => $plugin->reports->duePeriod(new Advertiser(['name' => 'x', 'email' => 'x@example.com']), '2026-12-16') === null);
check('reports are not sent on Lite', function() use ($plugin, $adv) {
    $plugin->edition = Plugin::EDITION_LITE;
    $result = $plugin->reports->send($adv, '2026-12-14', '2026-12-20', false);
    $plugin->edition = Plugin::EDITION_PRO;

    return $result === false;
});

// -----------------------------------------------------------------------------
section('Selling ads through Commerce');

check('the shop is active with Pro and Commerce', fn() => $plugin->shop->isActive());
check('the shop is off on Lite', function() use ($plugin) {
    $plugin->edition = Plugin::EDITION_LITE;
    $active = $plugin->shop->isActive();
    $plugin->edition = Plugin::EDITION_PRO;

    return !$active;
});
check('cart options are checked', fn() =>
    AdPackage::lineItemErrors(['addiUrl' => 'https://example.com/landing']) === []
    && AdPackage::lineItemErrors([]) !== []
    && AdPackage::lineItemErrors(['addiUrl' => 'javascript:alert(1)']) !== []
    && AdPackage::lineItemErrors(['addiUrl' => 'https://example.com/"onmouseover=x']) !== []
    && AdPackage::lineItemErrors(['addiUrl' => 'https://example.com', 'addiStart' => '2001-01-01']) !== []
    && AdPackage::lineItemErrors(['addiUrl' => 'https://example.com', 'addiStart' => 'soon']) !== []);

$package = new AdPackage();
$package->title = 'Pro check sidebar month';
$package->sku = $prefix . '-' . substr(md5(uniqid('', true)), 0, 6);
$package->siteId = (int)$site->id;
$package->setBasePrice(120);
$package->availableForPurchase = true;
$package->groupUid = $group->uid;
$package->maxImpressions = 1000;
$package->durationDays = 30;
$package->creativeWidth = 300;
$package->creativeHeight = 250;
$package->setScenario(craft\base\Element::SCENARIO_LIVE);

check('a package saves as a Commerce purchasable', function() use ($elements, $package) {
    if (!$elements->saveElement($package)) {
        return json_encode($package->getErrors());
    }

    $back = AdPackage::find()->id($package->id)->one();

    return $back !== null && $back->maxImpressions === 1000 && $back->groupUid === $package->groupUid && (float)$back->getPrice() === 120.0
        && craft\commerce\Plugin::getInstance()->getPurchasables()->getPurchasableById($package->id) instanceof AdPackage;
});
check('a package must point at a group that exists', function() {
    $p = new AdPackage(['title' => 'x', 'groupUid' => '00000000-0000-4000-8000-000000000000']);
    $p->validate(['groupUid']);

    return $p->hasErrors('groupUid');
});

$order = null;
$bought = null;

check('completing an order books a disabled ad awaiting its creative', function() use ($plugin, $package, $site, &$order, &$bought) {
    $commerce = craft\commerce\Plugin::getInstance();
    $order = new craft\commerce\elements\Order();
    $order->number = $commerce->getCarts()->generateCartNumber();
    $order->siteId = (int)$site->id;
    $order->storeId = $commerce->getStores()->getPrimaryStore()->id;
    $order->setEmail('addipro-newbuyer@example.com');

    $lineItem = $commerce->getLineItems()->create($order, [
        'purchasableId' => $package->id,
        'qty' => 2,
        'options' => ['addiUrl' => 'https://example.com/landing', 'addiName' => 'Spring sale'],
    ]);
    $order->setLineItems([$lineItem]);

    if (!Craft::$app->getElements()->saveElement($order)) {
        return 'order: ' . json_encode($order->getErrors());
    }

    $order->markAsComplete();
    $item = $order->getLineItems()[0];
    $bought = Ad::find()->status(null)->where(['addi_ads.lineItemId' => $item->id])->one();

    if ($bought === null) {
        return 'no ad booked';
    }

    $advertiser = $plugin->advertisers->getAdvertiserById((int)$bought->advertiserId);

    return !$bought->enabled && $bought->awaitingCreative && $bought->title === 'Spring sale'
        && $bought->maxImpressions === 2000 && $bought->url === 'https://example.com/landing'
        && $bought->orderId === (int)$order->id && $advertiser?->email === 'addipro-newbuyer@example.com'
        && isset($plugin->ads->getGroupWeightsForAd((int)$bought->id)[$package->groupUid])
        ?: json_encode(['enabled' => $bought->enabled, 'awaiting' => $bought->awaitingCreative, 'max' => $bought->maxImpressions, 'title' => $bought->title]);
});
check('fulfilment is once per line item', function() use ($plugin, $order, $package, $bought) {
    $again = $plugin->shop->fulfil($order, $order->getLineItems()[0], $package);

    return $again?->id === $bought?->id
        && (int)Ad::find()->status(null)->where(['addi_ads.orderId' => $order->id])->count() === 1;
});
check('the buyer is emailed an upload link that names their ad', function() use ($plugin, $bought) {
    $mail = implode("\n", mails());

    if (!preg_match('/creative%2Fupload\?addiToken=([A-Za-z0-9\-_]+)|creative\/upload\?addiToken=([A-Za-z0-9\-_]+)/', quoted_printable_decode($mail), $m)) {
        return 'no upload link in mail';
    }

    $token = $m[1] ?: $m[2];

    return ($plugin->shop->adForCreativeToken($token)['ad']->id ?? null) === $bought->id;
});
check('an upload token cannot name an ad an admin made', function() use ($plugin, $houseAd, $adv) {
    return $plugin->shop->adForCreativeToken($plugin->tokens->creative((int)$houseAd->id, $adv->reportKey)) === null;
});
check('a report token is not an upload token', function() use ($plugin, $bought) {
    $advertiser = $plugin->advertisers->getAdvertiserById((int)$bought->advertiserId);

    return $plugin->shop->adForCreativeToken($plugin->tokens->report((int)$advertiser->id, $advertiser->reportKey)) === null;
});
check('uploads of the wrong size or type are refused', function() use ($plugin, $package) {
    $wrong = pngFile(200, 200);
    $right = pngFile(300, 250);
    $fake = Craft::$app->getPath()->getTempPath() . '/addipro-fake.png';
    file_put_contents($fake, '<?php echo 1;');

    $ok = $plugin->shop->creativeErrors($wrong, 'a.png', $package) !== []
        && $plugin->shop->creativeErrors($right, 'a.png', $package) === []
        && $plugin->shop->creativeErrors($right, 'a.svg', $package) !== []
        && $plugin->shop->creativeErrors($fake, 'a.png', $package) !== [];

    @unlink($wrong);
    @unlink($right);
    @unlink($fake);

    return $ok;
});
check('an accepted upload attaches, and the ad waits for approval', function() use ($plugin, $bought) {
    $volume = Craft::$app->getVolumes()->getAllVolumes()[0] ?? null;

    if ($volume === null) {
        return 'no volume in the harness';
    }

    $plugin->getSettings()->creativeVolumeUid = $volume->uid;
    $plugin->getSettings()->creativeFolder = 'addipro-creatives';
    $file = pngFile(300, 250);
    $errors = $plugin->shop->attachCreative($bought, $file, 'banner.png', 'Spring sale');
    @unlink($file);

    if ($errors) {
        return implode('; ', $errors);
    }

    $fresh = Ad::find()->id($bought->id)->status(null)->one();

    return $fresh->assetId !== null && !$fresh->awaitingCreative && !$fresh->enabled && $fresh->altText === 'Spring sale'
        && str_contains(implode("\n", mails()), 'waiting for approval');
});
check('a re-upload never deletes an image the ad did not get from its buyer', function() use ($plugin, $bought, $asset) {
    $fresh = Ad::find()->id($bought->id)->status(null)->one();
    $fresh->assetId = (int)$asset->id;
    Craft::$app->getElements()->saveElement($fresh);
    $file = pngFile(300, 250);
    $errors = $plugin->shop->attachCreative($fresh, $file, 'again.png', 'Again');
    @unlink($file);

    return $errors === [] && Craft::$app->getAssets()->getAssetById((int)$asset->id) !== null ?: implode('; ', $errors);
});
check('an image chosen in the CP ends the wait for the buyer’s upload', function() use ($asset) {
    $ad = new Ad(['awaitingCreative' => true, 'assetId' => (int)$asset->id, 'packageId' => null]);
    $ad->beforeSave(true);

    return $ad->awaitingCreative === false;
});
check('the upload link can be sent again', function() use ($plugin, $bought) {
    $before = count(mails());
    $ok = $plugin->shop->sendCreativeRequest(Ad::find()->id($bought->id)->status(null)->one());

    return $ok && count(mails()) === $before + 1;
});
check('a package cannot be bought on Lite', function() use ($plugin, $package) {
    $plugin->edition = Plugin::EDITION_LITE;
    $available = $package->getIsAvailable();
    $plugin->edition = Plugin::EDITION_PRO;

    return !$available && $package->getIsAvailable();
});
check('approving a bought ad starts its booking now', function() use ($bought) {
    $fresh = Ad::find()->id($bought->id)->status(null)->one();
    $fresh->enabled = true;
    Craft::$app->getElements()->saveElement($fresh);
    $fresh = Ad::find()->id($bought->id)->status(null)->one();

    return $fresh->startDate !== null && $fresh->endDate !== null
        && abs($fresh->endDate->getTimestamp() - $fresh->startDate->getTimestamp() - 30 * 86400) < 5
        && $fresh->getStatus() === Ad::STATUS_LIVE;
});
check('disabling an approved ad does not reopen the upload link', function() use ($plugin, $bought) {
    $fresh = Ad::find()->id($bought->id)->status(null)->one();
    $fresh->enabled = false;
    Craft::$app->getElements()->saveElement($fresh);
    $fresh = Ad::find()->id($bought->id)->status(null)->one();
    $file = pngFile(300, 250);
    $errors = $plugin->shop->attachCreative($fresh, $file, 'sneaky.png', 'x');
    @unlink($file);
    $after = Ad::find()->id($bought->id)->status(null)->one();

    return $fresh->approvedAt !== null && !$plugin->shop->acceptsCreative($fresh) && $errors !== [] && !$after->enabled;
});
check('an approved ad no longer takes uploads', function() use ($plugin, $bought) {
    return !$plugin->shop->acceptsCreative(Ad::find()->id($bought->id)->status(null)->one());
});

// -----------------------------------------------------------------------------
section('Clean up');

foreach (Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->all() as $ad) {
    if ($ad->assetId && ($a = Craft::$app->getAssets()->getAssetById($ad->assetId)) && str_starts_with((string)$a->filename, 'ad-')) {
        $elements->deleteElement($a, true);
    }

    $elements->deleteElement($ad, true);
}

foreach (Ad::find()->status(null)->trashed(null)->where(['addi_ads.packageId' => $package->id])->all() as $ad) {
    if ($ad->assetId && ($a = Craft::$app->getAssets()->getAssetById($ad->assetId))) {
        $elements->deleteElement($a, true);
    }

    $elements->deleteElement($ad, true);
}

if ($order?->id) {
    $elements->deleteElement($order, true);
}

if ($package->id) {
    $elements->deleteElement($package, true);
}

Db::delete(Table::ADVERTISERS, ['like', 'email', $prefix . '%', false]);
craft\helpers\FileHelper::removeDirectory($mailer->fileTransportPath);

check('nothing is left behind', fn() => !Ad::find()->handle($prefix . '-*')->status(null)->trashed(null)->exists()
    && !(new Query())->from(Table::ADVERTISERS)->where(['like', 'email', $prefix . '%', false])->exists());

$plugin->edition = $originalEdition;

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
