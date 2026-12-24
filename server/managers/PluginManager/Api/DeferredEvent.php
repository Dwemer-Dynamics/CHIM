<?php

/**
 * A payload of a deferred event: it is stored in core_plugin_events and rebuilt later by the plugin-events worker.
 *
 * Only plain values travel through the queue, so every deferred payload
 * turns itself into an array and back. A handler receives a rebuilt copy,
 * possibly seconds or minutes after the event happened, and possibly more
 * than once when an earlier attempt failed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use InvalidArgumentException;

interface DeferredEvent
{
    /**
     * Returns the payload as plain values that survive JSON.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * Rebuilds the payload from what toArray() returned.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the data does not describe this payload.
     */
    public static function fromArray(array $data): static;
}
