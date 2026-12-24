<?php

/**
 * Checks the read-only mapping of the narrator table and the renamed core_server table.
 *
 * The rows are written by the existing DAO SQL; the mappings must read them
 * back exactly, never write them, and leave the cascades of the real
 * migrations in place.
 */
declare(strict_types=1);

namespace Chim\Tests\SaveState;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\NarratorBranches;
use Chim\Core\Entities\System\Server;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;

final class CoreEntityMappingTest extends TestCase
{
    private const PLAYTHROUGH = '00000000-0000-4000-8000-000000000001';

    private ?PostgresTestSchema $schema = null;

    /**
     * Creates fresh tables in a temporary PostgreSQL schema, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->schema->connection->executeStatement(
            'INSERT INTO core_playthrough (playthrough_id, active, created_at, updated_at) VALUES (?, TRUE, NOW(), NOW())',
            [self::PLAYTHROUGH]
        );
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The narrator generation's composite key hydrates as stored.
     */
    public function testNarratorRowsAreReadOnlyMappings(): void
    {
        $entityManager = Database::getEntityManager();
        $exchange = '00000000-0000-4000-8000-000000000003';
        $narrator = NarratorBranches::open(self::PLAYTHROUGH);
        self::assertTrue($narrator->claimGeneration($exchange));
        self::assertFalse($narrator->claimGeneration($exchange));
        $generation = $this->metadata('core_narrator_generation');
        self::assertNotNull($entityManager->find($generation->getName(), ['playthroughId' => self::PLAYTHROUGH, 'operationId' => $exchange]));
    }

    /**
     * The recorded status read and the status save both use the renamed core_server table.
     */
    public function testRecordedServerStatusUsesCoreServer(): void
    {
        self::assertSame('core_server', $this->metadata('core_server')->getTableName());
        self::assertFalse((new EntityEditor(Database::getEntityManager()))->recordedServerStatus()['available']);
        Server::saveStatusCheck('ok', 'Version00000000000001', ['checks' => []]);

        $status = (new EntityEditor(Database::getEntityManager()))->recordedServerStatus();
        self::assertTrue($status['available']);
        self::assertSame('ok', $status['server']['status']);
        self::assertSame((int) $this->schema->connection->fetchOne('SELECT MIN(id) FROM core_server'), $status['server']['id']);
    }

    /**
     * Returns the mapping of a table without naming its Abstract class in test code.
     */
    private function metadata(string $table): ClassMetadata
    {
        foreach (Database::getEntityManager()->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->getTableName() === $table) {
                return $metadata;
            }
        }
        self::fail("No mapping for {$table}.");
    }
}
