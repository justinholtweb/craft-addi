<?php

declare(strict_types=1);

namespace justinholtweb\addi\models;

/**
 * What each edition allows.
 *
 * Pure and static, taking `$isPro` rather than reaching for the plugin, so the boundary can be
 * tested without an application and read in one place as the answer to "what exactly does Pro
 * buy".
 *
 * The rule the line follows: **Lite is a complete ad server for a site placing its own ads.**
 * Putting ads on pages, rotating them, scheduling them, counting them honestly behind a page cache
 * and waiting for consent are all in Lite, uncapped. Pro is what matters once inventory is *sold*
 * (caps, advertisers, their reports) or *optimised* (A/B tests, finer targeting, ad-blocked
 * traffic, network helpers).
 *
 * See docs/plan.md for the downgrade rules; {@see \justinholtweb\addi\services\Matcher} applies
 * them.
 */
class Edition
{
    /** How far back Lite's reports reach. The buckets are kept; only the view is limited. */
    public const LITE_REPORT_DAYS = 30;

    /** AdSense and Google Ad Manager as structured ad types. */
    public static function allowsNetworkAdTypes(bool $isPro): bool
    {
        return $isPro;
    }

    /** Slider, grid and split-test groups. */
    public static function allowsAdvancedGroupModes(bool $isPro): bool
    {
        return $isPro;
    }

    /** Sticky placements. */
    public static function allowsSticky(bool $isPro): bool
    {
        return $isPro;
    }

    /** Visitor and account conditions beyond page rules and device. */
    public static function allowsAdvancedTargeting(bool $isPro): bool
    {
        return $isPro;
    }

    /** Impression and click caps, and advertisers. */
    public static function allowsCampaigns(bool $isPro): bool
    {
        return $isPro;
    }

    /** Server delivery: the slot asks an uncached endpoint for its ad. */
    public static function allowsServerDelivery(bool $isPro): bool
    {
        return $isPro;
    }

    public static function allowsLazyLoading(bool $isPro): bool
    {
        return $isPro;
    }

    /** Ad-blocker detection and fallback items. */
    public static function allowsAdblockFallback(bool $isPro): bool
    {
        return $isPro;
    }

    /** Any date range, per-placement breakdown, CSV export, advertiser report links. */
    public static function allowsFullReports(bool $isPro): bool
    {
        return $isPro;
    }

    public static function reportDays(bool $isPro): ?int
    {
        return $isPro ? null : self::LITE_REPORT_DAYS;
    }
}
