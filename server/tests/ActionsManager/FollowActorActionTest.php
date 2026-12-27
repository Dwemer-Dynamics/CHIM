<?php

/**
 * Tests follow_actor: frozen same-cell targets, both resolution modes, and the player distinction.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class FollowActorActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = '0001A694';
    private const LYDIA = '000A2C94';
    private const FAR = '00013480';

    /**
     * Follow actor is listed only from its own flag. Follow Player and Director stay on theirs.
     */
    public function testFollowActorIsGatedApartFromFollowPlayer(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true);
        $with = ActionRegistry::builtinRows(true, false, false, false, false, followActor: true);
        $this->assertNotContains(FollowActorAction::ACTION, array_column($without, 'name'));
        $this->assertContains(FollowActorAction::ACTION, array_column($with, 'name'));
        $this->assertContains(CompanionOrders::FOLLOW_ACTION, array_column($without, 'name'));
        $this->assertNotContains(FollowActorAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(FollowActorAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertSame('follow_actor', ActionRegistry::find(FollowActorAction::ACTION)?->resolution);
        $this->assertSame(['action_target'], ActionRegistry::find(FollowActorAction::ACTION)?->replyFields());
        $this->assertSame(1024, FollowActorAction::CANDIDATE_RANGE);
    }

    /**
     * Exact rows at or inside 1024 units are eligible, including a proven player row.
     *
     * A finite float such as 12.0 is a distance. The native list sends that rounded float.
     */
    public function testCandidatesKeepSameCellGiverRelativeActors(): void
    {
        $input = $this->request();
        $actors = FollowActorAction::candidates($input, self::OWNER);
        $player = ['rid' => RuntimeId::PLAYER, 'name' => 'Varek'];
        $lydia = ['rid' => self::LYDIA, 'name' => 'Lydia'];
        $close = ['rid' => '0001B1A2', 'name' => 'Close'];
        $this->assertSame([$player, $lydia, $close], $actors);
        $this->assertSame($close, FollowActorAction::match('Close', $actors));
        foreach (['player', 'me', 'Varek', RuntimeId::PLAYER] as $target) {
            $this->assertSame($player, FollowActorAction::match($target, $actors));
            $this->assertSame(['target_rid' => RuntimeId::PLAYER], FollowActorAction::selection([
                'action_target' => $target,
            ], $actors));
        }
        $this->assertNull(FollowActorAction::match('me', [$lydia]));
        $this->assertSame($lydia, FollowActorAction::match('Lydia', $actors));
        $this->assertSame($lydia, FollowActorAction::match('0x' . self::LYDIA, $actors));
        $this->assertSame($lydia, FollowActorAction::match('Lydia [RefID: ' . self::LYDIA . ']', $actors));
        $this->assertSame($player, FollowActorAction::match('me [RefID: 00000014]', $actors));
        $this->assertNull(FollowActorAction::match('Varek [RefID: ' . self::LYDIA . ']', $actors));
        $this->assertNull(FollowActorAction::match('Lydia [RefID: 00000000]', $actors));
        $ada = ['rid' => self::FAR, 'name' => 'Ada'];
        $this->assertSame($ada, FollowActorAction::match('Ada', [$ada]));
        $this->assertNull(FollowActorAction::match('Aela', $actors));
        $this->assertNull(FollowActorAction::match('Farmer', $actors));
        $selected = FollowActorAction::selection(['action_target' => 'Lydia'], $actors);
        $this->assertSame(['target_rid' => self::LYDIA], $selected);
    }

    /**
     * A repeated name, a distance past 1024, the giver, and an extra field offer nothing for that row.
     */
    public function testIneligibleRowsAreDropped(): void
    {
        $input = $this->request();
        $input[FollowActorAction::TARGETS][] = ['rid' => '00013BBF', 'name' => 'Lydia', 'player' => false, 'distance' => 10];
        $input[FollowActorAction::TARGETS][] = ['rid' => self::FAR, 'name' => 'Farmer', 'player' => false, 'distance' => 1025];
        $input[FollowActorAction::TARGETS][] = ['rid' => '0001A696', 'name' => 'Uthgerd', 'player' => false, 'distance' => 12, 'dead' => false];
        $actors = FollowActorAction::candidates($input, self::OWNER);
        $this->assertNull(FollowActorAction::match('Lydia', $actors));
        $this->assertNull(FollowActorAction::match('Farmer', $actors));
        $this->assertNull(FollowActorAction::match('Uthgerd', $actors));
        $this->assertNull(FollowActorAction::match('Aela', $actors));
    }

    /**
     * Finite floats inside 0 through 1024 stay. Strings, non-finite values, and out-of-range numbers do not.
     *
     * Rounding is not applied. 1024.4 and -0.4 would land inside the range if rounded, and both are left out.
     * A repeated runtime id and a name that is not the exact stored name are still left out.
     */
    public function testFiniteFloatDistancesStayInsideTheExactRange(): void
    {
        $kept = [
            ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'player' => true, 'distance' => 40.25],
            ['rid' => self::LYDIA, 'name' => 'Lydia', 'player' => false, 'distance' => 12.0],
            ['rid' => '0001B1B0', 'name' => 'Near', 'player' => false, 'distance' => 0.01],
            ['rid' => '0001B1B5', 'name' => 'Fraction', 'player' => false, 'distance' => 12.25],
            ['rid' => '0001B1B1', 'name' => 'Edge', 'player' => false, 'distance' => 1024.0],
            ['rid' => '0001B1B2', 'name' => 'Zero', 'player' => false, 'distance' => 0.0],
            ['rid' => '0001B1B3', 'name' => 'Whole', 'player' => false, 'distance' => 0],
            ['rid' => '0001B1B4', 'name' => 'FarEdge', 'player' => false, 'distance' => 1024],
        ];
        $rejected = [
            ['rid' => '0001B1C0', 'name' => 'Text', 'player' => false, 'distance' => '12'],
            ['rid' => '0001B1C1', 'name' => 'DecimalText', 'player' => false, 'distance' => '12.25'],
            ['rid' => '0001B1CE', 'name' => 'WholeText', 'player' => false, 'distance' => '12.0'],
            ['rid' => '0001B1CF', 'name' => 'Exponent', 'player' => false, 'distance' => '1e2'],
            ['rid' => '0001B1C2', 'name' => 'ZeroText', 'player' => false, 'distance' => '0'],
            ['rid' => '0001B1C3', 'name' => 'Missing', 'player' => false, 'distance' => NAN],
            ['rid' => '0001B1C4', 'name' => 'Endless', 'player' => false, 'distance' => INF],
            ['rid' => '0001B1C5', 'name' => 'BelowEndless', 'player' => false, 'distance' => -INF],
            ['rid' => '0001B1C6', 'name' => 'RoundIn', 'player' => false, 'distance' => 1024.4],
            ['rid' => '0001B1D0', 'name' => 'JustOver', 'player' => false, 'distance' => 1024.01],
            ['rid' => '0001B1C7', 'name' => 'RoundZero', 'player' => false, 'distance' => -0.4],
            ['rid' => '0001B1C8', 'name' => 'Past', 'player' => false, 'distance' => 1025.0],
            ['rid' => '0001B1C9', 'name' => 'Negative', 'player' => false, 'distance' => -1],
            ['rid' => '0001B1CA', 'name' => 'Flag', 'player' => false, 'distance' => true],
            ['rid' => '0001B1D1', 'name' => 'Unset', 'player' => false, 'distance' => false],
            ['rid' => '0001B1CB', 'name' => 'Empty', 'player' => false, 'distance' => null],
            ['rid' => self::OWNER, 'name' => 'Aela', 'player' => false, 'distance' => 1.25],
            ['rid' => '0001B1CC', 'name' => 'NotPlayer', 'player' => true, 'distance' => 2.5],
            ['rid' => '0001B1CD', 'name' => '  Spaced', 'player' => false, 'distance' => 3.5],
        ];
        $input = $this->request();
        $input[FollowActorAction::TARGETS] = array_merge($kept, $rejected);
        $actors = FollowActorAction::candidates($input, self::OWNER);
        $this->assertSame([
            ['rid' => RuntimeId::PLAYER, 'name' => 'Varek'],
            ['rid' => self::LYDIA, 'name' => 'Lydia'],
            ['rid' => '0001B1B0', 'name' => 'Near'],
            ['rid' => '0001B1B5', 'name' => 'Fraction'],
            ['rid' => '0001B1B1', 'name' => 'Edge'],
            ['rid' => '0001B1B2', 'name' => 'Zero'],
            ['rid' => '0001B1B3', 'name' => 'Whole'],
            ['rid' => '0001B1B4', 'name' => 'FarEdge'],
        ], $actors);
        foreach ($rejected as $row) {
            $this->assertNull(FollowActorAction::match($row['name'], $actors));
        }
        $input[FollowActorAction::TARGETS][] = ['rid' => '0001B1B0', 'name' => 'Near Again', 'player' => false, 'distance' => 4.5];
        $repeated = FollowActorAction::candidates($input, self::OWNER);
        $this->assertNotContains('0001B1B0', array_column($repeated, 'rid'));
        $this->assertSame(['rid' => self::LYDIA, 'name' => 'Lydia'], FollowActorAction::match('Lydia', $repeated));
    }

    /**
     * Single-step and two-step both require one exact actor and reject an item or amount.
     */
    public function testBothModesResolveOneActor(): void
    {
        $actors = FollowActorAction::candidates($this->request(), self::OWNER);
        $offered = [FollowActorAction::ACTION => FollowActorAction::actions()[0]];
        $resolved = ActionResolver::fieldsFor(
            ['action' => FollowActorAction::ACTION, 'target' => 'Lydia', 'item' => '', 'amount' => 0],
            $offered,
            [],
            [],
            [],
            [],
            [],
            null,
            [],
            [],
            $actors,
        );
        $this->assertSame([
            'action' => FollowActorAction::ACTION,
            'action_target' => self::LYDIA,
        ], $resolved);
        $rejected = ActionResolver::fieldsFor(
            ['action' => FollowActorAction::ACTION, 'target' => 'Lydia', 'item' => 'sword', 'amount' => 0],
            $offered,
            [],
            [],
            [],
            [],
            [],
            null,
            [],
            [],
            $actors,
        );
        // An item is not used and is ignored.
        $this->assertSame(['action' => FollowActorAction::ACTION, 'action_target' => self::LYDIA], $rejected);
        $this->assertNull(FollowActorAction::selection([
            'action_target' => 'Lydia',
            'amount' => 1,
        ], $actors));
        $this->assertTrue(FollowActorAction::hasRejectedArgument(['action_target' => 'Lydia', 'target' => 'Lydia']));
        $payload = DialogueActions::payload(
            $this->request(),
            'request-1',
            FollowActorAction::origin($this->request()),
            7,
            FollowActorAction::ACTION,
            FollowActorAction::result(['target_rid' => self::LYDIA])
        );
        $this->assertSame(['target_rid' => self::LYDIA], $payload['result']['follow_actor']);
        $this->assertSame(FollowActorAction::ACTION, $payload['result']['action']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertTrue(ActionReceipt::covers([
            'action' => FollowActorAction::ACTION,
            'fields' => FollowActorAction::result(['target_rid' => self::LYDIA]),
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => FollowActorAction::ACTION,
            'fields' => FollowActorAction::result(['target_rid' => RuntimeId::PLAYER]),
        ]));
    }

    /**
     * Rechat, a companion comment, and a missing integer flag do not bind the offer.
     */
    public function testOnlyADirectLineBinds(): void
    {
        $this->assertNotNull(FollowActorAction::origin($this->request()));
        $rechat = $this->request();
        $rechat['type'] = 'dialogue.rechat';
        $this->assertNull(FollowActorAction::origin($rechat));
        $ambient = $this->request();
        $ambient['type'] = 'dialogue.companion_comment';
        $this->assertNull(FollowActorAction::origin($ambient));
        $this->assertStringContainsString('existing player follow package', FollowActorAction::actions()[0]['description']);
    }

    /**
     * A direct player line can carry the offer. The target list is the frozen sidecar.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => '11111111-1111-4111-8111-111111111111',
            'session_id' => self::SESSION,
            'gamets' => 10,
            'gametm' => 10,
            'chain_id' => self::CHAIN,
            'location' => ['cell_rid' => '000165A4'],
            'actors' => ['present' => [['rid' => self::OWNER, 'name' => 'Aela', 'distance' => 0]]],
            FollowActorAction::CAPABILITY => 1,
            FollowActorAction::TARGETS => [
                ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'player' => true, 'distance' => 40],
                ['rid' => self::OWNER, 'name' => 'Aela', 'player' => false, 'distance' => 0],
                ['rid' => self::LYDIA, 'name' => 'Lydia', 'player' => false, 'distance' => 1024],
                ['rid' => self::FAR, 'name' => 'Farmer', 'player' => false, 'distance' => 1025],
                ['rid' => '0001B1A2', 'name' => 'Close', 'player' => false, 'distance' => 12.0],
            ],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'speaker_name' => 'Varek',
                'text' => 'Follow Lydia.',
                'input_mode' => 'standard',
            ],
            'routing' => [
                'target_mode' => 'direct',
                'source' => 'chim_nearest_npc',
                'listener_rid' => self::OWNER,
                'listener_name' => 'Aela',
            ],
        ];
    }
}
