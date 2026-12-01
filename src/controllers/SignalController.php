<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Stats;
use justinholtweb\addi\services\Tokens;
use yii\web\Response;

/**
 * Impressions, reported by the runtime once an ad was shown.
 *
 * Anonymous and CSRF-exempt, both on purpose: visitors are anonymous, and the tokens ride in
 * cached HTML where a CSRF token would be stale for everyone. What makes it safe to expose is the
 * token — it names exactly one ad, site and placement, and is signed. The worst a replay can do is
 * inflate a number, bounded by the rate limit.
 *
 * Always answers 204, whatever happened. A beacon that answered 403 to a robot would be teaching
 * it how to look like a person. It loads no template, starts no session, and sets no cookie.
 */
class SignalController extends Controller
{
    /** Tokens one request may carry: a page with a grid or two, not a flood. */
    public const MAX_TOKENS = 24;

    protected array|bool|int $allowAnonymous = true;

    public $enableCsrfValidation = false;

    public function actionSeen(): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $tokens = $this->request->getParam(Tokens::PARAM, []);
        $tokens = array_slice(array_filter((array)$tokens, 'is_string'), 0, self::MAX_TOKENS);

        $visitors = $plugin->visitors;
        $ip = (string)$this->request->getUserIP();

        if ($tokens !== [] && $settings->trackImpressions && $visitors->isCountableRequest()) {
            foreach (array_unique($tokens) as $token) {
                $claim = $plugin->tokens->verifyHit($token, Tokens::KIND_IMPRESSION);

                if ($claim === null) {
                    continue;
                }

                // The rate limit is charged per impression, not per request: a batch of 24 is
                // 24 hits. And one visitor re-reporting the same ad in the same slot inside the
                // dedupe window counts once — so a replayed token cannot run down a booked cap.
                if (!$visitors->withinRateLimit($ip)) {
                    break;
                }

                if (!$visitors->isFirstInWindow('seen:' . $claim['adId'] . ':' . $claim['placementUid'], $settings->impressionDedupeSeconds)) {
                    continue;
                }

                // Only an ad a visitor could have been shown. A draft, disabled or expired ad has
                // no impressions — and counting them would let a script fill one in advance.
                $ad = Ad::find()->id($claim['adId'])->status(Ad::STATUS_LIVE)->one();

                if ($ad !== null) {
                    $plugin->stats->record($claim['adId'], $claim['siteId'], $claim['placementUid'], Stats::KIND_IMPRESSION);
                }
            }
        }

        return $this->blank();
    }

    private function blank(): Response
    {
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->content = '';
        $response->setStatusCode(204);

        $headers = $response->getHeaders();
        $headers->set('cache-control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $headers->set('x-robots-tag', 'noindex, nofollow');

        return $response;
    }
}
