<?php

/** Check release history and install CHIM's shipped content on the migration connection. */
declare(strict_types=1);

namespace Chim\Core\DbManager;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\Entities\System\NpcBiographyCatalog;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Managers\ActionsManager\ActionBase;
use Chim\Managers\OghmaManager\OghmaImporter;
use Chim\Managers\WorldManager\ItemDescriptionImporter;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use RuntimeException;

final class ReleaseDatabase
{
    /** The same ordered migration names identify releases in backups and running databases. */
    public static function versions(): array
    {
        $versions = [];
        foreach (glob(__DIR__ . '/migrations/Version*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if (!preg_match('/^Version[0-9]{14}$/D', $name)) {
                throw new RuntimeException("Invalid CHIM migration name: {$name}");
            }
            $versions[] = 'Chim\\Migrations\\' . $name;
        }
        sort($versions, SORT_STRING);
        if (($versions[0] ?? '') !== 'Chim\\Migrations\\Version00000000000001') {
            throw new RuntimeException('The CHIM release baseline is missing.');
        }

        return $versions;
    }

    /** Only an empty install or an uninterrupted prefix of the released migrations may advance. */
    public static function checkHistory(Connection $connection, bool $complete = false): void
    {
        $versions = self::versions();
        $tables = $connection->fetchAssociative("SELECT
            to_regclass(format('%I.doctrine_migration_versions', current_schema())) AS history,
            to_regclass(format('%I.core_memory_recall_audit', current_schema())) AS baseline");
        $applied = $tables['history'] === null
            ? [] : $connection->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version COLLATE "C"');
        // Pre-release databases used the same first version with an older baseline that lacks this table.
        if ($applied !== array_slice($versions, 0, count($applied)) || ($applied !== [] && $tables['baseline'] === null)) {
            throw new RuntimeException('Unsupported CHIM database history. Use the matching release or a new empty database. Development databases cannot be upgraded.');
        }
        if ($complete && $applied !== $versions) {
            throw new RuntimeException('CHIM database setup is pending. Stop writers and run php bin/migrate.php.');
        }
    }

    /** Whether a backup that applied $count migrations, the last being $last, comes from an uninterrupted prefix. */
    public static function supportsBackup(int $count, string $last): bool
    {
        $position = array_search($last, self::versions(), true);

        return $position !== false && $position + 1 === $count;
    }

    /** Status checks and installations must discover the same migrations on the same connection. */
    public static function factory(Connection $connection): DependencyFactory
    {
        return DependencyFactory::fromConnection(
            new ConfigurationArray(require __DIR__ . '/migrations.php'),
            new ExistingConnection($connection)
        );
    }

    /** Apply the missing suffix in the caller's transaction. Return the newly installed class names. */
    public static function migrateSchema(Connection $connection): array
    {
        if (!$connection->isTransactionActive()) {
            throw new RuntimeException('Database updates require a transaction.');
        }
        self::checkHistory($connection);
        $factory = self::factory($connection);
        $factory->getMetadataStorage()->ensureInitialized();
        $pending = $factory->getMigrationStatusCalculator()->getNewMigrations()->getItems();
        if ($pending !== []) {
            $latest = $factory->getVersionAliasResolver()->resolveVersionAlias('latest');
            $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($latest);
            $factory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(true));
            // Apply current first-run choices only to the frozen baseline we just installed.
            if ((string) $pending[0]->getVersion() === 'Chim\\Migrations\\Version00000000000001') {
                self::installConnectorDefaults($connection);
            }
        }
        self::checkHistory($connection, true);

        return array_map(static fn ($migration): string => (string) $migration->getVersion(), $pending);
    }

