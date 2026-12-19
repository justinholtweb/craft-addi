<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Targeting;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\services\Consent;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The ad index and edit screen.
 *
 * Thin on purpose: the rules that matter — who may write code, purification, URL safety — are in
 * the element's validation, so they hold for every save path and not just this one.
 */
class AdsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_ADS);

        return $this->renderTemplate('addi/ads/_index');
    }

    public function actionEdit(?int $adId = null, ?Ad $ad = null): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_ADS);
        $plugin = Plugin::getInstance();

        if ($ad === null) {
            if ($adId !== null) {
                $ad = $plugin->ads->getAdById($adId);

                if ($ad === null) {
                    throw new NotFoundHttpException('Ad not found');
                }
            } else {
                $this->requirePermission(Plugin::PERMISSION_MANAGE_ADS);
                $ad = new Ad();
                $type = (string)$this->request->getQueryParam('type', Ad::TYPE_IMAGE);
                $ad->type = in_array($type, Ad::TYPES, true) ? $type : Ad::TYPE_IMAGE;
                $ad->consent = Ad::defaultConsentFor($ad->type);
                $ad->enabled = true;
            }
        }

        $user = Craft::$app->getUser()->getIdentity();
        $isPro = $plugin->isPro();

        return $this->renderTemplate('addi/ads/_edit', [
            'ad' => $ad,
            'isNew' => !$ad->id,
            'title' => $ad->id ? $ad->getUiLabel() : Craft::t('addi', 'New ad'),
            'isPro' => $isPro,
            'canSave' => $user !== null && $user->can(Plugin::PERMISSION_MANAGE_ADS) && ($ad->id ? true : $ad->canSave($user)),
            'canWriteCode' => $user !== null && $user->can(Plugin::PERMISSION_CODE_ADS),
            'canDelete' => $ad->id && $user !== null && $user->can(Plugin::PERMISSION_DELETE_ADS),
            'typeOptions' => Ad::typeOptions(),
            'consentOptions' => Consent::categoryOptions(),
            'groups' => $plugin->groups->getAllGroups(),
            'groupWeights' => $ad->getGroupWeights(),
            'sectionOptions' => $this->sectionOptions(),
            'siteOptions' => $this->siteOptions(),
            'userGroupOptions' => $this->userGroupOptions(),
            'advertiserOptions' => $isPro ? $this->advertiserOptions() : [],
            'allowsCampaigns' => Edition::allowsCampaigns($isPro),
            'allowsTargeting' => Edition::allowsAdvancedTargeting($isPro),
            'pausedOnLite' => !$isPro && $ad->id && $ad->usesPro(),
            'renderable' => !$ad->id || $plugin->renderer->isRenderable($ad),
            'publisherId' => $plugin->getSettings()->getAdsensePublisherId(),
            'networkCode' => $plugin->getSettings()->getGamNetworkCode(),
            'previewHtml' => $ad->id && $plugin->renderer->isRenderable($ad)
                ? $plugin->renderer->creative($ad, (int)Craft::$app->getSites()->getPrimarySite()->id)
                : null,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_ADS);

        $plugin = Plugin::getInstance();
        $request = $this->request;
        $adId = $request->getBodyParam('adId');
        $user = Craft::$app->getUser()->getIdentity();

        if ($adId) {
            $ad = $plugin->ads->getAdById((int)$adId);

            if ($ad === null) {
                throw new NotFoundHttpException('Ad not found');
            }
        } else {
            $ad = new Ad();
        }

        $previousType = $ad->id ? $ad->type : null;

        $ad->title = (string)$request->getBodyParam('title', $ad->title);
        $ad->handle = trim((string)$request->getBodyParam('handle', $ad->handle));

        if ($ad->handle === '' && $ad->title !== '') {
            $ad->handle = $plugin->ads->newHandleFor((string)$ad->title);
        }

        $ad->type = (string)$request->getBodyParam('type', $ad->type);
        $ad->enabled = (bool)$request->getBodyParam('enabled', $ad->enabled);
        $ad->url = $request->getBodyParam('url', $ad->url);
        $ad->newWindow = (bool)$request->getBodyParam('newWindow', $ad->newWindow);
        $ad->rel = (string)$request->getBodyParam('rel', $ad->rel);
        $ad->consent = (string)$request->getBodyParam('consent', $ad->consent);
        $ad->weight = $this->int($request->getBodyParam('weight'), $ad->weight);
        $ad->notes = $request->getBodyParam('notes', $ad->notes);
        $ad->altText = $request->getBodyParam('altText', $ad->altText);
        $ad->width = $this->nullableInt($request->getBodyParam('width', $ad->width));
        $ad->height = $this->nullableInt($request->getBodyParam('height', $ad->height));

        $assetIds = $request->getBodyParam('assetId');

        if ($assetIds !== null) {
            $ad->assetId = is_array($assetIds) && $assetIds !== [] ? (int)reset($assetIds) : null;
        }

        if (($html = $request->getBodyParam('html')) !== null) {
            $ad->html = (string)$html;
        }

        // Only read when posted: an editor without the code permission is shown the code read-only
        // and posts nothing, so the stored code is untouched and the "trust by diff" check passes.
        if (($code = $request->getBodyParam('code')) !== null) {
            $ad->code = (string)$code;
        }

        if (($settings = $request->getBodyParam('settings')) !== null) {
            $ad->setSettings((array)$settings);
        }

        if ($request->getBodyParam('startDate') !== null) {
            $ad->startDate = DateTimeHelper::toDateTime($request->getBodyParam('startDate')) ?: null;
        }

        if ($request->getBodyParam('endDate') !== null) {
            $ad->endDate = DateTimeHelper::toDateTime($request->getBodyParam('endDate')) ?: null;
        }

        $isPro = $plugin->isPro();

        if (Edition::allowsCampaigns($isPro)) {
            $ad->maxImpressions = $this->nullableInt($request->getBodyParam('maxImpressions', $ad->maxImpressions));
            $ad->maxClicks = $this->nullableInt($request->getBodyParam('maxClicks', $ad->maxClicks));
            $ad->advertiserId = $this->nullableInt($request->getBodyParam('advertiserId', $ad->advertiserId));
        }

        if (($targeting = $request->getBodyParam('targeting')) !== null && is_array($targeting)) {
            $current = $ad->getTargeting()->toArray();

            if (!Edition::allowsAdvancedTargeting($isPro)) {
                // Lite cannot add Pro conditions, but a save must not erase ones a Pro licence set.
                $targeting = array_intersect_key($targeting, array_flip(['pages', 'uriInclude', 'uriExclude', 'sectionUids', 'siteUids', 'devices']));
            }

            $ad->setTargeting(Targeting::fromArray(array_merge($current, $targeting)));
        }

        if ($request->getBodyParam('groupsPosted')) {
            $weights = [];

            foreach ((array)$request->getBodyParam('groups', []) as $uid => $row) {
                if (is_array($row) && !empty($row['on']) && $plugin->groups->getGroupByUid((string)$uid)) {
                    $weights[(string)$uid] = $this->int($row['weight'] ?? null, $ad->weight);
                }
            }

            $ad->setGroupWeights($weights);
        }

        if (!$isPro && $ad->isNetwork() && $previousType !== $ad->type) {
            $ad->addError('type', Craft::t('addi', 'AdSense and Google Ad Manager ads need Addi Pro. Paste the network’s code into a code ad instead.'));

            return $this->failure($ad);
        }

        if ($user === null || !$ad->canSave($user)) {
            throw new ForbiddenHttpException('You may not save this ad.');
        }

        if (!Craft::$app->getElements()->saveElement($ad)) {
            return $this->failure($ad);
        }

        return $this->asModelSuccess($ad, Craft::t('addi', 'Ad saved.'), 'ad', [
            'id' => $ad->id,
        ], $ad->getCpEditUrl());
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_DELETE_ADS);

        $ad = Plugin::getInstance()->ads->getAdById((int)$this->request->getRequiredBodyParam('adId'));

        if ($ad === null) {
            throw new NotFoundHttpException('Ad not found');
        }

        Craft::$app->getElements()->deleteElement($ad);

        return $this->asSuccess(Craft::t('addi', 'Ad deleted.'), [], 'addi/ads');
    }

    /** Emails a buyer their upload link again (bought ads only). */
    public function actionResendUploadLink(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE_ADVERTISERS);
        $plugin = Plugin::getInstance();
        $ad = Ad::find()->id((int)$this->request->getRequiredBodyParam('adId'))->status(null)->one();

        if ($ad === null || !$ad->orderId) {
            throw new NotFoundHttpException('Ad not found');
        }

        if (!$plugin->shop->acceptsCreative($ad) || !$plugin->shop->sendCreativeRequest($ad)) {
            return $this->asFailure(Craft::t('addi', 'The upload link could not be sent.'));
        }

        return $this->asSuccess(Craft::t('addi', 'Upload link sent.'));
    }

    private function failure(Ad $ad): ?Response
    {
        return $this->asModelFailure($ad, Craft::t('addi', 'Couldn’t save the ad.'), 'ad');
    }

    private function int(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int)$value : $default;
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) && (int)$value > 0 ? (int)$value : null;
    }

    /** @return array<int, array{label: string, value: string}> */
    private function sectionOptions(): array
    {
        $options = [];

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $options[] = ['label' => Craft::t('site', $section->name), 'value' => $section->uid];
        }

        return $options;
    }

    /** @return array<int, array{label: string, value: string}> */
    private function siteOptions(): array
    {
        return array_map(static fn($site) => ['label' => Craft::t('site', $site->getName()), 'value' => $site->uid], Craft::$app->getSites()->getAllSites());
    }

    /** @return array<int, array{label: string, value: string}> */
    private function userGroupOptions(): array
    {
        return array_map(static fn($group) => ['label' => Craft::t('site', $group->name), 'value' => $group->uid], Craft::$app->getUserGroups()->getAllGroups());
    }

    /** @return array<int, array{label: string, value: string}> */
    private function advertiserOptions(): array
    {
        $options = [['label' => Craft::t('addi', 'None'), 'value' => '']];

        foreach (Plugin::getInstance()->advertisers->getAllAdvertisers() as $advertiser) {
            $options[] = ['label' => $advertiser->name, 'value' => (string)$advertiser->id];
        }

        return $options;
    }
}
