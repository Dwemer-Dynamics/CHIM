<?php

/**
 * Tests give_gold_to: frozen recipients, fenced gold, both resolution modes, and the receipt name.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\GiveGoldToAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class GiveGoldToActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = '0001A694';

    /**
     * Give gold is listed only from its own flag. Accept Gift and Director stay on theirs.
     */
    public function testGiveGoldIsGatedApartFromAcceptGiftAndDirector(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, true, true);
        $gold = ActionRegistry::builtinRows(true, false, false, false, false, giveGoldTo: true);
        $gift = ActionRegistry::builtinRows(true, false, false, false, false, acceptGift: true);
        $this->assertNotContains(GiveGoldToAction::ACTION, array_column($without, 'name'));
        $this->assertContains(GiveGoldToAction::ACTION, array_column($gold, 'name'));
        $this->assertNotContains(AcceptGiftAction::ACTION, array_column($gold, 'name'));
        $this->assertNotContains(GiveGoldToAction::ACTION, array_column($gift, 'name'));
        $this->assertNotContains(GiveGoldToAction::DONOR_NAME, array_column($gold, 'name'));
        $this->assertNotContains(GiveGoldToAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertSame('give_gold_to', ActionRegistry::find(GiveGoldToAction::ACTION)?->resolution);
        $this->assertSame(['action_target', 'amount'], ActionRegistry::find(GiveGoldToAction::ACTION)?->replyFields());
    }

    /**
     * Recipients are the player and one in-range living NPC. The giver, creatures, bodies, and far actors are not.
     */
    public function testCandidatesUseThePlayerAndOneNearbyNpc(): void
    {
        $input = $this->request();
        $rows = GiveGoldToAction::candidates($input, self::OWNER);
        $this->assertSame([
            ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'dead' => false],
            ['rid' => '00013480', 'name' => 'Lydia', 'dead' => false],
        ], $rows);
        $this->assertNull(GiveGoldToAction::match('0001A694', $rows));
        $this->assertNull(GiveGoldToAction::match(GiveGoldToAction::GOLD_FORM, $rows));
        $this->assertNull(GiveGoldToAction::match('0000000E', $rows));
        $this->assertSame($rows[0], GiveGoldToAction::match('player', $rows));
        $this->assertSame($rows[0], GiveGoldToAction::match('Varek', $rows));
        $this->assertSame($rows[1], GiveGoldToAction::match('00013480', $rows));
        $this->assertNull(GiveGoldToAction::match('someone', $rows));
        $this->assertNull(GiveGoldToAction::match('', $rows));
    }

    /**
     * Two people with the same name cannot be chosen by that name. A repeated runtime id is left out.
     */
    public function testAmbiguousNamesAndRepeatedRidsAreRejected(): void
    {
        $input = $this->request();
        $input[GiveGoldToAction::RECIPIENTS][] = [
            'rid' => '00013481',
            'name' => 'Lydia',
            'distance' => 40,
            'player' => false,
        ];
        $rows = GiveGoldToAction::candidates($input, self::OWNER);
        $this->assertNull(GiveGoldToAction::match('Lydia', $rows));
        $this->assertSame('00013481', GiveGoldToAction::match('00013481', $rows)['rid'] ?? null);
        $input[GiveGoldToAction::RECIPIENTS][] = [
            'rid' => '00013480',
            'name' => 'Other Lydia',
            'distance' => 10,
            'player' => false,
        ];
        $this->assertNotContains('00013480', array_column(GiveGoldToAction::candidates($input, self::OWNER), 'rid'));
    }

    /**
     * Known positive gold is stock. Zero, unknown, and a model figure are not.
     */
    public function testStockIsTheFencedInventoryGold(): void
    {
        $this->assertSame(12, GiveGoldToAction::stock(['gold' => 12]));
        $this->assertNull(GiveGoldToAction::stock(['gold' => 0]));
        $this->assertNull(GiveGoldToAction::stock(['gold' => null]));
        $this->assertNull(GiveGoldToAction::stock(null));
        $this->assertSame(12, GiveGoldToAction::clamp(40, 12));
        $this->assertSame(5, GiveGoldToAction::clamp(5, 12));
        $this->assertNull(GiveGoldToAction::clamp(0, 12));
        $this->assertNull(GiveGoldToAction::clamp(2147483648, 12));
        $this->assertNull(GiveGoldToAction::amountIn(10.0));
        $this->assertNull(GiveGoldToAction::amountIn('010'));
        $this->assertNull(GiveGoldToAction::amountIn('12 gold'));
        $this->assertSame(12, GiveGoldToAction::amountIn('12'));
    }

    /**
     * Both resolution modes publish only recipient_rid and the clamped amount.
     */
    public function testBothModesPublishTheClampedRecipient(): void
    {
        $recipients = GiveGoldToAction::candidates($this->request(), self::OWNER);
        $offered = [GiveGoldToAction::ACTION => GiveGoldToAction::actions()[0]];
        $resolved = ActionResolver::fieldsFor(
            ['action' => GiveGoldToAction::ACTION, 'target' => 'Lydia', 'item' => '', 'amount' => 40],
            $offered,
            [],
            [],
            [],
            [],
            $recipients,
            12
        );
        $this->assertSame([
            'action' => GiveGoldToAction::ACTION,
            'action_target' => '00013480',
            'amount' => 12,
        ], $resolved);
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => GiveGoldToAction::ACTION, 'target' => 'Lydia', 'item' => 'Gold', 'amount' => 4],
            $offered,
            [],
            [],
            [],
            [],
            $recipients,
            12
        ));
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => GiveGoldToAction::ACTION, 'target' => '0000000F', 'item' => '', 'amount' => 4],
            $offered,
            [],
            [],
            [],
            [],
            $recipients,
            12
        ));
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => GiveGoldToAction::ACTION, 'target' => '', 'item' => '', 'amount' => 4],
            $offered,
            [],
            [],
            [],
            [],
            $recipients,
            12
        ));
        $reply = [
            'action' => GiveGoldToAction::ACTION,
            'action_target' => 'player',
            'amount' => '9',
        ];
        $this->assertFalse(GiveGoldToAction::hasRejectedArgument($reply));
        $this->assertTrue(GiveGoldToAction::hasRejectedArgument(['action_target' => 'player', 'amount' => 0]));
        $this->assertTrue(GiveGoldToAction::hasRejectedArgument(['action_target' => 'player', 'target' => 'Lydia', 'amount' => 4]));
        $selected = GiveGoldToAction::selection($reply, $recipients, 12);
        $this->assertSame(['recipient_rid' => RuntimeId::PLAYER, 'amount' => 9], $selected);
        $payload = DialogueActions::payload($this->request(), 'request-1', GiveGoldToAction::origin($this->request()), 7, GiveGoldToAction::ACTION, GiveGoldToAction::result($selected));
        $this->assertSame([
            'recipient_rid' => RuntimeId::PLAYER,
            'amount' => 9,
        ], $payload['result']['give_gold_to']);
        $this->assertSame(['recipient_rid', 'amount'], array_keys($payload['result']['give_gold_to']));
        $this->assertTrue(ActionReceipt::covers(['action' => GiveGoldToAction::ACTION, 'fields' => GiveGoldToAction::result($selected)]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => GiveGoldToAction::ACTION,
            'fields' => ['give_gold_to' => ['recipient_rid' => GiveGoldToAction::GOLD_FORM, 'amount' => 9]],
        ]));
    }

    /**
     * A direct player line can carry the offer. Rechat cannot.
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
            GiveGoldToAction::RECIPIENTS => [
                ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'player' => true, 'distance' => 25],
                ['rid' => self::OWNER, 'name' => 'Aela', 'player' => false, 'distance' => 0],
                ['rid' => '00013480', 'name' => 'Lydia', 'player' => false, 'distance' => 2048],
                ['rid' => '00013482', 'name' => 'Far', 'player' => false, 'distance' => 2048.1],
                ['rid' => '00013483', 'name' => 'No Distance', 'player' => false],
                ['rid' => '0000000F', 'name' => 'Gold', 'player' => false, 'distance' => 1],
            ],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'speaker_name' => 'Varek',
                'text' => 'Take this coin to Lydia.',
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
