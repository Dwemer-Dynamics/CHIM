<?php

/**
 * Walks one message through the whole queue, acting as the DLL:
 * enqueue -> complete -> notify-server -> WebSocket notification -> GET /api/v1/messages/{id}.
 *
 * Run from the project directory while notify-server and Apache are running:
 *
 *   php tests/message-queue-example.php
 *
 * Optional settings for a notify-server started on other ports:
 *   --ws=tcp://127.0.0.1:8101  --internal-api=http://127.0.0.1:8102  --api=http://localhost:8100/chim/api/v1
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['ws:', 'internal-api:', 'api:']);
$config = require __DIR__ . '/../config/config.inc.php';
$webSocketAddress = $options['ws'] ?? 'tcp://127.0.0.1:8101';
$apiUrl = rtrim($options['api'] ?? 'http://localhost:8100/chim/api/v1', '/');
$config['internal_api'] = $options['internal-api'] ?? $config['internal_api'];

Database::boot();
$handler = new MessageHandler(HttpMessageNotifier::fromConfig($config));

// Connect as the DLL would, so the notification has someone to reach.
$socket = openWebSocket($webSocketAddress);
echo 'Connected: ' . readWebSocketText($socket) . "\n";

$request = $handler->createRequest('example');
$handler->cancelOlderRequests($request);
$dialogue = $handler->enqueue($request, 'dialogue');
echo "Enqueued message #{$dialogue->id} for request {$request->requestId}\n";
echo 'While pending: ' . fetchMessage($apiUrl, $dialogue->id) . "\n";

$handler->complete($dialogue->id, ['speaker' => 'Lydia', 'text' => 'I am sworn to carry your burdens.']);
echo 'Notification: ' . readWebSocketText($socket) . "\n";

echo 'First retrieval: ' . fetchMessage($apiUrl, $dialogue->id) . "\n";
echo 'Second retrieval: ' . fetchMessage($apiUrl, $dialogue->id) . "\n";

fclose($socket);

/**
 * Opens a WebSocket connection and completes the handshake.
 *
 * @return resource
 */
function openWebSocket(string $address)
{
    $socket = stream_socket_client($address, $errorNumber, $errorMessage, 2);
    if ($socket === false) {
        throw new RuntimeException("Cannot connect to {$address}: {$errorMessage}");
    }
    stream_set_timeout($socket, 5);
    fwrite($socket, "GET / HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        . 'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");

    $response = '';
    while (!str_contains($response, "\r\n\r\n")) {
        $response .= fread($socket, 1);
    }

    return $socket;
}

/**
 * Reads one unmasked text frame sent by the server.
 *
 * @param resource $socket
 */
function readWebSocketText($socket): string
{
    $header = fread($socket, 2);
    if ($header === false || strlen($header) < 2) {
        throw new RuntimeException('No WebSocket message arrived in time.');
    }

    $length = ord($header[1]) & 0x7f;
    if ($length === 126) {
        $length = unpack('n', fread($socket, 2))[1];
    }

    return $length === 0 ? '' : (string) stream_get_contents($socket, $length);
}

/**
 * Asks the API for a message and returns the HTTP status with the body.
 */
function fetchMessage(string $apiUrl, int $messageId): string
{
    $handle = curl_init("{$apiUrl}/messages/{$messageId}");
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
    ]);
    $body = curl_exec($handle);

    return curl_getinfo($handle, CURLINFO_RESPONSE_CODE) . ' ' . $body;
}
