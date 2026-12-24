<?php

/**
 * The save-aware PluginStore of one plugin, kept in core_plugin_save_store.
 *
 * Values belong to the active playthrough and its timeline: each write is
 * stamped with the playthrough's current game time, and saves and loads cut
 * the writes after their point (PlaythroughDAO), so loading an older save
 * brings back the values it had. delete() stores a "deleted" mark for the
 * same reason, instead of removing the earlier values.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginData;
use Chim\Managers\PluginManager\Api\PluginStore;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final class HostSaveStore implements PluginStore
{
    private const MAX_VALUE_BYTES = 1048576;

    /**
     * Keeps the id the store belongs to.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns the active playthrough's value of a key, or $default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        Database::boot();
        $json = PluginData::saveStoreGet($this->pluginId, HostStore::checkKey($key));

        return $json === null ? $default : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Stores a value at the active playthrough's current game time.
     *
     * @throws LogicException When no playthrough is active.
     */
    public function set(string $key, mixed $value): void
    {
        $json = HostStore::encode($value, self::MAX_VALUE_BYTES);
        Database::boot();
        if (!PluginData::saveStoreSet($this->pluginId, HostStore::checkKey($key), $json, self::now())) {
            throw new LogicException('No playthrough is active, so the save-aware store cannot be written.');
        }
    }

    /**
     * Marks a key deleted from now on; returns whether it held a value. Loading an earlier save brings the value back.
     */
    public function delete(string $key): bool
    {
        $key = HostStore::checkKey($key);
        Database::boot();
        if (PluginData::saveStoreGet($this->pluginId, $key) === null) {
            return false;
        }

        return PluginData::saveStoreSet($this->pluginId, $key, null, self::now());
    }

    /**
     * Returns the keys holding a value in the active playthrough that start with a prefix.
     *
     * @return list<string>
     */
    public function keys(string $prefix = ''): array
    {
        Database::boot();

        return PluginData::saveStoreKeys($this->pluginId, $prefix);
    }

    /**
     * Returns the current time in UTC.
     */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
