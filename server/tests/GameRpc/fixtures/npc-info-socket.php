<?php

/**
 * Disposable stand-in for the game WebSocket, used only by NpcInfoBrokerTest.
 *
 * It finishes the handshake notify-server expects and answers actor.info.get
 * the way the named scenario says. It never connects to a live game.
 *
 *   php npc-info-socket.php <tcp-address> <scenario> <directory>
 *   php npc-info-socket.php --call <rpc-url> <result-path> <timeout-ms> <playthrough> <session> <request> <plugin> <refid>
 */
declare(strict_types=1);

if (($argv[1] ?? '') === '--call') {
    require dirname(__DIR__, 3) . '/vendor/autoload.php';
    $client = new Chim\Managers\GameRpc\GameRpcClient($argv[2]);
    try {
        $result = $client->call('actor.info.get', [
            'playthrough_id' => $argv[5],
            'session_id' => $argv[6],
            'request_id' => $argv[7],
            'plugin' => $argv[8],
            'refid' => $argv[9],
        ], (int) $argv[4]);
        $outcome = ['ok' => true, 'result' => $result];
    } catch (Throwable $exception) {
        $outcome = [
            'ok' => false,
            'type' => $exception::class,
            'message' => $exception->getMessage(),
            'notForwarded' => $exception instanceof Chim\Managers\GameRpc\GameRpcException && $exception->notForwarded,
        ];
    }
    file_put_contents($argv[3], json_encode($outcome, JSON_THROW_ON_ERROR));
    exit(0);
}

$address = $argv[1] ?? '';
$scenario = $argv[2] ?? '';
$directory = $argv[3] ?? '';
if ($address === '' || $scenario === '' || $directory === '' || !is_dir($directory)) {
    fwrite(STDERR, "Usage: npc-info-socket.php <tcp-address> <scenario> <directory>\n");
    exit(1);
}

/**
 * @return resource
 */
function connectSocket(string $address)
{
    $socket = stream_socket_client($address, $errorNumber, $errorMessage, 5);
    if ($socket === false) {
        throw new RuntimeException("Unable to connect: {$errorMessage} ({$errorNumber})");
    }
    stream_set_timeout($socket, 5);
    $key = base64_encode(random_bytes(16));
    $written = fwrite($socket, "GET / HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\n"
        . "Connection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
    if ($written === false) {
        throw new RuntimeException('Unable to send the WebSocket handshake.');
    }
    $response = '';
    while (!str_contains($response, "\r\n\r\n")) {
        $chunk = fread($socket, 1024);
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('The WebSocket handshake was closed.');
        }
        $response .= $chunk;
    }
    if (!str_starts_with($response, 'HTTP/1.1 101')) {
        throw new RuntimeException('The WebSocket server rejected the handshake.');
    }
    stream_set_timeout($socket, 2);

    return $socket;
}

/**
 * @param resource $socket
 */
function readBytes($socket, int $length): ?string
{
    $value = '';
    while (strlen($value) < $length) {
        $chunk = fread($socket, $length - strlen($value));
        if ($chunk === false || $chunk === '') {
            $timedOut = stream_get_meta_data($socket)['timed_out'] ?? false;
            if ($timedOut === true && $value === '') {
                return null;
            }
            if ($value === '') {
                return null;
            }
            throw new RuntimeException('The WebSocket frame was truncated.');
        }
        $value .= $chunk;
    }

    return $value;
}

/**
 * @param resource $socket
 * @return array<string, mixed>|null
 */
function nextText($socket): ?array
{
    while (true) {
        $header = readBytes($socket, 2);
        if ($header === null) {
            if ((stream_get_meta_data($socket)['timed_out'] ?? false) === true) {
                continue;
            }

            return null;
        }
        $opcode = ord($header[0]) & 0x0f;
        $length = ord($header[1]) & 0x7f;
        if ($length === 126) {
            $extended = readBytes($socket, 2);
            if ($extended === null) {
                return null;
            }
            $length = unpack('n', $extended)[1];
        } elseif ($length === 127) {
            $extended = readBytes($socket, 8);
            if ($extended === null) {
                return null;
            }
            $parts = unpack('N2', $extended);
            $length = $parts[2];
        }
        $payload = $length === 0 ? '' : readBytes($socket, $length);
        if ($payload === null) {
            return null;
        }
        if ($opcode === 0x9) {
            sendClientFrame($socket, 0xA, $payload);
            continue;
        }
        if ($opcode !== 0x1) {
            continue;
        }
        $message = json_decode($payload, true);

        return is_array($message) ? $message : null;
    }
}

