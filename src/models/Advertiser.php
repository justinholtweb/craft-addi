<?php

declare(strict_types=1);

namespace justinholtweb\addi\models;

use Craft;
use craft\base\Model;
use DateTime;

/**
 * Who bought an ad (Pro).
 *
 * Content, not configuration — advertisers come and go with sales, not deployments — so a table,
 * not project config. `reportKey` is mixed into the signed link to their public report; rotating
 * it revokes every link handed out so far.
 */
class Advertiser extends Model
{
    public ?int $id = null;
    public string $name = '';
    public string $email = '';
    public string $notes = '';
    public string $reportKey = '';

    /** Pro: `never`, `weekly` or `monthly`. */
    public string $reportFrequency = 'never';

    /** The last day an emailed report covered (`Y-m-d`). */
    public ?string $lastReportedThrough = null;
    public ?DateTime $dateCreated = null;
    public ?DateTime $dateUpdated = null;
    public ?string $uid = null;

    protected function defineRules(): array
    {
        return [
            [['name'], 'required'],
            [['name'], 'string', 'max' => 255],
            [['email'], 'email'],
            [['notes'], 'string', 'max' => 65535],
            [['reportFrequency'], 'in', 'range' => \justinholtweb\addi\services\Reports::FREQUENCIES],
            [['email'], 'required', 'when' => fn() => $this->reportFrequency !== 'never',
                'message' => Craft::t('addi', 'Emailed reports need an email address.'), ],
        ];
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        if (isset($values['lastReportedThrough'])) {
            $values['lastReportedThrough'] = substr((string)$values['lastReportedThrough'], 0, 10);
        }

        parent::setAttributes($values, $safeOnly);
    }

    public function datetimeAttributes(): array
    {
        return ['dateCreated', 'dateUpdated'];
    }

    public function getCpEditUrl(): string
    {
        return \craft\helpers\UrlHelper::cpUrl('addi/advertisers/' . $this->id);
    }

    public function __toString(): string
    {
        return $this->name !== '' ? $this->name : Craft::t('addi', 'Advertiser');
    }
}
