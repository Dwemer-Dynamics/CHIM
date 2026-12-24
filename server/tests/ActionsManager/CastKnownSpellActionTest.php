<?php

/**
 * Tests cast_known_spell: the captured offer, exact forms, and the two-step pair limit.
 *
 * Director and Rechat stay outside this slice. The prompt stays off without the executor flag.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\CastKnownSpellAction;
use Chim\Managers\ActionsManager\CastSpellOffer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class CastKnownSpellActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const OWNER = '0001A694';
    private const LYDIA = '000A2C94';

    /**
     * The action is a direct npc row. The client flag is cast_spell, not the action name.
     */
    public function testRegistrationStaysOffDirectorAndReceipts(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true);
        $with = ActionRegistry::builtinRows(true, false, false, false, false, castKnownSpell: true);

        $this->assertNotContains(CastKnownSpellAction::ACTION, array_column($without, 'name'));
        $this->assertContains(CastKnownSpellAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(CastKnownSpellAction::ACTION, array_column(ActionRegistry::directorRows(true, [], true), 'name'));
        $this->assertSame(CastKnownSpellAction::ACTION, ActionRegistry::find(CastKnownSpellAction::ACTION)?->resolution);
        $this->assertSame(['npc'], ActionRegistry::find(CastKnownSpellAction::ACTION)?->scopes);
        $this->assertSame('cast_spell', CastKnownSpellAction::CAPABILITY);
        $this->assertContains(CastKnownSpellAction::ACTION, ActionReceipt::actions());
        $this->assertFalse(CastKnownSpellAction::mayAdvertise(null, true));
        $this->assertFalse(CastKnownSpellAction::mayAdvertise(1, false));
        $this->assertFalse(CastKnownSpellAction::mayAdvertise(true, true));
        $this->assertTrue(CastKnownSpellAction::mayAdvertise(1, true));
    }

    /**
     * A receipt repeats the published selection. Applied needs the witness for that target.
     */
    public function testReceiptIdentityMatchesThePublishedSelection(): void
    {
        $self = ['spell_rid' => '00043324', 'target_kind' => 'self'];
        $actor = ['spell_rid' => '00012fd6', 'target_kind' => 'actor', 'target_rid' => self::LYDIA];
        $place = ['spell_rid' => '0001C789', 'target_kind' => 'location', 'anchor_kind' => 'self'];

        $this->assertSame($self, CastKnownSpellAction::published($self));
        $this->assertSame(
            ['spell_rid' => '00012FD6', 'target_kind' => 'actor', 'target_rid' => self::LYDIA],
            CastKnownSpellAction::reportSelection($actor)
        );
        $this->assertTrue(CastKnownSpellAction::sameSelection($self, ['target_kind' => 'self', 'spell_rid' => '00043324']));
        $this->assertNull(CastKnownSpellAction::published($self + ['hostile' => false]));
        $this->assertNull(CastKnownSpellAction::reportSelection($self + ['target_rid' => self::LYDIA]));
        $this->assertNull(CastKnownSpellAction::reportSelection(['spell_rid' => '0x00043324', 'target_kind' => 'self']));
        $this->assertTrue(CastKnownSpellAction::acceptsReport($self, 'applied', 'cast_witnessed'));
        $this->assertTrue(CastKnownSpellAction::acceptsReport(
            ['spell_rid' => '00012FD6', 'target_kind' => 'actor', 'target_rid' => self::LYDIA],
            'applied',
            'effect_witnessed'
        ));
        $this->assertFalse(CastKnownSpellAction::acceptsReport($self, 'applied', 'effect_witnessed'));
        $this->assertFalse(CastKnownSpellAction::acceptsReport($place, 'applied', 'cast_witnessed'));
        $this->assertTrue(CastKnownSpellAction::acceptsReport($place, 'unknown', 'dispatch_confirmed'));
        $this->assertFalse(CastKnownSpellAction::acceptsReport($self, 'cancelled', 'dispatch_not_run'));
        $this->assertTrue(CastKnownSpellAction::acceptsReport($self, 'cancelled', 'superseded'));
        $this->assertTrue(CastKnownSpellAction::acceptsReport($place, 'expired', 'lifetime'));
        $this->assertTrue(CastKnownSpellAction::acceptsReport($self, 'failed', 'dispatch_not_run'));
        $this->assertFalse(CastKnownSpellAction::acceptsReport($self, 'expired', 'dispatch_confirmed'));
        $this->assertFalse(CastKnownSpellAction::acceptsReport($self, 'unknown', 'lifetime'));
        $this->assertFalse(CastKnownSpellAction::acceptsReport($self, 'failed', 'superseded'));
        $this->assertNull(CastKnownSpellAction::publication([]));
        $this->assertNull(CastKnownSpellAction::publication([
            CastKnownSpellAction::RESULT_FIELD => ['spell_rid' => '00043324'],
        ]));
        $this->assertNull(CastKnownSpellAction::publication([
            CastKnownSpellAction::RESULT_FIELD => $self,
            'other' => true,
        ]));
        $this->assertSame(
            ['action' => CastKnownSpellAction::ACTION, 'fields' => [CastKnownSpellAction::RESULT_FIELD => $self]],
            CastKnownSpellAction::publication([CastKnownSpellAction::RESULT_FIELD => $self])
        );
        $this->assertTrue(ActionReceipt::covers(['action' => CastKnownSpellAction::ACTION, 'fields' => [
            CastKnownSpellAction::RESULT_FIELD => $place,
        ]]));
        $this->assertFalse(ActionReceipt::covers(['action' => CastKnownSpellAction::ACTION, 'fields' => [
            CastKnownSpellAction::RESULT_FIELD => $self,
            'other' => true,
        ]]));
    }

    /**
     * The server actor must be the line's listener. An exact spell form then one exact name.
     */
    public function testCaptureAndSelectionUseTheServerActor(): void
    {
        $input = $this->request();
        $frozen = CastKnownSpellAction::capture($input, self::OWNER);
        $this->assertIsArray($frozen);
        $turn = CastKnownSpellAction::turn($input, self::OWNER);
        $this->assertIsArray($turn);
        $this->assertNull(CastKnownSpellAction::capture($input, self::LYDIA));
        $this->assertNull(CastKnownSpellAction::selection(
            [CastKnownSpellAction::ITEM_FIELD => 'Oakflesh'],
            $frozen,
            $turn,
            false
        ));
        $this->assertSame(
            ['spell_rid' => '00043324', 'target_kind' => 'self'],
            CastKnownSpellAction::selection([CastKnownSpellAction::ITEM_FIELD => '0x00043324'], $frozen, $turn, true)
        );
        $this->assertSame(
            ['spell_rid' => '00012FD6', 'target_kind' => 'actor', 'target_rid' => self::LYDIA],
            CastKnownSpellAction::selection([
                CastKnownSpellAction::ITEM_FIELD => 'Firebolt',
                CastKnownSpellAction::TARGET_FIELD => 'Lydia [RefID: ' . self::LYDIA . ']',
            ], $frozen, $turn, true)
        );
        $this->assertNull(CastKnownSpellAction::selection(
            [CastKnownSpellAction::ITEM_FIELD => 'Frost'],
            $frozen,
            $turn,
            true
        ));
        $this->assertNull(CastKnownSpellAction::selection(
            [CastKnownSpellAction::ITEM_FIELD => 'Oakflesh', CastKnownSpellAction::TARGET_FIELD => 'Lydia'],
            $frozen,
            $turn,
            true
        ));
        $this->assertSame(
            ['spell_rid' => '0001C789', 'target_kind' => 'location', 'anchor_kind' => 'self'],
            CastKnownSpellAction::selection([
                'item' => 'Fireball',
                'target' => 'self',
            ], $frozen, $turn, true)
        );
        $this->assertSame(
            ['spell_rid' => '00012FD6', 'target_kind' => 'actor', 'target_rid' => RuntimeId::PLAYER],
            CastKnownSpellAction::selection([
                CastKnownSpellAction::ITEM_FIELD => 'Firebolt',
                CastKnownSpellAction::TARGET_FIELD => 'player',
            ], $frozen, $turn, true)
        );
        $this->assertNull(CastKnownSpellAction::selection([
            CastKnownSpellAction::ITEM_FIELD => 'Firebolt',
            CastKnownSpellAction::TARGET_FIELD => 'me',
        ], $frozen, $turn, true));
    }

    /**
     * Two-step offers only a pair the line names. A shared spell name offers nothing.
     */
    public function testTwoStepRefusesAnAmbiguousOrUnnamedSpell(): void
    {
        $input = $this->request();
        $frozen = CastKnownSpellAction::capture($input, self::OWNER);
        $turn = CastKnownSpellAction::turn($input, self::OWNER);
        $this->assertIsArray($frozen);
        $this->assertIsArray($turn);
        $this->assertSame([
            ['action' => CastKnownSpellAction::ACTION, 'target' => '', 'item' => '00043324', 'amount' => 0],
        ], CastKnownSpellAction::expandedAnswers($frozen, 'Cast Oakflesh.', $turn));
        $this->assertSame([
            ['action' => CastKnownSpellAction::ACTION, 'target' => self::LYDIA, 'item' => '00012FD6', 'amount' => 0],
        ], CastKnownSpellAction::expandedAnswers($frozen, 'Cast Firebolt on Lydia.', $turn));
        $this->assertSame([], CastKnownSpellAction::expandedAnswers($frozen, 'Cast Frost.', $turn));
        $this->assertSame([], CastKnownSpellAction::expandedAnswers($frozen, 'Cast something.', $turn));
        $this->assertSame([
            ['action' => CastKnownSpellAction::ACTION, 'target' => RuntimeId::PLAYER, 'item' => '00012FD6', 'amount' => 0],
        ], CastKnownSpellAction::expandedAnswers($frozen, 'Cast Firebolt on me.', $turn));
        $this->assertSame([
            ['action' => CastKnownSpellAction::ACTION, 'target' => RuntimeId::PLAYER, 'item' => '00012FD6', 'amount' => 0],
        ], CastKnownSpellAction::expandedAnswers($frozen, 'Cast Firebolt at the player.', $turn));
        $this->assertSame([
            ['action' => CastKnownSpellAction::ACTION, 'target' => '', 'item' => '00043324', 'amount' => 0],
        ], CastKnownSpellAction::expandedAnswers($frozen, 'Can you cast Oakflesh for me?', $turn));
        $this->assertSame([
            ['action' => CastKnownSpellAction::ACTION, 'target' => self::LYDIA, 'item' => '00012FD6', 'amount' => 0],
        ], CastKnownSpellAction::expandedAnswers($frozen, 'Tell me to cast Firebolt on Lydia.', $turn));
        $this->assertStringNotContainsString(self::LYDIA, CastKnownSpellAction::providerChoices($frozen));
        $this->assertStringContainsString('Oakflesh', CastKnownSpellAction::providerChoices($frozen));
        $this->assertStringNotContainsString('Frost', CastKnownSpellAction::providerChoices($frozen));
    }

    /**
     * A direct line the server can bind, with one captured offer.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'gamets' => 10,
            'gametm' => 10,
            'chain_id' => self::CHAIN,
            'location' => ['cell_rid' => '000165A4'],
            'actors' => ['present' => [['rid' => self::OWNER, 'name' => 'Aela', 'distance' => 0]]],
            CastKnownSpellAction::CAPABILITY => 1,
            CastSpellOffer::FIELD => [
                'chain_id' => self::CHAIN,
                'complete' => true,
                'gametm' => 10,
                'gamets' => 10,
                'owner_rid' => self::OWNER,
                'playthrough_id' => self::PLAYTHROUGH,
                'session_id' => self::SESSION,
                'spells' => [
                    ['casting' => 'fire_and_forget', 'delivery' => 'self', 'hostile' => false, 'name' => 'Oakflesh', 'rid' => '00043324'],
                    ['casting' => 'fire_and_forget', 'delivery' => 'target_actor', 'hostile' => true, 'name' => 'Firebolt', 'rid' => '00012FD6'],
                    ['casting' => 'fire_and_forget', 'delivery' => 'target_location', 'hostile' => true, 'name' => 'Fireball', 'rid' => '0001C789'],
                    ['casting' => 'fire_and_forget', 'delivery' => 'self', 'hostile' => false, 'name' => 'Frost', 'rid' => '000AAAA1'],
                    ['casting' => 'fire_and_forget', 'delivery' => 'self', 'hostile' => false, 'name' => 'Frost', 'rid' => '000AAAA2'],
                ],
                'targets' => [
                    ['distance' => 40, 'name' => 'Varek', 'player' => true, 'rid' => RuntimeId::PLAYER],
                    ['distance' => 80, 'name' => 'Lydia', 'player' => false, 'rid' => self::LYDIA],
                ],
            ],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'speaker_name' => 'Varek',
                'text' => 'Cast Oakflesh.',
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
