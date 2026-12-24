<?php

/**
 * Records one durable per-step receipt for an admitted Interact run, then starts its context and voice.
 *
 * POST /api/v1/interact/receipt
 *
 * The body is at most 4 KiB. An identical receipt already stored returns the
 * narration from that row and delivery none. The first stored receipt
 * (InteractRuns::record(), database only) is followed, outside that
 * transaction, by the player.action context event and the reservation of the
 * Narrator line and NPC reaction (InteractDelivery). The answer carries
 * delivery {narration: narrator|none, reaction: queued|none} and the
 * connection is closed before the lines are voiced and delivered as messages.
 * This route does not write a dialogue action receipt or memory.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\InteractManager\InteractDelivery;
use Chim\Managers\InteractManager\InteractRuns;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');

$work = [];
try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > InteractRuns::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The interact receipt is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException('The interact receipt must be a JSON object.');
    }
    Database::boot();
    $result = InteractRuns::record($input);
    if (isset($result['recorded'])) {
        InteractDelivery::recordContext($result['recorded']);
        $prepared = InteractDelivery::prepare($result['recorded']);
        $result['body']['delivery'] = $prepared['delivery'];
        $work = $prepared['work'];
    }
    if ($work === []) {
        sendJsonResponse($result['status'], $result['body']);
    } else {
        // The answer goes first; the Narrator line and the reaction are voiced after the game has it.
        $answer = json_encode($result['body'], JSON_THROW_ON_ERROR);
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($result['status']);
        header('Content-Type: application/json; charset=utf-8');
        header('Connection: close');
        header('Content-Length: ' . strlen($answer));
        ignore_user_abort(true);
        echo $answer;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            flush();
        }
    }
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractReceipt', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Interact receipts are unavailable.']);
}
if ($work !== []) {
    InteractDelivery::deliver($work);
}
