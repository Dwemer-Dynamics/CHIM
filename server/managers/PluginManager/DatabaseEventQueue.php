<?php

/**
 * Stores deferred events in core_plugin_events; the queue every chim process uses.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginEvent;
use Chim\Workers\PluginEvents\PluginEventsWorker;
use Chim\Workers\Supervisor\WorkerWake;
use DateTimeImmutable;
use DateTimeZone;

final class DatabaseEventQueue implements PluginEventQueue
{
    /**
     * Adds a row for the plugin, deliverable right away, and wakes the plugin-events worker so it is delivered
     * within seconds instead of at the worker's next idle check (up to 5 minutes later).
     *
     * @param array<string, mixed> $payload
     */
    public function push(string $pluginId, string $hook, array $payload): void
    {
        Database::boot();
        PluginEvent::enqueue($pluginId, $hook, $payload, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        (new WorkerWake())->signal(PluginEventsWorker::NAME);
    }
}
