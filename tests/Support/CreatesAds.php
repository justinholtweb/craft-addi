<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Tests\Support;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserPermissions;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Placements;

/**
 * Ads saved through Craft's own element service; groups and placements put in the services'
 * memos (`remember()`), as the Craft 5 checks did, so no test writes project config.
 */
trait CreatesAds
{
    /**
     * A rich-content ad, saved. Attributes override the defaults.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function htmlAd(string $handle = 'house', array $attributes = []): Ad
    {
        $ad = new Ad;
        $ad->title = ucfirst($handle);
        $ad->handle = $handle;
        $ad->type = Ad::TYPE_HTML;
        $ad->html = '<p><a href="{url}">'.ucfirst($handle).'</a></p>';
        $ad->url = 'https://example.com/'.$handle;
        $ad->enabled = true;

        foreach ($attributes as $name => $value) {
            if ($name === 'targeting') {
                $ad->setTargeting($value);
            } elseif ($name === 'settings') {
                $ad->setSettings($value);
            } else {
                $ad->$name = $value;
            }
        }

        expect(Elements::saveElement($ad))->toBeTrue(json_encode($ad->errors()->getMessages()) ?: '');

        return app(Ads::class)->getAdById((int) $ad->id) ?? $ad;
    }

    /** @param array<string, mixed> $attributes */
    protected function codeAd(string $handle = 'snippet', array $attributes = []): Ad
    {
        return $this->htmlAd($handle, ['type' => Ad::TYPE_CODE, 'html' => null, 'code' => '<div class="network">{url}</div>'] + $attributes);
    }

    /**
     * @param  Ad[]  $ads
     * @param  array<string, mixed>  $attributes
     */
    protected function group(string $handle, array $ads = [], array $attributes = []): Group
    {
        $group = new Group;
        $group->uid = (string) Str::uuid();
        $group->name = ucfirst($handle);
        $group->handle = $handle;

        foreach ($attributes as $name => $value) {
            $group->$name = $value;
        }

        app(Groups::class)->remember($group);

        if ($ads !== []) {
            app(Ads::class)->setGroupMembers($group->uid, array_map(fn (Ad $ad) => (int) $ad->id, $ads));
        }

        return $group;
    }

    /** @param array<string, mixed> $attributes */
    protected function placement(string $handle, Group $group, array $attributes = []): Placement
    {
        $placement = new Placement;
        $placement->uid = (string) Str::uuid();
        $placement->name = ucfirst($handle);
        $placement->handle = $handle;
        $placement->itemType = Placement::ITEM_GROUP;
        $placement->itemUid = $group->uid;

        foreach ($attributes as $name => $value) {
            if ($name === 'targeting') {
                $placement->setTargeting($value);
            } else {
                $placement->$name = $value;
            }
        }

        app(Placements::class)->remember($placement);

        return $placement;
    }

    protected function admin(): User
    {
        $user = User::find()->admin()->one();
        expect($user)->toBeInstanceOf(User::class);

        return $user;
    }

    /**
     * An active, non-admin user with exactly these permissions.
     *
     * @param  list<string>  $permissions
     */
    protected function userWith(array $permissions, string $username = 'editor'): User
    {
        $user = new User([
            'username' => $username,
            'email' => $username.'@example.com',
            'active' => true,
        ]);
        expect(Elements::saveElement($user))->toBeTrue(json_encode($user->errors()->getMessages()) ?: '');

        UserPermissions::saveUserPermissions($user->id, ['accessCp', 'accessPlugin-addi', ...$permissions]);

        return User::find()->id($user->id)->status(null)->one();
    }

    protected function siteId(): int
    {
        return (int) Sites::getPrimarySite()->id;
    }
}
