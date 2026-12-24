<?php

/**
 * Tests the Sit companion order: take_seat is listed and becomes the "sit" verb only when the game offered it.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Drivers\Llm\LLMRequest;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\TurnActionSet;
use PHPUnit\Framework\TestCase;

final class SeatOrdersTest extends TestCase
{
    /**
     * Without the game's seat_orders flag the action list stays Follow, Wait and Release.
     */
    public function testTakeSeatIsListedOnlyWhenOffered(): void
    {
        $this->assertSame(['follow_player', 'wait_here', 'end_order'], array_column(CompanionOrders::actions(), 'name'));
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'take_seat'],
            array_column(CompanionOrders::actions(true), 'name')
        );
    }

    /**
     * take_seat maps to "sit" only for a line that offered Sit; the other verbs do not depend on it.
     */
    public function testTakeSeatMapsToSitOnlyWhenOffered(): void
    {
        $this->assertNull(CompanionOrders::verbFor('take_seat'));
        $this->assertSame('sit', CompanionOrders::verbFor('take_seat', true));
        $this->assertSame('follow', CompanionOrders::verbFor('follow_player'));
        $this->assertSame('release', CompanionOrders::verbFor('end_order', true));
        $this->assertNull(CompanionOrders::verbFor('sit', true));
        $this->assertNull(CompanionOrders::verbFor(null, true));
    }

    /**
     * In two-step mode take_seat is a core action the server resolves without arguments.
     */
    public function testTakeSeatIsResolvableInTwoStepMode(): void
    {
        $this->assertContains('take_seat', array_column(DialogueActions::resolvable(CompanionOrders::actions(true)), 'name'));
    }

    /** The NPC's own Sit or Sleep is the only action the second model may carry out; other intents keep the whole list. */
    public function testChosenSeatOrSleepCannotBecomeAnotherAction(): void
    {
        $asked = '';
        $resolver = new ActionResolver(chatComplete: static function (LLMRequest $request) use (&$asked): array {
            $asked = $request->messages[0]['content'];

            return ['action' => 'take_seat', 'target' => '', 'item' => '', 'amount' => 0];
        });
        $rows = CompanionOrders::actions(true, true);
        $input = ['dialogue' => ['text' => 'come here and sit with me']];
        $reply = ['message' => 'I would be delighted to join you.'];
        $this->assertSame(['action' => 'take_seat'], $resolver->resolve($rows, 'take_seat', $input, $reply, '0001A694'));
        $this->assertStringContainsString('- take_seat:', $asked);
        $this->assertStringNotContainsString('follow_player', $asked);
        $resolver->resolve($rows, 'go_to_sleep', $input, $reply, '0001A694');
        $this->assertStringContainsString('- go_to_sleep:', $asked);
        $this->assertStringNotContainsString('take_seat', $asked);
        $resolver->resolve($rows, 'sit with the player', $input, $reply, '0001A694');
        $this->assertStringContainsString('- follow_player:', $asked);
        $this->assertStringContainsString('- take_seat:', $asked);
    }

    /** A seat name, reference, fee or metadata is ignored: the action runs and the game still selects. */
    public function testTakeSeatIgnoresModelSuppliedArguments(): void
    {
        $seat = CompanionOrders::SEAT_ACTION;
        $base = ['action' => $seat, 'target' => '', 'amount' => 0];
        $offered = [$seat => ['name' => $seat]];
        $this->assertSame(['action' => $seat], ActionResolver::fieldsFor($base, $offered, [], []));
        foreach ([['target' => 'player'], ['target' => 'FF000019'], ['destination' => 'Chair'], ['amount' => 1], ['metadata' => null], ['fee' => 0]] as $fields) {
            $reply = $fields + $base;
            $this->assertTrue(CompanionOrders::seatReplyHasArguments($reply));
            $this->assertSame(['action' => $seat], ActionResolver::fieldsFor($reply, $offered, [], []));
            $this->assertSame(['action' => $seat], CompanionOrders::withoutArguments($reply));
        }
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor($base, [], [], []));
        $inspect = ['action' => 'inspect', 'target' => 'Lydia'];
        $this->assertSame($inspect, CompanionOrders::withoutArguments($inspect));
    }

    /**
     * The result field names the verb with the bound line, NPC and character, as for the other orders.
     */
    public function testSitResultCarriesTheBinding(): void
    {
        $origin = ['chain_id' => 'chain-1', 'owner_rid' => '0001A694', 'text' => 'Take a seat.'];

        $this->assertSame(
            ['verb' => 'sit', 'chain_id' => 'chain-1', 'owner_rid' => '0001A694', 'character_id' => 42],
            CompanionOrders::result('sit', $origin, 42)
        );
    }

    /**
     * Follow and Wait are held apart. Each leaves the other orders, in dialogue and for Director.
     */
    public function testFollowHoldLeavesTheOtherOrders(): void
    {
        $heldFollow = array_column(
            ActionRegistry::builtinRows(true, true, true, false, false, [], withheldOrders: [CompanionOrders::FOLLOW_ACTION]),
            'name'
        );
        $heldWait = array_column(
            ActionRegistry::builtinRows(true, true, true, false, false, [], withheldOrders: [CompanionOrders::WAIT_ACTION]),
            'name'
        );
        $open = array_column(
            ActionRegistry::builtinRows(true, true, true, false, false, []),
            'name'
        );

        $this->assertSame(['wait_here', 'end_order', 'take_seat'], $heldFollow);
        $this->assertSame(['follow_player', 'end_order', 'take_seat'], $heldWait);
        $this->assertSame(['wait_here', 'end_order', 'take_seat'], array_column(TurnActionSet::directorRows(true, [CompanionOrders::FOLLOW_ACTION]), 'name'));
        $this->assertSame(['follow_player', 'end_order', 'take_seat'], array_column(TurnActionSet::directorRows(true, [CompanionOrders::WAIT_ACTION]), 'name'));
        $this->assertSame(['follow_player', 'wait_here', 'end_order', 'take_seat'], $open);
        $this->assertSame('follow', CompanionOrders::verbFor(CompanionOrders::FOLLOW_ACTION));
        $this->assertSame('wait', CompanionOrders::verbFor(CompanionOrders::WAIT_ACTION));
        $this->assertSame(CompanionOrders::FOLLOW_ACTION, CompanionOrders::heldActionForVerb('follow'));
        $this->assertSame(CompanionOrders::WAIT_ACTION, CompanionOrders::heldActionForVerb('wait'));
        $this->assertNull(CompanionOrders::heldActionForVerb('release'));
        $this->assertNull(CompanionOrders::heldActionForVerb('sit'));
        $this->assertSame(60, CompanionOrders::FOLLOW_COOLDOWN_SECONDS);
        $this->assertSame(300, CompanionOrders::WAIT_COOLDOWN_SECONDS);
        $this->assertSame(60, CompanionOrders::cooldownSeconds(CompanionOrders::FOLLOW_ACTION));
        $this->assertSame(300, CompanionOrders::cooldownSeconds(CompanionOrders::WAIT_ACTION));
        $this->assertNull(CompanionOrders::cooldownSeconds('end_order'));
        $this->assertNull(CompanionOrders::cooldownSeconds(CompanionOrders::SEAT_ACTION));
        $issued = 10_000_000;
        $then = ComeCloserAction::inGameSeconds($issued);
        $followAt = intdiv(($then + CompanionOrders::FOLLOW_COOLDOWN_SECONDS) * 100_000 + 863, 864);
        $waitAt = intdiv(($then + CompanionOrders::WAIT_COOLDOWN_SECONDS) * 100_000 + 863, 864);
        $this->assertTrue(CompanionOrders::holding($followAt - 1, $issued, CompanionOrders::FOLLOW_COOLDOWN_SECONDS));
        $this->assertFalse(CompanionOrders::holding($followAt, $issued, CompanionOrders::FOLLOW_COOLDOWN_SECONDS));
        $this->assertTrue(CompanionOrders::holding($waitAt - 1, $issued, CompanionOrders::WAIT_COOLDOWN_SECONDS));
        $this->assertFalse(CompanionOrders::holding($waitAt, $issued, CompanionOrders::WAIT_COOLDOWN_SECONDS));
        $this->assertTrue(CompanionOrders::holding($followAt, $issued, CompanionOrders::WAIT_COOLDOWN_SECONDS));
        $this->assertFalse(CompanionOrders::holding($issued, $issued + 1, CompanionOrders::WAIT_COOLDOWN_SECONDS));
        $this->assertFalse(CompanionOrders::holding(0, $issued, CompanionOrders::WAIT_COOLDOWN_SECONDS));
        $this->assertSame(
            ['verb' => 'follow', 'chain_id' => 'chain-1', 'owner_rid' => '0001A694', 'character_id' => 42],
            CompanionOrders::result('follow', ['chain_id' => 'chain-1', 'owner_rid' => '0001A694'], 42)
        );
        $this->assertSame(
            ['verb' => 'wait', 'chain_id' => 'chain-1', 'owner_rid' => '0001A694', 'character_id' => 42],
            CompanionOrders::result('wait', ['chain_id' => 'chain-1', 'owner_rid' => '0001A694'], 42)
        );
    }
}
