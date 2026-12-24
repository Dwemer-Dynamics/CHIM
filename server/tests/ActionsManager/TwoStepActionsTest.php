<?php

/**
 * Tests two-step action resolution: the first call's action list and intent, and the second call's checked answer.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Response\ActionResolutionParser;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ActionsManager;
use Chim\Managers\ActionsManager\CombatAction;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\InspectAction;
use PHPUnit\Framework\TestCase;

final class TwoStepActionsTest extends TestCase
{
    private const NPC = '0001A694';

    /**
     * Talk-like intents mean no action; any other intent is kept, trimmed.
     */
    public function testTalkIntentsMeanNoAction(): void
    {
        foreach (['', 'Talk', ' talk. ', 'None', 'no action', null, 5] as $intent) {
            $this->assertSame('', DialogueActions::intentOf($intent));
        }
        $this->assertSame('Follow Varek', DialogueActions::intentOf("  Follow \n Varek "));
    }

    /**
     * The first call lists summaries, except the book controls, which it still writes by name.
     */
    public function testFirstCallListsSummariesAndKeepsBookControls(): void
    {
        $actions = [...(new ActionsManager())->actionsFor(7), ...CompanionOrders::actions(), ...ConfirmedTrading::actions(), ...InspectAction::actions()];
        $listed = DialogueActions::summarized($actions);

        $byName = array_column($listed, 'description', 'name');
        $this->assertSame($actions[0]['description'], $byName['read_book']);
        $this->assertSame('Go with the player now.', $byName['follow_player']);
        $this->assertSame('Sell the player one item you carry, for a price.', $byName['offer_sale']);
        $this->assertArrayNotHasKey('arguments', $listed[array_search('offer_sale', array_column($listed, 'name'), true)]);
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'offer_sale', 'inspect'],
            array_column(DialogueActions::resolvable($actions), 'name')
        );
    }

    /**
     * Family lines fold two or more offered members into one line at the first member's place; a lone member keeps its row.
     */
    public function testFamilyRowsFoldOnlyFamiliesWithTwoOfferedMembers(): void
    {
        $listed = DialogueActions::summarized([...(new ActionsManager())->actionsFor(7), ...CompanionOrders::actions(), ...InspectAction::actions(),
            ['name' => 'ShareRumor', 'description' => 'Share a rumor.']]);

        $this->assertSame([
            $listed[0],
            ['name' => 'order', 'description' => 'Follow the player, wait here or go back to your own business.'],
            ['name' => 'inspect', 'description' => $listed[4]['description']],
            ['name' => 'ShareRumor', 'description' => 'Share a rumor.'],
        ], DialogueActions::familyRows($listed));
    }

    /**
     * A plugin action without a summary shows the first sentence of its description.
     */
    public function testSummaryFallsBackToFirstSentence(): void
    {
        $this->assertSame('Share a rumor.', DialogueActions::summaryOf(['name' => 'ShareRumor', 'description' => 'Share a rumor. Only one you know.']));
        $this->assertSame('No period', DialogueActions::summaryOf(['description' => 'No period']));
    }

    /**
     * In free-action mode the reply keeps action as free text and drops the single-call argument fields.
     */
    public function testFreeActionReplyHasNoArgumentFields(): void
    {
        $fields = (new DialogueResponseParser(['action_item' => 'Book title.'], freeAction: 'What you do.'))->getFieldDefinitions();

        $this->assertArrayHasKey('action', $fields);
        $this->assertNull($fields['action']->allowedValues);
        $this->assertSame('What you do.', $fields['action']->description);
        $this->assertArrayNotHasKey('action_target', $fields);
        $this->assertArrayNotHasKey('mode', $fields);
        $this->assertArrayHasKey('action_item', $fields);
        $names = array_keys($fields);
        $this->assertLessThan(array_search('message', $names, true), array_search('action', $names, true));
    }

    /**
     * The second call's schema is strict and only allows the offered actions and "none".
     */
    public function testResolutionSchemaIsStrict(): void
    {
        $schema = (new ActionResolutionParser(['follow_player', 'inspect']))->getJsonSchema();

        $this->assertTrue($schema['strict']);
        $this->assertSame(['action', 'target', 'item', 'amount'], $schema['schema']['required']);
        $this->assertSame(['follow_player', 'inspect', 'none'], $schema['schema']['properties']['action']['enum']);
        $this->assertSame('integer', $schema['schema']['properties']['amount']['type']);
    }

    /**
     * A reply that leaves out the unused arguments still parses: models without schema support often do.
     */
    public function testResolutionAcceptsMissingArguments(): void
    {
        $parser = new ActionResolutionParser(['inspect']);
        $parser->feed('{"action": "inspect", "target": "Sabre Cat"}');

        $this->assertSame(['action' => 'inspect', 'target' => 'Sabre Cat'], $parser->finish());
    }

    /** A nested attack target must pass the same frozen offer checks as a flat one. */
    public function testNestedAttackTargetUsesOfferedActor(): void
    {
        $bandit = ['name' => 'Bandit', 'rid' => self::NPC];
        $parser = new ActionResolutionParser(['attack']);
        $parser->feed('{"action":"attack","arguments":{"target":"Bandit"}}');
        $answer = $parser->finish();
        $this->assertSame(['action' => 'attack', 'target' => 'Bandit'], $answer);

        $offers = ['attack' => ['name' => 'attack', CombatAction::OFFER_KEY => [$bandit]]];
        $this->assertSame(
            ['action' => 'attack', 'action_target' => self::NPC],
            ActionResolver::fieldsFor($answer, $offers, [], [])
        );
        $offers['attack'][CombatAction::OFFER_KEY][] = ['name' => 'Bandit', 'rid' => '000000AB'];
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor($answer, $offers, [], []));
        $offers['attack'][CombatAction::OFFER_KEY] = [];
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor($answer, $offers, [], []));
    }

    /** Duplicate keys must not select the last actor, even across stream chunks. */
    public function testAttackRejectsDuplicateNestedTargets(): void
    {
        $parser = new ActionResolutionParser(['attack']);
        $parser->feed('{"arguments":{"target":"Guard"');
        $this->expectException(ResponseParseException::class);
        $parser->feed(',"target":"Bandit"},"action":"attack"}');
        $parser->finish();
    }

    /** Reject competing targets instead of picking one to attack. */
    public function testAttackRejectsConflictingTargets(): void
    {
        $parser = new ActionResolutionParser(['attack']);
        $this->expectException(ResponseParseException::class);
        $parser->feed('{"action":"attack","target":"Guard","arguments":{"target":"Bandit"}}');
        $parser->finish();
    }

    /**
     * A companion order maps to its name and nothing else.
     */
    public function testOrderResolves(): void
    {
        $this->assertSame(['action' => 'follow_player'], ActionResolver::fieldsFor(
            ['action' => 'follow_player', 'target' => 'Varek', 'item' => '', 'amount' => 0],
            $this->byName(),
            $this->input(),
            InspectAction::candidates($this->input(), self::NPC)
        ));
    }

    /**
     * A sale fills trade_item and trade_gold as the single-call path would.
     */
    public function testSaleFillsTradeFields(): void
    {
        $this->assertSame(
            ['action' => 'offer_sale', 'trade_item' => 'Red Apple', 'trade_gold' => '5'],
            ActionResolver::fieldsFor(
                ['action' => 'offer_sale', 'target' => '', 'item' => 'Red Apple', 'amount' => 5],
                $this->byName(),
                $this->input(),
                []
            )
        );
    }

    /**
     * An inspection names a listed actor, also by a loose name, and carries its runtime ID.
     */
    public function testInspectionMatchesAListedActor(): void
    {
        $fields = ActionResolver::fieldsFor(
            ['action' => 'inspect', 'target' => 'the wolf', 'item' => '', 'amount' => 0],
            $this->byName(),
            $this->input(),
            InspectAction::candidates($this->input(), self::NPC)
        );

        $this->assertSame('inspect', $fields['action']);
        $this->assertSame('FF000123', $fields['action_target']);
        $this->assertSame(['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true], $fields[InspectAction::RESULT_FIELD]);
    }

    /**
     * Single-step inspect keeps one captured actor and rejects anything else.
     */
    public function testSingleStepInspectUsesTheCapturedTarget(): void
    {
        $targets = InspectAction::candidates($this->input(), self::NPC);
        $wolf = ['action' => 'inspect', 'action_target' => 'the wolf', 'mode' => '', 'action_item' => '', 'amount' => 0];

        $this->assertSame(
            ['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true],
            InspectAction::singleStepTarget($wolf, $targets)
        );
        $this->assertSame(
            ['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true],
            InspectAction::singleStepTarget(['action' => 'inspect', 'action_target' => 'ff000123'], $targets)
        );
        $this->assertNull(InspectAction::singleStepTarget(['action' => 'inspect', 'action_target' => 'Ulfric'], $targets));
        $this->assertNull(InspectAction::singleStepTarget(array_replace($wolf, ['action_item' => 'Sword']), $targets));
        $this->assertNull(InspectAction::singleStepTarget(array_replace($wolf, ['mode' => 'near']), $targets));
        $this->assertNull(InspectAction::singleStepTarget(array_replace($wolf, ['amount' => 1]), $targets));
        $this->assertNull(InspectAction::singleStepTarget($wolf + ['target' => 'Lodunn'], $targets));
        $this->assertNull(InspectAction::singleStepTarget(['action' => 'inspect', 'action_target' => ''], $targets));
    }

    public function testInspectionRequiresAnUnambiguousNameOrAnExactRuntimeId(): void
    {
        $first = ['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true];
        $second = ['rid' => 'FF000124', 'name' => 'Wolf', 'dead' => false];

        $this->assertNull(InspectAction::match('Wolf', [$first, $second]));
        $this->assertNull(InspectAction::match('the wolf', [$first, $second]));
        $this->assertSame($second, InspectAction::match('ff000124', [$first, $second]));
    }

    /**
     * An unknown target, an unoffered action, "none" or a failed call all mean no action.
     */
    public function testInvalidAnswersMeanNoAction(): void
    {
        $candidates = InspectAction::candidates($this->input(), self::NPC);
        foreach ([
            ['action' => 'inspect', 'target' => 'Ulfric', 'item' => '', 'amount' => 0],
            ['action' => 'offer_sale', 'target' => '', 'item' => 'Red Apple', 'amount' => 0],
            ['action' => 'attack', 'target' => 'Wolf', 'item' => '', 'amount' => 0],
            ['action' => 'none', 'target' => '', 'item' => '', 'amount' => 0],
        ] as $answer) {
            $this->assertSame(['action' => ''], ActionResolver::fieldsFor($answer, $this->byName(), $this->input(), $candidates));
        }
        $this->assertSame(['action' => ''], (new ActionResolver(null))->resolve($this->actions(), 'Do it', $this->input(), [], self::NPC));
        $this->assertSame(['action' => ''], (new ActionResolver(null))->resolve($this->actions(), '', $this->input(), [], self::NPC));
    }

    /**
     * A plugin action gets action_target and action_item.
     */
    public function testPluginActionGetsTargetAndItem(): void
    {
        $fields = ActionResolver::fieldsFor(
            ['action' => 'ShareRumor', 'target' => 'Lydia', 'item' => 'dragons', 'amount' => 0],
            ['ShareRumor' => ['name' => 'ShareRumor', 'description' => 'Share a rumor.']],
            $this->input(),
            []
        );

        $this->assertSame(['action' => 'ShareRumor', 'action_target' => 'Lydia', 'action_item' => 'dragons'], $fields);
    }

    /**
     * The NPC itself is never a candidate; the player, the present NPCs and the nearby actors are.
     */
    public function testInspectCandidates(): void
    {
        $candidates = InspectAction::candidates($this->input(), self::NPC);

        $this->assertSame(['00000014', '0001A695', 'FF000123'], array_column($candidates, 'rid'));
        $this->assertNull(InspectAction::match('Varek', [
            ['rid' => '1', 'name' => 'varek', 'dead' => false],
            ['rid' => '2', 'name' => 'Varek!', 'dead' => false],
        ]));
    }

    /**
     * A dialogue.action payload carries the line, the NPC and the resolved fields.
     */
    public function testPayload(): void
    {
        $payload = DialogueActions::payload(
            ['session_id' => 's', 'gamets' => 1, 'gametm' => 2],
            'req',
            ['chain_id' => 'c', 'owner_rid' => self::NPC],
            7,
            'inspect',
            InspectAction::result(['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true])
        );

        $this->assertSame('dialogue.action', $payload['type']);
        $this->assertSame('c', $payload['chain_id']);
        $this->assertSame(['kind' => 'npc_action', 'action' => 'inspect', 'owner_rid' => self::NPC, 'character_id' => 7,
            'inspect' => ['target_rid' => 'FF000123', 'target_name' => 'Wolf']], $payload['result']);
    }

    /**
     * An empty offer_sale store keeps the built-in row, the field text and the price ceiling.
     * A stored cap, summary and description replace those, and a price above the cap is dropped.
     * An override that is not an object, or whose enabled flag or cap is not valid, does not turn the sale back on.
     */
    public function testOfferSalePolicyChangesTheOfferedRowAndTheAcceptedPrice(): void
    {
        $builtin = ConfirmedTrading::actions()[0];
        $empty = ConfirmedTrading::policyFor([], false);
        $this->assertNotNull($empty);
        $this->assertTrue($empty['enabled']);
        $this->assertSame(ConfirmedTrading::MAX_PRICE, $empty['max_price']);
        $this->assertSame($builtin['summary'], $empty['summary']);
        $this->assertSame($builtin['description'], $empty['description']);
        $this->assertSame($builtin, ConfirmedTrading::withPolicy($builtin, $empty));
        $this->assertSame(ConfirmedTrading::fields(), ConfirmedTrading::fieldsForPolicy($empty));

        $policy = ConfirmedTrading::policyFor([
            'enabled' => true,
            'summary' => 'Sell one apple.',
            'description' => 'Sell the named apple for at most 40 gold.',
            'max_price' => 40,
            'label' => 'Apple sale',
        ], true);
        $this->assertNotNull($policy);
        $row = ConfirmedTrading::withPolicy($builtin, $policy);
        $this->assertSame('offer_sale', $row['name']);
        $this->assertSame('Sell one apple.', $row['summary']);
        $this->assertSame('Sell the named apple for at most 40 gold.', $row['description']);
        $this->assertSame('The price in gold for that one item, a whole number from 1 to 40.', $row['arguments']['amount']);
        $this->assertSame($builtin['arguments']['item'], $row['arguments']['item']);
        $this->assertSame(
            'When action is offer_sale: the price in gold for that one item, a whole number from 1 to 40; otherwise omit it.',
            ConfirmedTrading::fieldsForPolicy($policy)[ConfirmedTrading::GOLD_FIELD]
        );
        $listed = DialogueActions::summarized([$row]);
        $this->assertSame('Sell one apple.', $listed[0]['description']);
        $this->assertArrayNotHasKey('arguments', $listed[0]);

        $origin = ['chain_id' => 'c', 'owner_rid' => self::NPC];
        $inventory = $this->input()['listener_inventory'];
        $accept = ['action' => 'offer_sale', 'trade_item' => 'Red Apple', 'trade_gold' => '40'];
        $over = ['action' => 'offer_sale', 'trade_item' => 'Red Apple', 'trade_gold' => '41'];
        $this->assertSame(40, ConfirmedTrading::offerFor($accept, $origin, 7, $inventory, 40)['price']);
        $this->assertNull(ConfirmedTrading::offerFor($over, $origin, 7, $inventory, 40));
        $this->assertSame(40, ConfirmedTrading::offerFor($accept, $origin, 7, $inventory)['price']);
        $this->assertNull(ConfirmedTrading::offerFor(
            ['action' => 'offer_sale', 'trade_item' => 'red apple', 'trade_gold' => '40'],
            $origin,
            7,
            $inventory,
            40
        ));
        $this->assertNull(ConfirmedTrading::offerFor(
            ['action' => 'offer_sale', 'trade_item' => 'Red Apple', 'trade_gold' => '40.0'],
            $origin,
            7,
            $inventory,
            40
        ));

        $resolved = ActionResolver::fieldsFor(
            ['action' => 'offer_sale', 'target' => '', 'item' => 'Red Apple', 'amount' => 40],
            ['offer_sale' => $row],
            $this->input(),
            []
        );
        $this->assertSame('40', $resolved['trade_gold']);
        $this->assertSame(40, ConfirmedTrading::offerFor($resolved, $origin, 7, $inventory, $policy['max_price'])['price']);

        $this->assertFalse(ConfirmedTrading::policyFor(['enabled' => false, 'max_price' => 40], true)['enabled']);
        $this->assertNull(ConfirmedTrading::policyFor(null, true));
        $this->assertNull(ConfirmedTrading::policyFor(['enabled' => 'false', 'max_price' => 40], true));
        $this->assertNull(ConfirmedTrading::policyFor(['enabled' => false, 'max_price' => -1], true));
        $this->assertSame(ConfirmedTrading::MAX_PRICE, ConfirmedTrading::policyFor(['summary' => 'Sell one apple.'], true)['max_price']);
    }

    /**
     * Returns the offered rows keyed by action name, as fieldsFor() expects them.
     *
     * @return array<string, array<string, mixed>>
     */
    private function byName(): array
    {
        $byName = [];
        foreach ($this->actions() as $action) {
            $byName[$action['name']] = $action;
        }

        return $byName;
    }

    /**
     * Returns the resolvable actions of a line that offered orders, a sale and inspect.
     *
     * @return list<array<string, mixed>>
     */
    private function actions(): array
    {
        return DialogueActions::resolvable([...CompanionOrders::actions(), ...ConfirmedTrading::actions(), ...InspectAction::actions()]);
    }

    /**
     * Returns a dialogue request with the player, one other NPC and a dead wolf nearby.
     *
     * @return array<string, mixed>
     */
    private function input(): array
    {
        return [
            'type' => 'dialogue.request',
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => 'Follow me.'],
            'routing' => ['listener_rid' => self::NPC, 'listener_name' => 'Camilla Valerius'],
            'actors' => [
                'present' => [['rid' => self::NPC, 'name' => 'Camilla Valerius'], ['rid' => '0001A695', 'name' => 'Lodunn']],
                'nearby' => [['rid' => 'FF000123', 'name' => 'Wolf', 'dead' => true, 'distance' => 300]],
            ],
            'listener_inventory' => ['owner_rid' => self::NPC, 'items' => [['name' => 'Red Apple', 'count' => 2, 'equipped' => false]], 'truncated' => false],
        ];
    }
}
