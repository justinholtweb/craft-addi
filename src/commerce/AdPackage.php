<?php

declare(strict_types=1);

namespace justinholtweb\addi\commerce;

use Craft;
use craft\commerce\base\Purchasable;
use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\Plugin;
use justinholtweb\addi\records\Table;
use yii\validators\Validator;

/**
 * An ad package (Pro + Commerce): booked inventory sold through checkout.
 *
 * A package is what a buyer adds to the cart — "10,000 impressions in the sidebar group, for 30
 * days". It is a Commerce purchasable, so price, tax, discounts, stores and the order itself are
 * Commerce's. What Addi adds is the fulfilment: when the order completes, each line becomes a
 * booked image ad for the buyer (as an advertiser), disabled and waiting for its creative, which
 * the buyer uploads through a private link. See {@see \justinholtweb\addi\services\Shop}.
 *
 * This class only loads when Commerce is installed; nothing else in Addi names a Commerce class
 * outside `Shop`'s guarded methods.
 *
 * Line item options a cart form may send:
 * - `addiUrl` — where the ad links to (required, http or https, {@see Ad::isSafeUrl()}).
 * - `addiStart` — `Y-m-d`, today or later. Blank starts when the creative is approved.
 * - `addiName` — a name for the campaign.
 */
class AdPackage extends Purchasable
{
    public ?string $groupUid = null;
    public int $groupWeight = 10;
    public ?int $maxImpressions = null;
    public ?int $maxClicks = null;
    public ?int $durationDays = 30;
    public ?int $creativeWidth = null;
    public ?int $creativeHeight = null;

    /** Start serving as soon as the creative arrives, without an admin approving it first. */
    public bool $autoApprove = false;

    public static function displayName(): string
    {
        return Craft::t('addi', 'Ad package');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('addi', 'Ad packages');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('addi', 'ad package');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('addi', 'ad packages');
    }

    public static function refHandle(): ?string
    {
        return 'addiPackage';
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function hasInventory(): bool
    {
        return false;
    }

    public static function find(): AdPackageQuery
    {
        return new AdPackageQuery(static::class);
    }

    protected static function defineSources(?string $context = null): array
    {
        return [
            ['key' => '*', 'label' => Craft::t('addi', 'All packages'), 'defaultSort' => ['title', 'asc']],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('app', 'Title')],
            'sku' => ['label' => Craft::t('commerce', 'SKU')],
            'price' => ['label' => Craft::t('commerce', 'Price')],
            'booking' => ['label' => Craft::t('addi', 'Booking')],
            'group' => ['label' => Craft::t('addi', 'Group')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['sku', 'price', 'booking', 'group'];
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'booking' => \craft\helpers\Html::encode($this->getBookingSummary()),
            'group' => \craft\helpers\Html::encode((string)Plugin::getInstance()->groups->getGroupByUid($this->groupUid)?->name),
            default => parent::attributeHtml($attribute),
        };
    }

    public function getBookingSummary(): string
    {
        $parts = [];
        $formatter = Craft::$app->getFormatter();

        if ($this->maxImpressions) {
            $parts[] = Craft::t('addi', '{n} impressions', ['n' => $formatter->asDecimal($this->maxImpressions, 0)]);
        }

        if ($this->maxClicks) {
            $parts[] = Craft::t('addi', '{n} clicks', ['n' => $formatter->asDecimal($this->maxClicks, 0)]);
        }

        if ($this->durationDays) {
            $parts[] = Craft::t('addi', '{n} days', ['n' => $this->durationDays]);
        }

        return $parts ? implode(' · ', $parts) : Craft::t('addi', 'Open-ended');
    }

    public function getCreativeSizeLabel(): ?string
    {
        return $this->creativeWidth && $this->creativeHeight ? $this->creativeWidth . '×' . $this->creativeHeight : null;
    }

    public function getDescription(): string
    {
        return (string)$this->title;
    }

    public function getCpEditUrl(): ?string
    {
        return $this->id ? UrlHelper::cpUrl('addi/packages/' . $this->id) : null;
    }

    public function getUrl(): ?string
    {
        return null;
    }

    public function canView(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_ADVERTISERS);
    }

