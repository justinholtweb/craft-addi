<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Stats;
use JustinHoltWeb\Addi\Services\Tokens;
use JustinHoltWeb\Addi\Services\Visitors;

/**
 * Impressions, reported by the runtime once an ad was shown. `actions/addi/signal/seen`.
 *
 * Anonymous and a GET, both on purpose: visitors are anonymous, and the tokens ride in cached HTML
 * where a CSRF token would be stale for everyone. What makes it safe to expose is the token — it
 * names exactly one ad, site and placement, and is signed. The worst a replay can do is inflate a
 * number, bounded by the rate limit and the dedupe window.
 *
 * Always answers 204, whatever happened. A beacon that answered 403 to a robot would be teaching
 * it how to look like a person. It loads no template, starts no session, and sets no cookie.
 */
class SignalController
{
    /** Tokens one request may carry: a page with a grid or two, not a flood. */
    public const int MAX_TOKENS = 24;

    public function __invoke(Request $request, Tokens $tokens, Visitors $visitors, Stats $stats): Response
    {
        $settings = Plugin::getInstance()->getSettings();
        $posted = $request->input(Tokens::PARAM, []);
        $posted = array_slice(array_values(array_filter((array) $posted, 'is_string')), 0, self::MAX_TOKENS);
        $ip = (string) $request->ip();

        if ($posted !== [] && $settings->trackImpressions && $visitors->isCountableRequest()) {
            foreach (array_unique($posted) as $token) {
                $claim = $tokens->verifyHit($token, Tokens::KIND_IMPRESSION);

                if ($claim === null) {
                    continue;
                }

                // The rate limit is charged per impression, not per request: a batch of 24 is
                // 24 hits. And one visitor re-reporting the same ad in the same slot inside the
                // dedupe window counts once — so a replayed token cannot run down a booked cap.
                if (! $visitors->withinRateLimit($ip)) {
                    break;
                }

                if (! $visitors->isFirstInWindow('seen:'.$claim['adId'].':'.$claim['placementUid'], $settings->impressionDedupeSeconds)) {
                    continue;
                }

                // Only an ad a visitor could have been shown. A draft, disabled or expired ad has
                // no impressions — and counting them would let a script fill one in advance.
                if (Ad::find()->id($claim['adId'])->status(Ad::STATUS_LIVE)->exists()) {
                    $stats->record($claim['adId'], $claim['siteId'], $claim['placementUid'], Stats::KIND_IMPRESSION);
                }
            }
        }

        return response('', 204)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
