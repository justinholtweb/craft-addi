<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Database;

/**
 * Table names, in one place. The same tables as Addi 5 — Laravel adds the connection's prefix.
 */
final class Tables
{
    public const string ADS = 'addi_ads';

    public const string GROUP_ADS = 'addi_group_ads';

    public const string STATS = 'addi_stats';

    public const string ADVERTISERS = 'addi_advertisers';

    /** Commerce ad packages (Addi 5 Pro). Kept so a 5.x site's packages survive the upgrade. */
    public const string PACKAGES = 'addi_packages';
}
