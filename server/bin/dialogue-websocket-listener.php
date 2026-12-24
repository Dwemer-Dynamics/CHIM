<?php

/**
 * Simulates the DLL WebSocket connection and prints notifications received from notify-server.
 *
 * It also answers the game calls notify-server forwards ("rpc.request") with
 * fake data, so POST /rpc can be tried without the game: "ping" and
 * "actor.inventory.get" are answered, anything else gets unknown_method.
 * --rpc-delay-ms=N waits N milliseconds before each answer, to try time limits.
 *
 * Run while bin/notify-server.php is active:
 *
 *   php bin/dialogue-websocket-listener.php
 *
 * Use another listener address when needed:
 *
 *   php bin/dialogue-websocket-listener.php --ws=tcp://127.0.0.1:8101
 *
 * Apache-proxied WebSocket endpoint:
 *
 *   php bin/dialogue-websocket-listener.php --ws=http://127.0.0.1:8100/chim/ws
 *
 * Override the messages API endpoint when needed:
 *
 *   php bin/dialogue-websocket-listener.php --ws=http://127.0.0.1:8100/chim/ws \
 *       --api=http://127.0.0.1:8100/chim/api/v1
 */
declare(strict_types=1);

$options = getopt('', ['ws:', 'api:', 'rpc-delay-ms:']);
$address = $options['ws'] ?? 'tcp://127.0.0.1:8101';
$apiAddress = $options['api'] ?? deriveApiAddress($address);
$rpcDelayMs = max(0, (int) ($options['rpc-delay-ms'] ?? 0));
$socket = connectToWebSocket($address);

echo "Connected to {$address}\n";

try {
    while (true) {
        $frame = readServerFrame($socket);
        if ($frame === null) {
            echo "WebSocket connection closed.\n";
            break;
        }

        if ($frame['opcode'] === 0x1) {
            $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v P');
            echo '[' . $timestamp . '] ' . $frame['payload'] . PHP_EOL;
            if (answerRpcRequest($socket, $frame['payload'], $rpcDelayMs)) {
                continue;
            }
            fetchAvailableMessage($frame['payload'], $apiAddress);
            continue;
        }

        if ($frame['opcode'] === 0x8) {
            echo "WebSocket close received.\n";
            break;
        }

        if ($frame['opcode'] === 0x9) {
            sendClientFrame($socket, 0xA, $frame['payload']);
        }
    }
} finally {
    fclose($socket);
}

/**
 * Opens a TCP socket and completes the WebSocket handshake.
 *
 * @return resource
 */
