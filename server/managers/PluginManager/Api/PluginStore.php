<?php

/**
 * A key/value store that belongs to one plugin, for small values such as caches, counters or flags.
 *
 * Values are anything that survives JSON. The store is shared by every
 * playthrough and is not part of the save timeline: loading a save does not
 * change it. Data that must follow saves belongs in PluginContext::npcData().
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use InvalidArgumentException;

interface PluginStore
{
    /**
     * Returns the value of a key, or $default when it is not stored.
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Stores a value under a key, replacing any earlier one.
     *
     * @throws InvalidArgumentException When the key is empty or longer than 200 characters, or the value is over 1 MB as JSON.
     */
    public function set(string $key, mixed $value): void;

    /**
     * Removes a key; returns whether it was stored.
     */
    public function delete(string $key): bool;

    /**
     * Returns the stored keys that start with a prefix, in order.
     *
     * @return list<string>
     */
    public function keys(string $prefix = ''): array;
}
