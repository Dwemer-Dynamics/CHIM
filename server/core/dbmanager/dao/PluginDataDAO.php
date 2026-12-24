<?php

/**
 * Reads and writes what plugins keep: their key/value stores, their NPC data, their own schemas and migrations.
 *
 * Every method takes the plugin id and touches only that plugin's
 * data. The SQL a plugin runs, migrations included, is passed through
 * unchanged inside asPlugin(): the plugin's schema first on the search
 * path, a statement timeout and, when the login can use it, the limited
 * plugin role.
 *
 * The save-aware store (core_plugin_save_store) keeps one row per key and
 * game time of a playthrough; a null value marks a deleted key. Saves and
 * loads cut the rows after their point (rewindSaveStore), the way other
 * timeline tables are cut, so a read returns the value the loaded save had.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\PluginManager\PluginState;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Throwable;

final class PluginDataDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';

    // Creates the role (%1$s) when missing and makes the login a member, each only when the login may. Then, when the
    // login can switch to it, gives it USAGE and SELECT on the core schema, now and for tables the login makes later,
    // and the write allowlist: core_npc.plugins_data and its own rows of core_oghma_custom.
    private const SET_UP_ROLE_SQL = <<<'SQL'
        DO $$
        DECLARE
            role_name text := %1$s;
            core_schema text := current_schema();
        BEGIN
            IF to_regrole(quote_ident(role_name)) IS NULL THEN
                BEGIN
                    EXECUTE format('CREATE ROLE %%I NOLOGIN', role_name);
                EXCEPTION WHEN insufficient_privilege OR duplicate_object THEN
                    RAISE NOTICE 'Could not create role %%: %%', role_name, SQLERRM;
                END;
            END IF;
            IF to_regrole(quote_ident(role_name)) IS NULL THEN
                RETURN;
            END IF;
            BEGIN
                EXECUTE format('GRANT %%I TO CURRENT_USER', role_name);
            EXCEPTION WHEN insufficient_privilege OR invalid_grant_operation THEN
                RAISE NOTICE 'Could not join role %%: %%', role_name, SQLERRM;
            END;
            IF NOT pg_has_role(current_user, role_name,
                    CASE WHEN current_setting('server_version_num')::int >= 160000 THEN 'SET' ELSE 'MEMBER' END) THEN
                RETURN;
            END IF;
            EXECUTE format('GRANT USAGE ON SCHEMA %%I TO %%I', core_schema, role_name);
            EXECUTE format('GRANT SELECT ON ALL TABLES IN SCHEMA %%I TO %%I', core_schema, role_name);
            EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA %%I GRANT SELECT ON TABLES TO %%I', core_schema, role_name);
            -- The write allowlist, only once its trigger and row-level security guard it.
            IF EXISTS (SELECT 1 FROM pg_trigger WHERE tgname = 'core_npc_plugins_data_guard'
                    AND tgrelid = to_regclass(format('%%I.core_npc', core_schema))) THEN
                EXECUTE format('GRANT UPDATE (plugins_data) ON %%I.core_npc TO %%I', core_schema, role_name);
            END IF;
            IF EXISTS (SELECT 1 FROM pg_class WHERE oid = to_regclass(format('%%I.core_oghma_custom', core_schema)) AND relrowsecurity) THEN
                EXECUTE format('GRANT INSERT (topic, kind, source, plugin_id, basic_text, basic_tags, advanced_text, advanced_tags, '
                    || 'created_at, updated_at), UPDATE (basic_text, basic_tags, advanced_text, advanced_tags, updated_at), DELETE '
                    || 'ON %%I.core_oghma_custom TO %%I', core_schema, role_name);
            END IF;
        END
        $$
        SQL;

    // Gives a plugin schema (%1$s), and the tables, views and sequences the login owns in it, to the role (%2$s).
    // Sequences that belong to a table move with it.
    private const ADOPT_SCHEMA_SQL = <<<'SQL'
        DO $$
        DECLARE
            schema_name text := %1$s;
            role_name text := %2$s;
            item record;
        BEGIN
            EXECUTE format('ALTER SCHEMA %%I OWNER TO %%I', schema_name, role_name);
            FOR item IN SELECT c.relname, c.relkind FROM pg_class c
                    WHERE c.relnamespace = to_regnamespace(quote_ident(schema_name)) AND c.relowner = to_regrole(quote_ident(current_user))
                    AND c.relkind IN ('r', 'p', 'f', 'v', 'm', 'S')
                    AND NOT (c.relkind = 'S' AND EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass
                        AND d.objid = c.oid AND d.deptype IN ('a', 'i'))) LOOP
                EXECUTE format('ALTER %%s %%I.%%I OWNER TO %%I', CASE item.relkind WHEN 'v' THEN 'VIEW'
                    WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' WHEN 'f' THEN 'FOREIGN TABLE' ELSE 'TABLE' END,
                    schema_name, item.relname, role_name);
            END LOOP;
        END
        $$
        SQL;

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Returns a save-aware store value of the active playthrough as JSON text, or null when the key holds nothing.
     */
    public static function saveStoreGet(string $pluginId, string $key): ?string
    {
        $value = self::connection()->fetchOne(
            'SELECT s.value FROM core_plugin_save_store s JOIN core_playthrough p ON p.playthrough_id = s.playthrough_id AND p.active '
            . 'WHERE s.plugin_id = :plugin AND s.store_key = :key ORDER BY s.gamets DESC LIMIT 1',
            ['plugin' => $pluginId, 'key' => $key]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Stores a save-aware value, or with null marks the key deleted, at the active playthrough's current game time.
     *
     * The game time is the newest of the playthrough's last context event,
     * newest save point and last load. Rows of the same key written after the newest
     * save point at or before that time can no longer be loaded back, so they
     * are replaced. Returns false when no playthrough is active.
     */
    public static function saveStoreSet(string $pluginId, string $key, ?string $json, DateTimeImmutable $now): bool
    {
        return self::connection()->transactional(static function (Connection $connection) use ($pluginId, $key, $json, $now): bool {
            // A save or load holds this row while it cuts the timeline, so a write lands wholly before or after it.
            $connection->fetchOne('SELECT control_id FROM core_timeline_control WHERE control_id = 1 FOR SHARE');
            // Each part is cut back by a load, so after loading an older save the stamp is that save's time, not a later one.
            $point = $connection->fetchAssociative(
                'SELECT p.playthrough_id, GREATEST('
                . 'COALESCE((SELECT MAX(e.gamets) FROM core_context_event e WHERE e.playthrough_id = p.playthrough_id), 0), '
                . 'COALESCE((SELECT MAX(s.gamets) FROM core_save_point s WHERE s.playthrough_id = p.playthrough_id), 0), '
                . 'COALESCE(p.last_loaded_gamets, 0)) AS gamets '
                . 'FROM core_playthrough p WHERE p.active'
            );
            if ($point === false) {
                return false;
            }
            $parameters = [
                'plugin' => $pluginId,
                'playthrough' => $point['playthrough_id'],
                'key' => $key,
                'gamets' => (int) $point['gamets'],
            ];
            $connection->executeStatement(
                'DELETE FROM core_plugin_save_store WHERE plugin_id = :plugin AND playthrough_id = :playthrough '
                . 'AND store_key = :key AND gamets < :gamets AND gamets > ('
                . 'SELECT MAX(gamets) FROM core_save_point WHERE playthrough_id = :playthrough AND gamets <= :gamets)',
                $parameters
            );
            $connection->executeStatement(
                'INSERT INTO core_plugin_save_store (plugin_id, playthrough_id, store_key, gamets, value, updated_at) '
                . 'VALUES (:plugin, :playthrough, :key, :gamets, CAST(:value AS jsonb), :now) '
                . 'ON CONFLICT (plugin_id, playthrough_id, store_key, gamets) DO UPDATE SET value = EXCLUDED.value, updated_at = EXCLUDED.updated_at',
                $parameters + ['value' => $json, 'now' => self::format($now)]
            );

            return true;
        });
    }

    /**
     * Returns the keys of the active playthrough's save-aware store that hold a value and start with a prefix, in order.
     *
     * @return list<string>
     */
    public static function saveStoreKeys(string $pluginId, string $prefix): array
    {
        $pattern = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';

        return array_map('strval', self::connection()->fetchFirstColumn(
            'SELECT store_key FROM (SELECT DISTINCT ON (s.store_key) s.store_key, s.value FROM core_plugin_save_store s '
            . 'JOIN core_playthrough p ON p.playthrough_id = s.playthrough_id AND p.active '
            . "WHERE s.plugin_id = :plugin AND s.store_key LIKE :pattern ESCAPE '\\' ORDER BY s.store_key, s.gamets DESC) newest "
            . 'WHERE value IS NOT NULL ORDER BY store_key',
            ['plugin' => $pluginId, 'pattern' => $pattern]
        ));
    }

    /**
     * Deletes the save-aware store rows written after a save or load point. A row at that exact time stays.
     */
    public static function rewindSaveStore(string $playthroughId, int $gamets): void
    {
        self::connection()->executeStatement(
            'DELETE FROM core_plugin_save_store WHERE playthrough_id = :playthrough AND gamets > :gamets',
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
    }

    /**
     * Returns the names of the tables in a schema, in order.
     *
     * @return list<string>
     */
    public static function schemaTables(string $schema): array
    {
        if (!self::isPostgres()) {
            return [];
        }

        return array_map('strval', self::connection()->fetchFirstColumn(
            'SELECT tablename FROM pg_tables WHERE schemaname = :schema ORDER BY tablename',
            ['schema' => $schema]
        ));
    }

    /**
     * Drops a schema with everything in it, and what depends on it elsewhere (views, foreign keys).
     */
    public static function dropSchema(string $schema): void
    {
        $connection = self::connection();
        if (!self::isPostgres()) {
            return;
        }
        $connection->executeStatement('DROP SCHEMA IF EXISTS ' . $connection->quoteSingleIdentifier($schema) . ' CASCADE');
    }

    /**
     * Creates a schema when it is missing; a database without schemas (SQLite in tests) skips it.
     */
    public static function createSchema(string $schema): void
    {
        $connection = self::connection();
        if (!self::isPostgres()) {
            return;
        }
        $connection->executeStatement('CREATE SCHEMA IF NOT EXISTS ' . $connection->quoteSingleIdentifier($schema));
    }

    /**
     * Gives a schema, and the tables, views and sequences the login owns in it, to a role, in a savepoint.
     *
     * @throws Throwable When the login may not; the savepoint is rolled back and an open transaction goes on.
     */
    public static function giveSchemaTo(string $schema, string $role): void
    {
        self::connection()->transactional(static function (Connection $connection) use ($schema, $role): void {
            $connection->executeStatement(sprintf(self::ADOPT_SCHEMA_SQL, $connection->quote($schema), $connection->quote($role)));
        });
    }

    /**
     * Creates a role when missing, joins it and lets it read the core schema, each step only when the login may.
     *
     * A step the login may not do is skipped inside the SQL; usableRole() then tells whether the role can be used.
     *
     * @throws Throwable On an unexpected database error; the savepoint is rolled back and an open transaction goes on.
     */
    public static function setUpRole(string $role): void
    {
        if (!self::isPostgres()) {
            return;
        }
        self::connection()->transactional(static function (Connection $connection) use ($role): void {
            $connection->executeStatement(sprintf(self::SET_UP_ROLE_SQL, $connection->quote($role)));
        });
    }

    /**
     * Tells whether this login can switch to a role and the role can read the core schema.
     */
    public static function usableRole(string $role): bool
    {
        $connection = self::connection();
        if (!self::isPostgres()) {
            return false;
        }
        $mode = (int) $connection->fetchOne('SHOW server_version_num') >= 160000 ? 'SET' : 'MEMBER';

        return (bool) $connection->fetchOne(
            "SELECT to_regrole(quote_ident(:role)) IS NOT NULL AND pg_has_role(current_user, :role, '{$mode}') "
            . "AND has_schema_privilege(:role, current_schema(), 'USAGE')",
            ['role' => $role]
        );
    }

    /**
     * Runs plugin SQL with its schema first on the search path, a statement timeout and, when given, a role.
     *
     * chim.plugin_id holds the plugin's id meanwhile; the guards of the core tables plugin SQL may write
     * read it to let the plugin change only its own rows and key.
     *
     * Each call runs in its own transaction, or in a savepoint of an open one. SET LOCAL ends with a
     * transaction, not a savepoint, so inside an open one the role, path, timeouts and plugin id are put back before
     * the savepoint is released: core code that runs next never runs as the plugin role. A failure rolls back to the
     * savepoint, which puts them back too. $lockTimeoutMs, when given, limits how long the SQL waits for a lock.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function asPlugin(string $pluginId, string $schema, ?string $role, int $timeoutMs, callable $work, ?int $lockTimeoutMs = null): mixed
    {
        $connection = self::connection();
        if (!self::isPostgres()) {
            return $work();
        }
        $nested = $connection->isTransactionActive();
        $connection->beginTransaction();
        try {
            $previous = $nested ? $connection->fetchAssociative(
                "SELECT current_setting('role') AS role, current_setting('search_path') AS path, "
                . "current_setting('statement_timeout') AS timeout, current_setting('lock_timeout') AS lock, "
                . "COALESCE(current_setting('chim.plugin_id', true), '') AS plugin"
            ) : false;
            $connection->executeStatement(
                "SELECT set_config('search_path', quote_ident(:schema) || ', ' || current_setting('search_path'), true), "
                . "set_config('statement_timeout', :timeout, true), set_config('chim.plugin_id', :plugin, true)",
                ['schema' => $schema, 'timeout' => $timeoutMs . 'ms', 'plugin' => $pluginId]
            );
            if ($lockTimeoutMs !== null) {
                $connection->executeStatement("SELECT set_config('lock_timeout', :lock, true)", ['lock' => $lockTimeoutMs . 'ms']);
            }
            if ($role !== null) {
                $connection->executeStatement('SET LOCAL ROLE ' . $connection->quoteSingleIdentifier($role));
            }
            $result = $work();
            if ($previous !== false) {
                $connection->executeStatement(
                    "SELECT set_config('role', :role, true), set_config('search_path', :path, true), "
                    . "set_config('statement_timeout', :timeout, true), set_config('lock_timeout', :lock, true), "
                    . "set_config('chim.plugin_id', :plugin, true)",
                    $previous
                );
            }
            $connection->commit();

            return $result;
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Tells whether a database error is PostgreSQL stopping a statement at its statement_timeout.
     */
    public static function isStatementTimeout(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DriverException && $cause->getSQLState() === '57014') {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns what pg_dump needs to reach this database.
     *
     * @return array{host: string, port: int, user: string, password: string, dbname: string}
     */
    public static function connectionSettings(): array
    {
        $parameters = self::connection()->getParams();

        return [
            'host' => (string) ($parameters['host'] ?? '127.0.0.1'),
            'port' => (int) ($parameters['port'] ?? 5432),
            'user' => (string) ($parameters['user'] ?? ''),
            'password' => (string) ($parameters['password'] ?? ''),
            'dbname' => (string) ($parameters['dbname'] ?? ''),
        ];
    }

    /**
     * Writes the rows of every table in a schema as COPY blocks that psql loads back; the backup when pg_dump cannot run.
     *
     * @param resource $stream
     */
    public static function copySchemaData(string $schema, $stream): void
    {
        $connection = self::connection();
        $native = $connection->getNativeConnection();
        foreach (self::schemaTables($schema) as $table) {
            $name = $connection->quoteSingleIdentifier($schema) . '.' . $connection->quoteSingleIdentifier($table);
            $rows = $native instanceof \Pdo\Pgsql ? $native->copyToArray($name) : $native->pgsqlCopyToArray($name);
            fwrite($stream, "COPY {$name} FROM stdin;\n" . implode('', $rows ?: []) . "\\.\n\n");
        }
    }

    /**
     * Returns the stored value of a key as JSON text, or null when the key is not stored.
     */
    public static function storeGet(string $pluginId, string $key): ?string
    {
        $value = self::connection()->fetchOne(
            'SELECT value FROM core_plugin_store WHERE plugin_id = :plugin AND store_key = :key',
            ['plugin' => $pluginId, 'key' => $key]
        );

        return $value === false ? null : (string) $value;
    }

    /**
     * Stores a value, given as JSON text, under a key.
     */
    public static function storeSet(string $pluginId, string $key, string $json, DateTimeImmutable $now): void
    {
        self::connection()->executeStatement(
            'INSERT INTO core_plugin_store (plugin_id, store_key, value, updated_at) VALUES (:plugin, :key, CAST(:value AS jsonb), :now) '
            . 'ON CONFLICT (plugin_id, store_key) DO UPDATE SET value = EXCLUDED.value, updated_at = EXCLUDED.updated_at',
            ['plugin' => $pluginId, 'key' => $key, 'value' => $json, 'now' => self::format($now)]
        );
    }

    /**
     * Removes a key; returns whether it was stored.
     */
    public static function storeDelete(string $pluginId, string $key): bool
    {
        return self::connection()->delete('core_plugin_store', ['plugin_id' => $pluginId, 'store_key' => $key]) > 0;
    }

    /**
     * Returns the stored keys that start with a prefix, in order.
     *
     * @return list<string>
     */
    public static function storeKeys(string $pluginId, string $prefix): array
    {
        $pattern = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';

        return array_map('strval', self::connection()->fetchFirstColumn(
            "SELECT store_key FROM core_plugin_store WHERE plugin_id = :plugin AND store_key LIKE :pattern ESCAPE '\\' ORDER BY store_key",
            ['plugin' => $pluginId, 'pattern' => $pattern]
        ));
    }

    /**
     * Stores a tag of the plugin on a context event and tells whether the event exists; a tag stored before is kept.
     *
     * The tag is refused when the event already holds $maxTags tags of this plugin.
     */
    public static function tagEvent(string $pluginId, int $eventId, string $tag, int $maxTags, DateTimeImmutable $now): bool
    {
        // One statement, so the count and the insert see the same rows; ON CONFLICT keeps a repeated tag.
        $inserted = self::connection()->executeStatement(
            'INSERT INTO core_plugin_event_tag (plugin_id, event_id, tag, created_at) '
            . 'SELECT :plugin, e.id, :tag, :now FROM core_context_event e WHERE e.id = :event '
            . 'AND (SELECT COUNT(*) FROM core_plugin_event_tag t WHERE t.plugin_id = :plugin AND t.event_id = :event) < :max '
            . 'ON CONFLICT (plugin_id, event_id, tag) DO NOTHING',
            ['plugin' => $pluginId, 'event' => $eventId, 'tag' => $tag, 'now' => self::format($now), 'max' => $maxTags]
        );
        if ($inserted > 0) {
            return true;
        }

        return self::connection()->fetchOne(
            'SELECT 1 FROM core_plugin_event_tag WHERE plugin_id = :plugin AND event_id = :event AND tag = :tag',
            ['plugin' => $pluginId, 'event' => $eventId, 'tag' => $tag]
        ) !== false;
    }

    /**
     * Returns the plugin's tags of a context event, oldest first.
     *
     * @return list<string>
     */
    public static function eventTags(string $pluginId, int $eventId): array
    {
        return array_map('strval', self::connection()->fetchFirstColumn(
            'SELECT tag FROM core_plugin_event_tag WHERE plugin_id = :plugin AND event_id = :event ORDER BY created_at, tag',
            ['plugin' => $pluginId, 'event' => $eventId]
        ));
    }

    /**
     * Sets the plugin's hide flag or note on a context event and tells whether the event exists.
     *
     * $hidden null keeps the flag; $note false keeps the note and null clears it. A mark left with neither is deleted.
     */
    public static function markEvent(string $pluginId, int $eventId, ?bool $hidden, string|false|null $note, DateTimeImmutable $now): bool
    {
        return self::connection()->transactional(static function (Connection $connection) use ($pluginId, $eventId, $hidden, $note, $now): bool {
            if ($connection->fetchOne('SELECT 1 FROM core_context_event WHERE id = ?', [$eventId]) === false) {
                return false;
            }
            $connection->executeStatement(
                'INSERT INTO core_plugin_event_mark (plugin_id, event_id, hidden, note, updated_at) '
                . 'VALUES (:plugin, :event, :hidden, :note, :now) ON CONFLICT (plugin_id, event_id) DO UPDATE SET '
                . 'hidden = CASE WHEN :keepHidden THEN core_plugin_event_mark.hidden ELSE EXCLUDED.hidden END, '
                . 'note = CASE WHEN :keepNote THEN core_plugin_event_mark.note ELSE EXCLUDED.note END, updated_at = EXCLUDED.updated_at',
                [
                    'plugin' => $pluginId, 'event' => $eventId, 'hidden' => $hidden ?? false, 'note' => is_string($note) ? $note : null,
                    'now' => self::format($now), 'keepHidden' => $hidden === null, 'keepNote' => $note === false,
                ],
                ['hidden' => ParameterType::BOOLEAN, 'keepHidden' => ParameterType::BOOLEAN, 'keepNote' => ParameterType::BOOLEAN]
            );
            $connection->executeStatement(
                'DELETE FROM core_plugin_event_mark WHERE plugin_id = ? AND event_id = ? AND NOT hidden AND note IS NULL',
                [$pluginId, $eventId]
            );

            return true;
        });
    }

    /**
     * Returns the plugin's mark of a context event, or null when it has none.
     *
     * @return array{hidden: bool, note: string|null}|null
     */
    public static function eventMark(string $pluginId, int $eventId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT hidden, note FROM core_plugin_event_mark WHERE plugin_id = ? AND event_id = ?',
            [$pluginId, $eventId]
        );

        return $row === false ? null : ['hidden' => (bool) $row['hidden'], 'note' => $row['note'] === null ? null : (string) $row['note']];
    }

    /**
     * Returns the marks enabled plugins put on these events: which are hidden, and their notes in plugin id order.
     *
     * @param list<int> $eventIds
     * @return array<int, array{hidden: bool, notes: list<string>}>
     */
    public static function enabledEventMarks(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT m.event_id, m.hidden, m.note FROM core_plugin_event_mark m JOIN core_plugins p ON p.id = m.plugin_id '
            . 'WHERE m.event_id IN (:events) AND p.state = :enabled ORDER BY m.event_id, m.plugin_id',
            ['events' => $eventIds, 'enabled' => PluginState::Enabled->value],
            ['events' => ArrayParameterType::INTEGER]
        );
        $marks = [];
        foreach ($rows as $row) {
            $mark = $marks[(int) $row['event_id']] ?? ['hidden' => false, 'notes' => []];
            $mark['hidden'] = $mark['hidden'] || (bool) $row['hidden'];
            if ($row['note'] !== null) {
                $mark['notes'][] = (string) $row['note'];
            }
            $marks[(int) $row['event_id']] = $mark;
        }

        return $marks;
    }

    /**
     * Records that the plugin changed a profile or setting: $first is kept from the first change, $latest replaces its keys.
     *
     * The caller's transaction, if any, holds the write.
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $latest
     */
    public static function recordChange(string $pluginId, string $kind, string $target, array $first, array $latest, DateTimeImmutable $now): void
    {
        self::connection()->executeStatement(
            'INSERT INTO core_plugin_change (plugin_id, kind, target, value, created_at, updated_at) '
            . 'VALUES (:plugin, :kind, :target, CAST(:value AS jsonb) || CAST(:latest AS jsonb), :now, :now) '
            . 'ON CONFLICT (plugin_id, kind, target) DO UPDATE SET value = core_plugin_change.value || CAST(:latest AS jsonb), updated_at = :now',
            [
                'plugin' => $pluginId, 'kind' => $kind, 'target' => $target, 'now' => self::format($now),
                'value' => json_encode((object) $first, JSON_THROW_ON_ERROR), 'latest' => json_encode((object) $latest, JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * Returns the plugin's change records of one kind, oldest first.
     *
     * @return list<array{target: string, value: array<string, mixed>}>
     */
    public static function changes(string $pluginId, string $kind): array
    {
        return array_map(static fn (array $row): array => [
            'target' => (string) $row['target'],
            'value' => (array) json_decode((string) $row['value'], true, 512, JSON_THROW_ON_ERROR),
        ], self::connection()->fetchAllAssociative(
            'SELECT target, value FROM core_plugin_change WHERE plugin_id = ? AND kind = ? ORDER BY created_at, target',
            [$pluginId, $kind]
        ));
    }

    /**
     * Returns the newest change record of another plugin to the same target, made at or after this plugin's own, or null.
     *
     * @return array{plugin_id: string, value: array<string, mixed>}|null
     */
    public static function laterChange(string $pluginId, string $kind, string $target): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT other.plugin_id, other.value FROM core_plugin_change other '
            . 'JOIN core_plugin_change own ON own.plugin_id = :plugin AND own.kind = other.kind AND own.target = other.target '
            . 'WHERE other.kind = :kind AND other.target = :target AND other.plugin_id <> :plugin AND other.updated_at >= own.updated_at '
            . 'ORDER BY other.updated_at DESC, other.plugin_id LIMIT 1',
            ['plugin' => $pluginId, 'kind' => $kind, 'target' => $target]
        );

        return $row === false ? null : [
            'plugin_id' => (string) $row['plugin_id'],
            'value' => (array) json_decode((string) $row['value'], true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Deletes one change record of the plugin.
     */
    public static function forgetChange(string $pluginId, string $kind, string $target): void
    {
        self::connection()->delete('core_plugin_change', ['plugin_id' => $pluginId, 'kind' => $kind, 'target' => $target]);
    }

    /**
     * Returns the plugin's entry of an NPC's plugins_data as JSON text, or null when it has none.
     */
    public static function npcData(int $characterId, string $pluginId): ?string
    {
        $value = self::connection()->fetchOne(
            'SELECT plugins_data -> :plugin FROM core_npc WHERE character_id = :id',
            ['plugin' => $pluginId, 'id' => $characterId]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Replaces the plugin's entry of an NPC's plugins_data, or removes it with null. A missing NPC or a stale timeline returns false.
     *
     * Only this key changes. The timeline lock keeps a concurrent switch from redirecting the write.
     */
    public static function setNpcData(int $characterId, string $pluginId, ?string $json, ?int $expectedRevision = null): bool
    {
        return self::connection()->transactional(static function (Connection $connection) use ($characterId, $pluginId, $json, $expectedRevision): bool {
            // Refuse a write that straddles a save or switch. Hold the lock through the projected row update.
            $query = 'SELECT control_revision FROM core_timeline_control WHERE control_id = 1';
            $revision = $connection->fetchOne($query);
            if ($revision === false || ($expectedRevision !== null && $expectedRevision !== (int) $revision)
                || $revision !== $connection->fetchOne($query . ' FOR SHARE')) {
                return false;
            }

            if ($json === null) {
                return $connection->executeStatement(
                    'UPDATE core_npc SET plugins_data = COALESCE(plugins_data, CAST(\'{}\' AS jsonb)) - CAST(:plugin AS text) '
                    . 'WHERE character_id = :id',
                    ['plugin' => $pluginId, 'id' => $characterId]
                ) > 0;
            }

            return $connection->executeStatement(
                "UPDATE core_npc SET plugins_data = jsonb_set(CASE WHEN jsonb_typeof(plugins_data) = 'object' THEN plugins_data "
                . "ELSE CAST('{}' AS jsonb) END, ARRAY[CAST(:plugin AS text)], CAST(:data AS jsonb), true) WHERE character_id = :id",
                ['plugin' => $pluginId, 'data' => $json, 'id' => $characterId]
            ) > 0;
        });
    }

    /**
     * Returns the names of the plugin's migration files already run.
     *
     * @return list<string>
     */
    public static function appliedMigrations(string $pluginId): array
    {
        return array_map('strval', self::connection()->fetchFirstColumn(
            'SELECT name FROM core_plugin_migrations WHERE plugin_id = :plugin ORDER BY name',
            ['plugin' => $pluginId]
        ));
    }

    /**
     * Runs one migration file as plugin SQL (asPlugin()) and records it as the login, in one transaction.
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
        self::connection()->transactional(static function (Connection $connection) use ($pluginId, $name, $sql, $now, $schema, $role, $timeoutMs, $lockTimeoutMs): void {
            self::asPlugin($pluginId, $schema, $role, $timeoutMs, static fn (): int|string => $connection->executeStatement($sql), $lockTimeoutMs);
            $connection->insert('core_plugin_migrations', [
                'plugin_id' => $pluginId,
                'name' => $name,
                'applied_at' => self::format($now),
            ]);
        });
    }

    /**
     * Runs the undo file of a migration as plugin SQL, when there is one, and forgets the migration, in one transaction.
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
        self::connection()->transactional(static function (Connection $connection) use ($pluginId, $name, $sql, $schema, $role, $timeoutMs, $lockTimeoutMs): void {
            if ($sql !== null) {
                self::asPlugin($pluginId, $schema, $role, $timeoutMs, static fn (): int|string => $connection->executeStatement($sql), $lockTimeoutMs);
            }
            $connection->delete('core_plugin_migrations', ['plugin_id' => $pluginId, 'name' => $name]);
        });
    }

    /**
     * Deletes the plugin's stores, queued events, event tags and marks, change records, migration records, Oghma rows
     * and NPC data, saved NPC states included.
     *
     * The saved states change too, so loading an older save does not bring
     * the data back; their hash is recomputed the way save points compute it.
     */
    public static function purge(string $pluginId): void
    {
        self::connection()->transactional(static function (Connection $connection) use ($pluginId): void {
            // Save, switch and restore use this lock before touching the same runtime stores.
            $connection->fetchOne('SELECT control_id FROM core_timeline_control WHERE control_id = 1 FOR UPDATE');
            $parameters = ['plugin' => $pluginId];
            $connection->executeStatement('DELETE FROM core_plugin_store WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_plugin_save_store WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_plugin_events WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_plugin_event_tag WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_plugin_event_mark WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_plugin_change WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_plugin_migrations WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement('DELETE FROM core_oghma_custom WHERE plugin_id = :plugin', $parameters);
            $connection->executeStatement(
                "UPDATE core_npc SET plugins_data = plugins_data - CAST(:plugin AS text) "
                . "WHERE jsonb_typeof(plugins_data) = 'object' AND jsonb_exists(plugins_data, :plugin)",
                $parameters
            );
            foreach (['core_npc_history', 'core_npc_runtime_history', 'core_npc_runtime'] as $table) {
                $connection->executeStatement(
                    "UPDATE {$table} SET state = state #- ARRAY['plugins_data', CAST(:plugin AS text)], "
                    . "state_hash = md5((state #- ARRAY['plugins_data', CAST(:plugin AS text)])::text) "
                    . "WHERE jsonb_typeof(state -> 'plugins_data') = 'object' AND jsonb_exists(state -> 'plugins_data', :plugin)",
                    $parameters
                );
            }
        });
    }

    /**
     * Runs a query on the plugin's own tables and returns every row.
     *
     * @param array<int|string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    public static function fetchAll(string $sql, array $parameters): array
    {
        return self::connection()->fetchAllAssociative($sql, $parameters);
    }

    /**
     * Runs a statement on the plugin's own tables and returns the number of rows changed.
     *
     * @param array<int|string, mixed> $parameters
     */
    public static function execute(string $sql, array $parameters): int
    {
        return (int) self::connection()->executeStatement($sql, $parameters);
    }

    /**
     * Runs a callable in one database transaction and returns its result.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function transactional(callable $work): mixed
    {
        return self::connection()->transactional(static fn (): mixed => $work());
    }

    /**
     * Writes a time the way PreciseDateTimeType stores it, in UTC.
     */
    private static function format(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }

    /**
     * Takes the session advisory lock of a text key, waiting for it; a database without such locks (SQLite in tests) skips it.
     */
    public static function holdAdvisoryLock(string $key): void
    {
        $connection = self::connection();
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->fetchOne('SELECT pg_advisory_lock(hashtext(?))', [$key]);
        }
    }

    /**
     * Takes the session advisory lock of a text key only when it is free; true when taken. A database without
     * such locks (SQLite in tests) always gives it.
     */
    public static function tryAdvisoryLock(string $key): bool
    {
        $connection = self::connection();
        if (!($connection->getDatabasePlatform() instanceof PostgreSQLPlatform)) {
            return true;
        }

        return (bool) $connection->fetchOne('SELECT pg_try_advisory_lock(hashtext(?))', [$key]);
    }

    /**
     * Frees the session advisory lock holdAdvisoryLock() took.
     */
    public static function releaseAdvisoryLock(string $key): void
    {
        $connection = self::connection();
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->fetchOne('SELECT pg_advisory_unlock(hashtext(?))', [$key]);
        }
    }

    /**
     * Tells whether another session holds the advisory lock of a text key; false on a database without such locks.
     */
    public static function advisoryLockHeldElsewhere(string $key): bool
    {
        $connection = self::connection();
        if (!($connection->getDatabasePlatform() instanceof PostgreSQLPlatform)) {
            return false;
        }
        // A shared lock conflicts only with the exclusive one holdAdvisoryLock() takes; it is freed again at once.
        if (!(bool) $connection->fetchOne('SELECT pg_try_advisory_lock_shared(hashtext(?))', [$key])) {
            return true;
        }
        $connection->fetchOne('SELECT pg_advisory_unlock_shared(hashtext(?))', [$key]);

        return false;
    }

    /**
     * Tells whether the connection is PostgreSQL; some tests run on SQLite, which has no schemas, roles or timeouts.
     */
    private static function isPostgres(): bool
    {
        return self::connection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     *
     * @throws LogicException When Database::boot() has not configured the DAO.
     */
    private static function connection(): Connection
    {
        $instance = self::$instance ?? throw new LogicException(
            'PluginDataDAO must be configured through Database::boot() before use.'
        );

        return $instance->entityManager->getConnection();
    }
}
