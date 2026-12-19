<?php

declare(strict_types=1);

namespace justinholtweb\addi\twig;

use Craft;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\elements\db\AdQuery;
use justinholtweb\addi\models\Context;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\Plugin;
use Twig\Markup;

/**
 * `craft.addi`.
 *
 * Every method that prints an ad prints a *slot* — the cache-safe markup the runtime chooses
 * from — never a single pre-chosen ad. The runtime itself is added by the injector; a site that
 * turns automatic injection off prints it with `craft.addi.runtime()`.
 */
class AddiVariable
{
    /** A placement's slot, by handle. Any placement type may be printed manually. */
    public function placement(string $handle): Markup
    {
        $plugin = Plugin::getInstance();
        $placement = $plugin->placements->getPlacementByHandle($handle);

        if ($placement === null || !$plugin->getSettings()->enabled) {
            return $this->markup('');
        }

        if ($placement->isCode()) {
            return $this->markup($plugin->renderer->codeBlock($placement, Context::fromRequest()));
        }

        return $this->markup($plugin->renderer->placementSlot($placement, Context::fromRequest()));
    }

    /** A group's slot, by handle, with no placement. Counted without a placement. */
    public function group(string $handle): Markup
    {
        $plugin = Plugin::getInstance();
        $group = $plugin->groups->getGroupByHandle($handle);

        if ($group === null || !$plugin->getSettings()->enabled) {
            return $this->markup('');
        }

        return $this->markup($plugin->renderer->slot(Placement::ITEM_GROUP, $group->uid, Context::fromRequest()));
    }

    /** One ad's slot, by handle (or the ad itself). */
    public function ad(string|Ad $ad): Markup
    {
        $plugin = Plugin::getInstance();
        $ad = is_string($ad) ? $plugin->ads->getAdByHandle($ad) : $ad;

        if ($ad === null || !$plugin->getSettings()->enabled) {
            return $this->markup('');
        }

        return $this->markup($plugin->renderer->slot(Placement::ITEM_AD, $ad->uid, Context::fromRequest()));
    }

    /**
     * AMP (Pro): a placement as AMP markup, drawn at render. Use on AMP templates instead of
     * `placement()`, and put `craft.addi.ampHead()` in the page's `<head>`.
     */
    public function ampPlacement(string $handle): Markup
    {
        $plugin = Plugin::getInstance();
        $placement = $plugin->placements->getPlacementByHandle($handle);

        return $this->markup($placement !== null ? $plugin->amp->placement($placement, Context::fromRequest()) : '');
    }

    /** AMP (Pro): a group as AMP markup. */
    public function ampGroup(string $handle): Markup
    {
        $plugin = Plugin::getInstance();
        $group = $plugin->groups->getGroupByHandle($handle);

        return $this->markup($group !== null ? $plugin->amp->slot(Placement::ITEM_GROUP, $group->uid, Context::fromRequest()) : '');
    }

    /** AMP (Pro): the `amp-ad` and `amp-analytics` component scripts, for `<head>`. */
    public function ampHead(): Markup
    {
        return $this->markup(Plugin::getInstance()->amp->headTags());
    }

    public function ads(array $criteria = []): AdQuery
    {
        $query = Ad::find();
        Craft::configure($query, $criteria);

        return $query;
    }

    /**
     * The stylesheet, config and script, for sites with automatic injection off. Pass the page's
     * CSP nonce if it has one: `craft.addi.runtime({nonce: cspNonce})`.
     *
     * @param array{nonce?: string, styleNonce?: string} $options
     */
    public function runtime(array $options = []): Markup
    {
        $nonce = $options['nonce'] ?? null;

        return $this->markup(Plugin::getInstance()->renderer->runtimeTags($nonce, $options['styleNonce'] ?? $nonce));
    }

    /** The tracked click URL for an ad, for templates that build their own creative. */
    public function clickUrl(Ad $ad, ?string $placementHandle = null): ?string
    {
        $plugin = Plugin::getInstance();
        $placementUid = $placementHandle ? (string)$plugin->placements->getPlacementByHandle($placementHandle)?->uid : '';

        return $plugin->renderer->clickUrl($ad, (int)Craft::$app->getSites()->getCurrentSite()->id, $placementUid);
    }

    public function isPro(): bool
    {
        return Plugin::getInstance()->isPro();
    }

    private function markup(string $html): Markup
    {
        return new Markup($html, Craft::$app->charset);
    }
}
