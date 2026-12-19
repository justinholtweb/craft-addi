<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\models\Targeting;
use justinholtweb\addi\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Placements. Project config, so administrators only, and only where admin changes are allowed.
 */
class PlacementsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireAdmin($action->id !== 'index' && $action->id !== 'edit');

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $items = [];

        foreach ($plugin->placements->getAllPlacements() as $placement) {
            $items[$placement->uid] = $this->itemLabel($placement->itemType, $placement->itemUid);
        }

        return $this->renderTemplate('addi/placements/_index', [
            'placements' => $plugin->placements->getAllPlacements(),
            'items' => $items,
            'isPro' => $plugin->isPro(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionEdit(?string $placementUid = null, ?Placement $placement = null): Response
    {
        $plugin = Plugin::getInstance();

        if ($placement === null) {
            if ($placementUid !== null) {
                $placement = $plugin->placements->getPlacementByUid($placementUid);

                if ($placement === null) {
                    throw new NotFoundHttpException('Placement not found');
                }
            } else {
                $placement = new Placement();
                $type = (string)$this->request->getQueryParam('type', Placement::TYPE_MANUAL);
                $placement->type = in_array($type, Placement::TYPES, true) ? $type : Placement::TYPE_MANUAL;
            }
        }

        $groupOptions = [['label' => Craft::t('addi', 'Choose a group…'), 'value' => '']];

        foreach ($plugin->groups->getAllGroups() as $group) {
            $groupOptions[] = ['label' => $group->name, 'value' => $group->uid];
        }

        $itemAd = $placement->itemType === Placement::ITEM_AD && $placement->itemUid ? $plugin->ads->getAdByUid($placement->itemUid) : null;
        $fallbackAd = $placement->fallbackType === Placement::ITEM_AD && $placement->fallbackUid ? $plugin->ads->getAdByUid($placement->fallbackUid) : null;

        return $this->renderTemplate('addi/placements/_edit', [
            'placement' => $placement,
            'isNew' => !$placement->uid,
            'isPro' => $plugin->isPro(),
            'typeOptions' => Placement::typeOptions(),
            'groupOptions' => $groupOptions,
            'itemAd' => $itemAd,
            'fallbackAd' => $fallbackAd,
            'missingItem' => $placement->itemUid && $this->itemLabel($placement->itemType, $placement->itemUid) === null,
            'adElementType' => Ad::class,
            'sectionOptions' => array_map(static fn($s) => ['label' => Craft::t('site', $s->name), 'value' => $s->uid], Craft::$app->getEntries()->getAllSections()),
            'siteOptions' => array_map(static fn($s) => ['label' => Craft::t('site', $s->getName()), 'value' => $s->uid], Craft::$app->getSites()->getAllSites()),
            'contentSelector' => $plugin->getSettings()->contentSelector,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $request = $this->request;
        $uid = $request->getBodyParam('placementUid');
        $placement = $uid ? $plugin->placements->getPlacementByUid((string)$uid) : new Placement();

        if ($placement === null) {
            throw new NotFoundHttpException('Placement not found');
        }

        $previousType = $uid ? $placement->type : null;

        foreach (['name', 'handle', 'type', 'itemType', 'fallbackType', 'selector', 'stickyPosition', 'cssClass', 'trigger', 'layerPosition', 'peelCorner'] as $key) {
            if (($value = $request->getBodyParam($key)) !== null) {
                $placement->$key = trim((string)$value);
            }
        }

        foreach (['paragraph', 'minParagraphs', 'triggerDelay', 'triggerScroll', 'overlayHours', 'refreshSeconds', 'refreshMax'] as $key) {
            if (is_numeric($value = $request->getBodyParam($key))) {
                $placement->$key = (int)$value;
            }
        }

        foreach (['enabled', 'fallbackToEnd', 'closeable'] as $key) {
            if (($value = $request->getBodyParam($key)) !== null) {
                $placement->$key = (bool)$value;
            }
        }

        if ($request->getBodyParam('labelMode') !== null) {
            $placement->label = match ((string)$request->getBodyParam('labelMode')) {
                'none' => '',
                'custom' => (string)$request->getBodyParam('label', ''),
                default => null,
            };
        }

        $placement->itemUid = $this->resolveItem($placement->itemType, $request->getBodyParam('itemGroupUid'), $request->getBodyParam('itemAdId'));
        $placement->fallbackUid = $this->resolveItem($placement->fallbackType, $request->getBodyParam('fallbackGroupUid'), $request->getBodyParam('fallbackAdId'));

        if (($targeting = $request->getBodyParam('targeting')) !== null && is_array($targeting)) {
            $merged = array_merge($placement->getTargeting()->toArray(), $targeting);
            $placement->setTargeting(Targeting::fromArray($merged));
        }

        $proType = $placement->type === Placement::TYPE_STICKY || $placement->isOverlay();

        if (!$plugin->isPro() && $proType && $previousType !== $placement->type) {
            $placement->addError('type', Craft::t('addi', 'This kind of placement needs Addi Pro.'));

            return $this->asModelFailure($placement, Craft::t('addi', 'Couldn’t save the placement.'), 'placement');
        }

        if (!$plugin->placements->savePlacement($placement)) {
            return $this->asModelFailure($placement, Craft::t('addi', 'Couldn’t save the placement.'), 'placement');
        }

        return $this->asModelSuccess($placement, Craft::t('addi', 'Placement saved.'), 'placement', ['uid' => $placement->uid], 'addi/placements');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $placement = $plugin->placements->getPlacementByUid((string)$this->request->getRequiredBodyParam('id'));

        if ($placement === null) {
            throw new NotFoundHttpException('Placement not found');
        }

        $plugin->placements->deletePlacement($placement);

        return $this->asSuccess(Craft::t('addi', 'Placement deleted.'));
    }

    /**
     * The uid a posted group select or ad element select names, checked against what exists — a
     * placement must never point at something that does not.
     */
    private function resolveItem(string $type, mixed $groupUid, mixed $adIds): ?string
    {
        $plugin = Plugin::getInstance();

        if ($type === Placement::ITEM_GROUP) {
            return is_string($groupUid) && $groupUid !== '' ? $plugin->groups->getGroupByUid($groupUid)?->uid : null;
        }

        $id = is_array($adIds) ? reset($adIds) : $adIds;

        return is_numeric($id) ? $plugin->ads->getAdById((int)$id)?->uid : null;
    }

    private function itemLabel(string $type, ?string $uid): ?string
    {
        if (!$uid) {
            return null;
        }

        $plugin = Plugin::getInstance();

        return $type === Placement::ITEM_GROUP
            ? $plugin->groups->getGroupByUid($uid)?->name
            : $plugin->ads->getAdByUid($uid)?->getUiLabel();
    }
}
