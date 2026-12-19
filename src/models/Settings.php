<?php

declare(strict_types=1);

namespace justinholtweb\addi\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * Plugin settings. Nothing here is `required` — a fresh install must be able to save any one
 * setting without filling in the others (see the family gotchas).
 */
class Settings extends Model
{
    public const DELIVERY_CLIENT = 'client';
    public const DELIVERY_SERVER = 'server';

    public const TRIGGER_RENDER = 'render';
    public const TRIGGER_VISIBLE = 'visible';

    public const USERS_COUNT = 'count';
    public const USERS_IGNORE_ADMINS = 'ignoreAdmins';
    public const USERS_IGNORE_ALL = 'ignoreAll';

    public const CONSENT_AUTO = 'auto';
    public const CONSENT_OFF = 'off';
    public const CONSENT_TOSS = 'toss';
    public const CONSENT_TCF = 'tcf';
    public const CONSENT_COOKIE = 'cookie';
    public const CONSENT_MANUAL = 'manual';

    public const CONSENT_MODES = [
        self::CONSENT_AUTO,
        self::CONSENT_OFF,
        self::CONSENT_TOSS,
        self::CONSENT_TCF,
        self::CONSENT_COOKIE,
        self::CONSENT_MANUAL,
    ];

    /** Master switch for anything Addi writes into a front-end page. */
    public bool $enabled = true;

    /** Splice automatic placements (and the runtime) into rendered pages. */
    public bool $autoInject = true;

    /** `client` (cache-safe, Lite) or `server` (Pro). */
    public string $deliveryMode = self::DELIVERY_CLIENT;

    /** The container content placements look for, when a placement does not name its own. */
    public string $contentSelector = 'main';

    /** @var string[] URI patterns where nothing is injected. */
    public array $excludeUris = [];

    /** Shown above every ad unless a placement overrides it. Empty for none. */
    public string $adLabel = 'Advertisement';

    // Tracking
    // -------------------------------------------------------------------------

    public bool $trackImpressions = true;
    public bool $trackClicks = true;

    /** When an impression counts: once the ad is half in view (IAB), or as soon as it is drawn. */
    public string $impressionTrigger = self::TRIGGER_VISIBLE;

    public bool $ignoreBots = true;

    /** @var string[] */
    public array $botUserAgents = [
        'bot', 'crawl', 'spider', 'slurp', 'facebookexternalhit', 'embedly', 'quora link preview',
        'pinterest', 'bingpreview', 'headless', 'lighthouse', 'pagespeed', 'curl', 'wget',
        'python-requests', 'httpclient', 'go-http-client', 'okhttp', 'java/', 'axios', 'node-fetch',
        'monitor', 'uptime', 'preview', 'scrapy', 'phantomjs', 'gtmetrix',
    ];

    public string $ignoreUsers = self::USERS_IGNORE_ADMINS;

    /** A second click on the same ad from the same address and browser within this is not counted. */
    public int $clickDedupeSeconds = 30;

    /** The same ad in the same slot, reported again by the same address and browser within this, counts once. */
    public int $impressionDedupeSeconds = 10;

    /** Hits one address may send per minute before the rest are dropped. */
    public int $rateLimit = 120;

    /** Day buckets older than this are pruned by garbage collection. 0 keeps them forever. */
    public int $retentionDays = 0;

    // Consent
    // -------------------------------------------------------------------------

    public string $consentMode = self::CONSENT_AUTO;

    /** For the cookie mode: the cookie whose value is read. */
    public string $consentCookieName = '';

    /** For the cookie mode: consent is granted when the cookie's value contains this. */
    public string $consentCookieValue = '';

    // Pro
    // -------------------------------------------------------------------------

    public bool $lazyLoad = false;

    /** How far below the viewport a lazy slot starts loading, in pixels. */
    public int $lazyMargin = 300;

    public bool $adblockDetection = false;

    /** The request header a CDN puts the visitor's country in. */
    public string $countryHeader = 'CF-IPCountry';

    /** A MaxMind `.mmdb` file. Blank uses `@storage/addi/GeoLite2-City.mmdb` when it exists. Env-aware. */
    public string $geoDatabasePath = '';

    /** For `addi/geo/update`. Env-aware. */
    public string $maxmindAccountId = '';

    /** For `addi/geo/update`. Env-aware. */
    public string $maxmindLicenseKey = '';

    /** Where advertiser report emails come from; blank uses the system email settings. */
    public string $reportFromName = '';

    /** Who hears about purchased ads awaiting approval. Comma-separated; blank for nobody. */
    public string $orderNotifyEmails = '';

    /** The volume buyers' creatives are uploaded to (its UID). */
    public ?string $creativeVolumeUid = null;

    /** Subfolder of that volume for creatives. */
    public string $creativeFolder = 'addi-creatives';

    /** Largest creative upload, in kilobytes. */
    public int $creativeMaxKb = 1024;

