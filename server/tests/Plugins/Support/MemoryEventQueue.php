<?php

/**
 * Keeps deferred events in memory, so host tests can see what defer() queued without a database.
 */
declare(strict_types=1);

namespace Chim\Tests\Plugins\Support;

use Chim\Managers\PluginManager\PluginEventQueue;

final class MemoryEventQueue implements PluginEventQueue
{
    /** @var list<array{string, string, array<string, mixed>}> Plugin id, hook and payload of each queued event. */
    public array $events = [];

    /**
     * Remembers the event.
     *
     * @param array<string, mixed> $payload
     */
    public function push(string $pluginId, string $hook, array $payload): void
    {
        $this->events[] = [$pluginId, $hook, $payload];
    }
}
