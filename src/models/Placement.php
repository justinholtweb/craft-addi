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

    public const TYPES = [
        self::TYPE_MANUAL,
        self::TYPE_BEFORE_CONTENT,
        self::TYPE_AFTER_CONTENT,
        self::TYPE_AFTER_PARAGRAPH,
        self::TYPE_HEAD_CODE,
        self::TYPE_BODY_END_CODE,
        self::TYPE_STICKY,
    ];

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
    ];

    public const ITEM_GROUP = 'group';
    public const ITEM_AD = 'ad';

    public const STICKY_POSITIONS = ['bottom', 'top', 'bottom-left', 'bottom-right'];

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
            'label' => $this->label,
            'cssClass' => $this->cssClass,
            'targeting' => $this->getTargeting()->toArray(),
        ];
    }
}
