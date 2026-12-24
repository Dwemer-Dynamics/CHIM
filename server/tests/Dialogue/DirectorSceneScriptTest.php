<?php

/**
 * Tests the Director scene plan check and the frozen action list, without a model or a database.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Managers\ActionsManager\ActionDeclaration;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DirectorSceneCatalog;
use Chim\Managers\ActionsManager\DirectorScenePerformance;
use Chim\Managers\ActionsManager\DirectorSceneScript;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\RentRoomAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use Chim\Managers\DecisionManager\TypedChoice;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DirectorSceneScriptTest extends TestCase
{
    private const PLAN = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const PLAYTHROUGH = '9c41d7a2-5e83-4b6f-8a10-7d2e4f9b3c58';
    private const SESSION = '11111111-1111-4111-8111-111111111111';

    /**
     * A checked scene keeps admission order, binds both actors, and copies only the allowed action id.
     */
    public function testAssemblesAFrozenSceneInOrder(): void
    {
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            $this->cast(),
            ['c1' => [SheatheWeaponAction::ACTION], 'c2' => []],
            [
                'lines' => [
                    ['speaker' => 'c2', 'listener' => 'c1', 'instruction' => 'Look at the gate.'],
                    ['speaker' => 'c1', 'listener' => 'player', 'instruction' => 'I will.'],
                ],
                'actions' => [
                    ['speaker' => 'c1', 'after_line' => 2, 'action' => SheatheWeaponAction::ACTION],
                ],
            ],
        );

        $this->assertSame(DirectorSceneScript::SCHEMA, $plan['schema']);
        $this->assertSame([1, 2], array_column($plan['cast'], 'order'));
        $this->assertSame(['FF000014', 'FF000015'], array_column($plan['cast'], 'rid'));
        $this->assertSame(12, $plan['lines'][1]['speaker_character_id']);
        $this->assertSame('FF000014', $plan['lines'][1]['speaker_rid']);
        $this->assertNull($plan['lines'][1]['listener_rid']);
        $this->assertSame('player', $plan['lines'][1]['listener_name']);
        $this->assertSame([
            'after_line' => 2,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'action' => SheatheWeaponAction::ACTION,
        ], $plan['actions'][0]);
        $this->assertArrayNotHasKey('arguments', $plan['actions'][0]);
        $this->assertArrayNotHasKey('eligible', $plan);
    }

    public function testSceneActionsRequireAnAcceptedDecision(): void
    {
        $actions = [['speaker_rid' => 'FF000014', 'action' => SheatheWeaponAction::ACTION]];
        $service = new TypedChoice(decide: static function (string $state, string $instruction, array $criteria): array {
            self::assertStringNotContainsString('FF000014', $state);
            self::assertStringContainsString('Sheathe', $state);
            return ['o1' => 1.0, 'none' => 0.0];
        });
        $this->assertFalse(DirectorSceneScript::approvesActions($actions, $this->cast(), [], 'Sheathe the sword.', null));
        $this->assertTrue(DirectorSceneScript::approvesActions($actions, $this->cast(), [], 'Sheathe the sword.', $service));
        $this->assertFalse(DirectorSceneScript::approvesActions(
            $actions, $this->cast(), [], 'Sheathe the sword.', $service, static fn (): bool => true
        ));
    }

    /**
     * Each NPC's words replace its instruction, a failed line goes with its action, and a line to the player does not
     * end the scene. The game's copy has neither the instruction nor how the line is said.
     */
    public function testEachSpeakerPlaysItsInstruction(): void
    {
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            $this->cast(),
            ['c1' => [SheatheWeaponAction::ACTION], 'c2' => [SheatheWeaponAction::ACTION]],
            [
                'lines' => [
                    ['speaker' => 'c1', 'listener' => 'player', 'instruction' => 'Complains about the ankle.'],
                    ['speaker' => 'c1', 'listener' => 'c1', 'instruction' => 'The model fails here.'],
                    ['speaker' => 'c2', 'listener' => 'player', 'instruction' => 'Offers to come along.'],
                ],
                'actions' => [
                    ['speaker' => 'c1', 'after_line' => 2, 'action' => SheatheWeaponAction::ACTION],
                    ['speaker' => 'c2', 'after_line' => 3, 'action' => SheatheWeaponAction::ACTION],
                    ['speaker' => 'c1', 'after_line' => 3, 'action' => SheatheWeaponAction::ACTION],
                ],
            ],
        );
        $this->assertSame([2, 3, 2], array_column($plan['actions'], 'after_line'), 'An action goes to its own actor\'s line.');
        $this->assertNull($plan['lines'][1]['listener_rid'], 'A remark to oneself goes to the player.');
        $turns = [];
        $names = array_column($this->cast(), 'name');
        $played = DirectorScenePerformance::perform($plan, static function (array $line, array $said) use (&$turns, $names): ?array {
            $turns[] = DirectorScenePerformance::turn($line, $said, $names, 'Varek');
            return match ($line['line']) {
                1 => ['message' => "My ankle hurts.\nTake me home?", 'emotion' => 'pained', 'listener' => 'nobody'],
                2 => null,
                default => ['message' => 'I will come with you.'],
            };
        }, 'Varek');

        $this->assertNotNull($played);
        $this->assertSame(['My ankle hurts. Take me home?', 'I will come with you.'], array_column($played['lines'], 'text'));
        $this->assertSame([1, 2], array_column($played['lines'], 'line'));
        $this->assertSame([2], array_column($played['actions'], 'after_line'));
        $this->assertSame(['emotion' => 'pained'], $played['lines'][0][DirectorScenePerformance::DELIVERY]);
        $this->assertStringContainsString('"Complains about the ankle."', $turns[0]);
        $this->assertStringNotContainsString('My ankle hurts', $turns[0]);
        $this->assertStringContainsString('(to Varek (the player)): My ankle hurts. Take me home?', $turns[2]);
        $this->assertStringNotContainsString('Complains about the ankle', $turns[2]);

        $queued = DirectorSceneScript::withoutStoredFields($played);
        $this->assertArrayNotHasKey('instruction', $queued['lines'][0]);
        $this->assertArrayNotHasKey(DirectorScenePerformance::DELIVERY, $queued['lines'][0]);
        $this->assertNull(DirectorScenePerformance::perform($plan, static fn (): ?array => null, 'Varek'));
    }

    /**
     * An actor, an action, or a command field outside the frozen scene rejects the whole plan.
     */
    public function testRejectsAnInventedCastActionOrCommand(): void
    {
        $cast = $this->cast();
        $catalogs = ['c1' => [SheatheWeaponAction::ACTION], 'c2' => []];
        $lines = [['speaker' => 'c1', 'listener' => 'player', 'instruction' => 'Hold.']];

        $this->expectRejection($cast, $catalogs, [
            'lines' => [['speaker' => 'c3', 'listener' => 'player', 'instruction' => 'Hold.']],
            'actions' => [],
        ]);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $lines,
            'actions' => [['speaker' => 'c2', 'after_line' => 1, 'action' => SheatheWeaponAction::ACTION]],
        ]);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $lines,
            'actions' => [],
            'parameters' => ['command' => 'setstage'],
        ]);
    }

    /**
     * Offer flags select the existing argument-free actions and the Director companion orders.
     */
    public function testOfferFlagsUseTheExistingCatalog(): void
    {
        $this->assertSame(
            [SheatheWeaponAction::ACTION],
            DirectorSceneCatalog::namesFromOffers([SheatheWeaponAction::CAPABILITY => 1]),
        );
        $this->assertSame(
            [
                CompanionOrders::WAIT_ACTION,
                'end_order',
                CompanionOrders::SEAT_ACTION,
                SheatheWeaponAction::ACTION,
            ],
            DirectorSceneCatalog::namesFromOffers(
                [
                    CompanionOrders::CAPABILITY => 1,
                    CompanionOrders::SEAT_CAPABILITY => 1,
                    SheatheWeaponAction::CAPABILITY => 1,
                ],
                [CompanionOrders::FOLLOW_ACTION],
                ['enabled' => true, 'summary' => 'Stay where you are now.', 'description' => 'Wait.'],
            ),
        );
        $this->assertSame(
            \Chim\Managers\PluginManager\Api\ActionContract::EXECUTION_SERVER,
            DirectorSceneCatalog::refusedExecution(),
        );
    }

    /**
     * Sleep is admitted per actor only with companion orders, both integers, and an enabled policy.
     */
    public function testSleepIsAdmittedFromTheOwnerDeclaration(): void
    {
        $enabled = [
            'enabled' => true,
            'summary' => 'Take a nap in a nearby bed.',
            'description' => 'Only when the player explicitly asks you to sleep or take a nap now. You choose no bed; the game picks one.',
        ];
        $offers = [
            CompanionOrders::CAPABILITY => 1,
            CompanionOrders::SEAT_CAPABILITY => 1,
            CompanionOrders::SLEEP_CAPABILITY => 1,
            ActionReceipt::CAPABILITY => 1,
            SheatheWeaponAction::CAPABILITY => 1,
        ];
        $this->assertSame(ActionDeclaration::SCENE_ARGUMENT_FREE, ActionRegistry::find(SheatheWeaponAction::ACTION)?->sceneAdmission);
        $this->assertSame(ActionDeclaration::SCENE_TYPED_TARGET, ActionRegistry::find(FollowActorAction::ACTION)?->sceneAdmission);
        $this->assertSame(ActionDeclaration::SCENE_CONFIRMATION, ActionRegistry::find(RentRoomAction::ACTION)?->sceneAdmission);
        $this->assertSame(ActionDeclaration::SCENE_NONE, ActionRegistry::find(CompanionOrders::SLEEP_ACTION)?->sceneAdmission);
        $this->assertSame(
            [
                CompanionOrders::WAIT_ACTION,
                'end_order',
                CompanionOrders::SEAT_ACTION,
                CompanionOrders::SLEEP_ACTION,
                SheatheWeaponAction::ACTION,
            ],
            DirectorSceneCatalog::namesFromOffers($offers, [CompanionOrders::FOLLOW_ACTION], [
                'enabled' => true,
                'summary' => 'Stay where you are now.',
                'description' => 'Wait.',
            ], $enabled),
        );
        $this->assertSame(
            [
                CompanionOrders::FOLLOW_ACTION,
                CompanionOrders::WAIT_ACTION,
                'end_order',
                CompanionOrders::SEAT_ACTION,
                SheatheWeaponAction::ACTION,
            ],
            DirectorSceneCatalog::namesFromOffers($offers, [], [
                'enabled' => true,
                'summary' => 'Stay where you are now.',
                'description' => 'Wait.',
            ], ['enabled' => false, 'summary' => 'Take a nap in a nearby bed.', 'description' => 'Sleep.']),
        );
        $this->assertNotContains(
            CompanionOrders::SLEEP_ACTION,
            DirectorSceneCatalog::namesFromOffers([CompanionOrders::CAPABILITY => 1]),
        );
        $this->expectException(InvalidArgumentException::class);
        DirectorSceneCatalog::namesFromOffers([
            CompanionOrders::SLEEP_CAPABILITY => 1,
            ActionReceipt::CAPABILITY => 1,
        ]);
    }

    /**
     * A follow or inspect flag without grounded rows is not advertised. Bad target shapes are refused.
     */
    public function testTargetedOffersNeedThisActorsFrozenRows(): void
    {
        $this->assertSame([], DirectorSceneCatalog::namesFromOffers([]));
        $this->assertSame(
            [],
            DirectorSceneCatalog::namesFromOffers([FollowActorAction::CAPABILITY => 1, InspectAction::ACTION => 1]),
        );
        $this->assertSame(
            [],
            DirectorSceneCatalog::evidence([FollowActorAction::CAPABILITY => 1], null, 'FF000014'),
        );
        $offers = [FollowActorAction::CAPABILITY => 1, InspectAction::ACTION => 1];
        $evidence = DirectorSceneCatalog::evidence($offers, [
            FollowActorAction::CAPABILITY => [[
                'rid' => 'FF000015',
                'name' => 'Bren',
                'player' => false,
                'distance' => 40,
            ]],
            InspectAction::ACTION => [[
                'rid' => '00000014',
                'name' => 'Prisoner',
                'dead' => false,
            ]],
        ], 'FF000014');
        $this->assertSame([['rid' => 'FF000015', 'name' => 'Bren']], $evidence[FollowActorAction::ACTION]);
        $this->assertSame(
            [['rid' => '00000014', 'name' => 'Prisoner', 'dead' => false]],
            $evidence[InspectAction::ACTION],
        );
        $this->assertSame(
            [],
            DirectorSceneCatalog::evidence(
                [InspectAction::ACTION => 1],
                [InspectAction::ACTION => [['rid' => 'FF000014', 'name' => 'Tonhir', 'dead' => false]]],
                'FF000014',
            ),
        );
        try {
            DirectorSceneCatalog::evidence(
                [],
                [FollowActorAction::CAPABILITY => []],
                'FF000014',
            );
            $this->fail('Targets were accepted without the scene offer.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        try {
            DirectorSceneCatalog::evidence(
                [FollowActorAction::CAPABILITY => 1],
                [FollowActorAction::CAPABILITY => ['Bren']],
                'FF000014',
            );
            $this->fail('A follow target list of the wrong type was accepted.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    /**
     * Targeted actions keep normalized fields on the stored plan and off the queued action.
     */
    public function testTargetedActionsMapToTheExistingDispatchFields(): void
    {
        $evidence = $this->evidence();
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            $this->cast(),
            [
                'c1' => [SheatheWeaponAction::ACTION, FollowActorAction::ACTION, InspectAction::ACTION],
                'c2' => [],
            ],
            [
                'lines' => [
                    ['speaker' => 'c1', 'listener' => 'player', 'instruction' => 'Stay with Bren.'],
                ],
                'actions' => [
                    [
                        'speaker' => 'c1',
                        'after_line' => 1,
                        'action' => FollowActorAction::ACTION,
                        'arguments' => ['target' => 'Bren'],
                    ],
                    [
                        'speaker' => 'c1',
                        'after_line' => 1,
                        'action' => InspectAction::ACTION,
                        'arguments' => ['target' => 'Prisoner'],
                    ],
                ],
            ],
            ['c1' => $evidence],
        );

        $this->assertSame(self::PLAN, $plan['chain_id']);
        $this->assertSame(
            [FollowActorAction::RESULT_FIELD => ['target_rid' => 'FF000015']],
            $plan['actions'][0][DirectorSceneScript::STORED_FIELDS],
        );
        $this->assertSame(
            [InspectAction::RESULT_FIELD => ['target_rid' => '00000014', 'target_name' => 'Prisoner']],
            $plan['actions'][1][DirectorSceneScript::STORED_FIELDS],
        );
        $queued = DirectorSceneScript::withoutStoredFields($plan);
        $this->assertSame([
            'after_line' => 1,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'action' => FollowActorAction::ACTION,
            'target_rid' => 'FF000015',
        ], $queued['actions'][0]);
        $this->assertArrayNotHasKey(DirectorSceneScript::STORED_FIELDS, $queued['actions'][1]);
        $this->assertArrayHasKey(DirectorSceneScript::STORED_FIELDS, $plan['actions'][0]);
        $free = DirectorSceneScript::responseSchema(['c1', 'c2'], [SheatheWeaponAction::ACTION]);
        $this->assertArrayNotHasKey('arguments', $free['schema']['properties']['actions']['items']['properties']);
        $typed = DirectorSceneScript::responseSchema(
            ['c1', 'c2'],
            [SheatheWeaponAction::ACTION, FollowActorAction::ACTION],
            [FollowActorAction::ACTION => ['c1']],
        );
        $this->assertSame(['c1'], $typed['schema']['properties']['actions']['items']['anyOf'][1]['properties']['speaker']['enum']);
    }

    /**
     * Unknown arguments, the wrong type, a missing target, and another actor's target reject the plan.
     */
    public function testTargetedArgumentsAreRejectedBeforePublication(): void
    {
        $cast = $this->cast();
        $catalogs = [
            'c1' => [SheatheWeaponAction::ACTION, FollowActorAction::ACTION, InspectAction::ACTION],
            'c2' => [InspectAction::ACTION],
        ];
        $evidence = ['c1' => $this->evidence(), 'c2' => [
            InspectAction::ACTION => [['rid' => 'FF000099', 'name' => 'Wolf', 'dead' => true]],
        ]];
        $line = [['speaker' => 'c1', 'listener' => 'c2', 'instruction' => 'Look.']];
        $this->expectRejection($cast, $catalogs, [
            'lines' => $line,
            'actions' => [[
                'speaker' => 'c1',
                'after_line' => 1,
                'action' => SheatheWeaponAction::ACTION,
                'arguments' => ['target' => 'Bren'],
            ]],
        ], $evidence);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $line,
            'actions' => [[
                'speaker' => 'c1',
                'after_line' => 1,
                'action' => FollowActorAction::ACTION,
                'arguments' => ['target' => 'Bren', 'item' => 'sword'],
            ]],
        ], $evidence);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $line,
            'actions' => [[
                'speaker' => 'c1',
                'after_line' => 1,
                'action' => FollowActorAction::ACTION,
                'arguments' => ['target' => 12],
            ]],
        ], $evidence);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $line,
            'actions' => [[
                'speaker' => 'c1',
                'after_line' => 1,
                'action' => InspectAction::ACTION,
            ]],
        ], $evidence);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $line,
            'actions' => [[
                'speaker' => 'c1',
                'after_line' => 1,
                'action' => FollowActorAction::ACTION,
                'arguments' => ['target' => 'Wolf'],
            ]],
        ], $evidence);
        $this->expectRejection($cast, $catalogs, [
            'lines' => [
                ['speaker' => 'c1', 'listener' => 'c2', 'instruction' => 'Look.'],
                ['speaker' => 'c2', 'listener' => 'c1', 'instruction' => 'I see Bren.'],
            ],
            'actions' => [[
                'speaker' => 'c2',
                'after_line' => 2,
                'action' => InspectAction::ACTION,
                'arguments' => ['target' => 'Prisoner'],
            ]],
        ], $evidence);
        $this->expectRejection($cast, $catalogs, [
            'lines' => $line,
            'actions' => [[
                'speaker' => 'c2',
                'after_line' => 1,
                'action' => FollowActorAction::ACTION,
                'arguments' => ['target' => 'Bren'],
            ]],
        ], $evidence);
    }

    /**
     * rent_room is named from its registered declaration only when a sealed fee is supplied.
     * A sale flag is refused: that confirmation stays on a direct dialogue request.
     */
    public function testRentRoomUsesTheSealedFeeAndTradingStaysOffTheScene(): void
    {
        $this->assertSame(
            [RentRoomAction::ACTION],
            DirectorSceneCatalog::namesFromOffers([RentRoomAction::CAPABILITY => 1]),
        );
        $this->assertSame(
            [],
            DirectorSceneCatalog::freeze('playthrough', 12, 1, [RentRoomAction::CAPABILITY => 1]),
        );
        $this->assertSame(
            [RentRoomAction::ACTION],
            DirectorSceneCatalog::freeze('playthrough', 12, 1, [RentRoomAction::CAPABILITY => 1], [], 10),
        );
        $this->assertSame(
            [],
            DirectorSceneCatalog::freeze('playthrough', 12, 1, [], [], 10),
        );
        try {
            DirectorSceneCatalog::namesFromOffers([ConfirmedTrading::TWO_STEP_CAPABILITY => 1]);
            $this->fail('A two-step sale was offered on a Director scene.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            $this->cast(),
            ['c1' => [RentRoomAction::ACTION, SheatheWeaponAction::ACTION], 'c2' => []],
            [
                'lines' => [['speaker' => 'c1', 'listener' => 'player', 'instruction' => 'The room is ready.']],
                'actions' => [[
                    'speaker' => 'c1',
                    'after_line' => 1,
                    'action' => RentRoomAction::ACTION,
                ]],
            ],
            [],
            ['c1' => 10],
        );
        $quote = [
            'chain_id' => self::PLAN,
            'owner_rid' => 'FF000014',
            'character_id' => 12,
            'cost_gold' => 10,
        ];
        $this->assertSame($quote, RentRoomAction::sealed(
            ['chain_id' => self::PLAN, 'owner_rid' => 'FF000014'],
            12,
            10,
        ));
        $this->assertSame(
            [RentRoomAction::RESULT_FIELD => $quote],
            $plan['actions'][0][DirectorSceneScript::STORED_FIELDS],
        );
        $queued = DirectorSceneScript::withoutStoredFields($plan);
        $this->assertSame([
            'after_line' => 1,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'action' => RentRoomAction::ACTION,
            'cost_gold' => 10,
        ], $queued['actions'][0]);
        $this->assertArrayNotHasKey('target_rid', $queued['actions'][0]);
        $this->assertArrayNotHasKey(DirectorSceneScript::STORED_FIELDS, $queued['actions'][0]);

        $this->expectRejection($this->cast(), ['c1' => [RentRoomAction::ACTION], 'c2' => []], [
            'lines' => [['speaker' => 'c1', 'listener' => 'player', 'instruction' => 'The room is ready.']],
            'actions' => [[
                'speaker' => 'c1',
                'after_line' => 1,
                'action' => RentRoomAction::ACTION,
                'arguments' => ['target' => 'bed'],
            ]],
        ], [], ['c1' => 10]);
        $free = DirectorSceneScript::responseSchema(
            ['c1', 'c2'],
            [RentRoomAction::ACTION, SheatheWeaponAction::ACTION],
        );
        $this->assertSame(
            [RentRoomAction::ACTION, SheatheWeaponAction::ACTION],
            $free['schema']['properties']['actions']['items']['properties']['action']['enum'],
        );
        $this->assertArrayNotHasKey('arguments', $free['schema']['properties']['actions']['items']['properties']);
    }

    /**
     * A flag this route cannot check, or a seat offer without companion orders, is refused.
     */
    public function testUnknownOffersAreRefused(): void
    {
        try {
            DirectorSceneCatalog::namesFromOffers(['give_gold_to' => 1]);
            $this->fail('A parameterized action was offered.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        try {
            DirectorSceneCatalog::namesFromOffers([CompanionOrders::SEAT_CAPABILITY => 1]);
            $this->fail('Sit was offered without companion orders.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    /**
     * @param list<array{token: string, order: int, rid: string, character_id: int, name: string}> $cast
     * @param array<string, list<string>> $catalogs
     * @param array<string, mixed> $model
     * @param array<string, array<string, list<array<string, mixed>>>> $evidence
     * @param array<string, int> $sealedFees
     */
    private function expectRejection(array $cast, array $catalogs, array $model, array $evidence = [], array $sealedFees = []): void
    {
        try {
            DirectorSceneScript::assemble(
                self::PLAN,
                self::PLAYTHROUGH,
                self::SESSION,
                $cast,
                $catalogs,
                $model,
                $evidence,
                $sealedFees,
            );
            $this->fail('The scene was published.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function evidence(): array
    {
        return DirectorSceneCatalog::evidence(
            [FollowActorAction::CAPABILITY => 1, InspectAction::ACTION => 1],
            [
                FollowActorAction::CAPABILITY => [[
                    'rid' => 'FF000015',
                    'name' => 'Bren',
                    'player' => false,
                    'distance' => 40,
                ]],
                InspectAction::ACTION => [[
                    'rid' => '00000014',
                    'name' => 'Prisoner',
                    'dead' => false,
                ]],
            ],
            'FF000014',
        );
    }

    /**
     * @return list<array{token: string, order: int, rid: string, character_id: int, name: string}>
     */
    private function cast(): array
    {
        return [
            ['token' => 'c1', 'order' => 1, 'rid' => 'FF000014', 'character_id' => 12, 'name' => 'Tonhir'],
            ['token' => 'c2', 'order' => 2, 'rid' => 'FF000015', 'character_id' => 13, 'name' => 'Bren'],
        ];
    }
}
