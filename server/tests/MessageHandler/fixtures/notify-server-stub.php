<?php

/**
 * Imitates notify-server's POST /notify for HttpMessageNotifier tests, run by PHP's built-in web server.
 *
 * The request path selects the behaviour: /notify answers normally,
 * /notify-broken returns an unexpected body, /notify-slow waits too long,
 * and any other path is not found.
 */
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');

if (!in_array($path, ['/notify', '/notify-slow', '/notify-broken'], true)) {
    http_response_code(404);
    echo '{"error":"Not found"}';
    return;
}
if ($path === '/notify-slow') {
    sleep(3);
}
if ($path === '/notify-broken') {
    echo 'not json';
    return;
}

// Report one client when the body is a valid notification, as notify-server does.
$body = json_decode((string) file_get_contents('php://input'), true);
if (($body['type'] ?? null) !== 'message_available' || !is_int($body['message_id'] ?? null)) {
    http_response_code(400);
    echo '{"error":"Bad notification"}';
    return;
}
echo json_encode(['ok' => true, 'sent' => 1]);
