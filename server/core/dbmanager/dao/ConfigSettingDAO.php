<?php

declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Managers\ConfigManager\ConfigManager;
use InvalidArgumentException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;

final class ConfigSettingDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    public static function find(string $key): ?AbstractConfigSetting
    {
        return self::getInstance()->entityManager->find(AbstractConfigSetting::class, $key);
    }

    /**
     * @return array<int, AbstractConfigSetting>
     */
    public static function findAll(): array
    {
        return self::getInstance()->entityManager
            ->getRepository(AbstractConfigSetting::class)
            ->findBy([], ['key' => 'ASC']);
    }

    public static function save(AbstractConfigSetting $setting): void
    {
        $entityManager = self::getInstance()->entityManager;
        $entityManager->persist($setting);
        $entityManager->flush();
    }

    /**
     * Stores one value, holding the key's lock (see findLocked()) until it is committed; PostgreSQL only takes the lock.
     *
     * A setting the entity manager already holds is reloaded under that lock
     * first, so a value another connection stored meanwhile is replaced.
     */
    public static function update(string $key, mixed $value, DateTimeImmutable $updatedAt, ?array $expected = null, bool $present = true): ?AbstractConfigSetting
    {
        $entityManager = self::getInstance()->entityManager;

        return $entityManager->wrapInTransaction(static function () use ($entityManager, $key, $value, $updatedAt, $expected, $present): ?AbstractConfigSetting {
            $setting = self::lockAndMatch($entityManager, $key, $value, $expected, $present);

            return self::writeMatched($entityManager, $key, $setting, $value, $updatedAt, $present);
        });
    }

    /**
     * Stores every given setting in one transaction on this entity manager's connection.
     *
     * Advisory locks are the same exclusive key locks as update(), taken in
     * the same sorted order as findLocked(), so a pair cannot deadlock with
     * another pair or with a locked read. Each member then uses update()'s
     * row refresh and expected-value check. A refusal rolls the transaction
     * back and closes the entity manager, as update() does, so a failed
     * member does not leave its partner written or cached.
     *
     * @param array<string, array{value: mixed, expected: array{present: bool, value?: mixed}, present: bool}> $changes
     */
    public static function updateAll(array $changes): void
    {
        $entityManager = self::getInstance()->entityManager;
        $keys = array_keys($changes);
        sort($keys);
        $updatedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $entityManager->wrapInTransaction(static function () use ($entityManager, $changes, $keys, $updatedAt): void {
            $matched = [];
            foreach ($keys as $key) {
                $change = $changes[$key];
                // Every guard is taken before any row changes, so a stale member rolls nothing back late.
                $matched[$key] = self::lockAndMatch($entityManager, (string) $key, $change['value'], $change['expected'], $change['present']);
            }
            foreach ($keys as $key) {
                $change = $changes[$key];
                self::writeMatched($entityManager, (string) $key, $matched[$key], $change['value'], $updatedAt, $change['present']);
            }
        });
    }

    /**
     * Locks one global setting and refuses when its stored presence and value are not the expected ones.
     *
     * The caller already holds the transaction. Nothing is written.
     */
    private static function lockAndMatch(EntityManagerInterface $entityManager, string $key, mixed $value, ?array $expected, bool $present): ?AbstractConfigSetting
    {
        $connection = $entityManager->getConnection();
        $type = ConfigManager::connectorSettings()[$key] ?? null;
        if ($present && $type !== null && $value !== 0 && !ConnectorReferences::lock($connection, $type, $value)) {
            throw new InvalidArgumentException('The selected connector does not exist.');
        }
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->executeStatement(
                "SELECT pg_advisory_xact_lock(hashtext('chim.config'), hashtext(CAST(:key AS text)))",
                ['key' => $key]
            );
        }
        $setting = self::find($key);
        if ($setting !== null) {
            $entityManager->refresh($setting);
        }
        $oldValue = $setting?->getValue();
        $expectedValue = $expected['value'] ?? null;
        if (is_float($oldValue) && is_int($expectedValue)) {
            $expectedValue = (float) $expectedValue;
        }
        if ($expected !== null && (($setting !== null) !== $expected['present']
            || ($setting !== null && $oldValue !== $expectedValue))) {
            throw new \DomainException('This global setting changed. Reload it before saving.');
        }

        return $setting;
    }

    /**
     * Writes one setting already locked and matched. The caller holds the transaction.
     */
    private static function writeMatched(EntityManagerInterface $entityManager, string $key, ?AbstractConfigSetting $setting, mixed $value, DateTimeImmutable $updatedAt, bool $present): ?AbstractConfigSetting
    {
        if (!$present) {
            if ($setting !== null) {
                $entityManager->remove($setting);
            }

            return null;
        }
        if ($setting === null) {
            $setting = new AbstractConfigSetting($key, $value, $updatedAt);
        } else {
            $setting->setValue($value, $updatedAt);
        }

        self::save($setting);

        return $setting;
    }

    /**
     * Reads stored values straight from the table, by key, and holds them until the caller's transaction ends.
     *
     * The entity manager keeps a setting it has loaded, so find() can return
     * a value another connection has changed since; this reads the row
     * itself. Each key's advisory lock is taken shared and its row FOR
     * SHARE, so update() (which takes the key's lock exclusively, even for a
     * key that has no row yet) and plain row updates wait until the
     * caller's transaction ends. Outside a transaction it is a fresh read
     * whose locks end with the statement. Missing keys are left out. Other
     * databases than PostgreSQL get the fresh read without the locks.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public static function findLocked(array $keys): array
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $sorted = array_values(array_unique($keys));
        sort($sorted);
        foreach ($postgres ? $sorted : [] as $key) {
            $connection->executeStatement(
                "SELECT pg_advisory_xact_lock_shared(hashtext('chim.config'), hashtext(CAST(:key AS text)))",
                ['key' => $key]
            );
        }
        return self::readValues($sorted, $postgres);
    }

    /**
     * Reports whether a key has a stored row, without reading its value; $locked locks it as findLocked() does.
     */
    public static function exists(string $key, bool $locked = false): bool
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $locked = $locked && $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        if ($locked) {
            $connection->executeStatement(
                "SELECT pg_advisory_xact_lock_shared(hashtext('chim.config'), hashtext(CAST(:key AS text)))",
                ['key' => $key]
            );
        }

        return $connection->fetchOne(
            'SELECT 1 FROM core_config_setting WHERE config_key = :key' . ($locked ? ' FOR SHARE' : ''),
            ['key' => $key]
        ) !== false;
    }

    /** Reads a bounded set of rows directly, including edits made by other connections. */
    public static function readValues(array $keys, bool $lockRows = false): array
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $rows = $keys === [] ? [] : $connection->fetchAllKeyValue(
            'SELECT config_key, config_value FROM core_config_setting WHERE config_key IN (:keys) ORDER BY config_key' . ($lockRows ? ' FOR SHARE' : ''),
            ['keys' => $keys],
            ['keys' => ArrayParameterType::STRING]
        );

        return array_map(static fn (string $json): mixed => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $rows);
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'ConfigSettingDAO must be configured through Database::boot() before use.'
        );
    }
}
