<?php

/**
 * Tests the toast hold on the shared issued table: its own action, and the same save/load cut.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

final class ToastIssuedTest extends TestCase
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
     * A published toast holds only toast. A come_closer row on the same actor does not.
     */
    public function testToastDoesNotShareTheComeCloserHold(): void
    {
        $this->assertTrue(ComeCloserAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertTrue(ToastAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertFalse(ToastAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertFalse(ComeCloserAction::available(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertTrue(ToastAction::available(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 8_000));
        $this->assertSame(
            self::ISSUED,
            ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000, ComeCloserAction::ACTION)
        );
        $this->assertSame(
            self::ISSUED,
            ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000, ToastAction::ACTION)
        );
        $this->assertSame(0, $this->receipts());
    }

    /**
     * Existing come_closer rows stay come_closer. A save or load cuts both actions and leaves the row at the point.
     */
    public function testHistoricalComeCloserRowsStayAndBothActionsRewind(): void
    {
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 2000, ComeCloserAction::ACTION);
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 5000, ToastAction::ACTION);
        ComeCloserIssuedDAO::record(self::OTHER_PLAYTHROUGH, $this->lydia, 5000, ToastAction::ACTION);

        $stored = $this->connection->fetchOne(
            'SELECT action FROM core_come_closer_issued WHERE playthrough_id = :playthrough AND gamets = 2000',
            ['playthrough' => self::PLAYTHROUGH]
        );
        $this->assertSame(ComeCloserAction::ACTION, $stored);
        $this->assertSame(2000, ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertSame(5000, ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ToastAction::ACTION));

        Playthrough::recordSave(self::PLAYTHROUGH, 4000, 50);
        $this->assertSame(2000, ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertNull(ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ToastAction::ACTION));
        $this->assertSame(5000, ComeCloserIssuedDAO::latestGamets(self::OTHER_PLAYTHROUGH, $this->lydia, 9000, ToastAction::ACTION));

        Playthrough::restoreLoad(self::PLAYTHROUGH, 1500, null, self::SESSION);
        $this->assertNull(ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, 9000, ComeCloserAction::ACTION));
        $this->assertSame(0, $this->receipts());
    }

    /**
     * A published follow holds only follow. Come closer and toast on the same actor do not, and a save cuts it.
     */
    public function testFollowDoesNotShareOtherHoldsAndRewinds(): void
    {
        $this->assertTrue(CompanionOrders::claimIssued(CompanionOrders::FOLLOW_ACTION, self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertTrue(ComeCloserAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertTrue(ToastAction::claimIssued(self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertFalse(CompanionOrders::claimIssued(CompanionOrders::FOLLOW_ACTION, self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertSame([], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 8_000));
        $this->assertFalse(ComeCloserAction::available(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertSame(
            self::ISSUED,
            ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000, CompanionOrders::FOLLOW_ACTION)
        );
        $this->assertSame(0, $this->receipts());

        Playthrough::recordSave(self::PLAYTHROUGH, self::ISSUED - 1, 50);
        $this->assertSame([], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000));
        $this->assertNull(
            ComeCloserIssuedDAO::latestGamets(self::PLAYTHROUGH, $this->lydia, self::ISSUED + 1000, CompanionOrders::FOLLOW_ACTION)
        );
        $this->assertSame(0, $this->receipts());
    }

    /**
     * A published wait holds only wait, for 300 in-game seconds. Follow, come closer and toast do not, and a save cuts it.
     */
    public function testWaitDoesNotShareFollowAndRewinds(): void
    {
        $soon = self::ISSUED + 1000;
        $this->assertTrue(CompanionOrders::claimIssued(CompanionOrders::FOLLOW_ACTION, self::PLAYTHROUGH, $this->lydia, self::ISSUED));
        $this->assertSame([CompanionOrders::FOLLOW_ACTION], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $soon));
        $this->assertTrue(CompanionOrders::claimIssued(CompanionOrders::WAIT_ACTION, self::PLAYTHROUGH, $this->lydia, $soon));
        $this->assertFalse(CompanionOrders::claimIssued(CompanionOrders::FOLLOW_ACTION, self::PLAYTHROUGH, $this->lydia, $soon));
        $this->assertTrue(ComeCloserAction::claimIssued(self::PLAYTHROUGH, $this->lydia, $soon));
        $this->assertTrue(ToastAction::claimIssued(self::PLAYTHROUGH, $this->lydia, $soon));
        $this->assertSame(
            [CompanionOrders::FOLLOW_ACTION, CompanionOrders::WAIT_ACTION],
            CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $soon)
        );

        $followClear = self::ISSUED + 8_000;
        $this->assertSame([CompanionOrders::WAIT_ACTION], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $followClear));
        $this->assertTrue(CompanionOrders::claimIssued(CompanionOrders::FOLLOW_ACTION, self::PLAYTHROUGH, $this->lydia, $followClear));

        $waitClear = intdiv(
            (ComeCloserAction::inGameSeconds($soon) + CompanionOrders::WAIT_COOLDOWN_SECONDS) * 100_000 + 863,
            864
        );
        $this->assertSame([CompanionOrders::WAIT_ACTION], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $waitClear - 1));
        $this->assertSame([], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $waitClear));
        $this->assertTrue(CompanionOrders::claimIssued(CompanionOrders::WAIT_ACTION, self::PLAYTHROUGH, $this->lydia, $waitClear));
        $this->assertSame(0, $this->receipts());

        ComeCloserIssuedDAO::record(self::OTHER_PLAYTHROUGH, $this->lydia, self::ISSUED, CompanionOrders::WAIT_ACTION);
        Playthrough::recordSave(self::PLAYTHROUGH, self::ISSUED - 1, 50);
        $this->assertSame([], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $waitClear));
        $this->assertSame(
            [CompanionOrders::WAIT_ACTION],
            CompanionOrders::withheld(self::OTHER_PLAYTHROUGH, $this->lydia, $soon)
        );
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, $waitClear + 5000, CompanionOrders::WAIT_ACTION);
        $this->assertSame([], CompanionOrders::withheld(self::PLAYTHROUGH, $this->lydia, $waitClear));
        $this->assertSame(0, $this->receipts());
    }

    /**
     * The action check refuses a name this slice does not store. Follow and Wait are stored by their own tests.
     */
    public function testAnUnknownActionMayNotBeStored(): void
    {
        $this->expectException(DriverException::class);
        ComeCloserIssuedDAO::record(self::PLAYTHROUGH, $this->lydia, 2000, 'drink');
    }

    /**
     * Returns how many action receipts exist. Publication of the hold must not write one.
     */
    private function receipts(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_action_receipt');
    }
}
