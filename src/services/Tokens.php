<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;

/**
 * Signed tokens: the only thing an anonymous request can tell Addi.
 *
 * Every public endpoint takes one of these and nothing else that matters. A token is
 * `Security::hashData()` over `kind|part|part…` — a MAC keyed by the install's security key — so
 * it names exactly the ad, site and placement it was minted for, and changing any byte of it
 * fails verification.
 *
 * The kind is part of the signed payload. An impression token cannot be replayed as a click, and
 * a click token cannot be used to ask the delivery endpoint for anything.
 *
 * Tokens do not expire. They live inside rendered HTML, and on a cached site that HTML may be
 * served for weeks; a token that expires there is an ad that silently stops counting (Odometer's
 * lesson). Abuse is bounded instead by the rate limit and the dedupe window in
 * {@see Visitors}.
 */
class Tokens extends Component
{
    /**
     * The query parameter a token travels in.
     *
     * Not `token` — Craft's own, rejected with a 400 before any controller runs — and not `p`,
     * which is how Craft is told which path was requested.
     */
    public const PARAM = 'addiToken';

    public const KIND_IMPRESSION = 'i';
    public const KIND_CLICK = 'c';
    public const KIND_SLOT = 's';
    public const KIND_REPORT = 'r';
    /** A buyer's link to upload the creative for a bought ad. */
    public const KIND_CREATIVE = 'u';

    public function impression(int $adId, int $siteId, string $placementUid = ''): string
    {
        return $this->sign(self::KIND_IMPRESSION, [(string)$adId, (string)$siteId, $placementUid]);
    }

    public function click(int $adId, int $siteId, string $placementUid = ''): string
    {
        return $this->sign(self::KIND_CLICK, [(string)$adId, (string)$siteId, $placementUid]);
    }

    /**
     * A slot for server delivery: which placement, on which site, and which ads the *page* allowed.
     *
     * The candidate list is decided at render (page rules are the same for every visitor of a
     * cached copy) and signed in, so the endpoint never has to know which page asked — and a
     * visitor cannot add an ad the page did not allow.
     *
     * @param int[] $adIds
     * @param int[] $fallbackIds
     */
    public function slot(string $placementUid, int $siteId, array $adIds, array $fallbackIds = [], string $mode = 'random'): string
    {
        return $this->sign(self::KIND_SLOT, [
            $placementUid,
            (string)$siteId,
            implode(',', array_map('intval', $adIds)),
            implode(',', array_map('intval', $fallbackIds)),
            preg_replace('/[^a-z]/', '', $mode) ?? 'random',
        ]);
    }

    public function report(int $advertiserId, string $reportKey): string
    {
        return $this->sign(self::KIND_REPORT, [(string)$advertiserId, $reportKey]);
    }

    /**
     * A buyer's creative-upload link: names one ad and the advertiser's current report key, so
     * rotating the key (or deleting the advertiser) kills it.
     */
    public function creative(int $adId, string $reportKey): string
    {
        return $this->sign(self::KIND_CREATIVE, [(string)$adId, $reportKey]);
    }

    /**
     * @return array{adId: int, reportKey: string}|null
     */
    public function verifyCreative(string $token): ?array
    {
        $parts = $this->verify($token, self::KIND_CREATIVE);

        if ($parts === null || count($parts) !== 2 || !ctype_digit($parts[0])) {
            return null;
        }

        return ['adId' => (int)$parts[0], 'reportKey' => $parts[1]];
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

        if (!ctype_digit($adId) || !ctype_digit($siteId) || (int)$adId <= 0 || (int)$siteId <= 0) {
            return null;
        }

        if ($placementUid !== '' && !preg_match('/^[0-9a-f\-]{36}$/', $placementUid)) {
            return null;
        }

        return ['adId' => (int)$adId, 'siteId' => (int)$siteId, 'placementUid' => $placementUid];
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

        $ids = static fn(string $csv): array => array_values(array_filter(array_map('intval', explode(',', $csv)), static fn(int $id) => $id > 0));

        return [
            'placementUid' => $parts[0],
            'siteId' => (int)$parts[1],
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

        if ($parts === null || count($parts) !== 2 || !ctype_digit($parts[0])) {
            return null;
        }

        return ['advertiserId' => (int)$parts[0], 'reportKey' => $parts[1]];
    }

    /** @param string[] $parts */
    public function sign(string $kind, array $parts): string
    {
        foreach ($parts as $part) {
            if (str_contains($part, '|')) {
                throw new \InvalidArgumentException('Token parts cannot contain “|”.');
            }
        }

        return self::encode(Craft::$app->getSecurity()->hashData($kind . '|' . implode('|', $parts)));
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

        if ($decoded === null) {
            return null;
        }

        $payload = Craft::$app->getSecurity()->validateData($decoded);

        if (!is_string($payload)) {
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
        if (!preg_match('/^[A-Za-z0-9\-_]+$/', $value)) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false || $decoded === '' ? null : $decoded;
    }
}
