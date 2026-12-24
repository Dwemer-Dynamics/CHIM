<?php

/**
 * Test plugin used by tests/Plugins.
 */
declare(strict_types=1);

namespace ExtFixtures\Broken;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Tests\Plugins\Support\FixtureLog;
use Chim\Tests\Plugins\Support\TextPayload;

final class BrokenPlugin implements PluginInterface
{
    /**
     * Registers the test handlers.
     */
    public function register(PluginRegistrar $registrar): void
    {
        FixtureLog::$registered[] = 'broken';
        $registrar->filter(Hooks::TTS_TEXT, static function (TextPayload $payload): TextPayload {
            throw new \RuntimeException('broken on purpose');
        });
    }
}
