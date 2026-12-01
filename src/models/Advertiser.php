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
        ];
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
