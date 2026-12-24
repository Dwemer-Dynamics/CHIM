<?php

/**
 * Tests the hold the inventory menu and the gift menu share on the issued table.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\DirectorSceneCatalog;
use Chim\Managers\ActionsManager\DirectorSceneLine;
use Chim\Managers\ActionsManager\OpenInventoryAction;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class OpenInventoryIssuedTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';

    /** Two gift menus the game received 50 real seconds apart, with most of that time in a paused menu. */
    private const FIRST_GIFT = 1_930_478_668;
    private const SECOND_GIFT = 1_930_494_690;

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;
    private int $npc;
    private int $otherNpc;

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
        $this->npc = $this->createNpc('Lydia');
        $this->otherNpc = $this->createNpc('Aela');
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
    }

    /**
     * Drops the test schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A second menu is refused until the window ends, for that NPC only, and other holds are separate.
     */
    public function testAPublishedMenuHoldsThatNpcUntilTheWindowEnds(): void
    {
        $this->assertTrue(OpenInventoryAction::claimIssued(self::PLAYTHROUGH, $this->npc, self::FIRST_GIFT));
        $this->assertFalse(OpenInventoryAction::claimIssued(self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT));
        $this->assertTrue(OpenInventoryAction::available(self::PLAYTHROUGH, $this->otherNpc, self::SECOND_GIFT));
        $this->assertTrue(ToastAction::available(self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT));

        $clear = $this->clearGamets(OpenInventoryAction::COOLDOWN_SECONDS);
        $this->assertFalse(OpenInventoryAction::available(self::PLAYTHROUGH, $this->npc, $clear - 1));
        $this->assertTrue(OpenInventoryAction::claimIssued(self::PLAYTHROUGH, $this->npc, $clear));
    }

    /**
     * The default window is at least 60 real seconds at timescale 20.
     */
    public function testTheDefaultWindowIsSixtyRealSecondsAtTheDefaultTimescale(): void
    {
        $this->assertSame(60, intdiv(OpenInventoryAction::COOLDOWN_SECONDS, 20));
    }

    /**
     * A Director scene neither lists nor publishes either menu while one of them holds the NPC.
     */
    public function testDirectorScenesShareTheHoldBetweenBothMenus(): void
    {
        $offers = [OpenInventoryAction::CAPABILITY => 1, AcceptGiftAction::CAPABILITY => 1];
        $menus = [OpenInventoryAction::ACTION, AcceptGiftAction::ACTION];
        $listed = DirectorSceneCatalog::freeze(self::PLAYTHROUGH, $this->npc, self::FIRST_GIFT, $offers);
        $this->assertEqualsCanonicalizing($menus, array_values(array_intersect($listed, $menus)));

        $this->assertTrue(DirectorSceneLine::claim(AcceptGiftAction::ACTION, self::PLAYTHROUGH, $this->npc, self::FIRST_GIFT));
        $listed = DirectorSceneCatalog::freeze(self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT, $offers);
        $this->assertSame([], array_values(array_intersect($listed, $menus)));
        foreach ($menus as $menu) {
            $this->assertFalse(DirectorSceneLine::stillAllowed($menu, self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT));
            $this->assertFalse(DirectorSceneLine::claim($menu, self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT));
        }
    }

    /**
     * Loading a save from before the menu clears its hold.
     */
    public function testALoadDropsTheHold(): void
    {
        $this->assertTrue(OpenInventoryAction::claimIssued(self::PLAYTHROUGH, $this->npc, self::FIRST_GIFT));
        Playthrough::restoreLoad(self::PLAYTHROUGH, self::FIRST_GIFT - 1, null, self::SESSION);
        $this->assertTrue(OpenInventoryAction::available(self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT));
    }

    /**
     * The catalog edits one window, on open_inventory, and the gift menu follows it.
     */
    public function testTheGiftMenuUsesTheInventoryMenuWindow(): void
    {
        $this->assertSame(OpenInventoryAction::ACTION, ActionEligibility::cooldownOwner(AcceptGiftAction::ACTION));
        $this->assertSame(OpenInventoryAction::COOLDOWN_SECONDS, ActionEligibility::defaultCooldown(AcceptGiftAction::ACTION));
        $this->assertContains('cooldown_seconds', ActionEligibility::fields(OpenInventoryAction::ACTION) ?? []);
        $this->assertNotContains('cooldown_seconds', ActionEligibility::fields(AcceptGiftAction::ACTION) ?? []);

        $this->assertTrue(OpenInventoryAction::claimIssued(self::PLAYTHROUGH, $this->npc, self::FIRST_GIFT));
        $this->connection->executeStatement(
            "INSERT INTO core_action_custom (owner, action_id, revision, overrides, policy) VALUES ('core', 'open_inventory', 1, '{}', CAST(:policy AS jsonb))",
            ['policy' => '{"cooldown_seconds": 0}']
        );
        $this->assertTrue(OpenInventoryAction::available(self::PLAYTHROUGH, $this->npc, self::SECOND_GIFT));
    }

    /**
     * Returns the first gamets at which a hold of $seconds from the first gift has ended.
     */
    private function clearGamets(int $seconds): int
    {
        return intdiv((ComeCloserAction::inGameSeconds(self::FIRST_GIFT) + $seconds) * 100_000 + 863, 864);
    }

    /**
     * Stores one active NPC and returns its character id.
     */
    private function createNpc(string $name): int
    {
        return (int) $this->connection->fetchOne(
            "INSERT INTO core_npc (canonical_name, metadata) VALUES (:name, CAST('{\"active\": true}' AS jsonb)) RETURNING character_id",
            ['name' => $name]
        );
    }
}
