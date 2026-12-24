<?php

/**
 * Tests the NPC info read without a database or a running game: the browser body, local same-origin
 * access, one canonical actor, and the measurements kept from a scoped answer.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\NpcInfoRead;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Closure;
use PHPUnit\Framework\TestCase;

final class NpcInfoReadTest extends TestCase
{
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OTHER_SESSION = '33333333-3333-4333-8333-333333333333';
    private const CHARACTER = 7;

    /**
     * A local page with the marker may post. A remote login, another site, and any other method may not.
     */
    public function testOnlyALocalSameOriginPostIsAccepted(): void
    {
        $page = $this->page();

        $this->assertNull(NpcInfoRead::refusal($page, 'POST'));
        $this->assertNotSame('forbidden', NpcInfoRead::refusal([
            'REMOTE_ADDR' => '203.0.113.8',
            'HTTP_HOST' => 'chim.example',
            'REMOTE_USER' => 'editor',
            'AUTH_TYPE' => 'Basic',
        ], 'POST'));
        $this->assertSame('method_not_allowed', NpcInfoRead::refusal($page, 'GET'));
        $this->assertSame('invalid_origin', NpcInfoRead::refusal(['HTTP_X_CHIM_REQUEST' => 'player-summary'] + $page, 'POST'));
        $this->assertSame('invalid_origin', NpcInfoRead::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page, 'POST'));
        $this->assertNotSame('forbidden', NpcInfoRead::refusal(['HTTP_X_FORWARDED_FOR' => '203.0.113.8'] + $page, 'POST'));
    }

    /**
     * The body is the three ids and nothing the browser could use as a runtime reference.
     */
    public function testRequestKeepsOnlyTheThreeIds(): void
    {
        $body = $this->body();
        $this->assertSame(
            ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION, 'character_id' => self::CHARACTER],
            NpcInfoRead::request([], $body)
        );

        $this->assertNull(NpcInfoRead::request(['character_id' => '7'], $body));
        $this->assertNull(NpcInfoRead::request([], ''));
        $this->assertNull(NpcInfoRead::request([], str_replace('7}', '7,"plugin":"skyrim.esm","refid":"0001A694"}', $body)));
        $this->assertNull(NpcInfoRead::request([], str_replace('"character_id":7', '"character_id":"7"', $body)));
        $this->assertNull(NpcInfoRead::request([], str_replace('"character_id":7', '"character_id":1.5', $body)));
        $this->assertNull(NpcInfoRead::request([], str_replace(self::PLAYTHROUGH, 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA', $body)));
        $this->assertNull(NpcInfoRead::request([], str_repeat(' ', 513) . $body));
    }

    /**
     * A matching load returns the echoed reference and only the readings the game sent.
     */
    public function testAvailableReadEchoesTheResolvedActorAndOmitsMissingReadings(): void
    {
        $calls = [];
        $reads = ['session' => 0, 'identity' => 0];
        $info = $this->reader([['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION]], [$this->lydia()], $calls, $reads)(
            self::PLAYTHROUGH,
            self::SESSION,
            self::CHARACTER
        );

        $this->assertSame(NpcInfoRead::METHOD, $calls[0]['method']);
        $this->assertSame(2000, $calls[0]['timeout_ms']);
        $this->assertSame(
            ['playthrough_id', 'session_id', 'request_id', 'plugin', 'refid'],
            array_keys($calls[0]['params'])
        );
        $this->assertSame('skyrim.esm', $calls[0]['params']['plugin']);
        $this->assertSame('0001A694', $calls[0]['params']['refid']);
        $this->assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
            $calls[0]['params']['request_id']
        );
        $this->assertSame([
            'state' => 'available',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'request_id' => $calls[0]['params']['request_id'],
            'plugin' => 'skyrim.esm',
            'refid' => '0001A694',
            'rid' => '1401A694',
            'stats' => [
                'level' => 12,
                'scale' => 1.25,
                'health' => ['current' => 80.5, 'maximum' => 100],
            ],
            'skills' => [
                ['name' => 'one_handed', 'base' => 20, 'current' => 35],
                ['name' => 'sneak', 'current' => 25],
            ],
            'character_id' => self::CHARACTER,
        ], $info);
        $this->assertSame(2, $reads['session']);
        $this->assertSame(2, $reads['identity']);
        $this->assertArrayNotHasKey('spells', $info);
        $this->assertSame($this->publicJson($info['stats'], $info['skills']), $this->publicJsonFrom($info));
    }

    /**
     * A spellbook is kept beside the same actor scope. An older answer with no spells still shows its stats and skills.
     */
    public function testSpellsAreOptionalAndAMissingBookKeepsTheOtherReadings(): void
    {
        $book = [
            'complete' => true,
            'items' => [
                $this->spell('Flames', 'skyrim.esm', '0001C789', 'fire_and_forget', 'aimed'),
                $this->spell('Healing', 'skyrim.esm', '00012FCC', 'concentration', 'self'),
                $this->spell('Fishy Wish', 'ccbgssse001-fish.esm', '00000800', null, null),
            ],
        ];
        $known = $this->readWith(['spells' => $book]);
        $none = $this->readWith(['spells' => ['complete' => true, 'items' => []]]);
        $partial = $this->readWith(['spells' => [
            'complete' => false,
            'items' => [$this->spell('Oakflesh', 'skyrim.esm', '0005AD5C', 'constant', 'target_actor')],
        ]]);
        $older = $this->readWith(['spells' => null]);
        $omitted = $this->readWith([]);

        $this->assertSame($book, $known['spells']);
        $this->assertSame($omitted['stats'], $known['stats']);
        $this->assertSame($omitted['skills'], $known['skills']);
        $this->assertSame(
            ['playthrough_id', 'session_id', 'request_id', 'plugin', 'refid'],
            array_keys($known['calls'][0]['params'])
        );
        $this->assertSame(['complete' => true, 'items' => []], $none['spells']);
        $this->assertFalse($partial['spells']['complete']);
        $this->assertSame('target_actor', $partial['spells']['items'][0]['delivery']);
        $this->assertSame('constant', $partial['spells']['items'][0]['casting']);
        $this->assertArrayNotHasKey('spells', $older['info']);
        $this->assertArrayNotHasKey('spells', $omitted['info']);
        $this->assertSame($older['info']['stats'], $omitted['info']['stats']);
        $this->assertSame($older['info']['skills'], $omitted['info']['skills']);

        $this->assertSame(
            $this->publicJson($known['stats'], $known['skills'], $book),
            $this->publicJsonFrom($known['info'])
        );
        $this->assertSame(
            $this->publicJson($none['stats'], $none['skills'], ['complete' => true, 'items' => []]),
            $this->publicJsonFrom($none['info'])
        );
        $this->assertSame(
            $this->publicJson($older['stats'], $older['skills']),
            $this->publicJsonFrom($older['info'])
        );
        $this->assertStringNotContainsString('"spells"', $this->publicJsonFrom($omitted['info']));
        $this->assertStringNotContainsString('"rid"', $this->publicJsonFrom($known['info']));
        $this->assertStringNotContainsString('0001A694', $this->publicJsonFrom($known['info']));
    }

    /**
     * A spellbook past the bounds, or with a raw id, is not a reading. The actor scope is unchanged.
     */
    public function testMalformedSpellsRefuseTheWholeAnswer(): void
    {
        $items = [];
        for ($index = 1; $index <= NpcInfoRead::MAX_SPELLS; $index++) {
            $items[] = $this->spell('Spell ' . $index, 'skyrim.esm', sprintf('00%06X', $index), 'fire_and_forget', 'contact');
        }
        $full = $this->readWith(['spells' => ['complete' => false, 'items' => $items]]);
        $this->assertTrue($full['ok']);
        $this->assertCount(NpcInfoRead::MAX_SPELLS, $full['spells']['items']);
        $this->assertFalse($full['spells']['complete']);
        $this->assertSame(str_repeat('a', NpcInfoRead::MAX_SPELL_NAME_BYTES), $this->readWith(['spells' => [
            'complete' => true,
            'items' => [$this->spell(str_repeat('a', NpcInfoRead::MAX_SPELL_NAME_BYTES), 'skyrim.esm', '0001C789', 'fire_and_forget', 'target_location')],
        ]])['spells']['items'][0]['name']);

        $tooMany = $items;
        $tooMany[] = $this->spell('One more', 'skyrim.esm', '00000081', 'fire_and_forget', 'self');
        $flames = $this->spell('Flames', 'skyrim.esm', '0001C789', 'fire_and_forget', 'aimed');
        $cases = [
            'too many' => ['complete' => true, 'items' => $tooMany],
            'blank name' => ['complete' => true, 'items' => [$this->spell('   ', 'skyrim.esm', '0001C789', 'fire_and_forget', 'aimed')]],
            'long name' => ['complete' => true, 'items' => [$this->spell(str_repeat('a', NpcInfoRead::MAX_SPELL_NAME_BYTES + 1), 'skyrim.esm', '0001C789', 'fire_and_forget', 'aimed')]],
            'bad utf-8' => ['complete' => true, 'items' => [$this->spell("\xC3\x28", 'skyrim.esm', '0001C789', 'fire_and_forget', 'aimed')]],
            'markup' => ['complete' => true, 'items' => [$this->spell('Flame<s>', 'skyrim.esm', '0001C789', 'fire_and_forget', 'aimed')]],
            'plugin case' => ['complete' => true, 'items' => [$this->spell('Flames', 'Skyrim.esm', '0001C789', 'fire_and_forget', 'aimed')]],
            'lowercase id' => ['complete' => true, 'items' => [$this->spell('Flames', 'skyrim.esm', '0001c789', 'fire_and_forget', 'aimed')]],
            'raw rid' => ['complete' => true, 'items' => [$this->spell('Flames', 'skyrim.esm', '1401C789', 'fire_and_forget', 'aimed')]],
            'light rid' => ['complete' => true, 'items' => [$this->spell('Fishy Wish', 'ccbgssse001-fish.esm', 'FE000800', 'fire_and_forget', 'self')]],
            'runtime rid' => ['complete' => true, 'items' => [$this->spell('Bound', 'skyrim.esm', 'FF000123', 'fire_and_forget', 'self')]],
            'zero id' => ['complete' => true, 'items' => [$this->spell('Flames', 'skyrim.esm', '00000000', 'fire_and_forget', 'aimed')]],
            'duplicate' => ['complete' => true, 'items' => [$flames, $this->spell('Flames again', 'skyrim.esm', '0001C789', 'concentration', 'self')]],
            'bad casting' => ['complete' => true, 'items' => [$this->spell('Flames', 'skyrim.esm', '0001C789', 'FireAndForget', 'aimed')]],
            'bad delivery' => ['complete' => true, 'items' => [$this->spell('Flames', 'skyrim.esm', '0001C789', 'fire_and_forget', 'target')]],
            'missing casting' => ['complete' => true, 'items' => [array_diff_key($flames, ['casting' => true])]],
            'extra rid' => ['complete' => true, 'items' => [$flames + ['rid' => '1401C789']]],
            'not an object' => ['complete' => true, 'items' => ['Flames']],
            'complete flag' => ['complete' => 1, 'items' => []],
            'bare list' => [$flames],
        ];
        $otherPlugin = $this->readWith(['spells' => ['complete' => true, 'items' => [
            $flames,
            $this->spell('Flames', 'dawnguard.esm', '0001C789', 'fire_and_forget', 'aimed'),
        ]]]);
        $this->assertTrue($otherPlugin['ok'], 'same pair other plugin kept');
        $this->assertCount(2, $otherPlugin['spells']['items']);

        foreach ($cases as $label => $spells) {
            $read = $this->readWith(['spells' => $spells]);
            $this->assertFalse($read['ok'], $label);
            $this->assertSame(NpcInfoRead::UNAVAILABLE, $read['info']['state'], $label);
            $this->assertSame(NpcInfoRead::INVALID_REPLY, $read['info']['reason'], $label);
            $this->assertArrayNotHasKey('stats', $read['info'], $label);
            $this->assertArrayNotHasKey('skills', $read['info'], $label);
            $this->assertArrayNotHasKey('spells', $read['info'], $label);
            $this->assertSame(['state' => 'unavailable'], NpcInfoRead::publicBody($read['info']), $label);
            $this->assertSame(
                ['playthrough_id', 'session_id', 'request_id', 'plugin', 'refid'],
                array_keys($read['calls'][0]['params']),
                $label
            );
        }
    }

    /**
     * Each read mints its own request id, and a light-plugin rid is accepted when its local FormID matches.
     */
    public function testRequestIdsDifferAndALightRidMustMatchTheLocalForm(): void
    {
        $calls = [];
        $reads = ['session' => 0, 'identity' => 0];
        $identity = ['active' => true, 'refs' => [
            ['plugin' => 'ccbgssse001-fish.esm', 'refid' => '00000ABC', 'character_id' => self::CHARACTER],
        ]];
        $read = $this->reader(
            [['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION]],
            [$identity],
            $calls,
            $reads,
            static fn (array $params): array => [
                'playthrough_id' => $params['playthrough_id'],
                'session_id' => $params['session_id'],
                'request_id' => $params['request_id'],
                'plugin' => $params['plugin'],
                'refid' => $params['refid'],
                'rid' => 'FE001ABC',
                'stats' => ['scale' => 100, 'stamina' => ['current' => 0, 'maximum' => 50]],
                'skills' => [],
            ]
        );
        $first = $read(self::PLAYTHROUGH, self::SESSION, self::CHARACTER);
        $second = $read(self::PLAYTHROUGH, self::SESSION, self::CHARACTER);

        $this->assertSame('FE001ABC', $first['rid']);
        $this->assertSame(100, $first['stats']['scale']);
        $this->assertSame(['current' => 0, 'maximum' => 50], $first['stats']['stamina']);
        $this->assertArrayNotHasKey('skills', $first);
        $this->assertNotSame($calls[0]['params']['request_id'], $calls[1]['params']['request_id']);
        $this->assertSame($second['request_id'], $calls[1]['params']['request_id']);
    }

    /**
     * A different load, a missing or inactive NPC, the player, a runtime-only link and a second placed ref never call the game.
     */
    public function testIdentityAndLoadFailuresDoNotCallTheGame(): void
    {
        $cases = [
            'foreign load' => [
                'sessions' => [['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::OTHER_SESSION]],
                'identities' => [$this->lydia()],
                'state' => NpcInfoRead::INACTIVE,
                'reason' => null,
                'identity_reads' => 0,
            ],
            'no load' => [
                'sessions' => [null],
                'identities' => [$this->lydia()],
                'state' => NpcInfoRead::INACTIVE,
                'reason' => null,
                'identity_reads' => 0,
            ],
            'missing npc' => [
                'sessions' => [$this->load()],
                'identities' => [null],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::NOT_FOUND,
                'identity_reads' => 1,
            ],
            'inactive npc' => [
                'sessions' => [$this->load()],
                'identities' => [['active' => false, 'refs' => $this->lydia()['refs']]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::NOT_ACTIVE,
                'identity_reads' => 1,
            ],
            'player' => [
                'sessions' => [$this->load()],
                'identities' => [['active' => true, 'refs' => [
                    ['plugin' => 'skyrim.esm', 'refid' => '00000014', 'character_id' => self::CHARACTER],
                ]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::PLAYER,
                'identity_reads' => 1,
            ],
            'wrong npc' => [
                'sessions' => [$this->load()],
                'identities' => [['active' => true, 'refs' => [
                    ['plugin' => 'skyrim.esm', 'refid' => '0001A694', 'character_id' => 8],
                ]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::WRONG_NPC,
                'identity_reads' => 1,
            ],
            'two placed refs' => [
                'sessions' => [$this->load()],
                'identities' => [['active' => true, 'refs' => [
                    ['plugin' => 'skyrim.esm', 'refid' => '0001A694', 'character_id' => self::CHARACTER],
                    ['plugin' => 'skyrim.esm', 'refid' => '0001A695', 'character_id' => self::CHARACTER],
                ]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::AMBIGUOUS,
                'identity_reads' => 1,
            ],
            'runtime only' => [
                'sessions' => [$this->load()],
                'identities' => [['active' => true, 'refs' => [
                    ['plugin' => '', 'refid' => 'FF001234', 'character_id' => self::CHARACTER],
                ]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::AMBIGUOUS,
                'identity_reads' => 1,
            ],
            'uncanonical plugin' => [
                'sessions' => [$this->load()],
                'identities' => [['active' => true, 'refs' => [
                    ['plugin' => 'Skyrim.esm', 'refid' => '0001A694', 'character_id' => self::CHARACTER],
                ]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::AMBIGUOUS,
                'identity_reads' => 1,
            ],
        ];

        foreach ($cases as $label => $case) {
            $calls = [];
            $reads = ['session' => 0, 'identity' => 0];
            $info = $this->reader($case['sessions'], $case['identities'], $calls, $reads)(
                self::PLAYTHROUGH,
                self::SESSION,
                self::CHARACTER
            );
            $this->assertSame([], $calls, $label);
            $this->assertSame($case['state'], $info['state'], $label);
            $this->assertSame($case['reason'], $info['reason'] ?? null, $label);
            $this->assertSame($case['identity_reads'], $reads['identity'], $label);
            $this->assertSame(
                ['state' => $case['state'] === NpcInfoRead::INACTIVE ? 'inactive' : 'unavailable'],
                NpcInfoRead::publicBody($info),
                $label
            );
        }
    }

    /**
     * A load or link that moves during the call drops the measurements. A bad echo never becomes a reading.
     */
    public function testStaleLoadChangedLinkAndBadRepliesAreDropped(): void
    {
        $moved = $this->lydia();
        $moved['refs'][0]['refid'] = '0001A695';
        $cases = [
            'session moved' => [
                'sessions' => [$this->load(), ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::OTHER_SESSION]],
                'identities' => [$this->lydia()],
                'overlay' => [],
                'state' => NpcInfoRead::INACTIVE,
                'reason' => null,
            ],
            'link moved' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia(), $moved],
                'overlay' => [],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::IDENTITY_CHANGED,
            ],
            'crossed request' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['request_id' => '44444444-4444-4444-8444-444444444444'],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'crossed plugin' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['plugin' => 'dawnguard.esm'],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'player rid' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['rid' => '00000014'],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'runtime rid' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['rid' => 'FF001234'],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'other local form' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['rid' => '1401A695'],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'scale zero' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['stats' => ['scale' => 0, 'level' => 1]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'level zero' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['stats' => ['level' => 0]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'open meter' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['stats' => ['health' => ['current' => 10]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'unknown skill' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['skills' => [['name' => 'barter', 'base' => 15, 'current' => 15]]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
            'duplicate skill' => [
                'sessions' => [$this->load()],
                'identities' => [$this->lydia()],
                'overlay' => ['skills' => [
                    ['name' => 'sneak', 'base' => 1, 'current' => 1],
                    ['name' => 'sneak', 'base' => 2, 'current' => 2],
                ]],
                'state' => NpcInfoRead::UNAVAILABLE,
                'reason' => NpcInfoRead::INVALID_REPLY,
            ],
        ];

        foreach ($cases as $label => $case) {
            $calls = [];
            $reads = ['session' => 0, 'identity' => 0];
            $info = $this->reader($case['sessions'], $case['identities'], $calls, $reads, fn (array $params): array => $this->answer($params, $case['overlay']))(
                self::PLAYTHROUGH,
                self::SESSION,
                self::CHARACTER
            );
            $this->assertCount(1, $calls, $label);
            $this->assertSame($case['state'], $info['state'], $label);
            $this->assertSame($case['reason'], $info['reason'] ?? null, $label);
            $this->assertArrayNotHasKey('stats', $info, $label);
            $this->assertArrayNotHasKey('skills', $info, $label);
        }
    }

    /**
     * The game's own failures stay one state. Its text is not part of the result.
     */
    public function testGameFailuresStayOneState(): void
    {
        $cases = [
            'timeout' => [new GameTimeoutException('slow'), NpcInfoRead::UNAVAILABLE, NpcInfoRead::TIMEOUT],
            'disconnected' => [new GameNotConnectedException('gone'), NpcInfoRead::UNAVAILABLE, NpcInfoRead::NOT_CONNECTED],
            'unsupported' => [new GameCallFailedException('unknown_method', 'The test listener does not know this method'), NpcInfoRead::UNAVAILABLE, NpcInfoRead::UNSUPPORTED],
            'other load' => [new GameCallFailedException('session_mismatch', 'secret load name'), NpcInfoRead::INACTIVE, null],
            'game error' => [new GameCallFailedException('actor_out_of_range', 'past the door'), NpcInfoRead::UNAVAILABLE, NpcInfoRead::GAME_ERROR],
        ];
        foreach ($cases as $label => [$error, $state, $reason]) {
            $calls = [];
            $reads = ['session' => 0, 'identity' => 0];
            $info = $this->reader([$this->load()], [$this->lydia()], $calls, $reads, static function () use ($error): array {
                throw $error;
            })(self::PLAYTHROUGH, self::SESSION, self::CHARACTER);
            $this->assertSame($state, $info['state'], $label);
            $this->assertSame($reason, $info['reason'] ?? null, $label);
            $this->assertStringNotContainsString('secret', json_encode($info) ?: '');
            $this->assertStringNotContainsString('door', json_encode($info) ?: '');
        }
    }

    /**
     * @param list<array{playthrough_id: string, session_id: string}|null> $sessions
     * @param list<array{active: bool, refs: list<array{plugin: string, refid: string, character_id: int}>}|null> $identities
     * @param list<array{method: string, params: array<string, mixed>, timeout_ms: int}> $calls
     * @param array{session: int, identity: int} $reads
     * @return Closure(string, string, int): array<string, mixed>
     */
    private function reader(array $sessions, array $identities, array &$calls, array &$reads, ?Closure $answer = null): Closure
    {
        $answer ??= fn (array $params): array => $this->answer($params);
        $reader = new NpcInfoRead(
            function (string $method, array $params, int $timeoutMs, int $deadlineNs) use (&$calls, $answer): array {
                $this->assertGreaterThan(hrtime(true), $deadlineNs);
                $calls[] = ['method' => $method, 'params' => $params, 'timeout_ms' => $timeoutMs];

                return $answer($params);
            },
            function () use ($sessions, &$reads): ?array {
                $session = $sessions[min($reads['session'], count($sessions) - 1)];
                $reads['session']++;

                return $session;
            },
            function (int $characterId) use ($identities, &$reads): ?array {
                $this->assertSame(self::CHARACTER, $characterId);
                $identity = $identities[min($reads['identity'], count($identities) - 1)];
                $reads['identity']++;

                return $identity;
            }
        );

        return $reader->read(...);
    }

    /**
     * @return array{playthrough_id: string, session_id: string}
     */
    private function load(): array
    {
        return ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION];
    }

    /**
     * One placed Lydia plus a runtime alias of the same character.
     *
     * @return array{active: bool, refs: list<array{plugin: string, refid: string, character_id: int}>}
     */
    private function lydia(): array
    {
        return ['active' => true, 'refs' => [
            ['plugin' => '', 'refid' => 'FF001234', 'character_id' => self::CHARACTER],
            ['plugin' => 'skyrim.esm', 'refid' => '0001A694', 'character_id' => self::CHARACTER],
        ]];
    }

    /**
     * @param array<string, mixed> $overlay
     * @return array{ok: bool, info: array<string, mixed>, calls: list<array<string, mixed>>, stats: array<string, mixed>, skills: list<array<string, mixed>>, spells: array<string, mixed>}
     */
    private function readWith(array $overlay): array
    {
        $calls = [];
        $reads = ['session' => 0, 'identity' => 0];
        $info = $this->reader(
            [$this->load()],
            [$this->lydia()],
            $calls,
            $reads,
            fn (array $params): array => $this->answer($params, $overlay)
        )(self::PLAYTHROUGH, self::SESSION, self::CHARACTER);

        return [
            'ok' => ($info['state'] ?? '') === NpcInfoRead::AVAILABLE,
            'info' => $info,
            'calls' => $calls,
            'stats' => is_array($info['stats'] ?? null) ? $info['stats'] : [],
            'skills' => is_array($info['skills'] ?? null) ? $info['skills'] : [],
            'spells' => is_array($info['spells'] ?? null) ? $info['spells'] : [],
        ];
    }

    /**
     * @return array{name: string, plugin: string, base_id: string, casting: string|null, delivery: string|null}
     */
    private function spell(string $name, string $plugin, string $baseId, ?string $casting, ?string $delivery): array
    {
        return [
            'name' => $name,
            'plugin' => $plugin,
            'base_id' => $baseId,
            'casting' => $casting,
            'delivery' => $delivery,
        ];
    }

    /**
     * @param array<string, mixed> $stats
     * @param list<array<string, mixed>> $skills
     * @param array<string, mixed>|null $spells
     */
    private function publicJson(array $stats, array $skills, ?array $spells = null): string
    {
        $body = [
            'state' => 'available',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'character_id' => self::CHARACTER,
            'stats' => $stats,
            'skills' => $skills,
        ];
        if ($spells !== null) {
            $body['spells'] = $spells;
        }

        return json_encode($body, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $info
     */
    private function publicJsonFrom(array $info): string
    {
        return json_encode(NpcInfoRead::publicBody($info), JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $overlay
     * @return array<string, mixed>
     */
    private function answer(array $params, array $overlay = []): array
    {
        return array_replace([
            'playthrough_id' => $params['playthrough_id'],
            'session_id' => $params['session_id'],
            'request_id' => $params['request_id'],
            'plugin' => $params['plugin'],
            'refid' => $params['refid'],
            'rid' => '1401A694',
            'stats' => [
                'level' => 12,
                'scale' => 1.25,
                'health' => ['current' => 80.5, 'maximum' => 100],
                'magicka' => null,
            ],
            'skills' => [
                ['name' => 'sneak', 'base' => null, 'current' => 25],
                ['name' => 'one_handed', 'base' => 20, 'current' => 35],
            ],
        ], $overlay);
    }

    /**
     * @return array<string, string>
     */
    private function page(): array
    {
        return [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost:8081',
            'HTTP_X_CHIM_REQUEST' => NpcInfoRead::MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
    }

    private function body(): string
    {
        return json_encode([
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'character_id' => self::CHARACTER,
        ], JSON_THROW_ON_ERROR);
    }
}
