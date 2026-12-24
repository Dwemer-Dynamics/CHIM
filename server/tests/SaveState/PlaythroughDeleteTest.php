<?php

/**
 * Guards the save delete (PlaythroughDeleteDAO): every playthrough table is covered, and a delete leaves nothing behind.
 *
 * The coverage check needs no database. It reads every Doctrine mapping and every migration that creates a table with
 * a playthrough_id column, or adds one, and fails when such a table is missing from KNOWN_TABLES, so a new
 * playthrough table is reviewed for the delete before it ships. Names the scan finds that hold no playthrough rows
 * any more are listed in RETIRED_TABLES. The delete check runs on the PostgreSQL test database (CHIM_TEST_DATABASE_URL) and is skipped
 * without one: it refuses the active save and a wrong confirmation, then deletes an inactive save and checks that no
 * row of it is left in any playthrough table while the active save keeps its rows.
 */
declare(strict_types=1);

namespace Chim\Tests\SaveState;

use Chim\Core\DbManager\Dao\PlaythroughDeleteDAO;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

final class PlaythroughDeleteTest extends TestCase
{
    private const ACTIVE = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const INACTIVE = '1a2b3c4d-5e6f-4a1b-8c2d-3e4f5a6b7c8d';


    private ?PostgresTestSchema $schema = null;

    protected function tearDown(): void
    {
        $this->schema?->drop();
        $this->schema = null;
    }

    /**
     * Every mapped or migrated table with a playthrough_id column is in KNOWN_TABLES, and nothing else is.
     */
    public function testEveryPlaythroughTableIsCoveredByTheDelete(): void
    {
        $this->schema = PostgresTestSchema::create();
        $found = $this->schema->connection->fetchFirstColumn(
            "SELECT table_name FROM information_schema.columns WHERE table_schema = current_schema()
                AND column_name = 'playthrough_id' AND table_name <> 'core_playthrough'"
        );
        sort($found);
        $known = PlaythroughDeleteDAO::KNOWN_TABLES;
        sort($known);

        $this->assertSame([], array_values(array_diff($found, $known)),
            'These tables have a playthrough_id column but are not in PlaythroughDeleteDAO::KNOWN_TABLES. '
            . 'Check that deleting a save should delete their rows, then add them.');
        $this->assertSame([], array_values(array_diff($known, $found)),
            'These KNOWN_TABLES entries are not created by any mapping or migration; remove them.');
        $this->assertSame(array_values(array_unique(PlaythroughDeleteDAO::KNOWN_TABLES)), PlaythroughDeleteDAO::KNOWN_TABLES);
    }

