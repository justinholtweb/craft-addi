<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Groups. Project config, so administrators only, and only where admin changes are allowed.
 */
class GroupsController extends Controller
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
        $counts = [];

        foreach ($plugin->groups->getAllGroups() as $group) {
            $counts[$group->uid] = count($plugin->ads->getGroupAds((string)$group->uid));
        }

        return $this->renderTemplate('addi/groups/_index', [
            'groups' => $plugin->groups->getAllGroups(),
            'counts' => $counts,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionEdit(?string $groupUid = null, ?Group $group = null): Response
    {
        $plugin = Plugin::getInstance();

        if ($group === null) {
            if ($groupUid !== null) {
                $group = $plugin->groups->getGroupByUid($groupUid);

                if ($group === null) {
                    throw new NotFoundHttpException('Group not found');
                }
            } else {
                $group = new Group();
            }
        }

        $members = $group->uid ? $plugin->ads->getGroupAds((string)$group->uid) : [];

        return $this->renderTemplate('addi/groups/_edit', [
            'group' => $group,
            'isNew' => !$group->uid,
            'members' => $members,
            'isPro' => $plugin->isPro(),
            'modeOptions' => Group::modeOptions(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'adElementType' => Ad::class,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = Plugin::getInstance();
        $uid = $this->request->getBodyParam('groupUid');
        $group = $uid ? $plugin->groups->getGroupByUid((string)$uid) : new Group();

        if ($group === null) {
            throw new NotFoundHttpException('Group not found');
        }

        $group->name = (string)$this->request->getBodyParam('name', $group->name);
        $group->handle = (string)$this->request->getBodyParam('handle', $group->handle);
        $group->mode = (string)$this->request->getBodyParam('mode', $group->mode);
        $group->count = is_numeric($count = $this->request->getBodyParam('count')) ? (int)$count : $group->count;
        $group->interval = is_numeric($interval = $this->request->getBodyParam('interval')) ? (int)$interval : $group->interval;

        if (!$plugin->isPro() && in_array($group->mode, Group::PRO_MODES, true)) {
            $stored = $uid ? $plugin->groups->getGroupByUid((string)$uid) : null;

            if ($stored === null || $stored->mode !== $group->mode) {
                $group->addError('mode', Craft::t('addi', 'Slider, grid and split-test groups need Addi Pro.'));

                return $this->asModelFailure($group, Craft::t('addi', 'Couldn’t save the group.'), 'group');
            }
        }

        if (!$plugin->groups->saveGroup($group)) {
            return $this->asModelFailure($group, Craft::t('addi', 'Couldn’t save the group.'), 'group');
        }

        // Members: only when the screen posted them (a partial save must not empty a group).
        $adIds = $this->request->getBodyParam('adIds');

        if ($adIds !== null) {
            $plugin->ads->setGroupMembers(
                (string)$group->uid,
                is_array($adIds) ? $adIds : [],
                array_map('intval', array_filter((array)$this->request->getBodyParam('weights', []), 'is_numeric')),
            );
        }

        return $this->asModelSuccess($group, Craft::t('addi', 'Group saved.'), 'group', ['uid' => $group->uid], 'addi/groups');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $group = $plugin->groups->getGroupByUid((string)$this->request->getRequiredBodyParam('id'));

        if ($group === null) {
            throw new NotFoundHttpException('Group not found');
        }

        $plugin->groups->deleteGroup($group);

        return $this->asSuccess(Craft::t('addi', 'Group deleted.'));
    }
}
