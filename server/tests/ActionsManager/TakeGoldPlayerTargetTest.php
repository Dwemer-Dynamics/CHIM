<?php

/**
 * Tests that take_gold_from_player stays a bare answer when the model writes the player as target.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Lib\PlayerName;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\TakeGoldFromPlayerAction;
use PHPUnit\Framework\TestCase;

final class TakeGoldPlayerTargetTest extends TestCase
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
     * The action model answered target "Varek" (the player) with amount 500: the quote is kept.
     */
    public function testAPlayerTargetIsKept(): void
    {
        $name = TakeGoldFromPlayerAction::ACTION;
        $offered = [$name => ['name' => $name]];
        foreach (['', 'Varek', ' varek ', 'player', 'you', 'me'] as $target) {
            $this->assertSame(
                ['action' => $name, TakeGoldFromPlayerAction::AMOUNT_FIELD => '500'],
                ActionResolver::fieldsFor(['action' => $name, 'target' => $target, 'item' => '', 'amount' => 500], $offered, [], []),
                "target '$target'"
            );
        }
    }

    /**
     * Another person, an item or no amount still publishes nothing.
     */
    public function testAnotherTargetAnItemOrNoAmountIsDropped(): void
    {
        $name = TakeGoldFromPlayerAction::ACTION;
        $offered = [$name => ['name' => $name]];
        $resolve = static fn (array $answer): array => ActionResolver::fieldsFor(['action' => $name] + $answer, $offered, [], []);
        $this->assertSame(['action' => ''], $resolve(['target' => 'Lydia', 'item' => '', 'amount' => 500]));
        $this->assertSame(['action' => ''], $resolve(['target' => 'Varek', 'item' => 'Iron Sword', 'amount' => 500]));
        $this->assertSame(['action' => ''], $resolve(['target' => 'Varek', 'item' => '', 'amount' => 0]));
    }

    /**
     * The single-step reply reads the same way: the player as action_target is no target.
     */
    public function testSelectionAcceptsThePlayerAsActionTarget(): void
    {
        $reply = ['action' => TakeGoldFromPlayerAction::ACTION, TakeGoldFromPlayerAction::AMOUNT_FIELD => '500'];
        $this->assertSame(500, TakeGoldFromPlayerAction::selection($reply + ['action_target' => 'Varek'], 1000));
        $this->assertNull(TakeGoldFromPlayerAction::selection($reply + ['action_target' => 'Lydia'], 1000));
        $this->assertNull(TakeGoldFromPlayerAction::selection($reply + ['item' => 'Iron Sword'], 1000));
    }
}
