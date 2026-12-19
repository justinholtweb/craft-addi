<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\helpers\Db;
use craft\web\View;
use DateInterval;
use DateTime;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Advertiser;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;
use Throwable;

/**
 * Report emails to advertisers (Pro).
 *
 * A weekly report covers the last full week, Monday to Sunday; a monthly one the last full
 * calendar month. `lastReportedThrough` records the last day a sent report covered, so running
 * the command twice, or every hour from cron, sends each period once.
 *
 * The email carries the numbers and the advertiser's private report link — the same signed link
 * the CP hands out, so rotating the key also stops the links in old emails.
 */
class Reports extends Component
{
    public const FREQUENCY_NEVER = 'never';
    public const FREQUENCY_WEEKLY = 'weekly';
    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCIES = [self::FREQUENCY_NEVER, self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY];

    /**
     * The period due for an advertiser as of a day, or null when nothing is due.
     *
     * @return array{0: string, 1: string}|null Inclusive `Y-m-d` bounds.
     */
    public function duePeriod(Advertiser $advertiser, ?string $today = null): ?array
    {
        if ($advertiser->email === '' || !in_array($advertiser->reportFrequency, [self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY], true)) {
            return null;
        }

        $period = self::lastFullPeriod($advertiser->reportFrequency, $today ?? Plugin::getInstance()->stats->today());

        if ($advertiser->lastReportedThrough !== null && $advertiser->lastReportedThrough >= $period[1]) {
            return null;
        }

        return $period;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function lastFullPeriod(string $frequency, string $today): array
    {
        $day = new DateTime($today);

        if ($frequency === self::FREQUENCY_MONTHLY) {
            $first = (new DateTime($day->format('Y-m-01')))->sub(new DateInterval('P1M'));
            $last = (new DateTime($day->format('Y-m-01')))->sub(new DateInterval('P1D'));

            return [$first->format('Y-m-d'), $last->format('Y-m-d')];
        }

        // ISO weeks: the Sunday before today (or a week ago when today is a Sunday... it is not
        // over yet, so the last full week ended the Sunday before).
        $dow = (int)$day->format('N'); // 1 Monday … 7 Sunday
        $sunday = (clone $day)->sub(new DateInterval('P' . $dow . 'D'));
        $monday = (clone $sunday)->sub(new DateInterval('P6D'));

        return [$monday->format('Y-m-d'), $sunday->format('Y-m-d')];
    }

    /**
     * Sends every report that is due.
     *
     * @return array{sent: int, failed: int}
     */
    public function sendDue(?string $today = null): array
    {
        $plugin = Plugin::getInstance();
        $result = ['sent' => 0, 'failed' => 0];

        if (!Edition::allowsEmailReports($plugin->isPro())) {
            return $result;
        }

        foreach ($plugin->advertisers->getAllAdvertisers() as $advertiser) {
            $period = $this->duePeriod($advertiser, $today);

            if ($period === null) {
                continue;
            }

            if ($this->send($advertiser, $period[0], $period[1])) {
                $result['sent']++;
            } else {
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * Sends one report and, when it went, records the period as covered.
     */
    public function send(Advertiser $advertiser, string $from, string $to, bool $record = true): bool
    {
        $plugin = Plugin::getInstance();

        if ($advertiser->email === '' || !Edition::allowsEmailReports($plugin->isPro())) {
            return false;
        }

        $variables = $this->variables($advertiser, $from, $to);
        $view = Craft::$app->getView();

        try {
            $html = $view->renderTemplate('addi/_emails/report', $variables, View::TEMPLATE_MODE_CP);
            $text = $view->renderTemplate('addi/_emails/report.txt', $variables, View::TEMPLATE_MODE_CP);

            $message = Craft::$app->getMailer()->compose()
                ->setTo($advertiser->email)
                ->setSubject(Craft::t('addi', 'Your ad report: {from} to {to}', ['from' => $from, 'to' => $to]))
                ->setHtmlBody($html)
                ->setTextBody($text);

            $fromName = trim(App::parseEnv($plugin->getSettings()->reportFromName) ?? '');

            if ($fromName !== '') {
                $settings = App::mailSettings();
                $message->setFrom([App::parseEnv($settings->fromEmail) => $fromName]);
            }

            $sent = $message->send();
        } catch (Throwable $e) {
            Craft::error("Addi could not send the report to advertiser {$advertiser->id}: " . $e->getMessage(), Plugin::LOG_CATEGORY);

            return false;
        }

        if ($sent && $record) {
            $advertiser->lastReportedThrough = $to;
            Db::update(Table::ADVERTISERS, ['lastReportedThrough' => $to], ['id' => $advertiser->id]);
        }

        return $sent;
    }

    /**
     * @return array<string, mixed>
     */
    public function variables(Advertiser $advertiser, string $from, string $to): array
    {
        $plugin = Plugin::getInstance();
        $adIds = $plugin->advertisers->adIds($advertiser);
        $ads = $adIds ? Ad::find()->id($adIds)->status(null)->indexBy('id')->all() : [];
        $rows = [];

        foreach ($plugin->stats->byAd($from, $to, $adIds) as $row) {
            $ad = $ads[$row['adId']] ?? null;
            $rows[] = $row + ['name' => $ad !== null ? (string)$ad->title : '#' . $row['adId']];
        }

        $totals = $plugin->stats->totals($from, $to, $adIds);

        return [
            'advertiser' => $advertiser,
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => $totals + ['ctr' => $plugin->stats->ctr($totals['clicks'], $totals['impressions'])],
            'reportUrl' => $plugin->advertisers->reportUrl($advertiser),
            'siteName' => Craft::$app->getSystemName(),
        ];
    }
}
