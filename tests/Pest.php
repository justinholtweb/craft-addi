<?php

declare(strict_types=1);

use JustinHoltWeb\Addi\Tests\TestCase;

/*
 |--------------------------------------------------------------------------
 | Suites
 |--------------------------------------------------------------------------
 |
 | Unit    — plain PHP, no Craft application. See tests/bootstrap.php.
 | Feature — a real Craft 6 install with Addi installed through its own install migration, on
 |           in-memory SQLite (CraftCms\Cms\Plugin\Testing\PluginTestCase), each test in a
 |           rolled-back transaction.
 |
 */

uses()->group('unit')->beforeEach(fn () => addiUnitContainer())->in('Unit');
uses(TestCase::class)->group('feature')->in('Feature');
