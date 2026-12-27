<?php

/**
 * Tests forgiving a guard bounty: no model fields, a faction copied from the observation, and the same offer gate.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\ForgiveCrimeAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class ForgiveCrimeActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Sheathing stays on its own gate.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, forgiveCrime: false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, false, false, false, false, forgiveCrime: true);

        $this->assertNotContains(ForgiveCrimeAction::ACTION, array_column($without, 'name'));
        $this->assertContains(ForgiveCrimeAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(SheatheWeaponAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(ForgiveCrimeAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(ForgiveCrimeAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', ForgiveCrimeAction::actions()[0]);
        $this->assertSame('bounty', ActionRegistry::find(ForgiveCrimeAction::ACTION)?->resolution);
        $declaration = ActionRegistry::find(ForgiveCrimeAction::ACTION);
        $plain = ['action' => ForgiveCrimeAction::ACTION, 'message' => 'This once, I will let it go.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['mode' => 'bribe']
        )['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['amount' => 40]
        )['action']);
        $this->assertNull(ForgiveCrimeAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(ForgiveCrimeAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Forgive me.']]));
        $this->assertNull(ForgiveCrimeAction::origin(['type' => 'dialogue.director', 'dialogue' => ['text' => 'Forgive me.']]));
        $this->assertNull(ForgiveCrimeAction::origin(['type' => 'dialogue.companion_comment', 'dialogue' => ['text' => 'Forgive me.']]));
        $words = ForgiveCrimeAction::actions()[0]['summary'] . ' ' . ForgiveCrimeAction::actions()[0]['description'];
        $this->assertStringNotContainsString('00086EEE', $words);
        $this->assertStringNotContainsString('faction', strtolower($words));
        $this->assertStringContainsString('Leave the target blank', $words);

        $offered = [ForgiveCrimeAction::ACTION => ForgiveCrimeAction::actions()[0]];
        $this->assertSame(
            ['action' => ForgiveCrimeAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => ForgiveCrimeAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
        $this->assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(
                ['action' => ForgiveCrimeAction::ACTION, 'target' => 'Player', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
        $this->assertSame(
            ['action' => ForgiveCrimeAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => ForgiveCrimeAction::ACTION, 'target' => '', 'item' => '', 'amount' => 40],
                $offered,
                [],
                []
            )
        );
    }

    /**
     * The published faction keeps the wire plugin and the folded runtime id. A blank bounty does not.
     */
    public function testTheFactionComesFromTheObservation(): void
    {
        $rid = RuntimeId::tryParse('0x86eee');
        $decoded = new PluginFormId($rid, 'skyrim.esm', 'Skyrim.esm', '00086EEE', false);
        $faction = ForgiveCrimeAction::faction([
            'total' => 40,
            'faction_rid' => '0x86eee',
            'faction_plugin' => 'Skyrim.ESM',
        ], $decoded);

        $this->assertSame(['faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.ESM'], $faction);
        $this->assertNull(ForgiveCrimeAction::faction(['total' => 0, 'faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm'], $decoded));
        $this->assertNull(ForgiveCrimeAction::faction(['total' => null, 'faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm'], $decoded));
        $this->assertNull(ForgiveCrimeAction::faction(['total' => 40, 'faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm'], null));
        $other = new PluginFormId($rid, 'othermod.esp', 'OtherMod.esp', '00086EEE', false);
        $this->assertNull(ForgiveCrimeAction::faction(['total' => 40, 'faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm'], $other));

        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            ForgiveCrimeAction::ACTION,
            ForgiveCrimeAction::result($faction)
        );

        $this->assertSame(ForgiveCrimeAction::ACTION, $payload['result']['action']);
        $this->assertSame($faction, $payload['result']['forgive_crime']);
        $this->assertArrayNotHasKey('total', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']);
        $this->assertArrayNotHasKey('mode', $payload['result']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertTrue(ActionReceipt::covers([
            'action' => ForgiveCrimeAction::ACTION,
            'fields' => ForgiveCrimeAction::result($faction),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ForgiveCrimeAction::ACTION,
            'fields' => [ForgiveCrimeAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ForgiveCrimeAction::ACTION,
            'fields' => ForgiveCrimeAction::result($faction) + ['closing_message_id' => 9],
        ]));
    }

    /**
     * Rechat, Director, a background comment, and a different chain or load do not keep the offer.
     */
    public function testTheOfferStaysOnTheSameDirectLoad(): void
    {
        $origin = [
            'owner_rid' => self::OWNER,
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'playthrough_id' => self::PLAYTHROUGH,
        ];
        $observation = ['owner_rid' => self::OWNER, 'total' => 40];
        $input = [
            'type' => 'dialogue.request',
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'playthrough_id' => self::PLAYTHROUGH,
        ];

        $this->assertTrue(ForgiveCrimeAction::sameTurn($origin, $observation, $input, self::PLAYTHROUGH));
        // The player's line that opens a Rechat is still this line; a continuation is not.
        $this->assertTrue(ForgiveCrimeAction::sameTurn($origin, $observation, $input + ['rechat_mode' => 'tight'], self::PLAYTHROUGH));
        $this->assertFalse(ForgiveCrimeAction::sameTurn($origin, $observation, $input + ['rechat_child_mode' => 'tight'], self::PLAYTHROUGH));
        $this->assertFalse(ForgiveCrimeAction::sameTurn($origin, $observation, ['type' => 'dialogue.director'] + $input, self::PLAYTHROUGH));
        $this->assertFalse(ForgiveCrimeAction::sameTurn($origin, $observation, ['type' => 'dialogue.companion_comment'] + $input, self::PLAYTHROUGH));
        $this->assertFalse(ForgiveCrimeAction::sameTurn($origin, ['owner_rid' => 'FF000001'], $input, self::PLAYTHROUGH));
        $this->assertFalse(ForgiveCrimeAction::sameTurn($origin, $observation, $input, '99999999-9999-4999-8999-999999999999'));
        $this->assertFalse(ForgiveCrimeAction::sameTurn(
            $origin,
            $observation,
            ['session_id' => '44444444-4444-4444-8444-444444444444'] + $input,
            self::PLAYTHROUGH
        ));
    }
}
