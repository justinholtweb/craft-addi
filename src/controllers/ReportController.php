<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use craft\web\View;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Tokens;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * An advertiser's report, for the advertiser (Pro).
 *
 * No account: the link is the credential. It is a `report`-kind token over the advertiser's id
 * and current `reportKey`, so it cannot be forged, cannot be turned into any other token, and dies
 * when the key is rotated. It shows that advertiser's ads and nothing else.
 *
 * The page is `addi/report` — a site overrides it by copying `src/templates/_frontend/report.twig`
 * to `templates/addi/report.twig`.
 */
class ReportController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionView(): Response
    {
        $plugin = Plugin::getInstance();

        if (!Edition::allowsFullReports($plugin->isPro())) {
            throw new NotFoundHttpException();
        }

        $token = (string)$this->request->getParam(Tokens::PARAM, '');
        $advertiser = $plugin->advertisers->advertiserForReportToken($token);

        if ($advertiser === null) {
            throw new NotFoundHttpException();
        }

        $adIds = $plugin->advertisers->adIds($advertiser);
        [$from, $to] = $plugin->stats->range(
            $this->request->getParam('from'),
            $this->request->getParam('to'),
        );

        $byAd = [];
        $ads = $adIds ? Ad::find()->id($adIds)->status(null)->indexBy('id')->all() : [];

        foreach ($plugin->stats->byAd($from, $to, $adIds) as $row) {
            $byAd[] = $row + ['ad' => $ads[$row['adId']] ?? null];
        }

        $variables = [
            'advertiser' => $advertiser,
            'ads' => $ads,
            'from' => $from,
            'to' => $to,
            'totals' => $plugin->stats->totals($from, $to, $adIds),
            'daily' => $plugin->stats->daily($from, $to, $adIds),
            'byAd' => $byAd,
            'token' => $token,
            'tokenParam' => Tokens::PARAM,
        ];

        $view = Craft::$app->getView();

        if ($view->doesTemplateExist('addi/report', View::TEMPLATE_MODE_SITE)) {
            $response = $this->renderTemplate('addi/report', $variables, View::TEMPLATE_MODE_SITE);
        } else {
            $response = $this->renderTemplate('addi/_frontend/report', $variables, View::TEMPLATE_MODE_CP);
        }

        $headers = $response->getHeaders();
        $headers->set('cache-control', 'no-store, private');
        $headers->set('x-robots-tag', 'noindex, nofollow');
        $headers->set('referrer-policy', 'no-referrer');

        return $response;
    }
}
