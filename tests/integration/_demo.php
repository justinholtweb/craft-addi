<?php
/**
 * A browser fixture: php _demo.php up | down
 *
 * `up` makes two ads (one house ad, one code ad needing marketing consent), a group, an
 * in-article placement and a page at /addi-demo, and prints the ids. It also makes a second
 * group of two house ads ("A" and "B") shown three ways (Pro): a popup after one second, a page
 * peel, and a template-tag slot that refreshes every 30 seconds. `down` removes them. For
 * watching the runtime in a real browser (rotation, consent fallback, the impression beacon,
 * overlays, refresh); the PHP suites never need it.
 */
require '/var/www/html/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/_http.php';

use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\Plugin;

$plugin = Plugin::getInstance();
$template = Craft::getAlias('@templates') . '/addi-demo.twig';

if (($argv[1] ?? '') === 'down') {
    foreach (Ad::find()->handle('addidemo-*')->status(null)->trashed(null)->all() as $ad) {
        Craft::$app->getElements()->deleteElement($ad, true);
    }

    @unlink($template);
    echo sweepStaleConfig('addidemo') . "\n";
    exit(0);
}

$house = new Ad(['title' => 'Demo house', 'handle' => 'addidemo-house', 'type' => Ad::TYPE_HTML, 'enabled' => true,
    'html' => '<p><strong>House ad</strong> <a href="{url}">Subscribe</a></p>', 'url' => 'https://example.com/subscribe', ]);
Craft::$app->getElements()->saveElement($house);
$network = new Ad(['title' => 'Demo network', 'handle' => 'addidemo-network', 'type' => Ad::TYPE_CODE, 'enabled' => true, 'consent' => 'marketing',
    'code' => '<div class="demo-network">Network ad</div><script>window.addiDemoRan = (window.addiDemoRan || 0) + 1;</script>', ]);
Craft::$app->getElements()->saveElement($network);

$group = new Group(['uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Demo', 'handle' => 'addidemoGroup', 'mode' => Group::MODE_ORDERED]);
$placement = new Placement(['uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Demo in-article', 'handle' => 'addidemoInArticle',
    'type' => Placement::TYPE_AFTER_PARAGRAPH, 'paragraph' => 1, 'itemType' => 'group', 'itemUid' => $group->uid, 'selector' => '#demo', ]);

$houseA = new Ad(['title' => 'Demo A', 'handle' => 'addidemo-a', 'type' => Ad::TYPE_HTML, 'enabled' => true, 'html' => '<p class="demo-a">House ad A</p>']);
Craft::$app->getElements()->saveElement($houseA);
$houseB = new Ad(['title' => 'Demo B', 'handle' => 'addidemo-b', 'type' => Ad::TYPE_HTML, 'enabled' => true, 'html' => '<p class="demo-b">House ad B</p>']);
Craft::$app->getElements()->saveElement($houseB);

$rotate = new Group(['uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Demo rotate', 'handle' => 'addidemoRotate', 'mode' => Group::MODE_RANDOM]);
$extra = [
    new Placement(['uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Demo popup', 'handle' => 'addidemoPopup', 'type' => Placement::TYPE_POPUP,
        'itemType' => 'group', 'itemUid' => $rotate->uid, 'trigger' => 'delay', 'triggerDelay' => 1, 'overlayHours' => 0, ]),
    new Placement(['uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Demo peel', 'handle' => 'addidemoPeel', 'type' => Placement::TYPE_PEEL,
        'itemType' => 'group', 'itemUid' => $rotate->uid, 'overlayHours' => 0, ]),
    new Placement(['uid' => craft\helpers\StringHelper::UUID(), 'name' => 'Demo refresh', 'handle' => 'addidemoRefresh', 'type' => Placement::TYPE_MANUAL,
        'itemType' => 'group', 'itemUid' => $rotate->uid, 'refreshSeconds' => 30, ]),
];

withConfigLock(function() use ($plugin, $group, $placement, $rotate, $extra) {
    $plugin->groups->saveGroup($group, false);
    $plugin->placements->savePlacement($placement, false);
    $plugin->groups->saveGroup($rotate, false);

    foreach ($extra as $p) {
        $plugin->placements->savePlacement($p, false);
    }

    return true;
});
persistConfig();
// The network ad first: with consent it wins (ordered); without, the house ad fills the slot.
$plugin->ads->setGroupMembers((string)$group->uid, [$network->id, $house->id]);
$plugin->ads->setGroupMembers((string)$rotate->uid, [$houseA->id, $houseB->id]);

file_put_contents($template, '<!doctype html><html><head><title>Addi demo</title></head><body><article id="demo"><p>First paragraph.</p><p>Second.</p></article><aside id="refresh">{{ craft.addi.placement(\'addidemoRefresh\') }}</aside><div style="height:150vh"></div></body></html>');

echo json_encode(['house' => $house->id, 'network' => $network->id]) . "\n";
