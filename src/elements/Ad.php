<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Elements;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Actions\Delete;
use CraftCms\Cms\Element\Actions\Restore;
use CraftCms\Cms\Element\Actions\SetStatus;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Elements\Queries\AdQuery;
use JustinHoltWeb\Addi\Elements\Validation\AdRules;
use JustinHoltWeb\Addi\Models\Targeting;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Shop;
use JustinHoltWeb\Addi\Services\Stats;
use Override;
use Stringable;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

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
 * element's own validation ({@see afterValidate()}) so that *every* save path meets it: the CP,
 * element actions, resave, GraphQL, other plugins. Rich-content ads are purified on the way in
 * ({@see prepareForValidation()}), so they may be written by anyone who may write ads.
 */
#[Ruleset(AdRules::class)] // @phpstan-ignore argument.type (Ruleset's template isn't covariant; core's own elements do this)
class Ad extends Element
{
    public const string STATUS_LIVE = 'live';

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_EXPIRED = 'expired';

    public const string STATUS_EXHAUSTED = 'exhausted';

    public const string TYPE_IMAGE = 'image';

    public const string TYPE_HTML = 'html';

    public const string TYPE_CODE = 'code';

    public const string TYPE_ADSENSE = 'adsense';

    public const string TYPE_GAM = 'gam';

    public const array TYPES = [self::TYPE_IMAGE, self::TYPE_HTML, self::TYPE_CODE, self::TYPE_ADSENSE, self::TYPE_GAM];

    public const array NETWORK_TYPES = [self::TYPE_ADSENSE, self::TYPE_GAM];

    /** The placeholder a rich-content ad writes where the tracked click URL goes. */
    public const string URL_PLACEHOLDER = '{url}';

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

    /** Raw JSON off the query, decoded on demand. */
    public ?string $settingsJson = null;

    public ?string $targetingJson = null;

    /** Set from {@see AdQuery::group()} so a group's members carry their weight. */
    public ?int $groupWeight = null;

    /** @var array<string, mixed>|null */
    private ?array $_settings = null;

    private ?Targeting $_targeting = null;

    /** @var array<string, int>|null groupUid => weight; null means "do not touch memberships". */
    private ?array $_groupWeights = null;

    // Identity

    #[Override]
    public static function displayName(): string
    {
        return t('Ad', category: 'addi');
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return t('Ads', category: 'addi');
    }

    #[Override]
    public static function lowerDisplayName(): string
    {
        return t('ad', category: 'addi');
    }

    #[Override]
    public static function pluralLowerDisplayName(): string
    {
        return t('ads', category: 'addi');
    }

    #[Override]
    public static function refHandle(): ?string
    {
        return 'addi';
    }

    #[Override]
    public static function hasTitles(): bool
    {
        return true;
    }

    #[Override]
    public static function hasStatuses(): bool
    {
        return true;
    }

    #[Override]
    public static function isLocalized(): bool
    {
        return false;
    }

    #[Override]
    public static function hasUris(): bool
    {
        return false;
    }

    #[Override]
    public static function find(): AdQuery
    {
        return new AdQuery;
    }