function connectToWebSocket(string $address)
{
    $connection = parseWebSocketAddress($address);
    $context = null;
    if ($connection['tls']) {
        $context = stream_context_create([
            'ssl' => [
                'peer_name' => $connection['host'],
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
    }

    $socket = stream_socket_client(
        $connection['transport'],
        $errorNumber,
        $errorMessage,
        5,
        STREAM_CLIENT_CONNECT,
        $context
    );
    if ($socket === false) {
        throw new RuntimeException("Unable to connect to {$address}: {$errorMessage} ({$errorNumber})");
    }

    stream_set_timeout($socket, 5);
    $key = base64_encode(random_bytes(16));
    $request = "GET {$connection['path']} HTTP/1.1\r\n"
        . "Host: {$connection['hostHeader']}\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\n"
        . "Sec-WebSocket-Version: 13\r\n\r\n";

    if (fwrite($socket, $request) === false) {
        fclose($socket);
        throw new RuntimeException('Unable to send the WebSocket handshake.');
    }

    $response = '';
    while (!str_contains($response, "\r\n\r\n")) {
        $chunk = fread($socket, 1024);
        if ($chunk === false || $chunk === '') {
            fclose($socket);
            throw new RuntimeException('The WebSocket handshake was closed.');
        }
        $response .= $chunk;
        if (strlen($response) > 16384) {
            fclose($socket);
            throw new RuntimeException('The WebSocket handshake response is too large.');
        }
    }

    if (!str_starts_with($response, "HTTP/1.1 101")) {
        fclose($socket);
        throw new RuntimeException('The WebSocket server rejected the handshake.');
    }

    // PHP treats a zero stream timeout as an immediate read timeout.
    stream_set_timeout($socket, 86400);
    return $socket;
}

/**
 * Converts a direct or HTTP(S)-proxied WebSocket URL into a socket target.
 *
 * @return array{transport: string, host: string, hostHeader: string, path: string, tls: bool}
 */
function parseWebSocketAddress(string $address): array
{
    $parts = parse_url($address);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
        throw new InvalidArgumentException(
            'The --ws value must be a URL such as tcp://127.0.0.1:8101 or http://127.0.0.1:8100/chim/ws.'
        );
    }

    $scheme = strtolower($parts['scheme']);
    $supportedSchemes = ['tcp', 'http', 'https', 'ws', 'wss', 'ssl'];
    if (!in_array($scheme, $supportedSchemes, true)) {
        throw new InvalidArgumentException(
            "Unsupported WebSocket URL scheme '{$parts['scheme']}'. Use tcp, ws, wss, http, or https."
        );
    }

    $tls = in_array($scheme, ['https', 'wss', 'ssl'], true);
    $port = $parts['port'] ?? ($tls ? 443 : ($scheme === 'tcp' ? 8101 : 80));
    $host = $parts['host'];
    $hostForSocket = str_contains($host, ':') ? "[{$host}]" : $host;
    $hostHeader = $hostForSocket;
    if (isset($parts['port']) && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
        $hostHeader .= ':' . $parts['port'];
    }

    $path = $parts['path'] ?? '/';
    if ($path === '') {
        $path = '/';
    }
    if (isset($parts['query'])) {
        $path .= '?' . $parts['query'];
    }

    $transportScheme = $tls ? 'ssl' : 'tcp';
    $transport = "{$transportScheme}://{$hostForSocket}:{$port}";

    return [
        'transport' => $transport,
        'host' => $host,
        'hostHeader' => $hostHeader,
        'path' => $path,
        'tls' => $tls,
    ];
}

/**
 * Derives the API v1 base URL from an HTTP(S)-proxied WebSocket URL.
 */
function deriveApiAddress(string $address): string
{
    $parts = parse_url($address);
    if ($parts !== false && isset($parts['scheme'], $parts['host'])) {
        $scheme = strtolower($parts['scheme']);
        if (in_array($scheme, ['http', 'https'], true)) {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $path = $parts['path'] ?? '';
            $basePath = preg_replace('#/ws/?$#', '', $path);
            if (!is_string($basePath)) {
                throw new RuntimeException('Unable to derive the API path from the WebSocket URL.');
            }

            return "{$scheme}://{$parts['host']}{$port}" . rtrim($basePath, '/') . '/api/v1';
        }
    }

    return 'http://localhost:8100/chim/api/v1';
}

/**
 * Answers an "rpc.request" from notify-server with fake game data; returns false for any other frame.
 *
 * The answers have the same shape the DLL sends, so the server side can be
 * tested end to end without Skyrim.
 *
 * @param resource $socket
 */
function answerRpcRequest($socket, string $payload, int $delayMs): bool
{
    $request = json_decode($payload, true);
    if (!is_array($request) || ($request['type'] ?? null) !== 'rpc.request' || !is_string($request['id'] ?? null)) {
        return false;
    }
    if ($delayMs > 0) {
        usleep($delayMs * 1000);
    }

    $params = is_array($request['params'] ?? null) ? $request['params'] : [];
    $answer = ['type' => 'rpc.response', 'id' => $request['id'], 'ok' => true];
    switch ($request['method'] ?? null) {
        case 'ping':
            $answer['result'] = ['pong' => true];
            break;
        case 'actor.inventory.get':
            if (!is_string($params['plugin'] ?? null) || !is_string($params['refid'] ?? null)) {
                $answer = ['type' => 'rpc.response', 'id' => $request['id'], 'ok' => false,
                    'error' => ['code' => 'bad_params', 'message' => 'plugin and refid are required']];
                break;
            }
            $answer['result'] = [
                'actor' => ['rid' => $params['refid'], 'name' => 'Test Actor'],
                'items' => [
                    ['rid' => '00012EB7', 'plugin' => 'Skyrim.esm', 'name' => 'Iron Sword', 'type' => 'WEAP',
                        'count' => 1, 'equipped' => true, 'value' => 25, 'weight' => 9.0],
                ],
                'gold' => 120,
                'truncated' => false,
            ];
            break;
        default:
            $answer = ['type' => 'rpc.response', 'id' => $request['id'], 'ok' => false,
                'error' => ['code' => 'unknown_method', 'message' => 'The test listener does not know this method']];
    }
    sendClientFrame($socket, 0x1, json_encode($answer, JSON_THROW_ON_ERROR));

    return true;
}

/**
 * Retrieves and temporarily prints a message announced by notify-server.
 */
function fetchAvailableMessage(string $payload, string $apiAddress): void
{
    $notification = json_decode($payload, true);
    if (!is_array($notification) || ($notification['type'] ?? null) !== 'message_available') {
        return;
    }

    $messageId = $notification['message_id'] ?? null;
    if (!is_int($messageId) && !(is_string($messageId) && ctype_digit($messageId))) {
        fwrite(STDERR, "Received message_available without a valid message_id.\n");
        return;
    }

    $url = rtrim($apiAddress, '/') . '/messages/' . (int) $messageId;
    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize the messages API request.');
    }

    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($handle);
    $error = curl_error($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if ($body === false) {
        fwrite(STDERR, "Unable to retrieve message #{$messageId}: {$error}\n");
        return;
    }

    echo "Message #{$messageId} (HTTP {$status}):\n";
    $decoded = json_decode($body, true);
    echo is_array($decoded)
        ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        : $body;
    echo PHP_EOL;

    if ($status === 200 && is_array($decoded)) {
        playDialogueAudio($decoded);
    }
}

/**
 * Plays the audio for a delivered dialogue message using aplay.
 *
 * @param array<string, mixed> $message
 */
function playDialogueAudio(array $message): void
{
    if (($message['message_type'] ?? null) !== 'dialogue') {
        return;
    }

    $payload = $message['payload'] ?? null;
    if (!is_array($payload) || ($payload['type'] ?? null) !== 'dialogue.result') {
        return;
    }

    $result = $payload['result'] ?? null;
    $audio = is_array($result) ? ($result['audio'] ?? null) : null;
    $audioPath = is_array($audio) ? ($audio['path'] ?? null) : null;
    if (!is_string($audioPath) || $audioPath === '') {
        fwrite(STDERR, "Dialogue message does not contain an audio path.\n");
        return;
    }
    if (!is_readable($audioPath)) {
        fwrite(STDERR, "Dialogue audio file is not readable: {$audioPath}\n");
        return;
    }

    $aplay = findAplay();
    if ($aplay === null) {
        fwrite(STDERR, 'Unable to play dialogue audio: aplay was not found.' . PHP_EOL);
        return;
    }

    echo "Playing dialogue audio: {$audioPath}\n";
    $process = proc_open(
        [$aplay, $audioPath],
        [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );
    if (!is_resource($process)) {
        fwrite(STDERR, "Unable to start aplay for {$audioPath}\n");
        return;
    }

    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0) {
        $error = trim($error);
        fwrite(STDERR, "aplay failed for {$audioPath}" . ($error === '' ? '' : ": {$error}") . PHP_EOL);
    }
}

/**
 * Finds aplay without invoking a shell.
 */
function findAplay(): ?string
{
    foreach (['/usr/bin/aplay', '/bin/aplay'] as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * Reads one unmasked server WebSocket frame.
 *
 * @param resource $socket
 * @return array{opcode: int, payload: string}|null
 */
function readServerFrame($socket): ?array
{
    $header = readBytes($socket, 2);
    if ($header === null) {
        return null;
    }

    $first = ord($header[0]);
    $second = ord($header[1]);
    $opcode = $first & 0x0f;
    $length = $second & 0x7f;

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
        if ($parts[1] !== 0) {
            throw new RuntimeException('Frames larger than 4 GB are not supported.');
        }
        $length = $parts[2];
    }

    if ($length > 1048576) {
        throw new RuntimeException('The WebSocket frame is too large.');
    }

    $payload = $length === 0 ? '' : readBytes($socket, $length);
    if ($payload === null) {
        return null;
    }

    return ['opcode' => $opcode, 'payload' => $payload];
}

/**
 * Reads exactly the requested number of bytes from the socket.
 */
function readBytes($socket, int $length): ?string
{
    $value = '';
    while (strlen($value) < $length) {
        $chunk = fread($socket, $length - strlen($value));
        if ($chunk === false || $chunk === '') {
            return $value === '' ? null : throw new RuntimeException('The WebSocket frame was truncated.');
        }
        $value .= $chunk;
    }

    return $value;
}

/**
 * Sends a masked frame (a control frame or a text answer) to the WebSocket server.
 *
 * @param resource $socket
 */
function sendClientFrame($socket, int $opcode, string $payload): void
{
    $length = strlen($payload);
    if ($opcode >= 0x8 && $length > 125) {
        throw new RuntimeException('Control frame payloads cannot exceed 125 bytes.');
    }

    $mask = random_bytes(4);
    $maskedPayload = '';
    for ($index = 0; $index < $length; $index++) {
        $maskedPayload .= $payload[$index] ^ $mask[$index % 4];
    }

    // Text answers can be longer than a control frame, so the extended length forms are used when needed.
    if ($length < 126) {
        $lengthBytes = chr(0x80 | $length);
    } elseif ($length <= 65535) {
        $lengthBytes = chr(0x80 | 126) . pack('n', $length);
    } else {
        $lengthBytes = chr(0x80 | 127) . pack('N2', 0, $length);
    }
    $frame = chr(0x80 | $opcode)
        . $lengthBytes
        . $mask
        . $maskedPayload;
    if (fwrite($socket, $frame) === false) {
        throw new RuntimeException('Unable to send a WebSocket frame.');
    }
}
