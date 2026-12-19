<?php

/**
 * Live-harness fixtures for Addi (plugin-testing-craft6). Not part of the plugin.
 *
 *   php artisan tinker --execute "\$addiFixtures='up'; require '/var/www/ports/craft-addi/tests/Harness/fixtures.php';" < /dev/null
 *   php artisan tinker --execute "\$addiFixtures='down'; require '/var/www/ports/craft-addi/tests/Harness/fixtures.php';" < /dev/null
 *
 * Everything is prefixed `addi-test`/`addiTest`, and `down` removes only that. Writes project
 * config, so run it under bin/harness-lock.
 */

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Placements;

$mode = $addiFixtures ?? 'up';
$ads = app(Ads::class);
$groups = app(Groups::class);
$placements = app(Placements::class);

$down = function () use ($groups, $placements): void {
    foreach ($placements->getAllPlacements() as $p) {
        if (str_starts_with($p->handle, 'addiTest')) {
            $placements->deletePlacement($p);
        }
    }

    foreach ($groups->getAllGroups() as $g) {
        if (str_starts_with($g->handle, 'addiTest')) {
            $groups->deleteGroup($g);
        }
    }

    foreach (Ad::find()->status(null)->trashed(null)->all() as $ad) {
        if (str_starts_with($ad->handle, 'addi-test')) {
            Elements::deleteElement($ad, true);
        }
    }

    echo "addi fixtures removed\n";
};

if ($mode === 'down') {
    $down();

    return;
}

$down();

$make = function (string $handle, array $attrs) use ($ads): Ad {
    $ad = new Ad;
    $ad->title = $attrs['title'] ?? $handle;
    $ad->handle = $handle;
    $ad->type = $attrs['type'] ?? Ad::TYPE_HTML;
    $ad->html = $attrs['html'] ?? null;
    $ad->code = $attrs['code'] ?? null;
    $ad->url = $attrs['url'] ?? null;
    $ad->consent = $attrs['consent'] ?? '';
    $ad->enabled = true;

    if (isset($attrs['targeting'])) {
        $ad->setTargeting($attrs['targeting']);
    }

    if (! Elements::saveElement($ad)) {
        throw new RuntimeException("$handle: ".json_encode($ad->errors()->getMessages()));
    }

    return $ads->getAdById((int) $ad->id);
};

$house = $make('addi-test-house', ['title' => 'Addi test house ad', 'html' => '<p class="addi-test-house"><a href="{url}">House ad</a></p>', 'url' => 'https://example.com/house']);
$second = $make('addi-test-second', ['title' => 'Addi test second ad', 'html' => '<p class="addi-test-second"><a href="{url}">Second ad</a></p>', 'url' => '/about']);
$pro = $make('addi-test-pro', ['title' => 'Addi test Pro-targeted ad', 'html' => '<p>Members only</p>', 'targeting' => ['auth' => 'members']]);
$code = $make('addi-test-code', ['title' => 'Addi test head code', 'type' => Ad::TYPE_CODE, 'code' => '<meta name="addi-test-head" content="1">']);

$group = new Group;
$group->name = 'Addi test group';
$group->handle = 'addiTestGroup';
$groups->saveGroup($group) || throw new RuntimeException('group: '.json_encode($group->getErrors()));
$ads->setGroupMembers((string) $group->uid, [$house->id, $second->id, $pro->id]);

$codeGroup = new Group;
$codeGroup->name = 'Addi test code group';
$codeGroup->handle = 'addiTestCode';
$groups->saveGroup($codeGroup) || throw new RuntimeException('code group');
$ads->setGroupMembers((string) $codeGroup->uid, [$code->id]);

$after = new Placement;
$after->name = 'Addi test after content';
$after->handle = 'addiTestAfter';
$after->type = Placement::TYPE_AFTER_PARAGRAPH;
$after->paragraph = 1;
$after->selector = '.addi-test-article';
$after->itemType = Placement::ITEM_GROUP;
$after->itemUid = $group->uid;
$after->setTargeting(['pages' => 'include', 'uriInclude' => ['addi/*']]);
$placements->savePlacement($after) || throw new RuntimeException('after: '.json_encode($after->getErrors()));

$manual = new Placement;
$manual->name = 'Addi test manual';
$manual->handle = 'addiTestManual';
$manual->type = Placement::TYPE_MANUAL;
$manual->itemType = Placement::ITEM_GROUP;
$manual->itemUid = $group->uid;
$placements->savePlacement($manual) || throw new RuntimeException('manual');

$head = new Placement;
$head->name = 'Addi test head code';
$head->handle = 'addiTestHead';
$head->type = Placement::TYPE_HEAD_CODE;
$head->itemType = Placement::ITEM_GROUP;
$head->itemUid = $codeGroup->uid;
$head->setTargeting(['pages' => 'include', 'uriInclude' => ['addi/*']]);
$placements->savePlacement($head) || throw new RuntimeException('head');

$popup = new Placement;
$popup->name = 'Addi test popup';
$popup->handle = 'addiTestPopup';
$popup->type = Placement::TYPE_POPUP;
$popup->trigger = Placement::TRIGGER_DELAY;
$popup->triggerDelay = 3;
$popup->itemType = Placement::ITEM_GROUP;
$popup->itemUid = $group->uid;
$popup->setTargeting(['pages' => 'include', 'uriInclude' => ['addi/overlay']]);
$placements->savePlacement($popup) || throw new RuntimeException('popup');

echo json_encode([
    'ads' => [$house->id, $second->id, $pro->id, $code->id],
    'group' => $group->uid,
    'placements' => [$after->uid, $manual->uid, $head->uid, $popup->uid],
])."\n";
