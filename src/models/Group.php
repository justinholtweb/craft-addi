<?php

declare(strict_types=1);

namespace justinholtweb\addi\models;

use Craft;
use craft\base\Model;
use craft\validators\HandleValidator;
use justinholtweb\addi\Plugin;

/**
 * A group of ads and how it chooses among them.
 *
 * Lives in project config (`addi.groups.<uid>`): how a slot rotates is deployment, the same on
 * staging and production. *Which* ads belong to it is content and lives in `addi_group_ads`,
 * keyed on this uid.
 */
class Group extends Model
{
    /** Weighted random: each ad's chance is its weight over the total. */
    public const MODE_RANDOM = 'random';
    /** The first eligible ad in the group's order. A fallback chain. */
    public const MODE_ORDERED = 'ordered';
    /** Pro. Several ads in one slot, one at a time, on a timer. */
    public const MODE_SLIDER = 'slider';
    /** Pro. Several ads side by side. */
    public const MODE_GRID = 'grid';
    /** Pro. Weighted random, reported as a test with a winner. */
    public const MODE_SPLIT = 'split';

    public const MODES = [self::MODE_RANDOM, self::MODE_ORDERED, self::MODE_SLIDER, self::MODE_GRID, self::MODE_SPLIT];
    public const PRO_MODES = [self::MODE_SLIDER, self::MODE_GRID, self::MODE_SPLIT];

    public ?string $uid = null;
    public string $name = '';
    public string $handle = '';
    public string $mode = self::MODE_RANDOM;

    /** How many ads a grid or slider shows. */
    public int $count = 3;

    /** Seconds between slides. */
    public int $interval = 8;

    protected function defineRules(): array
    {
        return [
            [['name', 'handle'], 'required'],
            [['name', 'handle'], 'string', 'max' => 255],
            [['handle'], HandleValidator::class],
            [['handle'], 'validateHandleIsFree'],
            [['mode'], 'in', 'range' => self::MODES],
            [['count'], 'integer', 'min' => 1, 'max' => 24],
            [['interval'], 'integer', 'min' => 2, 'max' => 600],
        ];
    }

    public function validateHandleIsFree(): void
    {
        $existing = Plugin::getInstance()->groups->getGroupByHandle($this->handle);

        if ($existing !== null && $existing->uid !== $this->uid) {
            $this->addError('handle', Craft::t('addi', '“{handle}” is already in use.', ['handle' => $this->handle]));
        }
    }

    /**
     * The mode this edition will actually run.
     *
     * A downgrade never breaks a slot: slider, grid and split groups rotate as weighted random,
     * which shows one ad where several were meant to — harmless, unlike a targeting rule ignored.
     */
    public function effectiveMode(bool $isPro): string
    {
        if (!$isPro && in_array($this->mode, self::PRO_MODES, true)) {
            return self::MODE_RANDOM;
        }

        return $this->mode;
    }

    public function modeLabel(): string
    {
        return self::modeOptions()[$this->mode] ?? $this->mode;
    }

    /** @return array<string, string> */
    public static function modeOptions(): array
    {
        return [
            self::MODE_RANDOM => Craft::t('addi', 'Weighted random'),
            self::MODE_ORDERED => Craft::t('addi', 'Ordered (first eligible)'),
            self::MODE_SLIDER => Craft::t('addi', 'Slider (Pro)'),
            self::MODE_GRID => Craft::t('addi', 'Grid (Pro)'),
            self::MODE_SPLIT => Craft::t('addi', 'Split test (Pro)'),
        ];
    }

    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        return [
            'name' => $this->name,
            'handle' => $this->handle,
            'mode' => $this->mode,
            'count' => $this->count,
            'interval' => $this->interval,
        ];
    }
}
