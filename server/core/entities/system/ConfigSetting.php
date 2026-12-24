<?php

declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ConfigSettingDAO;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use DateTimeImmutable;
use DateTimeZone;

final class ConfigSetting extends AbstractConfigSetting
{
    public static function findByKey(string $key): ?AbstractConfigSetting
    {
        return ConfigSettingDAO::find($key);
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed> Stored values by key, read from the table and locked until the transaction ends.
     */
    public static function findLockedValues(array $keys): array
    {
        return ConfigSettingDAO::findLocked($keys);
    }

    /** Reads saved settings without taking write-coordination locks. */
    public static function readValues(array $keys): array
    {
        return ConfigSettingDAO::readValues($keys);
    }

    /** Reports whether a key is stored, without reading its value; locked as findLockedValues() locks it. */
    public static function isStored(string $key, bool $locked = false): bool
    {
        return ConfigSettingDAO::exists($key, $locked);
    }

    public static function saveValue(string $key, mixed $value, ?array $expected = null, bool $present = true): void
    {
        ConfigSettingDAO::update(
            $key,
            $value,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $expected,
            $present
        );
    }
}
