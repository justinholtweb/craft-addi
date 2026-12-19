<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Support\Env;
use InvalidArgumentException;
use RuntimeException;

/**
 * Signed tokens: the only thing an anonymous request can tell Addi.
 *
 * Every public endpoint takes one of these and nothing else that matters. A token is an HMAC-SHA256
 * over `kind|part|part…`, keyed by the install's application key, with the payload after it — so
 * it names exactly the ad, site and placement it was minted for, and changing any byte of it fails
 * verification. The byte format is Craft 5's `Security::hashData()` (hex MAC, then the data), the
 * shape Addi 5 used, so a token in a page cached before the upgrade still verifies as long as the
 * Craft 5 security key is still in the environment as `CRAFT_SECURITY_KEY`.
 *
 * The kind is part of the signed payload. An impression token cannot be replayed as a click, and
 * a click token cannot be used to ask the delivery endpoint for anything.
 *
 * Tokens do not expire. They live inside rendered HTML, and on a cached site that HTML may be
 * served for weeks; a token that expires there is an ad that silently stops counting (Odometer's
 * lesson). Abuse is bounded instead by the rate limit and the dedupe window in {@see Visitors}.
 */
class Tokens
{
    /**
     * The query parameter a token travels in.
     *
     * Not `token` — Craft's own, for token routes — and not `p`, which once told Craft the path.
     * The same name as Addi 5, so cached pages keep working.
     */
    public const string PARAM = 'addiToken';

    public const string KIND_IMPRESSION = 'i';

    public const string KIND_CLICK = 'c';

    public const string KIND_SLOT = 's';

    public const string KIND_REPORT = 'r';

    /** A buyer's link to upload the creative for a bought ad (the Commerce line). */
    public const string KIND_CREATIVE = 'u';

    private const int MAC_LENGTH = 64;

    /** @var list<string>|null */
    private ?array $keys = null;

    /** @param list<string>|null $keys The signing key first, then any older keys still accepted. */
    public function __construct(?array $keys = null)
    {
        $this->keys = $keys;
    }

    public function impression(int $adId, int $siteId, string $placementUid = ''): string
    {
        return $this->sign(self::KIND_IMPRESSION, [(string) $adId, (string) $siteId, $placementUid]);
    }

    public function click(int $adId, int $siteId, string $placementUid = ''): string
    {
        return $this->sign(self::KIND_CLICK, [(string) $adId, (string) $siteId, $placementUid]);
    }

    /**
     * A slot for server delivery: which placement, on which site, and which ads the *page* allowed.
     *
     * The candidate list is decided at render (page rules are the same for every visitor of a
     * cached copy) and signed in, so the endpoint never has to know which page asked — and a
     * visitor cannot add an ad the page did not allow.
     *
     * @param  int[]  $adIds
     * @param  int[]  $fallbackIds
     */
    public function slot(string $placementUid, int $siteId, array $adIds, array $fallbackIds = [], string $mode = 'random'): string
    {
        return $this->sign(self::KIND_SLOT, [
            $placementUid,
            (string) $siteId,
            implode(',', array_map('intval', $adIds)),
            implode(',', array_map('intval', $fallbackIds)),
            preg_replace('/[^a-z]/', '', $mode) ?? 'random',
        ]);
    }

    public function report(int $advertiserId, string $reportKey): string
    {
        return $this->sign(self::KIND_REPORT, [(string) $advertiserId, $reportKey]);
    }

    public function creative(int $adId, string $reportKey): string
    {
        return $this->sign(self::KIND_CREATIVE, [(string) $adId, $reportKey]);
    }

    /**
     * @return array{adId: int, siteId: int, placementUid: string}|null
     */
    public function verifyHit(string $token, string $kind): ?array
    {
        $parts = $this->verify($token, $kind);

        if ($parts === null || count($parts) !== 3) {
            return null;
        }

        [$adId, $siteId, $placementUid] = $parts;

        if (! ctype_digit($adId) || ! ctype_digit($siteId) || (int) $adId <= 0 || (int) $siteId <= 0) {
            return null;
        }

        if ($placementUid !== '' && ! preg_match('/^[0-9a-f\-]{36}$/', $placementUid)) {
            return null;
        }

        return ['adId' => (int) $adId, 'siteId' => (int) $siteId, 'placementUid' => $placementUid];
    }

