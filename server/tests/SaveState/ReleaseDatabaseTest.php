<?php

/** Exercise the install and update entry point in a disposable PostgreSQL schema. */
declare(strict_types=1);

namespace Chim\Tests\SaveState;

use Chim\Core\DbManager\Dao\NpcBiographyApplicationDAO;
use Chim\Core\DbManager\Dao\NpcBiographyGenerationDAO;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Core\Entities\System\NpcBiographyCatalog;
use Chim\Managers\ServerStatus\ServerStatus;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReleaseDatabaseTest extends TestCase
{
    public function testInstallAndRepeatReconcileOnlyShippedBiographies(): void
    {
        $fixture = PostgresTestSchema::createEmpty();
        $db = $fixture->connection;
        try {
            self::assertCount(count(ReleaseDatabase::versions()), ServerStatus::runPendingMigrations());
            ReleaseDatabase::checkHistory($db, true);
            $db->executeStatement("UPDATE core_npc_biography_catalog_state SET identity_digest = repeat('0', 64)");
            try {
                NpcBiographyCatalog::requireInstalled($db);
                self::fail('Writers must wait for the current biography package.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('migrate.php', $error->getMessage());
            }
            $stock = $db->fetchAssociative('SELECT plugin, refid, npc_name FROM core_npc_biography_stock ORDER BY npc_name LIMIT 1');
            $db->executeStatement("UPDATE core_npc_biography_stock SET plugin = 'moved.esp' WHERE npc_name = ?", [$stock['npc_name']]);
            $db->executeStatement("INSERT INTO core_npc_biography_name (npc_name, fields) VALUES ('obsolete', '{}')");
            $db->executeStatement("INSERT INTO core_profiles (label) VALUES ('My profile')");

            self::assertSame([], ServerStatus::runPendingMigrations());
            self::assertSame($stock, $db->fetchAssociative(
                'SELECT plugin, refid, npc_name FROM core_npc_biography_stock WHERE npc_name = ?', [$stock['npc_name']]
            ));
            self::assertFalse($db->fetchOne("SELECT 1 FROM core_npc_biography_name WHERE npc_name = 'obsolete'"));
            self::assertSame(1, $db->fetchOne("SELECT count(*) FROM core_profiles WHERE label = 'My profile'"));

            $db->executeStatement('DROP INDEX core_memory_fts_idx');
            $db->executeStatement("INSERT INTO core_npc_biography_name (npc_name, fields) VALUES ('obsolete', '{}')");
            try {
                ServerStatus::runPendingMigrations();
                self::fail('An incomplete schema must roll back the content refresh.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('required defaults', $error->getMessage());
            }
            self::assertSame(1, $db->fetchOne("SELECT 1 FROM core_npc_biography_name WHERE npc_name = 'obsolete'"));
        } finally {
            $fixture->drop();
        }
    }

    public function testQuestVariantsUseTheirOwnActorsAndKeepClearedFieldsAcrossUpdates(): void
    {
        $fixture = PostgresTestSchema::createEmpty();
        $db = $fixture->connection;
        try {
            ServerStatus::runPendingMigrations();
            $variants = $db->fetchAllAssociative("SELECT * FROM core_npc_biography_stock WHERE npc_name = 'cicero'");
            self::assertCount(3, $variants);
            foreach ($variants as $actor) {
                $id = $db->fetchOne("INSERT INTO core_npc (canonical_name) VALUES ('Renamed') RETURNING character_id");
                unset($actor['npc_name']);
                $db->insert('core_npc_actor', ['character_id' => $id] + $actor);
                $db->transactional(static fn () => NpcBiographyApplicationDAO::applyNew(
                    $db, $id, $actor['plugin'], $actor['refid'], $actor['base_plugin'], $actor['base_formid']
                ));
                $item = NpcBiographyCatalog::read(['character_id' => (string) $id])['item'];
                self::assertSame($actor['refid'], $item['target']['formid']);
                self::assertSame($item['core'], $db->fetchOne('SELECT core FROM core_npc WHERE character_id = ?', [$id]));
            }
            // A past import must protect a cleared profile even if the placement no longer matches.
            $db->executeStatement("UPDATE core_npc_biography_import SET catalog_digest = repeat('0', 64)");
            $db->executeStatement("UPDATE core_npc_actor SET base_formid = '00000001' WHERE character_id = ?", [$id]);
            $db->executeStatement('UPDATE core_npc SET core = NULL, personality = NULL, appearance = NULL, occupation = NULL,
                npc_static_bio = NULL, speechstyle = NULL, goals = NULL, sentiments = NULL WHERE character_id = ?', [$id]);
            ServerStatus::runPendingMigrations();
            self::assertFalse(NpcBiographyGenerationDAO::fillEmpty($id, array_fill_keys(NpcBiographyGenerationDAO::GENERATED_COLUMNS, 'New')));
            self::assertNull($db->fetchOne('SELECT core FROM core_npc WHERE character_id = ?', [$id]));
        } finally {
            $fixture->drop();
        }
    }

    public function testUnknownHistoryIsRejectedBeforeChangingTheSchema(): void
    {
        $fixture = PostgresTestSchema::createEmpty();
        try {
            $fixture->connection->executeStatement('CREATE TABLE doctrine_migration_versions (version text PRIMARY KEY)');
            $fixture->connection->insert('doctrine_migration_versions', ['version' => 'development']);
            $this->expectExceptionMessage('Unsupported CHIM database history');
            ServerStatus::runPendingMigrations();
        } finally {
            $fixture->drop();
        }
    }
}
