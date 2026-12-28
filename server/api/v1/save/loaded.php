<?php

/**
 * Handles a save loaded by the player: restores NPCs to that save and discards what came after it.
 *
 * The work is done before answering, so when the DLL gets the 200 response
 * the NPC data already matches the save.
 *
 * The body is {type, playthrough_id, gamets} with an optional session_id
 * (the UUID of the load the game is playing) and an optional player object
 * (name, race, level, location, save_file) that is stored on the playthrough;
 * a malformed player is logged and ignored, never refused.
 *
 *   200  outcome "accepted": applied now or already completed for this session and game time
 *   400  malformed request, or a field of the retired guarded protocol (operation_id,
 *        client_load_id, expected_control_revision, load_generation, starts_load,
 *        registration_protocol); nothing changed
 *   503  server failure, including a database whose migrations did not run
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Managers\SaveState\SaveSignal;
use Chim\Managers\SaveState\SaveStateManager;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 8192) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $signal = SaveSignal::fromArray(json_decode($body, true, 8, JSON_THROW_ON_ERROR), SaveSignal::SAVE_LOADED);

    Database::boot();
    $restored = SaveStateManager::createDefault()->restoreLoad($signal);
    DiagnosticEvents::recover(DiagnosticEvents::LOAD_RECOVERED, diagnosticLoadIds($signal->sessionId));
    DiagnosticEvents::record(DiagnosticEvents::LOAD_ACCEPTED, diagnosticLoadIds($signal->sessionId));
    sendJsonResponse(200, $restored);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SaveStateApi', $exception->getMessage());
    DiagnosticEvents::failure(
        DiagnosticEvents::LOAD_UNAVAILABLE,
        isset($signal) ? diagnosticLoadIds($signal->sessionId) : []
    );
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}

/**
 * Offers the load session id to the diagnostic journal when the load signal has one.
 *
 * @return array{session_id?: string}
 */
function diagnosticLoadIds(?string $sessionId): array
{
    return $sessionId === null ? [] : ['session_id' => $sessionId];
}
