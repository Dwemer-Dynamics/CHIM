<?php

/**
 * The PluginStore of one plugin, kept in core_plugin_store.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginData;
use Chim\Managers\PluginManager\Api\PluginStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

final class HostStore implements PluginStore
{
    private const MAX_KEY_LENGTH = 200;
    private const MAX_VALUE_BYTES = 1048576;

    /**
     * Keeps the id the store belongs to.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns the decoded value of a key, or $default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        Database::boot();
        $json = PluginData::storeGet($this->pluginId, self::checkKey($key));

        return $json === null ? $default : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Encodes and stores a value.
     *
     * @throws InvalidArgumentException When the key or the value is not acceptable.
     */
    public function set(string $key, mixed $value): void
    {
        $json = self::encode($value, self::MAX_VALUE_BYTES);
        Database::boot();
        PluginData::storeSet($this->pluginId, self::checkKey($key), $json, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Removes a key.
     */
    public function delete(string $key): bool
    {
        Database::boot();

        return PluginData::storeDelete($this->pluginId, self::checkKey($key));
    }

    /**
     * Returns the keys starting with a prefix.
     *
     * @return list<string>
     */
    public function keys(string $prefix = ''): array
    {
        Database::boot();

        return PluginData::storeKeys($this->pluginId, $prefix);
    }

    /**
     * Encodes a value as JSON within a size limit; shared with HostContext for NPC data.
     *
     * @throws InvalidArgumentException When the value cannot be encoded or is too large.
     */
    public static function encode(mixed $value, int $maxBytes): string
    {
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The value cannot be stored as JSON: ' . $exception->getMessage());
        }
        if (strlen($json) > $maxBytes) {
            throw new InvalidArgumentException("The value is larger than {$maxBytes} bytes as JSON.");
        }

        return $json;
    }

    /**
     * Refuses empty and overlong keys; shared with HostSaveStore.
     *
     * @throws InvalidArgumentException When the key is not acceptable.
     */
    public static function checkKey(string $key): string
    {
        if ($key === '' || mb_strlen($key) > self::MAX_KEY_LENGTH) {
            throw new InvalidArgumentException('A store key must hold 1 to ' . self::MAX_KEY_LENGTH . ' characters.');
        }

        return $key;
    }
}
