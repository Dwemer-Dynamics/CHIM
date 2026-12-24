<?php

/**
 * Stores and reads the identity of a final action offer.
 *
 * Dialogue, Director and Rechat call these methods after the offer list is
 * already fixed. A read does not insert a row.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ActionOfferCaptureDAO;
use Chim\Core\Entities\Base\AbstractActionOfferCapture;

class ActionOfferCapture extends AbstractActionOfferCapture
{
    /**
     * Inserts the capture once. The caller has already checked its tokens.
     *
     * @param array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, offers: array<string, mixed>} $capture
     */
    public static function insert(array $capture): void
    {
        ActionOfferCaptureDAO::insert($capture);
    }

    /**
     * Reads every capture stored for one request.
     *
     * @return list<array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, offers: array<string, mixed>}>
     */
    public static function forRequest(string $requestId): array
    {
        return ActionOfferCaptureDAO::forRequest($requestId);
    }

    /**
     * Reads the newest capture stored for one NPC, or null.
     *
     * @return array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, offers: array<string, mixed>}|null
     */
    public static function latestForCharacter(int $characterId): ?array
    {
        return ActionOfferCaptureDAO::latestForCharacter($characterId);
    }

    /**
     * Notes once that the model named an action on this direct line and nothing was sent.
     */
    public static function markUnfulfilled(string $requestId, int $characterId, string $intent): void
    {
        ActionOfferCaptureDAO::markUnfulfilled($requestId, $characterId, $intent);
    }

    /**
     * Reads one NPC's recent unfulfilled intents of one load session, newest first.
     *
     * @return list<array{intent: string, created_at: \DateTimeImmutable}>
     */
    public static function recentUnfulfilled(string $playthroughId, string $sessionId, int $characterId, \DateTimeImmutable $since, int $limit): array
    {
        return ActionOfferCaptureDAO::recentUnfulfilled($playthroughId, $sessionId, $characterId, $since, $limit);
    }
}
