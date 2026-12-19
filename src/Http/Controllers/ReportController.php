<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers;

use CraftCms\Cms\View\TemplateMode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Advertisers;
use JustinHoltWeb\Addi\Services\Stats;
use JustinHoltWeb\Addi\Services\Tokens;

use function CraftCms\Cms\template;

/**
 * An advertiser's report, for the advertiser (Pro). `actions/addi/report/view`, as in Addi 5, so
 * links already handed out keep working.
 *
 * No account: the link is the credential. It is a `report`-kind token over the advertiser's id
 * and current `reportKey`, so it cannot be forged, cannot be turned into any other token, and dies
 * when the key is rotated. It shows that advertiser's ads and nothing else.
 *
 * The page is the site template `addi/report` — a site overrides it by creating
 * `templates/addi/report.twig`, exactly as in Addi 5; otherwise Addi's own copy is used.
 */
class ReportController
{
    public function __invoke(Request $request, Advertisers $advertisers, Stats $stats): Response
    {
        if (! Edition::allowsFullReports(Plugin::getInstance()->isPro())) {
            abort(404);
        }

        $token = $request->input(Tokens::PARAM, '');
        $advertiser = is_string($token) ? $advertisers->advertiserForReportToken($token) : null;

        if ($advertiser === null) {
            abort(404);
        }

        $adIds = $advertisers->adIds($advertiser);
        $from = $request->input('from');
        $to = $request->input('to');
        [$from, $to] = $stats->range(is_string($from) ? $from : null, is_string($to) ? $to : null);

        $byAd = [];
        $ads = $adIds ? Ad::find()->id($adIds)->status(null)->indexBy('id')->all() : [];

        foreach ($stats->byAd($from, $to, $adIds) as $row) {
            $byAd[] = $row + ['ad' => $ads[$row['adId']] ?? null];
        }

        $html = template('addi/report', [
            'advertiser' => $advertiser,
            'ads' => $ads,
            'from' => $from,
            'to' => $to,
            'totals' => $stats->totals($from, $to, $adIds),
            'daily' => $stats->daily($from, $to, $adIds),
            'byAd' => $byAd,
            'token' => (string) $token,
            'tokenParam' => Tokens::PARAM,
            'language' => app()->getLocale(),
        ], TemplateMode::Site);

        return response($html, 200)->withHeaders([
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
