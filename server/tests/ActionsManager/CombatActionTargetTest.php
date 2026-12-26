<?php

/**
 * Tests that brawl and surrender keep the player as their only opponent when the model names the player as target.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Lib\PlayerName;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\CombatAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class CombatActionTargetTest extends TestCase
{
    protected function setUp(): void
    {
        PlayerName::set('Varek');
    }

    protected function tearDown(): void
    {
        PlayerName::set('');
    }

    /**
     * A resolver answer for brawl or surrender that names the player, by name or as player, you or me, is kept.
     */
    public function testBrawlAndSurrenderAcceptThePlayerAsTarget(): void
    {
        foreach ([CombatAction::BRAWL, CombatAction::SURRENDER] as $name) {
            $offered = [$name => ['name' => $name]];
            foreach (['', 'Varek', ' varek ', 'player', 'The player', 'you', 'me'] as $target) {
                $this->assertSame(
                    ['action' => $name],
                    ActionResolver::fieldsFor(['action' => $name, 'target' => $target, 'item' => '', 'amount' => 0], $offered, [], []),
                    "$name with target '$target'"
                );
            }
        }
    }

    /**
     * Anybody else as target still drops the action: the game would fight the player anyway. An item or an amount is ignored.
     */
    public function testBrawlDropsAnotherTargetAndIgnoresAnItemOrAnAmount(): void
    {
        $offered = [CombatAction::BRAWL => ['name' => CombatAction::BRAWL]];
        $resolve = static fn (array $answer): array => ActionResolver::fieldsFor(['action' => CombatAction::BRAWL] + $answer, $offered, [], []);
        $this->assertSame(['action' => ''], $resolve(['target' => 'Lydia']));
        $this->assertSame(['action' => ''], $resolve(['target' => 'Varek the Bold']));
        // An item or an amount is not used and is ignored (log 16677).
        $this->assertSame(['action' => CombatAction::BRAWL], $resolve(['target' => 'Varek', 'item' => 'Iron Sword']));
        $this->assertSame(['action' => CombatAction::BRAWL], $resolve(['target' => '', 'amount' => 5]));
    }

    /**
     * The published selection names the player, whichever form the model used. Without a known name, only the
     * generic words count.
     */
    public function testSelectionNamesThePlayer(): void
    {
        $player = ['target_rid' => RuntimeId::PLAYER];
        $this->assertSame($player, CombatAction::selection(CombatAction::BRAWL, ['target' => 'Varek'], []));
        $this->assertSame($player, CombatAction::selection(CombatAction::SURRENDER, [CombatAction::TARGET_FIELD => 'player'], []));
        $this->assertNull(CombatAction::selection(CombatAction::BRAWL, ['target' => 'Cade'], []));
        PlayerName::set('');
        $this->assertNull(CombatAction::selection(CombatAction::BRAWL, ['target' => 'Varek'], []));
        $this->assertSame($player, CombatAction::selection(CombatAction::BRAWL, ['target' => 'you'], []));
    }
}
