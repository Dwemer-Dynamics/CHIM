<?php

/**
 * Checks the schedule broker against a disposable WebSocket, with no live game.
 *
 * Every test starts its own notify-server. The stand-in socket records the frame
 * that was actually sent and answers only the schedule methods under test.
 */
declare(strict_types=1);

namespace Chim\Tests\GameRpc;

use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\NpcTaskManager\DestinationTask;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\ScheduleManager\ScheduleClock;
use Chim\Managers\ScheduleManager\ScheduleWorker;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\GameRpc\ScheduleBroker;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScheduleBrokerTest extends TestCase
{
    private const NOTIFY_SERVER = __DIR__ . '/../../bin/notify-server.php';
    private const SOCKET = __DIR__ . '/fixtures/schedule-socket.php';
    private const ONCE = __DIR__ . '/fixtures/schedule-once.php';
    private const LISTENER = __DIR__ . '/../../bin/dialogue-websocket-listener.php';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const TOKEN = 'day.1:visit_a';

    /** @var list<resource> */
    private array $processes = [];
    /** @var list<string> */
    private array $directories = [];
    private string $webSocketAddress;
    private string $rpcUrl;

    /**
     * Starts notify-server on two free local ports.
     */
    protected function setUp(): void
    {
        $webSocketPort = self::freePort();
        $httpPort = self::freePort();
        $this->webSocketAddress = "tcp://127.0.0.1:{$webSocketPort}";
        $this->rpcUrl = "http://127.0.0.1:{$httpPort}/rpc";
        $this->start([
            PHP_BINARY, self::NOTIFY_SERVER,
            "--ws-address={$this->webSocketAddress}",
            "--http-address=tcp://127.0.0.1:{$httpPort}",
        ]);
        self::waitForPort($httpPort);
    }

    /**
     * Stops every process and removes the stand-in socket's files.
     */
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->processes = [];
        foreach ($this->directories as $directory) {
            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            @rmdir($directory);
        }
        $this->directories = [];
    }

    /**
     * Drops the socket after each native mutation, restarts the worker, and verifies one handoff.
     * The game fixture preserves its slot across WebSocket reconnects just as a live load does.
     */
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, false, true])]
    #[TestWith([true, false, false, true])]
    public function testWorkerRecoversTravelReleaseAndStayAfterLostReplies(bool $complete, bool $switchLoad, bool $unavailable = false, bool $automatic = false): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            $this->markTestSkipped('PostgreSQL is not reachable.');
        }
        try {
            $db = $schema->connection;
            $db->executeStatement(
                'INSERT INTO core_playthrough (playthrough_id, companion_comment_session, active, created_at, updated_at) '
                . 'VALUES (?, ?, true, NOW(), NOW())', [self::PLAYTHROUGH, self::SESSION]
            );
            $db->executeStatement(
                "INSERT INTO core_npc (character_id, canonical_name, metadata) VALUES (12, 'Lydia', '{\"active\":true}')"
            );
            $db->executeStatement(
                "INSERT INTO core_npc_actor (character_id, plugin, refid) VALUES (12, 'skyrim.esm', '0001A694')"
            );
            $location = (int) $db->fetchOne(
                "INSERT INTO core_location (kind, name, plugin, baseid, position_source, source, created_at, updated_at) "
                . "VALUES ('game','Riverwood','skyrim.esm','00012345','none','fixture',NOW(),NOW()) RETURNING location_id"
            );
            foreach (['000000C0', '00013D3C'] as $rid) {
                $db->executeStatement(
                    "INSERT INTO core_location_marker (location_id, marker_type, plugin, baseid) "
                    . "VALUES (?, 'location_center','skyrim.esm',?)", [$location, $rid]
                );
            }
            $times = ['kind' => 'stay', 'arrive_minute' => 600, 'travel_minutes' => 60, 'duration_minutes' => 120];
            $authored = (new NpcScheduleDAO($db))->write(self::PLAYTHROUGH, 12, null, $times + [
                'name' => 'Riverwood Stay', 'destination_location_id' => $location, 'enabled' => true,
            ], null);
            $this->assertSame(NpcScheduleDAO::ACCEPTED, $authored['outcome'], $authored['reason'] ?? '');
            $schedule = $authored['schedule']['schedule_id'];
            $window = ScheduleClock::occurrence($times, 2, WorldManager::startOffset());
            $directory = $this->freshDirectory();
            $control = static function (int $gamets, bool $arrived, string $drop = '', bool $complete = false) use ($directory): void {
                file_put_contents($directory . '/worker-control.json', json_encode(compact('gamets','arrived','drop','complete'), JSON_THROW_ON_ERROR));
            };
            $reconnect = function () use ($directory): void {
                $ready = $directory . '/connected';
                if (is_file($ready)) {
                    unlink($ready);
                }
                $this->startSocket('worker-recovery', $directory);
            };
            $tick = fn (): string => (new ScheduleWorker($db, $this->broker()))->tick(12, $schedule, 1);
            if ($automatic) {
                // Lose the initial native reply, then reconcile the same token after the game has finished Stay.
                $worker = new \Chim\Workers\NpcSchedule\NpcScheduleWorker($this->broker());
                $run = static fn () => $worker->run(new \Chim\Workers\WorkerLimits());
                $control($window['travel_starts_at'], false, 'travel');
                $reconnect();
                $run();
                $run();
                $control($window['ends_at'], true, '', true);
                $reconnect();
                $run();
                $this->assertSame('arrived', $db->fetchOne('SELECT state FROM core_npc_schedule_occurrence'));
                $this->assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM core_npc_schedule_execution'));
                $view = \Chim\Managers\ScheduleManager\ScheduleEditor::answer([
                    'playthrough_id' => self::PLAYTHROUGH, 'character_id' => 12, 'schedule_id' => null, 'occurrences' => false,
                ], null);
                $this->assertSame('Completed', $view['body']['items'][0]['runtime_status']);

                // The next day gets a separate occurrence. Repeated wakes must not duplicate it.
                $tomorrow = $window['travel_starts_at'] + WorldManager::GAMETS_PER_DAY;
                $control($tomorrow, false);
                $run();
                $run();
                $run();
                $this->assertSame(['arrived', 'dispatched'], $db->fetchFirstColumn(
                    'SELECT state FROM core_npc_schedule_occurrence ORDER BY occurrence_id'
                ));
                $this->assertSame(1, (int) $db->fetchOne('SELECT count(*) FROM core_npc_schedule_execution'));
                return;
            }
            if ($unavailable) {
                $control($window['travel_starts_at'], false, 'unavailable');
                $reconnect();
                $this->assertSame('schedule_unavailable', $tick());
                $this->assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM core_npc_schedule_execution'));
                return;
            }
            $control($window['travel_starts_at'], false, 'travel');
            $reconnect();
            $this->assertSame('try_next_marker', $tick());
            $this->assertSame('game_unconfirmed', $tick());
            $control($window['travel_starts_at'], false);
            $reconnect();
            $this->assertSame('travel_active', $tick());

            $control($window['arrives_at'] + 1000, true, 'release');
            $this->assertSame('game_unconfirmed', $tick());
            $control($window['arrives_at'] + 1000, true, 'stay');
            $reconnect();
            $this->assertSame('game_unconfirmed', $tick());
            $control($window['arrives_at'] + 1000, true);
            $reconnect();
            $this->assertSame('stay_active', $tick());
            $this->assertSame('dispatched', $db->fetchOne('SELECT state FROM core_npc_schedule_occurrence'));

            if ($switchLoad) {
                $db->executeStatement('UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?',
                    ['33333333-3333-4333-8333-333333333333', self::PLAYTHROUGH]);
            }
            $control($window['ends_at'], true, '', $complete);
            $this->assertSame($switchLoad ? 'not_due' : ($complete ? 'stayed' : 'window_ended'), $tick());
            $expectedState = $switchLoad ? 'missed' : ($complete ? 'arrived' : 'dispatched');
            $this->assertSame($expectedState, $db->fetchOne('SELECT state FROM core_npc_schedule_occurrence'));
            $this->assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM core_npc_schedule_execution'));
            $applies = array_values(array_filter($this->requests($directory), static fn (array $call): bool =>
                $call['method'] === 'schedule.task.apply'));
            $this->assertCount(3, $applies);
            $this->assertSame(['travel', 'travel', 'stay'], array_column(array_column($applies, 'params'), 'mode'));
            $this->assertNotSame($applies[1]['params']['operation_token'], $applies[2]['params']['operation_token']);
        } finally {
            $schema->drop();
        }
    }

    /**
     * Drives an authored destination through the broker and the actual task progress store.
     * Lost replies keep the journal; an incompatible authored change cannot receive the proof.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testDestinationTaskNeedsNativeArrivalAndKeepsSaveRollback(bool $cancel, bool $mismatch = false): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            $this->markTestSkipped('PostgreSQL is not reachable.');
        }
        try {
            $db = $schema->connection;
            $db->executeStatement(
                'INSERT INTO core_playthrough (playthrough_id, companion_comment_session, active, created_at, updated_at) '
                . 'VALUES (?, ?, true, NOW(), NOW())', [self::PLAYTHROUGH, self::SESSION]
            );
            $db->executeStatement(
                "INSERT INTO core_npc (character_id, canonical_name, metadata) VALUES (12, 'Lydia', '{\"active\":true}')"
            );
            $db->executeStatement(
                "INSERT INTO core_npc_actor (character_id, plugin, refid) VALUES (12, 'skyrim.esm', '0001A694')"
            );
            $location = (int) $db->fetchOne(
                "INSERT INTO core_location (kind, name, plugin, baseid, position_source, source, created_at, updated_at) "
                . "VALUES ('game','Riverwood','skyrim.esm','00012345','none','fixture',NOW(),NOW()) RETURNING location_id"
            );
            foreach (['000000C0', '00013D3C'] as $rid) {
                $db->executeStatement(
                    "INSERT INTO core_location_marker (location_id, marker_type, plugin, baseid) "
                    . "VALUES (?, 'location_center','skyrim.esm',?)", [$location, $rid]
                );
            }
            $task = 'f813a217-4d68-48fb-96b2-be3fb6ea3c22';
            $authored = NpcTaskDAO::assign(self::PLAYTHROUGH, $task, 12, [
                'format_version' => 1, 'kind' => 'destination', 'destination' => ['location_id' => (string) $location],
            ]);
            $this->assertSame(NpcTaskDAO::ACCEPTED, $authored['outcome'], $authored['reason'] ?? '');
            Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
            $directory = $this->freshDirectory();
            $control = static function (bool $arrived, string $drop = '') use ($directory): void {
                file_put_contents($directory . '/worker-control.json',
                    json_encode(['gamets' => 2500, 'arrived' => $arrived, 'drop' => $drop], JSON_THROW_ON_ERROR));
            };
            $reconnect = function () use ($directory): void {
                $ready = $directory . '/connected';
                if (is_file($ready)) {
                    unlink($ready);
                }
                $this->startSocket('worker-recovery', $directory);
            };
            $tick = fn (): string => (new DestinationTask($db, $this->broker()))->tick($task, 12, 1);
            $progress = fn (): int => (int) $db->fetchOne('SELECT count(*) FROM core_npc_task_progress');

            $control(false, 'travel');
            $reconnect();
            $db->executeStatement(
                "INSERT INTO core_npc_schedule_execution (playthrough_id, session_id, execution) VALUES (?, ?, '{}')",
                [self::PLAYTHROUGH, self::SESSION]
            );
            $this->assertSame('schedule_pending', $tick());
            $db->executeStatement('DELETE FROM core_npc_schedule_execution');
            $this->assertSame('try_next_marker', $tick());
            $this->assertSame('destination_task_pending', (new ScheduleWorker($db, $this->broker()))->tick(12, 1, 1));
            $this->assertSame('other_destination_task_pending', (new DestinationTask($db, $this->broker()))
                ->tick('44444444-4444-4444-8444-444444444444', 12, 1));
            $this->assertSame('game_unconfirmed', $tick());
            $this->assertSame(0, $progress());
            $control(false);
            $reconnect();
            $this->assertSame('travelling', $tick());
            $this->assertSame(0, $progress());
            if ($mismatch) {
                $control(true, 'mismatch');
                $this->assertSame('native_receipt_mismatch', $tick());
                $this->assertSame(0, $progress());
                $this->assertFileDoesNotExist($directory . '/worker-slot.json');
                return;
            }

            $control(true, 'release');
            $this->assertSame('game_unconfirmed', $tick());
            $this->assertSame(0, $progress());
            if ($cancel) {
                $this->assertSame(NpcTaskDAO::ACCEPTED, NpcTaskDAO::cancel(self::PLAYTHROUGH, $task, 12, 1)['outcome']);
            }
            $control(true);
            $reconnect();
            $this->assertSame($cancel ? 'task_changed' : 'completed', $tick());
            $this->assertSame($cancel ? 0 : 1, $progress());
            $this->assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM core_npc_task_destination_run'));
            $applies = array_values(array_filter($this->requests($directory), static fn (array $call): bool =>
                $call['method'] === 'schedule.task.apply'));
            $this->assertCount(2, $applies);
            if (!$cancel) {
                Playthrough::recordSave(self::PLAYTHROUGH, 3000, 50);
                Playthrough::restoreLoad(self::PLAYTHROUGH, 3000, null, '33333333-3333-4333-8333-333333333333');
                $this->assertSame('completed', NpcTaskDAO::listFor(self::PLAYTHROUGH, 12)['tasks'][0]['progress']['state']);
                Playthrough::restoreLoad(self::PLAYTHROUGH, 2000, null, '44444444-4444-4444-8444-444444444444');
                $restored = NpcTaskDAO::listFor(self::PLAYTHROUGH, 12)['tasks'][0];
                $this->assertSame([$task, 'open'], [$restored['task_id'], $restored['progress']['state']]);
            }
        } finally {
            $schema->drop();
        }
    }

    /**
     * With no game connected the clock fails at once and is not retried.
     */
    public function testClockFailsClosedWhenOffline(): void
    {
        $started = microtime(true);
        try {
            $this->broker()->clock(self::PLAYTHROUGH, self::SESSION, 3000);
            $this->fail('A clock call without a game must fail.');
        } catch (GameNotConnectedException $exception) {
            $this->assertStringContainsString('no_game_client', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    /**
     * The clock's witness is beside the game result. Travel and stay are each sent once, without that witness.
     */
    public function testClockWitnessStaysOutsideTheGameFrame(): void
    {
        $directory = $this->startSocket('faithful');
        $broker = $this->broker();
        $clock = $broker->clock(self::PLAYTHROUGH, self::SESSION, 3000);
        $this->assertSame(self::PLAYTHROUGH, $clock['playthrough_id']);
        $this->assertSame(self::SESSION, $clock['session_id']);
        $this->assertSame(4012345678, $clock['gamets']);
        $this->assertMatchesRegularExpression('/\Anw[0-9a-f]{32}\z/', $clock['witness']);

        $actor = ['plugin' => 'Skyrim.esm', 'refid' => '0001A694'];
        $target = ['plugin' => 'Skyrim.esm', 'refid' => '00013D3C'];
        $stayUntil = $clock['gamets'] + 20000000;
        $travel = $broker->apply(
            self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, $actor, $target,
            'travel', null, $clock['gamets'], 3000
        );
        $stay = $broker->apply(
            self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, $actor, $target,
            'stay', $stayUntil, $clock['gamets'], 3000
        );
        $status = $broker->status(self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, 3000);
        $released = $broker->release(self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, 3000);

        $this->assertFalse($travel['unchanged']);
        $this->assertSame('travel', $travel['mode']);
        $this->assertNull($travel['until_gamets']);
        $this->assertFalse($stay['unchanged']);
        $this->assertSame('stay', $stay['mode']);
        $this->assertSame($stayUntil, $stay['until_gamets']);
        $this->assertSame('travelling', $status['state']);
        $this->assertTrue($released['released']);
        $this->assertSame(self::TOKEN, $travel['operation_token']);

        $requests = $this->requests($directory);
        $this->assertSame(
            ['schedule.clock.get', 'schedule.task.apply', 'schedule.task.apply', 'schedule.task.status', 'schedule.task.release'],
            array_column($requests, 'method')
        );
        $this->assertSame(['playthrough_id', 'session_id'], array_keys($requests[0]['params']));
        $this->assertSame($actor, $requests[1]['params']['actor']);
        $this->assertSame($target, $requests[1]['params']['target']);
        $this->assertSame(
            ['playthrough_id', 'session_id', 'operation_token', 'actor', 'target', 'mode', 'until_gamets'],
            array_keys($requests[1]['params'])
        );
        $this->assertSame('travel', $requests[1]['params']['mode']);
        $this->assertNull($requests[1]['params']['until_gamets']);
        $this->assertSame(array_keys($requests[1]['params']), array_keys($requests[2]['params']));
        $this->assertSame('stay', $requests[2]['params']['mode']);
        $this->assertSame($stayUntil, $requests[2]['params']['until_gamets']);
        $this->assertArrayNotHasKey('gamets', $requests[1]['params']);
        $this->assertArrayNotHasKey('gamets', $requests[2]['params']);
        foreach ($requests as $request) {
            $this->assertArrayNotHasKey('witness', $request);
            $this->assertArrayNotHasKey('witness', $request['params']);
        }
    }

    /**
     * A mode or a deadline the native slot would refuse is dropped before the game is asked.
     */
    public function testApplyRefusesADeadlineOutsideTheClock(): void
    {
        $directory = $this->startSocket('faithful');
        $broker = $this->broker();
        $clock = $broker->clock(self::PLAYTHROUGH, self::SESSION, 3000);
        $actor = ['plugin' => 'Skyrim.esm', 'refid' => '0001A694'];
        $target = ['plugin' => 'Skyrim.esm', 'refid' => '00013D3C'];
        $inside = $broker->apply(
            self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, $actor, $target,
            'stay', $clock['gamets'] + 1, $clock['gamets'], 3000
        );
        $this->assertSame('stay', $inside['mode']);
        $this->assertSame($clock['gamets'] + 1, $inside['until_gamets']);

        $refused = [
            ['travel', 1, $clock['gamets']],
            ['stay', null, $clock['gamets']],
            ['stay', $clock['gamets'], $clock['gamets']],
            ['stay', 0, $clock['gamets']],
            ['stay', $clock['gamets'] + 20000001, $clock['gamets']],
            ['sleep', null, $clock['gamets']],
            ['stay', $clock['gamets'] + 1, -1],
        ];
        foreach ($refused as [$mode, $until, $gamets]) {
            try {
                $broker->apply(
                    self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, $actor, $target,
                    $mode, $until, $gamets, 3000
                );
                $this->fail('An apply outside travel or the stay window must fail.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $requests = $this->requests($directory);
        $this->assertSame(['schedule.clock.get', 'schedule.task.apply'], array_column($requests, 'method'));
        $this->assertSame('stay', $requests[1]['params']['mode']);
        $this->assertSame($clock['gamets'] + 1, $requests[1]['params']['until_gamets']);
        $this->assertArrayNotHasKey('witness', $requests[1]);
        $this->assertArrayNotHasKey('witness', $requests[1]['params']);
        $this->assertArrayNotHasKey('gamets', $requests[1]['params']);
    }

    /**
     * A witness from a game that is no longer the newest one is refused before a task is sent.
     */
    public function testReplacedWitnessIsNotDispatched(): void
    {
        $directory = $this->startSocket('faithful');
        $clock = $this->broker()->clock(self::PLAYTHROUGH, self::SESSION, 3000);
        $this->startSocket('idle', $directory);
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . 'idle-connected');

        $started = microtime(true);
        try {
            $this->broker()->status(self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, 3000);
            $this->fail('A task for a replaced game must fail.');
        } catch (GameRpcException $exception) {
            $this->assertStringContainsString('stale_witness', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertSame(['schedule.clock.get'], array_column($this->requests($directory), 'method'));
    }

    /**
     * A success spoken by the previous socket is dropped, and the newest socket's answer is the one kept.
     */
    public function testSuccessFromThePreviousSocketIsDropped(): void
    {
        $directory = $this->startSocket('impostor');
        $broker = $this->broker();
        $clock = $broker->clock(self::PLAYTHROUGH, self::SESSION, 3000);
        $status = $broker->status(self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, 3000);

        $this->assertSame('new', $status['marker']);
        $this->assertSame(self::SESSION, $status['session_id']);
        $this->assertSame(self::TOKEN, $status['operation_token']);
    }

    /**
     * A success that arrives after another game has connected is not returned.
     */
    public function testSuccessAfterReplacementTimesOut(): void
    {
        $directory = $this->startSocket('replaced');
        $resultPath = $directory . DIRECTORY_SEPARATOR . 'result.json';
        $this->start([
            PHP_BINARY, self::ONCE, $this->rpcUrl, $resultPath, '2000', self::PLAYTHROUGH, self::SESSION,
        ]);
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . 'got');
        $this->startSocket('idle', $directory);
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . 'idle-connected');
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'go', '2000');

        $result = $this->readJson($resultPath);
        $this->assertFalse($result['ok']);
        $this->assertSame(GameTimeoutException::class, $result['type']);
        $this->assertFalse($result['notForwarded']);
        $this->assertStringNotContainsString('4012345678', $result['message']);
    }

    /**
     * A success for another load is not accepted, so the call ends as a timeout.
     */
    public function testWrongScopeSuccessIsNotAccepted(): void
    {
        $directory = $this->startSocket('wrong-scope');
        $started = microtime(true);
        try {
            $this->broker()->clock(self::PLAYTHROUGH, self::SESSION, 700);
            $this->fail('A clock answer for another session must not succeed.');
        } catch (GameTimeoutException $exception) {
            $this->assertStringContainsString('700', $exception->getMessage());
            $this->assertFalse($exception->notForwarded);
        }
        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertCount(1, $this->requests($directory));
    }

    /**
     * A game error from the socket that was asked is returned once, with no further call.
     */
    public function testGameErrorIsReturnedOnce(): void
    {
        $directory = $this->startSocket('game-error');
        $clock = $this->broker()->clock(self::PLAYTHROUGH, self::SESSION, 3000);
        try {
            $this->broker()->release(self::PLAYTHROUGH, self::SESSION, $clock['witness'], self::TOKEN, 3000);
            $this->fail('The game error must be returned.');
        } catch (GameCallFailedException $exception) {
            $this->assertSame('session_mismatch', $exception->errorCode);
            $this->assertFalse($exception->notForwarded);
        }
        $this->assertSame(
            ['schedule.clock.get', 'schedule.task.release'],
            array_column($this->requests($directory), 'method')
        );
    }

    /**
     * A witness placed in the game parameters is refused and the game is not asked.
     */
    public function testWitnessInsideParametersIsRefused(): void
    {
        $directory = $this->startSocket('faithful');
        $clock = $this->broker()->clock(self::PLAYTHROUGH, self::SESSION, 3000);
        try {
            (new GameRpcClient($this->rpcUrl))->exchange('schedule.task.status', [
                'playthrough_id' => self::PLAYTHROUGH,
                'session_id' => self::SESSION,
                'operation_token' => self::TOKEN,
                'witness' => $clock['witness'],
            ], 3000, $clock['witness']);
            $this->fail('A witness inside the parameters must be refused.');
        } catch (GameRpcException $exception) {
            $this->assertStringContainsString('witness_outside_params', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
        $this->assertSame(['schedule.clock.get'], array_column($this->requests($directory), 'method'));
    }

    /**
     * The clock issues the witness. Supplying one is refused before the game is asked.
     */
    public function testClockRejectsASuppliedWitness(): void
    {
        $directory = $this->startSocket('faithful');
        try {
            (new GameRpcClient($this->rpcUrl))->exchange(
                'schedule.clock.get',
                ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION],
                3000,
                'nw' . str_repeat('ab', 16)
            );
            $this->fail('The clock must not take a witness.');
        } catch (GameRpcException $exception) {
            $this->assertStringContainsString('unexpected_witness', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
        $this->assertSame([], $this->requests($directory));
    }

    /**
     * A task without the clock's witness is refused before the game is asked.
     */
    public function testTaskWithoutWitnessIsRefused(): void
    {
        $directory = $this->startSocket('faithful');
        try {
            (new GameRpcClient($this->rpcUrl))->call('schedule.task.release', [
                'playthrough_id' => self::PLAYTHROUGH,
                'session_id' => self::SESSION,
                'operation_token' => self::TOKEN,
            ], 3000);
            $this->fail('A task without a witness must be refused.');
        } catch (GameRpcException $exception) {
            $this->assertStringContainsString('witness_required', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
        $this->assertSame([], $this->requests($directory));
    }

    /**
     * An unrelated method still ignores a sibling witness and reaches the game as before.
     */
    public function testUnrelatedMethodIgnoresWitness(): void
    {
        $this->start([PHP_BINARY, self::LISTENER, "--ws={$this->webSocketAddress}"]);
        usleep(300000);
        $answer = (new GameRpcClient($this->rpcUrl))->exchange('ping', [], 3000, 'nw' . str_repeat('ab', 16));
        $this->assertSame(['pong' => true], $answer['result']);
        $this->assertArrayNotHasKey('witness', $answer);
    }

    /**
     * Names that cannot be a load, a witness or a token are refused before notify-server is asked.
     */
    public function testUnusableNamesAreRefusedLocally(): void
    {
        $broker = $this->broker();
        try {
            $broker->clock('PLAYTHROUGH', self::SESSION, 3000);
            $this->fail('A playthrough id must be a lowercase UUID.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        try {
            $broker->status(self::PLAYTHROUGH, self::SESSION, 'witness', self::TOKEN, 3000);
            $this->fail('A task witness must be the clock witness.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        try {
            $broker->release(self::PLAYTHROUGH, self::SESSION, 'nw' . str_repeat('ab', 16), 'token with spaces', 3000);
            $this->fail('An operation token must stay within the game\'s alphabet.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * The caller used by the tests.
     */
    private function broker(): ScheduleBroker
    {
        return new ScheduleBroker(new GameRpcClient($this->rpcUrl));
    }

    /**
     * Starts the stand-in socket and waits until its handshake has finished.
     */
    private function startSocket(string $scenario, ?string $directory = null): string
    {
        $directory ??= $this->freshDirectory();
        $this->start([PHP_BINARY, self::SOCKET, $this->webSocketAddress, $scenario, $directory]);
        $ready = $scenario === 'idle' ? 'idle-connected' : 'connected';
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . $ready);

        return $directory;
    }

    /**
     * Creates a directory the stand-in socket can write into.
     */
    private function freshDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'schedule-broker-' . bin2hex(random_bytes(6));
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create a directory for the schedule socket.');
        }
        $this->directories[] = $directory;

        return $directory;
    }

    /**
     * Reads the frames the stand-in socket recorded.
     *
     * @return list<array<string, mixed>>
     */
    private function requests(string $directory): array
    {
        $path = $directory . DIRECTORY_SEPARATOR . 'requests.log';
        if (!is_file($path)) {
            return [];
        }
        $requests = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $requests[] = $decoded;
            }
        }

        return $requests;
    }

    /**
     * Waits until a file exists.
     */
    private function waitForFile(string $path, int $attempts = 100): void
    {
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if (is_file($path)) {
                return;
            }
            usleep(20000);
        }
        $this->fail('The schedule socket did not reach ' . basename($path) . '.');
    }

    /**
     * Waits for the one-shot clock process to write its outcome.
     *
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        $this->waitForFile($path, 250);
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Starts a background process and remembers it for tearDown.
     *
     * @param array<int, string> $command
     */
    private function start(array $command): void
    {
        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['file', $nullDevice, 'r'], 1 => ['file', $nullDevice, 'w'], 2 => ['file', $nullDevice, 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . implode(' ', $command));
        }
        $this->processes[] = $process;
    }

    /**
     * Returns a local TCP port that is free right now.
     */
    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('Unable to reserve a local port.');
        }
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }

    /**
     * Waits until something accepts connections on the port.
     */
    private static function waitForPort(int $port): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorMessage, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20000);
        }
        throw new RuntimeException("Nothing listens on port {$port}.");
    }
}
