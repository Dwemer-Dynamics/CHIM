<?php

/**
 * Tests that an attack target may be farther than the follow range, up to CombatAction::HOSTILE_RANGE.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\CombatAction;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class CombatActionRangeTest extends TestCase
{
    private const OWNER = '0001A694';

    /**
     * Log 16677: the wolf was 2824 units away. The game lists such a row only when it is hostile, so attack keeps it,
     * while follow_actor, which reads the same row shape, still stops at 1024.
     */
    public function testAttackKeepsAFarHostileRowAndFollowActorDoesNot(): void
    {
        $rows = [
            ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'player' => true, 'distance' => 120.5],
            ['rid' => '0001B1C8', 'name' => 'Wolf', 'player' => false, 'distance' => 2824.37],
            ['rid' => '0001B1CA', 'name' => 'Edge', 'player' => false, 'distance' => 4096],
            ['rid' => '0001B1CC', 'name' => 'Past', 'player' => false, 'distance' => 4096.5],
        ];
        $offer = CombatAction::offer([CombatAction::ATTACK => 1, CombatAction::TARGETS => $rows], self::OWNER);
        $this->assertNotNull($offer);
        $this->assertSame([CombatAction::ATTACK], $offer['actions']);
        $this->assertSame(
            [
                ['rid' => RuntimeId::PLAYER, 'name' => 'Varek'],
                ['rid' => '0001B1C8', 'name' => 'Wolf'],
                ['rid' => '0001B1CA', 'name' => 'Edge'],
            ],
            $offer['targets']
        );
        $this->assertSame(
            [['rid' => RuntimeId::PLAYER, 'name' => 'Varek']],
            FollowActorAction::candidates([FollowActorAction::TARGETS => $rows], self::OWNER)
        );
    }
}
