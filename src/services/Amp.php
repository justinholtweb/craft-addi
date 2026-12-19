<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Context;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\Plugin;

/**
 * AMP markup (Pro).
 *
 * AMP runs no page JavaScript, so the runtime cannot choose. That moves three decisions:
 *
 * - **Rotation is drawn at render.** A cached AMP copy (Google's AMP cache included) shows the
 *   same draw to everyone until it is refreshed. Network units (`amp-ad`) still rotate inside
 *   the network, which is where most AMP inventory comes from.
 * - **Visitor rules cannot be checked**, so an ad with any (device, referrer, time, frequency
 *   cap…) is left out of AMP rather than shown to everyone. The same fail-closed rule as a
 *   downgrade.
 * - **Consent is AMP's own**: an ad with a consent category carries `data-block-on-consent`,
 *   which waits for the page's `<amp-consent>`.
 *
 * Impressions are counted by `amp-analytics` on the same rule as the runtime (half in view for a
 * second), through the same signed endpoint. Rich-content and code ads have no AMP form and are
 * skipped.
 *
 * The injector never touches an AMP document (see {@see isAmpDocument()}): Addi's runtime would
 * make the page invalid.
 */
class Amp extends Component
{
    public const AMP_AD_SCRIPT = 'https://cdn.ampproject.org/v0/amp-ad-0.1.js';
    public const AMP_ANALYTICS_SCRIPT = 'https://cdn.ampproject.org/v0/amp-analytics-0.1.js';

    /** The ad types that have an AMP form. */
    public const TYPES = [Ad::TYPE_IMAGE, Ad::TYPE_ADSENSE, Ad::TYPE_GAM];

    private int $sequence = 0;

    public static function isAmpDocument(string $html): bool
    {
        return preg_match('/<html\b[^>]*\s(?:amp|⚡)(?:[\s=>\/])/iu', substr($html, 0, 4096)) === 1;
    }

    /** The `<head>` tags an AMP page needs for Addi's markup. */
    public function headTags(): string
    {
        if (!$this->allowed()) {
            return '';
        }

        return Html::tag('script', '', ['async' => true, 'custom-element' => 'amp-ad', 'src' => self::AMP_AD_SCRIPT])
            . Html::tag('script', '', ['async' => true, 'custom-element' => 'amp-analytics', 'src' => self::AMP_ANALYTICS_SCRIPT]);
    }

    public function placement(Placement $placement, Context $context): string
    {
        $plugin = Plugin::getInstance();

        if (!$this->allowed() || $placement->isCode() || !$plugin->matcher->placementServes($placement, $context)) {
            return '';
        }

        // A placement's own device rule is a visitor rule too.
        if ($placement->getTargeting()->devices !== []) {
            return '';
        }

        return $this->slot($placement->itemType, $placement->itemUid, $context, $placement);
    }

    public function slot(string $itemType, ?string $itemUid, Context $context, ?Placement $placement = null): string
    {
        $plugin = Plugin::getInstance();

        if (!$this->allowed()) {
            return '';
        }

        $candidates = array_values(array_filter(
            $plugin->matcher->candidates($itemType, $itemUid, $context),
            fn(array $c) => $this->ampable($c['ad']),
        ));

        if ($candidates === []) {
            return '';
        }

        $group = $plugin->matcher->groupFor($itemType, $itemUid);
        $isPro = $plugin->isPro();
        $mode = $group?->effectiveMode($isPro) ?? Group::MODE_RANDOM;
        $count = $mode === Group::MODE_GRID ? $plugin->rotation->slotCount($group, $isPro) : 1;
        $chosen = array_slice($plugin->rotation->order($candidates, $mode), 0, $count);

        $placementUid = (string)($placement->uid ?? '');
        $label = $placement->label ?? $plugin->getSettings()->adLabel;
        $inner = '';

        foreach ($chosen as $candidate) {
            $inner .= $this->adMarkup($candidate['ad'], $context->siteId, $placementUid, $label);
        }

        $classes = ['addi-amp'];

        if ($placement !== null) {
            $classes[] = 'addi-slot--' . $placement->handle;

            if ($placement->cssClass !== '') {
                $classes[] = $placement->cssClass;
            }
        }

        return $inner === '' ? '' : Html::tag('div', $inner, ['class' => $classes]);
    }

    /** Whether an ad can be drawn on an AMP page at all. */
    public function ampable(Ad $ad): bool
    {
        return in_array($ad->type, self::TYPES, true)
            && $ad->getTargeting()->browserRules() === []
            && Plugin::getInstance()->renderer->isRenderable($ad);
    }

    public function adMarkup(Ad $ad, int $siteId, string $placementUid = '', ?string $label = null): string
    {
        $plugin = Plugin::getInstance();
        $id = 'addi-amp-' . $ad->id . '-' . (++$this->sequence);
        $blockOnConsent = $ad->consent !== '' && $plugin->consent->effectiveMode() !== Settings::CONSENT_OFF;

        $creative = match ($ad->type) {
            Ad::TYPE_IMAGE => $this->image($ad, $siteId, $placementUid, $id, $blockOnConsent),
            Ad::TYPE_ADSENSE => $this->adsense($ad, $id, $blockOnConsent),
            Ad::TYPE_GAM => $this->gam($ad, $id, $blockOnConsent),
            default => '',
        };

        if ($creative === '') {
            return '';
        }

        $labelHtml = $label !== null && trim($label) !== ''
            ? Html::tag('span', Html::encode(Craft::t('site', $label)), ['class' => 'addi-label'])
            : '';

        return Html::tag('div', $labelHtml . $creative . $this->analytics($ad, $siteId, $placementUid, $id, $blockOnConsent), [
            'class' => ['addi-ad', 'addi-ad--' . $ad->type],
        ]);
    }

