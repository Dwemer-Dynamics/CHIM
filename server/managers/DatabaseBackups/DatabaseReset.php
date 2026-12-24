<?php

/**
 * Clears all game data from the chim database, keeping the configuration, after a verified safety backup.
 *
 * "Game data" is every row that belongs to a playthrough: the core_playthrough rows and every table with a
 * playthrough_id column, found from the schema at run time so a new playthrough table is covered without a list here.
 * Where that column allows NULL, the table also holds shared rows (core_location keeps the shared location catalog
 * that way), so only its rows with a playthrough go. Rows in
 * other tables that cascade from those rows (receipts, timeline rows, location markers of per-playthrough locations)
 * go with them through their foreign keys. PlaythroughDeleteDAO::KEPT_TABLES (Character Creator recipes) are left
 * alone, as in a single save delete. Settings, profiles, connectors, keys, NPC registrations, Oghma articles,
 * the location catalog, prompts and plugins stay. The runtime queues and the LLM request log are cleared only when
 * asked. Plugin schemas (plugin_<id>) are not scanned: as after a single save delete, the caller sends plugins
 * playthrough.deleted for each playthrough reset() returns, and they remove their own rows.
 *
 * The caller makes the safety backup first (DatabaseBackupEditor); this class only deletes, in one transaction that
 * holds the timeline control row, the same lock playthrough copies and save restores take, with a lock timeout so it
 * fails instead of waiting behind a long write.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use Chim\Core\DbManager\Dao\PlaythroughDeleteDAO;
use Doctrine\DBAL\Connection;

final class DatabaseReset
{
    /** Diagnostic and queue tables, cleared only on request. */
    public const LOG_TABLES = ['core_message_queue', 'core_dialogue_request', 'core_llm_request_log'];

    private const LOCK_TIMEOUT = '10s';

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Counts the rows a reset would delete, per table, without changing anything.
     *
     * @return array{tables: array<string, int>, total: int}
     */
    public function preview(bool $includeLogs): array
    {
        $counts = [];
        $shared = $this->sharedRowTables();
        foreach ($this->tables($includeLogs) as $table) {
            $where = in_array($table, $shared, true) ? ' WHERE playthrough_id IS NOT NULL' : '';
            $count = (int) $this->connection->fetchOne('SELECT count(*) FROM public.' . $table . $where);
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }
        arsort($counts);

        return ['tables' => $counts, 'total' => array_sum($counts)];
    }

    /**
     * Deletes the game data (and the logs when asked) in one transaction and returns the rows deleted per table and
     * the deleted playthroughs.
     *
     * @return array{tables: array<string, int>, total: int, playthrough_ids: list<string>}
     * @throws \Throwable When any delete fails; the transaction is rolled back and nothing changes.
     */
    public function reset(bool $includeLogs): array
    {
        $tables = $this->tables($includeLogs);
        $shared = $this->sharedRowTables();

        return $this->connection->transactional(function (Connection $connection) use ($tables, $shared): array {
            $connection->executeStatement("SET LOCAL lock_timeout = '" . self::LOCK_TIMEOUT . "'");
            if ($connection->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR UPDATE') === false) {
                throw new \RuntimeException('The timeline control row is missing; run the database migrations first.');
            }
            // Plugins are told about each one after the commit.
            $playthroughs = array_map('strval', $connection->fetchFirstColumn('SELECT playthrough_id::text FROM public.core_playthrough'));
            $deleted = [];
            foreach ($tables as $table) {
                if ($table === 'core_playthrough') {
                    continue;
                }
                $where = in_array($table, $shared, true) ? ' WHERE playthrough_id IS NOT NULL' : '';
                $count = $connection->executeStatement('DELETE FROM public.' . $table . $where);
                if ($count > 0) {
                    $deleted[$table] = $count;
                }
            }
            // Last, so the tables that cascade from a playthrough are already empty and nothing is counted twice.
            $count = $connection->executeStatement('DELETE FROM public.core_playthrough');
            if ($count > 0) {
                $deleted['core_playthrough'] = $count;
            }
            arsort($deleted);

            return ['tables' => $deleted, 'total' => array_sum($deleted), 'playthrough_ids' => $playthroughs];
        });
    }

    /**
     * Playthrough tables whose playthrough_id allows NULL: their NULL rows are shared and are kept.
     *
     * @return list<string>
     */
    private function sharedRowTables(): array
    {
        return array_values(array_filter($this->connection->fetchFirstColumn(<<<'SQL'
            SELECT table_name FROM information_schema.columns
            WHERE table_schema = 'public' AND column_name = 'playthrough_id' AND is_nullable = 'YES'
            SQL), 'is_string'));
    }

    /**
     * The playthrough tables from the schema, plus the log tables when asked. Names are checked before use in SQL.
     *
     * @return list<string>
     */
    private function tables(bool $includeLogs): array
    {
        $names = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT DISTINCT c.table_name FROM information_schema.columns c
            JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
            WHERE c.table_schema = 'public' AND c.column_name = 'playthrough_id' AND t.table_type = 'BASE TABLE'
            ORDER BY c.table_name
            SQL);
        // Tables whose rows outlive a deleted playthrough (Character Creator recipes) stay, as in a single save delete.
        $names = array_diff($names, PlaythroughDeleteDAO::KEPT_TABLES);
        $names[] = 'core_playthrough';
        if ($includeLogs) {
            foreach (self::LOG_TABLES as $table) {
                if ($this->connection->fetchOne('SELECT to_regclass(?)', ['public.' . $table]) !== null) {
                    $names[] = $table;
                }
            }
        }

        return array_values(array_unique(array_filter(
            $names,
            static fn ($name): bool => is_string($name) && preg_match('/\Acore_[a-z0-9_]+\z/', $name) === 1
        )));
    }
}
