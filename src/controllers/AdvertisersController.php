<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Advertiser;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Advertisers (Pro).
 */
class AdvertisersController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_MANAGE_ADVERTISERS);

        if (!Edition::allowsCampaigns(Plugin::getInstance()->isPro())) {
            throw new ForbiddenHttpException('Advertisers need Addi Pro.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $counts = [];

        foreach ($plugin->advertisers->getAllAdvertisers() as $advertiser) {
            $counts[$advertiser->id] = count($plugin->advertisers->adIds($advertiser));
        }

        return $this->renderTemplate('addi/advertisers/_index', [
            'advertisers' => $plugin->advertisers->getAllAdvertisers(),
            'counts' => $counts,
        ]);
    }

    public function actionEdit(?int $advertiserId = null, ?Advertiser $advertiser = null): Response
    {
        $plugin = Plugin::getInstance();

        if ($advertiser === null) {
            $advertiser = $advertiserId !== null ? $plugin->advertisers->getAdvertiserById($advertiserId) : new Advertiser();

            if ($advertiser === null) {
                throw new NotFoundHttpException('Advertiser not found');
            }
        }

        return $this->renderTemplate('addi/advertisers/_edit', [
            'advertiser' => $advertiser,
            'isNew' => !$advertiser->id,
            'ads' => $advertiser->id ? Ad::find()->advertiserId($advertiser->id)->status(null)->all() : [],
            'reportUrl' => $advertiser->id ? $plugin->advertisers->reportUrl($advertiser) : null,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $id = $this->request->getBodyParam('advertiserId');
        $advertiser = $id ? $plugin->advertisers->getAdvertiserById((int)$id) : new Advertiser();

        if ($advertiser === null) {
            throw new NotFoundHttpException('Advertiser not found');
        }

        $advertiser->name = trim((string)$this->request->getBodyParam('name', $advertiser->name));
        $advertiser->email = trim((string)$this->request->getBodyParam('email', $advertiser->email));
        $advertiser->notes = (string)$this->request->getBodyParam('notes', $advertiser->notes);
        $advertiser->reportFrequency = (string)$this->request->getBodyParam('reportFrequency', $advertiser->reportFrequency);

        if (!$plugin->advertisers->saveAdvertiser($advertiser)) {
            return $this->asModelFailure($advertiser, Craft::t('addi', 'Couldn’t save the advertiser.'), 'advertiser');
        }

        return $this->asModelSuccess($advertiser, Craft::t('addi', 'Advertiser saved.'), 'advertiser', ['id' => $advertiser->id], 'addi/advertisers/' . $advertiser->id);
    }

    public function actionRotateKey(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $advertiser = $plugin->advertisers->getAdvertiserById((int)$this->request->getRequiredBodyParam('advertiserId'));

        if ($advertiser === null) {
            throw new NotFoundHttpException('Advertiser not found');
        }

        $plugin->advertisers->rotateKey($advertiser);

        return $this->asSuccess(Craft::t('addi', 'The old report link no longer works.'), [
            'reportUrl' => $plugin->advertisers->reportUrl($advertiser),
        ], 'addi/advertisers/' . $advertiser->id);
    }

    /** Emails the last 30 days now, without moving the scheduled period on. */
    public function actionSendReport(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $advertiser = $plugin->advertisers->getAdvertiserById((int)$this->request->getRequiredBodyParam('advertiserId'));

        if ($advertiser === null) {
            throw new NotFoundHttpException('Advertiser not found');
        }

        if ($advertiser->email === '') {
            return $this->asFailure(Craft::t('addi', 'Add an email address first.'));
        }

        [$from, $to] = $plugin->stats->range(null, null);

        if (!$plugin->reports->send($advertiser, $from, $to, false)) {
            return $this->asFailure(Craft::t('addi', 'The report could not be sent. Check the email settings and the logs.'));
        }

        return $this->asSuccess(Craft::t('addi', 'Report sent to {email}.', ['email' => $advertiser->email]));
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $id = (int)$this->request->getRequiredBodyParam('id');

        if (!Plugin::getInstance()->advertisers->deleteAdvertiserById($id)) {
            throw new NotFoundHttpException('Advertiser not found');
        }

        return $this->asSuccess(Craft::t('addi', 'Advertiser deleted.'), [], 'addi/advertisers');
    }
}
