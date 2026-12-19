<?php

declare(strict_types=1);

namespace justinholtweb\addi\elements;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\actions\Delete;
use craft\elements\actions\Restore;
use craft\elements\actions\SetStatus;
use craft\elements\Asset;
use craft\enums\Color;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use DateTime;
use DateTimeZone;
use justinholtweb\addi\elements\db\AdQuery;
use justinholtweb\addi\models\Targeting;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\AdRecord;
use justinholtweb\addi\records\Table;

/**
 * An ad.
 *
 * Not localized: an ad is one creative, and where it shows is decided by targeting and
 * placements rather than by keeping a copy per site. The configuration that is never queried —
 * targeting and the network settings — is JSON; anything the status or the index has to answer in
 * SQL (dates, caps, `exhausted`, the running totals) is a column.
 *
 * **Script is an administrator's privilege.** A code ad's markup is written into pages unfiltered,
 * so creating one — or changing one's code — needs `addi:manageCodeAds`. That check lives in this
 * element's own validation ({@see validateCode()}) so that *every* save path meets it: the CP,
 * element actions, resave, GraphQL, other plugins. Rich-content ads are purified on the way in
 * ({@see beforeValidate()}), so they may be written by anyone who may write ads.
 */
class Ad extends Element
{
    public const STATUS_LIVE = 'live';
    public const STATUS_PENDING = 'pending';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_EXHAUSTED = 'exhausted';

    public const TYPE_IMAGE = 'image';
    public const TYPE_HTML = 'html';
    public const TYPE_CODE = 'code';
    public const TYPE_ADSENSE = 'adsense';
    public const TYPE_GAM = 'gam';

    public const TYPES = [self::TYPE_IMAGE, self::TYPE_HTML, self::TYPE_CODE, self::TYPE_ADSENSE, self::TYPE_GAM];
    public const NETWORK_TYPES = [self::TYPE_ADSENSE, self::TYPE_GAM];

    /** The placeholder a rich-content ad writes where the tracked click URL goes. */
    public const URL_PLACEHOLDER = '{url}';

    public string $handle = '';
    public string $type = self::TYPE_IMAGE;
    public ?string $url = null;
    public bool $newWindow = false;
    public string $rel = 'sponsored noopener';
    public ?int $assetId = null;
    public ?string $altText = null;
    public ?int $width = null;
    public ?int $height = null;
    public ?string $html = null;
    public ?string $code = null;

    /** `''` needs no consent; otherwise a consent category, usually `marketing`. */
    public string $consent = '';

    /** The weight a new group membership starts with. */
    public int $weight = 10;

    public ?DateTime $startDate = null;
    public ?DateTime $endDate = null;
    public ?int $maxImpressions = null;
    public ?int $maxClicks = null;
    public bool $exhausted = false;
    public ?int $advertiserId = null;
    public int $totalImpressions = 0;
    public int $totalClicks = 0;
    public ?string $notes = null;

    /** Pro + Commerce: the package, order and line item a bought ad came from. */
    public ?int $packageId = null;
    public ?int $orderId = null;
    public ?int $lineItemId = null;

    /** A bought image ad whose buyer has not uploaded the creative yet. Never serves. */
    public bool $awaitingCreative = false;

    /** When a bought ad was first approved (enabled with its image). Never cleared. */
    public ?DateTime $approvedAt = null;

    /** Raw JSON off the query, decoded on demand. */
    public ?string $settingsJson = null;
    public ?string $targetingJson = null;

    /** Set from {@see AdQuery::group()} so the index can show a member's weight. */
    public ?int $groupWeight = null;

    private ?array $_settings = null;
    private ?Targeting $_targeting = null;

    /** @var array<string, int>|null groupUid => weight; null means "do not touch memberships". */
    private ?array $_groupWeights = null;

    // Identity
    // -------------------------------------------------------------------------

