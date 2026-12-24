<?php

/**
 * Tests one-NPC live position refresh: access and body checks, and the game answer against a disposable database.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\BglManager\BglPositionRefresh;
use Chim\Managers\BglManager\BglPositionResolver;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\BglTrack\BglTrackWorker;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BglPositionRefreshTest extends TestCase
{
    private const PLAYTHROUGH = WorkerDatabase::PLAYTHROUGH;
    private const OTHER = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const HOUR = BglPositionResolver::GAMETS_PER_HOUR;
    private const LYDIA = '000A2C94';
    private const FARENGAR = '00013BBB';

    private ?WorkerDatabase $database = null;
    private BglManager $manager;
    /** @var array<string, int> */
    private array $npcs = [];

    /**
     * Drops the temporary schema when a test created one.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A refresh is local and carries the NPC editor's marker; another origin or marker is refused.
     */
    public function testRefreshNeedsALocalSameOriginPage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => BglPositionRefresh::MARKER,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        self::assertNull(BglPositionRefresh::refusal($page));
        self::assertNotSame('forbidden', BglPositionRefresh::refusal(['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'localhost']));
        self::assertSame('invalid_origin', BglPositionRefresh::refusal($local));
        self::assertSame('invalid_origin', BglPositionRefresh::refusal(['HTTP_X_CHIM_REQUEST' => 'bgl-run'] + $page));
        self::assertSame('invalid_origin', BglPositionRefresh::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page));
    }

    /**
     * The body names one lowercase playthrough and one integer NPC id, in either order, and nothing else.
     */
    public function testBodyNamesTheExactPlaythroughAndNpc(): void
    {
        foreach ([
            ['playthrough_id' => self::OTHER, 'character_id' => 12],
            ['character_id' => 12, 'playthrough_id' => self::OTHER],
        ] as $fields) {
            self::assertSame(
                ['playthrough_id' => self::OTHER, 'character_id' => 12],
                BglPositionRefresh::readBody((string) json_encode($fields))
            );
        }

        foreach ([
            '',
            '[]',
            '{}',
            str_repeat(' ', BglPositionRefresh::MAX_BODY_BYTES + 1),
            (string) json_encode(['playthrough_id' => strtoupper(self::OTHER), 'character_id' => 12]),
            (string) json_encode(['playthrough_id' => self::OTHER, 'character_id' => '12']),
            (string) json_encode(['playthrough_id' => self::OTHER, 'character_id' => 0]),
            (string) json_encode(['playthrough_id' => self::OTHER, 'character_id' => 12, 'source' => 'rpc']),
            (string) json_encode(['playthrough_id' => ['id' => self::OTHER], 'character_id' => 12]),
        ] as $rejected) {
            try {
                BglPositionRefresh::readBody($rejected);
                self::fail($rejected);
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /**
     * A query or a declared body over the limit is refused before the body is read.
     */
    public function testQueryAndDeclaredLengthAreRefusedBeforeTheBody(): void
    {
        $within = ['CONTENT_LENGTH' => (string) BglPositionRefresh::MAX_BODY_BYTES];

        self::assertNull(BglPositionRefresh::bodyGate($within, []));
        self::assertNull(BglPositionRefresh::bodyGate(['CONTENT_LENGTH' => '32', 'QUERY_STRING' => ''], []));
        self::assertSame('bad_request', BglPositionRefresh::bodyGate($within, ['playthrough_id' => self::OTHER]));
        self::assertSame('bad_request', BglPositionRefresh::bodyGate($within + ['QUERY_STRING' => 'x=1'], []));
        self::assertSame('bad_request', BglPositionRefresh::bodyGate(['CONTENT_LENGTH' => ''], []));
        self::assertSame('bad_request', BglPositionRefresh::bodyGate([], []));
        self::assertSame(
            'bad_request',
            BglPositionRefresh::bodyGate(['CONTENT_LENGTH' => (string) (BglPositionRefresh::MAX_BODY_BYTES + 1)], [])
        );
    }

    /**
     * One actor is asked for, and only that NPC's current sample is stored.
     */
    public function testStoresTheOneVerifiedSample(): void
    {
        $this->prepare();
        $result = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR)]]);

        self::assertSame(200, $result['status']);
        self::assertTrue($result['body']['stored']);
        self::assertSame(self::PLAYTHROUGH, $result['body']['playthrough_id']);
        self::assertSame($this->npcs['Lydia'], $result['body']['character_id']);
        self::assertSame(10 * self::HOUR, $result['body']['gamets']);
        self::assertSame([[
            BglTrackWorker::METHOD,
            ['actors' => [['plugin' => 'skyrim.esm', 'refid' => self::LYDIA]]],
            BglTrackWorker::GAME_TIMEOUT_MS,
        ]], $result['calls']);
        $stored = BglPosition::findLatest(self::PLAYTHROUGH, [$this->npcs['Lydia']])[$this->npcs['Lydia']];
        self::assertSame('rpc', $stored['source']);
        self::assertSame(10, (int) $stored['location_id']);
        self::assertSame(0, $this->countPositions($this->npcs['Farengar']));
    }

    /**
     * The same place at the same game time is not written again; a different place is.
     */
    public function testSkipsADuplicateAndStoresAMove(): void
    {
        $this->prepare();
        $sample = $this->sample(self::LYDIA, 10 * self::HOUR);
        $first = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$sample]]);
        $again = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$sample]]);
        $moved = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR, ['x' => 5.0])]]);

        self::assertTrue($first['body']['stored']);
        self::assertFalse($again['body']['stored']);
        self::assertTrue($moved['body']['stored']);
        self::assertSame(2, $this->countPositions($this->npcs['Lydia']));
    }

    /**
     * The same time and coordinates are a duplicate only when the rest of the stored location agrees too.
     */
    public function testDuplicateRequiresTheWholeStoredLocation(): void
    {
        $this->prepare();
        $changes = [];
        $stored = function (array $edit) use (&$changes): bool {
            $changes = $edit + $changes;

            return $this->ask(
                $this->npcs['Lydia'],
                fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR, $changes)]]
            )['body']['stored'];
        };

        self::assertTrue($stored([]));
        self::assertFalse($stored([]));
        self::assertTrue($stored(['cell_rid' => '0000962F']));
        self::assertTrue($stored(['worldspace_rid' => '00016A2E']));
        self::assertTrue($stored(['interior' => true]));
        self::assertTrue($stored(['package' => ['rid' => '0001F1B5', 'procedure' => 'Sandbox']]));
        self::assertTrue($stored(['loaded' => true]));
        self::assertTrue($stored(['location_rid' => '0001A270']));
        self::assertFalse($stored([]));
        self::assertSame(7, $this->countPositions($this->npcs['Lydia']));
    }

    /**
     * A sample older than the NPC's newest stored row is refused and is not reported as current.
     */
    public function testRefusesASampleOlderThanTheStoredOne(): void
    {
        $this->prepare();
        $later = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$this->sample(self::LYDIA, 12 * self::HOUR)]]);
        $older = $this->ask(
            $this->npcs['Lydia'],
            fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR, ['x' => 5.0])]]
        );
        $same = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$this->sample(self::LYDIA, 12 * self::HOUR)]]);

        self::assertTrue($later['body']['stored']);
        self::assertSame(['status' => 409, 'body' => ['error' => 'stale_sample']], $this->withoutCalls($older));
        self::assertSame(200, $same['status']);
        self::assertFalse($same['body']['stored']);
        self::assertSame(12 * self::HOUR, $same['body']['gamets']);
        self::assertSame(1, $this->countPositions($this->npcs['Lydia']));
    }

    /**
     * An NPC with two actors, or none, is not asked for, and a non-roster NPC is not either.
     */
    public function testRejectsAmbiguousOrMissingActorsBeforeTheGame(): void
    {
        $this->prepare();
        $this->database->connection->insert('core_npc_actor', [
            'character_id' => $this->npcs['Lydia'], 'plugin' => 'skyrim.esm', 'refid' => '000ABCDE', 'name' => 'Lydia',
        ]);

        $ambiguous = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => []]);
        self::assertSame(['status' => 409, 'body' => ['error' => 'ambiguous_actor'], 'calls' => []], $ambiguous);

        $this->database->connection->executeStatement('DELETE FROM core_npc_actor WHERE character_id = :id', ['id' => $this->npcs['Farengar']]);
        $missing = $this->ask($this->npcs['Farengar'], fn (): array => ['samples' => []]);
        self::assertSame(['status' => 409, 'body' => ['error' => 'no_actor'], 'calls' => []], $missing);

        $idle = Npc::registerActor(0, 'Idle', 'skyrim.esm', '00013B9C', null, null, null, null, null)['character_id'];
        Npc::activate($idle, 'manual');
        $this->setNpc($idle, ['bgl.enabled' => false]);
        $other = $this->ask($idle, fn (): array => ['samples' => []]);
        self::assertSame(['status' => 409, 'body' => ['error' => 'not_on_roster'], 'calls' => []], $other);
    }

    /**
     * A playthrough that is not the active one, or a playthrough with no game time, never calls the game.
     */
    public function testRequiresTheActiveWitnessedPlaythrough(): void
    {
        $this->prepare(false);
        $quiet = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$this->sample(self::LYDIA, self::HOUR)]]);
        self::assertSame(409, $quiet['status']);
        self::assertSame('unwitnessed_sample', $quiet['body']['error']);
        self::assertSame([], $quiet['calls']);

        $this->recordGameTime(10 * self::HOUR);
        $other = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => []], self::OTHER);
        self::assertSame(['status' => 409, 'body' => ['error' => 'inactive_playthrough'], 'calls' => []], $other);
    }

    /**
     * A malformed, unrelated, old, empty or extra sample is not stored.
     */
    public function testDropsSamplesThatAreNotTheCurrentActor(): void
    {
        $this->prepare();
        $cases = [
            'malformed' => [['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR, ['worldspace_rid' => null])]], 409, 'missing_worldspace'],
            'unrelated' => [['samples' => [$this->sample(self::FARENGAR, 10 * self::HOUR)]], 409, 'unrelated_sample'],
            'old' => [['samples' => [$this->sample(self::LYDIA, self::HOUR)]], 409, 'unwitnessed_sample'],
            'empty' => [['samples' => []], 409, 'unwitnessed_sample'],
            'extra' => [['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR), $this->sample(self::LYDIA, 10 * self::HOUR)]], 502, 'invalid_reply'],
        ];
        foreach ($cases as $name => [$answer, $status, $error]) {
            $result = $this->ask($this->npcs['Lydia'], fn () => $answer);
            self::assertSame($status, $result['status'], $name);
            self::assertSame($error, $result['body']['error'], $name);
            self::assertCount(1, $result['calls'], $name);
        }
        self::assertSame(0, $this->countPositions($this->npcs['Lydia']));
        self::assertSame(0, $this->countPositions($this->npcs['Farengar']));
    }

    /**
     * A save or load while the game is answering leaves the sample unstored.
     */
    public function testRefusesWhenTheTimelineMoves(): void
    {
        $this->prepare();
        $result = $this->ask($this->npcs['Lydia'], function (): array {
            $this->database->connection->executeStatement(
                'UPDATE core_timeline_control SET control_revision = control_revision + 1 WHERE control_id = 1'
            );

            return ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR)]];
        });

        self::assertSame(409, $result['status']);
        self::assertSame('timeline_moved', $result['body']['error']);
        self::assertSame(0, $this->countPositions($this->npcs['Lydia']));
    }

    /**
     * While the track worker holds its lock, this refresh does not ask the game.
     */
    public function testWaitsWhileTheTrackWorkerHoldsTheLock(): void
    {
        $this->prepare();
        $other = $this->holdTrackLock();
        try {
            $result = $this->ask($this->npcs['Lydia'], fn (): array => ['samples' => [$this->sample(self::LYDIA, 10 * self::HOUR)]]);
        } finally {
            $other->fetchOne(
                'SELECT pg_advisory_unlock(hashtext(:worker), :unit)',
                ['worker' => BglTrackWorker::NAME, 'unit' => BglTrackWorker::LOCK]
            );
            $other->close();
        }

        self::assertSame(['status' => 409, 'body' => ['error' => 'tracking'], 'calls' => []], $result);
        self::assertSame(0, $this->countPositions($this->npcs['Lydia']));
    }

    /**
     * Game failures stay short codes and store nothing.
     */
    public function testGameFailuresStayClean(): void
    {
        $this->prepare();
        $timeout = $this->ask($this->npcs['Lydia'], static fn (): array => throw new GameTimeoutException('paused for a long time'));
        $away = $this->ask($this->npcs['Lydia'], static fn (): array => throw new GameNotConnectedException('socket down'));
        $failed = $this->ask(
            $this->npcs['Lydia'],
            static fn (): array => throw new GameCallFailedException('actor_not_found', 'Lydia is gone from the cell')
        );

        self::assertSame(['status' => 504, 'body' => ['error' => 'game_timeout']], $this->withoutCalls($timeout));
        self::assertSame(['status' => 502, 'body' => ['error' => 'game_unavailable']], $this->withoutCalls($away));
        self::assertSame(['status' => 502, 'body' => ['error' => 'actor_not_found']], $this->withoutCalls($failed));
        self::assertSame(0, $this->countPositions($this->npcs['Lydia']));
    }

    /**
     * Builds a disposable playthrough with two roster NPCs and, by default, a witnessed game time.
     */
    private function prepare(bool $witnessed = true): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            self::markTestSkipped('PostgreSQL is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize([['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable());
        $connection = $this->database->connection;
        $connection->executeStatement(
            "INSERT INTO core_worldspace (worldspace_id, plugin, baseid, uses_parent_map, map_worldspace_id, created_at, updated_at) "
            . "VALUES (1, 'skyrim.esm', '0000003C', FALSE, 1, NOW(), NOW())"
        );
        $connection->executeStatement(
            "INSERT INTO core_location (location_id, kind, plugin, baseid, name, keywords, tags, map_worldspace_id, map_x, map_y, "
            . "position_source, source, created_at, updated_at) VALUES (10, 'game', 'skyrim.esm', '00018A56', 'Whiterun', '[]', '[]', 1, "
            . "20000, -10000, 'map_marker', 'game', NOW(), NOW())"
        );
        foreach (['Lydia' => self::LYDIA, 'Farengar' => self::FARENGAR] as $name => $refid) {
            $id = Npc::registerActor(0, $name, 'skyrim.esm', $refid, null, null, null, null, null)['character_id'];
            Npc::activate($id, 'manual');
            $this->setNpc($id, ['bgl.enabled' => true]);
            $this->npcs[$name] = $id;
        }
        $this->manager = BglManager::createDefault();
        if ($witnessed) {
            $this->recordGameTime(10 * self::HOUR);
        }
    }

    /**
     * Runs one refresh against the fake game and records the call.
     *
     * @param callable(): array<string, mixed> $game
     * @return array{status: int, body: array<string, mixed>, calls: list<array{0: string, 1: array<string, mixed>, 2: int}>}
     */
    private function ask(int $characterId, callable $game, string $playthroughId = self::PLAYTHROUGH): array
    {
        $calls = [];
        $refresh = new BglPositionRefresh($this->manager, function (string $method, array $params, int $timeoutMs) use (&$calls, $game): array {
            $calls[] = [$method, $params, $timeoutMs];

            return $game();
        });

        return $refresh->refresh($playthroughId, $characterId) + ['calls' => $calls];
    }

    /**
     * Removes the recorded calls so a game-failure answer can be compared alone.
     *
     * @param array{status: int, body: array<string, mixed>, calls: list<mixed>} $result
     * @return array{status: int, body: array<string, mixed>}
     */
    private function withoutCalls(array $result): array
    {
        unset($result['calls']);

        return $result;
    }

    /**
     * Records a location event so the playthrough's newest game time is $gamets.
     */
    private function recordGameTime(int $gamets): void
    {
        ContextEvent::record(
            self::PLAYTHROUGH, 'location', $gamets, 0, null, [], null, [], ['name' => 'Whiterun'], [], null, null,
            new DateTimeImmutable()
        );
    }

    /**
     * Counts stored samples for one NPC.
     */
    private function countPositions(int $characterId): int
    {
        return (int) $this->database->connection->fetchOne(
            'SELECT COUNT(*) FROM core_bgl_position WHERE playthrough_id = :playthrough AND character_id = :id',
            ['playthrough' => self::PLAYTHROUGH, 'id' => $characterId]
        );
    }

    /**
     * Merges settings into an NPC's metadata.
     *
     * @param array<string, mixed> $settings
     */
    private function setNpc(int $characterId, array $settings): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(metadata, '{settings}', COALESCE(metadata->'settings', '{}'::jsonb) || CAST(:settings AS jsonb)) "
            . 'WHERE character_id = :id',
            ['settings' => json_encode($settings), 'id' => $characterId]
        );
    }

    /**
     * Holds the track worker's lock on another database session.
     */
    private function holdTrackLock(): Connection
    {
        $other = DriverManager::getConnection(PostgresTestSchema::connectionParameters());
        $locked = $other->fetchOne(
            'SELECT pg_try_advisory_lock(hashtext(:worker), :unit)',
            ['worker' => BglTrackWorker::NAME, 'unit' => BglTrackWorker::LOCK]
        );
        self::assertContains($locked, [true, 't', 1, '1']);

        return $other;
    }

    /**
     * Returns a raw sample in Whiterun's exterior as the game sends it.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function sample(string $rid, int $gamets, array $changes = []): array
    {
        return $changes + [
            'rid' => $rid, 'gamets' => $gamets, 'loaded' => false, 'interior' => false,
            'worldspace_rid' => '0000003C', 'cell_rid' => '0000D74D', 'x' => 20100.5, 'y' => -9900.0, 'z' => 1200.0,
            'location_rid' => '00018A56',
        ];
    }
}
