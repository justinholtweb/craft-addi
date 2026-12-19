<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Sites;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Context;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Amp;
use JustinHoltWeb\Addi\Services\Renderer;

function addiRenderContext(): Context
{
    $site = Sites::getPrimarySite();

    return new Context((int) $site->id, (string) $site->uid, 'blog/post');
}

function addiSlotConfig(string $html): array
{
    preg_match('/data-addi-slot="([^"]*)"/', $html, $m);

    return json_decode(html_entity_decode($m[1] ?? '{}'), true) ?: [];
}

it('renders every candidate inert, with signed tokens and no visitor facts', function () {
    $a = $this->htmlAd('first');
    $b = $this->htmlAd('second', ['targeting' => ['devices' => ['mobile']]]);
    $group = $this->group('pair', [$a, $b]);
    $html = app(Renderer::class)->slot(Placement::ITEM_GROUP, $group->uid, addiRenderContext());

    expect(substr_count($html, '<template data-addi-c'))->toBe(2)
        ->and($html)->toContain('actions/addi/link/follow?addiToken=')
        ->and($html)->not->toContain('{url}')
        ->and($html)->toContain('&quot;dev&quot;:[&quot;mobile&quot;]');
});

it('configures overlays and timed refresh for the runtime (Pro)', function () {
    $group = $this->group('overlaid', [$this->htmlAd('overlay-ad')]);
    $popup = $this->placement('popup', $group, ['type' => Placement::TYPE_POPUP, 'trigger' => Placement::TRIGGER_SCROLL, 'triggerScroll' => 40, 'overlayHours' => 12]);
    $refresh = $this->placement('refreshing', $group, ['type' => Placement::TYPE_MANUAL, 'refreshSeconds' => 45, 'refreshMax' => 3]);
    $peel = $this->placement('peel', $group, ['type' => Placement::TYPE_PEEL, 'peelCorner' => 'top-left']);
    $renderer = app(Renderer::class);

    $popupHtml = $renderer->placementSlot($popup, addiRenderContext());
    expect(addiSlotConfig($popupHtml)['ov'])->toMatchArray(['k' => 'popup', 'tr' => 'scroll', 'tv' => 40, 'h' => 12])
        ->and($popupHtml)->toContain(' hidden')
        ->and($popupHtml)->toContain('addi-popup')
        ->and(addiSlotConfig($renderer->placementSlot($refresh, addiRenderContext()))['rf'])->toBe([45, 3])
        ->and(addiSlotConfig($renderer->placementSlot($peel, addiRenderContext()))['ov']['tr'])->toBe('load');

    $this->useEdition(Plugin::EDITION_LITE);
    expect($renderer->placementSlot($popup, addiRenderContext()))->toBe('')
        ->and(addiSlotConfig($renderer->placementSlot($refresh, addiRenderContext())))->not->toHaveKey('rf');
});

it('swaps candidates for one signed slot token in server delivery (Pro)', function () {
    Plugin::getInstance()->getSettings()->deliveryMode = 'server';
    $group = $this->group('served', [$this->htmlAd('served-ad')]);
    $html = app(Renderer::class)->slot(Placement::ITEM_GROUP, $group->uid, addiRenderContext());

    expect($html)->not->toContain('<template')
        ->and(addiSlotConfig($html))->toHaveKey('s');

    $this->useEdition(Plugin::EDITION_LITE);
    expect(app(Renderer::class)->slot(Placement::ITEM_GROUP, $group->uid, addiRenderContext()))->toContain('<template data-addi-c');
});

it('writes AMP markup for AMP-able ads, blocks on consent, and skips visitor rules (Pro)', function () {
    $settings = Plugin::getInstance()->getSettings();
    $settings->adsensePublisherId = 'ca-pub-1234567890123456';
    $settings->consentMode = 'tcf';

    $adsense = $this->htmlAd('adsense', ['type' => Ad::TYPE_ADSENSE, 'html' => null, 'consent' => 'marketing', 'settings' => ['slot' => '1234567890', 'format' => 'auto']]);
    $visitorOnly = $this->htmlAd('mobile-only', ['type' => Ad::TYPE_ADSENSE, 'html' => null, 'settings' => ['slot' => '1234567890'], 'targeting' => ['devices' => ['mobile']]]);
    $html = $this->htmlAd('rich-amp');
    $group = $this->group('amp', [$adsense, $visitorOnly, $html]);

    $amp = app(Amp::class);
    $markup = $amp->slot(Placement::ITEM_GROUP, $group->uid, addiRenderContext());

    expect($markup)->toContain('<amp-ad')
        ->toContain('type="adsense"')
        ->toContain('data-ad-client="ca-pub-1234567890123456"')
        ->toContain('data-block-on-consent')
        ->toContain('<amp-analytics')
        ->not->toContain('<script src')
        ->and($amp->ampable($visitorOnly))->toBeFalse()
        ->and($amp->ampable($html))->toBeFalse()
        ->and($amp->headTags())->toContain('custom-element="amp-ad"');

    $this->useEdition(Plugin::EDITION_LITE);
    expect($amp->slot(Placement::ITEM_GROUP, $group->uid, addiRenderContext()))->toBe('');
});

it('waits for consent with code in head placements', function () {
    Plugin::getInstance()->getSettings()->consentMode = 'cookie';
    $plain = $this->codeAd('plain-code', ['consent' => '']);
    $gated = $this->codeAd('gated-code', ['consent' => 'marketing']);
    $group = $this->group('codes', [$plain, $gated]);
    $head = $this->placement('head', $group, ['type' => Placement::TYPE_HEAD_CODE]);

    $html = app(Renderer::class)->codeBlock($head, addiRenderContext());

    expect(substr_count($html, '<div class="network">'))->toBe(2)
        ->and(substr_count($html, '<template data-addi-code'))->toBe(1);
});
