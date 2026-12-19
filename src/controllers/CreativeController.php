<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use craft\web\UploadedFile;
use craft\web\View;
use justinholtweb\addi\commerce\AdPackage;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Tokens;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * A buyer uploads the image for an ad they bought (Pro + Commerce).
 *
 * The link is the credential, as with advertiser reports: a `creative`-kind token over the ad and
 * the advertiser's current report key. It accepts an image for that one ad and nothing else, and
 * only until an admin approves the ad.
 *
 * The page is `addi/creative` — a site overrides it by copying
 * `src/templates/_frontend/creative.twig` to `templates/addi/creative.twig`.
 */
class CreativeController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionUpload(): Response
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->shop->isActive()) {
            throw new NotFoundHttpException();
        }

        $token = (string)$this->request->getParam(Tokens::PARAM, '');
        $found = $plugin->shop->adForCreativeToken($token);

        if ($found === null) {
            throw new NotFoundHttpException();
        }

        $ad = $found['ad'];
        $errors = [];
        $done = false;

        if ($this->request->getIsPost()) {
            if (!$plugin->shop->acceptsCreative($ad)) {
                $errors[] = Craft::t('addi', 'This ad is already approved. To change it, please contact us.');
            } else {
                $file = UploadedFile::getInstanceByName('creative');

                if ($file === null || $file->getHasError()) {
                    $errors[] = Craft::t('addi', 'Choose an image to upload.');
                } else {
                    $errors = $plugin->shop->attachCreative($ad, $file->tempName, $file->name, trim((string)$this->request->getBodyParam('altText', '')));
                    $done = $errors === [];
                }
            }
        }

        $package = $ad->packageId ? AdPackage::find()->id($ad->packageId)->status(null)->one() : null;

        $variables = [
            'ad' => $ad,
            'advertiser' => $found['advertiser'],
            'package' => $package,
            'errors' => $errors,
            'done' => $done,
            'open' => $plugin->shop->acceptsCreative($ad),
            'token' => $token,
            'tokenParam' => Tokens::PARAM,
            'maxKb' => $plugin->getSettings()->creativeMaxKb,
        ];

        $view = Craft::$app->getView();
        $response = $view->doesTemplateExist('addi/creative', View::TEMPLATE_MODE_SITE)
            ? $this->renderTemplate('addi/creative', $variables, View::TEMPLATE_MODE_SITE)
            : $this->renderTemplate('addi/_frontend/creative', $variables, View::TEMPLATE_MODE_CP);

        $headers = $response->getHeaders();
        $headers->set('cache-control', 'no-store, private');
        $headers->set('x-robots-tag', 'noindex, nofollow');
        $headers->set('referrer-policy', 'no-referrer');

        return $response;
    }
}
