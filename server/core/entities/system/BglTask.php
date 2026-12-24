<?php

/**
 * Provides application-facing operations for Background Life tasks: manual runs (Run now), letter requests, standing orders and inceptions.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractBglTask;

class BglTask extends AbstractBglTask
{
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';

    /**
     * Queues a manual run of an NPC unless one is pending already.
     *
     * @return array{id: int, created: bool}
     */
    public static function addManualRun(string $playthroughId, int $characterId, int $gamets): array
    {
        return BglDAO::addManualRun($playthroughId, $characterId, $gamets);
    }

    /**
     * Returns the playthrough's pending manual runs, oldest first.
     *
     * @return list<array{id: int, character_id: int}>
     */
    public static function findPendingManualRuns(string $playthroughId): array
    {
        return BglDAO::findPendingManualRuns($playthroughId);
    }

    /**
     * Queues a letter request unless one is pending already.
     *
     * @return array{id: int, created: bool}
     */
    public static function addLetterRequest(string $playthroughId, int $characterId, int $gamets): array
    {
        return BglDAO::addLetterRequest($playthroughId, $characterId, $gamets);
    }

    /**
     * Returns the playthrough's pending letter requests, oldest first.
     *
     * @return list<array{id: int, character_id: int}>
     */
    public static function findPendingLetterRequests(string $playthroughId): array
    {
        return BglDAO::findPendingLetterRequests($playthroughId);
    }

    /**
     * Returns the NPC's open standing orders, oldest first.
     *
     * @return list<array{id: int, gamets: int, text: string}>
     */
    public static function findOpenOrders(string $playthroughId, int $characterId): array
    {
        return BglDAO::findOpenOrders($playthroughId, $characterId);
    }

    /**
     * Stores a standing order the player gave an NPC.
     */
    public static function addOrder(string $playthroughId, int $characterId, int $gamets, string $text): int
    {
        return BglDAO::addOrder($playthroughId, $characterId, $gamets, $text);
    }

    /**
     * Closes open orders of one NPC; returns how many changed.
     *
     * @param list<int> $taskIds
     */
    public static function finishOrders(int $characterId, array $taskIds, string $state): int
    {
        return BglDAO::finishOrders($characterId, $taskIds, $state);
    }

    /**
     * Plants a thought in an NPC for its next run, replacing a pending one; returns the task ID.
     */
    public static function addInception(string $playthroughId, int $characterId, int $gamets, string $text): int
    {
        return BglDAO::addInception($playthroughId, $characterId, $gamets, $text);
    }

    /**
     * Returns the NPC's pending inception, or null.
     *
     * @return array{id: int, gamets: int, text: string}|null
     */
    public static function findPendingInception(string $playthroughId, int $characterId): ?array
    {
        return BglDAO::findPendingInceptions($playthroughId, [$characterId])[$characterId] ?? null;
    }

    /**
     * Returns the playthrough's pending inceptions by character ID.
     *
     * @return array<int, array{id: int, gamets: int, text: string}>
     */
    public static function findPendingInceptions(string $playthroughId): array
    {
        return BglDAO::findPendingInceptions($playthroughId);
    }

    /**
     * Marks a pending inception as followed by the given run; false when it was not pending any more.
     */
    public static function finishInception(int $taskId, int $runId): bool
    {
        return BglDAO::finishInception($taskId, $runId);
    }

    /**
     * Marks a pending letter request done and keeps the stored letter and run on it.
     */
    public static function finishLetter(int $taskId, int $letterId, int $runId): bool
    {
        return BglDAO::finishLetter($taskId, $letterId, $runId);
    }

    /**
     * Closes a pending task; false when it was not pending any more.
     */
    public static function finish(int $taskId, string $state): bool
    {
        return BglDAO::finishTask($taskId, $state);
    }
}
