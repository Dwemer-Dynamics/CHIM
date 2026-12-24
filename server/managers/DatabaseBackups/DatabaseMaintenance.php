<?php

/**
 * Reports on and maintains the chim database as its owning role; nothing here needs superuser rights.
 *
 * Nothing runs when the page opens. A check reads PostgreSQL's own statistics (sizes, dead rows, last vacuum) and
 * lists leftover test schemas; it reads no table data. The actions never delete user data:
 * - VACUUM (ANALYZE) of the whole database, online, frees dead rows for reuse and refreshes planner statistics;
 * - compacting the system catalogs (VACUUM FULL, one catalog table at a time with a short lock timeout) gives the disk
 *   space of dead catalog rows back; it locks one catalog table for a moment, so a busy table is skipped, not waited on;
 * - dropping leftover test schemas, which the test suite (tests/SaveState/Support/PostgresTestSchema.php) creates in
 *   the configured database and leaves behind when a run is interrupted. They are not chim data and are never in a
 *   backup.
 * One maintenance action runs at a time (a PostgreSQL advisory lock).
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use Doctrine\DBAL\Connection;

final class DatabaseMaintenance
{
    public const TEST_SCHEMA = '/\Achim_test_[0-9a-f]{12}\z/';

    /** Arbitrary constant key for pg_try_advisory_lock, so two maintenance actions never overlap. */
    private const LOCK_KEY = 7_302_118_441;

    private const CATALOG_LOCK_TIMEOUT = '3s';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Reads sizes, dead rows and leftover schemas from PostgreSQL's statistics.
     *
     * @return array<string, mixed>
     */
    public function check(): array
    {
        $sizes = $this->connection->fetchAssociative(<<<'SQL'
            SELECT pg_database_size(current_database()) AS database_bytes,
                   COALESCE(sum(pg_total_relation_size(c.oid)) FILTER (WHERE n.nspname = 'public' AND c.relkind IN ('r', 'm')), 0) AS public_bytes,
                   COALESCE(sum(pg_total_relation_size(c.oid)) FILTER (WHERE n.nspname = 'pg_catalog' AND c.relkind = 'r' AND NOT c.relisshared), 0) AS catalog_bytes
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname IN ('public', 'pg_catalog')
            SQL);
        $tables = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT s.schemaname AS schema, s.relname AS table, s.n_live_tup AS live_rows, s.n_dead_tup AS dead_rows,
                   pg_total_relation_size(s.relid) AS bytes,
                   to_char(greatest(s.last_vacuum, s.last_autovacuum) AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS last_vacuum
            FROM pg_stat_all_tables s JOIN pg_class c ON c.oid = s.relid
            WHERE s.schemaname IN ('public', 'pg_catalog') AND NOT c.relisshared AND s.n_dead_tup > 0
            ORDER BY s.n_dead_tup DESC, s.relname
            LIMIT 10
            SQL);
        $schemas = [];
        foreach ($this->leftoverSchemas() as $schema) {
            $schemas[] = $schema + ['droppable' => preg_match(self::TEST_SCHEMA, $schema['name']) === 1 && $schema['owned']];
        }

        return [
            'database_bytes' => (int) $sizes['database_bytes'],
            'public_bytes' => (int) $sizes['public_bytes'],
            'catalog_bytes' => (int) $sizes['catalog_bytes'],
            'tables' => array_map(static fn (array $row): array => [
                'schema' => (string) $row['schema'], 'table' => (string) $row['table'],
                'live_rows' => (int) $row['live_rows'], 'dead_rows' => (int) $row['dead_rows'],
                'bytes' => (int) $row['bytes'], 'last_vacuum' => $row['last_vacuum'] === null ? null : (string) $row['last_vacuum'],
            ], $tables),
            'schemas' => $schemas,
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Runs one action under the maintenance lock and returns what it did.
     *
     * @param list<string> $schemas For drop_test_schemas: the schemas the person reviewed.
     * @return array<string, mixed>|null Null when another maintenance action holds the lock.
     */
    public function run(string $action, array $schemas = []): ?array
    {
        if ((int) $this->connection->fetchOne('SELECT CASE WHEN pg_try_advisory_lock(?) THEN 1 ELSE 0 END', [self::LOCK_KEY]) !== 1) {
            return null;
        }
        try {
            $before = (int) $this->connection->fetchOne('SELECT pg_database_size(current_database())');
            $result = match ($action) {
                'vacuum_analyze' => $this->vacuumAnalyze(),
                'compact_catalog' => $this->compactCatalog(),
                'drop_test_schemas' => $this->dropTestSchemas($schemas),
                default => throw new \InvalidArgumentException('Unknown maintenance action.'),
            };
            $after = (int) $this->connection->fetchOne('SELECT pg_database_size(current_database())');

            return $result + ['action' => $action, 'database_bytes_before' => $before, 'database_bytes_after' => $after];
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function vacuumAnalyze(): array
    {
        // VACUUM cannot run inside a transaction; DBAL runs a plain statement outside one. Shared catalogs belong to
        // the whole cluster and are skipped by PostgreSQL with a notice.
        $this->connection->executeStatement('VACUUM (ANALYZE)');

        return ['message' => 'Vacuumed and analyzed the database.'];
    }

    /**
     * @return array<string, mixed>
     */
    private function compactCatalog(): array
    {
        $tables = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'pg_catalog' AND c.relkind = 'r' AND NOT c.relisshared
            ORDER BY pg_total_relation_size(c.oid) DESC
            SQL);
        $compacted = [];
        $skipped = [];
        $this->connection->executeStatement("SET lock_timeout = '" . self::CATALOG_LOCK_TIMEOUT . "'");
        try {
            foreach ($tables as $table) {
                if (!is_string($table) || preg_match('/\Apg_[a-z_]+\z/', $table) !== 1) {
                    continue;
                }
                try {
                    $this->connection->executeStatement('VACUUM (FULL, ANALYZE) pg_catalog.' . $table);
                    $compacted[] = $table;
                } catch (\Doctrine\DBAL\Exception $exception) {
                    // A catalog table another session is using is skipped rather than waited on.
                    $skipped[] = $table;
                }
            }
        } finally {
            $this->connection->executeStatement('RESET lock_timeout');
        }

        return [
            'message' => 'Compacted ' . count($compacted) . ' system catalog tables'
                . ($skipped === [] ? '.' : '; skipped busy tables: ' . implode(', ', array_slice($skipped, 0, 5)) . '. Run it again later for those.'),
            'compacted' => count($compacted),
            'skipped' => $skipped,
        ];
    }

    /**
     * @param list<string> $reviewed
     * @return array<string, mixed>
     */
    private function dropTestSchemas(array $reviewed): array
    {
        $droppable = [];
        foreach ($this->leftoverSchemas() as $schema) {
            if ($schema['owned'] && preg_match(self::TEST_SCHEMA, $schema['name']) === 1) {
                $droppable[] = $schema['name'];
            }
        }
        $dropped = [];
        foreach ($reviewed as $name) {
            if (preg_match(self::TEST_SCHEMA, $name) === 1 && in_array($name, $droppable, true)) {
                $this->connection->executeStatement('DROP SCHEMA "' . $name . '" CASCADE');
                $dropped[] = $name;
            }
        }

        $noun = count($dropped) === 1 ? 'schema' : 'schemas';

        return ['message' => 'Dropped ' . count($dropped) . " leftover test {$noun}.", 'dropped' => $dropped];
    }

    /**
     * Leftover test schemas, with their size and whether this role owns them.
     *
     * @return list<array{name: string, kind: string, bytes: int, owned: bool}>
     */
    private function leftoverSchemas(): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT n.nspname AS name, CASE WHEN pg_has_role(n.nspowner, 'USAGE') THEN 1 ELSE 0 END AS owned,
                   COALESCE((SELECT sum(pg_total_relation_size(c.oid)) FROM pg_class c WHERE c.relnamespace = n.oid AND c.relkind IN ('r', 'm')), 0) AS bytes
            FROM pg_namespace n
            WHERE n.nspname LIKE 'chim\_test\_%'
            ORDER BY n.nspname
            SQL);
        $schemas = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $kind = 'other';
            if (preg_match(self::TEST_SCHEMA, $name) === 1) {
                $kind = 'test';
            }
            $schemas[] = ['name' => $name, 'kind' => $kind, 'bytes' => (int) $row['bytes'], 'owned' => (int) $row['owned'] === 1];
        }

        return $schemas;
    }
}
