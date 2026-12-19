<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Addi\Database\Tables;
use JustinHoltWeb\Addi\Plugin;

it('installs with the Addi 5 schema', function () {
    expect(Plugin::getInstance())->toBeInstanceOf(Plugin::class);

    foreach ([Tables::ADS, Tables::GROUP_ADS, Tables::STATS, Tables::ADVERTISERS, Tables::PACKAGES] as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }

    expect(Schema::hasColumns(Tables::ADS, ['packageId', 'orderId', 'lineItemId', 'awaitingCreative', 'totalImpressions', 'exhausted']))->toBeTrue();
});

it('saves and queries an ad', function () {
    $ad = $this->htmlAd('house');

    expect($ad->id)->toBeInt()
        ->and($ad->getStatus())->toBe('live')
        ->and($ad->handle)->toBe('house');
});
