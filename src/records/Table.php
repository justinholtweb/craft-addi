<?php

declare(strict_types=1);

namespace justinholtweb\addi\records;

/**
 * Table names, in one place.
 */
abstract class Table
{
    public const ADS = '{{%addi_ads}}';
    public const GROUP_ADS = '{{%addi_group_ads}}';
    public const STATS = '{{%addi_stats}}';
    public const ADVERTISERS = '{{%addi_advertisers}}';
    public const PACKAGES = '{{%addi_packages}}';
}
