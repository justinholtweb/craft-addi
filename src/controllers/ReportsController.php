<?php

declare(strict_types=1);

namespace justinholtweb\addi\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Reports in the CP.
 *
 * Lite sees the last 30 days, per ad. Pro sees any range, per placement, the split-test result and
 * can export. A downgrade hides the older range; nothing is deleted.
 */
class ReportsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_VIEW_REPORTS);

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        [$from, $to] = $this->range();

        $byAd = $plugin->stats->byAd($from, $to);
        $ads = $byAd ? Ad::find()->id(array_column($byAd, 'adId'))->status(null)->indexBy('id')->all() : [];

        $byPlacement = [];

        if (Edition::allowsFullReports($isPro)) {
            foreach ($plugin->stats->byPlacement($from, $to) as $row) {
                $placement = $row['placementUid'] !== '' ? $plugin->placements->getPlacementByUid($row['placementUid']) : null;
                $row['label'] = $row['placementUid'] === ''
                    ? Craft::t('addi', '(template tag, no placement)')
                    : ($placement?->name ?? Craft::t('addi', '(deleted placement)'));
                $byPlacement[] = $row;
            }
        }

        return $this->renderTemplate('addi/reports/index', [
            'from' => $from,
            'to' => $to,
            'isPro' => $isPro,
            'fullReports' => Edition::allowsFullReports($isPro),
            'liteDays' => Edition::LITE_REPORT_DAYS,
            'totals' => $plugin->stats->totals($from, $to),
            'daily' => $plugin->stats->daily($from, $to),
            'byAd' => $byAd,
            'ads' => $ads,
            'byPlacement' => $byPlacement,
            'splitGroups' => array_values(array_filter($plugin->groups->getAllGroups(), static fn(Group $g) => $g->mode === Group::MODE_SPLIT)),
            'canExport' => Edition::allowsFullReports($isPro) && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_EXPORT_REPORTS),
        ]);
    }

    public function actionAd(int $adId): Response
    {
        $plugin = Plugin::getInstance();
        $ad = $plugin->ads->getAdById($adId);

        if ($ad === null) {
            throw new NotFoundHttpException('Ad not found');
        }

        $isPro = $plugin->isPro();
        [$from, $to] = $this->range();

        $byPlacement = [];

        if (Edition::allowsFullReports($isPro)) {
            foreach ($plugin->stats->byPlacement($from, $to, [$adId]) as $row) {
                $placement = $row['placementUid'] !== '' ? $plugin->placements->getPlacementByUid($row['placementUid']) : null;
                $row['label'] = $row['placementUid'] === ''
                    ? Craft::t('addi', '(template tag, no placement)')
                    : ($placement?->name ?? Craft::t('addi', '(deleted placement)'));
                $byPlacement[] = $row;
            }
        }

        return $this->renderTemplate('addi/reports/ad', [
            'ad' => $ad,
            'from' => $from,
            'to' => $to,
            'isPro' => $isPro,
            'fullReports' => Edition::allowsFullReports($isPro),
            'totals' => $plugin->stats->totals($from, $to, [$adId]),
            'daily' => $plugin->stats->daily($from, $to, [$adId]),
            'byPlacement' => $byPlacement,
            'canExport' => Edition::allowsFullReports($isPro) && Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_EXPORT_REPORTS),
        ]);
    }

    public function actionGroup(string $groupUid): Response
    {
        $plugin = Plugin::getInstance();
        $group = $plugin->groups->getGroupByUid($groupUid);

        if ($group === null) {
            throw new NotFoundHttpException('Group not found');
        }

        if (!Edition::allowsFullReports($plugin->isPro())) {
            throw new ForbiddenHttpException('Split-test reports need Addi Pro.');
        }

        [$from, $to] = $this->range();
        $members = $plugin->ads->getGroupAds((string)$group->uid);
        $ads = [];

        foreach ($members as $member) {
            $ads[$member->id] = $member;
        }

        return $this->renderTemplate('addi/reports/group', [
            'group' => $group,
            'from' => $from,
            'to' => $to,
            'ads' => $ads,
            'result' => $plugin->stats->splitTest(array_map('intval', array_keys($ads)), $from, $to),
        ]);
    }

    /** CSV of one row per ad, placement and day (Pro). */
    public function actionExport(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_EXPORT_REPORTS);
        $plugin = Plugin::getInstance();

        if (!Edition::allowsFullReports($plugin->isPro())) {
            throw new ForbiddenHttpException('Exports need Addi Pro.');
        }

        [$from, $to] = $this->range();
        $adId = $this->request->getQueryParam('adId');
        $rows = $plugin->stats->csvRows($from, $to, is_numeric($adId) ? [(int)$adId] : null);

        $handle = fopen('php://temp', 'r+');

        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn($v) => self::csvSafe($v), $row), ',', '"', '\\');
        }

        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);

        return $this->response->sendContentAsFile($csv, "addi-$from-$to.csv", ['mimeType' => 'text/csv']);
    }

    /** A cell that a spreadsheet would read as a formula is prefixed so it is read as text. */
    public static function csvSafe(mixed $value): string|int
    {
        if (is_int($value)) {
            return $value;
        }

        $value = (string)$value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /** @return array{0: string, 1: string} */
    private function range(): array
    {
        $plugin = Plugin::getInstance();

        return $plugin->stats->range(
            $this->request->getQueryParam('from'),
            $this->request->getQueryParam('to'),
            Edition::reportDays($plugin->isPro()),
        );
    }
}
