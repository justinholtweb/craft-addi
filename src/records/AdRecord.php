<?php

declare(strict_types=1);

namespace justinholtweb\addi\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $handle
 * @property string $type
 * @property string|null $url
 * @property bool $newWindow
 * @property string $rel
 * @property int|null $assetId
 * @property string|null $altText
 * @property int|null $width
 * @property int|null $height
 * @property string|null $html
 * @property string|null $code
 * @property string|null $settings
 * @property string|null $targeting
 * @property string $consent
 * @property int $weight
 * @property string|null $startDate
 * @property string|null $endDate
 * @property int|null $maxImpressions
 * @property int|null $maxClicks
 * @property bool $exhausted
 * @property int|null $advertiserId
 * @property string|null $notes
 * @property int|null $packageId
 * @property int|null $orderId
 * @property int|null $lineItemId
 * @property bool $awaitingCreative
 * @property string|null $approvedAt
 */
class AdRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::ADS;
    }
}
