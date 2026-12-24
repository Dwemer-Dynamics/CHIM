<?php

/**
 * Stores one terminal action receipt for a queued dialogue.action message.
 *
 * admit-time checks belong to ActionsManager\ActionReceipt, which calls these
 * methods inside Playthrough::withActivePlaythrough() with serialized dialogue.
 * Nothing here publishes context, memory, or another message. NpcActionOutcomes reads recent rows
 * for the next dialogue prompt (recentFor()).
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ActionReceiptDAO;
use Chim\Core\Entities\Base\AbstractActionReceipt;
use Chim\Core\Entities\Base\AbstractQueuedMessage;
use DateTimeImmutable;

class ActionReceipt extends AbstractActionReceipt
{
    public const STORE = ActionReceiptDAO::STORE;
    public const RECORDED = ActionReceiptDAO::RECORDED;
    public const DUPLICATE = ActionReceiptDAO::DUPLICATE;
    public const MISMATCH = ActionReceiptDAO::MISMATCH;
    public const LATE = ActionReceiptDAO::LATE;

    /**
     * Locks the queue row the report names, or returns null when that row is gone.
     */
    public static function lockMessage(int $messageId): ?AbstractQueuedMessage
    {
        return ActionReceiptDAO::lockMessage($messageId);
    }

    /**
     * Inserts the report once. An identical row already stored is a duplicate; a different one is a mismatch.
     *
     * @param array{action_message_id: int, origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string} $receipt
     */
    public static function store(array $receipt, DateTimeImmutable $now): string
    {
        return ActionReceiptDAO::store($receipt, $now);
    }

    /**
     * Reads one stored receipt by its queue message, or null when that row is absent.
     *
     * @return array{action_message_id: int, origin_request_id: string, chain_id: string, session_id: string, playthrough_id: string, owner_rid: string, character_id: ?int, action: string, outcome: string, reason: ?string, created_at: DateTimeImmutable}|null
     */
    public static function find(int $messageId): ?array
    {
        return ActionReceiptDAO::find($messageId);
    }

    /**
     * Reads one NPC's recent receipts of one load session, newest first. See ActionReceiptDAO::recentFor().
     *
     * @return list<array{action: string, outcome: string, reason: ?string, created_at: DateTimeImmutable}>
     */
    public static function recentFor(string $playthroughId, string $sessionId, int $characterId, DateTimeImmutable $since, int $limit): array
    {
        return ActionReceiptDAO::recentFor($playthroughId, $sessionId, $characterId, $since, $limit);
    }
}
