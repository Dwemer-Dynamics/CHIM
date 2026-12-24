<?php

/**
 * Tests the receipt-bound bounty comment without a provider or a game.
 *
 * The receipt row and the one stored observe request are SQLite. The peer flag and the
 * prompt contract are checked beside that binding.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractActionReceipt;
use Chim\Core\Entities\Base\AbstractDialogueRequest;
use Chim\Core\Entities\Base\AbstractPlaythrough;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use Chim\Core\Entities\Base\AbstractTimelineControl;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\ArrestPlayerAction;
use Chim\Managers\ActionsManager\BountyFollowUp;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\ForgiveCrimeAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\InspectSurroundingsAction;
use Chim\Managers\ActionsManager\PayBountyAction;
use Chim\Managers\CharacterManager\GuardBountyObservation;
use InvalidArgumentException;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use DateTimeImmutable;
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
use PHPUnit\Framework\TestCase;

final class BountyFollowUpTest extends TestCase
{
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const OWNER = 'FF000D62';

    private DateTimeImmutable $now;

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
            $entityManager->getClassMetadata(AbstractDialogueRequest::class),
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

    public function testPayIsTerminalAndAddNamesOnlyTheGuardActions(): void
    {
        $pay = BountyFollowUp::replyShape(PayBountyAction::ACTION);
        $add = BountyFollowUp::replyShape(AddBountyAction::ACTION);

        $this->assertSame(PayBountyAction::followUp(), $pay['follow_up']);
        $this->assertArrayNotHasKey('actions', $pay);
        $this->assertArrayNotHasKey('rechat', $pay);
        $this->assertSame(BountyFollowUp::GUARD_ACTIONS, $add['actions']);
        $this->assertSame(
            [ForgiveCrimeAction::ACTION, AddBountyAction::ACTION, PayBountyAction::ACTION, 'arrest_player'],
            $add['actions']
        );
        foreach ([$pay['follow_up'], $add['follow_up']] as $prompt) {
            $this->assertStringNotContainsString('confiscat', strtolower($prompt));
            $this->assertStringNotContainsString('stolen', strtolower($prompt));
            $this->assertStringContainsString('Do not say that any item was taken.', $prompt);
        }
        $this->assertStringContainsString('one short confirmation', $pay['follow_up']);
        $this->assertStringContainsString('Do not offer another action.', $pay['follow_up']);
    }

    public function testServerTextComesFromTheTypedResult(): void
    {
        $added = BountyFollowUp::statement(AddBountyAction::ACTION, [
            'action' => AddBountyAction::ACTION,
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ]);
        $paid = BountyFollowUp::statement(PayBountyAction::ACTION, [
            'action' => PayBountyAction::ACTION,
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 25,
            ],
        ]);

        $this->assertSame(
            'You added 100 gold for theft. It was nonviolent. The faction is Skyrim.esm 00028170.',
            $added
        );
        $this->assertSame(
            'The player paid 25 gold. The bounty here is now zero. The faction is Skyrim.esm 00028170.',
            $paid
        );
        $this->assertStringNotContainsString('confiscat', strtolower((string) $paid));
        $this->assertStringNotContainsString('stolen', strtolower((string) $paid));
        $this->assertNull(BountyFollowUp::statement(PayBountyAction::ACTION, [
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 25,
            ],
            AddBountyAction::RESULT_FIELD => ['crime_type' => 'theft'],
        ]));
    }

    public function testAddCommentBindsAFreshGuardLineAndPayDoesNot(): void
    {
        $add = $this->observe(1, 'bounty_added');
        $pay = $this->observe(1, 'bounty_paid');
        $origin = BountyFollowUp::capabilityOrigin($add);
        $binding = BountyFollowUp::guardBinding($add);
        $cleared = $add;
        unset($cleared['dialogue']['observation']);

        $this->assertIsArray($origin);
        $this->assertTrue(ForgiveCrimeAction::sameTurn($origin, [
            'owner_rid' => self::OWNER,
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
        ], $add, self::PLAYTHROUGH));
        $this->assertTrue(BountyFollowUp::keepsGuardObservation($binding, $add));
        $this->assertTrue(BountyFollowUp::keepsGuardObservation($binding, $cleared));
        $this->assertNull(BountyFollowUp::capabilityOrigin($pay));
        $this->assertNull(BountyFollowUp::guardBinding($pay));
        $this->assertNull(BountyFollowUp::capabilityOrigin([
            'type' => 'dialogue.request',
            'dialogue' => ['text' => 'Hello.', 'input_mode' => 'standard', 'speaker_rid' => '00000014'],
            'routing' => ['target_mode' => 'direct', 'listener_rid' => self::OWNER, 'source' => 'chim_nearest_npc'],
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'playthrough_id' => self::PLAYTHROUGH,
            'gamets' => 1,
            'gametm' => 2,
        ]));
    }

    public function testBoundCommentMatchesTheStoredReceiptOnce(): void
    {
        $added = $this->store(AddBountyAction::ACTION, [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ], 'bounty_added');
        $paid = $this->store(PayBountyAction::ACTION, [
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 25,
            ],
        ], 'bounty_paid');
        $inspect = $this->store('inspect', [
            InspectAction::RESULT_FIELD => ['target_rid' => 'FF000123', 'target_name' => 'Wolf'],
        ], 'target_lost');

        $addComment = BountyFollowUp::boundAction($this->observe($added, 'bounty_added'), $this->now, 'bounty_added');
        $payComment = BountyFollowUp::boundAction($this->observe($paid, 'bounty_paid'), $this->now, 'bounty_paid');

        $this->assertIsArray($addComment);
        $this->assertSame(AddBountyAction::ACTION, $addComment['bounty_follow_up']);
        $this->assertSame(42, $addComment['character_id']);
        $this->assertSame(self::CHAIN, $addComment['chain_id']);
        $this->assertStringContainsString('100 gold for theft', $addComment['bounty_text']);
        $this->assertIsArray($payComment);
        $this->assertSame(PayBountyAction::ACTION, $payComment['bounty_follow_up']);
        $this->assertStringContainsString('now zero', $payComment['bounty_text']);
        $this->assertNull(BountyFollowUp::boundAction($this->observe($inspect, 'bounty_added'), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($added, 'bounty_paid'), $this->now, 'bounty_paid'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($added, 'bounty_added', [
            'chain_id' => '44444444-4444-4444-8444-444444444444',
        ]), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($added, 'bounty_added', [
            'session_id' => '44444444-4444-4444-8444-444444444444',
        ]), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($added, 'bounty_added', [
            'playthrough_id' => '44444444-4444-4444-8444-444444444444',
        ]), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($added, 'bounty_added', [
            'routing' => ['target_mode' => 'direct', 'listener_rid' => 'FF000099', 'source' => 'chim_nearest_npc'],
        ]), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction(
            $this->observe($added, 'bounty_added'),
            $this->now->modify('+121 seconds'),
            'bounty_added'
        ));

        $unpaid = $this->queue(PayBountyAction::ACTION, [
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 25,
            ],
        ]);
        ActionReceipt::record($this->body($unpaid, PayBountyAction::ACTION, 'unknown', 'not_observed'), $this->now);
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($unpaid['id'], 'bounty_paid'), $this->now, 'bounty_paid'));

        DialogueRequest::create(
            'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            $this->now,
            'dialogue.request',
            11,
            21,
            self::CHAIN,
            '00000014',
            self::OWNER,
            null,
            42,
            InspectAction::INPUT_MODE,
            [
                'dialogue' => ['input_mode' => InspectAction::INPUT_MODE],
                InspectAction::MESSAGE_FIELD => $added,
                'chain_id' => self::CHAIN,
            ],
            $this->now
        );
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($added, 'bounty_added'), $this->now, 'bounty_added'));
    }

    public function testAdmissionRequiresTheOriginalDirectLineAndRejectsChainedOrUngrantedReplays(): void
    {
        $fields = [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ];
        $voice = $this->store(AddBountyAction::ACTION, $fields, 'bounty_added', $this->directLine('voice'));
        $chained = $this->store(AddBountyAction::ACTION, $fields, 'bounty_added', $this->directLine(InspectAction::INPUT_MODE));
        $ungranted = $this->store(AddBountyAction::ACTION, $fields, 'bounty_added', [
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'chain_id' => self::CHAIN,
        ]);
        $otherOwner = $this->store(AddBountyAction::ACTION, $fields, 'bounty_added', $this->directLine('standard', 'FF000099'));

        $voiceComment = BountyFollowUp::boundAction($this->observe($voice, 'bounty_added'), $this->now, 'bounty_added');
        $this->assertIsArray($voiceComment);
        $this->assertSame(AddBountyAction::ACTION, $voiceComment['bounty_follow_up']);
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($chained, 'bounty_added'), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($ungranted, 'bounty_added'), $this->now, 'bounty_added'));
        $this->assertFalse(BountyFollowUp::boundAction($this->observe($otherOwner, 'bounty_added'), $this->now, 'bounty_added'));
    }

    public function testFreshGuardOffersAndReceiptsNeedTheCapturedOriginAndPayStaysTerminal(): void
    {
        $origin = [
            'owner_rid' => self::OWNER,
            'session_id' => self::SESSION,
            'chain_id' => self::CHAIN,
            'gamets' => 11,
            'gametm' => 21,
            'playthrough_id' => self::PLAYTHROUGH,
            'input_mode' => InspectAction::INPUT_MODE,
        ];

        $this->assertTrue(BountyFollowUp::offersFreshGuardActions($origin, AddBountyAction::ACTION, self::OWNER));
        $this->assertFalse(BountyFollowUp::offersFreshGuardActions(null, AddBountyAction::ACTION, self::OWNER));
        $this->assertFalse(BountyFollowUp::offersFreshGuardActions($origin, AddBountyAction::ACTION, 'FF000099'));
        $this->assertFalse(BountyFollowUp::offersFreshGuardActions($origin, AddBountyAction::ACTION, null));
        $this->assertFalse(BountyFollowUp::offersFreshGuardActions($origin, PayBountyAction::ACTION, self::OWNER));
        $pay = BountyFollowUp::replyShape(PayBountyAction::ACTION);
        $this->assertArrayNotHasKey('actions', $pay);
        $this->assertArrayNotHasKey('rechat', $pay);
    }

    public function testFenceReadsOnlyAReceiptBoundAddAndLeavesPayUntouched(): void
    {
        $fields = [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ];
        $added = $this->store(AddBountyAction::ACTION, $fields, 'bounty_added');
        $paid = $this->store(PayBountyAction::ACTION, [
            PayBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm', 'amount' => 25,
            ],
        ], 'bounty_paid');
        $add = $this->observe($added, 'bounty_added');
        $add[DialogueActions::CAPABILITY] = 1;
        $add[ActionReceipt::CAPABILITY] = 1;
        $add[ForgiveCrimeAction::CAPABILITY] = 1;
        $add[AddBountyAction::CAPABILITY] = 1;
        $add[PayBountyAction::CAPABILITY] = 2;
        $add[ArrestPlayerAction::CAPABILITY] = 1;
        $add[InspectSurroundingsAction::CAPABILITY] = 1;
        $add[GuardBountyObservation::FIELD] = [
            'is_guard' => true,
            'player_rid' => '00000014',
            'owner_rid' => self::OWNER,
            'session_id' => self::SESSION,
            'chain_id' => self::CHAIN,
            'gamets' => 11,
            'gametm' => 21,
            'total' => 100,
            'faction_rid' => '00028170',
            'faction_plugin' => 'Skyrim.esm',
        ];
        $pay = $this->observe($paid, 'bounty_paid', [
            DialogueActions::CAPABILITY => 1,
            GuardBountyObservation::FIELD => $add[GuardBountyObservation::FIELD],
        ]);

        $fenced = BountyFollowUp::fenceAddComment($add, $this->now);

        $this->assertIsArray($fenced);
        $this->assertSame(BountyFollowUp::capabilityOrigin($add), $fenced['dialogue_actions']);
        $this->assertSame($fenced['dialogue_actions'], $fenced['action_receipts']);
        $this->assertSame($fenced['dialogue_actions'], $fenced['forgive_crime']);
        $this->assertSame($fenced['dialogue_actions'], $fenced['add_bounty']);
        $this->assertNull($fenced['pay_bounty']);
        $this->assertSame($fenced['dialogue_actions'], $fenced['arrest_player']);
        $this->assertSame(self::OWNER, $fenced['guard_bounty']['owner_rid']);
        $this->assertSame(100, $fenced['guard_bounty']['total']);
        $this->assertArrayNotHasKey(DialogueActions::CAPABILITY, $fenced['body']);
        $this->assertArrayNotHasKey(ActionReceipt::CAPABILITY, $fenced['body']);
        $this->assertArrayNotHasKey(ForgiveCrimeAction::CAPABILITY, $fenced['body']);
        $this->assertArrayNotHasKey(AddBountyAction::CAPABILITY, $fenced['body']);
        $this->assertArrayNotHasKey(PayBountyAction::CAPABILITY, $fenced['body']);
        $this->assertArrayNotHasKey(ArrestPlayerAction::CAPABILITY, $fenced['body']);
        $this->assertArrayNotHasKey(GuardBountyObservation::FIELD, $fenced['body']);
        $this->assertSame(1, $fenced['body'][InspectSurroundingsAction::CAPABILITY]);
        $this->assertSame('bounty_added', $fenced['body']['dialogue']['observation']);
        $this->assertTrue(BountyFollowUp::keepsGuardObservation($fenced['guard_binding'], $fenced['body']));
        $this->assertNull(BountyFollowUp::fenceAddComment($pay, $this->now));
        $this->assertSame(1, $pay[DialogueActions::CAPABILITY]);
        $this->assertNull(BountyFollowUp::fenceAddComment($this->observe($added, 'bounty_added', [
            'chain_id' => '44444444-4444-4444-8444-444444444444',
            DialogueActions::CAPABILITY => 1,
        ]), $this->now));
    }

    public function testFenceRejectsAMalformedGuardOnTheReceiptBoundAdd(): void
    {
        $added = $this->store(AddBountyAction::ACTION, [
            AddBountyAction::RESULT_FIELD => [
                'faction_rid' => '00028170', 'faction_plugin' => 'Skyrim.esm',
                'crime_type' => 'theft', 'amount' => 100, 'violent' => false,
            ],
        ], 'bounty_added');
        $add = $this->observe($added, 'bounty_added');
        $add[GuardBountyObservation::FIELD] = [];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid guard bounty observation shape.');
        BountyFollowUp::fenceAddComment($add, $this->now);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function observe(int $messageId, string $token, array $overrides = []): array
    {
        $input = [
            'type' => 'dialogue.request',
            InspectAction::MESSAGE_FIELD => $messageId,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'chain_id' => self::CHAIN,
            'gamets' => 11,
            'gametm' => 21,
            'dialogue' => [
                'input_mode' => InspectAction::INPUT_MODE,
                'speaker_rid' => '00000014',
                'observation' => $token,
            ],
            'routing' => [
                'target_mode' => 'direct',
                'listener_rid' => self::OWNER,
                'source' => 'chim_nearest_npc',
            ],
        ];
        foreach ($overrides as $key => $value) {
            $input[$key] = $value;
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $request
     */
    private function store(string $action, array $fields, string $reason, ?array $request = null): int
    {
        $queued = $this->queue($action, $fields, $request);
        $saved = ActionReceipt::record($this->body($queued, $action, 'applied', $reason), $this->now);
        $this->assertSame('recorded', $saved['body']['status']);

        return $queued['id'];
    }

    /**
     * The stored request shape of an original direct player line.
     *
     * @return array<string, mixed>
     */
    private function directLine(string $inputMode = 'standard', string $owner = self::OWNER): array
    {
        $dialogue = [
            'speaker_rid' => '00000014',
            'input_mode' => $inputMode,
            'text' => 'I did it.',
        ];
        if ($inputMode === InspectAction::INPUT_MODE) {
            unset($dialogue['text']);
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
                'listener_rid' => $owner,
                'source' => 'chim_nearest_npc',
            ],
            'location' => ['cell_rid' => '00012345'],
            'actors' => ['present' => [['rid' => $owner]]],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed>|null $request
     * @return array{id: int, origin: string}
     */
    private function queue(string $action, array $fields, ?array $request = null): array
    {
        $handler = new MessageHandler(new FakeMessageNotifier(), 60, 1024, fn (): DateTimeImmutable => $this->now);
        $request = $handler->createRequest('player', $request ?? $this->directLine(), $this->now);
        $payload = ActionReceipt::mark(DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            $action,
            $fields
        ));
        $payload['origin_request_id'] = $request->requestId;
        $id = $handler->enqueue($request, DialogueActions::MESSAGE_TYPE)->id;
        $handler->complete($id, $payload);
        $handler->getCompleted($id);

        return ['id' => $id, 'origin' => $request->requestId];
    }

    /**
     * @param array{id: int, origin: string} $queued
     * @return array<string, mixed>
     */
    private function body(array $queued, string $action, string $outcome, string $reason): array
    {
        return [
            'action_message_id' => $queued['id'],
            'origin_request_id' => $queued['origin'],
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'playthrough_id' => self::PLAYTHROUGH,
            'owner_rid' => self::OWNER,
            'character_id' => 42,
            'action' => $action,
            'outcome' => $outcome,
            'reason' => $reason,
        ];
    }

    private static function withoutRowLocks(): Middleware
    {
        return new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver) extends AbstractDriverMiddleware {
                    public function connect(array $params): DriverConnection
                    {
                        return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                            public function prepare(string $sql): Statement
                            {
                                return parent::prepare((string) preg_replace('/\s+FOR (SHARE|UPDATE|NO KEY UPDATE)\b/i', '', $sql));
                            }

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
