<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Advertiser;
use justinholtweb\addi\records\Table;

/**
 * Advertisers (Pro): who bought an ad, and the link to their report.
 */
class Advertisers extends Component
{
    /** @return Advertiser[] */
    public function getAllAdvertisers(): array
    {
        return array_map(fn(array $row) => new Advertiser($row), (new Query())
            ->from(Table::ADVERTISERS)
            ->orderBy(['name' => SORT_ASC])
            ->all());
    }

    public function getAdvertiserByEmail(string $email): ?Advertiser
    {
        $row = (new Query())->from(Table::ADVERTISERS)->where(['email' => $email])->orderBy(['id' => SORT_ASC])->one();

        return $row ? new Advertiser($row) : null;
    }

    public function getAdvertiserById(int $id): ?Advertiser
    {
        $row = (new Query())->from(Table::ADVERTISERS)->where(['id' => $id])->one();

        return $row ? new Advertiser($row) : null;
    }

    public function saveAdvertiser(Advertiser $advertiser, bool $runValidation = true): bool
    {
        if ($runValidation && !$advertiser->validate()) {
            return false;
        }

        $columns = [
            'name' => $advertiser->name,
            'email' => $advertiser->email ?: null,
            'notes' => $advertiser->notes ?: null,
            'reportFrequency' => $advertiser->reportFrequency,
        ];

        if ($advertiser->id) {
            Db::update(Table::ADVERTISERS, $columns, ['id' => $advertiser->id]);
        } else {
            $advertiser->reportKey = $this->newKey();
            $columns['reportKey'] = $advertiser->reportKey;
            Db::insert(Table::ADVERTISERS, $columns);
            $advertiser->id = (int)Craft::$app->getDb()->getLastInsertID(Table::ADVERTISERS);
        }

        return true;
    }

    public function deleteAdvertiserById(int $id): bool
    {
        // Ads keep running; their advertiserId is set null by the foreign key.
        return Db::delete(Table::ADVERTISERS, ['id' => $id]) > 0;
    }

    /** Revokes every report link handed out so far. */
    public function rotateKey(Advertiser $advertiser): void
    {
        $advertiser->reportKey = $this->newKey();
        Db::update(Table::ADVERTISERS, ['reportKey' => $advertiser->reportKey], ['id' => $advertiser->id]);
    }

    /**
     * A link the advertiser can open without an account.
     *
     * Signed over the id *and* the current key, so rotating the key kills it. Uses the `report`
     * token kind, which no other endpoint accepts.
     */
    public function reportUrl(Advertiser $advertiser): string
    {
        return UrlHelper::actionUrl('addi/report/view', [
            Tokens::PARAM => \justinholtweb\addi\Plugin::getInstance()->tokens->report((int)$advertiser->id, $advertiser->reportKey),
        ]);
    }

    /** The advertiser a report token names, if the token is valid and the key still current. */
    public function advertiserForReportToken(string $token): ?Advertiser
    {
        $claim = \justinholtweb\addi\Plugin::getInstance()->tokens->verifyReport($token);

        if ($claim === null) {
            return null;
        }

        $advertiser = $this->getAdvertiserById($claim['advertiserId']);

        if ($advertiser === null || !hash_equals($advertiser->reportKey, $claim['reportKey'])) {
            return null;
        }

        return $advertiser;
    }

    /** @return int[] */
    public function adIds(Advertiser $advertiser): array
    {
        return array_map('intval', Ad::find()->advertiserId($advertiser->id)->status(null)->ids());
    }

    private function newKey(): string
    {
        return strtolower(StringHelper::randomString(32));
    }
}
