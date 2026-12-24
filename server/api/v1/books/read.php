<?php

/**
 * Stores one book the player read, sent by the DLL with its full text, in the active playthrough.
 *
 * The book's text is kept once in core_book, and the read is recorded as a
 * book.read context event. The answer gives both IDs.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BookManager\BookManager;
use Chim\Managers\BookManager\BookReadInput;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    // 256 KB leaves room for the longest book text plus the JSON around it.
    if ($body === false || strlen($body) > 262144) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = BookReadInput::fromGameRequest(json_decode($body, true, 8, JSON_THROW_ON_ERROR));

    Database::boot();
    // Reads belong to a timeline, and only the playthrough the server follows has one.
    if (Playthrough::findActiveId() !== $input->playthroughId) {
        sendJsonResponse(409, [
            'error' => 'The playthrough is not the active one; send save/loaded or save/created first.',
            'reason' => 'inactive_playthrough',
        ]);
        return;
    }

    $read = BookManager::createDefault()->recordRead($input, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    sendJsonResponse(200, ['type' => 'book.read.recorded'] + $read);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BookApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
