<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers\Cp;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Placements;
use JustinHoltWeb\Addi\Services\Stats;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Reports in the CP.
 *
 * Lite sees the last 30 days, per ad. Pro sees any range, per placement, the split-test result and
 * can export. A downgrade hides the older range; nothing is deleted.
 */
class ReportsController
{
    public function __construct(private readonly Stats $stats, private readonly Ads $ads) {}

    public function index(Request $request): CpScreenResponse
    {
        $isPro = Plugin::getInstance()->isPro();
        $full = Edition::allowsFullReports($isPro);
        [$from, $to] = $this->range($request);

        $byAd = $this->stats->byAd($from, $to);
        $ads = $byAd ? Ad::find()->id(array_column($byAd, 'adId'))->status(null)->indexBy('id')->all() : [];

        $adRows = [];

        foreach ($byAd as $row) {
            $ad = $ads[$row['adId']] ?? null;
            $adRows[] = $row + [
                'label' => $ad ? $ad->getUiLabel() : '#'.$row['adId'],
                'url' => $ad ? cp_url('addi/reports/ads/'.$ad->id, ['from' => $from, 'to' => $to]) : null,
            ];
        }

        $splitGroups = [];

        foreach (app(Groups::class)->getAllGroups() as $group) {
            if ($group->mode === Group::MODE_SPLIT) {
                $splitGroups[] = ['name' => $group->name, 'url' => cp_url('addi/reports/groups/'.$group->uid, ['from' => $from, 'to' => $to])];
            }
        }

        $response = new CpScreenResponse()
            ->title(t('Reports', category: 'addi'))
            ->contentTemplate('addi/reports/_index', [
                'rangeAction' => cp_url('addi/reports'),
                'from' => $from,
                'to' => $to,
                'fullReports' => $full,
                'liteDays' => Edition::LITE_REPORT_DAYS,
                'totals' => $this->stats->totals($from, $to),
                'daily' => $this->stats->daily($from, $to),
                'byAd' => $adRows,
                'byPlacement' => $full ? $this->placementRows($from, $to) : [],
                'splitGroups' => $full ? $splitGroups : [],
            ]);

        if ($this->canExport()) {
            $response->addAltAction(t('Export CSV', category: 'addi'), [
                'href' => cp_url('addi/reports/export', ['from' => $from, 'to' => $to]),
                'external' => true,
            ]);
        }

        return $response;
    }

    public function ad(Request $request, int $adId): CpScreenResponse
    {
        $ad = $this->ads->getAdById($adId) ?? abort(404, 'Ad not found');
        $full = Edition::allowsFullReports(Plugin::getInstance()->isPro());
        [$from, $to] = $this->range($request);

        $response = new CpScreenResponse()
            ->title($ad->getUiLabel())
            ->crumbs([new ActionItem()->label(t('Reports', category: 'addi'))->href(cp_url('addi/reports'))])
            ->contentTemplate('addi/reports/_ad', [
                'rangeAction' => cp_url('addi/reports/ads/'.$ad->id),
                'from' => $from,
                'to' => $to,
                'fullReports' => $full,
                'liteDays' => Edition::LITE_REPORT_DAYS,
                'totals' => $this->stats->totals($from, $to, [$adId]),
                'daily' => $this->stats->daily($from, $to, [$adId]),
                'byPlacement' => $full ? $this->placementRows($from, $to, [$adId]) : [],
            ]);

        $response->addAltAction(t('Edit ad', category: 'addi'), ['href' => (string) $ad->getCpEditUrl()]);

        if ($this->canExport()) {
            $response->addAltAction(t('Export CSV', category: 'addi'), [
                'href' => cp_url('addi/reports/export', ['from' => $from, 'to' => $to, 'adId' => $adId]),
                'external' => true,
            ]);
        }

        return $response;
    }

    public function group(Request $request, string $groupUid): CpScreenResponse
    {
        $group = app(Groups::class)->getGroupByUid($groupUid) ?? abort(404, 'Group not found');
        abort_unless(Edition::allowsFullReports(Plugin::getInstance()->isPro()), 403, 'Split-test reports need Addi Pro.');

        [$from, $to] = $this->range($request);
        $labels = [];

        foreach ($this->ads->getGroupAds((string) $group->uid) as $member) {
            $labels[(int) $member->id] = $member->getUiLabel();
        }

        return new CpScreenResponse()
            ->title(t('Split test: {name}', ['name' => $group->name], category: 'addi'))
            ->crumbs([new ActionItem()->label(t('Reports', category: 'addi'))->href(cp_url('addi/reports'))])
            ->contentTemplate('addi/reports/_group', [
                'rangeAction' => cp_url('addi/reports/groups/'.$group->uid),
                'from' => $from,
                'to' => $to,
                'labels' => $labels,
                'result' => $this->stats->splitTest(array_keys($labels), $from, $to),
            ]);
    }

    /** CSV of one row per ad, placement and day (Pro). */
    public function export(Request $request): Response
    {
        abort_unless(Edition::allowsFullReports(Plugin::getInstance()->isPro()), 403, 'Exports need Addi Pro.');

        [$from, $to] = $this->range($request);
        $adId = $request->query('adId');
        $rows = $this->stats->csvRows($from, $to, is_numeric($adId) ? [(int) $adId] : null);

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            abort(500);
        }

        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn ($v) => self::csvSafe($v), $row), ',', '"', '\\');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="addi-'.$from.'-'.$to.'.csv"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** A cell that a spreadsheet would read as a formula is prefixed so it is read as text. */
    public static function csvSafe(mixed $value): string|int
    {
        if (is_int($value)) {
            return $value;
        }

        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /**
     * @param  int[]|null  $adIds
     * @return list<array<string, mixed>>
     */
    private function placementRows(string $from, string $to, ?array $adIds = null): array
    {
        $placements = app(Placements::class);
        $rows = [];

        foreach ($this->stats->byPlacement($from, $to, $adIds) as $row) {
            $placement = $row['placementUid'] !== '' ? $placements->getPlacementByUid($row['placementUid']) : null;
            $rows[] = $row + [
                'label' => $row['placementUid'] === ''
                    ? t('(template tag, no placement)', category: 'addi')
                    : ($placement->name ?? t('(deleted placement)', category: 'addi')),
            ];
        }

        return $rows;
    }

    private function canExport(): bool
    {
        return Edition::allowsFullReports(Plugin::getInstance()->isPro())
            && (bool) currentUser()?->can(Plugin::PERMISSION_EXPORT_REPORTS);
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $from = $request->query('from');
        $to = $request->query('to');

        return $this->stats->range(
            is_string($from) ? $from : null,
            is_string($to) ? $to : null,
            Edition::reportDays(Plugin::getInstance()->isPro()),
        );
    }
}
