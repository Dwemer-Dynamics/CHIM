<?php

/**
 * Tests terminal dialogue.action receipts against an in-memory database.
 *
 * SQLite has no row locks, so the lock clauses used on PostgreSQL are removed.
 * The checks and the one-row insert run as written.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractActionReceipt;
use Chim\Core\Entities\Base\AbstractPlaythrough;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Core\Entities\Base\AbstractTimelineControl;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\CastKnownSpellAction;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\CheckInventoryAction;
use Chim\Managers\ActionsManager\PayBountyAction;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\GroupOrders;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\EquipGearAction;
use Chim\Managers\ActionsManager\RemoveGearAction;
use Chim\Managers\ActionsManager\TakeHeldItemAction;
use Chim\Managers\ActionsManager\ToastAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\MakeFollowerAction;
use Chim\Managers\ActionsManager\InspectSurroundingsAction;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ActionReceiptTest extends TestCase
{
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const OWNER = 'FF000D62';

    private DateTimeImmutable $now;

    /** Weak evidence for a group must not turn a normal question into a request for names. */
    public function testUncertainGroupRouting(): void {
        foreach ([
            [0.4, 0.3, null],
            [0.35, 0.35, null],
            [0.3, 0.4, []],
        ] as [$normal, $group, $expected]) {
            $weights = ['scope' => ['normal' => $normal, 'all' => $group, 'pair' => 0.1, 'named' => 0.1, 'clarify' => 0.1]];
            self::assertSame($expected, GroupOrders::select([], $weights, 0.5));
        }
    }

    /** A normal player turn may publish two distinct orders. A refusal must not settle the other NPC's receipt. */
    public function testGroupOrderReceipts(): void {
        $roster = [
            'n1' => ['name' => 'Lydia', 'id' => 42, 'rid' => self::OWNER, 'actions' => ['take_seat', 'follow_actor']],
            'n2' => ['name' => 'Aela', 'id' => 43, 'rid' => 'FF000D63', 'actions' => ['end_order', 'follow_actor']],
        ];
        $input = [
            'playthrough_id' => self::PLAYTHROUGH, 'chain_id' => self::CHAIN, 'session_id' => self::SESSION,
            'gamets' => 10, 'gametm' => 20, 'dialogue' => ['text' => 'Lydia, sit. Aela, go back to what you were doing.'],
        ];
        $plan = static fn (string $scope, string $first, string $second): array => [
            'scope' => [$scope => 100, 'normal' => 0],
            'n2' => [$second => 100, 'unclear' => 0],
            'n1' => [$first => 100, 'unclear' => 0],
        ];
        $weights = $plan('named', 'take_seat', 'end_order');
        $orders = GroupOrders::select($roster, $weights, 0.5);
        self::assertSame(['take_seat', 'end_order'], array_column($orders, 'action'));
        self::assertSame(self::OWNER, GroupOrders::select($roster, $plan('except', 'skip', 'follow_n1'), 0.5)[0]['target']);
        self::assertSame([], GroupOrders::select([], $weights, 0.5));
        // A complete outage keeps ordinary dialogue. Partial votes must never start a single order.
        self::assertNull(GroupOrders::select($roster, [], 0.5));
        foreach ([
            array_diff_key($weights, ['scope' => true]),
            ['scope' => ['normal' => 0, 'all' => 0]] + $weights,
            $plan('named', 'skip', 'end_order'),
            $plan('except', 'take_seat', 'end_order'),
            $plan('clarify', 'take_seat', 'end_order'),
            $plan('pair', 'skip', 'end_order'),
            $plan('all', 'take_seat', 'skip'),
            $plan('named', 'end_order', 'end_order'),
            $plan('named', 'follow_n2', 'follow_n1'),
            $plan('named', 'follow_n1', 'end_order'),
            $plan('named', 'follow_n3', 'end_order'),
            $plan('named', 'follow_actor', 'end_order'),
            array_diff_key($weights, ['n2' => true]),
            ['n2' => ['end_order' => 50, 'skip' => 50]] + $weights,
            ['n2' => ['end_order' => 40, 'skip' => 35, 'unclear' => 25]] + $weights,
        ] as $invalid) {
            self::assertSame([], GroupOrders::select($roster, $invalid, 0.5));
        }

        $handler = new MessageHandler(new FakeMessageNotifier(), 60, 1024, fn (): DateTimeImmutable => $this->now);
        $request = $handler->createRequest('player', $input, $this->now);
        // A Rechat opening carries the orders once. Directions, later segments and follow-ups carry none.
        self::assertSame([], GroupOrders::forSegment($orders, 0, false, false));
        self::assertSame([], GroupOrders::forSegment($orders, 1, true, false));
        self::assertSame([], GroupOrders::forSegment($orders, 0, true, true));
        $opening = GroupOrders::forSegment($orders, 0, true, false);
        $batch = GroupOrders::publish($opening, $input + ['rechat_mode' => 'group'], $request, $handler, self::PLAYTHROUGH);
        self::assertCount(2, $batch);
        self::assertNotSame($batch[0]['message_id'], $batch[1]['message_id']);
        foreach ($batch as $index => $row) {
            $order = $orders[$index];
            $body = $this->body($row['message_id'], $request->requestId, $order['action'], $index ? 'refused' : 'applied');
            $body['owner_rid'] = $order['rid'];
            $body['character_id'] = $order['id'];
            self::assertSame('recorded', ActionReceipt::record($body, $this->now)['body']['status']);
            self::assertSame('duplicate', ActionReceipt::record($body, $this->now)['body']['status']);
        }
    }

    /** Make Follower has no wire arguments and requires a literal boolean marker. */
    public function testMakeFollowerReceiptCoversOnlyItsExactMarker(): void
    {
        $this->assertTrue(ActionReceipt::covers(['action' => MakeFollowerAction::ACTION, 'fields' => ['make_follower' => true]]));
        $this->assertFalse(ActionReceipt::covers(['action' => MakeFollowerAction::ACTION, 'fields' => ['make_follower' => 1]]));
        $this->assertFalse(ActionReceipt::covers(['action' => MakeFollowerAction::ACTION, 'fields' => ['make_follower' => true, 'target' => 'another NPC']]));
    }

    /**
     * Builds a fresh playthrough, queue and receipt table.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setMiddlewares([self::withoutRowLocks()]);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractTimelineControl::class),
            $entityManager->getClassMetadata(AbstractPlaythrough::class),
            $entityManager->getClassMetadata(AbstractQueuedMessage::class),
            $entityManager->getClassMetadata(AbstractActionReceipt::class),
        ]);
        Database::bootWith($entityManager);
        $connection = $entityManager->getConnection();
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $connection->insert('core_timeline_control', [
            'control_id' => 1, 'control_revision' => 0, 'updated_at' => '2026-11-27 12:00:00',
        ]);
        $connection->insert('core_playthrough', [
            'playthrough_id' => self::PLAYTHROUGH,
            'active' => 1,
            'companion_comment_session' => self::SESSION,
            'player_background' => '',
            'player_speech_style' => '',
            'player_bio_known_by_all' => 0,
            'player_appearance' => '',
            'background_revision' => 0,
            'created_at' => '2026-11-27 12:00:00',
            'updated_at' => '2026-11-27 12:00:00',
        ]);
        $this->now = new DateTimeImmutable('2026-11-27 12:00:00 UTC');
    }

    /**
     * A delivered inspect report is stored once, and the observation that follows an inspect still resolves.
     */
    public function testDeliveredInspectIsStoredOnceAndObservationStillBinds(): void
    {
        $queued = $this->message($this->payload('inspect', [
            InspectAction::RESULT_FIELD => ['target_rid' => 'FF000123', 'target_name' => 'Wolf'],
        ]), delivered: true);
        $body = $this->body($queued['id'], $queued['origin'], 'inspect', 'applied', 'target_lost');

        $first = ActionReceipt::record($body, $this->now);
        $second = ActionReceipt::record($body, $this->now);

        $this->assertSame(['status' => 200, 'body' => ['type' => 'dialogue.action_receipt', 'status' => 'recorded']], $first);
        $this->assertSame(['status' => 200, 'body' => ['type' => 'dialogue.action_receipt', 'status' => 'duplicate']], $second);
        $this->assertSame(1, $this->receiptCount());
        $this->assertSame(
            ['target_rid' => 'FF000123', 'target_name' => 'Wolf', 'chain_id' => self::CHAIN],
            InspectAction::boundAction([
                InspectAction::MESSAGE_FIELD => $queued['id'],
                'session_id' => self::SESSION,
                'routing' => ['listener_rid' => self::OWNER],
            ], $this->now)
        );
    }

    /**
     * A second report with another outcome leaves the first row alone.
     */
    public function testADifferentOutcomeIsAMismatch(): void
    {
        $queued = $this->message($this->payload('follow_player', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'follow', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]), delivered: true);

        ActionReceipt::record($this->body($queued['id'], $queued['origin'], 'follow_player', 'applied'), $this->now);
        $mismatch = ActionReceipt::record($this->body($queued['id'], $queued['origin'], 'follow_player', 'refused', 'busy'), $this->now);

        $this->assertSame(409, $mismatch['status']);
        $this->assertSame('action_receipt_mismatch', $mismatch['body']['error']);
        $this->assertSame('applied', $this->storedOutcome($queued['id']));
    }

    /**
     * An unmarked message, a pending message and a message from an older load are refused.
     */
    public function testMismatchesAndLateReportsAreRefused(): void
    {
        $unmarked = $this->payload('follow_player', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'follow', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]);
        unset($unmarked[ActionReceipt::MESSAGE_FIELD]);
        $unmarkedQueued = $this->message($unmarked, delivered: true);
        $pendingQueued = $this->message($this->payload('wait_here', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'wait', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]), finish: false);
        $cancelledQueued = $this->message($this->payload('end_order', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'release', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]), delivered: true, cancel: true);

        $this->assertSame('action_receipt_mismatch', ActionReceipt::record($this->body($unmarkedQueued['id'], $unmarkedQueued['origin'], 'follow_player', 'applied'), $this->now)['body']['error']);
        $this->assertSame('action_receipt_late', ActionReceipt::record($this->body($pendingQueued['id'], $pendingQueued['origin'], 'wait_here', 'unknown'), $this->now)['body']['error']);
        $this->assertSame('action_receipt_late', ActionReceipt::record($this->body($cancelledQueued['id'], $cancelledQueued['origin'], 'end_order', 'cancelled'), $this->now)['body']['error']);

        $live = $this->message($this->payload('take_seat', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'sit', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]), delivered: true);
        Database::getEntityManager()->getConnection()->executeStatement(
            'UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?',
            ['44444444-4444-4444-8444-444444444444', self::PLAYTHROUGH]
        );
        $this->assertSame('action_receipt_late', ActionReceipt::record($this->body($live['id'], $live['origin'], 'take_seat', 'applied'), $this->now)['body']['error']);
        $this->assertSame(0, $this->receiptCount());
    }

    /**
     * A completed message can be reported until it expires. After that, and when the playthrough is inactive, it cannot.
     */
    public function testCompletedFetchSemanticsAndInactivePlaythrough(): void
    {
        $completed = $this->message($this->payload('inspect', [
            InspectAction::RESULT_FIELD => ['target_rid' => '00000014', 'target_name' => 'Prisoner'],
        ]), delivered: false, expiresAt: $this->now->modify('+1 minute'));
        $this->assertSame('recorded', ActionReceipt::record($this->body($completed['id'], $completed['origin'], 'inspect', 'failed'), $this->now)['body']['status']);

        $expiring = $this->message($this->payload('inspect', [
            InspectAction::RESULT_FIELD => ['target_rid' => '00000014', 'target_name' => 'Prisoner'],
        ]), delivered: false, expiresAt: $this->now->modify('+1 second'));
        $this->assertSame(
            'action_receipt_late',
            ActionReceipt::record($this->body($expiring['id'], $expiring['origin'], 'inspect', 'expired'), $this->now->modify('+2 seconds'))['body']['error']
        );

        Database::getEntityManager()->getConnection()->executeStatement('UPDATE core_playthrough SET active = 0');
        $this->assertSame(
            ['status' => 409, 'body' => ['error' => 'inactive_playthrough']],
            ActionReceipt::record($this->body($completed['id'], $completed['origin'], 'inspect', 'failed'), $this->now)
        );
    }

    /**
     * The posted object is the worker's fields only, and a bad code or action is refused before any row is written.
     */
    public function testTheBodyIsTheExactReport(): void
    {
        $queued = $this->message($this->payload('follow_player', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'follow', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]), delivered: true);
        $valid = $this->body($queued['id'], $queued['origin'], 'follow_player', 'applied');
        $extra = $valid;
        $extra['note'] = 'followed';
        $trade = $valid;
        $trade['action'] = 'offer_sale';
        $flag = $valid;
        $flag['reason'] = 'Already following';

        foreach ([$extra, $trade, $flag] as $body) {
            try {
                ActionReceipt::record($body, $this->now);
                $this->fail('A report outside the worker body was stored.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, $this->receiptCount());
            }
        }
    }

    /**
     * Only a core inspect or companion order is marked, and the mark is the integer 1.
     */
    public function testOnlyCoreActionsAreMarked(): void
    {
        $order = ['verb' => 'follow', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42];
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'follow_player',
            'fields' => [CompanionOrders::RESULT_FIELD => $order],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'inspect',
            'fields' => [InspectAction::RESULT_FIELD => ['target_rid' => 'FF000123', 'target_name' => 'Wolf']],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'inspect_surroundings',
            'fields' => [InspectSurroundingsAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'inspect_surroundings',
            'fields' => [InspectSurroundingsAction::RESULT_FIELD => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'check_inventory',
            'fields' => [CheckInventoryAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'check_inventory',
            'fields' => [CheckInventoryAction::RESULT_FIELD => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'end_conversation',
            'fields' => [EndConversationAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'end_conversation',
            'fields' => [EndConversationAction::RESULT_FIELD => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'sheathe_weapon',
            'fields' => [SheatheWeaponAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'sheathe_weapon',
            'fields' => [SheatheWeaponAction::RESULT_FIELD => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'come_closer',
            'fields' => [ComeCloserAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'come_closer',
            'fields' => [ComeCloserAction::RESULT_FIELD => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'equip_gear',
            'fields' => EquipGearAction::result('00012EB6', 'skyrim.esm'),
        ]));
        $boots = ['base_rid' => 'FE044D67', 'base_plugin' => 'outfit.esp'];
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'equip_gear',
            'fields' => EquipGearAction::result('FE044D68', 'outfit.esp', [$boots]),
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'remove_gear',
            'fields' => RemoveGearAction::result('FE044D68', 'outfit.esp', [$boots]),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'remove_gear',
            'fields' => EquipGearAction::result('FE044D68', 'outfit.esp'),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'equip_gear',
            'fields' => EquipGearAction::result('FE044D68', 'outfit.esp', [$boots + ['count' => 2]]),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'equip_gear',
            'fields' => [EquipGearAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'equip_gear',
            'fields' => EquipGearAction::result('00012eb6', 'skyrim.esm'),
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'toast',
            'fields' => [ToastAction::RESULT_FIELD => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'toast',
            'fields' => [ToastAction::RESULT_FIELD => 1],
        ]));
        $this->assertContains(ToastAction::ACTION, ActionReceipt::actions());
        $this->assertTrue(ActionReceipt::covers([
            'action' => TakeHeldItemAction::ACTION,
            'fields' => TakeHeldItemAction::result(['rid' => 'FF000ABC', 'name' => 'Apple']),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => TakeHeldItemAction::ACTION,
            'fields' => [TakeHeldItemAction::RESULT_FIELD => ['item_rid' => 'ff000abc']],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'forgive_crime',
            'fields' => ['forgive_crime' => ['faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm']],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'forgive_crime',
            'fields' => ['forgive_crime' => true],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'open_inventory',
            'fields' => ['open_inventory' => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'open_inventory',
            'fields' => ['open_inventory' => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'accept_gift',
            'fields' => ['accept_gift' => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'accept_gift',
            'fields' => ['accept_gift' => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'training',
            'fields' => ['training' => true],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'training',
            'fields' => ['training' => 1],
        ]));
        $this->assertTrue(ActionReceipt::covers([
            'action' => 'add_bounty',
            'fields' => ['add_bounty' => [
                'faction_rid' => '00086EEE',
                'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'assault',
                'amount' => 40,
                'violent' => true,
            ]],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'add_bounty',
            'fields' => ['add_bounty' => [
                'faction_rid' => '00086EEE',
                'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'assault',
                'amount' => 40,
                'violent' => false,
            ]],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'offer_sale',
            'fields' => [ConfirmedTrading::RESULT_FIELD => ['item' => 'Apple', 'count' => 1, 'price' => 3]],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => 'inspect',
            'fields' => [
                InspectAction::RESULT_FIELD => ['target_rid' => 'FF000123', 'target_name' => 'Wolf'],
                CompanionOrders::RESULT_FIELD => $order,
            ],
        ]));
        $this->assertNull(ActionReceipt::origin(['type' => 'dialogue.rechat']));

        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            'follow_player',
            [CompanionOrders::RESULT_FIELD => $order]
        );
        $this->assertArrayNotHasKey(ActionReceipt::MESSAGE_FIELD, $payload);
        $this->assertSame(1, ActionReceipt::mark($payload)[ActionReceipt::MESSAGE_FIELD]);
    }

    /**
     * A direct toast and a held-item take store their receipts. A direct toast naming a Rechat parent is refused, and an
     * applied take starts the generic cooldown a saved policy sets.
     */
    public function testDirectToastAndTakeHeldItemReceiptsAreRecorded(): void
    {
        $toast = $this->message($this->payload(ToastAction::ACTION, ToastAction::result()), delivered: true);
        $recorded = ActionReceipt::record($this->body($toast['id'], $toast['origin'], 'toast', 'unknown', 'idles_dispatched'), $this->now);
        $this->assertSame(200, $recorded['status']);

        $parented = $this->payload(ToastAction::ACTION, ToastAction::result());
        $parented['result']['rechat_parent_request_id'] = 'parent';
        $stray = $this->message($parented, delivered: true);
        $this->assertSame(409, ActionReceipt::record($this->body($stray['id'], $stray['origin'], 'toast', 'unknown', 'idles_dispatched'), $this->now)['status']);

        // Real time, because the cooldown counts back from now.
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $policy = ['cooldown_seconds' => 60];
        $this->assertFalse(ActionEligibility::genericCooldownHolding(TakeHeldItemAction::ACTION, $policy, 42, self::PLAYTHROUGH));
        $take = $this->message($this->payload(
            TakeHeldItemAction::ACTION,
            TakeHeldItemAction::result(['rid' => 'FF000ABC', 'name' => 'Apple'])
        ), delivered: true);
        $taken = ActionReceipt::record($this->body($take['id'], $take['origin'], TakeHeldItemAction::ACTION, 'applied', 'item_transferred'), $now);
        $this->assertSame(200, $taken['status']);
        $this->assertTrue(ActionEligibility::genericCooldownHolding(TakeHeldItemAction::ACTION, $policy, 42, self::PLAYTHROUGH));
    }

    /**
     * One published cast accepts the same report once. A different spell, owner or outcome is refused.
     */
    public function testKnownSpellReceiptReplaysOnlyTheSameCast(): void
    {
        $selection = ['spell_rid' => '00043324', 'target_kind' => 'self'];
        $queued = $this->message($this->payload(CastKnownSpellAction::ACTION, [
            CastKnownSpellAction::RESULT_FIELD => $selection,
        ]), delivered: true);
        $body = $this->body($queued['id'], $queued['origin'], CastKnownSpellAction::ACTION, 'applied', 'cast_witnessed') + $selection;

        $first = ActionReceipt::record($body, $this->now);
        $again = ActionReceipt::record($body, $this->now);

        $this->assertSame('recorded', $first['body']['status']);
        $this->assertSame('duplicate', $again['body']['status']);
        $this->assertSame(1, $this->receiptCount());

        $otherOutcome = $body;
        $otherOutcome['outcome'] = 'unknown';
        $otherOutcome['reason'] = 'dispatch_confirmed';
        $this->assertSame('action_receipt_mismatch', ActionReceipt::record($otherOutcome, $this->now)['body']['error']);

        $otherSpell = $body;
        $otherSpell['spell_rid'] = '00012FD6';
        $spoofedOwner = $body;
        $spoofedOwner['owner_rid'] = 'FF000099';
        $this->assertSame('action_receipt_mismatch', ActionReceipt::record($otherSpell, $this->now)['body']['error']);
        $this->assertSame('action_receipt_mismatch', ActionReceipt::record($spoofedOwner, $this->now)['body']['error']);
        $this->assertSame('applied', $this->storedOutcome($queued['id']));

        $actor = $this->message($this->payload(CastKnownSpellAction::ACTION, [
            CastKnownSpellAction::RESULT_FIELD => [
                'spell_rid' => '00012FD6', 'target_kind' => 'actor', 'target_rid' => '000A2C94',
            ],
        ]), delivered: true);
        $actorBody = $this->body($actor['id'], $actor['origin'], CastKnownSpellAction::ACTION, 'applied', 'cast_witnessed') + [
            'spell_rid' => '00012FD6', 'target_kind' => 'actor', 'target_rid' => '000A2C94',
        ];
        try {
            ActionReceipt::record($actorBody, $this->now);
            $this->fail('An actor cast was stored as applied without the effect witness.');
        } catch (InvalidArgumentException) {
            $this->assertSame(1, $this->receiptCount());
        }
        $witnessed = $actorBody;
        $witnessed['reason'] = 'effect_witnessed';
        $this->assertSame('recorded', ActionReceipt::record($witnessed, $this->now)['body']['status']);

        $place = $this->message($this->payload(CastKnownSpellAction::ACTION, [
            CastKnownSpellAction::RESULT_FIELD => [
                'anchor_kind' => 'self', 'spell_rid' => '0001C789', 'target_kind' => 'location',
            ],
        ]), delivered: true);
        $placed = $this->body($place['id'], $place['origin'], CastKnownSpellAction::ACTION, 'unknown', 'dispatch_confirmed') + [
            'anchor_kind' => 'self', 'spell_rid' => '0001C789', 'target_kind' => 'location',
        ];
        $this->assertSame('recorded', ActionReceipt::record($placed, $this->now)['body']['status']);
        $appliedPlace = $placed;
        $appliedPlace['outcome'] = 'applied';
        $appliedPlace['reason'] = 'cast_witnessed';
        try {
            ActionReceipt::record($appliedPlace, $this->now);
            $this->fail('A location cast was stored as applied.');
        } catch (InvalidArgumentException) {
            $this->assertSame('unknown', $this->storedOutcome($place['id']));
        }

        $stopped = $this->message($this->payload(CastKnownSpellAction::ACTION, [
            CastKnownSpellAction::RESULT_FIELD => $selection,
        ]), delivered: true);
        $cancelled = $this->body($stopped['id'], $stopped['origin'], CastKnownSpellAction::ACTION, 'cancelled', 'superseded') + $selection;
        $this->assertSame('recorded', ActionReceipt::record($cancelled, $this->now)['body']['status']);
        $this->assertSame('cancelled', $this->storedOutcome($stopped['id']));

        $stale = $this->message($this->payload(CastKnownSpellAction::ACTION, [
            CastKnownSpellAction::RESULT_FIELD => $selection,
        ]), delivered: true);
        $expired = $this->body($stale['id'], $stale['origin'], CastKnownSpellAction::ACTION, 'expired', 'lifetime') + $selection;
        $this->assertSame('recorded', ActionReceipt::record($expired, $this->now)['body']['status']);
        $this->assertSame('expired', $this->storedOutcome($stale['id']));

        $blurred = $this->message($this->payload(CastKnownSpellAction::ACTION, [
            CastKnownSpellAction::RESULT_FIELD => $selection,
        ]), delivered: true);
        $before = $this->receiptCount();
        try {
            ActionReceipt::record(
                $this->body($blurred['id'], $blurred['origin'], CastKnownSpellAction::ACTION, 'expired', 'dispatch_confirmed') + $selection,
                $this->now
            );
            $this->fail('An expired cast was stored with the dispatched-unknown reason.');
        } catch (InvalidArgumentException) {
            $this->assertSame($before, $this->receiptCount());
        }
    }

    /**
     * Deleting the finished queue row deletes the receipt with it.
     */
    public function testQueueRetentionRemovesTheReceipt(): void
    {
        $queued = $this->message($this->payload('follow_player', [
            CompanionOrders::RESULT_FIELD => ['verb' => 'follow', 'chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'character_id' => 42],
        ]), delivered: true);
        ActionReceipt::record($this->body($queued['id'], $queued['origin'], 'follow_player', 'applied'), $this->now);

        $this->assertSame(1, QueuedMessage::deleteFinishedBefore($this->now->modify('+1 second')));
        $this->assertSame(0, $this->receiptCount());
    }

    /**
     * Only the first applied bounty receipt from an original direct line adds follow_up 1.
     */
    public function testBountyFollowUpIsTheFirstAcceptedDirectReceiptOnly(): void
    {
        $added = $this->message($this->payload(AddBountyAction::ACTION, [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ]), delivered: true, request: $this->directLine());
        $paid = $this->message($this->payload(PayBountyAction::ACTION, [
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 100,
            ],
        ]), delivered: true, request: $this->directLine());
        $again = $this->message($this->payload(AddBountyAction::ACTION, [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ]), delivered: true, request: $this->directLine(InspectAction::INPUT_MODE));
        $plain = $this->message($this->payload(AddBountyAction::ACTION, [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ]), delivered: true);

        $first = ActionReceipt::record($this->body($added['id'], $added['origin'], AddBountyAction::ACTION, 'applied', 'bounty_added'), $this->now);
        $duplicate = ActionReceipt::record($this->body($added['id'], $added['origin'], AddBountyAction::ACTION, 'applied', 'bounty_added'), $this->now);
        $payment = ActionReceipt::record($this->body($paid['id'], $paid['origin'], PayBountyAction::ACTION, 'applied', 'bounty_paid'), $this->now);
        $chained = ActionReceipt::record($this->body($again['id'], $again['origin'], AddBountyAction::ACTION, 'applied', 'bounty_added'), $this->now);
        $unlined = ActionReceipt::record($this->body($plain['id'], $plain['origin'], AddBountyAction::ACTION, 'applied', 'bounty_added'), $this->now);

        $this->assertSame(1, $first['body'][ActionReceipt::FOLLOW_UP_FIELD]);
        $this->assertSame('recorded', $first['body']['status']);
        $this->assertArrayNotHasKey(ActionReceipt::FOLLOW_UP_FIELD, $duplicate['body']);
        $this->assertSame('duplicate', $duplicate['body']['status']);
        $this->assertSame(1, $payment['body'][ActionReceipt::FOLLOW_UP_FIELD]);
        $this->assertArrayNotHasKey(ActionReceipt::FOLLOW_UP_FIELD, $chained['body']);
        $this->assertSame('recorded', $chained['body']['status']);
        $this->assertArrayNotHasKey(ActionReceipt::FOLLOW_UP_FIELD, $unlined['body']);

        foreach ([
            ['applied', 'bounty_overflow'],
            ['refused', 'not_observed'],
            ['cancelled', 'cancelled'],
            ['unknown', 'unobservable'],
            ['failed', 'helper_unavailable'],
        ] as [$outcome, $reason]) {
            $queued = $this->message($this->payload(AddBountyAction::ACTION, [
                AddBountyAction::RESULT_FIELD => [
                    'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                    'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
                ],
            ]), delivered: true, request: $this->directLine());
            $saved = ActionReceipt::record($this->body($queued['id'], $queued['origin'], AddBountyAction::ACTION, $outcome, $reason), $this->now);
            $this->assertSame('recorded', $saved['body']['status']);
            $this->assertArrayNotHasKey(ActionReceipt::FOLLOW_UP_FIELD, $saved['body']);
        }

        $late = $this->message($this->payload(PayBountyAction::ACTION, [
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 100,
            ],
        ]), delivered: true, cancel: true, request: $this->directLine());
        $this->assertSame('action_receipt_late', ActionReceipt::record(
            $this->body($late['id'], $late['origin'], PayBountyAction::ACTION, 'applied', 'bounty_paid'),
            $this->now
        )['body']['error']);
        $mismatched = ActionReceipt::record($this->body($paid['id'], $paid['origin'], PayBountyAction::ACTION, 'refused', 'not_observed'), $this->now);
        $this->assertSame('action_receipt_mismatch', $mismatched['body']['error']);
        $this->assertArrayNotHasKey(ActionReceipt::FOLLOW_UP_FIELD, $mismatched['body']);
    }

    /**
     * The stored request shape of an original direct player line.
     *
     * @return array<string, mixed>
     */
    private function directLine(string $inputMode = 'standard'): array
    {
        $dialogue = [
            'speaker_rid' => '00000014',
            'input_mode' => $inputMode,
        ];
        if ($inputMode === 'standard') {
            $dialogue['text'] = 'I did it.';
        } else {
            $dialogue['observation'] = 'bounty_added';
        }

        return [
            'type' => 'dialogue.request',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'chain_id' => self::CHAIN,
            'gamets' => 10,
            'gametm' => 20,
            'dialogue' => $dialogue,
            'routing' => [
                'target_mode' => 'direct',
                'listener_rid' => self::OWNER,
                'source' => 'chim_nearest_npc',
            ],
            'location' => ['cell_rid' => '00012345'],
            'actors' => ['present' => [['rid' => self::OWNER]]],
        ];
    }

    /**
     * Builds a marked dialogue.action payload for one core action.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function payload(string $action, array $fields): array
    {
        return ActionReceipt::mark(DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            $action,
            $fields
        ));
    }

    /**
     * Queues one action message and returns its id and the generated request id.
     *
     * @param array<string, mixed> $payload
     * @return array{id: int, origin: string}
     */
    private function message(array $payload, bool $delivered = false, bool $cancel = false, bool $finish = true, ?DateTimeImmutable $expiresAt = null, array $request = []): array
    {
        $handler = new \Chim\Managers\MessageHandler\MessageHandler(
            new FakeMessageNotifier(),
            60,
            1024,
            fn (): DateTimeImmutable => $this->now
        );
        $request = $handler->createRequest('player', array_replace([
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
        ], $request), $this->now);
        $payload['origin_request_id'] = $request->requestId;
        $id = $handler->enqueue($request, DialogueActions::MESSAGE_TYPE, $expiresAt)->id;
        if ($finish) {
            $handler->complete($id, $payload);
            if ($cancel) {
                $handler->cancel($id);
            } elseif ($delivered) {
                $handler->getCompleted($id);
            }
        }

        return ['id' => $id, 'origin' => $request->requestId];
    }

    /**
     * Builds the worker's report for one queued action.
     *
     * @return array<string, mixed>
     */
    private function body(int $messageId, string $originRequestId, string $action, string $outcome, ?string $reason = null): array
    {
        $body = [
            'action_message_id' => $messageId,
            'origin_request_id' => $originRequestId,
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'playthrough_id' => self::PLAYTHROUGH,
            'owner_rid' => self::OWNER,
            'character_id' => 42,
            'action' => $action,
            'outcome' => $outcome,
        ];
        if ($reason !== null) {
            $body['reason'] = $reason;
        }

        return $body;
    }

    /**
     * Returns how many receipts are stored.
     */
    private function receiptCount(): int
    {
        return (int) Database::getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM core_action_receipt');
    }

    /**
     * Returns the outcome stored for one message.
     */
    private function storedOutcome(int $messageId): string
    {
        return (string) Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT outcome FROM core_action_receipt WHERE action_message_id = ?',
            [$messageId]
        );
    }

    /**
     * Returns a DBAL middleware that removes row-lock clauses, which SQLite does not know.
     */
    private static function withoutRowLocks(): Middleware
    {
        return new class implements Middleware {
            /** Wraps the SQLite driver so each connection it opens drops the lock clauses. */
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver) extends AbstractDriverMiddleware {
                    /** Opens the connection with every statement stripped of FOR SHARE, FOR UPDATE and FOR NO KEY UPDATE. */
                    public function connect(array $params): DriverConnection
                    {
                        return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                            /** Prepares the statement without its lock clause. */
                            public function prepare(string $sql): Statement
                            {
                                return parent::prepare((string) preg_replace('/\s+FOR (SHARE|UPDATE|NO KEY UPDATE)\b/i', '', $sql));
                            }

                            /** Runs the query without its lock clause. */
                            public function query(string $sql): Result
                            {
                                return parent::query((string) preg_replace('/\s+FOR (SHARE|UPDATE|NO KEY UPDATE)\b/i', '', $sql));
                            }
                        };
                    }
                };
            }
        };
    }
}
