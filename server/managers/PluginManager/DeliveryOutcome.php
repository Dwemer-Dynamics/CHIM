<?php

/**
 * What happened when the plugin-events worker handed one deferred event to one plugin.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

enum DeliveryOutcome: string
{
    // Every handler of the plugin ran without an error.
    case Delivered = 'delivered';
    // A handler failed; the event is tried again later.
    case Failed = 'failed';
    // The plugin is no longer enabled or no longer declares the hook: the event is dropped.
    case Unavailable = 'unavailable';
    // The plugin is stopped in this process: its register() failed, or a switch-off may not be saved yet. The worker
    // keeps the event while the plugin is still enabled in the database, and drops it otherwise.
    case Stopped = 'stopped';
}
