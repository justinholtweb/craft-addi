<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\addi\commerce\AdPackage;
use justinholtweb\addi\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Ad packages (Pro + Commerce).
 */
class PackagesController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_MANAGE_ADVERTISERS);

        if (!Plugin::getInstance()->shop->isActive()) {
            throw new ForbiddenHttpException('Ad packages need Addi Pro and Craft Commerce.');
        }

        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('addi/packages/_index');
    }

    public function actionEdit(?int $packageId = null, ?AdPackage $package = null): Response
    {
        if ($package === null) {
            $package = $packageId !== null ? AdPackage::find()->id($packageId)->status(null)->one() : new AdPackage();

            if ($package === null) {
                throw new NotFoundHttpException('Package not found');
            }
        }

        $groupOptions = ['' => Craft::t('addi', 'Choose a group…')];

        foreach (Plugin::getInstance()->groups->getAllGroups() as $group) {
            $groupOptions[$group->uid] = $group->name;
        }

        return $this->renderTemplate('addi/packages/_edit', [
            'package' => $package,
            'isNew' => !$package->id,
            'groupOptions' => $groupOptions,
            'currency' => \craft\commerce\Plugin::getInstance()->getStores()->getPrimaryStore()->getCurrency()->getCode(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $request = $this->request;
        $id = $request->getBodyParam('packageId');
        $package = $id ? AdPackage::find()->id((int)$id)->status(null)->one() : new AdPackage();

        if ($package === null) {
            throw new NotFoundHttpException('Package not found');
        }

        $package->title = trim((string)$request->getBodyParam('title', $package->title));
        $package->sku = trim((string)$request->getBodyParam('sku', $package->sku));
        $package->setBasePrice(is_numeric($price = $request->getBodyParam('basePrice')) ? (float)$price : null);
        $package->availableForPurchase = (bool)$request->getBodyParam('availableForPurchase', $package->availableForPurchase);
        $package->groupUid = (string)$request->getBodyParam('groupUid') ?: null;
        $package->autoApprove = (bool)$request->getBodyParam('autoApprove', $package->autoApprove);

        foreach (['maxImpressions', 'maxClicks', 'durationDays', 'creativeWidth', 'creativeHeight'] as $key) {
            $value = $request->getBodyParam($key);
            $package->$key = is_numeric($value) && (int)$value > 0 ? (int)$value : null;
        }

        if (is_numeric($weight = $request->getBodyParam('groupWeight'))) {
            $package->groupWeight = (int)$weight;
        }

        if ($package->siteId === null) {
            $package->siteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
        }

        $package->setScenario(\craft\base\Element::SCENARIO_LIVE);

        if (!Craft::$app->getElements()->saveElement($package)) {
            return $this->asModelFailure($package, Craft::t('addi', 'Couldn’t save the package.'), 'package');
        }

        return $this->asModelSuccess($package, Craft::t('addi', 'Package saved.'), 'package', ['id' => $package->id], 'addi/packages');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $package = AdPackage::find()->id((int)$this->request->getRequiredBodyParam('id'))->status(null)->one();

        if ($package === null) {
            throw new NotFoundHttpException('Package not found');
        }

        Craft::$app->getElements()->deleteElement($package);

        return $this->asSuccess(Craft::t('addi', 'Package deleted.'));
    }
}
