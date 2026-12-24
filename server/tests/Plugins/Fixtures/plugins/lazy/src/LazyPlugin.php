<?php

/**
 * Test plugin used by tests/Plugins.
 */
declare(strict_types=1);

namespace ExtFixtures\Lazy;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\Plugins\Support\TextPayload;

final class LazyPlugin implements PluginInterface
{
    /**
     * Registers the test handlers.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'lazy';
        $registrar->on(Hooks::SAVE_LOADED, static function (): void {
            FixtureLog::$events[] = 'lazy:loaded';
        });
    }
}
