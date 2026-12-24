<?php

/**
 * The database side of plugins: each plugin's own schema, the limited role its SQL runs as, statement timeouts, and
 * the schema backup made before migrations.
 *
 * Every plugin owns the schema plugin_<id in snake_case>. Its SQL (database() calls, migrations and undo files)
 * runs through PluginData::asPlugin(): its schema first on the search path, a statement timeout, and the role
 * chim_plugins when the login can switch to it. That role may do anything in plugin schemas and only read the core
 * schema, apart from a short write allowlist guarded per plugin (its own key of core_npc.plugins_data and its own
 * core_oghma_custom rows), so a plugin's SQL mistake cannot change or drop CHIM's own data.
 * Core API writes (core(), stores, NPC data, memories, events) keep running as the login.
 *
 * This guards against mistakes. It is not a security sandbox: plugin PHP runs inside CHIM and is trusted.
 *
 * When the login may not create or join the role, plugin SQL keeps the login's own rights; each plugin still gets
 * its own schema, and status() says so for Server Plugins and /api/v1/health/db.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Plugin;
use Chim\Core\Entities\System\PluginData;
use Chim\Lib\Logger;
use Chim\Managers\DatabaseBackups\PgTools;
use Chim\Managers\PluginManager\Api\PluginApi;
use RuntimeException;
use Throwable;

final class PluginSchemas
{
    public const ROLE = 'chim_plugins';

    // Statement timeouts of plugin SQL: hooks the game waits on, routes and pages; deferred events, workers and the
    // install, upgrade and uninstall steps; migrations and undo files.
    public const SYNC_TIMEOUT_MS = 2000;
    public const BACKGROUND_TIMEOUT_MS = 30000;
    public const MIGRATION_TIMEOUT_MS = 300000;
    // Inside a hook the game waits on, SQL gets what is left of PluginHost::SYNC_BUDGET_MS, but at least this.
    public const MIN_HOOK_TIMEOUT_MS = 50;
    // How long migration and undo SQL waits for a lock before it fails, instead of queueing other queries behind it.
    public const MIGRATION_LOCK_TIMEOUT_MS = 10000;

    // Schema backups kept per plugin; older ones are deleted after a new one is written.
    public const KEEP_BACKUPS = 5;
    // pg_dump of one plugin schema runs under the plugin sync lock, so it stops well before PgTools' own limit.
    public const BACKUP_TIMEOUT_SECONDS = 120;
    // In the backup folder: the plugins whose last backup failed, for Server Plugins.
    private const FAILED_BACKUPS_FILE = '.failed.json';

    // Long-lived workers ask again after this many seconds, so a role a database admin set up later is used.
    private const ROLE_CHECK_SECONDS = 300;

    // Whether this process can use ROLE; null until first asked.
    private static ?bool $roleUsable = null;

    // When $roleUsable was last checked (Unix time).
    private static int $roleCheckedAt = 0;

    // The hrtime() by which the hook the game waits on that runs now must finish, or null outside one.
    private static ?int $hookDeadlineNs = null;

    // The timeout withTimeout() set for the plugin code running now, or null for SYNC_TIMEOUT_MS.
    private static ?int $timeoutMs = null;

    /** @var array<string, int> Plugin id => statement timeouts noted and not yet counted as a failure. */
    private static array $timeouts = [];

    /**
     * Returns a plugin's schema: "plugin_" and the id with hyphens as underscores, at most 63 bytes.
     */
    public static function schemaOf(string $pluginId): string
    {
        return 'plugin_' . str_replace('-', '_', $pluginId);
    }

    /**
     * Returns the role plugin SQL runs as, or null when the login cannot use it. Checked again every few minutes.
     */
    public static function role(): ?string
    {
        if (self::$roleUsable === null || time() - self::$roleCheckedAt >= self::ROLE_CHECK_SECONDS) {
            self::$roleCheckedAt = time();
            Database::boot();
            try {
                self::$roleUsable = PluginData::usableRole(self::ROLE);
            } catch (Throwable $exception) {
                Logger::log(Logger::WARN, 'Plugins', 'Could not check the ' . self::ROLE . ' role: ' . $exception->getMessage());
                self::$roleUsable = false;
            }
        }

        return self::$roleUsable ? self::ROLE : null;
    }

    /**
     * Creates and joins the role and lets it read the core tables, as far as the login may, then prepares the
     * schemas of the given plugins. Never throws for missing rights.
     *
     * @param list<string> $pluginIds
     */
    public static function setUp(array $pluginIds): void
    {
        Database::boot();
        try {
            PluginData::setUpRole(self::ROLE);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'Plugins', 'Could not set up the ' . self::ROLE . ' role: ' . $exception->getMessage());
        }
        self::$roleUsable = null;
        foreach ($pluginIds as $pluginId) {
            self::prepare($pluginId);
        }
    }

    /**
     * Runs setUp() for every installed plugin: on Scan, and after a database restore, which loads the schemas without
     * their owner and grants.
     */
    public static function setUpInstalled(): void
    {
        Database::boot();
        self::setUp(array_values(array_filter(
            array_map(static fn (Plugin $row): string => $row->getId(), Plugin::findAll()),
            static fn (string $id): bool => preg_match(PluginApi::ID_PATTERN, $id) === 1
        )));
    }

    /**
     * Creates a plugin's schema when it is missing and, when the role is usable, hands the schema to it.
     */
    public static function prepare(string $pluginId): void
    {
        Database::boot();
        $schema = self::schemaOf($pluginId);
        PluginData::createSchema($schema);
        $role = self::role();
        if ($role === null) {
            return;
        }
        try {
            PluginData::giveSchemaTo($schema, $role);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'Plugins', "Could not give schema {$schema} to {$role}: " . $exception->getMessage());
        }
    }

    /**
     * Tells whether plugin SQL runs as the limited role, and what to do when it does not.
     *
     * @return array{guarded: bool, role: string, message: string|null, sql: string|null}
     */
    public static function status(): array
    {
        if (self::role() !== null) {
            return ['guarded' => true, 'role' => self::ROLE, 'message' => null, 'sql' => null];
        }
        $user = PluginData::connectionSettings()['user'];
        $login = '"' . str_replace('"', '""', $user) . '"';

        return [
            'guarded' => false,
            'role' => self::ROLE,
            'message' => "Plugins can change CHIM's own tables, because the database account {$user} cannot use the "
                . self::ROLE . ' role. To stop that, run the SQL below as a PostgreSQL superuser, then press Scan Server Folder.',
            // The fix on its own, so the page can show it in a copyable block.
            'sql' => 'CREATE ROLE ' . self::ROLE . ' NOLOGIN; GRANT ' . self::ROLE . " TO {$login};",
        ];
    }

    /**
     * Returns the statement timeout of plugin SQL running now, in milliseconds.
     *
     * In a hook the game waits on it is what is left of the hook's budget, at least MIN_HOOK_TIMEOUT_MS.
     */
    public static function timeoutMs(): int
    {
        if (!PluginHost::inSynchronousHook()) {
            return self::$timeoutMs ?? self::SYNC_TIMEOUT_MS;
        }
        if (self::$hookDeadlineNs === null) {
            return self::SYNC_TIMEOUT_MS;
        }

        return max(self::MIN_HOOK_TIMEOUT_MS, min(self::SYNC_TIMEOUT_MS, (int) ceil((self::$hookDeadlineNs - hrtime(true)) / 1e6)));
    }

    /**
     * Runs plugin code with another statement timeout for its SQL, such as BACKGROUND_TIMEOUT_MS for a worker.
     *
     * $deadlineNs, an hrtime() value, marks a hook the game waits on: its SQL then gets only the time left until then.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function withTimeout(int $timeoutMs, callable $work, ?int $deadlineNs = null): mixed
    {
        $previous = self::$timeoutMs;
        $previousDeadline = self::$hookDeadlineNs;
        self::$timeoutMs = $timeoutMs;
        if ($deadlineNs !== null) {
            // A hook that runs inside another keeps the earlier deadline.
            self::$hookDeadlineNs = $previousDeadline === null ? $deadlineNs : min($previousDeadline, $deadlineNs);
        }
        try {
            return $work();
        } finally {
            self::$timeoutMs = $previous;
            self::$hookDeadlineNs = $previousDeadline;
        }
    }

    /**
     * Notes that PostgreSQL stopped a plugin's SQL at its statement timeout; the host counts it as a failure.
     */
    public static function noteTimeout(string $pluginId): void
    {
        self::$timeouts[$pluginId] = (self::$timeouts[$pluginId] ?? 0) + 1;
    }

    /**
     * Returns and forgets how many statement timeouts of a plugin were noted.
     */
    public static function takeTimeouts(string $pluginId): int
    {
        $count = self::$timeouts[$pluginId] ?? 0;
        unset(self::$timeouts[$pluginId]);

        return $count;
    }

    /**
     * Saves a copy of a plugin's schema before migrations change it; returns the file, or null when nothing was saved.
     *
     * The file is <directory>/<id>/<id>-<version>-<UTC time>.dump, a pg_dump archive of the schema that
     * pg_restore loads back, or .sql with only the rows as COPY blocks when pg_dump cannot run or takes longer than
     * BACKUP_TIMEOUT_SECONDS. A schema without tables is not saved. The newest KEEP_BACKUPS files of each plugin stay.
     * A backup that fails is logged and noted for Server Plugins (failedBackups()), and the install goes on.
     */
    public static function backup(string $directory, string $pluginId, string $version): ?string
    {
        $schema = self::schemaOf($pluginId);
        try {
            Database::boot();
            if (PluginData::schemaTables($schema) === []) {
                return null;
            }
            $folder = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $pluginId;
            if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
                throw new RuntimeException("{$folder} cannot be created.");
            }
            $base = $folder . DIRECTORY_SEPARATOR . $pluginId . '-' . $version . '-' . gmdate('Ymd\THis\Z');
            try {
                $settings = PluginData::connectionSettings();
                PgTools::execute([
                    PgTools::program('pg_dump'), '--format=custom', '--no-password', '--schema=' . $schema,
                    '--host=' . $settings['host'], '--port=' . $settings['port'], '--username=' . $settings['user'],
                    '--dbname=' . $settings['dbname'], '--file=' . $base . '.dump',
                ], 'pg_dump', $settings['password'], false, self::BACKUP_TIMEOUT_SECONDS);
                $file = $base . '.dump';
            } catch (Throwable $dumpError) {
                @unlink($base . '.dump');
                $file = $base . '.sql';
                $stream = @fopen($file, 'xb');
                if ($stream === false) {
                    throw new RuntimeException("{$file} cannot be written.");
                }
                try {
                    fwrite($stream, "-- Rows of schema {$schema} ({$pluginId} {$version}). Load with psql into the existing tables.\n\n");
                    PluginData::copySchemaData($schema, $stream);
                } finally {
                    fclose($stream);
                }
                Logger::log(Logger::WARN, 'Plugins', "pg_dump could not back up {$schema} (" . $dumpError->getMessage() . '); saved its rows instead.');
            }
            self::prune($folder, $pluginId);
            self::noteFailedBackup($directory, $pluginId, null);
            Logger::log(Logger::INFO, 'Plugins', "Backed up schema {$schema} of '{$pluginId}' {$version} to {$file} before its migrations.");

            return $file;
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'Plugins', "Could not back up schema {$schema} of '{$pluginId}' before its migrations: " . $exception->getMessage());
            self::noteFailedBackup($directory, $pluginId, [
                'version' => $version, 'at' => gmdate(DATE_ATOM), 'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return null;
        }
    }

    /**
     * Returns the plugins whose last schema backup failed, as id => {version, at, message}.
     *
     * @return array<string, array<string, string>>
     */
    public static function failedBackups(string $directory): array
    {
        $saved = @file_get_contents(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::FAILED_BACKUPS_FILE);
        $records = is_string($saved) ? json_decode($saved, true) : null;

        return is_array($records) ? array_filter($records, 'is_array') : [];
    }

    /**
     * Deletes a plugin's schema backups; uninstall does it only when asked (delete_backups).
     */
    public static function deleteBackups(string $directory, string $pluginId): void
    {
        $folder = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $pluginId;
        $files = array_merge(glob($folder . DIRECTORY_SEPARATOR . $pluginId . '-*.dump') ?: [], glob($folder . DIRECTORY_SEPARATOR . $pluginId . '-*.sql') ?: []);
        foreach ($files as $file) {
            @unlink($file);
        }
        @rmdir($folder);
        self::noteFailedBackup($directory, $pluginId, null);
        Logger::log(Logger::INFO, 'Plugins', 'Deleted ' . count($files) . " schema backups of '{$pluginId}'.");
    }

    /**
     * Saves, or with null forgets, a plugin's failed backup. Callers hold the plugin sync lock.
     *
     * @param array<string, string>|null $failure
     */
    private static function noteFailedBackup(string $directory, string $pluginId, ?array $failure): void
    {
        $records = self::failedBackups($directory);
        if ($failure === null && !isset($records[$pluginId])) {
            return;
        }
        if ($failure === null) {
            unset($records[$pluginId]);
        } else {
            $records[$pluginId] = $failure;
        }
        $file = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::FAILED_BACKUPS_FILE;
        if (@file_put_contents($file, json_encode((object) $records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            Logger::log(Logger::WARN, 'Plugins', "Could not write {$file}.");
        }
    }

    /**
     * Deletes all but the newest KEEP_BACKUPS backups of a plugin.
     */
    private static function prune(string $folder, string $pluginId): void
    {
        $files = array_merge(glob($folder . DIRECTORY_SEPARATOR . $pluginId . '-*.dump') ?: [], glob($folder . DIRECTORY_SEPARATOR . $pluginId . '-*.sql') ?: []);
        usort($files, static fn (string $a, string $b): int => [filemtime($b), $b] <=> [filemtime($a), $a]);
        foreach (array_slice($files, self::KEEP_BACKUPS) as $old) {
            @unlink($old);
        }
    }
}
