<?php

/**
 * Test plugin used by tests/Plugins: its own table, settings and install steps.
 */
declare(strict_types=1);

namespace ExtFixtures\Ledger;

use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\InstallablePlugin;
use Chim\Tests\Plugins\Support\FixtureLog;

final class LedgerPlugin implements PluginInterface, InstallablePlugin
{
    /**
     * Registers nothing: the tests use the context directly.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'ledger';
    }

    /**
     * Writes a first entry, which needs the table the migration created.
     */
    public function install(PluginContext $context): void
    {
        $database = $context->database();
        $database->execute('INSERT INTO ' . $database->table('entries') . ' (character_id, amount, note) VALUES (?, ?, ?)', [0, 0, 'opened']);
        $context->globalStore()->set('installed', $context->version());
        FixtureLog::$events[] = 'ledger:install';
    }

    /**
     * Records the upgrade.
     */
    public function upgrade(PluginContext $context, string $fromVersion): void
    {
        FixtureLog::$events[] = "ledger:upgrade:{$fromVersion}";
    }

    /**
     * Records the uninstall.
     */
    public function uninstall(PluginContext $context, bool $deleteData): void
    {
        FixtureLog::$events[] = 'ledger:uninstall:' . ($deleteData ? 'delete' : 'keep');
    }
}
