<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Support\Facades\Plugins;
use DateInterval;
use DateTime;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Plugin;

/**
 * Selling ads through Craft Commerce (Addi 5 Pro) — waiting for Commerce on Craft 6.
 *
 * Addi 5 sells ad packages as Commerce purchasables: the buyer checks out, a booked image ad is
 * made awaiting its creative, and the buyer uploads the artwork through a signed link. There is no
 * tagged Commerce for Craft 6 yet, and its purchasable API can't be built against or tested, so
 * this line ships with selling switched off rather than a guess at an API that may change.
 *
 * What stays: the edition gate, the `addi_packages` table and the ads' `packageId`, `orderId`,
 * `lineItemId` and `awaitingCreative` columns — so a 5.x site's packages and bought ads survive
 * the upgrade untouched, and bought ads keep serving (or waiting for their creative) as before.
 * Selling comes back in a 6.x release once Commerce for Craft 6 is available.
 */
class Shop
{
    /** The Commerce 6 purchasable base class this line will build on, by name only. */
    public const string COMMERCE_PURCHASABLE = 'CraftCms\\Commerce\\Base\\Purchasable';

    /**
     * Whether packages can be sold here: Pro, Commerce installed and enabled, *and* this release
     * knowing its API. Always false in 6.0: see the class note.
     */
    public function isActive(): bool
    {
        return Edition::allowsCommerce(Plugin::getInstance()->isPro())
            && self::commerceInstalled()
            && $this->supportsInstalledCommerce();
    }

    /** Commerce is installed and enabled, so its classes exist. Says nothing about the edition. */
    public static function commerceInstalled(): bool
    {
        return Plugins::isPluginEnabled('commerce') && class_exists(self::COMMERCE_PURCHASABLE);
    }

    /**
     * Whether this release can talk to the installed Commerce. Nothing yet: ad packages return in
     * the release that builds them against Commerce for Craft 6.
     */
    private function supportsInstalledCommerce(): bool
    {
        return false;
    }

    /**
     * A bought ad with no start date starts its booking when an admin approves (enables) it.
     *
     * Bookkeeping for ads already bought on Addi 5, not selling, so it works without Commerce: the
     * package's duration is read from `addi_packages`, which the upgrade keeps.
     */
    public function startOnApproval(Ad $ad): void
    {
        if (! $ad->packageId || ! $ad->enabled || $ad->startDate !== null || $ad->awaitingCreative) {
            return;
        }

        if (! Edition::allowsCommerce(Plugin::getInstance()->isPro())) {
            return;
        }

        $days = DB::table(Tables::PACKAGES)->where('id', $ad->packageId)->value('durationDays');
        $ad->startDate = new DateTime;

        if (is_numeric($days) && (int) $days > 0) {
            $ad->endDate = new DateTime()->add(new DateInterval('P'.(int) $days.'D'));
        }
    }
}
