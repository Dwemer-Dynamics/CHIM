<?php

/**
 * Tests game calls end to end: GameRpcClient -> notify-server's POST /rpc -> WebSocket -> the test
 * listener standing in for the DLL, and back. Every test starts its own notify-server on free ports.
 */
declare(strict_types=1);

namespace Chim\Tests\GameRpc;

use Chim\Managers\GameRpc\GameCallCancelledException;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GameRpcClientTest extends TestCase
{
    private const NOTIFY_SERVER = __DIR__ . '/../../bin/notify-server.php';
    private const LISTENER = __DIR__ . '/../../bin/dialogue-websocket-listener.php';

    /** @var array<int, resource> */
    private array $processes = [];
    private string $webSocketAddress;
    private string $rpcUrl;

    /**
     * Starts a notify-server on two free local ports.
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
     * Stops every process the test started.
     */
    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->processes = [];
    }

    /**
     * Without a connected game the call fails at once instead of waiting for its time limit.
     */
    public function testCallWithoutGameReportsNotConnected(): void
    {
        $started = microtime(true);
        try {
            (new GameRpcClient($this->rpcUrl))->call('ping', [], 3000);
            $this->fail('A call without a game must fail.');
        } catch (GameNotConnectedException $exception) {
            $this->assertStringContainsString('no_game_client', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    /**
     * The game's results come back as the call's return value.
     */
    public function testGameAnswersAreReturned(): void
    {
        $this->startListener();
        $client = new GameRpcClient($this->rpcUrl);

        $this->assertSame(['pong' => true], $client->call('ping', [], 3000));

        $inventory = $client->call('actor.inventory.get', ['plugin' => 'Skyrim.esm', 'refid' => '0001A694'], 3000);
        $this->assertSame('0001A694', $inventory['actor']['rid']);
        $this->assertSame('Iron Sword', $inventory['items'][0]['name']);
        $this->assertSame(120, $inventory['gold']);
    }

    /**
     * An error answered by the game keeps its code.
     */
    public function testGameErrorKeepsItsCode(): void
    {
        $this->startListener();

        try {
            (new GameRpcClient($this->rpcUrl))->call('actor.inventory.get', [], 3000);
            $this->fail('A call without its parameters must fail.');
        } catch (GameCallFailedException $exception) {
            $this->assertSame('bad_params', $exception->errorCode);
        }
    }

    /**
     * A method notify-server does not allow never reaches the game.
     */
    public function testUnknownMethodIsRefused(): void
    {
        $this->startListener();

        $this->expectException(GameRpcException::class);
        $this->expectExceptionMessage('HTTP 400');
        (new GameRpcClient($this->rpcUrl))->call('papyrus.anything', [], 3000);
    }

    /** The production broker forwards both dialogue-scoped Background Life methods. */
    public function testDialogueDriveAndReleaseReachTheGame(): void
    {
        $this->startListener();
        $client = new GameRpcClient($this->rpcUrl);
        $scope = ['playthrough_id' => '11111111-1111-4111-8111-111111111111',
            'session_id' => '22222222-2222-4222-8222-222222222222', 'request_id' => '33333333-3333-4333-8333-333333333333'];
        $calls = [
            'bgl.drive.for_dialogue' => $scope + ['actor' => ['rid' => 'FF000014'], 'mode' => 'travel',
                'target' => ['location' => ['plugin' => 'Skyrim.esm', 'baseid' => '00018A56']]],
            'bgl.release.for_dialogue' => $scope + ['actor_rid' => 'FF000014'],
        ];
        foreach ($calls as $method => $params) {
            try {
                $client->call($method, $params, 3000);
                $this->fail('The listener must answer with its unknown-method error.');
            } catch (GameCallFailedException $exception) {
                $this->assertSame('unknown_method', $exception->errorCode);
                $this->assertFalse($exception->notForwarded);
            }
        }
    }

    /**
     * The AI quest progress calls pass notify-server and reach the game, whose own error comes back.
     */
    public function testQuestProgressCallsReachTheGame(): void
    {
        $this->startListener();
        $scope = [
            'playthrough_id' => '11111111-1111-4111-8111-111111111111',
            'session_id' => '22222222-2222-4222-8222-222222222222',
            'quest_id' => '33333333-3333-4333-8333-333333333333',
            'revision' => 1,
        ];
        $calls = [
            'ai_quest.progress.get' => [
                'playthrough_id' => $scope['playthrough_id'],
                'session_id' => $scope['session_id'],
                'quests' => [['quest_id' => $scope['quest_id'], 'revision' => $scope['revision']]],
            ],
            'ai_quest.progress.advance' => $scope + [
                'expected_step' => 0, 'action_id' => '44444444-4444-5444-8444-444444444444', 'event_id' => '15',
            ],
        ];
        foreach ($calls as $method => $params) {
            try {
                (new GameRpcClient($this->rpcUrl))->call($method, $params, 3000);
                $this->fail("The test listener does not implement {$method}.");
            } catch (GameCallFailedException $exception) {
                $this->assertSame('unknown_method', $exception->errorCode);
            }
        }
    }

    /**
     * A slow game times out at the call's limit, and its late answer does not disturb the next call.
     */
    public function testSlowGameTimesOutAndLateAnswerIsDropped(): void
    {
        $this->startListener(['--rpc-delay-ms=1200']);
        $client = new GameRpcClient($this->rpcUrl);

        $started = microtime(true);
        try {
            $client->call('ping', [], 300);
            $this->fail('A slow game must time out.');
        } catch (GameTimeoutException) {
            $this->assertLessThan(1.0, microtime(true) - $started);
        }

        // The listener first sends the late answer, then answers this call after its delay.
        $this->assertSame(['pong' => true], $client->call('ping', [], 5000));
    }

    /**
     * Calls waiting on a game that disconnects fail at once instead of waiting for their limit.
     */
    public function testDisconnectFailsWaitingCalls(): void
    {
        $listener = $this->startListener(['--rpc-delay-ms=4000']);
        $pid = proc_get_status($listener)['pid'];
        $this->start(['sh', '-c', "sleep 0.5; kill {$pid}"]);

        $started = microtime(true);
        try {
            (new GameRpcClient($this->rpcUrl))->call('ping', [], 8000);
            $this->fail('A call to a game that disconnects must fail.');
        } catch (GameNotConnectedException $exception) {
            $this->assertStringContainsString('game_client_disconnected', $exception->getMessage());
            $this->assertFalse($exception->notForwarded);
        }
        $this->assertLessThan(3.0, microtime(true) - $started);
    }

    /**
     * callUntil returns the same answers and errors as call() while the deadline is far.
     */
    public function testCallUntilReturnsGameAnswers(): void
    {
        $this->startListener();
        $client = new GameRpcClient($this->rpcUrl);

        $this->assertSame(['pong' => true], $client->callUntil('ping', [], 3000, self::deadlineIn(3000)));
        try {
            $client->callUntil('actor.inventory.get', [], 3000, self::deadlineIn(3000));
            $this->fail('A call without its parameters must fail.');
        } catch (GameCallFailedException $exception) {
            $this->assertSame('bad_params', $exception->errorCode);
        }
    }

    /**
     * A slow game is given up at the caller's deadline, not at the longer game time limit, and its late answer is dropped.
     */
    public function testCallUntilStopsAtDeadlineWhileGameIsSlow(): void
    {
        $this->startListener(['--rpc-delay-ms=1200']);
        $client = new GameRpcClient($this->rpcUrl);

        $started = hrtime(true);
        $this->expectDeadline(fn () => $client->callUntil('ping', [], 5000, $started + 1000000000));
        $this->assertElapsedBetween($started, 1.0, 1.15);

        $this->assertSame(['pong' => true], $client->callUntil('ping', [], 5000, self::deadlineIn(5000)));
    }

    /**
     * A notify-server that accepts the connection but never answers is given up at the deadline.
     */
    public function testCallUntilStopsAtDeadlineWhenServerStalls(): void
    {
        [$server, $url] = self::stalledServer();

        $started = hrtime(true);
        $this->expectDeadline(fn () => (new GameRpcClient($url))->callUntil('ping', [], 5000, $started + 1000000000));
        $this->assertElapsedBetween($started, 1.0, 1.15);
        fclose($server);
    }

    /**
     * A call that is already cancelled or past its deadline, or is cancelled while curl is set up, is never sent.
     */
    public function testCallUntilSendsNothingWhenAlreadyDue(): void
    {
        [$server, $url] = self::stalledServer();
        $client = new GameRpcClient($url);

        $checks = 0;
        // The third check is the one just before curl's first step.
        foreach ([fn () => true, function () use (&$checks): bool { return ++$checks >= 3; }] as $cancelWhen) {
            try {
                $client->callUntil('ping', [], 3000, self::deadlineIn(3000), $cancelWhen);
                $this->fail('A cancelled call must fail.');
            } catch (GameCallCancelledException) {
            }
        }
        $this->assertSame(3, $checks);
        $this->expectDeadline(fn () => $client->callUntil('ping', [], 3000, hrtime(true) - 1));

        $this->assertFalse(@stream_socket_accept($server, 0), 'Nothing may reach notify-server.');
        fclose($server);
    }

    /**
     * Cancelling while the game is slow stops the wait within about one check interval.
     */
    public function testCallUntilStopsWhenCancelledWhileWaiting(): void
    {
        $this->startListener(['--rpc-delay-ms=1200']);

        $started = hrtime(true);
        try {
            (new GameRpcClient($this->rpcUrl))->callUntil(
                'ping',
                [],
                5000,
                self::deadlineIn(5000),
                fn () => hrtime(true) - $started > 200000000
            );
            $this->fail('A cancelled call must fail.');
        } catch (GameCallCancelledException) {
        }
        $this->assertElapsedBetween($started, 0.2, 0.35);
    }

    /**
     * A successful answer that is only seen after the deadline is rejected.
     */
    public function testCallUntilRejectsAnAnswerSeenAfterTheDeadline(): void
    {
        $this->startListener();
        $checks = 0;
        // The first three checks happen before sending; later ones wait until the game has answered and the deadline passed.
        $slowCheck = function () use (&$checks): bool {
            if (++$checks > 3) {
                usleep(400000);
            }

            return false;
        };

        $this->expectDeadline(fn () => (new GameRpcClient($this->rpcUrl))->callUntil('ping', [], 3000, self::deadlineIn(300), $slowCheck));
    }

    /**
     * callUntil refuses a success without a result and an oversized or non-JSON answer; call() keeps returning [] for the first.
     */
    public function testCallUntilRefusesMalformedAnswers(): void
    {
        $noResult = $this->fakeServer('{"ok":true}');
        $this->assertSame([], (new GameRpcClient($noResult))->call('ping', [], 3000));

        $answers = [
            [$noResult, 'without a result'],
            [$this->fakeServer('{"ok":true,"result":{}}', 1100000), 'could not be reached'],
            [$this->fakeServer('not json'), 'HTTP 200'],
        ];
        foreach ($answers as [$url, $message]) {
            try {
                (new GameRpcClient($url))->callUntil('ping', [], 3000, self::deadlineIn(3000));
                $this->fail("A malformed answer must fail ({$message}).");
            } catch (GameRpcException $exception) {
                $this->assertSame(GameRpcException::class, $exception::class);
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    /**
     * Runs the call and checks that it fails with GameDeadlineExceededException.
     */
    private function expectDeadline(Closure $call): void
    {
        try {
            $call();
            $this->fail('The call must pass its deadline.');
        } catch (GameDeadlineExceededException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Checks the seconds passed since an hrtime(true) start.
     */
    private function assertElapsedBetween(int $startedNs, float $minimum, float $maximum): void
    {
        $elapsed = (hrtime(true) - $startedNs) / 1e9;
        $this->assertGreaterThanOrEqual($minimum, $elapsed);
        $this->assertLessThan($maximum, $elapsed);
    }

    /**
     * Returns an hrtime(true) deadline the given number of milliseconds from now.
     */
    private static function deadlineIn(int $milliseconds): int
    {
        return hrtime(true) + $milliseconds * 1000000;
    }

    /**
     * Opens a local port that takes connections but never accepts or answers them.
     *
     * @return array{0: resource, 1: string}
     */
    private static function stalledServer(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($server, false);

        return [$server, "http://{$address}/rpc"];
    }

    /**
     * Starts a tiny HTTP server that answers every request with the body, followed by $padding spaces.
     */
    private function fakeServer(string $body, int $padding = 0): string
    {
        $port = self::freePort();
        $code = <<<'PHP'
            $server = stream_socket_server("tcp://127.0.0.1:{$argv[1]}");
            $body = $argv[2] . str_repeat(' ', (int) $argv[3]);
            while ($client = stream_socket_accept($server, 30)) {
                fread($client, 65536);
                @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
                stream_socket_shutdown($client, STREAM_SHUT_WR);
                while (!feof($client) && @fread($client, 65536) !== '') {
                }
                fclose($client);
            }
            PHP;
        $this->start([PHP_BINARY, '-r', $code, (string) $port, $body, (string) $padding]);
        self::waitForPort($port);

        return "http://127.0.0.1:{$port}/rpc";
    }

    /**
     * Starts the test listener, which stands in for the DLL, and waits until notify-server has it.
     *
     * @param array<int, string> $options
     * @return resource
     */
    private function startListener(array $options = [])
    {
        $process = $this->start(array_merge([PHP_BINARY, self::LISTENER, "--ws={$this->webSocketAddress}"], $options));
        // The handshake is quick; this leaves time for notify-server to mark the client ready.
        usleep(300000);

        return $process;
    }

    /**
     * Starts a background process with its output discarded, and remembers it for tearDown.
     *
     * @param array<int, string> $command
     * @return resource
     */
    private function start(array $command)
    {
        $process = proc_open(
            $command,
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . implode(' ', $command));
        }
        $this->processes[] = $process;

        return $process;
    }

    /**
     * Returns a local TCP port that is free right now.
     */
    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($address, strrpos($address, ':') + 1);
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
