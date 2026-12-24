<?php

/** Preview player speech without admitting a turn or writing conversation events. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\CharacterManager\PlayerGhostwrite;
use Chim\Managers\ReferenceResolver\RuntimeId;

require_once __DIR__ . '/../../../vendor/autoload.php';
header('Cache-Control: no-store');
try {
    RequestBody::limit(8192);
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 8192) {
        throw new InvalidArgumentException();
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    $rid = RuntimeId::tryParse($input['listener_rid'] ?? null);
    if ($rid === null || $rid->isPlayer() || !is_int($input['gamets'] ?? null) || !is_int($input['gametm'] ?? null)) {
        throw new InvalidArgumentException();
    }
    foreach (['playthrough_id' => 36, 'session_id' => 36, 'listener' => 256, 'location' => 256, 'role' => 256, 'previous' => 1024] as $key => $limit) {
        if (!is_string($input[$key] ?? null) || strlen($input[$key]) > $limit) {
            throw new InvalidArgumentException();
        }
    }
    if (trim($input['listener']) === '') {
        throw new InvalidArgumentException();
    }
    Database::boot();
    $active = Playthrough::findActiveSession();
    if ($active === null || $active['playthrough_id'] !== $input['playthrough_id'] || $active['session_id'] !== $input['session_id']) {
        sendJsonResponse(409, ['error' => 'inactive_session']);
        return;
    }
    $replies = PlayerGhostwrite::capture($input['playthrough_id'])?->suggest($input, $rid->value);
    if ($replies === null) {
        sendJsonResponse(409, ['error' => PlayerGhostwrite::UNAVAILABLE_ERROR]);
        return;
    }
    sendJsonResponse(200, ['replies' => $replies]);
} catch (InvalidArgumentException | JsonException) {
    sendJsonResponse(400, ['error' => 'Invalid suggestion request.']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PlayerGhostwrite', 'Suggestions unavailable (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Suggestions unavailable.']);
}
