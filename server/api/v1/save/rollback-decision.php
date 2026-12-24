<?php

/**
 * Records the player's answer about a rollback the server archived as a timeline branch.
 *
 * A load (or a save at an earlier game time) that went back at least
 * "timeline.rollback_prompt_days" answered with a "rollback" field naming a
 * branch. The game asks the player and posts the answer here:
 *
 *   {type: "save.rollback_decision", playthrough_id, branch_id, decision: "keep" | "delete"}
 *
 * Only the archive changes: keep marks the branch kept, delete purges its rows.
 * The live timeline is the loaded save's either way, so the branch need not
 * belong to the active playthrough or the current load. The same answer again
 * is accepted unchanged.
 *
 *   200  {outcome: "accepted", changed, branch}
 *   400  malformed request
 *   404  not_found: no such branch for that playthrough
 *   409  discarded: the branch was already deleted, so it cannot be kept;
 *        restored: a later load put the branch back in play
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1024) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 3, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'save.rollback_decision') {
        throw new InvalidArgumentException('The request type must be save.rollback_decision.');
    }
    $playthroughId = $input['playthrough_id'] ?? null;
    $branchId = $input['branch_id'] ?? null;
    if (!is_string($playthroughId) || !is_string($branchId)) {
        throw new InvalidArgumentException('The playthrough_id and branch_id fields must be UUIDs.');
    }

    Database::boot();
    $result = Playthrough::decideTimelineBranch(strtolower(trim($branchId)), $input['decision'] ?? null, strtolower(trim($playthroughId)));
    if ($result['outcome'] === Playthrough::ACCEPTED) {
        Logger::log(Logger::INFO, 'SaveState', sprintf(
            'Timeline branch %s is now %s (answered by the game).',
            $result['branch']['branch_id'],
            $result['branch']['status']
        ));
        sendJsonResponse(200, $result);
    } else {
        sendJsonResponse($result['reason'] === 'not_found' ? 404 : 409, ['error' => $result['reason']]);
    }
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SaveStateApi', 'rollback_decision_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