    #[Override]
    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => ['label' => t('Live', category: 'addi'), 'color' => Color::Green],
            self::STATUS_PENDING => ['label' => t('Pending', category: 'addi'), 'color' => Color::Orange],
            self::STATUS_EXPIRED => ['label' => t('Expired', category: 'addi'), 'color' => Color::Red],
            self::STATUS_EXHAUSTED => ['label' => t('Exhausted', category: 'addi'), 'color' => Color::Purple],
            self::STATUS_DISABLED => ['label' => t('Disabled', category: 'addi'), 'color' => Color::Gray],
        ];
    }

    /**
     * Enabled is not the same as serving: an ad can be switched on and still be waiting for its
     * start, past its end, or out of booked impressions.
     */
    #[Override]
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

    // Configuration

    /** @return array<string, mixed> Network settings: AdSense slot/format, GAM unit/sizes. */
    public function getSettings(): array
    {
        if ($this->_settings === null) {
            $decoded = $this->settingsJson ? json_decode($this->settingsJson, true) : null;
            $this->_settings = is_array($decoded) ? $decoded : [];
        }

        return $this->_settings;
    }

    /** @param array<string, mixed>|string|null $settings */
    public function setSettings(array|string|null $settings): void
    {
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }

        $this->_settings = is_array($settings) ? array_map(
            static fn ($v) => is_string($v) ? trim($v) : $v,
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

    /** @param Targeting|array<string, mixed>|null $targeting */
    public function setTargeting(Targeting|array|null $targeting): void
    {
        $this->_targeting = $targeting instanceof Targeting ? $targeting : Targeting::fromArray($targeting);
    }

    /** @param array<array-key, mixed>|null $weights groupUid => weight */
    public function setGroupWeights(?array $weights): void
    {
        if ($weights === null) {
            $this->_groupWeights = null;

            return;
        }

        $clean = [];

        foreach ($weights as $uid => $weight) {
            if (preg_match('/^[0-9a-f\-]{36}$/', (string) $uid) && is_numeric($weight)) {
                $clean[(string) $uid] = max(0, min(1000, (int) $weight));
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

        if (! $this->id) {
            return [];
        }

        return app(Ads::class)->getGroupWeightsForAd((int) $this->id);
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
            self::TYPE_IMAGE => t('Image', category: 'addi'),
            self::TYPE_HTML => t('Rich content', category: 'addi'),
            self::TYPE_CODE => t('Code', category: 'addi'),
            self::TYPE_ADSENSE => t('AdSense (Pro)', category: 'addi'),
            self::TYPE_GAM => t('Google Ad Manager (Pro)', category: 'addi'),
        ];
    }

    public function typeLabel(): string
    {
        return preg_replace('/ \(Pro\)$/', '', self::typeOptions()[$this->type] ?? $this->type) ?? $this->type;
    }

    // Validation

    /**
     * Purifies rich content on its way in, whoever is saving.
     *
     * In validation rather than in the controller so that an import, a resave or another plugin
     * cannot store unpurified markup by not going through the CP.
     */
    #[Override]
    public function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->handle = trim($this->handle);

        if ($this->type === self::TYPE_HTML && $this->html !== null) {
            $this->html = app(Ads::class)->purify($this->html);
        }

        if ($this->type !== self::TYPE_CODE && $this->code !== null && $this->code !== '') {
            // A code ad turned into anything else keeps no script on the row.
            $this->code = null;
        }

        $url = trim((string) $this->url);
        $this->url = $url === '' ? null : $url;
    }

    /**
     * The checks that aren't one attribute's rule: they run whatever is empty, like Craft 5's
     * `skipOnEmpty => false` validators did.
     */
    #[Override]
    public function afterValidate(?Validator $validator = null): void
    {
        parent::afterValidate($validator);

        if ($validator === null) {
            return;
        }

        $errors = $validator->errors();

        if ($this->handle !== '' && app(Ads::class)->handleIsTaken($this->handle, $this->id)) {
            $errors->add('handle', t('“{handle}” is already in use.', ['handle' => $this->handle], category: 'addi'));
        }

        if ($this->url !== null && ! self::isSafeUrl($this->url)) {
            $errors->add('url', t('Use a full http(s) URL, or a path on this site starting with “/”.', category: 'addi'));
        }

        if ($this->type === self::TYPE_IMAGE && ! $this->assetId && ! $this->awaitingCreative) {
            $errors->add('assetId', t('Choose an image.', category: 'addi'));
        }

        if ($this->startDate !== null && $this->endDate !== null && $this->endDate <= $this->startDate) {
            $errors->add('endDate', t('The end date must be after the start date.', category: 'addi'));
        }

        foreach ($this->codeErrors() as $error) {
            $errors->add('code', $error);
        }

        foreach ($this->networkErrors() as $key => $error) {
            $errors->add($key, $error);
        }

        $targeting = $this->getTargeting();

        if (! $targeting->validate()) {
            foreach ($targeting->getErrors() as $attribute => $messages) {
                foreach ($messages as $message) {
                    $errors->add("targeting.$attribute", $message);
                }
            }
        }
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

    /**
     * Whether the person saving may write script into the site.
     *
     * "Trust by diff": an editor without the permission may still retitle, reschedule or regroup a
     * code ad an administrator wrote — what they may not do is *add or change* code. Removing it
     * (by changing the type) is allowed. Console saves with nobody signed in are trusted: they are
     * a deploy, not a person.
     *
     * A code ad's link counts as part of its code: `{url}` is written into the code, so whoever
     * changes the link changes what the code does.
     *
     * @return list<string>
     */
    public function codeErrors(): array
    {
        if ($this->type !== self::TYPE_CODE) {
            return [];
        }

        if (trim((string) $this->code) === '') {
            return [t('A code ad needs some code.', category: 'addi')];
        }

        if ($this->codeChanged() && ! app(Ads::class)->currentUserMayWriteCode()) {
            return [t('You do not have permission to create or change code ads.', category: 'addi')];
        }

        return [];
    }

    /** Whether this save would add or change script, compared with what is stored. */
    public function codeChanged(): bool
    {
        if (! $this->id) {
            return true;
        }

        $stored = DB::table(Tables::ADS)
            ->select(['type', 'code', 'url'])
            ->where('id', $this->id)
            ->first();

        if ($stored === null) {
            return true;
        }

        return $stored->type !== self::TYPE_CODE
            || (string) $stored->code !== (string) $this->code
            || (string) $stored->url !== (string) $this->url;
    }

    /** @return array<string, string> */
    public function networkErrors(): array
    {
        $settings = $this->getSettings();
        $errors = [];

        if ($this->type === self::TYPE_ADSENSE) {
            $format = $settings['format'] ?? 'auto';

            if (! preg_match('/^\d{6,20}$/', (string) ($settings['slot'] ?? ''))) {
                $errors['settings.slot'] = t('An AdSense ad slot is a number, like 1234567890.', category: 'addi');
            }

            if (! in_array($format, ['auto', 'fixed', 'fluid', 'rectangle', 'horizontal', 'vertical'], true)) {
                $errors['settings.format'] = t('Choose a format.', category: 'addi');
            }

            if ($format === 'fixed' && (! $this->width || ! $this->height)) {
                $errors['width'] = t('A fixed-size AdSense unit needs a width and height.', category: 'addi');
            }
        }

        if ($this->type === self::TYPE_GAM) {
            if (! preg_match('#^/?[\w\-./]+$#', (string) ($settings['unitPath'] ?? ''))) {
                $errors['settings.unitPath'] = t('An ad unit path looks like /1234567/homepage_top or homepage_top.', category: 'addi');
            }

            if (! preg_match('/^\s*(fluid|\d+x\d+)(\s*,\s*(fluid|\d+x\d+))*\s*$/i', (string) ($settings['sizes'] ?? ''))) {
                $errors['settings.sizes'] = t('List sizes like 300x250, 728x90 (or fluid).', category: 'addi');
            }
        }

        return $errors;
    }

    // Persistence

    #[Override]
    public function beforeSave(bool $isNew): bool
    {
        // A bought ad waiting for its artwork has it once an image is chosen. The buyer's upload
        // link comes back with selling; until then an admin attaches the image on the edit screen.
        if ($this->awaitingCreative && $this->type === self::TYPE_IMAGE && $this->assetId) {
            $this->awaitingCreative = false;
        }

        // A bought ad with no start date starts its booking when an admin approves it.
        if ($this->packageId) {
            app(Shop::class)->startOnApproval($this);
        }

        return parent::beforeSave($isNew);
    }

    #[Override]
    public function afterSave(bool $isNew): void
    {
        if (! $this->propagating) {
            // A cap raised past the current totals puts an exhausted campaign back on.
            $this->exhausted = app(Stats::class)->capsReached($this);
            $now = Query::prepareDateForDb(new DateTime);

            $columns = [
                'handle' => $this->handle,
                'type' => $this->type,
                'url' => $this->url,
                'newWindow' => $this->newWindow,
                'rel' => trim($this->rel),
                'assetId' => $this->type === self::TYPE_IMAGE ? $this->assetId : null,
                'altText' => $this->altText,
                'width' => $this->width,
                'height' => $this->height,
                'html' => $this->type === self::TYPE_HTML ? $this->html : null,
                'code' => $this->type === self::TYPE_CODE ? $this->code : null,
                'settings' => json_encode($this->getSettings()),
                'targeting' => json_encode($this->getTargeting()->toConfig()),
                'consent' => $this->consent,
                'weight' => $this->weight,
                'startDate' => $this->startDate ? Query::prepareDateForDb($this->startDate) : null,
                'endDate' => $this->endDate ? Query::prepareDateForDb($this->endDate) : null,
                'maxImpressions' => $this->maxImpressions,
                'maxClicks' => $this->maxClicks,
                'advertiserId' => $this->advertiserId,
                'notes' => $this->notes,
                'packageId' => $this->packageId,
                'orderId' => $this->orderId,
                'lineItemId' => $this->lineItemId,
                'awaitingCreative' => $this->awaitingCreative,
                'exhausted' => $this->exhausted,
                'dateUpdated' => $now,
            ];

            $exists = ! $isNew && DB::table(Tables::ADS)->where('id', $this->id)->exists();

            if ($exists) {
                DB::table(Tables::ADS)->where('id', $this->id)->update($columns);
            } else {
                DB::table(Tables::ADS)->insert($columns + [
                    'id' => (int) $this->id,
                    'dateCreated' => $now,
                    'uid' => (string) Str::uuid(),
                ]);
            }

            if ($this->_groupWeights !== null) {
                app(Ads::class)->saveGroupWeights((int) $this->id, $this->_groupWeights);
            }
        }

        parent::afterSave($isNew);
    }

    /** Parks the handle while the ad is in the trash, so it can be reused. */
    #[Override]
    public function afterDelete(): void
    {
        if ($this->id && ! $this->hardDelete) {
            DB::table(Tables::ADS)->where('id', $this->id)->update(['handle' => $this->handle.'--trashed-'.$this->id]);
        }

        parent::afterDelete();
    }

    #[Override]
    public function afterRestore(): void
    {
        $ads = app(Ads::class);
        $handle = preg_replace('/--trashed-\d+$/', '', $this->handle) ?? $this->handle;

        if ($ads->handleIsTaken($handle, $this->id)) {
            $handle = $ads->uniqueHandle($handle, $this->id);
        }

        $this->handle = $handle;
        DB::table(Tables::ADS)->where('id', $this->id)->update(['handle' => $handle]);

        parent::afterRestore();
    }

    // Control panel

    #[Override]
    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_VIEW_ADS);
    }

    #[Override]
    public function canSave(User $user): bool
    {
        if (! $user->can(Plugin::PERMISSION_MANAGE_ADS)) {
            return false;
        }

        // A brand-new code ad is refused here as well as in validation, so the CP never offers
        // a save that will only fail.
        return $this->type !== self::TYPE_CODE || $this->id || $user->can(Plugin::PERMISSION_CODE_ADS);
    }

    #[Override]
    public function canDelete(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_DELETE_ADS);
    }

    #[Override]
    public function canDuplicate(User $user): bool
    {
        // A duplicate is a new code ad.
        return $user->can(Plugin::PERMISSION_MANAGE_ADS)
            && ($this->type !== self::TYPE_CODE || $user->can(Plugin::PERMISSION_CODE_ADS));
    }

    #[Override]
    public function canCreateDrafts(User $user): bool
    {
        return false;
    }

    #[Override]
    protected function cpEditUrl(): ?string
    {
        return $this->id ? cp_url('addi/ads/'.$this->id) : null;
    }

    #[Override]
    protected function uiLabel(): ?string
    {
        return $this->title ?: ($this->handle ?: t('Untitled ad', category: 'addi'));
    }

    #[Override]
    protected static function defineSources(string $context): array
    {
        $sources = [
            [
                'key' => '*',
                'label' => t('All ads', category: 'addi'),
                'defaultSort' => ['dateCreated', 'desc'],
            ],
            ['heading' => t('Type', category: 'addi')],
        ];

        foreach (self::typeOptions() as $type => $label) {
            $sources[] = [
                'key' => 'type:'.$type,
                'label' => (string) preg_replace('/ \(Pro\)$/', '', $label),
                'criteria' => ['type' => $type],
            ];
        }

        $groups = app(Groups::class)->getAllGroups();

        if ($groups) {
            $sources[] = ['heading' => t('Groups', category: 'addi')];

            foreach ($groups as $group) {
                $sources[] = [
                    'key' => 'group:'.$group->uid,
                    'label' => t($group->name, category: 'site'),
                    'criteria' => ['group' => $group->uid],
                ];
            }
        }

        return $sources;
    }

    #[Override]
    protected static function defineActions(string $source): array
    {
        return [
            SetStatus::class,
            [
                'type' => Delete::class,
                'confirmationMessage' => t('Are you sure you want to delete the selected ads?', category: 'addi'),
                'successMessage' => t('Ads deleted.', category: 'addi'),
            ],
            [
                'type' => Restore::class,
                'successMessage' => t('Ads restored.', category: 'addi'),
                'partialSuccessMessage' => t('Some ads restored.', category: 'addi'),
                'failMessage' => t('Ads not restored.', category: 'addi'),
            ],
        ];
    }

    #[Override]
    protected static function defineTableAttributes(): array
    {
        return [
            'handle' => ['label' => t('Handle', category: 'addi')],
            'adType' => ['label' => t('Type', category: 'addi')],
            'schedule' => ['label' => t('Schedule', category: 'addi')],
            'targetingSummary' => ['label' => t('Targeting', category: 'addi')],
            'impressions' => ['label' => t('Impressions', category: 'addi')],
            'clicks' => ['label' => t('Clicks', category: 'addi')],
            'ctr' => ['label' => t('CTR', category: 'addi')],
            'caps' => ['label' => t('Booked', category: 'addi')],
            'consentLabel' => ['label' => t('Consent', category: 'addi')],
            'orderRef' => ['label' => t('Order', category: 'addi')],
            'dateCreated' => ['label' => t('Date Created')],
            'dateUpdated' => ['label' => t('Date Updated')],
        ];
    }

    #[Override]
    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['status', 'handle', 'adType', 'schedule', 'impressions', 'clicks', 'ctr'];
    }

    #[Override]
    protected static function defineSortOptions(): array
    {
        return [
            'title' => t('Title'),
            'handle' => t('Handle', category: 'addi'),
            [
                'label' => t('Impressions', category: 'addi'),
                'orderBy' => 'addi_ads.totalImpressions',
                'attribute' => 'impressions',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Clicks', category: 'addi'),
                'orderBy' => 'addi_ads.totalClicks',
                'attribute' => 'clicks',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Start date', category: 'addi'),
                'orderBy' => 'addi_ads.startDate',
                'attribute' => 'startDate',
            ],
            [
                'label' => t('End date', category: 'addi'),
                'orderBy' => 'addi_ads.endDate',
                'attribute' => 'endDate',
            ],
            [
                'label' => t('Date Created'),
                'orderBy' => 'dateCreated',
                'defaultDir' => 'desc',
            ],
            [
                'label' => t('Date Updated'),
                'orderBy' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
        ];
    }

    #[Override]
    protected static function defineSearchableAttributes(): array
    {
        return ['handle', 'url', 'notes'];
    }

    #[Override]
    protected function attributeHtml(string $attribute): string|Stringable
    {
        $formatter = I18N::getFormatter();

        return match ($attribute) {
            'handle' => Html::tag('code', e($this->handle)),
            'adType' => e($this->typeLabel()),
            'schedule' => e($this->getScheduleSummary()),
            'targetingSummary' => e($this->getTargeting()->summary()),
            'impressions' => e($formatter->asDecimal($this->totalImpressions, 0)),
            'clicks' => e($formatter->asDecimal($this->totalClicks, 0)),
            'ctr' => e($this->getCtrLabel()),
            'caps' => e($this->getCapsSummary()),
            'consentLabel' => e($this->consent === '' ? t('Not needed', category: 'addi') : $this->consent),
            'orderRef' => $this->orderId ? e('#'.$this->orderId.($this->awaitingCreative ? ' · '.t('awaiting creative', category: 'addi') : '')) : '',
            default => parent::attributeHtml($attribute),
        };
    }

    public function getCtrLabel(): string
    {
        if ($this->totalImpressions === 0) {
            return '—';
        }

        return number_format(round($this->totalClicks / $this->totalImpressions * 100, 2), 2).'%';
    }

    public function getScheduleSummary(): string
    {
        $date = static fn (DateTimeInterface $d): string => I18N::getFormatter()->asDate($d, 'short');

        if ($this->startDate && $this->endDate) {
            return $date($this->startDate).' – '.$date($this->endDate);
        }

        if ($this->startDate) {
            return t('From {date}', ['date' => $date($this->startDate)], category: 'addi');
        }

        if ($this->endDate) {
            return t('Until {date}', ['date' => $date($this->endDate)], category: 'addi');
        }

        return t('Always', category: 'addi');
    }

    public function getCapsSummary(): string
    {
        $parts = [];

        if ($this->maxImpressions) {
            $parts[] = t('{n} / {max} impressions', ['n' => $this->totalImpressions, 'max' => $this->maxImpressions], category: 'addi');
        }

        if ($this->maxClicks) {
            $parts[] = t('{n} / {max} clicks', ['n' => $this->totalClicks, 'max' => $this->maxClicks], category: 'addi');
        }

        return $parts ? implode(' · ', $parts) : '—';
    }
}