    /** `ca-pub-…`. Used by AdSense ads and the ads.txt line. Env-aware. */
    public string $adsensePublisherId = '';

    /** Google Ad Manager network code. Env-aware. */
    public string $gamNetworkCode = '';

    // ads.txt
    // -------------------------------------------------------------------------

    public bool $adsTxtEnabled = false;

    public string $adsTxt = '';

    /** Add the AdSense line from the publisher ID when it is not already in the file. */
    public bool $adsTxtAutoAdsense = true;

    public function setAttributes($values, $safeOnly = true): void
    {
        // Textareas post strings; stored config gives lists.
        foreach (['excludeUris', 'botUserAgents'] as $key) {
            if (isset($values[$key]) && is_string($values[$key])) {
                $values[$key] = Targeting::lines($values[$key]);
            }
        }

        // An emptied number field posts '' — a TypeError on a typed int.
        foreach (['clickDedupeSeconds', 'impressionDedupeSeconds', 'rateLimit', 'retentionDays', 'lazyMargin', 'creativeMaxKb'] as $key) {
            if (array_key_exists($key, (array)$values) && !is_numeric($values[$key])) {
                unset($values[$key]);
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    protected function defineRules(): array
    {
        return [
            [['deliveryMode'], 'in', 'range' => [self::DELIVERY_CLIENT, self::DELIVERY_SERVER]],
            [['impressionTrigger'], 'in', 'range' => [self::TRIGGER_RENDER, self::TRIGGER_VISIBLE]],
            [['ignoreUsers'], 'in', 'range' => [self::USERS_COUNT, self::USERS_IGNORE_ADMINS, self::USERS_IGNORE_ALL]],
            [['consentMode'], 'in', 'range' => self::CONSENT_MODES],
            [['clickDedupeSeconds', 'impressionDedupeSeconds'], 'integer', 'min' => 0, 'max' => 86400],
            [['rateLimit'], 'integer', 'min' => 0, 'max' => 100000],
            [['retentionDays'], 'integer', 'min' => 0],
            [['lazyMargin'], 'integer', 'min' => 0, 'max' => 5000],
            [['contentSelector'], 'match', 'pattern' => '/^[a-zA-Z][a-zA-Z0-9-]*(\.[a-zA-Z_][\w-]*)?$|^[#.][a-zA-Z_][\w-]*$|^\[[a-zA-Z_][\w-]*\]$/'],
            [['consentCookieName'], 'match', 'pattern' => '/^[\w\-.]*$/'],
            [['countryHeader'], 'match', 'pattern' => '/^[A-Za-z0-9-]*$/'],
            [['adLabel', 'consentCookieValue'], 'string', 'max' => 255],
            [['adsensePublisherId'], 'validatePublisherId'],
            [['adsTxt'], 'string', 'max' => 65535],
            [['creativeMaxKb'], 'integer', 'min' => 16, 'max' => 20480],
            [['creativeFolder'], 'match', 'pattern' => '/^[\w\-\/]*$/'],
            [['reportFromName'], 'string', 'max' => 255],
            [['orderNotifyEmails'], 'validateEmails'],
            [['adsTxt'], 'validateAdsTxt'],
        ];
    }

    public function validatePublisherId(): void
    {
        $value = $this->getAdsensePublisherId();

        if ($value !== '' && !preg_match('/^ca-pub-\d{10,20}$/', $value)) {
            $this->addError('adsensePublisherId', Craft::t('addi', 'An AdSense publisher ID looks like ca-pub-1234567890123456.'));
        }
    }

    /** ads.txt is served as text, but an HTML tag in it is always a paste from the wrong place. */
    public function validateAdsTxt(): void
    {
        if (str_contains($this->adsTxt, '<')) {
            $this->addError('adsTxt', Craft::t('addi', 'ads.txt is plain text; it cannot contain “<”.'));
        }
    }

    public function validateEmails(): void
    {
        foreach ($this->getOrderNotifyEmails() as $email) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->addError('orderNotifyEmails', Craft::t('addi', '“{email}” is not an email address.', ['email' => $email]));
            }
        }
    }

    /** @return string[] */
    public function getOrderNotifyEmails(): array
    {
        return Targeting::lines(self::env($this->orderNotifyEmails));
    }

    public function getAdsensePublisherId(): string
    {
        return self::env($this->adsensePublisherId);
    }

    public function getGamNetworkCode(): string
    {
        return self::env($this->gamNetworkCode);
    }

    /**
     * An env-aware value, or `''`.
     *
     * `App::parseEnv('$NAME')` hands back the literal `'$NAME'` when the variable is unset —
     * which would otherwise be written into ads.txt as somebody's publisher ID.
     */
    public static function env(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^\$(\w+)$/', $value, $m) && App::env($m[1]) === null) {
            return '';
        }

        return trim((string)App::parseEnv($value));
    }
}