    /**
     * @return array{placementUid: string, siteId: int, adIds: int[], fallbackIds: int[], mode: string}|null
     */
    public function verifySlot(string $token): ?array
    {
        $parts = $this->verify($token, self::KIND_SLOT);

        if ($parts === null || count($parts) !== 5) {
            return null;
        }

        $ids = static fn (string $csv): array => array_values(array_filter(array_map('intval', explode(',', $csv)), static fn (int $id) => $id > 0));

        return [
            'placementUid' => $parts[0],
            'siteId' => (int) $parts[1],
            'adIds' => $ids($parts[2]),
            'fallbackIds' => $ids($parts[3]),
            'mode' => $parts[4],
        ];
    }

    /**
     * @return array{advertiserId: int, reportKey: string}|null
     */
    public function verifyReport(string $token): ?array
    {
        $parts = $this->verify($token, self::KIND_REPORT);

        if ($parts === null || count($parts) !== 2 || ! ctype_digit($parts[0])) {
            return null;
        }

        return ['advertiserId' => (int) $parts[0], 'reportKey' => $parts[1]];
    }

    /**
     * @return array{adId: int, reportKey: string}|null
     */
    public function verifyCreative(string $token): ?array
    {
        $parts = $this->verify($token, self::KIND_CREATIVE);

        if ($parts === null || count($parts) !== 2 || ! ctype_digit($parts[0])) {
            return null;
        }

        return ['adId' => (int) $parts[0], 'reportKey' => $parts[1]];
    }

    /** @param string[] $parts */
    public function sign(string $kind, array $parts): string
    {
        foreach ($parts as $part) {
            if (str_contains($part, '|')) {
                throw new InvalidArgumentException('Token parts cannot contain “|”.');
            }
        }

        $data = $kind.'|'.implode('|', $parts);

        return self::encode(hash_hmac('sha256', $data, $this->keys()[0]).$data);
    }

    /**
     * The parts after the kind, or null if the token is not one of ours, has been altered, or is
     * of a different kind.
     *
     * @return string[]|null
     */
    public function verify(string $token, string $kind): ?array
    {
        if ($token === '' || strlen($token) > 2048) {
            return null;
        }

        $decoded = self::decode($token);

        if ($decoded === null || strlen($decoded) <= self::MAC_LENGTH) {
            return null;
        }

        $mac = substr($decoded, 0, self::MAC_LENGTH);
        $payload = substr($decoded, self::MAC_LENGTH);
        $valid = false;

        foreach ($this->keys() as $key) {
            if (hash_equals(hash_hmac('sha256', $payload, $key), $mac)) {
                $valid = true;
                break;
            }
        }

        if (! $valid) {
            return null;
        }

        $parts = explode('|', $payload);

        if (array_shift($parts) !== $kind) {
            return null;
        }

        return $parts;
    }

    /** URL-safe base64: the payload holds `|` and the MAC, neither of which survives a URL. */
    public static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function decode(string $value): ?string
    {
        if (! preg_match('/^[A-Za-z0-9\-_]+$/', $value)) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }

    /**
     * The application key signs; the Craft 5 security key, when it is still set, also verifies,
     * so impression and click links in pages cached before the upgrade keep counting.
     *
     * @return non-empty-list<string>
     */
    private function keys(): array
    {
        if ($this->keys === null) {
            $keys = [(string) config('app.key')];
            $legacy = Env::get('CRAFT_SECURITY_KEY');

            if (is_string($legacy) && $legacy !== '') {
                $keys[] = $legacy;
            }

            $this->keys = array_values(array_filter($keys, static fn (string $k) => $k !== ''));
        }

        if ($this->keys === []) {
            throw new RuntimeException('Addi needs an application key (APP_KEY) to sign its tokens.');
        }

        return $this->keys;
    }
}
