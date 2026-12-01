<?php
/**
 * A browser fixture: php _demo.php up | down
 *
 * `up` makes two ads (one house ad, one code ad needing marketing consent), a group, an
 * in-article placement and a page at /addi-demo, and prints the ids. `down` removes them. For
 * watching the runtime in a real browser (rotation, consent fallback, the impression beacon);
 * the PHP suites never need it.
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

withConfigLock(function() use ($plugin, $group, $placement) {
    $plugin->groups->saveGroup($group, false);
    $plugin->placements->savePlacement($placement, false);

    return true;
});
persistConfig();
// The network ad first: with consent it wins (ordered); without, the house ad fills the slot.
$plugin->ads->setGroupMembers((string)$group->uid, [$network->id, $house->id]);

file_put_contents($template, '<!doctype html><html><head><title>Addi demo</title></head><body><article id="demo"><p>First paragraph.</p><p>Second.</p></article><div style="height:150vh"></div></body></html>');

echo json_encode(['house' => $house->id, 'network' => $network->id]) . "\n";
