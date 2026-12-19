<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Env;
use Illuminate\Validation\Rule;
use Override;

use function CraftCms\Cms\t;

/**
 * Plugin settings. Nothing here is `required` — a fresh install must be able to save any one
 * setting without filling in the others (see the family gotchas). Text settings that may be blank
 * are nullable: Laravel turns an empty field into `null` before Craft assigns it.
 *
 * Stored in project config under `plugins.addi.settings`, with the same keys as Addi 5.
 */
class Settings extends PluginSettings
{
    public const string DELIVERY_CLIENT = 'client';

    public const string DELIVERY_SERVER = 'server';

    public const string TRIGGER_RENDER = 'render';

    public const string TRIGGER_VISIBLE = 'visible';

    public const string USERS_COUNT = 'count';

    public const string USERS_IGNORE_ADMINS = 'ignoreAdmins';

    public const string USERS_IGNORE_ALL = 'ignoreAll';

    public const string CONSENT_AUTO = 'auto';

    public const string CONSENT_OFF = 'off';

    public const string CONSENT_TOSS = 'toss';

    public const string CONSENT_TCF = 'tcf';

    public const string CONSENT_COOKIE = 'cookie';

    public const string CONSENT_MANUAL = 'manual';

    public const array CONSENT_MODES = [
        self::CONSENT_AUTO,
        self::CONSENT_OFF,
        self::CONSENT_TOSS,
        self::CONSENT_TCF,
        self::CONSENT_COOKIE,
        self::CONSENT_MANUAL,
    ];

    public const array DEFAULT_BOT_USER_AGENTS = [
        'bot', 'crawl', 'spider', 'slurp', 'facebookexternalhit', 'embedly', 'quora link preview',
        'pinterest', 'bingpreview', 'headless', 'lighthouse', 'pagespeed', 'curl', 'wget',
        'python-requests', 'httpclient', 'go-http-client', 'okhttp', 'java/', 'axios', 'node-fetch',
        'monitor', 'uptime', 'preview', 'scrapy', 'phantomjs', 'gtmetrix',
    ];

    /** Master switch for anything Addi writes into a front-end page. */
    public bool $enabled = true;

    /** Splice automatic placements (and the runtime) into rendered pages. */
    public bool $autoInject = true;

    /** `client` (cache-safe, Lite) or `server` (Pro). */
    public ?string $deliveryMode = self::DELIVERY_CLIENT;

    /** The container content placements look for, when a placement does not name its own. */
    public ?string $contentSelector = 'main';

    /** @var string[] URI patterns where nothing is injected. */
    public array $excludeUris = [];

    /** Shown above every ad unless a placement overrides it. Empty for none. */
    public ?string $adLabel = 'Advertisement';

    // Tracking

    public bool $trackImpressions = true;

    public bool $trackClicks = true;

    /** When an impression counts: once the ad is half in view (IAB), or as soon as it is drawn. */
    public ?string $impressionTrigger = self::TRIGGER_VISIBLE;

    public bool $ignoreBots = true;

    /** @var string[] */
    public array $botUserAgents = self::DEFAULT_BOT_USER_AGENTS;

    public ?string $ignoreUsers = self::USERS_IGNORE_ADMINS;

    /** A second click on the same ad from the same address and browser within this is not counted. */
    public int $clickDedupeSeconds = 30;

    /** The same ad in the same slot, reported again by the same address and browser within this, counts once. */
    public int $impressionDedupeSeconds = 10;

    /** Hits one address may send per minute before the rest are dropped. */
    public int $rateLimit = 120;

    /** Day buckets older than this are pruned by garbage collection. 0 keeps them forever. */
    public int $retentionDays = 0;

    // Consent

    public ?string $consentMode = self::CONSENT_AUTO;

    /** For the cookie mode: the cookie whose value is read. */
    public ?string $consentCookieName = null;

    /** For the cookie mode: consent is granted when the cookie's value contains this. */
    public ?string $consentCookieValue = null;

    // Pro

    public bool $lazyLoad = false;

    /** How far below the viewport a lazy slot starts loading, in pixels. */
    public int $lazyMargin = 300;

    public bool $adblockDetection = false;

    /** The request header a CDN puts the visitor's country in. */
    public ?string $countryHeader = 'CF-IPCountry';

    /** A MaxMind `.mmdb` file. Blank uses `storage/addi/GeoLite2-City.mmdb` when it exists. Env-aware. */
    public ?string $geoDatabasePath = null;

    /** For `addi:geo:update`. Env-aware. */
    public ?string $maxmindAccountId = null;

    /** For `addi:geo:update`. Env-aware. */
    public ?string $maxmindLicenseKey = null;

    /** Where advertiser report emails come from; blank uses the system email settings. */
    public ?string $reportFromName = null;

    /** Who hears about purchased ads awaiting approval. Comma-separated; blank for nobody. */
    public ?string $orderNotifyEmails = null;

    /** The volume buyers' creatives are uploaded to (its UID). Kept for the Commerce line. */
    public ?string $creativeVolumeUid = null;

    /** Subfolder of that volume for creatives. */
    public ?string $creativeFolder = 'addi-creatives';

    /** Largest creative upload, in kilobytes. */
    public int $creativeMaxKb = 1024;

    /** `ca-pub-…`. Used by AdSense ads and the ads.txt line. Env-aware. */
    public ?string $adsensePublisherId = null;

    /** Google Ad Manager network code. Env-aware. */
    public ?string $gamNetworkCode = null;

    // ads.txt

    public bool $adsTxtEnabled = false;

    public ?string $adsTxt = null;

    /** Add the AdSense line from the publisher ID when it is not already in the file. */
    public bool $adsTxtAutoAdsense = true;

