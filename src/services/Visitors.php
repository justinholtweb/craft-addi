<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\web\Request as WebRequest;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\Plugin;

/**
 * Whether a hit counts — and who the visitor is, without costing the site its page cache.
 *
 * Odometer's ordering rule, for Odometer's reason: **the cheap, side-effect-free checks come
 * first, and the ones that touch state come last.** Two are not free:
 *
 *   - asking Craft who the visitor is opens the session, and a session means `Set-Cookie` on the
 *     response, and `Set-Cookie` means Blitz/Varnish/a CDN never stores that page again;
 *   - the dedupe and rate-limit checks *write* to the cache.
 *
 * So the signed-in test never opens a session it cannot already see a cookie for, and the writing
 * checks are asked last. Nothing about a visitor is stored: dedupe keys are keyed hashes kept for
 * the window and no longer, and never reach the database. Addi sets no cookies.
 */
class Visitors extends Component
{
    public const CACHE_PREFIX = 'addi:';

    /**
     * Whether a hit from this request should be counted at all (before dedupe).
     */
    public function shouldCount(): bool
    {
        if (!$this->isCountableRequest()) {
            return false;
        }

        $request = Craft::$app->getRequest();

        return $request instanceof WebRequest && $this->withinRateLimit((string)$request->getUserIP());
    }

    /**
     * Every check but the rate limit — for endpoints that charge the limit once per hit they
     * record rather than once per request.
     */
    public function isCountableRequest(): bool
    {
        $request = Craft::$app->getRequest();

        if (!$request instanceof WebRequest || $request->getIsCpRequest()) {
            return false;
        }

        if ($request->getIsPreview() || $request->getIsLivePreview()) {
            return false;
        }

        $settings = Plugin::getInstance()->getSettings();

        if ($settings->ignoreBots && $this->isBot($request->getUserAgent())) {
            return false;
        }

        return !$this->isIgnoredUser($request, $settings);
    }

    /**
     * A heuristic: the user agent is a claim, and the least honest robots are the ones worth
     * excluding most. It still removes the bulk of the noise, because most crawlers say so.
     */
    public function isBot(?string $userAgent): bool
    {
        if ($userAgent === null || trim($userAgent) === '') {
            // Every browser sends one.
            return true;
        }

        $userAgent = mb_strtolower($userAgent);

        foreach (Plugin::getInstance()->getSettings()->botUserAgents as $fragment) {
            $fragment = mb_strtolower(trim((string)$fragment));

            if ($fragment !== '' && str_contains($userAgent, $fragment)) {
                return true;
            }
        }

        return false;
    }

    public function isIgnoredUser(WebRequest $request, Settings $settings): bool
    {
        if ($settings->ignoreUsers === Settings::USERS_COUNT || !$this->hasSessionCookie($request)) {
            return false;
        }

        $user = Craft::$app->getUser();

        if ($settings->ignoreUsers === Settings::USERS_IGNORE_ALL) {
            return !$user->getIsGuest();
        }

        return $user->getIdentity()?->admin === true;
    }

    /**
     * Whether the request carries anything that could belong to a signed-in user — answered from
     * the request's cookies, which opens nothing.
     */
    public function hasSessionCookie(?WebRequest $request = null): bool
    {
        $request ??= Craft::$app->getRequest();

        if (!$request instanceof WebRequest) {
            return false;
        }

        $cookies = $request->getCookies();
        $names = [];
        $identityCookie = Craft::$app->getUser()->identityCookie;

        if (is_array($identityCookie) && isset($identityCookie['name'])) {
            $names[] = (string)$identityCookie['name'];
        }

        // `getName()` reads the configured name; it does not open the session.
        $names[] = Craft::$app->getSession()->getName();

        foreach (array_filter($names) as $name) {
            if ($cookies->has($name) || isset($_COOKIE[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The signed-in user, if there could be one — and `null` without opening a session otherwise.
     */
    public function identityIfSignedIn(): ?\craft\elements\User
    {
        if (!$this->hasSessionCookie()) {
            return null;
        }

        $identity = Craft::$app->getUser()->getIdentity();

        return $identity instanceof \craft\elements\User ? $identity : null;
    }

    /**
     * Whether this is the first time this address and browser did `$what` within `$seconds`.
     *
     * **This writes**, so it is asked last.
     */
    public function isFirstInWindow(string $what, int $seconds, ?string $ip = null, ?string $userAgent = null): bool
    {
        if ($seconds <= 0) {
            return true;
        }

        $request = Craft::$app->getRequest();
        $ip ??= $request instanceof WebRequest ? (string)$request->getUserIP() : '';
        $userAgent ??= $request instanceof WebRequest ? (string)$request->getUserAgent() : '';

        return Craft::$app->getCache()->add($this->fingerprint('seen', $what, $ip, $userAgent), 1, $seconds);
    }

    /**
     * One address, `rateLimit` hits a minute. The minute is in the key, so each window starts at
     * zero; the read-modify-write is held under a mutex so parallel requests cannot all read the
     * same count. A busy lock drops the hit rather than waiting — this is a beacon.
     */
    public function withinRateLimit(string $ip): bool
    {
        $limit = Plugin::getInstance()->getSettings()->rateLimit;

        if ($limit <= 0) {
            return true;
        }

        $key = $this->fingerprint('rate', (string)intdiv(time(), 60), $ip, '');
        $mutex = Craft::$app->getMutex();

        if (!$mutex->acquire($key, 1)) {
            return false;
        }

        try {
            $cache = Craft::$app->getCache();
            $count = (int)$cache->get($key);

            if ($count >= $limit) {
                return false;
            }

            $cache->set($key, $count + 1, 120);

            return true;
        } finally {
            $mutex->release($key);
        }
    }

    /**
     * Keyed with the security key so the value means nothing outside this install, and dated so
     * yesterday's keys cannot match today even if a cache backend outlives its own TTL.
     */
    public function fingerprint(string $purpose, string $what, string $ip, string $userAgent): string
    {
        return self::CACHE_PREFIX . $purpose . ':' . hash('sha256', implode('|', [
            Craft::$app->getConfig()->getGeneral()->securityKey,
            date('Y-m-d'),
            $what,
            $ip,
            $userAgent,
        ]));
    }
}
