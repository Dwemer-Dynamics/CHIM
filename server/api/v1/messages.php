<?php

/**
 * Returns one completed message to the DLL by its ID and marks it delivered.
 *
 * GET /api/v1/messages/{id}
 *
 *   200  the message: id, message_type, payload, request_id, request_created_at, completed_at, delivered_at
 *   404  no such message, or it was cancelled or expired
 *   409  {"status": "pending"}: the work is not finished; ask again after its notification
 *        {"status": "delivered"}: the message was already handed out; it is never sent twice
 *   503  the database is unavailable
 *
 * 425 Too Early would suit a pending message, but Apache 2.4 does not know
 * that status and turns it into 500, so both cases use 409 with a status field.
 *
 * The message is marked delivered when this response is prepared, so a reply
 * lost on the network is not sent again.
 *
 * The host controls access to CHIM. This endpoint does not authenticate callers.
 * The game reaches it through Apache on port 8100; to keep a server off a
 * network, protect it in the web server (bind address, firewall, login).
 *
 * The router sets $messageIdText from the URL before including this file.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;

require_once __DIR__ . '/../../vendor/autoload.php';

header('Cache-Control: no-store');

// IDs are positive integers that fit in a PostgreSQL bigint.
$messageIdText ??= '';
if (preg_match('/^[1-9][0-9]{0,17}$/', $messageIdText) !== 1) {
    sendJsonResponse(404, ['error' => 'Message not found']);
    return;
}

try {
    Database::boot();
    $delivery = MessageHandler::createDefault()->getCompleted((int) $messageIdText);
    sendJsonResponse(200, $delivery->toArray());
} catch (MessageStateException $exception) {
    match ($exception->getCurrentStatus()) {
        MessageStatus::Pending => sendJsonResponse(409, ['error' => 'Message is not ready', 'status' => 'pending']),
        MessageStatus::Delivered => sendJsonResponse(409, ['error' => 'Message was already delivered', 'status' => 'delivered']),
        default => sendJsonResponse(404, ['error' => 'Message not found']),
    };
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'MessagesApi', "Message #{$messageIdText} could not be retrieved: " . $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
