<?php

declare(strict_types=1);

namespace justinholtweb\addi\models;

use Craft;
use craft\base\Model;
use craft\validators\HandleValidator;
use justinholtweb\addi\Plugin;

/**
 * Where on the page a group (or one ad) goes.
 *
 * Project config (`addi.placements.<uid>`). A placement points at a group or at an ad. Pointing at
 * an ad stores the ad's *element uid*, which only exists in the environment it was created in —
 * so the recommended shape is placement → group → ads, and the CP says so when an ad is missing.
 */
class Placement extends Model
{
    /** Rendered wherever a template calls `craft.addi.placement(handle)`. */
    public const TYPE_MANUAL = 'manual';
    public const TYPE_BEFORE_CONTENT = 'beforeContent';
    public const TYPE_AFTER_CONTENT = 'afterContent';
    public const TYPE_AFTER_PARAGRAPH = 'afterParagraph';
    /** Code ads in `<head>`: Auto Ads, a GAM bootstrap. Not counted. */
    public const TYPE_HEAD_CODE = 'headCode';
    /** Code ads before `</body>`. Not counted. */
    public const TYPE_BODY_END_CODE = 'bodyEndCode';
    /** Pro. Pinned to an edge of the viewport. */
    public const TYPE_STICKY = 'sticky';
    /** Pro. A dialog over the page, opened by a trigger. */
    public const TYPE_POPUP = 'popup';
    /** Pro. A panel that slides in at a corner, opened by a trigger. */
    public const TYPE_LAYER = 'layer';
    /** Pro. A folded page corner that opens into the ad. */
    public const TYPE_PEEL = 'peel';

    public const TYPES = [
        self::TYPE_MANUAL,
        self::TYPE_BEFORE_CONTENT,
        self::TYPE_AFTER_CONTENT,
        self::TYPE_AFTER_PARAGRAPH,
        self::TYPE_HEAD_CODE,
        self::TYPE_BODY_END_CODE,
        self::TYPE_STICKY,
        self::TYPE_POPUP,
        self::TYPE_LAYER,
        self::TYPE_PEEL,
    ];

    /** Types drawn over the page rather than in its flow. */
    public const OVERLAY_TYPES = [self::TYPE_POPUP, self::TYPE_LAYER, self::TYPE_PEEL];

    /** Types spliced before `</body>`. */
    public const BODY_END_TYPES = [self::TYPE_STICKY, self::TYPE_POPUP, self::TYPE_LAYER, self::TYPE_PEEL];

    /** Types that splice into the content container. */
    public const CONTENT_TYPES = [self::TYPE_BEFORE_CONTENT, self::TYPE_AFTER_CONTENT, self::TYPE_AFTER_PARAGRAPH];

    /** Types the injector handles at all. */
    public const AUTOMATIC_TYPES = [
        self::TYPE_BEFORE_CONTENT,
        self::TYPE_AFTER_CONTENT,
        self::TYPE_AFTER_PARAGRAPH,
        self::TYPE_HEAD_CODE,
        self::TYPE_BODY_END_CODE,
        self::TYPE_STICKY,
        self::TYPE_POPUP,
        self::TYPE_LAYER,
        self::TYPE_PEEL,
    ];

    public const ITEM_GROUP = 'group';
    public const ITEM_AD = 'ad';

    public const STICKY_POSITIONS = ['bottom', 'top', 'bottom-left', 'bottom-right'];
    public const LAYER_POSITIONS = ['bottom-right', 'bottom-left', 'bottom'];
    public const PEEL_CORNERS = ['top-right', 'top-left'];

    public const TRIGGER_LOAD = 'load';
    public const TRIGGER_DELAY = 'delay';
    public const TRIGGER_SCROLL = 'scroll';
    public const TRIGGER_EXIT = 'exit';
    public const TRIGGERS = [self::TRIGGER_LOAD, self::TRIGGER_DELAY, self::TRIGGER_SCROLL, self::TRIGGER_EXIT];

    /** Google's floor for refreshing a slot, and Addi's. */
    public const MIN_REFRESH_SECONDS = 30;

