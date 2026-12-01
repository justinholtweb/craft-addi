<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Stats;
use justinholtweb\addi\services\Tokens;
use yii\web\Response;

/**
 * Click-through: count, then redirect to the ad's own URL.
 *
 * **Not an open redirect.** The destination is never read from the request. The token names an
 * ad; the URL comes from that ad's stored row, which validation only lets be http(s) or a path on
 * this site. A token that fails its MAC, names another kind, or names an ad with no URL goes to the
 * site's home page — never anywhere the request says.
 *
 * Deleted, disabled and expired ads still redirect (a visitor holding an old page should not hit
 * an error), but only live ones are counted.
 */
class LinkController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public $enableCsrfValidation = false;

    public function actionFollow(): Response
    {
        $plugin = Plugin::getInstance();
        $token = (string)$this->request->getParam(Tokens::PARAM, '');
        $claim = $token !== '' ? $plugin->tokens->verifyHit($token, Tokens::KIND_CLICK) : null;
        $destination = null;

        if ($claim !== null) {
            $ad = $plugin->ads->getAdById($claim['adId']);

            if ($ad !== null && !$ad->trashed) {
                $destination = $ad->url;

                if ($ad->getStatus() === \justinholtweb\addi\elements\Ad::STATUS_LIVE && $plugin->getSettings()->trackClicks && $this->shouldCountClick($claim)) {
                    $plugin->stats->record($claim['adId'], $claim['siteId'], $claim['placementUid'], Stats::KIND_CLICK);
                }
            }
        }

        if ($destination === null || $destination === '') {
            $destination = UrlHelper::siteUrl('');
        } elseif (str_starts_with($destination, '/')) {
            // A path on this site; never protocol-relative (validation refuses `//`, and so does this).
            $destination = rtrim(UrlHelper::siteUrl(''), '/') . '/' . ltrim($destination, '/');
        }

        $response = $this->redirect($destination, 302);
        $headers = $response->getHeaders();
        $headers->set('cache-control', 'no-store, no-cache, must-revalidate, max-age=0, private');
        $headers->set('x-robots-tag', 'noindex, nofollow');
        $headers->set('referrer-policy', 'strict-origin-when-cross-origin');

        return $response;
    }

    /** @param array{adId: int, siteId: int, placementUid: string} $claim */
    private function shouldCountClick(array $claim): bool
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->visitors->shouldCount()) {
            return false;
        }

        return $plugin->visitors->isFirstInWindow(
            'click:' . $claim['adId'] . ':' . $claim['placementUid'],
            $plugin->getSettings()->clickDedupeSeconds,
        );
    }
}
