<?php

/**
 * Tests Director scene line preparation and speaker audio names without a provider or a database.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DirectorSceneCatalog;
use Chim\Managers\ActionsManager\DirectorSceneLine;
use Chim\Managers\ActionsManager\DirectorScenePerformance;
use Chim\Managers\ActionsManager\DirectorSceneScript;
use Chim\Managers\ActionsManager\DirectorSceneSpeech;
use Chim\Managers\ActionsManager\FollowActorAction;
use Chim\Managers\ActionsManager\GiveGoldToAction;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\RentRoomAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use Chim\Managers\ActionsManager\ToastAction;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DirectorSceneLineTest extends TestCase
{
    private const PLAN = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const PLAYTHROUGH = '9c41d7a2-5e83-4b6f-8a10-7d2e4f9b3c58';
    private const SESSION = '11111111-1111-4111-8111-111111111111';
    private const REQUEST = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    /**
     * A skip is not a completion, and the posted object has no room for an outcome.
     */
    public function testASkipIsNotALineCompletion(): void
    {
        $wire = $this->wire();
        $wire['outcome'] = 'skipped';

        $this->expectException(InvalidArgumentException::class);
        DirectorSceneLine::parse($wire);
    }

    /**
     * The first spoken line publishes only the supported envelopes, with a receipt where that path already marks one.
     */
    public function testPreparationPublishesSupportedEnvelopesInOrder(): void
    {
        $checked = [];
        $prepared = DirectorSceneLine::preparation(
            $this->completion(),
            $this->document(),
            true,
            true,
            1681783040,
            2967478298665300,
            self::REQUEST,
            false,
            function (string $action) use (&$checked): bool {
                $checked[] = $action;

                return $action !== ToastAction::ACTION;
            }
        );

        $this->assertSame(200, $prepared['http']);
        $this->assertFalse($prepared['duplicate']);
        $this->assertSame(
            [SheatheWeaponAction::ACTION, ToastAction::ACTION, CompanionOrders::FOLLOW_ACTION],
            $checked
        );
        $this->assertSame(
            [SheatheWeaponAction::ACTION, CompanionOrders::FOLLOW_ACTION],
            array_column($prepared['actions'], 'action')
        );
        $sheathe = $prepared['actions'][0]['payload'];
        $this->assertSame('dialogue.action', $sheathe['type']);
        $this->assertSame(self::REQUEST, $sheathe['origin_request_id']);
        $this->assertSame(self::PLAN, $sheathe['chain_id']);
        $this->assertSame(self::SESSION, $sheathe['session_id']);
        $this->assertSame(1681783040, $sheathe['gamets']);
        $this->assertSame('FF000014', $sheathe['result']['owner_rid']);
        $this->assertSame(12, $sheathe['result']['character_id']);
        $this->assertTrue($sheathe['result']['sheathe_weapon']);
        $this->assertSame(1, $sheathe[ActionReceipt::MESSAGE_FIELD]);
        $this->assertArrayNotHasKey('command', $sheathe);
        $this->assertSame('follow', $prepared['actions'][1]['payload']['result']['companion_order']['verb']);
        $this->assertSame(1, $prepared['actions'][1]['payload'][ActionReceipt::MESSAGE_FIELD]);
    }

    /**
     * A marked go_to_sleep uses the existing companion sleep envelope. A disabled policy sends nothing.
     */
    public function testPreparationPublishesMarkedSleepForThisSpeaker(): void
    {
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            [
                ['token' => 'c1', 'order' => 1, 'rid' => 'FF000014', 'character_id' => 12, 'name' => 'Tonhir'],
                ['token' => 'c2', 'order' => 2, 'rid' => 'FF000015', 'character_id' => 13, 'name' => 'Bren'],
            ],
            ['c1' => [CompanionOrders::SLEEP_ACTION], 'c2' => [CompanionOrders::FOLLOW_ACTION]],
            [
                'lines' => [
                    ['speaker' => 'c1', 'listener' => 'c2', 'instruction' => 'I will rest.'],
                ],
                'actions' => [
                    ['speaker' => 'c1', 'after_line' => 1, 'action' => CompanionOrders::SLEEP_ACTION],
                ],
            ]
        );
        $plan['eligible'] = [
            [
                'rid' => 'FF000014',
                'character_id' => 12,
                'actions' => [CompanionOrders::SLEEP_ACTION],
            ],
            [
                'rid' => 'FF000015',
                'character_id' => 13,
                'actions' => [CompanionOrders::FOLLOW_ACTION],
            ],
        ];
        $published = DirectorSceneLine::preparation(
            $this->completion(),
            $plan,
            true,
            true,
            1681783040,
            2967478298665300,
            self::REQUEST,
            true,
            static fn (string $action): bool => $action === CompanionOrders::SLEEP_ACTION,
            true
        );
        $this->assertSame([CompanionOrders::SLEEP_ACTION], array_column($published['actions'], 'action'));
        $payload = $published['actions'][0]['payload'];
        $this->assertSame('dialogue.action', $payload['type']);
        $this->assertSame(1, $payload[ActionReceipt::MESSAGE_FIELD]);
        $this->assertSame(CompanionOrders::SLEEP_ACTION, $payload['result']['action']);
        $this->assertSame('sleep', $payload['result']['companion_order']['verb']);
        $this->assertSame(self::PLAN, $payload['result']['companion_order']['chain_id']);
        $this->assertSame('FF000014', $payload['result']['companion_order']['owner_rid']);
        $this->assertSame(12, $payload['result']['companion_order']['character_id']);
        $this->assertArrayNotHasKey('bed', $payload['result']);
        $withheld = DirectorSceneLine::preparation(
            $this->completion(),
            $plan,
            true,
            true,
            1681783040,
            2967478298665300,
            self::REQUEST,
            true,
            static fn (string $action): bool => true,
            false
        );
        $this->assertSame([], $withheld['actions']);
    }

    /**
     * A prepared line keeps the normalized follow and inspect envelopes, and drops a target that is no longer frozen.
     */
    public function testPreparationKeepsTargetedFieldsForThisActor(): void
    {
        $checked = [];
        $prepared = DirectorSceneLine::preparation(
            $this->completion(),
            $this->targetedDocument(),
            true,
            true,
            1681783040,
            2967478298665300,
            self::REQUEST,
            true,
            function (string $action) use (&$checked): bool {
                $checked[] = $action;

                return $action !== FollowActorAction::ACTION;
            }
        );

        $this->assertSame([SheatheWeaponAction::ACTION, FollowActorAction::ACTION, InspectAction::ACTION], $checked);
        $this->assertSame(
            [SheatheWeaponAction::ACTION, InspectAction::ACTION],
            array_column($prepared['actions'], 'action')
        );
        $inspect = $prepared['actions'][1]['payload'];
        $this->assertSame(self::PLAN, $inspect['chain_id']);
        $this->assertSame('FF000014', $inspect['result']['owner_rid']);
        $this->assertSame(12, $inspect['result']['character_id']);
        $this->assertSame(
            ['target_rid' => '00000014', 'target_name' => 'Prisoner'],
            $inspect['result'][InspectAction::RESULT_FIELD]
        );
        $this->assertArrayNotHasKey('action_target', $inspect['result']);
        $this->assertSame(1, $inspect[ActionReceipt::MESSAGE_FIELD]);

        $document = $this->targetedDocument();
        $document['actions'][1][DirectorSceneScript::STORED_FIELDS][FollowActorAction::RESULT_FIELD]['target_rid'] = 'FF000099';
        $changed = DirectorSceneLine::preparation(
            $this->completion(),
            $document,
            true,
            true,
            1681783040,
            1,
            self::REQUEST,
            true,
            static fn (): bool => true
        );
        $this->assertSame(
            [SheatheWeaponAction::ACTION, InspectAction::ACTION],
            array_column($changed['actions'], 'action')
        );
    }

    /**
     * A sealed rental publishes the existing room_offer and receipt, and a different fee publishes nothing.
     */
    public function testPreparationPublishesTheSealedRoomOffer(): void
    {
        $prepared = DirectorSceneLine::preparation(
            $this->completion(),
            $this->rentalDocument(),
            true,
            true,
            1681783040,
            2967478298665300,
            self::REQUEST,
            true,
            static fn (): bool => true
        );

        $this->assertSame([RentRoomAction::ACTION], array_column($prepared['actions'], 'action'));
        $payload = $prepared['actions'][0]['payload'];
        $this->assertSame(self::PLAN, $payload['chain_id']);
        $this->assertSame('FF000014', $payload['result']['owner_rid']);
        $this->assertSame(12, $payload['result']['character_id']);
        $this->assertSame('rent_room', $payload['result']['action']);
        $this->assertSame([
            'chain_id' => self::PLAN,
            'owner_rid' => 'FF000014',
            'character_id' => 12,
            'cost_gold' => 10,
        ], $payload['result'][RentRoomAction::RESULT_FIELD]);
        $this->assertSame(1, $payload[ActionReceipt::MESSAGE_FIELD]);
        $this->assertArrayNotHasKey('target_rid', $payload['result']);

        $changed = $this->rentalDocument();
        $changed['eligible'][0]['rent_fee'] = 25;
        $dropped = DirectorSceneLine::preparation(
            $this->completion(),
            $changed,
            true,
            true,
            1681783040,
            1,
            self::REQUEST,
            true,
            static fn (): bool => true
        );
        $this->assertSame([], $dropped['actions']);

        $delivered = DirectorSceneScript::withoutStoredFields($this->rentalDocument());
        $this->assertTrue(DirectorSceneLine::matchesDelivered($this->rentalDocument(), $delivered, $this->completion()));
        $tampered = $delivered;
        $tampered['actions'][0]['cost_gold'] = 25;
        $this->assertFalse(DirectorSceneLine::matchesDelivered($this->rentalDocument(), $tampered, $this->completion()));
        $targeted = $this->targetedDocument();
        $this->assertTrue(DirectorSceneLine::matchesDelivered(
            $targeted,
            DirectorSceneScript::withoutStoredFields($targeted),
            $this->completion(),
        ));
        $moved = $targeted;
        $moved['actions'][1]['target_rid'] = 'FF000099';
        $this->assertFalse(DirectorSceneLine::matchesDelivered(
            $targeted,
            DirectorSceneScript::withoutStoredFields($moved),
            $this->completion(),
        ));
    }

    /**
     * A repeat returns the stored messages and does not ask the live check again.
     */
    public function testARepeatDoesNotPrepareAgain(): void
    {
        $document = $this->document();
        $document['completions'] = [[
            'line' => 1,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'actions' => [['action' => SheatheWeaponAction::ACTION, 'message_id' => 16]],
        ]];

        $prepared = DirectorSceneLine::preparation(
            $this->completion(),
            $document,
            true,
            true,
            1681783040,
            1,
            self::REQUEST,
            true,
            static function (): bool {
                throw new RuntimeException('A repeat must not recheck or dispatch.');
            }
        );

        $this->assertSame(200, $prepared['http']);
        $this->assertTrue($prepared['duplicate']);
        $this->assertSame([['action' => SheatheWeaponAction::ACTION, 'message_id' => 16]], $prepared['actions']);
    }

    /**
     * Line 2 is refused until line 1 has been prepared, and a different speaker is refused.
     */
    public function testLinesStayInOrderForTheFrozenSpeaker(): void
    {
        $second = $this->completion();
        $second['line_index'] = 2;
        $second['speaker_rid'] = 'FF000015';
        $second['speaker_character_id'] = 13;
        $early = DirectorSceneLine::preparation(
            $second,
            $this->document(),
            true,
            true,
            1,
            1,
            self::REQUEST,
            true,
            static fn (): bool => true
        );
        $this->assertSame(409, $early['http']);

        $wrong = $this->completion();
        $wrong['speaker_character_id'] = 13;
        $mismatch = DirectorSceneLine::preparation(
            $wrong,
            $this->document(),
            true,
            true,
            1,
            1,
            self::REQUEST,
            true,
            static fn (): bool => true
        );
        $this->assertSame(409, $mismatch['http']);
        $this->assertSame(409, DirectorSceneLine::preparation(
            $this->completion(),
            $this->document(),
            false,
            true,
            1,
            1,
            self::REQUEST,
            true,
            static fn (): bool => true
        )['http']);
    }

    /**
     * Speaker audio uses the supplied synthesizer, and a bad or failed name stays text only.
     */
    public function testSpeakerAudioUsesTheNpcCacheName(): void
    {
        $plan = $this->document();
        unset($plan['eligible'], $plan['completions']);
        $voiced = DirectorSceneSpeech::attach($plan, static fn (array $speaker): array => [
            'cache_key' => hash('sha256', $speaker['text'] . '|' . $speaker['rid']) . '.wav',
            'audio_path' => '/tmp/hidden.wav',
            'audio_bytes' => 12,
            'from_cache' => false,
        ]);
        $this->assertSame(
            hash('sha256', 'I will.|FF000014') . '.wav',
            $voiced['lines'][0]['audio_file']
        );
        $this->assertArrayNotHasKey('audio_path', $voiced['lines'][0]);

        $silent = DirectorSceneSpeech::attach($plan, static function (): array {
            throw new RuntimeException('The provider is offline.');
        });
        $this->assertSame('', $silent['lines'][0]['audio_file']);

        $rejected = DirectorSceneSpeech::attach($plan, static fn (): array => [
            'cache_key' => '../secret.wav',
            'audio_path' => '/tmp/secret.wav',
            'audio_bytes' => 1,
            'from_cache' => false,
        ]);
        $this->assertSame('', $rejected['lines'][0]['audio_file']);
    }

    /**
     * @return array<string, mixed>
     */
    private function wire(): array
    {
        return [
            'type' => DirectorSceneLine::TYPE,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'chain_id' => self::PLAN,
            'plan_id' => self::PLAN,
            'line_index' => 1,
            'plan_message_id' => 15,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function completion(): array
    {
        return DirectorSceneLine::parse($this->wire());
    }

    /**
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            [
                ['token' => 'c1', 'order' => 1, 'rid' => 'FF000014', 'character_id' => 12, 'name' => 'Tonhir'],
                ['token' => 'c2', 'order' => 2, 'rid' => 'FF000015', 'character_id' => 13, 'name' => 'Bren'],
            ],
            [
                'c1' => [SheatheWeaponAction::ACTION, ToastAction::ACTION, CompanionOrders::FOLLOW_ACTION, CompanionOrders::WAIT_ACTION],
                'c2' => [],
            ],
            [
                'lines' => [
                    ['speaker' => 'c1', 'listener' => 'c2', 'instruction' => 'I will.'],
                    ['speaker' => 'c2', 'listener' => 'c1', 'instruction' => 'Look at the gate.'],
                ],
                'actions' => [
                    ['speaker' => 'c1', 'after_line' => 1, 'action' => SheatheWeaponAction::ACTION],
                    ['speaker' => 'c1', 'after_line' => 1, 'action' => ToastAction::ACTION],
                    ['speaker' => 'c1', 'after_line' => 1, 'action' => CompanionOrders::FOLLOW_ACTION],
                ],
            ]
        );
        $plan = DirectorScenePerformance::perform($plan, static fn (array $line): array => ['message' => $line['instruction']], 'Varek');
        $plan['actions'][] = [
            'after_line' => 1,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'action' => CompanionOrders::WAIT_ACTION,
        ];
        $plan['actions'][] = [
            'after_line' => 1,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'action' => GiveGoldToAction::ACTION,
        ];
        $plan['actions'][] = [
            'after_line' => 1,
            'speaker_rid' => 'FF000014',
            'speaker_character_id' => 12,
            'action' => 'command',
        ];
        $plan['eligible'] = [[
            'rid' => 'FF000014',
            'character_id' => 12,
            'actions' => [
                SheatheWeaponAction::ACTION,
                ToastAction::ACTION,
                CompanionOrders::FOLLOW_ACTION,
                CompanionOrders::WAIT_ACTION,
                GiveGoldToAction::ACTION,
                'command',
            ],
        ]];

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function targetedDocument(): array
    {
        $evidence = DirectorSceneCatalog::evidence(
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
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            [
                ['token' => 'c1', 'order' => 1, 'rid' => 'FF000014', 'character_id' => 12, 'name' => 'Tonhir'],
                ['token' => 'c2', 'order' => 2, 'rid' => 'FF000015', 'character_id' => 13, 'name' => 'Bren'],
            ],
            [
                'c1' => [SheatheWeaponAction::ACTION, FollowActorAction::ACTION, InspectAction::ACTION],
                'c2' => [],
            ],
            [
                'lines' => [
                    ['speaker' => 'c1', 'listener' => 'c2', 'instruction' => 'I will.'],
                ],
                'actions' => [
                    ['speaker' => 'c1', 'after_line' => 1, 'action' => SheatheWeaponAction::ACTION],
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
        $plan['eligible'] = [[
            'rid' => 'FF000014',
            'character_id' => 12,
            'actions' => [SheatheWeaponAction::ACTION, FollowActorAction::ACTION, InspectAction::ACTION],
            'candidates' => $evidence,
        ]];

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function rentalDocument(): array
    {
        $plan = DirectorSceneScript::assemble(
            self::PLAN,
            self::PLAYTHROUGH,
            self::SESSION,
            [
                ['token' => 'c1', 'order' => 1, 'rid' => 'FF000014', 'character_id' => 12, 'name' => 'Tonhir'],
                ['token' => 'c2', 'order' => 2, 'rid' => 'FF000015', 'character_id' => 13, 'name' => 'Bren'],
            ],
            ['c1' => [RentRoomAction::ACTION], 'c2' => []],
            [
                'lines' => [
                    ['speaker' => 'c1', 'listener' => 'c2', 'instruction' => 'I will.'],
                ],
                'actions' => [[
                    'speaker' => 'c1',
                    'after_line' => 1,
                    'action' => RentRoomAction::ACTION,
                ]],
            ],
            [],
            ['c1' => 10],
        );
        $plan['eligible'] = [[
            'rid' => 'FF000014',
            'character_id' => 12,
            'actions' => [RentRoomAction::ACTION],
            'rent_fee' => 10,
        ]];

        return $plan;
    }
}
