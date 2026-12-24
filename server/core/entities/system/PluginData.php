<?php

/**
 * Gives application code access to what plugins keep, without touching the DAO.
 *
 * Covers the key/value store, the plugins_data entry of NPCs, the
 * plugin schemas with their migrations, and SQL in them. Values cross this
 * class as JSON text; PluginManager's host services decode them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PluginDataDAO;
use DateTimeImmutable;

final class PluginData
{
    /**
     * Returns a stored value as JSON text, or null when the key is not stored.
     */
    public static function storeGet(string $pluginId, string $key): ?string
    {
        return PluginDataDAO::storeGet($pluginId, $key);
    }

    /**
     * Stores a value, given as JSON text.
     */
    public static function storeSet(string $pluginId, string $key, string $json, DateTimeImmutable $now): void
    {
        PluginDataDAO::storeSet($pluginId, $key, $json, $now);
    }

    /**
     * Removes a key; returns whether it was stored.
     */
    public static function storeDelete(string $pluginId, string $key): bool
    {
        return PluginDataDAO::storeDelete($pluginId, $key);
    }

    /**
     * Returns the stored keys starting with a prefix.
     *
     * @return list<string>
     */
    public static function storeKeys(string $pluginId, string $prefix): array
    {
        return PluginDataDAO::storeKeys($pluginId, $prefix);
    }

    /**
     * Returns the plugin's entry of an NPC's plugins_data as JSON text, or null.
     */
    public static function npcData(int $characterId, string $pluginId): ?string
    {
        return PluginDataDAO::npcData($characterId, $pluginId);
    }

    /**
     * Replaces or, with null, removes the plugin's entry. A missing NPC or stale timeline returns false.
     */
    public static function setNpcData(int $characterId, string $pluginId, ?string $json, ?int $expectedRevision = null): bool
    {
        return PluginDataDAO::setNpcData($characterId, $pluginId, $json, $expectedRevision);
    }

    /**
     * Returns the names of the migration files already run for a plugin.
     *
     * @return list<string>
     */
    public static function appliedMigrations(string $pluginId): array
    {
        return PluginDataDAO::appliedMigrations($pluginId);
    }

    /**
     * Runs one migration file as plugin SQL in the plugin's schema and records it.
     */
    public static function applyMigration(
        string $pluginId,
        string $name,
        string $sql,
        DateTimeImmutable $now,
        string $schema,
        ?string $role,
        int $timeoutMs,
        ?int $lockTimeoutMs = null,
    ): void {
        PluginDataDAO::applyMigration($pluginId, $name, $sql, $now, $schema, $role, $timeoutMs, $lockTimeoutMs);
    }

    /**
     * Runs a migration's undo file, if any, as plugin SQL and forgets the migration.
     */
    public static function revertMigration(
        string $pluginId,
        string $name,
        ?string $sql,
        string $schema,
        ?string $role,
        int $timeoutMs,
        ?int $lockTimeoutMs = null,
    ): void {
        PluginDataDAO::revertMigration($pluginId, $name, $sql, $schema, $role, $timeoutMs, $lockTimeoutMs);
    }

    /**
     * Returns a save-aware store value of the active playthrough as JSON text, or null when the key holds nothing.
     */
    public static function saveStoreGet(string $pluginId, string $key): ?string
    {
        return PluginDataDAO::saveStoreGet($pluginId, $key);
    }

    /**
     * Stores a save-aware value as JSON text, or with null deletes the key; false when no playthrough is active.
     */
    public static function saveStoreSet(string $pluginId, string $key, ?string $json, DateTimeImmutable $now): bool
    {
        return PluginDataDAO::saveStoreSet($pluginId, $key, $json, $now);
    }

    /**
     * Returns the keys of the active playthrough's save-aware store that hold a value and start with a prefix.
     *
     * @return list<string>
     */
    public static function saveStoreKeys(string $pluginId, string $prefix): array
    {
        return PluginDataDAO::saveStoreKeys($pluginId, $prefix);
    }

    /**
     * Returns the tables in a schema, such as a plugin's plugin_<snake id>.
     *
     * @return list<string>
     */
    public static function schemaTables(string $schema): array
    {
        return PluginDataDAO::schemaTables($schema);
    }

    /**
     * Drops a schema with everything in it.
     */
    public static function dropSchema(string $schema): void
    {
        PluginDataDAO::dropSchema($schema);
    }

    /**
     * Creates a schema when it is missing.
     */
    public static function createSchema(string $schema): void
    {
        PluginDataDAO::createSchema($schema);
    }

    /**
     * Gives a schema and what the login owns in it to a role; throws when the login may not.
     */
    public static function giveSchemaTo(string $schema, string $role): void
    {
        PluginDataDAO::giveSchemaTo($schema, $role);
    }

    /**
     * Creates and joins a role that reads the core schema, as far as the login may.
     */
    public static function setUpRole(string $role): void
    {
        PluginDataDAO::setUpRole($role);
    }

    /**
     * Tells whether this login can switch to a role that reads the core schema.
     */
    public static function usableRole(string $role): bool
    {
        return PluginDataDAO::usableRole($role);
    }

    /**
     * Runs plugin SQL in its schema, with a statement timeout and, when given, a role; core code after it runs as the login.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function asPlugin(string $pluginId, string $schema, ?string $role, int $timeoutMs, callable $work, ?int $lockTimeoutMs = null): mixed
    {
        return PluginDataDAO::asPlugin($pluginId, $schema, $role, $timeoutMs, $work, $lockTimeoutMs);
    }

    /**
     * Tells whether a database error is a statement stopped at its statement_timeout.
     */
    public static function isStatementTimeout(\Throwable $exception): bool
    {
        return PluginDataDAO::isStatementTimeout($exception);
    }

    /**
     * Returns what pg_dump needs to reach this database.
     *
     * @return array{host: string, port: int, user: string, password: string, dbname: string}
     */
    public static function connectionSettings(): array
    {
        return PluginDataDAO::connectionSettings();
    }

    /**
     * Writes the rows of every table in a schema as COPY blocks.
     *
     * @param resource $stream
     */
    public static function copySchemaData(string $schema, $stream): void
    {
        PluginDataDAO::copySchemaData($schema, $stream);
    }

    /**
     * Deletes everything chim keeps for a plugin outside its own schema.
     */
    public static function purge(string $pluginId): void
    {
        PluginDataDAO::purge($pluginId);
    }

    /**
     * Takes the session advisory lock of a text key, waiting for it (PostgreSQL only).
     */
    public static function holdAdvisoryLock(string $key): void
    {
        PluginDataDAO::holdAdvisoryLock($key);
    }

    /**
     * Takes the session advisory lock of a text key only when it is free; true when taken (PostgreSQL only).
     */
    public static function tryAdvisoryLock(string $key): bool
    {
        return PluginDataDAO::tryAdvisoryLock($key);
    }

    /**
     * Frees the session advisory lock holdAdvisoryLock() took.
     */
    public static function releaseAdvisoryLock(string $key): void
    {
        PluginDataDAO::releaseAdvisoryLock($key);
    }

    /**
     * Tells whether another session holds the advisory lock of a text key (PostgreSQL only).
     */
    public static function advisoryLockHeldElsewhere(string $key): bool
    {
        return PluginDataDAO::advisoryLockHeldElsewhere($key);
    }

    /**
     * Runs a query and returns every row.
     *
     * @param array<int|string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(string $sql, array $parameters): array
    {
        return PluginDataDAO::fetchAll($sql, $parameters);
    }

    /**
     * Runs a statement and returns the number of rows changed.
     *
     * @param array<int|string, mixed> $parameters
     */
    public static function execute(string $sql, array $parameters): int
    {
        return PluginDataDAO::execute($sql, $parameters);
    }

    /**
     * Runs a callable in one transaction and returns its result.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function transactional(callable $work): mixed
    {
        return PluginDataDAO::transactional($work);
    }
}
