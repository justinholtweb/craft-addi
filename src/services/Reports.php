<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\View\TemplateMode;
use DateInterval;
use DateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Mail\ReportMail;
use JustinHoltWeb\Addi\Models\Advertiser;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Settings;
use JustinHoltWeb\Addi\Plugin;
use Throwable;

use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * Report emails to advertisers (Pro).
 *
 * A weekly report covers the last full week, Monday to Sunday; a monthly one the last full
 * calendar month. `lastReportedThrough` records the last day a sent report covered, so running
 * the send twice, or every hour from the scheduler, sends each period once.
 *
 * The email carries the numbers and the advertiser's private report link — the same signed link
 * the CP hands out, so rotating the key also stops the links in old emails.
 */
class Reports
{
    public const string FREQUENCY_NEVER = 'never';

    public const string FREQUENCY_WEEKLY = 'weekly';

    public const string FREQUENCY_MONTHLY = 'monthly';

    public const array FREQUENCIES = [self::FREQUENCY_NEVER, self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY];

    /**
     * The period due for an advertiser as of a day, or null when nothing is due.
     *
     * @return array{0: string, 1: string}|null Inclusive `Y-m-d` bounds.
     */
    public function duePeriod(Advertiser $advertiser, ?string $today = null): ?array
    {
        if ($advertiser->email === '' || ! in_array($advertiser->reportFrequency, [self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY], true)) {
            return null;
        }

        $period = self::lastFullPeriod($advertiser->reportFrequency, $today ?? app(Stats::class)->today());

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
            $first = new DateTime($day->format('Y-m-01'))->sub(new DateInterval('P1M'));
            $last = new DateTime($day->format('Y-m-01'))->sub(new DateInterval('P1D'));

            return [$first->format('Y-m-d'), $last->format('Y-m-d')];
        }

        // ISO weeks: the last full week ended the Sunday before today (a Sunday isn't over yet).
        $dow = (int) $day->format('N'); // 1 Monday … 7 Sunday
        $sunday = (clone $day)->sub(new DateInterval('P'.$dow.'D'));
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
        $result = ['sent' => 0, 'failed' => 0];

        if (! Edition::allowsEmailReports(Plugin::getInstance()->isPro())) {
            return $result;
        }

        foreach (app(Advertisers::class)->getAllAdvertisers() as $advertiser) {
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

        if ($advertiser->email === '' || ! Edition::allowsEmailReports($plugin->isPro())) {
            return false;
        }

        $variables = $this->variables($advertiser, $from, $to);

        try {
            $html = template('addi/_emails/report', $variables, TemplateMode::Cp);
            $text = template('addi/_emails/report.txt', $variables, TemplateMode::Cp);

            // A fresh mailable per recipient: `to()` appends (family gotcha).
            Mail::to($advertiser->email)->sendNow(new ReportMail(
                t('Your ad report: {from} to {to}', ['from' => $from, 'to' => $to], category: 'addi'),
                $html,
                $text,
                Settings::env($plugin->getSettings()->reportFromName) ?: null,
            ));
        } catch (Throwable $e) {
            Log::error("Addi could not send the report to advertiser {$advertiser->id}: ".$e->getMessage());

            return false;
        }

        if ($record) {
            $advertiser->lastReportedThrough = $to;
            DB::table(Tables::ADVERTISERS)->where('id', $advertiser->id)->update(['lastReportedThrough' => $to]);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function variables(Advertiser $advertiser, string $from, string $to): array
    {
        $stats = app(Stats::class);
        $adIds = app(Advertisers::class)->adIds($advertiser);
        $ads = $adIds ? Ad::find()->id($adIds)->status(null)->indexBy('id')->all() : [];
        $rows = [];

        foreach ($stats->byAd($from, $to, $adIds) as $row) {
            $ad = $ads[$row['adId']] ?? null;
            $rows[] = $row + ['name' => $ad !== null ? (string) $ad->title : '#'.$row['adId']];
        }

        $totals = $stats->totals($from, $to, $adIds);

        return [
            'advertiser' => $advertiser,
            'from' => $from,
            'to' => $to,
            'rows' => $rows,
            'totals' => $totals + ['ctr' => $stats->ctr($totals['clicks'], $totals['impressions'])],
            'reportUrl' => app(Advertisers::class)->reportUrl($advertiser),
            'siteName' => (string) (ProjectConfig::get('system.name') ?? config('app.name')),
            'language' => app()->getLocale(),
        ];
    }
}
