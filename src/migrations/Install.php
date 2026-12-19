<?php

declare(strict_types=1);

namespace justinholtweb\addi\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use justinholtweb\addi\records\Table;

/**
 * Addi's schema.
 *
 * Counters live in day buckets (`addi_stats`), never a row per hit: a hit log grows without bound
 * on exactly the sites that need it most, holds addresses nobody should be keeping, and answers
 * no question a daily bucket does not.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(Table::ADVERTISERS, [
            'id' => $this->primaryKey(),
            'name' => $this->string()->notNull(),
            'email' => $this->string(),
            'notes' => $this->text(),
            'reportKey' => $this->char(32)->notNull(),
            'reportFrequency' => $this->string(16)->notNull()->defaultValue('never'),
            'lastReportedThrough' => $this->date(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::ADS, [
            'id' => $this->integer()->notNull(),
            'handle' => $this->string()->notNull(),
            'type' => $this->string(16)->notNull()->defaultValue('image'),
            'url' => $this->text(),
            'newWindow' => $this->boolean()->notNull()->defaultValue(false),
            'rel' => $this->string(64)->notNull()->defaultValue('sponsored noopener'),
            'assetId' => $this->integer(),
            'altText' => $this->string(),
            'width' => $this->integer(),
            'height' => $this->integer(),
            'html' => $this->mediumText(),
            'code' => $this->mediumText(),
            'settings' => $this->text(),
            'targeting' => $this->text(),
            'consent' => $this->string(32)->notNull()->defaultValue(''),
            'weight' => $this->integer()->notNull()->defaultValue(10),
            'startDate' => $this->dateTime(),
            'endDate' => $this->dateTime(),
            'maxImpressions' => $this->integer()->unsigned(),
            'maxClicks' => $this->integer()->unsigned(),
            'exhausted' => $this->boolean()->notNull()->defaultValue(false),
            'advertiserId' => $this->integer(),
            'totalImpressions' => $this->bigInteger()->unsigned()->notNull()->defaultValue(0),
            'totalClicks' => $this->bigInteger()->unsigned()->notNull()->defaultValue(0),
            'notes' => $this->text(),
            // Pro + Commerce. Plain integers, not foreign keys: Commerce may be uninstalled.
            'packageId' => $this->integer(),
            'orderId' => $this->integer(),
            'lineItemId' => $this->integer(),
            'awaitingCreative' => $this->boolean()->notNull()->defaultValue(false),
            // Set the first time a bought ad is enabled with its image. After that the buyer's
            // upload link is closed for good, whatever the ad's status.
            'approvedAt' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[id]])',
        ]);

        $this->createTable(Table::PACKAGES, [
            'id' => $this->integer()->notNull(),
            'groupUid' => $this->char(36),
            'groupWeight' => $this->integer()->notNull()->defaultValue(10),
            'maxImpressions' => $this->integer()->unsigned(),
            'maxClicks' => $this->integer()->unsigned(),
            'durationDays' => $this->integer()->unsigned(),
            'creativeWidth' => $this->integer()->unsigned(),
            'creativeHeight' => $this->integer()->unsigned(),
            'autoApprove' => $this->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[id]])',
        ]);
        $this->addForeignKey(null, Table::PACKAGES, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');

        $this->createIndex(null, Table::ADS, ['handle']);
        $this->createIndex(null, Table::ADS, ['type']);
        $this->createIndex(null, Table::ADS, ['lineItemId']);
        $this->createIndex(null, Table::ADS, ['startDate', 'endDate']);
        $this->addForeignKey(null, Table::ADS, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::ADS, ['assetId'], CraftTable::ASSETS, ['id'], 'SET NULL');
        $this->addForeignKey(null, Table::ADS, ['advertiserId'], Table::ADVERTISERS, ['id'], 'SET NULL');

        $this->createTable(Table::GROUP_ADS, [
            'id' => $this->primaryKey(),
            'groupUid' => $this->char(36)->notNull(),
            'adId' => $this->integer()->notNull(),
            'weight' => $this->integer()->notNull()->defaultValue(10),
            'sortOrder' => $this->smallInteger()->notNull()->defaultValue(0),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, Table::GROUP_ADS, ['groupUid', 'adId'], true);
        $this->addForeignKey(null, Table::GROUP_ADS, ['adId'], Table::ADS, ['id'], 'CASCADE');

        $this->createTable(Table::STATS, [
            'id' => $this->primaryKey(),
            'adId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'placementUid' => $this->string(36)->notNull()->defaultValue(''),
            'date' => $this->date()->notNull(),
            'impressions' => $this->integer()->unsigned()->notNull()->defaultValue(0),
            'clicks' => $this->integer()->unsigned()->notNull()->defaultValue(0),
        ]);

        $this->createIndex(null, Table::STATS, ['adId', 'siteId', 'placementUid', 'date'], true);
        $this->createIndex(null, Table::STATS, ['date']);
        $this->addForeignKey(null, Table::STATS, ['adId'], Table::ADS, ['id'], 'CASCADE');
        $this->addForeignKey(null, Table::STATS, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::STATS);
        $this->dropTableIfExists(Table::GROUP_ADS);
        $this->dropTableIfExists(Table::ADS);
        $this->dropTableIfExists(Table::PACKAGES);
        $this->dropTableIfExists(Table::ADVERTISERS);

        return true;
    }
}
