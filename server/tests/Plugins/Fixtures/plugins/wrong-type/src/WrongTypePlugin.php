<?php

/**
 * Test plugin used by tests/Plugins.
 */
declare(strict_types=1);

namespace ExtFixtures\WrongType;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\Plugins\Support\TextPayload;

final class WrongTypePlugin implements PluginInterface
{
    /**
     * Registers the test handlers.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'wrong-type';
        $registrar->filter(Hooks::TTS_TEXT, static fn (TextPayload $payload): string => 'not a payload');
    }
}
