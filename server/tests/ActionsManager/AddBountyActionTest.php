<?php

/**
 * Tests adding one guard bounty: exact crime, custom gold, and the observation's jurisdiction.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Drivers\Llm\Response\ActionResolutionParser;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\ForgiveCrimeAction;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class AddBountyActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';

    /**
     * The action is listed on its own gate. Forgiveness and Director stay separate.
     */
    public function testTheActionIsGatedApartFromForgiveness(): void
    {
        $without = ActionRegistry::builtinRows(true, false, false, false, false, [], false, false, false, false, false, false, false, [], true, false, false, false);
        $with = ActionRegistry::builtinRows(true, false, false, false, false, [], false, false, false, false, false, false, false, [], false, false, false, true);

        $this->assertSame([ForgiveCrimeAction::ACTION], array_column($without, 'name'));
        $this->assertSame([AddBountyAction::ACTION], array_column($with, 'name'));
        $this->assertNotContains(AddBountyAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertSame('add_bounty', ActionRegistry::find(AddBountyAction::ACTION)?->resolution);
        $this->assertSame(['action_target', 'action_item'], ActionRegistry::find(AddBountyAction::ACTION)?->replyFields());
        $this->assertNotNull(ActionMetadata::definition(ActionMetadata::OWNER, AddBountyAction::ACTION));
        $this->assertNull(AddBountyAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'You saw that.']]));
    }

    /**
     * Fixed crimes keep the donor prices. An unknown word does not become a bounty.
     */
    public function testFixedCrimesAndRejectedTypes(): void
    {
        $this->assertSame(
            ['crime_type' => 'assault', 'amount' => 40, 'violent' => true],
            AddBountyAction::policy('Assault', null)
        );
        $this->assertSame(
            ['crime_type' => 'murder', 'amount' => 1000, 'violent' => true],
            AddBountyAction::policy('murder', '')
        );
        $this->assertSame(
            ['crime_type' => 'theft', 'amount' => 100, 'violent' => false],
            AddBountyAction::policy('theft', null)
        );
        $this->assertSame(
            ['crime_type' => 'pickpocketing', 'amount' => 25, 'violent' => false],
            AddBountyAction::policy('Pickpocketing', null)
        );
        $this->assertSame(
            ['crime_type' => 'trespassing', 'amount' => 5, 'violent' => false],
            AddBountyAction::policy('trespassing', null)
        );
        $this->assertSame(
            ['crime_type' => 'jailbreak', 'amount' => 100, 'violent' => false],
            AddBountyAction::policy('jailbreak', null)
        );
        $this->assertNull(AddBountyAction::policy('', null));
        $this->assertNull(AddBountyAction::policy('arson', null));
        $this->assertNull(AddBountyAction::policy('assaulting', null));
        $this->assertNull(AddBountyAction::policy('custom@40', null));
        $this->assertNull(AddBountyAction::policy('assault', '40'));
    }

    /**
     * Custom gold is a canonical int32. Partial numbers are refused; nonpositive canonical values use 40.
     */
    public function testCustomAmounts(): void
    {
        $this->assertSame(
            ['crime_type' => 'custom', 'amount' => 40, 'violent' => false],
            AddBountyAction::policy('custom', null)
        );
        $this->assertSame(40, AddBountyAction::customAmount(''));
        $this->assertSame(40, AddBountyAction::customAmount('0'));
        $this->assertSame(40, AddBountyAction::customAmount(-3));
        $this->assertSame(41, AddBountyAction::customAmount('41'));
        $this->assertSame(41, AddBountyAction::customAmount(41));
        $this->assertNull(AddBountyAction::customAmount('40gold'));
        $this->assertNull(AddBountyAction::customAmount('40.0'));
        $this->assertNull(AddBountyAction::customAmount('040'));
        $this->assertNull(AddBountyAction::customAmount('+40'));
        $this->assertNull(AddBountyAction::customAmount('4e1'));
        $this->assertNull(AddBountyAction::customAmount(40.0));
        $this->assertNull(AddBountyAction::customAmount('2147483648'));
        $this->assertNull(AddBountyAction::policy('custom', '40gold'));
    }

    /**
     * The shared reply schemas stay strings. The selection and the published object are typed.
     */
    public function testSchemasAndPublishedObject(): void
    {
        $single = (new DialogueResponseParser())->getFieldDefinitions();
        $resolved = (new ActionResolutionParser(['add_bounty']))->getFieldDefinitions();
        $this->assertSame('string', $single['action_target']->type);
        $this->assertSame('string', $single['action_item']->type);
        $this->assertSame('string', $resolved['target']->type);
        $this->assertSame('string', $resolved['item']->type);
        $this->assertSame('integer', $resolved['amount']->type);

        $rid = RuntimeId::tryParse('0x86eee');
        $decoded = new PluginFormId($rid, 'skyrim.esm', 'Skyrim.esm', '00086EEE', false);
        $faction = AddBountyAction::faction([
            'total' => 0,
            'faction_rid' => '0x86eee',
            'faction_plugin' => 'Skyrim.ESM',
        ], $decoded);
        $this->assertSame(['faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.ESM'], $faction);
        $this->assertNull(AddBountyAction::faction(['total' => null, 'faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm'], $decoded));

        $policy = AddBountyAction::policy('assault', null);
        $result = AddBountyAction::result($faction, $policy, 0);
        $this->assertSame([
            'faction_rid' => '00086EEE',
            'faction_plugin' => 'Skyrim.ESM',
            'crime_type' => 'assault',
            'amount' => 40,
            'violent' => true,
        ], $result['add_bounty']);
        $this->assertNull(AddBountyAction::result($faction, $policy, AddBountyAction::INT32_MAX));
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => 'FF000D62'],
            42,
            AddBountyAction::ACTION,
            $result
        );
        $this->assertSame('npc_action', $payload['result']['kind']);
        $this->assertSame('FF000D62', $payload['result']['owner_rid']);
        $this->assertSame(42, $payload['result']['character_id']);
        $this->assertSame(self::CHAIN, $payload['chain_id']);
        $this->assertSame(self::SESSION, $payload['session_id']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']);
        $this->assertTrue(ActionReceipt::covers(['action' => AddBountyAction::ACTION, 'fields' => $result]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => AddBountyAction::ACTION,
            'fields' => ['add_bounty' => ['faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm', 'crime_type' => 'arson', 'amount' => 40, 'violent' => false]],
        ]));
    }

    /**
     * Single-step raw fields and the two-step resolver use target and item, and reject the amount field.
     */
    public function testRawSelectionAndResolver(): void
    {
        $typed = AddBountyAction::typedReply([
            'action_target' => 'Assault',
            'target' => 'assault',
            'action_item' => '',
            'amount' => 0,
        ]);
        $this->assertSame('assault', $typed['action_target']);
        $this->assertSame('', $typed['action_item']);
        $this->assertNull(AddBountyAction::typedReply(['action_target' => 'assault', 'target' => 'theft']));
        $this->assertNull(AddBountyAction::typedReply(['action_target' => 'custom', 'action_item' => '40gold']));
        $this->assertNull(AddBountyAction::typedReply(['action_target' => 'assault', 'amount' => 40]));
        $this->assertNull(AddBountyAction::typedReply(['crime_type' => 'assault']));
        $this->assertNull(AddBountyAction::typedReply(['action_target' => 'assault', 'violent' => false]));
        $this->assertSame(40, AddBountyAction::typedReply(['target' => 'custom', 'item' => ''])['amount']);

        $offered = [AddBountyAction::ACTION => AddBountyAction::actions()[0]];
        $this->assertSame(
            ['action' => 'add_bounty', 'action_target' => 'theft', 'action_item' => ''],
            ActionResolver::fieldsFor(['action' => 'add_bounty', 'target' => 'Theft', 'item' => '', 'amount' => 0], $offered, [], [])
        );
        $this->assertSame(
            ['action' => 'add_bounty', 'action_target' => 'custom', 'action_item' => '12'],
            ActionResolver::fieldsFor(['action' => 'add_bounty', 'target' => 'custom', 'item' => '12', 'amount' => 0], $offered, [], [])
        );
        $this->assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(['action' => 'add_bounty', 'target' => 'custom', 'item' => '12', 'amount' => 12], $offered, [], [])
        );
        $this->assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(['action' => 'add_bounty', 'target' => 'bribe', 'item' => '', 'amount' => 0], $offered, [], [])
        );

        $model = ['action' => 'add_bounty', 'action_target' => 'theft', 'action_item' => ''];
        $this->assertSame('add_bounty', AddBountyAction::suppressReply($model, $model, true)['action']);
        $changed = array_replace($model, ['action_item' => '1']);
        $this->assertSame('', AddBountyAction::suppressReply($changed, $model, true)['action']);
    }
}
