<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Context;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Tokens;
use yii\web\Response;

/**
 * Server delivery (Pro): the slot asks, per visitor, which ads it may show.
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
 * Never cached (`no-store`), never opens a session for a visitor without a session cookie, never
 * sets a cookie.
 */
class ServeController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public $enableCsrfValidation = false;

    public function actionSlot(): Response
    {
        $plugin = Plugin::getInstance();
        $claim = $plugin->tokens->verifySlot((string)$this->request->getParam(Tokens::PARAM, ''));
        $payload = ['c' => [], 'f' => []];

        if ($claim !== null && $plugin->getSettings()->enabled) {
            $site = Craft::$app->getSites()->getSiteById($claim['siteId']);

            if ($site !== null) {
                Craft::$app->getSites()->setCurrentSite($site);
                $context = Context::fromRequest();

                $payload['c'] = $this->candidates($claim['adIds'], $claim, $context);
                $payload['f'] = $this->candidates($claim['fallbackIds'], $claim, $context);
            }
        }

        $response = $this->asJson($payload);
        $headers = $response->getHeaders();
        $headers->set('cache-control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $headers->set('x-robots-tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * @param int[] $ids
     * @param array{placementUid: string, siteId: int, mode: string} $claim
     * @return array<int, array<string, mixed>>
     */
    private function candidates(array $ids, array $claim, Context $context): array
    {
        if ($ids === []) {
            return [];
        }

        $plugin = Plugin::getInstance();
        $renderer = $plugin->renderer;
        $matcher = $plugin->matcher;
        $isPro = $plugin->isPro();
        $placement = $claim['placementUid'] !== '' ? $plugin->placements->getPlacementByUid($claim['placementUid']) : null;
        $label = $placement?->label ?? $plugin->getSettings()->adLabel;
        $weights = [];

        if ($placement !== null && $placement->itemType === 'group') {
            foreach ($plugin->ads->getGroupAds((string)$placement->itemUid) as $member) {
                $weights[(int)$member->id] = (int)($member->groupWeight ?? $member->weight);
            }
        }

        $candidates = [];

        foreach (Ad::find()->id($ids)->fixedOrder()->status(Ad::STATUS_LIVE)->all() as $ad) {
            if (!$isPro && $ad->usesPro()) {
                continue;
            }

            if (!$matcher->accountMatches($ad->getTargeting(), $context, $isPro) || !$renderer->isRenderable($ad)) {
                continue;
            }

            $weight = $weights[(int)$ad->id] ?? max(1, $ad->weight);

            if ($weight <= 0) {
                continue;
            }

            $candidates[] = ['ad' => $ad, 'weight' => $weight];
        }

        $ordered = $plugin->rotation->order($candidates, $claim['mode']);
        $out = [];

        foreach ($ordered as $candidate) {
            $ad = $candidate['ad'];
            $data = $renderer->candidateData($ad, $candidate['weight'], $context->siteId, $claim['placementUid']);
            $data['h'] = $renderer->adHtml($ad, $context->siteId, $claim['placementUid'], $label);
            $out[] = $data;
        }

        return $out;
    }
}