    public function canSave(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_ADVERTISERS);
    }

    public function canDelete(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_MANAGE_ADVERTISERS);
    }

    /**
     * Never in a cart unless Addi can fulfil it: on Lite (or with the shop otherwise off) a sale
     * would take the money and book nothing.
     */
    public function getIsAvailable(): bool
    {
        return Plugin::getInstance()->shop->isActive() && parent::getIsAvailable();
    }

    public function hasFreeShipping(): bool
    {
        return true;
    }

    public function getIsShippable(): bool
    {
        return false;
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['title'], 'required'];
        $rules[] = [['groupUid'], 'required', 'message' => Craft::t('addi', 'Choose the group bought ads join.')];
        $rules[] = [['groupUid'], 'validateGroup'];
        $rules[] = [['groupWeight'], 'integer', 'min' => 1, 'max' => 1000];
        $rules[] = [['maxImpressions', 'maxClicks', 'durationDays'], 'integer', 'min' => 1];
        $rules[] = [['creativeWidth', 'creativeHeight'], 'integer', 'min' => 1, 'max' => 10000];
        $rules[] = [['autoApprove'], 'boolean'];

        return $rules;
    }

    public function validateGroup(): void
    {
        if ($this->groupUid !== null && Plugin::getInstance()->groups->getGroupByUid($this->groupUid) === null) {
            $this->addError('groupUid', Craft::t('addi', 'That group does not exist.'));
        }
    }

    /**
     * What a cart form must get right before the package goes in the cart: a link that is safe to
     * serve, and a start date that is not in the past.
     */
    public function getLineItemRules(LineItem $lineItem): array
    {
        return [
            [
                'purchasableId',
                function($attribute, $params, Validator $validator) use ($lineItem) {
                    foreach (self::lineItemErrors($lineItem->getOptions()) as $error) {
                        $validator->addError($lineItem, $attribute, $error);
                    }
                },
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return string[]
     */
    public static function lineItemErrors(array $options): array
    {
        $errors = [];
        $url = trim((string)($options['addiUrl'] ?? ''));

        if ($url === '' || !preg_match('#^https?://#i', $url) || !Ad::isSafeUrl($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            $errors[] = Craft::t('addi', 'Enter the web address the ad should link to, starting with https://.');
        }

        $start = trim((string)($options['addiStart'] ?? ''));

        if ($start !== '') {
            $date = \DateTime::createFromFormat('!Y-m-d', $start);

            if ($date === false || $date->format('Y-m-d') !== $start) {
                $errors[] = Craft::t('addi', 'Use a start date like 2027-01-31.');
            } elseif ($start < Plugin::getInstance()->stats->today()) {
                $errors[] = Craft::t('addi', 'The start date cannot be in the past.');
            }
        }

        if (mb_strlen((string)($options['addiName'] ?? '')) > 200) {
            $errors[] = Craft::t('addi', 'The campaign name is too long.');
        }

        return $errors;
    }

    public function afterOrderComplete(Order $order, LineItem $lineItem): void
    {
        parent::afterOrderComplete($order, $lineItem);
        Plugin::getInstance()->shop->fulfil($order, $lineItem, $this);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $columns = [
                'groupUid' => $this->groupUid,
                'groupWeight' => $this->groupWeight,
                'maxImpressions' => $this->maxImpressions,
                'maxClicks' => $this->maxClicks,
                'durationDays' => $this->durationDays,
                'creativeWidth' => $this->creativeWidth,
                'creativeHeight' => $this->creativeHeight,
                'autoApprove' => $this->autoApprove,
            ];

            $exists = (new Query())->from(Table::PACKAGES)->where(['id' => $this->id])->exists();

            if ($exists) {
                Db::update(Table::PACKAGES, $columns, ['id' => $this->id]);
            } else {
                Db::insert(Table::PACKAGES, $columns + ['id' => $this->id]);
            }
        }

        parent::afterSave($isNew);
    }
}
