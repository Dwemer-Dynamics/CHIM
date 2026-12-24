<?php

/**
 * Disposable stand-in for the game WebSocket, used only by ScheduleBrokerTest.
 *
 * It finishes the handshake notify-server expects and answers the schedule calls
 * that test names. It never connects to a live game.
 */
declare(strict_types=1);

$address = $argv[1] ?? '';
$scenario = $argv[2] ?? '';
$directory = $argv[3] ?? '';
if ($address === '' || $scenario === '' || $directory === '' || !is_dir($directory)) {
    fwrite(STDERR, "Usage: schedule-socket.php <tcp-address> <scenario> <directory>\n");
    exit(1);
}

/**
 * Connects one client and finishes the WebSocket handshake.
 *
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
 * Reads exactly $length bytes. A read timeout with no bytes returns null so the caller can keep the socket open.
 *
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
 * Reads one unmasked text frame from notify-server, answering a ping with a pong.
 *
 * Returns null when the socket has closed. A timeout keeps waiting.
 *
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
 * Reads until notify-server sends an rpc.request.
 *
 * @param resource $socket
 * @return array<string, mixed>
 */
function nextRequest($socket): array
{
    while (true) {
        $message = nextText($socket);
        if ($message === null) {
            throw new RuntimeException('The WebSocket closed before a schedule call arrived.');
        }
        if (($message['type'] ?? null) === 'rpc.request') {
            return $message;
        }
    }
}

/**
 * Sends a masked client frame.
 *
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
 * Records the exact frame notify-server sent, so a test can see that the witness was left out.
 *
 * @param array<string, mixed> $request
 */
