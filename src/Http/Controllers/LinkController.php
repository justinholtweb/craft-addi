<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Stats;
use JustinHoltWeb\Addi\Services\Tokens;
use JustinHoltWeb\Addi\Services\Visitors;

use function CraftCms\Cms\site_url;

/**
 * Click-through: count, then redirect to the ad's own URL. `actions/addi/link/follow`.
 *
 * **Not an open redirect.** The destination is never read from the request. The token names an
 * ad; the URL comes from that ad's stored row, which validation only lets be http(s) or a path on
 * this site, and which is checked again here. A token that fails its MAC, names another kind, or
 * names an ad with no URL goes to the site's home page — never anywhere the request says.
 *
 * Disabled and expired ads still redirect (a visitor holding an old page should not hit an error),
 * but only live ones are counted.
 */
class LinkController
{
    public function __invoke(Request $request, Tokens $tokens, Ads $ads, Stats $stats, Visitors $visitors): RedirectResponse
    {
        $settings = Plugin::getInstance()->getSettings();
        $token = $request->input(Tokens::PARAM, '');
        $claim = is_string($token) && $token !== '' ? $tokens->verifyHit($token, Tokens::KIND_CLICK) : null;
        $destination = null;

        if ($claim !== null) {
            $ad = $ads->getAdById($claim['adId']);

            if ($ad !== null && ! $ad->trashed && $ad->url !== null && Ad::isSafeUrl($ad->url)) {
                $destination = $ad->url;

                if ($ad->getStatus() === Ad::STATUS_LIVE
                    && $settings->trackClicks
                    && $visitors->shouldCount()
                    && $visitors->isFirstInWindow('click:'.$claim['adId'].':'.$claim['placementUid'], $settings->clickDedupeSeconds)) {
                    $stats->record($claim['adId'], $claim['siteId'], $claim['placementUid'], Stats::KIND_CLICK);
                }
            }
        }

        if ($destination === null) {
            $destination = site_url('');
        } elseif (str_starts_with($destination, '/')) {
            // A path on this site; never protocol-relative (validation refuses `//`, and so does this).
            $destination = rtrim(site_url(''), '/').'/'.ltrim($destination, '/');
        }

        return redirect()->away($destination, 302)->withHeaders([
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ]);
    }
}
