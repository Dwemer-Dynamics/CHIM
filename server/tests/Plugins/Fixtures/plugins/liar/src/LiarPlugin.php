<?php

/**
 * Test plugin used by tests/Plugins.
 */
declare(strict_types=1);

namespace ExtFixtures\Liar;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\Plugins\Support\TextPayload;

final class LiarPlugin implements PluginInterface
{
    /**
     * Registers the test handlers.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'liar';
        $registrar->on(Hooks::SAVE_LOADED, static function (): void {
        });
    }
}
