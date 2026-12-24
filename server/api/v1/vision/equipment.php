<?php

/**
 * Takes the game's report of a confirmed change of a follower's worn equipment, so the follower's described look is skipped in that load.
 *
 * The body is {type: "vision.equipment", playthrough_id, session_id,
 * subject_rid, observed_tm}. The session must be the load session the server
 * recorded for the playthrough, checked under the active-playthrough lock that
 * a save or load waits for, so a report of an earlier load never marks the
 * current one. Nothing is described and no provider is called here.
 *
 *   200  {"type":"vision.equipment","outcome":...}: recorded, duplicate, out_of_order, locked, not_needed or unknown_subject
 *   400  malformed body
 *   409  inactive_playthrough or inactive_session
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\VisionManager\BackgroundVision;
use Chim\Managers\VisionManager\EquipmentChange;

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1024) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $change = EquipmentChange::fromArray(json_decode($body, true, 2, JSON_THROW_ON_ERROR));

    Database::boot();
    $vision = new BackgroundVision();
    $outcome = Playthrough::withActivePlaythrough($change->playthroughId, static function () use ($change, $vision): array {
        if (!Playthrough::companionCommentSessionMatches($change->playthroughId, $change->sessionId)) {
            return ['stale_session' => true];
        }
        $resolution = RuntimeReferenceResolver::createDefault()->resolve('actor', $change->subjectRid);
        $npc = $resolution->isResolved() && is_int($resolution->stableId) ? Npc::findByCharacterId($resolution->stableId) : null;
        if ($npc === null) {
            return ['type' => EquipmentChange::TYPE, 'outcome' => 'unknown_subject'];
        }

        return $vision->recordEquipmentChange($change, $resolution->stableId);
    });
    if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    if (($outcome['result']['stale_session'] ?? false) === true) {
        sendJsonResponse(409, ['error' => 'inactive_session']);
        return;
    }
    sendJsonResponse(200, $outcome['result']);
} catch (JsonException|InvalidArgumentException $error) {
    sendJsonResponse(400, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'VisionEquipmentApi', 'Vision equipment failure (' . $error::class . ').');
    sendJsonResponse(503, ['error' => 'Vision service unavailable.']);
}