/**
 * @param resource $socket
 * @return array<string, mixed>
 */
function nextRequest($socket): array
{
    while (true) {
        $message = nextText($socket);
        if ($message === null) {
            throw new RuntimeException('The WebSocket closed before an NPC info call arrived.');
        }
        if (($message['type'] ?? null) === 'rpc.request') {
            return $message;
        }
    }
}

/**
 * @param resource $socket
 */
function sendClientFrame($socket, int $opcode, string $payload): void
{
    $length = strlen($payload);
    $mask = random_bytes(4);
    $masked = '';
    for ($index = 0; $index < $length; $index++) {
        $masked .= $payload[$index] ^ $mask[$index % 4];
    }
    $lengthBytes = $length < 126 ? chr(0x80 | $length) : chr(0x80 | 126) . pack('n', $length);
    if (fwrite($socket, chr(0x80 | $opcode) . $lengthBytes . $mask . $masked) === false) {
        throw new RuntimeException('Unable to send a WebSocket frame.');
    }
}

/**
 * @param array<string, mixed> $request
 */
function logRequest(string $directory, array $request): void
{
    file_put_contents(
        $directory . DIRECTORY_SEPARATOR . 'requests.log',
        json_encode($request, JSON_THROW_ON_ERROR) . "\n",
        FILE_APPEND
    );
}

function mark(string $directory, string $name): void
{
    file_put_contents($directory . DIRECTORY_SEPARATOR . $name, '1');
}

/**
 * @param array<string, mixed> $request
 * @return array<string, mixed>
 */
function echoed(array $request, string $plugin): array
{
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];

    return [
        'playthrough_id' => $params['playthrough_id'] ?? null,
        'session_id' => $params['session_id'] ?? null,
        'request_id' => $params['request_id'] ?? null,
        'plugin' => $plugin,
        'refid' => $params['refid'] ?? null,
        'rid' => '0001A694',
        'stats' => ['level' => 9],
        'skills' => [],
    ];
}

/**
 * @param resource $socket
 * @param array<string, mixed> $request
 * @param array<string, mixed> $result
 */
function succeed($socket, array $request, array $result): void
{
    sendClientFrame($socket, 0x1, json_encode([
        'type' => 'rpc.response',
        'id' => $request['id'],
        'ok' => true,
        'result' => $result,
    ], JSON_THROW_ON_ERROR));
}

if ($scenario === 'idle') {
    $socket = connectSocket($address);
    mark($directory, 'idle-connected');
    while (nextText($socket) !== null) {
    }
    exit(0);
}

$socket = connectSocket($address);
mark($directory, 'connected');
$request = nextRequest($socket);
logRequest($directory, $request);
if ($scenario === 'replaced') {
    mark($directory, 'got');
    $go = $directory . DIRECTORY_SEPARATOR . 'go';
    for ($attempt = 0; $attempt < 250 && !is_file($go); $attempt++) {
        usleep(20000);
    }
    if (!is_file($go)) {
        throw new RuntimeException('The replaced-socket test did not release the answer.');
    }
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];
    succeed($socket, $request, echoed($request, is_string($params['plugin'] ?? null) ? $params['plugin'] : ''));
    $resultPath = $directory . DIRECTORY_SEPARATOR . 'result.json';
    $openUntil = microtime(true) + 3;
    while (microtime(true) < $openUntil && !is_file($resultPath)) {
        usleep(20000);
    }
    exit(0);
}

$params = is_array($request['params'] ?? null) ? $request['params'] : [];
$plugin = is_string($params['plugin'] ?? null) ? $params['plugin'] : '';
if ($scenario === 'crossed') {
    $plugin = 'other.esp';
}
succeed($socket, $request, echoed($request, $plugin));
while (nextText($socket) !== null) {
}
exit(0);
