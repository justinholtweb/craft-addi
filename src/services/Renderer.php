<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Html;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Context;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Models\Settings;
use JustinHoltWeb\Addi\Plugin;
use Throwable;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\t;

/**
 * Turns ads and slots into markup. The single source of front-end HTML.
 *
 * Two rules shape everything here:
 *
 * - **Nothing per-visitor goes into the page.** A slot carries every candidate the *page* allows,
 *   each inert in a `<template>`, and the runtime chooses. A `<template>`'s content is parsed but
 *   never rendered or executed, so a code ad waiting for consent loads nothing — not even its
 *   script tag's `src`.
 * - **Nothing here needs `unsafe-inline`.** No inline scripts, no inline style attributes (the one
 *   exception is AdSense's own fixed-size unit, which Google's script styles inline itself).
 *   Configuration travels as JSON in data attributes and in a `type="application/json"` block,
 *   which no CSP governs.
 */
class Renderer
{
    public const string ADSENSE_SCRIPT = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js';

    public const string GPT_SCRIPT = 'https://securepubads.g.doubleclick.net/tag/js/gpt.js';

    public const int JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private int $sequence = 0;

    // Slots
    // -------------------------------------------------------------------------

    /**
     * A placement's slot, or `''` when nothing may serve there.
     */
    public function placementSlot(Placement $placement, Context $context): string
    {
        $matcher = app(Matcher::class);

        if (! $matcher->placementServes($placement, $context)) {
            return '';
        }

        return $this->slot($placement->itemType, $placement->itemUid, $context, $placement);
    }

    /**
     * A slot for an item (a group or one ad), optionally on behalf of a placement.
     */
    public function slot(string $itemType, ?string $itemUid, Context $context, ?Placement $placement = null): string
    {
        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        $settings = $plugin->getSettings();
        $matcher = app(Matcher::class);
        $server = $matcher->serverDelivery();

        // Server delivery decides the account rules in the endpoint, per visitor; here only the
        // page rules — which every visitor of this cached copy shares.
        $candidates = $matcher->candidates($itemType, $itemUid, $context, ! $server);
        $candidates = array_values(array_filter($candidates, fn (array $c) => $this->isRenderable($c['ad'])));

        $fallbacks = [];

        if ($placement !== null && $placement->fallbackUid && $settings->adblockDetection && Edition::allowsAdblockFallback($isPro)) {
            $fallbacks = array_values(array_filter(
                $matcher->candidates($placement->fallbackType, $placement->fallbackUid, $context, ! $server),
                fn (array $c) => $this->isRenderable($c['ad']),
            ));
        }

        if ($candidates === [] && $fallbacks === []) {
            return Cms::config()->devMode && $placement !== null
                ? '<!-- addi: nothing eligible for placement “'.e($placement->handle).'” -->'
                : '';
        }

        $group = $matcher->groupFor($itemType, $itemUid);
        $mode = $group?->effectiveMode($isPro) ?? Group::MODE_RANDOM;
        $placementUid = (string) ($placement->uid ?? '');
        $label = $placement->label ?? $settings->adLabel;

        $config = array_filter([
            'p' => $placementUid ?: null,
            'm' => $mode,
            'n' => app(Rotation::class)->slotCount($group, $isPro),
            'iv' => $mode === Group::MODE_SLIDER ? $group?->interval : null,
            'lz' => $settings->lazyLoad && Edition::allowsLazyLoading($isPro) ? 1 : null,
            'st' => $placement?->type === Placement::TYPE_STICKY ? $placement->stickyPosition : null,
            'cl' => $placement?->type === Placement::TYPE_STICKY && $placement->closeable ? 1 : null,
            'ov' => $placement !== null && $placement->isOverlay() && Edition::allowsOverlays($isPro) ? $this->overlayConfig($placement) : null,
            'rf' => $placement !== null && $placement->refreshSeconds >= Placement::MIN_REFRESH_SECONDS && ! $placement->isOverlay() && Edition::allowsRefresh($isPro)
                ? [$placement->refreshSeconds, $placement->refreshMax]
                : null,
            // The placement's own device rule (its page rules were decided above).
            'v' => $placement !== null && $placement->getTargeting()->devices !== [] ? ['dev' => $placement->getTargeting()->devices] : null,
        ], static fn ($v) => $v !== null);

        $classes = ['addi-slot'];

        if ($placement !== null) {
            $classes[] = 'addi-slot--'.$placement->handle;

            if ($placement->type === Placement::TYPE_STICKY) {
                $classes[] = 'addi-sticky';
                $classes[] = 'addi-sticky--'.$placement->stickyPosition;
            }

            if ($placement->isOverlay()) {
                $classes[] = 'addi-overlay';
                $classes[] = match ($placement->type) {
                    Placement::TYPE_POPUP => 'addi-popup',
                    Placement::TYPE_LAYER => 'addi-layer addi-layer--'.$placement->layerPosition,
                    default => 'addi-peel addi-peel--'.$placement->peelCorner,
                };
            }

            if ($placement->cssClass !== '') {
                $classes[] = $placement->cssClass;
            }
        }

        $inner = '';

        if ($server) {
            $config['s'] = app(Tokens::class)->slot(
                $placementUid,
                $context->siteId,
                array_map(static fn (array $c) => (int) $c['ad']->id, $candidates),
                array_map(static fn (array $c) => (int) $c['ad']->id, $fallbacks),
                $mode,
            );
        } else {
            foreach ($candidates as $candidate) {
                $inner .= $this->candidate($candidate['ad'], $candidate['weight'], $context->siteId, $placementUid, $label);
            }

            foreach ($fallbacks as $candidate) {
                $inner .= $this->candidate($candidate['ad'], $candidate['weight'], $context->siteId, $placementUid, $label, true);
            }
        }

        if ($inner === '' && ! $server) {
            return '';
        }

        return Html::tag('div', $inner, array_filter([
            'class' => $classes,
            'data-addi-slot' => json_encode($config, self::JSON_FLAGS),
            // An overlay stays out of sight until the runtime opens it, and without the runtime
            // it never shows at all — which is the right failure for a popup.
            'hidden' => isset($config['ov']) ? true : null,
        ]));
    }