    public ?string $uid = null;
    public string $name = '';
    public string $handle = '';
    public string $type = self::TYPE_MANUAL;
    public bool $enabled = true;

    public string $itemType = self::ITEM_GROUP;
    public ?string $itemUid = null;

    /** Pro. Shown instead when an ad blocker removed the item. */
    public string $fallbackType = self::ITEM_GROUP;
    public ?string $fallbackUid = null;

    /** For content placements; blank uses the site-wide setting. */
    public string $selector = '';

    /** For `afterParagraph`: after which paragraph. */
    public int $paragraph = 3;

    /** For `afterParagraph`: skip articles shorter than this. 0 = no minimum. */
    public int $minParagraphs = 0;

    /** For `afterParagraph`: when the article is too short, put it at the end instead. */
    public bool $fallbackToEnd = false;

    public string $stickyPosition = 'bottom';
    public bool $closeable = true;

    /** Popups and layers: what opens them. */
    public string $trigger = self::TRIGGER_DELAY;

    /** For the delay trigger, in seconds. */
    public int $triggerDelay = 5;

    /** For the scroll trigger: how far down the page, in percent. */
    public int $triggerScroll = 50;

    public string $layerPosition = 'bottom-right';
    public string $peelCorner = 'top-right';

    /** Popups, layers and peels: at most once per visitor per this many hours. 0 = every page view. */
    public int $overlayHours = 24;

    /** Pro. Re-rotate the slot this often while it is in view. 0 = never. */
    public int $refreshSeconds = 0;

    /** Pro. Stop refreshing after this many refreshes on one page view. 0 = no limit. */
    public int $refreshMax = 0;

    /** Overrides the site-wide ad label for this slot. `null` inherits, `''` hides. */
    public ?string $label = null;

    public string $cssClass = '';

    private ?Targeting $_targeting = null;

    public function getTargeting(): Targeting
    {
        return $this->_targeting ??= new Targeting();
    }

    public function setTargeting(Targeting|array|null $targeting): void
    {
        $this->_targeting = $targeting instanceof Targeting ? $targeting : Targeting::fromArray($targeting);
    }

    public function attributes(): array
    {
        return array_merge(parent::attributes(), ['targeting']);
    }

    protected function defineRules(): array
    {
        return [
            [['name', 'handle', 'type', 'itemType'], 'required'],
            [['name', 'handle'], 'string', 'max' => 255],
            [['handle'], HandleValidator::class],
            [['handle'], 'validateHandleIsFree'],
            [['type'], 'in', 'range' => self::TYPES],
            [['itemType', 'fallbackType'], 'in', 'range' => [self::ITEM_GROUP, self::ITEM_AD]],
            [['itemUid'], 'required', 'message' => Craft::t('addi', 'Choose what this placement shows.')],
            [['paragraph'], 'integer', 'min' => 1, 'max' => 200],
            [['minParagraphs'], 'integer', 'min' => 0, 'max' => 500],
            [['stickyPosition'], 'in', 'range' => self::STICKY_POSITIONS],
            [['layerPosition'], 'in', 'range' => self::LAYER_POSITIONS],
            [['peelCorner'], 'in', 'range' => self::PEEL_CORNERS],
            [['trigger'], 'in', 'range' => self::TRIGGERS],
            [['triggerDelay'], 'integer', 'min' => 0, 'max' => 600],
            [['triggerScroll'], 'integer', 'min' => 1, 'max' => 100],
            [['overlayHours'], 'integer', 'min' => 0, 'max' => 24 * 365],
            [['refreshSeconds'], 'validateRefresh'],
            [['refreshMax'], 'integer', 'min' => 0, 'max' => 1000],
            [['selector'], 'match', 'pattern' => '/^$|^[a-zA-Z][a-zA-Z0-9-]*(\.[a-zA-Z_][\w-]*)?$|^[#.][a-zA-Z_][\w-]*$|^\[[a-zA-Z_][\w-]*\]$/',
                'message' => Craft::t('addi', 'Use a tag (main), an id (#content), a class (.article-body), tag.class, or an attribute ([data-content]).'), ],
            [['cssClass'], 'match', 'pattern' => '/^[\w\- ]*$/'],
            [['label'], 'string', 'max' => 100],
            [['targeting'], 'validateTargeting'],
        ];
    }