    private function image(Ad $ad, int $siteId, string $placementUid, string $id, bool $blockOnConsent): string
    {
        $asset = $ad->getAsset();
        $src = $asset?->getUrl();
        $width = $ad->width ?? $asset?->getWidth();
        $height = $ad->height ?? $asset?->getHeight();

        // AMP needs the size up front; an image without one cannot be laid out.
        if ($asset === null || $src === null || !$width || !$height) {
            return '';
        }

        $img = Html::tag('amp-img', '', array_filter([
            'id' => $id,
            'src' => $src,
            'alt' => (string)($ad->altText ?? $asset->alt ?? ''),
            'width' => (int)$width,
            'height' => (int)$height,
            'layout' => 'responsive',
            'data-block-on-consent' => $blockOnConsent ? true : null,
        ], static fn($v) => $v !== null));

        $click = Plugin::getInstance()->renderer->clickUrl($ad, $siteId, $placementUid);

        return $click === null ? $img : Html::tag('a', $img, Plugin::getInstance()->renderer->linkAttributes($ad, $click));
    }

    private function adsense(Ad $ad, string $id, bool $blockOnConsent): string
    {
        $client = Plugin::getInstance()->getSettings()->getAdsensePublisherId();
        $fixed = $ad->getSetting('format', 'auto') === 'fixed' && $ad->width && $ad->height;

        $attributes = [
            'id' => $id,
            'type' => 'adsense',
            'data-ad-client' => $client,
            'data-ad-slot' => (string)$ad->getSetting('slot'),
            'data-block-on-consent' => $blockOnConsent ? true : null,
        ];

        if ($fixed) {
            $attributes += ['width' => (int)$ad->width, 'height' => (int)$ad->height];
        } else {
            // Google's responsive AMP unit.
            $attributes += ['width' => '100vw', 'height' => 320, 'data-auto-format' => 'rspv', 'data-full-width' => true];
        }

        return Html::tag('amp-ad', $fixed ? '' : Html::tag('div', '', ['overflow' => true]), array_filter($attributes, static fn($v) => $v !== null));
    }

    private function gam(Ad $ad, string $id, bool $blockOnConsent): string
    {
        $path = (string)$ad->getSetting('unitPath');

        if (!str_starts_with($path, '/')) {
            $path = '/' . Plugin::getInstance()->getSettings()->getGamNetworkCode() . '/' . $path;
        }

        $sizes = [];

        foreach (preg_split('/\s*,\s*/', trim((string)$ad->getSetting('sizes'))) ?: [] as $size) {
            if (preg_match('/^(\d+)x(\d+)$/i', $size, $m)) {
                $sizes[] = [(int)$m[1], (int)$m[2]];
            }
        }

        if ($sizes === []) {
            // Fluid only: AMP's fluid layout needs a starting height.
            return Html::tag('amp-ad', '', array_filter([
                'id' => $id,
                'type' => 'doubleclick',
                'data-slot' => $path,
                'layout' => 'fluid',
                'height' => 'fluid',
                'data-block-on-consent' => $blockOnConsent ? true : null,
            ], static fn($v) => $v !== null));
        }

        [$width, $height] = $sizes[0];
        $multi = array_map(static fn(array $s) => $s[0] . 'x' . $s[1], array_slice($sizes, 1));

        return Html::tag('amp-ad', '', array_filter([
            'id' => $id,
            'width' => $width,
            'height' => $height,
            'type' => 'doubleclick',
            'data-slot' => $path,
            'data-multi-size' => $multi !== [] ? implode(',', $multi) : null,
            'data-block-on-consent' => $blockOnConsent ? true : null,
        ], static fn($v) => $v !== null));
    }

    /**
     * `amp-analytics` reporting the impression when half the ad is in view for a second.
     */
    private function analytics(Ad $ad, int $siteId, string $placementUid, string $id, bool $blockOnConsent): string
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->renderer->tracking() || !$plugin->getSettings()->trackImpressions) {
            return '';
        }

        $url = UrlHelper::actionUrl('addi/signal/seen');
        $url .= (str_contains($url, '?') ? '&' : '?') . 'addiToken%5B%5D=' . rawurlencode($plugin->tokens->impression((int)$ad->id, $siteId, $placementUid));

        $config = [
            'requests' => ['seen' => $url],
            'triggers' => [
                'seen' => [
                    'on' => 'visible',
                    'request' => 'seen',
                    'visibilitySpec' => [
                        'selector' => '#' . $id,
                        'visiblePercentageMin' => $plugin->getSettings()->impressionTrigger === Settings::TRIGGER_VISIBLE ? 50 : 1,
                        'continuousTimeMin' => $plugin->getSettings()->impressionTrigger === Settings::TRIGGER_VISIBLE ? 1000 : 0,
                    ],
                ],
            ],
            'transport' => ['beacon' => false, 'xhrpost' => false, 'image' => true],
        ];

        $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        return Html::tag('amp-analytics', Html::tag('script', (string)$json, ['type' => 'application/json']), array_filter([
            'data-block-on-consent' => $blockOnConsent ? true : null,
        ], static fn($v) => $v !== null));
    }

    private function allowed(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->enabled && Edition::allowsAmp($plugin->isPro());
    }
}
