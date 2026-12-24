<?php

/** Returns a bounded NPC information read without registering or updating the target. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\CharacterManager\NpcViewRead;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';
header('Cache-Control: no-store');
try {
    RequestBody::limit(1024);
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1024) {
        throw new InvalidArgumentException();
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'npc.view.read') {
        throw new InvalidArgumentException();
    }
    Database::boot();
    $data = NpcViewRead::read($input['playthrough_id'] ?? null, $input['session_id'] ?? null,
        $input['rid'] ?? null, $input['character_id'] ?? null);
    if ($data === null) {
        sendJsonResponse(404, ['error' => 'NPC information is unavailable.']);
        return;
    }
    sendJsonResponse(200, ['type' => 'npc.view.result', 'playthrough_id' => $input['playthrough_id'],
        'session_id' => $input['session_id'], 'rid' => $input['rid'], 'character_id' => $input['character_id'], 'data' => $data]);
} catch (InvalidArgumentException | JsonException) {
    sendJsonResponse(400, ['error' => 'Invalid NPC information request.']);
} catch (DomainException) {
    sendJsonResponse(409, ['error' => 'The loaded game is no longer active.']);
} catch (Throwable $exception) {
    \Chim\Lib\Logger::log(\Chim\Lib\Logger::ERROR, 'NpcViewApi', 'Reading NPC information failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'NPC information is unavailable.']);
}
