<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use CraftCms\Cms\Validation\Rules\HandleRule;
use Illuminate\Validation\Rule;
use JustinHoltWeb\Addi\Services\Groups;
use Override;

use function CraftCms\Cms\t;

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
    public const string MODE_RANDOM = 'random';

    /** The first eligible ad in the group's order. A fallback chain. */
    public const string MODE_ORDERED = 'ordered';

    /** Pro. Several ads in one slot, one at a time, on a timer. */
    public const string MODE_SLIDER = 'slider';

    /** Pro. Several ads side by side. */
    public const string MODE_GRID = 'grid';

    /** Pro. Weighted random, reported as a test with a winner. */
    public const string MODE_SPLIT = 'split';

    public const array MODES = [self::MODE_RANDOM, self::MODE_ORDERED, self::MODE_SLIDER, self::MODE_GRID, self::MODE_SPLIT];

    public const array PRO_MODES = [self::MODE_SLIDER, self::MODE_GRID, self::MODE_SPLIT];

    public ?string $uid = null;

    public string $name = '';

    public string $handle = '';

    public string $mode = self::MODE_RANDOM;

    /** How many ads a grid or slider shows. */
    public int $count = 3;

    /** Seconds between slides. */
    public int $interval = 8;

    #[Override]
    public function getRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'handle' => ['required', 'string', 'max:255', 'regex:/^[a-zA-Z][a-zA-Z0-9_]*$/', new HandleRule],
            'mode' => [Rule::in(self::MODES)],
            'count' => ['integer', 'min:1', 'max:24'],
            'interval' => ['integer', 'min:2', 'max:600'],
        ];
    }

    #[Override]
    public function attributeLabels(): array
    {
        return [
            'name' => t('Name', category: 'addi'),
            'handle' => t('Handle', category: 'addi'),
        ];
    }

    #[Override]
    protected function checks(): void
    {
        $existing = app(Groups::class)->getGroupByHandle($this->handle);

        if ($this->handle !== '' && $existing !== null && $existing->uid !== $this->uid) {
            $this->addError('handle', t('“{handle}” is already in use.', ['handle' => $this->handle], category: 'addi'));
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
        if (! $isPro && in_array($this->mode, self::PRO_MODES, true)) {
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
            self::MODE_RANDOM => t('Weighted random', category: 'addi'),
            self::MODE_ORDERED => t('Ordered (first eligible)', category: 'addi'),
            self::MODE_SLIDER => t('Slider (Pro)', category: 'addi'),
            self::MODE_GRID => t('Grid (Pro)', category: 'addi'),
            self::MODE_SPLIT => t('Split test (Pro)', category: 'addi'),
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
