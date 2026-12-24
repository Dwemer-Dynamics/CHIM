<?php

/**
 * Records one terminal report of a marked dialogue.action message.
 *
 * POST /api/v1/dialogue/action-receipt
 *
 * The body is the game's report and nothing else. A matching report already
 * stored answers duplicate. This route does not replay the action, open an
 * observation, or write memory; only an applied narrator NPC move writes one context event for that NPC.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\ActionReceipt;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > ActionReceipt::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The action receipt is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    // Every later application log line of this request carries the game's request ID.
    \Chim\Lib\Logger::setRequestId(is_array($input) && is_string($input['request_id'] ?? null) ? $input['request_id'] : null);
    if (!is_array($input)) {
        throw new InvalidArgumentException('The action receipt must be a JSON object.');
    }
    Database::boot();
    $result = ActionReceipt::record($input);
    if ($result['status'] === 200) {
        DiagnosticEvents::recover(DiagnosticEvents::ACTION_RECEIPT_RECOVERED, diagnosticReceiptIds($input));
        DiagnosticEvents::record(DiagnosticEvents::ACTION_RECEIPT, diagnosticReceiptIds($input));
    } elseif ($result['status'] === 409) {
        DiagnosticEvents::record(DiagnosticEvents::ACTION_REFUSED, diagnosticReceiptIds($input));
    }
    sendJsonResponse($result['status'], $result['body']);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'ActionReceipt', $exception->getMessage());
    DiagnosticEvents::failure(
        DiagnosticEvents::ACTION_RECEIPT_UNAVAILABLE,
        isset($input) && is_array($input) ? diagnosticReceiptIds($input) : []
    );
    sendJsonResponse(503, ['error' => 'Action receipts are unavailable.']);
}

/**
 * Offers receipt correlation ids that the diagnostic journal may keep.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function diagnosticReceiptIds(array $input): array
{
    return [
        'message_id' => $input['action_message_id'] ?? null,
        'request_id' => $input['origin_request_id'] ?? null,
        'chain_id' => $input['chain_id'] ?? null,
        'session_id' => $input['session_id'] ?? null,
    ];
}
