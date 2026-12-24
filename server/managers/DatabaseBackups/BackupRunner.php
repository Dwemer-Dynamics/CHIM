<?php

/**
 * Makes one verified backup of the chim database.
 *
 * pg_dump runs as the application's own database account, which owns the database, so no extra rights are needed.
 * The custom format is compressed and lets a later restore check the dump before it touches anything. pg_dump reads
 * one consistent snapshot, so the game and the workers keep running. Leftover test schemas are left out.
 *
 * A backup counts only when every step passed: pg_dump exited 0, pg_restore --list read the whole archive, the
 * SHA-256 was taken and the manifest was written. Until then it sits in a hidden temporary folder, which is removed on
 * failure, so a failed backup never appears in the list. One backup runs at a time (a lock file in the folder).
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use Chim\Core\DbManager\Database;
use Chim\Lib\ServerBuild;
use Doctrine\DBAL\Connection;
use RuntimeException;

final class BackupRunner
{
    /** The request log is the largest table and only diagnostic, so its rows may be left out. */
    public const REQUEST_LOG_TABLE = 'public.core_llm_request_log';

    /** Tables counted into the manifest so the page can say what a backup holds. */
    public const COUNTED_TABLES = [
        'core_playthrough', 'core_npc', 'core_memory', 'core_context_event', 'core_npc_diary', 'core_llm_request_log',
    ];

    private const PLAYTHROUGH_LIMIT = 50;

    /**
     * @param array<string, mixed> $config The application settings (config/config.inc.php).
     */
    public function __construct(private readonly array $config, private readonly BackupStore $store)
    {
    }

    /**
     * Makes, verifies and publishes one backup, and returns its manifest.
     *
     * @throws BackupBusy When another backup is running.
     * @throws RuntimeException When the folder is not ready or any step fails; nothing is left behind.
     */
    public function run(string $kind, string $label, bool $includeRequestLogs): array
    {
        $readiness = $this->store->readiness();
        if (!$readiness['ready']) {
            throw new RuntimeException('The backup folder is not ready (' . $readiness['reason'] . ').');
        }
        $lock = @fopen($this->store->directory() . '/.backup.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('The backup lock could not be opened.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupBusy('Another backup is running.');
            }
            return $this->runLocked($kind, BackupManifest::label($label), $includeRequestLogs);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function runLocked(string $kind, string $label, bool $includeRequestLogs): array
    {
        $id = BackupStore::newId($kind);
        $temporary = $this->store->createTemporary($id);
        try {
            $facts = $this->databaseFacts(Database::getEntityManager()->getConnection());
            $dump = $temporary . '/' . BackupStore::DUMP_FILE;
            $this->dump($dump, $includeRequestLogs);
            $this->verify($dump);
            @chmod($dump, 0640);
            $digest = hash_file('sha256', $dump);
            $bytes = filesize($dump);
            if ($digest === false || $bytes === false) {
                throw new RuntimeException('The finished dump could not be read back.');
            }
            $manifest = [
                'format' => BackupManifest::FORMAT,
                'id' => $id,
                'kind' => $kind,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'label' => $label,
                'database' => (string) $this->config['database'],
                'server_version' => $facts['server_version'],
                'schema_version' => $facts['schema_version'],
                'migration_count' => $facts['migration_count'],
                'chim_build' => ServerBuild::version(),
                'bytes' => $bytes,
                'sha256' => $digest,
                'verified' => true,
                'request_logs_included' => $includeRequestLogs,
                'playthroughs' => $facts['playthroughs'],
                'row_counts' => $facts['row_counts'],
            ];
            PgTools::writeFile($temporary . '/' . BackupStore::MANIFEST_FILE, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->store->publish($temporary, $id);

            return $manifest;
        } catch (\Throwable $exception) {
            $this->store->discard($temporary);
            throw $exception;
        }
    }

    /**
     * Reads the schema version, playthroughs and row counts recorded in the manifest.
     *
     * @return array{server_version: int, schema_version: string, migration_count: int, playthroughs: list<array{playthrough_id: string, active: bool}>, row_counts: array<string, int>}
     */
    private function databaseFacts(Connection $connection): array
    {
        $versions = $connection->fetchAssociative(
            'SELECT max(version) AS latest, count(*) AS total FROM public.doctrine_migration_versions'
        );
        $playthroughs = [];
        $rows = $connection->fetchAllAssociative(
            'SELECT playthrough_id::text AS playthrough_id, active FROM public.core_playthrough ORDER BY created_at, playthrough_id LIMIT '
            . self::PLAYTHROUGH_LIMIT
        );
        foreach ($rows as $row) {
            $playthroughs[] = ['playthrough_id' => (string) $row['playthrough_id'], 'active' => (bool) $row['active']];
        }
        $counts = [];
        foreach (self::COUNTED_TABLES as $table) {
            if ($connection->fetchOne('SELECT to_regclass(?)', ['public.' . $table]) !== null) {
                $counts[$table] = (int) $connection->fetchOne('SELECT count(*) FROM public.' . $table);
            }
        }

        return [
            'server_version' => (int) $connection->fetchOne('SHOW server_version_num'),
            'schema_version' => (string) ($versions['latest'] ?? ''),
            'migration_count' => (int) ($versions['total'] ?? 0),
            'playthroughs' => $playthroughs,
            'row_counts' => $counts,
        ];
    }

    private function dump(string $file, bool $includeRequestLogs): void
    {
        $command = [
            PgTools::program('pg_dump'), '--format=custom', '--no-password',
            '--host=' . (string) $this->config['host'], '--port=' . (string) $this->config['port'],
            '--username=' . (string) $this->config['username'], '--dbname=' . (string) $this->config['database'],
            '--file=' . $file,
        ];
        $command[] = '--exclude-schema=chim_test_*';
        if (!$includeRequestLogs) {
            $command[] = '--exclude-table-data=' . self::REQUEST_LOG_TABLE;
        }
        PgTools::execute($command, 'pg_dump', (string) $this->config['password']);
    }

    /**
     * Reads the whole archive's table of contents; a truncated or damaged dump fails here.
     */
    private function verify(string $file): void
    {
        PgTools::execute([PgTools::program('pg_restore'), '--list', $file], 'pg_restore --list');
    }
}