    /**
     * What the runtime needs to open an overlay: kind, trigger, position and the per-visitor cap.
     *
     * @return array<string, mixed>
     */
    public function overlayConfig(Placement $placement): array
    {
        $kind = $placement->type;

        return array_filter([
            'k' => $kind,
            // A peel's teaser is always on the page; it opens when the visitor reaches for it.
            'tr' => $kind === Placement::TYPE_PEEL ? Placement::TRIGGER_LOAD : $placement->trigger,
            'tv' => match ($placement->trigger) {
                Placement::TRIGGER_DELAY => $placement->triggerDelay,
                Placement::TRIGGER_SCROLL => $placement->triggerScroll,
                default => null,
            },
            'h' => $placement->overlayHours,
            'u' => substr((string) $placement->uid, 0, 8),
        ], static fn ($v) => $v !== null);
    }

    /**
     * One candidate: the ad's markup, inert, with what the runtime needs to decide about it.
     */
    public function candidate(Ad $ad, int $weight, int $siteId, string $placementUid, ?string $label, bool $fallback = false): string
    {
        return Html::tag('template', $this->adHtml($ad, $siteId, $placementUid, $label), [
            $fallback ? 'data-addi-f' : 'data-addi-c' => json_encode($this->candidateData($ad, $weight, $siteId, $placementUid), self::JSON_FLAGS),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function candidateData(Ad $ad, int $weight, int $siteId, string $placementUid): array
    {
        $plugin = Plugin::getInstance();
        $rules = $plugin->isPro() || ! $ad->getTargeting()->usesProConditions()
            ? $ad->getTargeting()->browserRules()
            : [];

        if (! $plugin->isPro()) {
            // Lite decides devices in the browser and nothing else.
            $rules = array_intersect_key($rules, ['dev' => true]);
        }

        return array_filter([
            'id' => (int) $ad->id,
            'w' => $weight,
            't' => $this->tracking() && $plugin->getSettings()->trackImpressions
                ? app(Tokens::class)->impression((int) $ad->id, $siteId, $placementUid)
                : null,
            'c' => $ad->consent !== '' ? $ad->consent : null,
            // Network types only: the runtime refreshes GAM through GPT and never refreshes AdSense.
            'k' => $ad->isNetwork() ? $ad->type : null,
            'v' => $rules ?: null,
        ], static fn ($v) => $v !== null);
    }

    // Ads
    // -------------------------------------------------------------------------

    /**
     * Whether an ad has everything it needs to produce markup — an image whose asset has a URL, an
     * AdSense unit with a publisher ID, and so on. An ad that would render empty is not a
     * candidate, so it never wins a rotation it cannot fill.
     */
    public function isRenderable(Ad $ad): bool
    {
        $settings = Plugin::getInstance()->getSettings();

        return match ($ad->type) {
            Ad::TYPE_IMAGE => $ad->getAsset()?->getUrl() !== null,
            Ad::TYPE_HTML => trim((string) $ad->html) !== '',
            Ad::TYPE_CODE => trim((string) $ad->code) !== '',
            Ad::TYPE_ADSENSE => $settings->getAdsensePublisherId() !== '',
            Ad::TYPE_GAM => $settings->getGamNetworkCode() !== '' || str_starts_with((string) $ad->getSetting('unitPath'), '/'),
            default => false,
        };
    }

    public function adHtml(Ad $ad, int $siteId, string $placementUid = '', ?string $label = null): string
    {
        $inner = $this->creative($ad, $siteId, $placementUid);

        if ($inner === '') {
            return '';
        }

        $labelHtml = $label !== null && trim($label) !== ''
            ? Html::tag('span', e(t($label, category: 'site')), ['class' => 'addi-label'])
            : '';

        return Html::tag('div', $labelHtml.$inner, [
            'class' => ['addi-ad', 'addi-ad--'.$ad->type],
            'data-addi-ad' => (string) $ad->id,
        ]);
    }

    /** The creative itself, without the wrapper. */
    public function creative(Ad $ad, int $siteId, string $placementUid = ''): string
    {
        $click = $this->clickUrl($ad, $siteId, $placementUid);

        return match ($ad->type) {
            Ad::TYPE_IMAGE => $this->imageHtml($ad, $click),
            Ad::TYPE_HTML => str_replace(
                [e(Ad::URL_PLACEHOLDER), Ad::URL_PLACEHOLDER, '%7Burl%7D'],
                e((string) $click),
                (string) $ad->html,
            ),
            // Encoded for an attribute, which is where `{url}` belongs; the URL itself is either
            // the signed redirect or a stored link that passed Ad::isSafeUrl().
            Ad::TYPE_CODE => str_replace(Ad::URL_PLACEHOLDER, e((string) $click), (string) $ad->code),
            Ad::TYPE_ADSENSE => $this->adsenseHtml($ad),
            Ad::TYPE_GAM => $this->gamHtml($ad),
            default => '',
        };
    }

    private function imageHtml(Ad $ad, ?string $click): string
    {
        $asset = $ad->getAsset();
        $src = $asset?->getUrl();

        if ($asset === null || $src === null) {
            return '';
        }

        $img = Html::tag('img', '', [
            'src' => $src,
            'alt' => (string) ($ad->altText ?? $asset->alt ?? ''),
            'width' => $ad->width ?? $asset->getWidth(),
            'height' => $ad->height ?? $asset->getHeight(),
            'loading' => 'lazy',
            'decoding' => 'async',
        ]);

        if ($click === null) {
            return $img;
        }

        return Html::tag('a', $img, $this->linkAttributes($ad, $click));
    }

    /** @return array<string, mixed> */
    public function linkAttributes(Ad $ad, string $href): array
    {
        return array_filter([
            'href' => $href,
            'rel' => trim($ad->rel) ?: null,
            'target' => $ad->newWindow ? '_blank' : null,
        ]);
    }

    private function adsenseHtml(Ad $ad): string
    {
        $client = Plugin::getInstance()->getSettings()->getAdsensePublisherId();
        $format = (string) $ad->getSetting('format', 'auto');

        $attributes = [
            'class' => 'adsbygoogle',
            'data-ad-client' => $client,
            'data-ad-slot' => (string) $ad->getSetting('slot'),
        ];

        if ($format === 'fixed') {
            // Google's own convention for a fixed unit, and its script reads it from here.
            $attributes['style'] = sprintf('display:inline-block;width:%dpx;height:%dpx', (int) $ad->width, (int) $ad->height);
        } else {
            $attributes['data-ad-format'] = $format;

            if ($ad->getSetting('fullWidth')) {
                $attributes['data-full-width-responsive'] = 'true';
            }
        }

        return Html::tag('ins', '', $attributes)
            .Html::tag('script', '', [
                'async' => true,
                'src' => self::ADSENSE_SCRIPT.'?client='.rawurlencode($client),
                'crossorigin' => 'anonymous',
            ])
            .'<script>(window.adsbygoogle = window.adsbygoogle || []).push({});</script>';
    }

    private function gamHtml(Ad $ad): string
    {
        $path = (string) $ad->getSetting('unitPath');
        $network = Plugin::getInstance()->getSettings()->getGamNetworkCode();

        if (! str_starts_with($path, '/')) {
            $path = '/'.$network.'/'.$path;
        }

        $sizes = [];

        foreach (preg_split('/\s*,\s*/', trim((string) $ad->getSetting('sizes'))) ?: [] as $size) {
            if (strtolower($size) === 'fluid') {
                $sizes[] = 'fluid';
            } elseif (preg_match('/^(\d+)x(\d+)$/i', $size, $m)) {
                $sizes[] = [(int) $m[1], (int) $m[2]];
            }
        }

        $id = 'addi-gam-'.$ad->id.'-'.(++$this->sequence).'-'.substr(md5(uniqid('', true)), 0, 6);

        $js = 'window.googletag=window.googletag||{cmd:[]};googletag.cmd.push(function(){'
            .'googletag.defineSlot('.json_encode($path, self::JSON_FLAGS).','.json_encode($sizes, self::JSON_FLAGS).','.json_encode($id, self::JSON_FLAGS).')'
            .'.addService(googletag.pubads());googletag.enableServices();googletag.display('.json_encode($id, self::JSON_FLAGS).');});';

        return Html::tag('div', '', ['id' => $id, 'class' => 'addi-gam'])
            .Html::tag('script', '', ['async' => true, 'src' => self::GPT_SCRIPT, 'crossorigin' => 'anonymous'])
            .'<script>'.$js.'</script>';
    }

    /**
     * The tracked link for an ad, or null when it has nowhere to go (or click tracking is off, in
     * which case the ad's own URL).
     */
    public function clickUrl(Ad $ad, int $siteId, string $placementUid = ''): ?string
    {
        if ($ad->url === null || $ad->url === '' || ! Ad::isSafeUrl($ad->url)) {
            return null;
        }

        $plugin = Plugin::getInstance();

        if (! $plugin->getSettings()->trackClicks) {
            return $ad->url;
        }

        return action_url('addi/link/follow', [
            Tokens::PARAM => app(Tokens::class)->click((int) $ad->id, $siteId, $placementUid),
        ]);
    }

    /**
     * Markup for a code placement: every eligible ad in the item, in order. Code that needs
     * consent waits in a `<template>` for the runtime; code that does not is written as it is,
     * so a head script works with no runtime at all.
     */
    public function codeBlock(Placement $placement, Context $context): string
    {
        $plugin = Plugin::getInstance();

        if (! app(Matcher::class)->placementServes($placement, $context)) {
            return '';
        }

        $consentOff = app(Consent::class)->effectiveMode() === Settings::CONSENT_OFF;
        $html = '';

        foreach (app(Matcher::class)->candidates($placement->itemType, $placement->itemUid, $context) as $candidate) {
            $ad = $candidate['ad'];

            if (! $this->isRenderable($ad)) {
                continue;
            }

            $code = $this->creative($ad, $context->siteId, (string) $placement->uid);

            if ($ad->consent === '' || $consentOff) {
                $html .= $code;
            } else {
                $html .= Html::tag('template', $code, [
                    'data-addi-code' => json_encode(['c' => $ad->consent], self::JSON_FLAGS),
                ]);
            }
        }

        return $html;
    }

    // Runtime
    // -------------------------------------------------------------------------

    /**
     * The stylesheet, configuration and script — once per page.
     */
    public function runtimeTags(?string $scriptNonce = null, ?string $styleNonce = null): string
    {
        $plugin = Plugin::getInstance();
        $version = '?v='.rawurlencode((string) $plugin->version);

        try {
            $css = $plugin->asset('runtime/addi.css').$version;
            $js = $plugin->asset('runtime/addi.js').$version;
        } catch (Throwable) {
            return '';
        }

        return Html::tag('link', '', array_filter([
            'rel' => 'stylesheet',
            'href' => $css,
            'nonce' => $styleNonce,
            'data-addi-runtime' => true,
        ]))
            .Html::tag('script', (string) json_encode($this->runtimeConfig(), self::JSON_FLAGS), [
                'type' => 'application/json',
                'id' => 'addi-config',
            ])
            .Html::tag('script', '', array_filter([
                'src' => $js,
                'defer' => true,
                'nonce' => $scriptNonce,
                'data-addi-runtime' => true,
            ]));
    }

    /** @return array<string, mixed> */
    public function runtimeConfig(): array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $isPro = $plugin->isPro();

        return array_filter([
            'seen' => action_url('addi/signal/seen'),
            'serve' => app(Matcher::class)->serverDelivery() ? action_url('addi/serve/slot') : null,
            'trigger' => $settings->getImpressionTrigger(),
            'track' => $this->tracking() && $settings->trackImpressions,
            'consent' => app(Consent::class)->runtimeConfig(),
            'lazy' => $settings->lazyLoad && Edition::allowsLazyLoading($isPro) ? $settings->lazyMargin : 0,
            'adblock' => $settings->adblockDetection && Edition::allowsAdblockFallback($isPro),
            'pro' => $isPro,
            'tz' => Cms::systemTimezone(),
        ], static fn ($v) => $v !== null);
    }

    /**
     * Whether this render should carry impression tokens: not a preview, not the CP.
     */
    public function tracking(): bool
    {
        if (app()->runningInConsole()) {
            return true;
        }

        $request = request();

        return ! $request->isCpRequest() && ! app(Visitors::class)->isPreview($request);
    }
}
