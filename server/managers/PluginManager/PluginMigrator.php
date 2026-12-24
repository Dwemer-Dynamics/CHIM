<?php

/**
 * Runs the SQL files in a plugin's migrations/ folder, which create and change its own database objects.
 *
 * Files are named "0001_create_talks.sql" and run once each, in name order,
 * when the plugin is installed or upgraded; core_plugin_migrations
 * remembers which ran. An optional "0001_create_talks.down.sql" undoes one,
 * and a full uninstall runs those in reverse order. Each file runs in its
 * own transaction.
 *
 * Every file runs as plugin SQL (PluginSchemas): in the plugin's own schema,
 * plugin_<id in snake_case>, which comes first on the search path, so
 * "CREATE TABLE log" makes plugin_<snake>.log. A file may hold any SQL the
 * plugin role may run: functions, triggers and views included. Only the file
 * names are checked. "Delete data" drops the whole schema.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginData;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class PluginMigrator
{
    public const FOLDER = 'migrations';

    private const FILE_PATTERN = '/^(\d{4}_[a-z0-9_]+)\.sql$/';
    private const DOWN_SUFFIX = '.down.sql';

    /**
     * Lists the migration files of a plugin folder, in running order.
     *
     * @return array<string, array{up: string, down: string|null}> Migration name => file paths.
     */
    public static function files(string $directory): array
    {
        $files = [];
        foreach (glob(rtrim($directory, '/\\') . '/' . self::FOLDER . '/*.sql') ?: [] as $path) {
            if (str_ends_with($path, self::DOWN_SUFFIX) || preg_match(self::FILE_PATTERN, basename($path), $match) !== 1) {
                continue;
            }
            $down = substr($path, 0, -4) . self::DOWN_SUFFIX;
            $files[$match[1]] = ['up' => $path, 'down' => is_file($down) ? $down : null];
        }
        ksort($files);

        return $files;
    }

    /**
     * Checks the migration file names of a folder and returns the problems found, for ManifestReader.
     *
     * @return list<string>
     */
    public static function problemsIn(string $directory): array
    {
        $problems = [];
        foreach (glob(rtrim($directory, '/\\') . '/' . self::FOLDER . '/*') ?: [] as $path) {
            $name = basename($path);
            $upName = str_ends_with($name, self::DOWN_SUFFIX) ? substr($name, 0, -strlen(self::DOWN_SUFFIX)) . '.sql' : $name;
            if (preg_match(self::FILE_PATTERN, $upName) !== 1) {
                $problems[] = "Migration file \"{$name}\" must be named like \"0001_create_notes.sql\" or \"0001_create_notes.down.sql\".";
            }
        }

        return $problems;
    }

    /**
     * Runs the migration files not run yet and returns their names.
     *
     * @return list<string>
     * @throws RuntimeException When a file fails; earlier files stay applied.
     */
    public function migrate(string $pluginId, string $directory): array
    {
        Database::boot();
        PluginSchemas::prepare($pluginId);
        $files = self::files($directory);
        if ($files === []) {
            return [];
        }
        $applied = array_flip(PluginData::appliedMigrations($pluginId));
        $ran = [];
        foreach ($files as $name => $paths) {
            if (isset($applied[$name])) {
                continue;
            }
            $sql = (string) file_get_contents($paths['up']);
            try {
                PluginData::applyMigration(
                    $pluginId,
                    $name,
                    $sql,
                    new DateTimeImmutable('now', new DateTimeZone('UTC')),
                    PluginSchemas::schemaOf($pluginId),
                    PluginSchemas::role(),
                    PluginSchemas::MIGRATION_TIMEOUT_MS,
                    PluginSchemas::MIGRATION_LOCK_TIMEOUT_MS
                );
            } catch (Throwable $exception) {
                throw new RuntimeException("Migration {$name} of '{$pluginId}' failed: " . $exception->getMessage(), 0, $exception);
            }
            $ran[] = $name;
        }

        return $ran;
    }

    /**
     * Undoes every applied migration, newest first, with its .down.sql file when there is one; returns their names.
     *
     * With no folder (null), the records are removed without running undo
     * files; dropSchema() then removes the plugin's tables.
     *
     * @return list<string>
     * @throws RuntimeException When an undo file fails.
     */
    public function rollback(string $pluginId, ?string $directory): array
    {
        Database::boot();
        $files = $directory === null ? [] : self::files($directory);
        $undone = [];
        foreach (array_reverse(PluginData::appliedMigrations($pluginId)) as $name) {
            $downPath = $files[$name]['down'] ?? null;
            $sql = $downPath === null ? null : (string) file_get_contents($downPath);
            try {
                $this->revert($pluginId, $name, $sql);
            } catch (Throwable $exception) {
                throw new RuntimeException("Undoing {$name} of '{$pluginId}' failed: " . $exception->getMessage(), 0, $exception);
            }
            $undone[] = $name;
        }

        return $undone;
    }

    /**
     * Runs one undo file as plugin SQL, when there is one, and forgets its migration.
     */
    public function revert(string $pluginId, string $name, ?string $sql): void
    {
        Database::boot();
        PluginData::revertMigration(
            $pluginId,
            $name,
            $sql,
            PluginSchemas::schemaOf($pluginId),
            PluginSchemas::role(),
            PluginSchemas::MIGRATION_TIMEOUT_MS,
            PluginSchemas::MIGRATION_LOCK_TIMEOUT_MS
        );
    }

    /**
     * Drops the plugin's schema, plugin_<snake id>, with everything in it, and returns its tables' names.
     *
     * This is what "Delete data" removes beyond the .down.sql files, with the views and foreign keys elsewhere
     * that depend on it.
     *
     * @return list<string>
     */
    public function dropSchema(string $pluginId): array
    {
        Database::boot();
        $schema = PluginSchemas::schemaOf($pluginId);
        $tables = PluginData::schemaTables($schema);
        PluginData::dropSchema($schema);

        return $tables;
    }
}
