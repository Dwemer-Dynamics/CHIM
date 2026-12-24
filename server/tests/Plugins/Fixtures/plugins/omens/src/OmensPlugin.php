<?php

/**
 * Test plugin used by tests/Plugins: it only declares context event types in its manifest.
 */
declare(strict_types=1);

namespace ExtFixtures\Omens;

use Chim\Managers\PluginManager\Api\PluginInterface;
use Chim\Managers\PluginManager\Api\PluginRegistrar;

final class OmensPlugin implements PluginInterface
{
    /**
     * Registers nothing: its event types are read from plugin.json without running this code.
     */
    public function register(PluginRegistrar $registrar): void
    {
    }
}