    /** Keep the five starter presets. Older book comments use ID 1 when no model was recorded. */
    private static function installConnectorDefaults(Connection $connection): void
    {
        $connection->executeStatement('DELETE FROM core_llm_connector WHERE id IN (1, 2, 3, 4, 5, 7, 8, 9, 10, 11, 14, 15)');
        $connection->executeStatement('UPDATE core_llm_connector SET id = 1 WHERE id = 16');
        // Keep the original badge so users who skip Quickstart can configure all five with one key.
        $connection->executeStatement('UPDATE core_llm_connector SET max_tokens = 500 WHERE id IN (1, 6, 12, 13, 17)');
        $connection->executeStatement("UPDATE core_chat_mode SET connector_id = CASE mode_key WHEN 'standard' THEN 1 ELSE 6 END
            WHERE mode_key IN ('standard', 'powerful')");
        $connection->executeStatement("INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES
            ('llm.director_connector_id', '1', CURRENT_TIMESTAMP),
            ('llm.background.default_connector_id', '1', CURRENT_TIMESTAMP),
            ('llm.background.small_connector_id', '13', CURRENT_TIMESTAMP),
            ('llm.background.large_connector_id', '17', CURRENT_TIMESTAMP),
            ('llm.dialogue_fallback_connector_id', '13', CURRENT_TIMESTAMP)
            ON CONFLICT (config_key) DO UPDATE SET config_value = EXCLUDED.config_value");
        $connection->executeStatement("UPDATE core_itt_connector SET label = 'Gemma 4 31B',
            metadata = jsonb_set(metadata, '{model}', to_jsonb('google/gemma-4-31b-it'::text))
            WHERE id = 1 AND driver = 'openrouter' AND metadata->>'model' = 'google/gemini-3.5-flash-lite'");

        // Quickstart clears this marker on apply or skip. Only exact, unchanged starter rows may be adapted.
        $connection->executeStatement("UPDATE core_config_setting SET config_value = (
            SELECT jsonb_object_agg(id, to_jsonb(c)) FROM core_llm_connector c WHERE id IN (1, 6, 12, 13, 17)
        ) WHERE config_key = 'internal.quickstart.pending'");
    }

    /** Run on every explicit install, update and restore, including releases with content-only changes. */
    public static function syncContent(Connection $connection): void
    {
        ActionBase::sync($connection);
        NpcBiographyCatalog::sync($connection);
        $now = new DateTimeImmutable();
        ItemDescriptionImporter::importCatalog(ItemDescriptionImporter::BUNDLED_PACKAGE, false, $now);
        $bundled = OghmaImporter::loadBundled();
        $status = OghmaCatalogState::status();
        $checksums = OghmaArticleDAO::checksums();
        foreach (['primary' => $bundled['primary']] + $bundled['supplements'] as $name => $package) {
            $current = $name === 'primary' ? $status : ($status['supplements'][$name] ?? []);
            if (($current['manifest_sha256'] ?? null) !== $package['manifest_sha256']
                || array_diff_assoc(array_column($package['rows'], 'row_sha256', 'topic'), $checksums) !== []) {
                OghmaCatalogState::importCatalog($package, $now, $name === 'primary' ? null : $name);
            }
        }
        self::verify($connection);
    }

    /** Check release prerequisites before starting writers or reporting the server ready. */
    public static function verify(Connection $connection): void
    {
        OghmaCatalogState::requireImported();
        NpcBiographyCatalog::requireInstalled($connection, true);
        if (!$connection->fetchOne("SELECT EXISTS (SELECT FROM core_profiles WHERE id = 1 AND settings_role = 'npc_defaults')
            AND EXISTS (SELECT FROM core_timeline_control WHERE control_id = 1)
            AND EXISTS (SELECT FROM core_chat_mode WHERE mode_key = 'standard' AND is_standard)
            AND to_regclass('core_profile_chat_mode') IS NOT NULL
            AND EXISTS (SELECT FROM core_action)
            AND EXISTS (SELECT FROM core_oghma_article) AND EXISTS (SELECT FROM core_item_description)
            AND to_regclass('core_memory_fts_idx') IS NOT NULL AND to_regclass('core_action_combined') IS NOT NULL
            AND to_regprocedure('core_timeline_archive_row()') IS NOT NULL
            AND EXISTS (SELECT FROM pg_trigger WHERE tgrelid = 'core_npc'::regclass AND tgname = 'core_npc_plugins_data_guard')
            AND EXISTS (SELECT FROM pg_class WHERE oid = 'core_oghma_custom'::regclass AND relrowsecurity)")) {
            throw new RuntimeException('CHIM database objects or required defaults are missing. Restore a verified backup.');
        }
    }
}
