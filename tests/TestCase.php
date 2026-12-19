<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Tests;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Plugin\Testing\PluginTestCase;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Tests\Support\CreatesAds;
use Override;

/**
 * A real Craft 6 install with Addi installed through its own install migration, on in-memory
 * SQLite. Each test runs in a rolled-back transaction.
 */
abstract class TestCase extends PluginTestCase
{
    use CreatesAds;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Solo allows one user; the permission tests need editors.
        Edition::set(Edition::Pro);
        $this->useEdition(Plugin::EDITION_PRO);
    }

    /**
     * SQLite only enforces foreign keys when asked, and ignores the pragma inside a transaction,
     * so it's set before each test's transaction. Ads cascade with their elements.
     */
    #[Override]
    public function beginDatabaseTransaction(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        parent::beginDatabaseTransaction();
    }

    /** Switches Addi's edition for this test, in memory only. */
    protected function useEdition(string $edition): void
    {
        $plugin = Plugin::getInstance();
        $plugin->edition = $edition;
    }
}
