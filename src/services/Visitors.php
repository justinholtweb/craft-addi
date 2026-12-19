<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\User\Elements\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use JustinHoltWeb\Addi\Models\Settings;
use JustinHoltWeb\Addi\Plugin;
use Throwable;

use function CraftCms\Cms\craftAuth;
use function CraftCms\Cms\currentUserElement;

/**
 * Whether a hit counts — and who the visitor is, without costing the site its page cache.
 *
 * Odometer's ordering rule, for Odometer's reason: **the cheap, side-effect-free checks come
 * first, and the ones that touch state come last.** Two are not free:
 *
 *   - asking Craft who the visitor is reads the session, and a session that's saved means
 *     `Set-Cookie` on the response, and `Set-Cookie` means a CDN never stores that page again;
 *   - the dedupe and rate-limit checks *write* to the cache.
 *
 * So the signed-in test never asks for a user it cannot already see a cookie for, and the writing
 * checks are asked last. Nothing about a visitor is stored: dedupe keys are keyed hashes kept for
 * the window and no longer, and never reach the database. Addi sets no cookies.
 */
class Visitors
{
    public const string CACHE_PREFIX = 'addi:';

    private function request(): Request
    {
        return request();
    }

    /**
     * Whether a hit from this request should be counted at all (before dedupe).
     */
    public function shouldCount(): bool
    {
        return $this->isCountableRequest() && $this->withinRateLimit((string) $this->request()->ip());
    }

    /**
     * Every check but the rate limit — for endpoints that charge the limit once per hit they
     * record rather than once per request.
     */
    public function isCountableRequest(): bool
    {
        $request = $this->request();

        if ($request->isCpRequest() || $this->isPreview($request)) {
            return false;
        }

        $settings = Plugin::getInstance()->getSettings();

        if ($settings->ignoreBots && $this->isBot($request->userAgent())) {
            return false;
        }

        return ! $this->isIgnoredUser($settings);
    }

    public function isPreview(Request $request): bool
    {
        $param = $request->previewParam();

        return ($param !== null && $param !== '') || $request->getToken() !== null;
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
            $fragment = mb_strtolower(trim((string) $fragment));

            if ($fragment !== '' && str_contains($userAgent, $fragment)) {
                return true;
            }
        }

        return false;
    }

    public function isIgnoredUser(Settings $settings): bool
    {
        $mode = $settings->getIgnoreUsers();

        if ($mode === Settings::USERS_COUNT || ! $this->hasSessionCookie()) {
            return false;
        }

        $user = $this->identityIfSignedIn();

        if ($mode === Settings::USERS_IGNORE_ALL) {
            return $user !== null;
        }

        return $user?->admin === true;
    }

    /**
     * Whether the request carries anything that could belong to a signed-in user — the session
     * cookie or the "remember me" cookie — answered from the request's cookies, which reads
     * nothing and starts nothing.
     */
    public function hasSessionCookie(?Request $request = null): bool
    {
        $request ??= $this->request();
        $names = [(string) config('session.cookie')];

        try {
            $guard = craftAuth();

            if ($guard instanceof SessionGuard) {
                $names[] = $guard->getRecallerName();
            }
        } catch (Throwable) {
        }

        foreach (array_filter($names) as $name) {
            if ($request->cookies->has($name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The signed-in user, if there could be one — and `null` without touching the session
     * otherwise.
     */
    public function identityIfSignedIn(): ?User
    {
        if (! $this->hasSessionCookie()) {
            return null;
        }

        try {
            return currentUserElement();
        } catch (Throwable) {
            return null;
        }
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

        $ip ??= (string) $this->request()->ip();
        $userAgent ??= (string) $this->request()->userAgent();

        return Cache::add($this->fingerprint('seen', $what, $ip, $userAgent), 1, $seconds);
    }

    /**
     * One address, `rateLimit` hits a minute. The minute is in the key, so each window starts at
     * zero; the read-modify-write is held under a lock so parallel requests cannot all read the
     * same count. A busy lock drops the hit rather than waiting long — this is a beacon.
     */
    public function withinRateLimit(string $ip): bool
    {
        $limit = Plugin::getInstance()->getSettings()->rateLimit;

        if ($limit <= 0) {
            return true;
        }

        $key = $this->fingerprint('rate', (string) intdiv(time(), 60), $ip, '');

        try {
            return (bool) Cache::lock($key.':lock', 5)->block(1, function () use ($key, $limit): bool {
                $count = (int) Cache::get($key, 0);

                if ($count >= $limit) {
                    return false;
                }

                Cache::put($key, $count + 1, 120);

                return true;
            });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * Keyed with the application key so the value means nothing outside this install, and dated
     * so yesterday's keys cannot match today even if a cache backend outlives its own TTL.
     */
    public function fingerprint(string $purpose, string $what, string $ip, string $userAgent): string
    {
        return self::CACHE_PREFIX.$purpose.':'.hash('sha256', implode('|', [
            (string) config('app.key'),
            date('Y-m-d'),
            $what,
            $ip,
            $userAgent,
        ]));
    }
}
