<?php

/**
 * Checks that notify-server allows actor.info.get on the newest game socket only.
 *
 * Every test starts its own notify-server. The stand-in socket never connects to a live game.
 */
declare(strict_types=1);

namespace Chim\Tests\GameRpc;

use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NpcInfoBrokerTest extends TestCase
{
    private const NOTIFY_SERVER = __DIR__ . '/../../bin/notify-server.php';
    private const SOCKET = __DIR__ . '/fixtures/npc-info-socket.php';
    private const LISTENER = __DIR__ . '/../../bin/dialogue-websocket-listener.php';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const REQUEST = '44444444-4444-4444-8444-444444444444';

    /** @var list<resource> */
    private array $processes = [];
    /** @var list<string> */
    private array $directories = [];
    private string $webSocketAddress;
    private string $rpcUrl;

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
     * The method is forwarded. The stand-in listener, which does not implement it, answers unknown_method.
     */
    public function testActorInfoGetReachesTheConnectedGame(): void
    {
        $this->start([PHP_BINARY, self::LISTENER, "--ws={$this->webSocketAddress}"]);
        usleep(300000);

        try {
            $this->client()->call('actor.info.get', $this->params(), 3000);
            $this->fail('The test listener must refuse a method it does not implement.');
        } catch (GameCallFailedException $exception) {
            $this->assertSame('unknown_method', $exception->errorCode);
            $this->assertFalse($exception->notForwarded);
        }
    }

    /**
     * A method that is not on the allow list is refused before a connected game sees it.
     */
    public function testUnlistedMethodIsRefusedBeforeTheGame(): void
    {
        $this->start([PHP_BINARY, self::LISTENER, "--ws={$this->webSocketAddress}"]);
        usleep(300000);

        try {
            $this->client()->call('actor.info.set', $this->params(), 3000);
            $this->fail('An unlisted method must be refused.');
        } catch (GameRpcException $exception) {
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
            $this->assertTrue($exception->notForwarded);
        }
    }

    /**
     * A success that changes the plugin is not the call's answer, so the call times out.
     */
    public function testCrossedPluginEchoIsDropped(): void
    {
        $directory = $this->startSocket('crossed');
        $started = microtime(true);
        try {
            $this->client()->call('actor.info.get', $this->params(), 700);
            $this->fail('A success for another plugin must not be returned.');
        } catch (GameTimeoutException $exception) {
            $this->assertStringContainsString('700', $exception->getMessage());
            $this->assertFalse($exception->notForwarded);
        }
        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertSame(['actor.info.get'], array_column($this->requests($directory), 'method'));
        $this->assertSame('skyrim.esm', $this->requests($directory)[0]['params']['plugin']);
    }

    /**
     * The same five fields, echoed by the socket that was asked while it is still newest, come back.
     */
    public function testFaithfulEchoIsReturned(): void
    {
        $directory = $this->startSocket('faithful');
        $result = $this->client()->call('actor.info.get', $this->params(), 3000);

        $this->assertSame(self::REQUEST, $result['request_id']);
        $this->assertSame('skyrim.esm', $result['plugin']);
        $this->assertSame('0001A694', $result['refid']);
        $this->assertSame(9, $result['stats']['level']);
        $this->assertSame(['actor.info.get'], array_column($this->requests($directory), 'method'));
    }

    /**
     * A faithful success from the socket that was replaced by a newer game is dropped.
     */
    public function testAnswerFromAnOlderSocketIsDropped(): void
    {
        $directory = $this->startSocket('replaced');
        $resultPath = $directory . DIRECTORY_SEPARATOR . 'result.json';
        $this->start([
            PHP_BINARY, self::SOCKET, '--call', $this->rpcUrl, $resultPath, '1500',
            self::PLAYTHROUGH, self::SESSION, self::REQUEST, 'skyrim.esm', '0001A694',
        ]);
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . 'got');
        $this->startSocket('idle', $directory);
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . 'idle-connected');
        file_put_contents($directory . DIRECTORY_SEPARATOR . 'go', '1');

        $result = $this->readJson($resultPath);
        $this->assertFalse($result['ok']);
        $this->assertSame(GameTimeoutException::class, $result['type']);
        $this->assertFalse($result['notForwarded']);
        $this->assertStringNotContainsString('9', $result['message']);
    }

    /**
     * @return array<string, string>
     */
    private function params(): array
    {
        return [
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'request_id' => self::REQUEST,
            'plugin' => 'skyrim.esm',
            'refid' => '0001A694',
        ];
    }

    private function client(): GameRpcClient
    {
        return new GameRpcClient($this->rpcUrl);
    }

    private function startSocket(string $scenario, ?string $directory = null): string
    {
        $directory ??= $this->freshDirectory();
        $this->start([PHP_BINARY, self::SOCKET, $this->webSocketAddress, $scenario, $directory]);
        $this->waitForFile($directory . DIRECTORY_SEPARATOR . ($scenario === 'idle' ? 'idle-connected' : 'connected'));

        return $directory;
    }

    private function freshDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'npc-info-broker-' . bin2hex(random_bytes(6));
        if (!mkdir($directory) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create a directory for the NPC info socket.');
        }
        $this->directories[] = $directory;

        return $directory;
    }

    /**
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

    private function waitForFile(string $path, int $attempts = 100): void
    {
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if (is_file($path)) {
                return;
            }
            usleep(20000);
        }
        $this->fail('The NPC info socket did not reach ' . basename($path) . '.');
    }

    /**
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
     * @param array<int, string> $command
     * @return resource
     */
    private function start(array $command)
    {
        $discard = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['file', $discard, 'r'], 1 => ['file', $discard, 'w'], 2 => ['file', $discard, 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . implode(' ', $command));
        }
        $this->processes[] = $process;

        return $process;
    }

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