function logRequest(string $directory, array $request): void
{
    file_put_contents($directory . DIRECTORY_SEPARATOR . 'requests.log', json_encode($request, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
}

/**
 * Marks a step for the test that is driving this process.
 */
function mark(string $directory, string $name): void
{
    file_put_contents($directory . DIRECTORY_SEPARATOR . $name, '1');
}

/**
 * Builds a successful result that repeats the scope the call carried, then the method's own fields.
 *
 * @param array<string, mixed> $request
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function echoed(array $request, array $extra): array
{
    $params = is_array($request['params'] ?? null) ? $request['params'] : [];
    foreach (['playthrough_id', 'session_id', 'operation_token'] as $field) {
        if (array_key_exists($field, $params)) {
            $extra[$field] = $params[$field];
        }
    }

    return $extra;
}

/**
 * Sends one rpc.response for the request's id.
 *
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

/**
 * Sends a game error for the request's id.
 *
 * @param resource $socket
 * @param array<string, mixed> $request
 */
function failCall($socket, array $request, string $code): void
{
    sendClientFrame($socket, 0x1, json_encode([
        'type' => 'rpc.response',
        'id' => $request['id'],
        'ok' => false,
        'error' => ['code' => $code, 'message' => $code],
    ], JSON_THROW_ON_ERROR));
}

/**
 * The fields this stand-in adds for a schedule method it knows.
 *
 * @return array<string, mixed>|null
 */
function extraFor(string $method): ?array
{
    return match ($method) {
        'schedule.clock.get' => ['gamets' => 4012345678],
        'schedule.task.apply' => ['actor_rid' => '0001A694', 'target_rid' => '00013D3C', 'unchanged' => false],
        'schedule.task.status' => [
            'actor_rid' => '0001A694', 'target_rid' => '00013D3C', 'state' => 'travelling',
            'package_observed' => true, 'distance' => null, 'actor_loaded' => true,
        ],
        'schedule.task.release' => ['released' => true, 'disposition' => null],
        default => null,
    };
}

/**
 * Answers schedule calls on one socket until the process is stopped.
 *
 * @param resource $socket
 */
function answerLoop($socket, string $directory, string $scenario): void
{
    while (true) {
        $request = nextRequest($socket);
        logRequest($directory, $request);
        $method = $request['method'] ?? '';
        if (!is_string($method)) {
            continue;
        }
        $extra = extraFor($method);
        if ($extra === null) {
            failCall($socket, $request, 'unknown_method');
            continue;
        }
        if ($scenario === 'game-error' && str_starts_with($method, 'schedule.task.')) {
            failCall($socket, $request, 'session_mismatch');
            continue;
        }
        $result = echoed($request, $extra);
        if ($method === 'schedule.task.apply' && is_array($request['params'] ?? null)) {
            foreach (['mode', 'until_gamets'] as $field) {
                if (array_key_exists($field, $request['params'])) {
                    $result[$field] = $request['params'][$field];
                }
            }
        }
        if ($scenario === 'wrong-scope' && $method === 'schedule.clock.get') {
            $result['session_id'] = '33333333-3333-4333-8333-333333333333';
        }
        succeed($socket, $request, $result);
    }
}

if ($scenario === 'idle') {
    $socket = connectSocket($address);
    mark($directory, 'idle-connected');
    while (nextText($socket) !== null) {
    }
    exit(0);
}

if ($scenario === 'replaced') {
    $socket = connectSocket($address);
    mark($directory, 'connected');
    $request = nextRequest($socket);
    logRequest($directory, $request);
    mark($directory, 'got');
    $go = $directory . DIRECTORY_SEPARATOR . 'go';
    for ($attempt = 0; $attempt < 250 && !is_file($go); $attempt++) {
        usleep(20000);
    }
    if (!is_file($go)) {
        throw new RuntimeException('The replaced-socket test did not release the answer.');
    }
    // The file names the caller's HTTP deadline in milliseconds. The stale success
    // has to be on the wire while this socket is still up, or the close is a disconnect.
    $timeoutMs = (int) trim((string) file_get_contents($go));
    if ($timeoutMs < 1) {
        throw new RuntimeException('The replaced-socket test did not name its HTTP deadline.');
    }
    stream_set_write_buffer($socket, 0);
    succeed($socket, $request, echoed($request, ['gamets' => 4012345678]));
    if (fflush($socket) === false) {
        throw new RuntimeException('Unable to send the superseded schedule answer.');
    }
    $resultPath = $directory . DIRECTORY_SEPARATOR . 'result.json';
    $openUntil = microtime(true) + ($timeoutMs / 1000) + 0.75;
    while (microtime(true) < $openUntil && !is_file($resultPath)) {
        usleep(20000);
    }
    exit(0);
}

if ($scenario === 'impostor') {
    $older = connectSocket($address);
    $newer = connectSocket($address);
    mark($directory, 'connected');
    while (true) {
        $request = nextRequest($newer);
        logRequest($directory, $request);
        $method = is_string($request['method'] ?? null) ? $request['method'] : '';
        $extra = extraFor($method);
        if ($extra === null) {
            failCall($newer, $request, 'unknown_method');
            continue;
        }
        if (str_starts_with($method, 'schedule.task.')) {
            succeed($older, $request, echoed($request, $extra + ['marker' => 'old']));
            usleep(50000);
            succeed($newer, $request, echoed($request, $extra + ['marker' => 'new']));
            continue;
        }
        succeed($newer, $request, echoed($request, $extra));
    }
}

if (in_array($scenario, ['faithful', 'wrong-scope', 'game-error'], true)) {
    $socket = connectSocket($address);
    mark($directory, 'connected');
    answerLoop($socket, $directory, $scenario);
}


if ($scenario === 'worker-recovery') {
    $socket = connectSocket($address);
    mark($directory, 'connected');
    while (true) {
        $request = nextRequest($socket);
        logRequest($directory, $request);
        $params = $request['params'];
        $method = $request['method'];
        $control = json_decode(file_get_contents($directory . '/worker-control.json'), true, 512, JSON_THROW_ON_ERROR);
        $path = $directory . '/worker-slot.json';
        $slot = is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
        if ($method === 'schedule.clock.get') {
            succeed($socket, $request, echoed($request, ['gamets' => $control['gamets']]));
            continue;
        }
        if (($control['drop'] ?? '') === 'unavailable') {
            failCall($socket, $request, 'schedule_unavailable');
            continue;
        }
        $token = $params['operation_token'];
        if ($method === 'schedule.task.apply') {
            if ($params['target']['refid'] === '000000C0') {
                failCall($socket, $request, 'target_unavailable');
                continue;
            }
            $slot = [
                'token' => $token, 'mode' => $params['mode'], 'until_gamets' => $params['until_gamets'],
                'stay_at' => $params['stay_at'] ?? null,
                'actor_rid' => $params['actor']['refid'], 'target_rid' => $params['target']['refid'],
            ];
            file_put_contents($path, json_encode($slot, JSON_THROW_ON_ERROR));
            if (($control['drop'] ?? '') === $params['mode']) {
                exit(0);
            }
            succeed($socket, $request, echoed($request, $slot));
            continue;
        }
        if ($method === 'schedule.task.release') {
            if ($slot !== null && $slot['token'] === $token) {
                unlink($path);
            }
            if (($control['drop'] ?? '') === 'release') {
                exit(0);
            }
            succeed($socket, $request, echoed($request, ['released' => $slot !== null && $slot['token'] === $token]));
            continue;
        }
        if ($slot === null || $slot['token'] !== $token) {
            failCall($socket, $request, 'not_held');
        } elseif (isset($slot['stay_at']) && $control['gamets'] >= $slot['until_gamets']) {
            succeed($socket, $request, echoed($request, $slot + [
                'state' => 'stayed', 'disposition' => 'expired', 'stay_complete' => true, 'observed_arrival' => $slot['stay_at'],
            ]));
        } elseif ($slot['mode'] === 'stay' && $control['gamets'] >= $slot['until_gamets']) {
            $complete = $control['complete'] ?? false;
            succeed($socket, $request, echoed($request, [
                'state' => $complete ? 'stayed' : 'expired', 'disposition' => 'expired', 'stay_complete' => $complete,
            ]));
        } else {
            $state = $slot['mode'] === 'stay' ? 'staying' : ($control['arrived'] ? 'arrived' : 'travelling');
            $receipt = $slot;
            if (($control['drop'] ?? '') === 'mismatch') {
                $receipt['target_rid'] = '00013D3D';
            }
            succeed($socket, $request, echoed($request, $receipt + [
                'state' => $state, 'actor_loaded' => true, 'within_radius' => $control['arrived'], 'package_observed' => true,
            ]));
        }
    }
}

fwrite(STDERR, "Unknown schedule socket scenario.\n");
exit(1);
