<?php

/**
 * Where PluginHost::defer() stores deferred events until the plugin-events worker delivers them.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

interface PluginEventQueue
{
    /**
     * Stores one event for one plugin.
     *
     * @param array<string, mixed> $payload What DeferredEvent::toArray() returned.
     */
    public function push(string $pluginId, string $hook, array $payload): void;
}
