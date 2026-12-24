<?php

/**
 * Tests the come-closer hold: actor and playthrough scope, publication time, and save/load rewind.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class ComeCloserIssuedTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const ISSUED = 10_000_000;

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;
    private int $lydia;
    private int $farengar;

    /**
     * Creates fresh tables and two NPCs, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
        $npc = fn (string $name): int => (int) $this->connection->fetchOne(
            "INSERT INTO core_npc (canonical_name, metadata) VALUES (:name, CAST('{\"active\": true}' AS jsonb)) RETURNING character_id",
            ['name' => $name]
        );
        $this->lydia = $npc('Lydia');
        $this->farengar = $npc('Farengar');
        Playthrough::restoreLoad(self::OTHER_PLAYTHROUGH, 10, null, self::SESSION);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The first publication starts the hold for that actor only. Another actor and another playthrough stay clear.
     */
    public function testTheHoldIsTheActorInThatPlaythrough(): void
    {
        $this->assertTrue(ComeCloserAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertFalse(ComeCloserAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertTrue(ComeCloserAction::available(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 20_000));
        $this->assertTrue(ComeCloserAction::claimIssued(self::PLAYTHROUGH, $this->farengar, self::ISSUED));
        $this->assertTrue(ComeCloserAction::claimIssued(self::OTHER_PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertSame(0, $this->receipts());
    }

    /**
     * A save or load drops issues after its point and leaves other playthroughs alone. The row at the point stays.
     */
    public function testSaveAndLoadRewindLaterIssues(): void
    {
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 2000, ComeCloserAction::ACTION);
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 5000, ComeCloserAction::ACTION);
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 4000, ComeCloserAction::ACTION);
        ComeCloserIssuedDAO::record(self::OTHER_PLAYTHROUGH, $this->lydia, 5000, ComeCloserAction::ACTION);

        Playthrough::recordSave(self::PLAYTHROUGH, 4000, 50);
        $this->assertSame(4000, ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertSame(5000, ComeCloserIssuedDAO::latestGamets(self::OTHER_PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));

        Playthrough::restoreLoad(self::OTHER_PLAYTHROUGH, 10, null, self::SESSION);
        $this->assertSame(4000, ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertNull(ComeCloserIssuedDAO::latestGamets(self::OTHER_PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));

        Playthrough::restoreLoad(self::PLAYTHROUGH, 1500, null, self::SESSION);
        $this->assertNull(ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertSame(0, $this->receipts());
    }

    /**
     * Returns how many action receipts exist. Publication of the hold must not write one.
     */
    private function receipts(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_action_receipt');
    }
}
