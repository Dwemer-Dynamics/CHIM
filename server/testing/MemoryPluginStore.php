<?php

/**
 * A PluginStore kept in memory for PluginTestCase, with the same key and value rules as chim's stores.
 *
 * Values go through JSON like the real stores, so a test sees what a handler would read back: objects come
 * back as arrays and a value too big or not JSON is refused.
 */
declare(strict_types=1);

namespace Chim\Testing;

use Chim\Managers\PluginManager\Api\PluginStore;
use Chim\Managers\PluginManager\HostStore;

final class MemoryPluginStore implements PluginStore
{
    // The limit of the real key/value store, per value as JSON.
    private const MAX_VALUE_BYTES = 1048576;

    /** @var array<string, string> Key => value as JSON. */
    private array $values = [];

    /**
     * Returns a stored value, or $default when the key is not set.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $json = $this->values[HostStore::checkKey($key)] ?? null;

        return $json === null ? $default : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Stores a value after the same checks as chim: a valid key and at most 1 MiB of JSON.
     */
    public function set(string $key, mixed $value): void
    {
        $this->values[HostStore::checkKey($key)] = HostStore::encode($value, self::MAX_VALUE_BYTES);
    }

    /**
     * Removes a key; tells whether it was set.
     */
    public function delete(string $key): bool
    {
        $key = HostStore::checkKey($key);
        $existed = array_key_exists($key, $this->values);
        unset($this->values[$key]);

        return $existed;
    }

    /**
     * Lists the keys that start with $prefix, sorted like the database returns them.
     *
     * @return list<string>
     */
    public function keys(string $prefix = ''): array
    {
        // PHP turns a numeric key such as "7" into an integer, so the keys are made text again.
        $keys = array_map('strval', array_keys($this->values));
        $keys = array_values(array_filter($keys, static fn (string $key): bool => str_starts_with($key, $prefix)));
        sort($keys, SORT_STRING);

        return $keys;
    }
}
