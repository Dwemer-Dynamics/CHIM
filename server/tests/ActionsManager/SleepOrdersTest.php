<?php

/**
 * Tests Go To Sleep: go_to_sleep is listed and becomes the "sleep" verb only when the game negotiated it.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\DialogueManager\ResolvedGesture;
use Chim\Tests\Support\SettingsDatabase;
use PHPUnit\Framework\TestCase;

final class SleepOrdersTest extends TestCase
{
    /**
     * Without the game's sleep_orders flag the action list stays Follow, Wait, Release and Sit.
     */
    public function testGoToSleepIsListedOnlyWhenOffered(): void
    {
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'take_seat'],
            array_column(CompanionOrders::actions(true), 'name')
        );
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'take_seat', 'go_to_sleep'],
            array_column(CompanionOrders::actions(true, true), 'name')
        );
        $this->assertNotContains('go_to_sleep', array_column(CompanionOrders::actions(), 'name'));
    }

    /**
     * go_to_sleep maps to "sleep" only for a line that negotiated it. Sit and Wait do not depend on it.
     */
    public function testGoToSleepMapsToSleepOnlyWhenOffered(): void
    {
        $this->assertNull(CompanionOrders::verbFor('go_to_sleep'));
        $this->assertNull(CompanionOrders::verbFor('go_to_sleep', true));
        $this->assertSame('sleep', CompanionOrders::verbFor('go_to_sleep', false, true));
        $this->assertSame('sit', CompanionOrders::verbFor('take_seat', true));
        $this->assertSame('wait', CompanionOrders::verbFor('wait_here', false, true));
        $this->assertNull(CompanionOrders::verbFor('sleep', true, true));
        $this->assertNull(CompanionOrders::heldActionForVerb('sleep'));
        $this->assertNull(CompanionOrders::cooldownSeconds(CompanionOrders::SLEEP_ACTION));
    }

    /** A bed, actor, fee or metadata is ignored: the action runs and the game still selects. */
    public function testGoToSleepIgnoresModelSuppliedArguments(): void
    {
        $sleep = CompanionOrders::SLEEP_ACTION;
        $base = ['action' => $sleep, 'target' => '', 'amount' => 0];
        $offered = [$sleep => ['name' => $sleep]];
        $this->assertSame(['action' => $sleep], ActionResolver::fieldsFor($base, $offered, [], []));
        foreach ([['target' => 'player'], ['target' => 'FF000019'], ['bed' => 'Bed'], ['destination' => 'Inn'], ['amount' => 1], ['metadata' => null]] as $fields) {
            $reply = $fields + $base;
            $this->assertTrue(CompanionOrders::sleepReplyHasArguments($reply));
            $this->assertSame(['action' => $sleep], ActionResolver::fieldsFor($reply, $offered, [], []));
            $this->assertSame(['action' => $sleep, 'message' => 'Good night.'], CompanionOrders::withoutArguments($reply + ['message' => 'Good night.']));
        }
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor($base, [], [], []));
    }

    /** The result names the verb with the bound line, NPC and character, and that shape is one receipt. */
    public function testSleepResultIsOneReceiptRow(): void
    {
        $origin = ['chain_id' => 'chain-1', 'owner_rid' => '0001A694', 'text' => 'Go to sleep.'];
        $order = CompanionOrders::result('sleep', $origin, 42);
        $this->assertSame(
            ['verb' => 'sleep', 'chain_id' => 'chain-1', 'owner_rid' => '0001A694', 'character_id' => 42],
            $order
        );
        $this->assertTrue(ActionReceipt::covers(['action' => 'go_to_sleep', 'fields' => ['companion_order' => $order]]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'go_to_sleep',
            'fields' => ['companion_order' => $order, 'inspect' => ['target_rid' => '0001A694']],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'go_to_sleep',
            'fields' => ['companion_order' => ['verb' => 'sit'] + $order],
        ]));
        $this->assertContains('go_to_sleep', ActionReceipt::actions());
    }

    /** Wait and Sit stay listed. Director lists sleep only when that instruction negotiated it. */
    public function testSleepPreservesWaitSitAndStaysOffDirectorUntilNegotiated(): void
    {
        $withSleep = array_column(
            ActionRegistry::builtinRows(true, true, true, false, false, [], sleep: true),
            'name'
        );
        $withoutSleep = array_column(
            ActionRegistry::builtinRows(true, true, true, false, false, []),
            'name'
        );
        $this->assertSame(['follow_player', 'wait_here', 'end_order', 'take_seat', 'go_to_sleep'], $withSleep);
        $this->assertSame(['follow_player', 'wait_here', 'end_order', 'take_seat'], $withoutSleep);
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'take_seat'],
            array_column(TurnActionSet::directorRows(true), 'name')
        );
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'take_seat', 'go_to_sleep'],
            array_column(TurnActionSet::directorRows(true, [], true), 'name')
        );
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'go_to_sleep'],
            array_column(TurnActionSet::directorRows(false, [], true), 'name')
        );
        $this->assertSame(
            ['wait_here', 'end_order', 'take_seat', 'go_to_sleep'],
            array_column(TurnActionSet::directorRows(true, [CompanionOrders::FOLLOW_ACTION], true), 'name')
        );
        $declaration = ActionRegistry::find('go_to_sleep');
        $this->assertNotNull($declaration);
        $this->assertTrue($declaration->requiresSleep);
        $this->assertSame(['npc', 'director'], $declaration->scopes);
        $this->assertContains('go_to_sleep', array_column(DialogueActions::resolvable(CompanionOrders::actions(true, true)), 'name'));
        $this->assertTrue(ResolvedGesture::actionBound('go_to_sleep', false, false, false));
    }

    /** Both integers are required together. A present non-integer refuses the instruction. */
    public function testDirectorSleepOfferRequiresBothIntegers(): void
    {
        $this->assertFalse(CompanionOrders::directorSleepOffer([]));
        $this->assertFalse(CompanionOrders::directorSleepOffer(['sleep_orders' => 1]));
        $this->assertFalse(CompanionOrders::directorSleepOffer(['action_receipts' => 1]));
        $this->assertTrue(CompanionOrders::directorSleepOffer(['sleep_orders' => 1, 'action_receipts' => 1, 'seat_orders' => 1]));
        $this->assertNull(CompanionOrders::directorSleepOffer(['sleep_orders' => '1', 'action_receipts' => 1]));
        $this->assertNull(CompanionOrders::directorSleepOffer(['sleep_orders' => true, 'action_receipts' => 1]));
        $this->assertNull(CompanionOrders::directorSleepOffer(['sleep_orders' => 1, 'action_receipts' => 2]));
        $this->assertNull(CompanionOrders::directorSleepOffer(['sleep_orders' => 0, 'action_receipts' => 1]));
        $this->assertFalse(CompanionOrders::sceneSleepOffer([CompanionOrders::CAPABILITY => 1, 'sleep_orders' => 1]));
        $this->assertNull(CompanionOrders::sceneSleepOffer(['sleep_orders' => 1, 'action_receipts' => 1]));
        $this->assertTrue(CompanionOrders::sceneSleepOffer([
            CompanionOrders::CAPABILITY => 1,
            'sleep_orders' => 1,
            'action_receipts' => 1,
        ]));
    }

    /**
     * A negotiated sleep publishes one receipt. A late refusal becomes no action and stays unmarked.
     * An older Director order is left as the route built it.
     */
    public function testDirectorSleepPublicationMarksOneReceiptAndLeavesOlderOrders(): void
    {
        $origin = ['chain_id' => 'chain-1', 'owner_rid' => '0001A694'];
        $input = ['session_id' => 'session-1', 'gamets' => 10, 'gametm' => 20];
        $order = CompanionOrders::result('sleep', $origin, 42);
        $sleep = DialogueActions::payload($input, 'request-1', $origin, 42, 'go_to_sleep', ['companion_order' => $order]);
        $published = CompanionOrders::finishDirectorSleep($sleep, true);
        $this->assertSame(1, $published['action_receipt']);
        $this->assertSame('npc_action', $published['result']['kind']);
        $this->assertSame('go_to_sleep', $published['result']['action']);
        $this->assertSame($order, $published['result']['companion_order']);
        $this->assertArrayNotHasKey('bed', $published['result']);

        $refused = CompanionOrders::finishDirectorSleep($sleep, false);
        $this->assertArrayNotHasKey('action_receipt', $refused);
        $this->assertArrayNotHasKey('companion_order', $refused['result']);
        $this->assertSame('director_no_action', $refused['result']['kind']);
        $this->assertSame('', $refused['result']['action']);

        $wait = DialogueActions::payload(
            $input,
            'request-1',
            $origin,
            42,
            'wait_here',
            ['companion_order' => CompanionOrders::result('wait', $origin, 42)]
        );
        $this->assertSame($wait, CompanionOrders::finishDirectorSleep($wait, false));
        $this->assertArrayNotHasKey('action_receipt', CompanionOrders::finishDirectorSleep($wait, true));

        $disabled = CompanionOrders::policyFor(['enabled' => false], true, CompanionOrders::SLEEP_ACTION);
        $rows = CompanionOrders::sleepRowsForOffer(TurnActionSet::directorRows(true, [], true), $disabled);
        $this->assertSame(
            ['follow_player', 'wait_here', 'end_order', 'take_seat'],
            array_column($rows, 'name')
        );
    }

    /**
     * A Rechat continuation uses the same integer pair. A bad flag refuses it. An omission stays speech-only.
     */
    public function testRechatSleepOfferMatchesTheIntegerPairAndListsOnlySleep(): void
    {
        $this->assertFalse(CompanionOrders::rechatSleepOffer([]));
        $this->assertFalse(CompanionOrders::rechatSleepOffer(['sleep_orders' => 1]));
        $this->assertTrue(CompanionOrders::rechatSleepOffer(['sleep_orders' => 1, 'action_receipts' => 1]));
        $this->assertNull(CompanionOrders::rechatSleepOffer(['sleep_orders' => '1', 'action_receipts' => 1]));
        $this->assertNull(CompanionOrders::rechatSleepOffer(['sleep_orders' => 1, 'action_receipts' => true]));

        $enabled = CompanionOrders::policyFor([], false, CompanionOrders::SLEEP_ACTION);
        $this->assertSame(['go_to_sleep'], array_column(CompanionOrders::rechatSleepRows($enabled), 'name'));
        $this->assertSame([], CompanionOrders::rechatSleepRows(CompanionOrders::policyFor(['enabled' => false], true, CompanionOrders::SLEEP_ACTION)));
        $this->assertSame([], CompanionOrders::rechatSleepRows(null));
    }

    /**
     * The profile switch defaults off and does not sit on the frozen follow-up budget.
     */
    public function testRechatActionPermissionDefaultsOff(): void
    {
        SettingsDatabase::boot();
        $definition = null;
        foreach ((new ConfigManager())->definitions() as $row) {
            if ($row['key'] === ConfigManager::RECHAT_ALLOW_ACTIONS) {
                $definition = $row;
                break;
            }
        }
        $this->assertIsArray($definition);
        $this->assertFalse($definition['default']);
        $this->assertSame(['profile'], $definition['scopes']);
        $this->assertSame('boolean', $definition['json_schema']['type']);
        $this->assertFalse(CompanionOrders::rechatActionsPermitted(0));
        $this->assertFalse(CompanionOrders::rechatActionsPermitted(-1));
    }

    /**
     * One receipt carries the admitted parent. Another action and a refused gate publish nothing.
     */
    public function testRechatSleepPublicationMarksOneReceiptForTheAdmittedParent(): void
    {
        $origin = ['chain_id' => 'chain-1', 'owner_rid' => '0001A694'];
        $input = ['session_id' => 'session-1', 'gamets' => 10, 'gametm' => 20, 'type' => 'dialogue.rechat'];
        $order = CompanionOrders::result('sleep', $origin, 42);
        $sleep = DialogueActions::payload($input, 'child-1', $origin, 42, 'go_to_sleep', ['companion_order' => $order]);
        $published = CompanionOrders::finishRechatSleep($sleep, 'parent-1', true);
        $this->assertIsArray($published);
        $this->assertSame(1, $published['action_receipt']);
        $this->assertSame('parent-1', $published['result']['rechat_parent_request_id']);
        $this->assertSame('chain-1', $published['chain_id']);
        $this->assertSame('session-1', $published['session_id']);
        $this->assertSame('0001A694', $published['result']['owner_rid']);
        $this->assertSame(42, $published['result']['character_id']);
        $this->assertSame($order, $published['result']['companion_order']);

        $this->assertNull(CompanionOrders::finishRechatSleep($sleep, 'parent-1', false));
        $this->assertNull(CompanionOrders::finishRechatSleep($sleep, '', true));
        $wait = DialogueActions::payload($input, 'child-1', $origin, 42, 'wait_here', ['companion_order' => CompanionOrders::result('wait', $origin, 42)]);
        $this->assertSame($wait, CompanionOrders::finishRechatSleep($wait, 'parent-1', true));
        $this->assertArrayNotHasKey('action_receipt', $wait);
    }

    /** Rechat asks the decision model to confirm only the offered Sleep action, with no invented bed. */
    public function testRechatResolutionStaysOnGoToSleep(): void
    {
        $instruction = null;
        $options = [];
        $chooseSleep = true;
        $resolver = new ActionResolver(new TypedChoice(
            enabled: true,
            confidenceFloor: 0.5,
            decide: static function (string $state, string $instructions, array $criteria) use (&$instruction, &$options, &$chooseSleep): array {
                $instruction = $instructions;
                $options = $criteria;

                $weights = array_fill_keys(array_keys($criteria), 0.0);
                $weights[$chooseSleep ? array_key_first($criteria) : 'none'] = 1.0;

                return $weights;
            }
        ));
        $rows = CompanionOrders::rechatSleepRows(CompanionOrders::policyFor([], false, CompanionOrders::SLEEP_ACTION));
        $resolved = $resolver->resolve(
            $rows,
            'take a nap',
            ['type' => 'dialogue.rechat'],
            ['message' => 'I will sleep now.'],
            '0001A694',
            meta: ['purpose' => 'dialogue.rechat']
        );
        self::assertSame(['action' => 'go_to_sleep'], $resolved);
        self::assertStringContainsString('Choose sleep only', $instruction);
        self::assertCount(2, $options);
        self::assertStringNotContainsString('Bedroll', implode(' ', $options));

        $chooseSleep = false;
        self::assertSame(['action' => ''], $resolver->resolve(
            $rows, 'take a nap', ['type' => 'dialogue.rechat'], ['message' => 'I will stay here.'],
            '0001A694', meta: ['purpose' => 'dialogue.rechat']
        ));
        $mixed = [...CompanionOrders::actions(), ...$rows];
        $resolver->resolve($mixed, 'follow me', ['dialogue' => ['text' => 'Come with me.']], ['message' => 'Yes.'], '0001A694', meta: ['purpose' => 'dialogue.rechat']);
        self::assertStringNotContainsString('Choose sleep only', $instruction);
    }

    /**
     * One admitted scene reads the global sleep row once, and keeps a null read.
     * An actor who did not offer sleep does not read and does not receive the row.
     */
    public function testSceneSleepPolicyIsReadOnceEvenWhenNull(): void
    {
        $reads = 0;
        $known = false;
        $cached = null;
        $empty = static function () use (&$reads): ?array {
            ++$reads;

            return null;
        };
        $this->assertNull(CompanionOrders::sceneSleepPolicy(false, $known, $cached, $empty));
        $this->assertNull(CompanionOrders::sceneSleepPolicy(null, $known, $cached, $empty));
        $this->assertSame(0, $reads);
        $this->assertFalse($known);
        $this->assertNull(CompanionOrders::sceneSleepPolicy(true, $known, $cached, $empty));
        $this->assertNull(CompanionOrders::sceneSleepPolicy(true, $known, $cached, $empty));
        $this->assertSame(1, $reads);
        $this->assertTrue($known);
        $this->assertNull($cached);

        $reads = 0;
        $known = false;
        $cached = null;
        $enabled = ['enabled' => true, 'summary' => 'Nap.', 'description' => 'Sleep.'];
        $stored = static function () use (&$reads, $enabled): array {
            ++$reads;

            return $enabled;
        };
        $this->assertSame($enabled, CompanionOrders::sceneSleepPolicy(true, $known, $cached, $stored));
        $this->assertNull(CompanionOrders::sceneSleepPolicy(false, $known, $cached, $stored));
        $this->assertSame($enabled, CompanionOrders::sceneSleepPolicy(true, $known, $cached, $stored));
        $this->assertSame(1, $reads);
        $this->assertSame($enabled, $cached);
    }
}
