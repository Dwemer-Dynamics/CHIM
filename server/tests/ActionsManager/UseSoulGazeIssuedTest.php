<?php

/**
 * Tests the Soul Gaze hold: actor and playthrough scope, the 300-second boundary, and save/load rewind.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\UseSoulGazeAction;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class UseSoulGazeIssuedTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const ISSUED = 10_000_000;

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;
    private int $lydia;

    /**
     * Creates fresh tables and one NPC, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
        $this->lydia = (int) $this->connection->fetchOne(
            "INSERT INTO core_npc (canonical_name, metadata) VALUES ('Lydia', CAST('{\"active\": true}' AS jsonb)) RETURNING character_id"
        );
        Playthrough::restoreLoad(self::OTHER_PLAYTHROUGH, 10, null, self::SESSION);
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A come-closer issue does not hold Soul Gaze, and the hold clears at exactly 300 converted seconds.
     */
    public function testTheHoldIsThisActionForThreeHundredSeconds(): void
    {
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, self::ISSUED, ComeCloserAction::ACTION);
        $this->assertTrue(UseSoulGazeAction::available(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertTrue(UseSoulGazeAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertFalse(UseSoulGazeAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertTrue(ComeCloserAction::available(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 20_000));
        $then = ComeCloserAction::inGameSeconds(self::ISSUED);
        $clear = intdiv(($then + UseSoulGazeAction::COOLDOWN_SECONDS) * 100_000 + 863, 864);
        $this->assertFalse(UseSoulGazeAction::available(self::PLAYTHROUGH, $this->lydia, $clear - 1));
        $this->assertTrue(UseSoulGazeAction::available(self::PLAYTHROUGH, $this->lydia, $clear));
        $this->assertSame(0, $this->receipts());
    }

    /**
     * A save or load drops Soul Gaze issues after its point and leaves other playthroughs and other actions alone.
     */
    public function testSaveAndLoadRewindLaterIssues(): void
    {
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 2000, ComeCloserAction::ACTION);
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 5000, UseSoulGazeAction::ACTION);
        ComeCloserIssuedDAO::record(self::OTHER_PLAYTHROUGH, $this->lydia, 5000, UseSoulGazeAction::ACTION);

        Playthrough::recordSave(self::PLAYTHROUGH, 4000, 50);
        $this->assertSame(2000, ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertNull(ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, UseSoulGazeAction::ACTION));
        $this->assertSame(5000, ComeCloserIssuedDAO::latestGamets(self::OTHER_PLAYTHROUGH, $this->lydia, 9000, UseSoulGazeAction::ACTION));

        Playthrough::restoreLoad(self::PLAYTHROUGH, 1500, null, self::SESSION);
        $this->assertNull(ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertSame(5000, ComeCloserIssuedDAO::latestGamets(self::OTHER_PLAYTHROUGH, $this->lydia, 9000, UseSoulGazeAction::ACTION));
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
