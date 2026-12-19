<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers;

use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Context;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Matcher;
use JustinHoltWeb\Addi\Services\Placements;
use JustinHoltWeb\Addi\Services\Renderer;
use JustinHoltWeb\Addi\Services\Rotation;
use JustinHoltWeb\Addi\Services\Tokens;

/**
 * Server delivery (Pro): the slot asks, per visitor, which ads it may show.
 * `actions/addi/serve/slot`.
 *
 * The page decided its page rules when it rendered and signed the result into the slot token, so
 * this endpoint never needs to know which page asked, and a visitor cannot add an ad the page did
 * not allow. What it adds is everything that needs one central, uncached answer: the live status
 * *right now* (booked caps are exact here), the account rules (signed in, user group, country),
 * and the rotation order, drawn where the visitor cannot influence it.
 *
 * It answers with candidates in rotation order rather than one winner, because consent and the
 * visitor rules are still the browser's to decide — it takes the first it may show.
 *
 * Never cached (`no-store`), never starts a session for a visitor without a session cookie, never
 * sets a cookie.
 */
class ServeController
{
    public function __invoke(Request $request, Tokens $tokens): JsonResponse
    {
        $plugin = Plugin::getInstance();
        $claim = $tokens->verifySlot((string) $request->input(Tokens::PARAM, ''));
        $payload = ['c' => [], 'f' => []];

        if ($claim !== null && $plugin->getSettings()->enabled) {
            $site = Sites::getSiteById($claim['siteId']);

            if ($site !== null) {
                Sites::setCurrentSite($site);
                $context = Context::fromRequest($request);

                $payload['c'] = $this->candidates($claim['adIds'], $claim, $context);
                $payload['f'] = $this->candidates($claim['fallbackIds'], $claim, $context);
            }
        }

        return response()->json($payload)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * @param  int[]  $ids
     * @param  array{placementUid: string, siteId: int, mode: string}  $claim
     * @return array<int, array<string, mixed>>
     */
    private function candidates(array $ids, array $claim, Context $context): array
    {
        if ($ids === []) {
            return [];
        }

        $plugin = Plugin::getInstance();
        $renderer = app(Renderer::class);
        $matcher = app(Matcher::class);
        $isPro = $plugin->isPro();
        $placement = $claim['placementUid'] !== '' ? app(Placements::class)->getPlacementByUid($claim['placementUid']) : null;
        $label = $placement->label ?? $plugin->getSettings()->adLabel;
        $weights = [];

        if ($placement !== null && $placement->itemType === Placement::ITEM_GROUP) {
            foreach (app(Ads::class)->getGroupAds((string) $placement->itemUid) as $member) {
                $weights[(int) $member->id] = (int) ($member->groupWeight ?? $member->weight);
            }
        }

        $candidates = [];

        foreach (Ad::find()->id($ids)->fixedOrder()->status(Ad::STATUS_LIVE)->all() as $ad) {
            if (! $isPro && $ad->usesPro()) {
                continue;
            }

            if (! $matcher->accountMatches($ad->getTargeting(), $context, $isPro) || ! $renderer->isRenderable($ad)) {
                continue;
            }

            $weight = $weights[(int) $ad->id] ?? max(1, $ad->weight);

            if ($weight <= 0) {
                continue;
            }

            $candidates[] = ['ad' => $ad, 'weight' => $weight];
        }

        $out = [];

        foreach (app(Rotation::class)->order($candidates, $claim['mode']) as $candidate) {
            $ad = $candidate['ad'];
            $data = $renderer->candidateData($ad, $candidate['weight'], $context->siteId, $claim['placementUid']);
            $data['h'] = $renderer->adHtml($ad, $context->siteId, $claim['placementUid'], $label);
            $out[] = $data;
        }

        return $out;
    }
}