    public function validateHandleIsFree(): void
    {
        $existing = Plugin::getInstance()->placements->getPlacementByHandle($this->handle);

        if ($existing !== null && $existing->uid !== $this->uid) {
            $this->addError('handle', Craft::t('addi', '“{handle}” is already in use.', ['handle' => $this->handle]));
        }
    }

    public function validateRefresh(): void
    {
        if ($this->refreshSeconds !== 0 && $this->refreshSeconds < self::MIN_REFRESH_SECONDS) {
            $this->addError('refreshSeconds', Craft::t('addi', 'Refresh no more often than every {n} seconds, or set 0 to turn it off.', ['n' => self::MIN_REFRESH_SECONDS]));
        }

        if ($this->refreshSeconds > 3600) {
            $this->addError('refreshSeconds', Craft::t('addi', 'Refresh at least once an hour, or set 0 to turn it off.'));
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

    public function isAutomatic(): bool
    {
        return in_array($this->type, self::AUTOMATIC_TYPES, true);
    }

    public function isContent(): bool
    {
        return in_array($this->type, self::CONTENT_TYPES, true);
    }

    public function isOverlay(): bool
    {
        return in_array($this->type, self::OVERLAY_TYPES, true);
    }

    /** Spliced before `</body>` rather than into the content. */
    public function isBodyEnd(): bool
    {
        return in_array($this->type, self::BODY_END_TYPES, true);
    }

    /** Whether this placement needs Pro to be what its author meant. */
    public function usesPro(): bool
    {
        return $this->type === self::TYPE_STICKY
            || $this->isOverlay()
            || $this->getTargeting()->usesProConditions();
    }

    public function isCode(): bool
    {
        return $this->type === self::TYPE_HEAD_CODE || $this->type === self::TYPE_BODY_END_CODE;
    }

    public function typeLabel(): string
    {
        return self::typeOptions()[$this->type] ?? $this->type;
    }

    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return [
            self::TYPE_MANUAL => Craft::t('addi', 'Manual (template tag)'),
            self::TYPE_BEFORE_CONTENT => Craft::t('addi', 'Before content'),
            self::TYPE_AFTER_CONTENT => Craft::t('addi', 'After content'),
            self::TYPE_AFTER_PARAGRAPH => Craft::t('addi', 'After paragraph'),
            self::TYPE_HEAD_CODE => Craft::t('addi', 'Head code'),
            self::TYPE_BODY_END_CODE => Craft::t('addi', 'Body-end code'),
            self::TYPE_STICKY => Craft::t('addi', 'Sticky (Pro)'),
            self::TYPE_POPUP => Craft::t('addi', 'Popup (Pro)'),
            self::TYPE_LAYER => Craft::t('addi', 'Slide-in layer (Pro)'),
            self::TYPE_PEEL => Craft::t('addi', 'Page peel (Pro)'),
        ];
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'type' => $this->type,
            'enabled' => $this->enabled,
            'itemType' => $this->itemType,
            'itemUid' => $this->itemUid,
            'fallbackType' => $this->fallbackType,
            'fallbackUid' => $this->fallbackUid,
            'selector' => $this->selector,
            'paragraph' => $this->paragraph,
            'minParagraphs' => $this->minParagraphs,
            'fallbackToEnd' => $this->fallbackToEnd,
            'stickyPosition' => $this->stickyPosition,
            'closeable' => $this->closeable,
            'trigger' => $this->trigger,
            'triggerDelay' => $this->triggerDelay,
            'triggerScroll' => $this->triggerScroll,
            'layerPosition' => $this->layerPosition,
            'peelCorner' => $this->peelCorner,
            'overlayHours' => $this->overlayHours,
            'refreshSeconds' => $this->refreshSeconds,
            'refreshMax' => $this->refreshMax,
            'label' => $this->label,
            'cssClass' => $this->cssClass,
            'targeting' => $this->getTargeting()->toArray(),
        ];
    }
}
