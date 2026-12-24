<?php

/**
 * Proves bgl.encounter.observe pairing from disposable payloads. No database, socket, or game.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Managers\BglManager\BglEncounterBroker;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Closure;
use PHPUnit\Framework\TestCase;

final class BglEncounterBrokerTest extends TestCase
{
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OTHER_SESSION = '33333333-3333-4333-8333-333333333333';
    private const GAMETS = 4166667;

    public function testAcceptedSampleEchoesTheScopeAndKeepsOnlyReliableFacts(): void
    {
        $roster = [
            ['plugin' => 'skyrim.esm', 'refid' => '0001A696', 'rid' => '0001A696'],
            ['plugin' => 'skyrim.esm', 'refid' => '00013BAB', 'rid' => '00013BAB'],
            ['plugin' => 'dawnguard.esm', 'refid' => '0001A696', 'rid' => '0201A696'],
        ];
        $calls = [];
        $reads = ['scope' => 0, 'roster' => 0];
        $result = $this->broker([$this->scope()], [$roster], $calls, $reads, function (array $params) use ($roster): array {
            $reply = $this->faithful($params, $roster);
            $reply['actors'][1] = [
                'plugin' => $params['actors'][1]['plugin'],
                'refid' => $params['actors'][1]['refid'],
                'status' => 'missing',
                'reason' => 'not_found',
            ];
            $reply['actors'][2] = [
                'plugin' => $params['actors'][2]['plugin'],
                'refid' => $params['actors'][2]['refid'],
                'status' => 'unavailable',
                'reason' => 'disabled',
            ];

            return $reply;
        })(self::PLAYTHROUGH, self::SESSION);

        self::assertSame(BglEncounterBroker::METHOD, $calls[0]['method']);
        self::assertSame(BglEncounterBroker::GAME_TIMEOUT_MS, $calls[0]['timeout_ms']);
        self::assertSame(
            ['playthrough_id', 'session_id', 'request_id', 'actors'],
            array_keys($calls[0]['params'])
        );
        self::assertSame([
            ['plugin' => 'skyrim.esm', 'refid' => '0001A696'],
            ['plugin' => 'skyrim.esm', 'refid' => '00013BAB'],
            ['plugin' => 'dawnguard.esm', 'refid' => '0001A696'],
        ], $calls[0]['params']['actors']);
        self::assertArrayNotHasKey('rid', $calls[0]['params']['actors'][0]);
        self::assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
            $calls[0]['params']['request_id']
        );
        self::assertSame(2, $reads['scope']);
        self::assertSame(2, $reads['roster']);
        self::assertSame([
            'state' => BglEncounterBroker::ACCEPTED,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'request_id' => $calls[0]['params']['request_id'],
            'gamets' => self::GAMETS,
            'actors' => [
                $this->keptLiving('skyrim.esm', '0001A696', '0001A696'),
                [
                    'plugin' => 'skyrim.esm',
                    'refid' => '00013BAB',
                    'status' => 'missing',
                    'reason' => 'not_found',
                ],
                [
                    'plugin' => 'dawnguard.esm',
                    'refid' => '0001A696',
                    'status' => 'unavailable',
                    'reason' => 'disabled',
                ],
            ],
        ], $result);
        self::assertArrayNotHasKey('stamina', $result['actors'][0]);
        self::assertArrayNotHasKey('magicka', $result['actors'][0]);
        self::assertArrayNotHasKey('is_dead', $result['actors'][1]);
        self::assertArrayNotHasKey('inventory', $result['actors'][1]);
        self::assertArrayNotHasKey('rid', $result['actors'][2]);
        foreach (['admitted', 'queued', 'executed', 'nearby', 'preferences', 'membership'] as $key) {
            self::assertArrayNotHasKey($key, $result);
        }
    }

    public function testOmittedFactsStayOmittedAndALightRuntimeIdMustMatch(): void
    {
        $fish = ['plugin' => 'ccbgssse001-fish.esm', 'refid' => '00000ABC', 'rid' => 'FE001ABC'];
        $dead = $this->observeFixture([$fish], function (array $reply): array {
            $row = &$reply['actors'][0];
            $row['is_dead'] = true;
            unset($row['is_essential'], $row['is_protected'], $row['level'], $row['health'], $row['equipment']);
            unset($row['inventory']['gold']);
            $row['inventory']['truncated'] = true;
            $row['inventory']['items'] = [[
                'plugin' => 'Skyrim.esm',
                'base_id' => '0003EADD',
                'name' => 'Health Potion',
                'count' => 1,
                'equipped' => false,
                'type' => 'ALCH',
            ]];

            return $reply;
        });
        self::assertSame(BglEncounterBroker::ACCEPTED, $dead['result']['state']);
        $actor = $dead['result']['actors'][0];
        self::assertSame('FE001ABC', $actor['rid']);
        self::assertSame('00000ABC', $actor['refid']);
        self::assertTrue($actor['is_dead']);
        self::assertTrue($actor['inventory']['truncated']);
        self::assertArrayNotHasKey('gold', $actor['inventory']);
        self::assertArrayNotHasKey('equipment', $actor);
        self::assertArrayNotHasKey('health', $actor);
        self::assertArrayNotHasKey('level', $actor);
        self::assertArrayNotHasKey('is_essential', $actor);
        self::assertArrayNotHasKey('is_protected', $actor);
        self::assertSame('skyrim.esm', $actor['inventory']['items'][0]['plugin']);

        $protection = $this->observeFixture($this->one(), function (array $reply): array {
            unset($reply['actors'][0]['is_protected'], $reply['actors'][0]['equipment']);

            return $reply;
        });
        self::assertSame(BglEncounterBroker::ACCEPTED, $protection['result']['state']);
        self::assertFalse($protection['result']['actors'][0]['is_essential']);
        self::assertArrayNotHasKey('is_protected', $protection['result']['actors'][0]);
        self::assertArrayNotHasKey('equipment', $protection['result']['actors'][0]);
        self::assertTrue($protection['result']['actors'][0]['inventory']['items'][0]['equipped']);

        $named = $this->observeFixture($this->one(), function (array $reply): array {
            $reply['actors'][0]['inventory']['items'][0]['name'] = str_repeat('A', BglEncounterBroker::NAME_BYTES);

            return $reply;
        });
        self::assertSame(BglEncounterBroker::ACCEPTED, $named['result']['state']);
        self::assertSame(BglEncounterBroker::NAME_BYTES, strlen($named['result']['actors'][0]['inventory']['items'][0]['name']));

        $full = $this->observeFixture($this->one(), function (array $reply): array {
            $items = [];
            $worn = [];
            for ($index = 1; $index <= BglEncounterBroker::STACK_LIMIT; $index++) {
                $name = str_repeat('A', BglEncounterBroker::NAME_BYTES);
                $base = sprintf('00%06X', $index);
                $items[] = [
                    'plugin' => 'Skyrim.esm', 'base_id' => $base, 'name' => $name, 'count' => 1,
                    'equipped' => true, 'type' => 'WEAP', 'value' => 25,
                ];
                $worn[] = [
                    'plugin' => 'Skyrim.esm', 'base_id' => $base, 'count' => 1,
                    'type' => 'WEAP', 'value' => 25,
                ];
            }
            $reply['actors'][0]['inventory']['items'] = $items;
            $reply['actors'][0]['equipment'] = $worn;

            return $reply;
        });
        self::assertSame(BglEncounterBroker::ACCEPTED, $full['result']['state']);
        self::assertCount(BglEncounterBroker::STACK_LIMIT, $full['result']['actors'][0]['equipment']);

        $six = [];
        for ($index = 1; $index <= BglEncounterBroker::MAX_ACTORS; $index++) {
            $six[] = ['plugin' => 'skyrim.esm', 'refid' => sprintf('00%06X', 0x1000 + $index), 'rid' => sprintf('00%06X', 0x1000 + $index)];
        }
        $party = $this->observeFixture($six);
        self::assertSame(BglEncounterBroker::ACCEPTED, $party['result']['state']);
        self::assertCount(BglEncounterBroker::MAX_ACTORS, $party['result']['actors']);
        self::assertCount(BglEncounterBroker::MAX_ACTORS, $party['calls'][0]['params']['actors']);
        self::assertSame('00001006', $party['result']['actors'][5]['refid']);
    }

    public function testEachReadMintsItsOwnRequestId(): void
    {
        $first = $this->observeFixture($this->one());
        $second = $this->observeFixture($this->one());
        self::assertNotSame($first['calls'][0]['params']['request_id'], $second['calls'][0]['params']['request_id']);
    }

    public function testTheRosterBindingIsRefusedBeforeTheGameIsAsked(): void
    {
        $actor = $this->one()[0];
        $seventh = [];
        for ($index = 1; $index <= 7; $index++) {
            $seventh[] = ['plugin' => 'skyrim.esm', 'refid' => sprintf('00%06X', $index), 'rid' => sprintf('00%06X', $index)];
        }
        $cases = [
            'missing' => [null, BglEncounterBroker::NOT_FOUND],
            'empty' => [[], BglEncounterBroker::INVALID_ROSTER],
            'seventh' => [$seventh, BglEncounterBroker::INVALID_ROSTER],
            'duplicate' => [[$actor, $actor], BglEncounterBroker::INVALID_ROSTER],
            'player ref' => [[ ['plugin' => 'skyrim.esm', 'refid' => '00000014', 'rid' => '00000014'] ], BglEncounterBroker::INVALID_ROSTER],
            'reported case' => [[ ['plugin' => 'Skyrim.esm', 'refid' => '0001A696', 'rid' => '0001A696'] ], BglEncounterBroker::INVALID_ROSTER],
            'path' => [[ ['plugin' => 'Data/Skyrim.esm', 'refid' => '0001A696', 'rid' => '0001A696'] ], BglEncounterBroker::INVALID_ROSTER],
            'lowercase ref' => [[ ['plugin' => 'skyrim.esm', 'refid' => '0001a696', 'rid' => '0001A696'] ], BglEncounterBroker::INVALID_ROSTER],
            'short rid' => [[ ['plugin' => 'skyrim.esm', 'refid' => '0001A696', 'rid' => '14'] ], BglEncounterBroker::INVALID_ROSTER],
            'runtime rid' => [[ ['plugin' => 'skyrim.esm', 'refid' => '0001A696', 'rid' => 'FF000123'] ], BglEncounterBroker::INVALID_ROSTER],
            'other local' => [[ ['plugin' => 'skyrim.esm', 'refid' => '0001A696', 'rid' => '0001A697'] ], BglEncounterBroker::INVALID_ROSTER],
            'preference' => [[ $actor + ['participate' => true] ], BglEncounterBroker::INVALID_ROSTER],
        ];
        foreach ($cases as $label => [$roster, $reason]) {
            $ran = $this->observeFixture(is_array($roster) || $roster === null ? $roster : [], null, $roster);
            self::assertSame([], $ran['calls'], $label);
            self::assertSame(BglEncounterBroker::UNAVAILABLE, $ran['result']['state'], $label);
            self::assertSame($reason, $ran['result']['reason'], $label);
            self::assertArrayNotHasKey('actors', $ran['result'], $label);
        }

        $calls = [];
        $reads = ['scope' => 0, 'roster' => 0];
        $result = $this->broker([$this->scope()], [$this->one()], $calls, $reads)(
            'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA',
            self::SESSION
        );
        self::assertSame([], $calls);
        self::assertSame(0, $reads['scope']);
        self::assertSame(['state' => BglEncounterBroker::UNAVAILABLE, 'reason' => BglEncounterBroker::INVALID_REPLY], $result);
    }

    public function testOnlyTheCurrentLoadIsAsked(): void
    {
        $cases = [
            'other session' => [[$this->scope(self::OTHER_SESSION)]],
            'no scope' => [[null]],
            'clock not ready' => [[$this->scope(self::SESSION, 0)]],
            'negative clock' => [[$this->scope(self::SESSION, -1)]],
            'nearby proof' => [[$this->scope() + ['nearby' => true]]],
        ];
        foreach ($cases as $label => [$scopes]) {
            $calls = [];
            $reads = ['scope' => 0, 'roster' => 0];
            $result = $this->broker($scopes, [$this->one()], $calls, $reads)(self::PLAYTHROUGH, self::SESSION);
            self::assertSame([], $calls, $label);
            self::assertSame(['state' => BglEncounterBroker::INACTIVE], $result, $label);
            self::assertSame(0, $reads['roster'], $label);
        }
    }

    public function testAFaithfulPayloadIsTheBaselineForRefusal(): void
    {
        $ran = $this->observeFixture($this->one());
        self::assertSame(BglEncounterBroker::ACCEPTED, $ran['result']['state']);
        self::assertSame('skyrim.esm', $ran['calls'][0]['params']['actors'][0]['plugin']);
        self::assertSame('skyrim.esm', $ran['result']['actors'][0]['plugin']);
        self::assertFalse($ran['result']['actors'][0]['is_dead']);
        self::assertSame(15, $ran['result']['actors'][0]['inventory']['gold']);
    }

    public function testIdentityClockCountAndShapeAreRefused(): void
    {
        $cases = [
            'swapped ref' => [function (array $reply): array {
                $reply['actors'][0]['refid'] = '0001A697';
                $reply['actors'][0]['rid'] = '0001A697';

                return $reply;
            }, BglEncounterBroker::SWAPPED],
            'other plugin' => [function (array $reply): array {
                $reply['actors'][0]['plugin'] = 'Dawnguard.esm';
                $reply['actors'][0]['rid'] = '0201A696';

                return $reply;
            }, BglEncounterBroker::SWAPPED],
            'duplicate status' => [function (array $reply): array {
                $reply['actors'][0]['status'] = 'duplicate';

                return $reply;
            }, BglEncounterBroker::DUPLICATE],
            'spoofed prefix' => [function (array $reply): array {
                $reply['actors'][0]['rid'] = '0101A696';

                return $reply;
            }, BglEncounterBroker::SPOOFED],
            'light index spoof' => [function (array $reply): array {
                $reply['actors'][0]['rid'] = 'FE002ABC';

                return $reply;
            }, BglEncounterBroker::SPOOFED],
            'runtime rid' => [function (array $reply): array {
                $reply['actors'][0]['rid'] = 'FF000123';

                return $reply;
            }, BglEncounterBroker::SPOOFED],
            'player rid' => [function (array $reply): array {
                $reply['actors'][0]['rid'] = '00000014';

                return $reply;
            }, BglEncounterBroker::SPOOFED],
            'lowercase rid' => [function (array $reply): array {
                $reply['actors'][0]['rid'] = '0001a696';

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'stale clock' => [function (array $reply): array {
                $reply['gamets'] = self::GAMETS - 1;

                return $reply;
            }, BglEncounterBroker::STALE_CLOCK],
            'future clock' => [function (array $reply): array {
                $reply['gamets'] = self::GAMETS + 2_500_001;

                return $reply;
            }, BglEncounterBroker::FUTURE_CLOCK],
            'zero clock' => [function (array $reply): array {
                $reply['gamets'] = 0;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'fractional clock' => [function (array $reply): array {
                $reply['gamets'] = self::GAMETS + 0.5;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'text clock' => [function (array $reply): array {
                $reply['gamets'] = (string) self::GAMETS;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'other session' => [function (array $reply): array {
                $reply['session_id'] = self::OTHER_SESSION;

                return $reply;
            }, BglEncounterBroker::STALE_SCOPE],
            'other request' => [function (array $reply): array {
                $reply['request_id'] = '44444444-4444-4444-8444-444444444444';

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'fewer actors' => [function (array $reply): array {
                $reply['actors'] = [];

                return $reply;
            }, BglEncounterBroker::WRONG_COUNT],
            'more actors' => [function (array $reply): array {
                $reply['actors'][] = $reply['actors'][0];

                return $reply;
            }, BglEncounterBroker::WRONG_COUNT],
            'nearby field' => [function (array $reply): array {
                $reply['nearby'] = true;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'preference field' => [function (array $reply): array {
                $reply['actors'][0]['participate'] = true;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'plugin path' => [function (array $reply): array {
                $reply['actors'][0]['plugin'] = 'Data/Skyrim.esm';

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'lowercase ref' => [function (array $reply): array {
                $reply['actors'][0]['refid'] = '0001a696';

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'missing carries death' => [function (array $reply): array {
                $reply['actors'][0] = [
                    'plugin' => 'skyrim.esm',
                    'refid' => '0001A696',
                    'status' => 'missing',
                    'reason' => 'not_found',
                    'is_dead' => false,
                ];

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'player reason' => [function (array $reply): array {
                $reply['actors'][0] = [
                    'plugin' => 'skyrim.esm',
                    'refid' => '0001A696',
                    'status' => 'unavailable',
                    'reason' => 'player',
                ];

                return $reply;
            }, BglEncounterBroker::SPOOFED],
            'long name' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['name'] = str_repeat('A', BglEncounterBroker::NAME_BYTES + 1);

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'control name' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['name'] = "Steel\x01Sword";

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'broken utf-8' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['name'] = "\xC3\x28";

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'seventeen stacks' => [function (array $reply): array {
                $items = [];
                for ($index = 1; $index <= BglEncounterBroker::STACK_LIMIT + 1; $index++) {
                    $items[] = [
                        'plugin' => 'Skyrim.esm', 'base_id' => sprintf('00%06X', $index), 'name' => 'Item',
                        'count' => 1, 'equipped' => false, 'type' => 'MISC',
                    ];
                }
                $reply['actors'][0]['inventory']['items'] = $items;
                $reply['actors'][0]['equipment'] = [];

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'huge frame' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['name'] = str_repeat('A', 60000);

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
        ];

        $fish = [['plugin' => 'ccbgssse001-fish.esm', 'refid' => '00000ABC', 'rid' => 'FE001ABC']];
        foreach ($cases as $label => [$mutate, $reason]) {
            $roster = $label === 'light index spoof' ? $fish : $this->one();
            $ran = $this->observeFixture($roster, $mutate);
            self::assertCount(1, $ran['calls'], $label);
            self::assertSame(BglEncounterBroker::UNAVAILABLE, $ran['result']['state'], $label);
            self::assertSame($reason, $ran['result']['reason'], $label);
            self::assertArrayNotHasKey('actors', $ran['result'], $label);
            self::assertStringNotContainsString('Steel Sword', json_encode($ran['result']) ?: '', $label);
        }

        $pasted = $this->observeFixture($this->one(), function (array $reply): array {
            $reply['actors'][0]['rid'] = '0001A696';

            return $reply;
        });
        self::assertSame(BglEncounterBroker::ACCEPTED, $pasted['result']['state']);
        self::assertSame('0001A696', $pasted['result']['actors'][0]['rid']);
    }

    public function testObservedRowsNeedDeathAndATrustworthyInventory(): void
    {
        $cases = [
            'no death' => [function (array $reply): array {
                unset($reply['actors'][0]['is_dead']);

                return $reply;
            }, BglEncounterBroker::INCOMPLETE],
            'no rid' => [function (array $reply): array {
                unset($reply['actors'][0]['rid']);

                return $reply;
            }, BglEncounterBroker::INCOMPLETE],
            'no inventory' => [function (array $reply): array {
                unset($reply['actors'][0]['inventory'], $reply['actors'][0]['equipment']);

                return $reply;
            }, BglEncounterBroker::INCOMPLETE],
            'gold unknown on a full list' => [function (array $reply): array {
                unset($reply['actors'][0]['inventory']['gold']);

                return $reply;
            }, BglEncounterBroker::INCOMPLETE],
            'death as a number' => [function (array $reply): array {
                $reply['actors'][0]['is_dead'] = 0;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'open meter' => [function (array $reply): array {
                unset($reply['actors'][0]['health']['maximum']);

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'zero level' => [function (array $reply): array {
                $reply['actors'][0]['level'] = 0;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'bad record code' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['type'] = 'weap';
                $reply['actors'][0]['equipment'][0]['type'] = 'weap';

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'zero count' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['count'] = 0;
                $reply['actors'][0]['equipment'][0]['count'] = 0;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'negative value' => [function (array $reply): array {
                $reply['actors'][0]['inventory']['items'][0]['value'] = -5;
                $reply['actors'][0]['equipment'][0]['value'] = -5;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'worn list disagrees' => [function (array $reply): array {
                $reply['actors'][0]['equipment'] = [];

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
            'null worn list' => [function (array $reply): array {
                $reply['actors'][0]['equipment'] = null;

                return $reply;
            }, BglEncounterBroker::INVALID_REPLY],
        ];
        foreach ($cases as $label => [$mutate, $reason]) {
            $ran = $this->observeFixture($this->one(), $mutate);
            self::assertCount(1, $ran['calls'], $label);
            self::assertSame(BglEncounterBroker::UNAVAILABLE, $ran['result']['state'], $label);
            self::assertSame($reason, $ran['result']['reason'], $label);
            self::assertArrayNotHasKey('actors', $ran['result'], $label);
        }

        $knownZero = $this->observeFixture($this->one(), function (array $reply): array {
            $reply['actors'][0]['inventory']['gold'] = 0;

            return $reply;
        });
        self::assertSame(0, $knownZero['result']['actors'][0]['inventory']['gold']);
    }

    public function testTwoOrderedActorsCannotBeSwapped(): void
    {
        $roster = [
            ['plugin' => 'skyrim.esm', 'refid' => '0001A696', 'rid' => '0001A696'],
            ['plugin' => 'dawnguard.esm', 'refid' => '0001A696', 'rid' => '0201A696'],
        ];
        $ran = $this->observeFixture($roster, function (array $reply): array {
            $reply['actors'] = [$reply['actors'][1], $reply['actors'][0]];

            return $reply;
        });
        self::assertSame(BglEncounterBroker::SWAPPED, $ran['result']['reason']);
        self::assertSame([
            ['plugin' => 'skyrim.esm', 'refid' => '0001A696'],
            ['plugin' => 'dawnguard.esm', 'refid' => '0001A696'],
        ], $ran['calls'][0]['params']['actors']);

        $kept = $this->observeFixture($roster);
        self::assertSame('0001A696', $kept['result']['actors'][0]['rid']);
        self::assertSame('0201A696', $kept['result']['actors'][1]['rid']);
        self::assertSame('dawnguard.esm', $kept['result']['actors'][1]['plugin']);
    }

    public function testAScopeOrRosterThatMovesAfterTheReplyIsDropped(): void
    {
        $moved = $this->observeFixture($this->one(), null, null, [$this->scope(), $this->scope(self::SESSION, self::GAMETS + 1)]);
        self::assertCount(1, $moved['calls']);
        self::assertSame(
            ['state' => BglEncounterBroker::UNAVAILABLE, 'reason' => BglEncounterBroker::TIME_MOVED],
            $moved['result']
        );
        self::assertSame(2, $moved['reads']['scope']);
        self::assertSame(1, $moved['reads']['roster']);

        $other = $this->observeFixture($this->one(), null, null, [$this->scope(), $this->scope(self::OTHER_SESSION)]);
        self::assertSame(['state' => BglEncounterBroker::INACTIVE], $other['result']);

        $changed = $this->one();
        $changed[0]['rid'] = '0101A696';
        $spoofedBinding = $this->observeFixture($this->one(), null, null, [$this->scope(), $this->scope()], [$this->one(), $changed]);
        self::assertSame(BglEncounterBroker::IDENTITY_CHANGED, $spoofedBinding['result']['reason']);
        self::assertArrayNotHasKey('actors', $spoofedBinding['result']);
        self::assertStringNotContainsString('0001A696', json_encode($spoofedBinding['result']) ?: '');
    }

    public function testGameFailuresStayOneState(): void
    {
        $cases = [
            'timeout' => [new GameTimeoutException('slow'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::TIMEOUT],
            'deadline' => [new GameDeadlineExceededException('late'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::TIMEOUT],
            'disconnected' => [new GameNotConnectedException('gone'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::NOT_CONNECTED],
            'transport' => [new GameRpcException('notify-server answered HTTP 400'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::NOT_CONNECTED],
            'unsupported' => [new GameCallFailedException('unknown_method', 'The listener does not know this method'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::UNSUPPORTED],
            'other load' => [new GameCallFailedException('session_mismatch', 'secret load name'), BglEncounterBroker::INACTIVE, null],
            'not in game' => [new GameCallFailedException('not_in_game', 'secret menu'), BglEncounterBroker::INACTIVE, null],
            'clock moved' => [new GameCallFailedException('time_moved', 'secret clock'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::TIME_MOVED],
            'unprepared' => [new GameCallFailedException('observation_unavailable', 'secret dump'), BglEncounterBroker::UNAVAILABLE, BglEncounterBroker::GAME_ERROR],
        ];
        foreach ($cases as $label => [$error, $state, $reason]) {
            $ran = $this->observeFixture($this->one(), static function (array $reply) use ($error): array {
                throw $error;
            });
            self::assertSame($state, $ran['result']['state'], $label);
            self::assertSame($reason, $ran['result']['reason'] ?? null, $label);
            $encoded = json_encode($ran['result']) ?: '';
            self::assertStringNotContainsString('secret', $encoded, $label);
            self::assertStringNotContainsString('Steel', $encoded, $label);
        }
    }

    /**
     * @param list<array{plugin: string, refid: string, rid: string}>|null $roster
     * @param list<array{playthrough_id: string, session_id: string, gamets: int}|null>|null $scopes
     * @param list<list<array{plugin: string, refid: string, rid: string}>|null>|null $rosters
     * @return array{result: array<string, mixed>, calls: list<array<string, mixed>>, reads: array{scope: int, roster: int}}
     */
    private function observeFixture(array|null $roster, ?Closure $answer = null, array|null $rosterOverride = null, ?array $scopes = null, ?array $rosters = null): array
    {
        $calls = [];
        $reads = ['scope' => 0, 'roster' => 0];
        $boundRoster = $rosterOverride ?? $roster;
        $bound = $rosters ?? [$boundRoster];
        $wrapped = $answer;
        if ($answer !== null && is_array($boundRoster)) {
            $mutate = $answer;
            $wrapped = function (array $params) use ($mutate, $boundRoster): array {
                return $mutate($this->faithful($params, $boundRoster));
            };
        }
        $result = $this->broker($scopes ?? [$this->scope()], $bound, $calls, $reads, $wrapped)(self::PLAYTHROUGH, self::SESSION);

        return ['result' => $result, 'calls' => $calls, 'reads' => $reads];
    }

    /**
     * @param list<array{playthrough_id: string, session_id: string, gamets: int}|null> $scopes
     * @param list<list<array{plugin: string, refid: string, rid: string}>|null> $rosters
     * @param list<array<string, mixed>> $calls
     * @param array{scope: int, roster: int} $reads
     * @return Closure(string, string): array<string, mixed>
     */
    private function broker(array $scopes, array $rosters, array &$calls, array &$reads, ?Closure $answer = null): Closure
    {
        $rosterForReply = $rosters[0] ?? [];
        $answer ??= function (array $params) use ($rosterForReply): array {
            return $this->faithful($params, is_array($rosterForReply) ? $rosterForReply : []);
        };
        $broker = new BglEncounterBroker(
            function (string $method, array $params, int $timeoutMs, int $deadlineNs) use (&$calls, $answer): array {
                self::assertGreaterThan(hrtime(true), $deadlineNs);
                $calls[] = ['method' => $method, 'params' => $params, 'timeout_ms' => $timeoutMs];

                return $answer($params);
            },
            function () use ($scopes, &$reads): ?array {
                $scope = $scopes[min($reads['scope'], count($scopes) - 1)];
                $reads['scope']++;

                return $scope;
            },
            function () use ($rosters, &$reads): ?array {
                $roster = $rosters[min($reads['roster'], count($rosters) - 1)];
                $reads['roster']++;

                return $roster;
            },
        );

        return $broker->observe(...);
    }

    /**
     * @return array{playthrough_id: string, session_id: string, gamets: int}
     */
    private function scope(string $sessionId = self::SESSION, int $gamets = self::GAMETS): array
    {
        return [
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => $sessionId,
            'gamets' => $gamets,
        ];
    }

    /**
     * @return list<array{plugin: string, refid: string, rid: string}>
     */
    private function one(): array
    {
        return [['plugin' => 'skyrim.esm', 'refid' => '0001A696', 'rid' => '0001A696']];
    }

    /**
     * @param list<array{plugin: string, refid: string, rid: string}> $roster
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function faithful(array $params, array $roster): array
    {
        $actors = [];
        foreach ($params['actors'] as $index => $actor) {
            $trusted = $roster[$index];
            $actors[] = $this->living($trusted['plugin'], $actor['refid'], $trusted['rid']);
        }

        return [
            'playthrough_id' => $params['playthrough_id'],
            'session_id' => $params['session_id'],
            'request_id' => $params['request_id'],
            'gamets' => self::GAMETS,
            'actors' => $actors,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function living(string $plugin, string $refid, string $rid): array
    {
        $shown = $plugin === 'skyrim.esm' ? 'Skyrim.esm' : $plugin;

        return [
            'plugin' => $shown,
            'refid' => $refid,
            'rid' => $rid,
            'status' => 'observed',
            'is_dead' => false,
            'is_essential' => false,
            'is_protected' => true,
            'level' => 12,
            'health' => ['current' => 80.5, 'maximum' => 100],
            'inventory' => [
                'gold' => 15,
                'truncated' => false,
                'items' => [[
                    'plugin' => 'Skyrim.esm',
                    'base_id' => '0001397E',
                    'name' => 'Steel Sword',
                    'count' => 1,
                    'equipped' => true,
                    'type' => 'WEAP',
                    'value' => 25,
                ], [
                    'plugin' => 'Skyrim.esm',
                    'base_id' => '0003EADD',
                    'name' => 'Health Potion',
                    'count' => 2,
                    'equipped' => false,
                    'type' => 'ALCH',
                    'value' => 35,
                ]],
            ],
            'equipment' => [[
                'plugin' => 'Skyrim.esm',
                'base_id' => '0001397E',
                'count' => 1,
                'type' => 'WEAP',
                'value' => 25,
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function keptLiving(string $plugin, string $refid, string $rid): array
    {
        $row = $this->living($plugin, $refid, $rid);
        $row['plugin'] = $plugin;
        $row = [
            'plugin' => $plugin,
            'refid' => $refid,
            'status' => 'observed',
            'rid' => $rid,
            'is_dead' => false,
            'is_essential' => false,
            'is_protected' => true,
            'level' => 12,
            'health' => ['current' => 80.5, 'maximum' => 100],
            'inventory' => [
                'items' => $row['inventory']['items'],
                'truncated' => false,
                'gold' => 15,
            ],
            'equipment' => $row['equipment'],
        ];
        $row['inventory']['items'][0]['plugin'] = 'skyrim.esm';
        $row['inventory']['items'][1]['plugin'] = 'skyrim.esm';
        $row['equipment'][0]['plugin'] = 'skyrim.esm';

        return $row;
    }
}