    // Control panel

    /** The CP nav label. Empty uses “Ads”. */
    public ?string $navLabel = null;

    /** A CP nav icon name from Craft's icon picker. Empty uses Addi's own mark. */
    public ?string $navIcon = null;

    /** Raw SVG for the nav icon; overrides `navIcon`. Sanitised before it's drawn. */
    public ?string $navIconSvg = null;

    #[Override]
    public function setAttributes($values): void
    {
        $values = (array) $values;

        // Textareas post strings; stored config gives lists.
        foreach (['excludeUris', 'botUserAgents'] as $key) {
            if (array_key_exists($key, $values) && ! is_array($values[$key])) {
                $values[$key] = Targeting::lines(is_scalar($values[$key]) ? (string) $values[$key] : '');
            }
        }

        // An emptied number field posts '' or null — a TypeError on a typed int.
        foreach (['clickDedupeSeconds', 'impressionDedupeSeconds', 'rateLimit', 'retentionDays', 'lazyMargin', 'creativeMaxKb'] as $key) {
            if (array_key_exists($key, $values) && ! is_numeric($values[$key])) {
                unset($values[$key]);
            }
        }

        parent::setAttributes($values);
    }

    /**
     * What the settings screen shows and project config stores. The two lists go out as one line
     * per entry, which is what their textareas edit; {@see setAttributes()} reads them back into
     * lists, and reads Addi 5's stored lists as they are.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function validationData(): array
    {
        $data = parent::validationData();

        foreach (['excludeUris', 'botUserAgents'] as $key) {
            $data[$key] = implode("\n", (array) $this->$key);
        }

        return $data;
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'deliveryMode' => ['nullable', Rule::in([self::DELIVERY_CLIENT, self::DELIVERY_SERVER])],
            'impressionTrigger' => ['nullable', Rule::in([self::TRIGGER_RENDER, self::TRIGGER_VISIBLE])],
            'ignoreUsers' => ['nullable', Rule::in([self::USERS_COUNT, self::USERS_IGNORE_ADMINS, self::USERS_IGNORE_ALL])],
            'consentMode' => ['nullable', Rule::in(self::CONSENT_MODES)],
            'clickDedupeSeconds' => ['integer', 'min:0', 'max:86400'],
            'impressionDedupeSeconds' => ['integer', 'min:0', 'max:86400'],
            'rateLimit' => ['integer', 'min:0', 'max:100000'],
            'retentionDays' => ['integer', 'min:0'],
            'lazyMargin' => ['integer', 'min:0', 'max:5000'],
            'contentSelector' => ['nullable', 'regex:'.Placement::SELECTOR_PATTERN],
            'consentCookieName' => ['nullable', 'regex:/^[\w\-.]*$/'],
            'countryHeader' => ['nullable', 'regex:/^[A-Za-z0-9-]*$/'],
            'adLabel' => ['nullable', 'string', 'max:255'],
            'consentCookieValue' => ['nullable', 'string', 'max:255'],
            'adsTxt' => ['nullable', 'string', 'max:65535', 'not_regex:/</'],
            'creativeMaxKb' => ['integer', 'min:16', 'max:20480'],
            'creativeFolder' => ['nullable', 'regex:/^[\w\-\/]*$/'],
            'reportFromName' => ['nullable', 'string', 'max:255'],
            'navLabel' => ['nullable', 'string', 'max:100'],
            'navIcon' => ['nullable', 'string', 'max:255'],
            'navIconSvg' => ['nullable', 'string', 'max:65535', 'regex:/^\s*(<\?xml[^>]*>\s*)?<svg[\s>]/i'],
        ];
    }

    #[Override]
    public function getMessages(): array
    {
        return [
            'adsTxt.not_regex' => t('ads.txt is plain text; it cannot contain “<”.', category: 'addi'),
            'navIconSvg.regex' => t('Paste an <svg> element.', category: 'addi'),
            'contentSelector.regex' => t('Use a tag (main), an id (#content), a class (.article-body), tag.class, or an attribute ([data-content]).', category: 'addi'),
        ];
    }

    #[Override]
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        parent::validate($attributeNames, $clearErrors);

        if ($attributeNames === null) {
            $publisher = $this->getAdsensePublisherId();

            if ($publisher !== '' && ! preg_match('/^ca-pub-\d{10,20}$/', $publisher)) {
                $this->errors()->add('adsensePublisherId', t('An AdSense publisher ID looks like ca-pub-1234567890123456.', category: 'addi'));
            }

            foreach ($this->getOrderNotifyEmails() as $email) {
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $this->errors()->add('orderNotifyEmails', t('“{email}” is not an email address.', ['email' => $email], category: 'addi'));
                }
            }
        }

        return $this->errors()->isEmpty();
    }

    public function getDeliveryMode(): string
    {
        return $this->deliveryMode ?: self::DELIVERY_CLIENT;
    }

    public function getContentSelector(): string
    {
        return $this->contentSelector ?: 'main';
    }

    public function getImpressionTrigger(): string
    {
        return $this->impressionTrigger ?: self::TRIGGER_VISIBLE;
    }

    public function getIgnoreUsers(): string
    {
        return $this->ignoreUsers ?: self::USERS_IGNORE_ADMINS;
    }

    public function getConsentMode(): string
    {
        return $this->consentMode ?: self::CONSENT_AUTO;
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
     * An unset `$NAME` must come back empty — it would otherwise be written into ads.txt as
     * somebody's publisher ID.
     */
    public static function env(?string $value): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        if (preg_match('/^\$(\w+)$/', $value, $m) && Env::get($m[1]) === null) {
            return '';
        }

        return trim((string) Env::parse($value));
    }
}
