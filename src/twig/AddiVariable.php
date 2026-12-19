<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Twig;

use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Elements\Queries\AdQuery;
use JustinHoltWeb\Addi\Models\Context;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Amp;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Injector;
use JustinHoltWeb\Addi\Services\Placements;
use JustinHoltWeb\Addi\Services\Renderer;

/**
 * The template API: `craft.addi` and `addi` in Twig, `$craft->addi()` and `$addi` in Blade.
 *
 * One object for both engines, so they can't drift. Every method that prints an ad prints a
 * *slot* — the cache-safe markup the runtime chooses from — never a single pre-chosen ad. The
 * runtime itself is added by the injector; a site that turns automatic injection off prints it
 * with `runtime()`.
 *
 * Returns `HtmlString`, which Twig treats as safe and Blade's `{{ }}` prints unescaped.
 */
class AddiVariable
{
    /** A placement's slot, by handle. Any placement type may be printed manually. */
    public function placement(string $handle): HtmlString
    {
        $placement = app(Placements::class)->getPlacementByHandle($handle);

        if ($placement === null || ! Plugin::getInstance()->getSettings()->enabled) {
            return new HtmlString('');
        }

        $renderer = app(Renderer::class);

        return new HtmlString($placement->isCode()
            ? $renderer->codeBlock($placement, Context::fromRequest())
            : $renderer->placementSlot($placement, Context::fromRequest()));
    }

    /** A group's slot, by handle, with no placement. Counted without a placement. */
    public function group(string $handle): HtmlString
    {
        $group = app(Groups::class)->getGroupByHandle($handle);

        if ($group === null || ! Plugin::getInstance()->getSettings()->enabled) {
            return new HtmlString('');
        }

        return new HtmlString(app(Renderer::class)->slot(Placement::ITEM_GROUP, $group->uid, Context::fromRequest()));
    }

    /** One ad's slot, by handle (or the ad itself). */
    public function ad(string|Ad $ad): HtmlString
    {
        $ad = is_string($ad) ? app(Ads::class)->getAdByHandle($ad) : $ad;

        if ($ad === null || ! Plugin::getInstance()->getSettings()->enabled) {
            return new HtmlString('');
        }

        return new HtmlString(app(Renderer::class)->slot(Placement::ITEM_AD, $ad->uid, Context::fromRequest()));
    }

    /**
     * The content placements, applied to one piece of content — the same as Twig's
     * `|addiContent` filter and Blade's `@addiContent()`.
     */
    public function content(mixed $html): HtmlString
    {
        return new HtmlString(app(Injector::class)->applyToFragment((string) $html));
    }

    /**
     * AMP (Pro): a placement as AMP markup, drawn at render. Use on AMP templates instead of
     * `placement()`, and put `ampHead()` in the page's `<head>`.
     */
    public function ampPlacement(string $handle): HtmlString
    {
        $placement = app(Placements::class)->getPlacementByHandle($handle);

        return new HtmlString($placement !== null ? app(Amp::class)->placement($placement, Context::fromRequest()) : '');
    }

    /** AMP (Pro): a group as AMP markup. */
    public function ampGroup(string $handle): HtmlString
    {
        $group = app(Groups::class)->getGroupByHandle($handle);

        return new HtmlString($group !== null ? app(Amp::class)->slot(Placement::ITEM_GROUP, $group->uid, Context::fromRequest()) : '');
    }

    /** AMP (Pro): the `amp-ad` and `amp-analytics` component scripts, for `<head>`. */
    public function ampHead(): HtmlString
    {
        return new HtmlString(app(Amp::class)->headTags());
    }

    /** @param array<string, mixed> $criteria */
    public function ads(array $criteria = []): AdQuery
    {
        $query = Ad::find();

        foreach ($criteria as $name => $value) {
            if (method_exists($query, $name)) {
                $query->$name($value);
            }
        }

        return $query;
    }

    /**
     * The stylesheet, config and script, for sites with automatic injection off. Pass the page's
     * CSP nonce if it has one: `craft.addi.runtime({nonce: cspNonce})`.
     *
     * @param  array{nonce?: string, styleNonce?: string}  $options
     */
    public function runtime(array $options = []): HtmlString
    {
        $nonce = $options['nonce'] ?? null;

        return new HtmlString(app(Renderer::class)->runtimeTags($nonce, $options['styleNonce'] ?? $nonce));
    }

    /** The tracked click URL for an ad, for templates that build their own creative. */
    public function clickUrl(Ad $ad, ?string $placementHandle = null): ?string
    {
        $placementUid = $placementHandle ? (string) app(Placements::class)->getPlacementByHandle($placementHandle)?->uid : '';

        return app(Renderer::class)->clickUrl($ad, (int) Sites::getCurrentSite()->id, $placementUid);
    }

    public function isPro(): bool
    {
        return Plugin::getInstance()->isPro();
    }
}
