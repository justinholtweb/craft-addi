<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use craft\base\Component;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Context;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Group;
use justinholtweb\addi\models\Placement;
use justinholtweb\addi\models\Targeting;
use justinholtweb\addi\Plugin;

/**
 * The only place that decides what may serve, on the server.
 *
 * Page rules are decided here at render. Visitor rules are *not* — they travel to the browser with
 * each candidate (see {@see Targeting::browserRules()}). Account rules are decided here too, via
 * {@see Context::user()}, which never opens a session it cannot see a cookie for.
 *
 * The downgrade rule lives here: on Lite, anything that *needs* Pro to be what its author meant —
 * a network ad type, a visitor or account condition, a sticky placement — does not serve.
 * Failing open would put a members-only or one-country campaign in front of everyone.
 */
class Matcher extends Component
{
    /**
     * The ads an item (group or single ad) may serve on this page, each with its weight.
     *
     * @return array<int, array{ad: Ad, weight: int}>
     */
    public function candidates(string $itemType, ?string $itemUid, Context $context, bool $checkAccount = true): array
    {
        if ($itemUid === null || $itemUid === '') {
            return [];
        }

        $plugin = Plugin::getInstance();

        if ($itemType === Placement::ITEM_AD) {
            $ad = $plugin->ads->getAdByUid($itemUid);

            return $ad !== null && $this->adServes($ad, $context, $checkAccount)
                ? [['ad' => $ad, 'weight' => max(1, $ad->weight)]]
                : [];
        }

        $candidates = [];

        foreach ($plugin->ads->getGroupAds($itemUid) as $ad) {
            $weight = (int)($ad->groupWeight ?? $ad->weight);

            if ($weight > 0 && $this->adServes($ad, $context, $checkAccount)) {
                $candidates[] = ['ad' => $ad, 'weight' => $weight];
            }
        }

        return $candidates;
    }

    /**
     * Whether an ad may serve on this page: live, allowed by the edition, and its page (and,
     * unless the endpoint will decide them, account) rules met.
     */
    public function adServes(Ad $ad, Context $context, bool $checkAccount = true): bool
    {
        if ($ad->getStatus() !== Ad::STATUS_LIVE) {
            return false;
        }

        $isPro = Plugin::getInstance()->isPro();

        if (!$isPro && $ad->usesPro()) {
            return false;
        }

        $targeting = $ad->getTargeting();

        if (!$this->pageMatches($targeting, $context, $isPro)) {
            return false;
        }

        return !$checkAccount || $this->accountMatches($targeting, $context, $isPro);
    }

    public function placementServes(Placement $placement, Context $context): bool
    {
        if (!$placement->enabled) {
            return false;
        }

        $isPro = Plugin::getInstance()->isPro();

        if (!$isPro && $placement->usesPro()) {
            return false;
        }

        $targeting = $placement->getTargeting();

        return $this->pageMatches($targeting, $context, $isPro) && $this->accountMatches($targeting, $context, $isPro);
    }

    /**
     * Site, URI, homepage, section and (Pro) query string — the facts every visitor of one cached
     * copy shares.
     */
    public function pageMatches(Targeting $targeting, Context $context, bool $isPro): bool
    {
        if ($targeting->siteUids !== [] && !in_array($context->siteUid, $targeting->siteUids, true)) {
            return false;
        }

        if ($targeting->pages === Targeting::PAGES_HOME && !$context->isHomepage()) {
            return false;
        }

        if ($targeting->pages === Targeting::PAGES_INCLUDE && !$this->uriMatchesAny($context->uri, $targeting->uriInclude)) {
            return false;
        }

        if ($targeting->uriExclude !== [] && $this->uriMatchesAny($context->uri, $targeting->uriExclude)) {
            return false;
        }

        if ($targeting->sectionUids !== [] && !in_array($context->sectionUid(), $targeting->sectionUids, true)) {
            return false;
        }

        if ($isPro && $targeting->queryParams !== [] && !$this->queryMatches($targeting->queryParams, $context->queryParams)) {
            return false;
        }

        return true;
    }

    /**
     * Signed in, user groups, country and region (Pro).
     *
     * Exact in server delivery. In client delivery this runs at render, so on a fully cached site
     * it is decided per cached copy — the docs say so and recommend server delivery for it.
     */
    public function accountMatches(Targeting $targeting, Context $context, bool $isPro): bool
    {
        if (!$isPro || !$targeting->usesAccountConditions()) {
            return true;
        }

        if ($targeting->countries !== [] && !in_array($context->country(), $targeting->countries, true)) {
            return false;
        }

        if ($targeting->regions !== [] && !in_array($context->region(), $targeting->regions, true)) {
            return false;
        }

        if ($targeting->auth === Targeting::AUTH_ANY && $targeting->userGroupUids === []) {
            return true;
        }

        $user = $context->user();

        if ($targeting->auth === Targeting::AUTH_GUESTS && $user !== null) {
            return false;
        }

        if ($targeting->auth === Targeting::AUTH_MEMBERS && $user === null) {
            return false;
        }

        if ($targeting->userGroupUids !== []) {
            if ($user === null) {
                return false;
            }

            if ($user->admin) {
                return true;
            }

            $groupUids = array_map(static fn($g) => $g->uid, $user->getGroups());

            return array_intersect($groupUids, $targeting->userGroupUids) !== [];
        }

        return true;
    }

    /** @param string[] $patterns */
    public function uriMatchesAny(string $uri, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($this->uriMatches($uri, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `*` matches anything (including slashes); `''` or `/` is the homepage. Case-insensitive,
     * because nobody means `Blog/*` to miss `blog/post`.
     */
    public function uriMatches(string $uri, string $pattern): bool
    {
        $uri = trim($uri, '/');
        $pattern = trim($pattern, '/');

        if ($pattern === '') {
            return $uri === '' || $uri === '__home__';
        }

        $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#i';

        return preg_match($regex, $uri) === 1;
    }

    /**
     * @param string[] $rules `name` (present) or `name=value`
     * @param array<string, string> $params
     */
    public function queryMatches(array $rules, array $params): bool
    {
        foreach ($rules as $rule) {
            [$name, $value] = array_pad(explode('=', $rule, 2), 2, null);

            if (!array_key_exists($name, $params)) {
                continue;
            }

            if ($value === null || $params[$name] === $value) {
                return true;
            }
        }

        return false;
    }

    /** Whether a URI is excluded from injection site-wide. */
    public function isExcluded(string $uri): bool
    {
        return $this->uriMatchesAny($uri, Plugin::getInstance()->getSettings()->excludeUris);
    }

    /** The group a placement's item resolves to, for its mode. Null for a single ad. */
    public function groupFor(string $itemType, ?string $itemUid): ?Group
    {
        return $itemType === Placement::ITEM_GROUP ? Plugin::getInstance()->groups->getGroupByUid($itemUid) : null;
    }

    /** Whether this edition delivers through the endpoint. */
    public function serverDelivery(): bool
    {
        $plugin = Plugin::getInstance();

        return $plugin->getSettings()->deliveryMode === \justinholtweb\addi\models\Settings::DELIVERY_SERVER
            && Edition::allowsServerDelivery($plugin->isPro());
    }
}