    /**
     * The delete refuses the active save and a wrong confirmation, then removes every row of the inactive one.
     */
    public function testDeleteRemovesEveryRowOfTheInactiveSaveOnly(): void
    {
        $this->schema = PostgresTestSchema::create();
        $db = $this->schema->connection;
        foreach ([self::ACTIVE => 'true', self::INACTIVE => 'false'] as $playthrough => $active) {
            $db->executeStatement(
                "INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (:id, {$active}, NOW(), NOW())",
                ['id' => $playthrough]
            );
            foreach ([10000000, 20000000] as $gamets) {
                $event = (int) $db->fetchOne(
                    'INSERT INTO core_context_event (playthrough_id, event_type, gamets, gametm, recorded_at, dialogue_status, '
                    . "characters_present, party, payload, context_metadata, updated_at) VALUES (:p, 'dialogue', :g, 1, NOW(), "
                    . "'complete', '[]'::jsonb, '[]'::jsonb, '{}'::jsonb, '{}'::jsonb, NOW()) RETURNING id",
                    ['p' => $playthrough, 'g' => $gamets]
                );
            }
            $db->executeStatement(
                'INSERT INTO core_memory (playthrough_id, gamets, gametm, from_gamets, source_type, source_key, source_id_from, episode, '
                . "character_ids, text, tags, emotion, importance, memory_type, created_at) VALUES (:p, 20000000, 2, 10000000, 'context', "
                . "'delete-guard', :e, 1, '[]'::jsonb, 'Remembered.', '', '', 0.5, 'experience', NOW())",
                ['p' => $playthrough, 'e' => $event]
            );
            $db->executeStatement('INSERT INTO core_save_point (playthrough_id, gamets, created_at) VALUES (:p, 20000000, NOW())', ['p' => $playthrough]);
            $db->executeStatement(
                "INSERT INTO core_edit_audit (playthrough_id, channel, action, entity) VALUES (:p, 'web', 'event.delete', 'event')",
                ['p' => $playthrough]
            );
        }

        $tables = PlaythroughDeleteDAO::tables($db);
        $this->assertNotContains('core_playthrough', $tables);
        $this->assertSame([], array_values(array_diff($tables, PlaythroughDeleteDAO::KNOWN_TABLES)),
            'The test schema has playthrough tables missing from KNOWN_TABLES.');
        $position = array_flip($tables);
        foreach ($db->fetchAllAssociative(
            'SELECT child.relname AS child, parent.relname AS parent FROM pg_constraint k '
            . 'JOIN pg_class child ON child.oid = k.conrelid JOIN pg_class parent ON parent.oid = k.confrelid '
            . "WHERE k.contype = 'f' AND k.conrelid <> k.confrelid AND child.relnamespace = current_schema()::regnamespace"
        ) as $edge) {
            if (isset($position[$edge['child']], $position[$edge['parent']])) {
                $this->assertLessThan($position[$edge['parent']], $position[$edge['child']], "{$edge['child']} must be emptied before {$edge['parent']}.");
            }
        }

        $listed = PlaythroughDeleteDAO::inactive();
        $this->assertCount(1, $listed);
        $this->assertSame(self::INACTIVE, $listed[0]['playthrough_id']);
        $this->assertSame('Save 1a2b3c4d', $listed[0]['label']);
        $this->assertSame([2, 1, 1], [$listed[0]['events'], $listed[0]['memories'], $listed[0]['save_points']]);

        $this->assertSame(['outcome' => 'rejected', 'reason' => 'active'], PlaythroughDeleteDAO::delete(self::ACTIVE, '0f8e6b9a'));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'confirm_mismatch'], PlaythroughDeleteDAO::check(self::INACTIVE, '0f8e6b9a'));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'confirm_mismatch'], PlaythroughDeleteDAO::delete(self::INACTIVE, 'nope'));
        $this->assertSame('accepted', PlaythroughDeleteDAO::check(self::INACTIVE, ' 1A2B3C4D ')['outcome']);

        $result = PlaythroughDeleteDAO::delete(self::INACTIVE, '1a2b3c4d', '127.0.0.1');
        $this->assertSame('accepted', $result['outcome']);
        $this->assertSame([], $result['unlisted']);
        $this->assertSame(1, $result['tables']['core_playthrough']);
        $this->assertSame(2, $result['tables']['core_context_event']);
        $this->assertSame(1, $result['tables']['core_memory']);
        foreach ($tables as $table) {
            $this->assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM {$table} WHERE playthrough_id = :p", ['p' => self::INACTIVE]), "{$table} kept rows of the deleted save.");
        }
        $this->assertFalse($db->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = :p', ['p' => self::INACTIVE]));
        $this->assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM core_context_event WHERE playthrough_id = :p', ['p' => self::ACTIVE]));
        $this->assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM core_memory WHERE playthrough_id = :p', ['p' => self::ACTIVE]));
        $audit = $db->fetchAssociative("SELECT * FROM core_edit_audit WHERE entity = 'save'");
        $this->assertSame(self::ACTIVE, $audit['playthrough_id']);
        $this->assertSame('save.delete', $audit['action']);
        $this->assertSame([self::INACTIVE], json_decode($audit['entity_ids'], true));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'not_found'], PlaythroughDeleteDAO::delete(self::INACTIVE, '1a2b3c4d'));
    }

}