    public static function displayName(): string
    {
        return Craft::t('addi', 'Ad');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('addi', 'Ads');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('addi', 'ad');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('addi', 'ads');
    }

    public static function refHandle(): ?string
    {
        return 'addi';
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    public static function hasUris(): bool
    {
        return false;
    }

    public static function find(): AdQuery
    {
        return new AdQuery(static::class);
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => ['label' => Craft::t('addi', 'Live'), 'color' => Color::Green],
            self::STATUS_PENDING => ['label' => Craft::t('addi', 'Pending'), 'color' => Color::Orange],
            self::STATUS_EXPIRED => ['label' => Craft::t('addi', 'Expired'), 'color' => Color::Red],
            self::STATUS_EXHAUSTED => ['label' => Craft::t('addi', 'Exhausted'), 'color' => Color::Purple],
            self::STATUS_DISABLED => ['label' => Craft::t('addi', 'Disabled'), 'color' => Color::Gray],
        ];
    }

    /**
     * Enabled is not the same as serving: an ad can be switched on and still be waiting for its
     * start, past its end, or out of booked impressions.
     */
    public function getStatus(): ?string
    {
        $status = parent::getStatus();

        if ($status !== self::STATUS_ENABLED) {
            return $status;
        }

        $now = new DateTime('now', new DateTimeZone('UTC'));

        if ($this->startDate !== null && $this->startDate > $now) {
            return self::STATUS_PENDING;
        }

        if ($this->endDate !== null && $this->endDate <= $now) {
            return self::STATUS_EXPIRED;
        }

        if ($this->exhausted) {
            return self::STATUS_EXHAUSTED;
        }

        return self::STATUS_LIVE;
    }

    public function datetimeAttributes(): array
    {
        return array_merge(parent::datetimeAttributes(), ['startDate', 'endDate', 'approvedAt']);
    }

    // Configuration
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> Network settings: AdSense slot/format, GAM unit/sizes. */
    public function getSettings(): array
    {
        if ($this->_settings === null) {
            $decoded = $this->settingsJson ? json_decode($this->settingsJson, true) : null;
            $this->_settings = is_array($decoded) ? $decoded : [];
        }

        return $this->_settings;
    }

    public function setSettings(array|string|null $settings): void
    {
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }

        $this->_settings = is_array($settings) ? array_map(
            static fn($v) => is_string($v) ? trim($v) : $v,
            array_intersect_key($settings, array_flip(['slot', 'format', 'fullWidth', 'unitPath', 'sizes'])),
        ) : [];
    }

    public function getSetting(string $key, mixed $default = null): mixed
    {
        return $this->getSettings()[$key] ?? $default;
    }

    public function getTargeting(): Targeting
    {
        if ($this->_targeting === null) {
            $decoded = $this->targetingJson ? json_decode($this->targetingJson, true) : null;
            $this->_targeting = Targeting::fromArray(is_array($decoded) ? $decoded : null);
        }

        return $this->_targeting;
    }

    public function setTargeting(Targeting|array|null $targeting): void
    {
        $this->_targeting = $targeting instanceof Targeting ? $targeting : Targeting::fromArray($targeting);
    }

    /** @param array<string, int|string>|null $weights groupUid => weight */
    public function setGroupWeights(?array $weights): void
    {
        if ($weights === null) {
            $this->_groupWeights = null;

            return;
        }

        $clean = [];

        foreach ($weights as $uid => $weight) {
            if (preg_match('/^[0-9a-f\-]{36}$/', (string)$uid) && is_numeric($weight)) {
                $clean[$uid] = max(0, min(1000, (int)$weight));
            }
        }

        $this->_groupWeights = $clean;
    }

    /** @return array<string, int> groupUid => weight */
    public function getGroupWeights(): array
    {
        if ($this->_groupWeights !== null) {
            return $this->_groupWeights;
        }

        if (!$this->id) {
            return [];
        }

        return Plugin::getInstance()->ads->getGroupWeightsForAd((int)$this->id);
    }

    public function getAsset(): ?Asset
    {
        return $this->assetId ? Asset::find()->id($this->assetId)->status(null)->one() : null;
    }

    public function isNetwork(): bool
    {
        return in_array($this->type, self::NETWORK_TYPES, true);
    }

    /** Whether anything about this ad needs Pro to serve. */
    public function usesPro(): bool
    {
        return $this->isNetwork() || $this->getTargeting()->usesProConditions();
    }

    /** The consent category new ads of a type start with. */
    public static function defaultConsentFor(string $type): string
    {
        return in_array($type, [self::TYPE_CODE, self::TYPE_ADSENSE, self::TYPE_GAM], true) ? 'marketing' : '';
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return [
            self::TYPE_IMAGE => Craft::t('addi', 'Image'),
            self::TYPE_HTML => Craft::t('addi', 'Rich content'),
            self::TYPE_CODE => Craft::t('addi', 'Code'),
            self::TYPE_ADSENSE => Craft::t('addi', 'AdSense (Pro)'),
            self::TYPE_GAM => Craft::t('addi', 'Google Ad Manager (Pro)'),
        ];
    }

    public function typeLabel(): string
    {
        return preg_replace('/ \(Pro\)$/', '', self::typeOptions()[$this->type] ?? $this->type) ?? $this->type;
    }

    // Validation
    // -------------------------------------------------------------------------

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['handle', 'type'], 'required'];
        $rules[] = [['handle'], 'string', 'max' => 255];
        $rules[] = [['handle'], 'match',
            'pattern' => '/^[a-z][a-z0-9\-]*$/',
            'message' => Craft::t('addi', 'Handles start with a letter and contain only lowercase letters, numbers and hyphens.'),
        ];
        $rules[] = [['handle'], 'validateHandleIsFree'];
        $rules[] = [['type'], 'in', 'range' => self::TYPES];
        $rules[] = [['url'], 'validateUrl'];
        $rules[] = [['rel'], 'match', 'pattern' => '/^[a-z ]*$/'];
        $rules[] = [['consent'], 'match', 'pattern' => '/^[a-z_\-]*$/'];
        $rules[] = [['weight'], 'integer', 'min' => 0, 'max' => 1000];
        $rules[] = [['width', 'height'], 'integer', 'min' => 1, 'max' => 10000];
        $rules[] = [['maxImpressions', 'maxClicks'], 'integer', 'min' => 1];
        $rules[] = [['altText'], 'string', 'max' => 255];
        $rules[] = [['assetId'], 'validateImage', 'skipOnEmpty' => false];
        $rules[] = [['endDate'], 'validateDates'];
        $rules[] = [['code'], 'validateCode', 'skipOnEmpty' => false];
        $rules[] = [['settingsJson'], 'validateNetwork', 'skipOnEmpty' => false];
        $rules[] = [['targetingJson'], 'validateTargeting', 'skipOnEmpty' => false];

        return $rules;
    }

    /**
     * Purifies rich content on its way in, whoever is saving.
     *
     * In validation rather than in the controller so that an import, a resave or another plugin
     * cannot store unpurified markup by not going through the CP. `{url}` is swapped for a
     * throwaway absolute URL first — HTML Purifier would otherwise mangle a brace-delimited href —
     * and swapped back afterwards.
     */
    public function beforeValidate(): bool
    {
        if ($this->type === self::TYPE_HTML && $this->html !== null) {
            $this->html = Plugin::getInstance()->ads->purify($this->html);
        }

        if ($this->type !== self::TYPE_CODE && $this->code !== null && $this->code !== '') {
            // A code ad turned into anything else keeps no script on the row.
            $this->code = null;
        }

        return parent::beforeValidate();
    }

    public function validateHandleIsFree(): void
    {
        if ($this->handle !== '' && Plugin::getInstance()->ads->handleIsTaken($this->handle, $this->id)) {
            $this->addError('handle', Craft::t('addi', '“{handle}” is already in use.', ['handle' => $this->handle]));
        }
    }

    /**
     * An ad's link must go to a web page.
     *
     * The click endpoint redirects here, so this is the one place a `javascript:` or `data:` URL
     * must never get in: http(s), or a path on this site.
     */
    public function validateUrl(): void
    {
        $url = trim((string)$this->url);

        if ($url === '') {
            $this->url = null;

            return;
        }

        $this->url = $url;

        if (self::isSafeUrl($url)) {
            return;
        }

        $this->addError('url', Craft::t('addi', 'Use a full http(s) URL, or a path on this site starting with “/”.'));
    }

    /**
     * http(s) or a path on this site — and nothing that could close an attribute or a string it
     * is written into: no whitespace, quotes, angle brackets, backslashes or backticks. Checked on
     * save *and* again by the renderer, because a row can arrive from somewhere other than this
     * validator (an import, a restored backup).
     */
    public static function isSafeUrl(string $url): bool
    {
        if (preg_match('/[\s"\'<>\\\\`]/', $url)) {
            return false;
        }

        return preg_match('#^https?://[^/$.?\#][^\s]*$#i', $url) === 1 || preg_match('#^/(?!/)[^\s]*$#', $url) === 1;
    }

    public function validateImage(): void
    {
        if ($this->type === self::TYPE_IMAGE && !$this->assetId && !$this->awaitingCreative) {
            $this->addError('assetId', Craft::t('addi', 'Choose an image.'));
        }
    }

    public function validateDates(): void
    {
        if ($this->startDate !== null && $this->endDate !== null && $this->endDate <= $this->startDate) {
            $this->addError('endDate', Craft::t('addi', 'The end date must be after the start date.'));
        }
    }

    /**
     * Whether the person saving may write script into the site.
     *
     * "Trust by diff": an editor without the permission may still retitle, reschedule or regroup a
     * code ad an administrator wrote — what they may not do is *add or change* code. Removing it
     * (by changing the type) is allowed. Console saves are trusted: they are a deploy, not a person.
     *
     * A code ad's link counts as part of its code: `{url}` is written into the code, so whoever
     * changes the link changes what the code does.
     */
    public function validateCode(): void
    {
        if ($this->type !== self::TYPE_CODE) {
            return;
        }

        if (trim((string)$this->code) === '') {
            $this->addError('code', Craft::t('addi', 'A code ad needs some code.'));

            return;
        }

        if (!$this->codeChanged()) {
            return;
        }

        if (!Plugin::getInstance()->ads->currentUserMayWriteCode()) {
            $this->addError('code', Craft::t('addi', 'You do not have permission to create or change code ads.'));
        }
    }

    /** Whether this save would add or change script, compared with what is stored. */
    public function codeChanged(): bool
    {
        if (!$this->id) {
            return true;
        }

        $stored = (new Query())
            ->select(['type', 'code', 'url'])
            ->from(Table::ADS)
            ->where(['id' => $this->id])
            ->one();

        if ($stored === null) {
            return true;
        }

        return $stored['type'] !== self::TYPE_CODE
            || (string)$stored['code'] !== (string)$this->code
            || (string)$stored['url'] !== (string)$this->url;
    }

    public function validateNetwork(): void
    {
        $settings = $this->getSettings();

        if ($this->type === self::TYPE_ADSENSE) {
            if (!preg_match('/^\d{6,20}$/', (string)($settings['slot'] ?? ''))) {
                $this->addError('settings.slot', Craft::t('addi', 'An AdSense ad slot is a number, like 1234567890.'));
            }

            if (!in_array($settings['format'] ?? 'auto', ['auto', 'fixed', 'fluid', 'rectangle', 'horizontal', 'vertical'], true)) {
                $this->addError('settings.format', Craft::t('addi', 'Choose a format.'));
            }

            if (($settings['format'] ?? 'auto') === 'fixed' && (!$this->width || !$this->height)) {
                $this->addError('width', Craft::t('addi', 'A fixed-size AdSense unit needs a width and height.'));
            }
        }

        if ($this->type === self::TYPE_GAM) {
            if (!preg_match('#^/?[\w\-./]+$#', (string)($settings['unitPath'] ?? ''))) {
                $this->addError('settings.unitPath', Craft::t('addi', 'An ad unit path looks like /1234567/homepage_top or homepage_top.'));
            }

            if (!preg_match('/^\s*(fluid|\d+x\d+)(\s*,\s*(fluid|\d+x\d+))*\s*$/i', (string)($settings['sizes'] ?? ''))) {
                $this->addError('settings.sizes', Craft::t('addi', 'List sizes like 300x250, 728x90 (or fluid).'));
            }
        }
    }

    public function validateTargeting(): void
    {
        $targeting = $this->getTargeting();

        if (!$targeting->validate()) {
            foreach ($targeting->getErrors() as $attribute => $errors) {
                foreach ($errors as $error) {
                    $this->addError("targeting.$attribute", $error);
                }
            }
        }
    }

    // Persistence
    // -------------------------------------------------------------------------

    public function beforeSave(bool $isNew): bool
    {
        // An image chosen in the CP stands in for the buyer's upload.
        if ($this->awaitingCreative && $this->assetId) {
            $this->awaitingCreative = false;
        }

        // Approval is recorded once and kept: disabling the ad later is a takedown, not a
        // return to "waiting for the buyer".
        if ($this->orderId && $this->enabled && !$this->awaitingCreative && $this->approvedAt === null) {
            $this->approvedAt = new DateTime();
        }

        // A bought ad with no start date starts its booking when an admin approves it.
        if ($this->packageId) {
            Plugin::getInstance()->shop->startOnApproval($this);
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $record = $isNew ? new AdRecord() : (AdRecord::findOne($this->id) ?? new AdRecord());
            $record->id = (int)$this->id;
            $record->handle = $this->handle;
            $record->type = $this->type;
            $record->url = $this->url;
            $record->newWindow = $this->newWindow;
            $record->rel = trim($this->rel);
            $record->assetId = $this->type === self::TYPE_IMAGE ? $this->assetId : null;
            $record->altText = $this->altText;
            $record->width = $this->width;
            $record->height = $this->height;
            $record->html = $this->type === self::TYPE_HTML ? $this->html : null;
            $record->code = $this->type === self::TYPE_CODE ? $this->code : null;
            $record->settings = json_encode($this->getSettings());
            $record->targeting = json_encode($this->getTargeting()->toArray());
            $record->consent = $this->consent;
            $record->weight = $this->weight;
            $record->startDate = $this->startDate ? Db::prepareDateForDb($this->startDate) : null;
            $record->endDate = $this->endDate ? Db::prepareDateForDb($this->endDate) : null;
            $record->maxImpressions = $this->maxImpressions;
            $record->maxClicks = $this->maxClicks;
            $record->advertiserId = $this->advertiserId;
            $record->notes = $this->notes;
            $record->packageId = $this->packageId;
            $record->orderId = $this->orderId;
            $record->lineItemId = $this->lineItemId;
            $record->awaitingCreative = $this->awaitingCreative;
            $record->approvedAt = $this->approvedAt ? Db::prepareDateForDb($this->approvedAt) : null;
            // A cap raised past the current totals puts an exhausted campaign back on.
            $record->exhausted = $this->exhausted = Plugin::getInstance()->stats->capsReached($this);
            $record->save(false);

            if ($this->_groupWeights !== null) {
                Plugin::getInstance()->ads->saveGroupWeights((int)$this->id, $this->_groupWeights);
            }
        }

        parent::afterSave($isNew);
    }

    /** Parks the handle while the ad is in the trash, so it can be reused. */
    public function afterDelete(): void
    {
        if ($this->id && !$this->hardDelete) {
            Db::update(Table::ADS, ['handle' => $this->handle . '--trashed-' . $this->id], ['id' => $this->id], [], false);
        }

        parent::afterDelete();
    }

    public function afterRestore(): void
    {
        $handle = preg_replace('/--trashed-\d+$/', '', $this->handle) ?? $this->handle;

        if (Plugin::getInstance()->ads->handleIsTaken($handle, $this->id)) {
            $handle = Plugin::getInstance()->ads->uniqueHandle($handle, $this->id);
        }

        $this->handle = $handle;
        Db::update(Table::ADS, ['handle' => $handle], ['id' => $this->id], [], false);

        parent::afterRestore();
    }

    // Control panel
    // -------------------------------------------------------------------------

    public function canView(mixed $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW_ADS);
    }

    public function canSave(mixed $user): bool
    {
        if (!$user->can(Plugin::PERMISSION_MANAGE_ADS)) {
            return false;
        }

        // A brand-new code ad is refused here as well as in validation, so the CP never offers
        // a save that will only fail.
        return $this->type !== self::TYPE_CODE || $this->id || $user->can(Plugin::PERMISSION_CODE_ADS);
    }

    public function canDelete(mixed $user): bool
    {
        return $user->can(Plugin::PERMISSION_DELETE_ADS);
    }

    public function canDuplicate(mixed $user): bool
    {
        // A duplicate is a new code ad.
        return $user->can(Plugin::PERMISSION_MANAGE_ADS)
            && ($this->type !== self::TYPE_CODE || $user->can(Plugin::PERMISSION_CODE_ADS));
    }

    public function canCreateDrafts(mixed $user): bool
    {
        return false;
    }

    public function getCpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('addi/ads/' . $this->id);
    }

    protected static function defineSources(?string $context = null): array
    {
        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('addi', 'All ads'),
                'defaultSort' => ['dateCreated', 'desc'],
            ],
            ['heading' => Craft::t('addi', 'Type')],
        ];

        foreach (self::typeOptions() as $type => $label) {
            $sources[] = [
                'key' => 'type:' . $type,
                'label' => preg_replace('/ \(Pro\)$/', '', $label),
                'criteria' => ['type' => $type],
            ];
        }

        $groups = Plugin::getInstance()->groups->getAllGroups();

        if ($groups) {
            $sources[] = ['heading' => Craft::t('addi', 'Groups')];

            foreach ($groups as $group) {
                $sources[] = [
                    'key' => 'group:' . $group->uid,
                    'label' => Craft::t('site', $group->name),
                    'criteria' => ['group' => $group->uid],
                ];
            }
        }

        return $sources;
    }

    protected static function defineActions(?string $source = null): array
    {
        return [
            SetStatus::class,
            [
                'type' => Delete::class,
                'confirmationMessage' => Craft::t('addi', 'Are you sure you want to delete the selected ads?'),
                'successMessage' => Craft::t('addi', 'Ads deleted.'),
            ],
            [
                'type' => Restore::class,
                'successMessage' => Craft::t('addi', 'Ads restored.'),
                'partialSuccessMessage' => Craft::t('addi', 'Some ads restored.'),
                'failMessage' => Craft::t('addi', 'Ads not restored.'),
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('app', 'Title')],
            'handle' => ['label' => Craft::t('app', 'Handle')],
            'adType' => ['label' => Craft::t('addi', 'Type')],
            'schedule' => ['label' => Craft::t('addi', 'Schedule')],
            'targetingSummary' => ['label' => Craft::t('addi', 'Targeting')],
            'impressions' => ['label' => Craft::t('addi', 'Impressions')],
            'clicks' => ['label' => Craft::t('addi', 'Clicks')],
            'ctr' => ['label' => Craft::t('addi', 'CTR')],
            'caps' => ['label' => Craft::t('addi', 'Booked')],
            'consentLabel' => ['label' => Craft::t('addi', 'Consent')],
            'orderRef' => ['label' => Craft::t('addi', 'Order')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
            'dateUpdated' => ['label' => Craft::t('app', 'Date Updated')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['handle', 'adType', 'schedule', 'impressions', 'clicks', 'ctr'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('app', 'Title'),
            'handle' => Craft::t('app', 'Handle'),
            [
                'label' => Craft::t('addi', 'Impressions'),
                'orderBy' => 'addi_ads.totalImpressions',
                'attribute' => 'impressions',
            ],
            [
                'label' => Craft::t('addi', 'Clicks'),
                'orderBy' => 'addi_ads.totalClicks',
                'attribute' => 'clicks',
            ],
            [
                'label' => Craft::t('addi', 'Start date'),
                'orderBy' => 'addi_ads.startDate',
                'attribute' => 'startDate',
            ],
            [
                'label' => Craft::t('addi', 'End date'),
                'orderBy' => 'addi_ads.endDate',
                'attribute' => 'endDate',
            ],
            'dateCreated' => Craft::t('app', 'Date Created'),
            'dateUpdated' => Craft::t('app', 'Date Updated'),
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['handle', 'url', 'notes'];
    }

    protected function attributeHtml(string $attribute): string
    {
        $formatter = Craft::$app->getFormatter();

        return match ($attribute) {
            'handle' => Html::tag('code', Html::encode($this->handle)),
            'adType' => Html::encode($this->typeLabel()),
            'schedule' => Html::encode($this->getScheduleSummary()),
            'targetingSummary' => Html::encode($this->getTargeting()->summary()),
            'impressions' => Html::encode($formatter->asDecimal($this->totalImpressions, 0)),
            'clicks' => Html::encode($formatter->asDecimal($this->totalClicks, 0)),
            'ctr' => Html::encode($this->getCtrLabel()),
            'caps' => Html::encode($this->getCapsSummary()),
            'consentLabel' => Html::encode($this->consent === '' ? Craft::t('addi', 'Not needed') : $this->consent),
            'orderRef' => $this->orderId ? Html::encode('#' . $this->orderId . ($this->awaitingCreative ? ' · ' . Craft::t('addi', 'awaiting creative') : '')) : '',
            default => parent::attributeHtml($attribute),
        };
    }

    public function getCtrLabel(): string
    {
        if ($this->totalImpressions === 0) {
            return '—';
        }

        return number_format(round($this->totalClicks / $this->totalImpressions * 100, 2), 2) . '%';
    }

    public function getScheduleSummary(): string
    {
        $formatter = Craft::$app->getFormatter();

        if ($this->startDate && $this->endDate) {
            return $formatter->asDate($this->startDate, 'short') . ' – ' . $formatter->asDate($this->endDate, 'short');
        }

        if ($this->startDate) {
            return Craft::t('addi', 'From {date}', ['date' => $formatter->asDate($this->startDate, 'short')]);
        }

        if ($this->endDate) {
            return Craft::t('addi', 'Until {date}', ['date' => $formatter->asDate($this->endDate, 'short')]);
        }

        return Craft::t('addi', 'Always');
    }

    public function getCapsSummary(): string
    {
        $parts = [];

        if ($this->maxImpressions) {
            $parts[] = Craft::t('addi', '{n} / {max} impressions', ['n' => $this->totalImpressions, 'max' => $this->maxImpressions]);
        }

        if ($this->maxClicks) {
            $parts[] = Craft::t('addi', '{n} / {max} clicks', ['n' => $this->totalClicks, 'max' => $this->maxClicks]);
        }

        return $parts ? implode(' · ', $parts) : '—';
    }

    public function getUiLabel(): string
    {
        return $this->title ?: $this->handle ?: Craft::t('addi', 'Untitled ad');
    }
}
