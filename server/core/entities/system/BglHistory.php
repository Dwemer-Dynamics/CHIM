<?php

/**
 * Provides application-facing operations for the Background Life log: what an NPC proposed or did and what came of it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractBglHistory;

class BglHistory extends AbstractBglHistory
{
    public const PROPOSED = 'proposed';
    public const REJECTED = 'rejected';
    public const EXECUTED = 'executed';
    public const FAILED = 'failed';

    /**
     * Stores one row and returns its ID.
     *
     * @param array<string, mixed> $row
     */
    public static function insert(array $row): int
    {
        return BglDAO::insertHistory($row);
    }

    /**
     * Sets a row's outcome; false when a load removed the row meanwhile.
     *
     * @param array<string, mixed> $args
     */
    public static function finish(int $id, string $status, ?string $rejectionReason, array $args, ?string $expectedStatus = null): bool
    {
        return BglDAO::updateHistory($id, $status, $rejectionReason, $args, $expectedStatus);
    }

    /**
     * Stores a drive outcome only on the NPC's still-current row and only while its assignment token is unchanged.
     *
     * @param array<string, mixed> $args
     */
    public static function finishCurrentDrive(int $id, string $playthroughId, int $characterId, string $status,
        ?string $rejectionReason, array $args, ?string $expectedStatus, ?string $previousAssignmentId): bool
    {
        return BglDAO::finishCurrentDrive($id, $playthroughId, $characterId, $status, $rejectionReason, $args,
            $expectedStatus, $previousAssignmentId);
    }

    /** Marks a listed assignment prompt-eligible when the stored tuple is still exactly that token. */
    public static function retainAssignment(int $id, string $playthroughId, int $characterId, string $token,
        string $actorRid, string $mode, string $targetRid, int $slot, string $sessionId): bool
    {
        return BglDAO::retainAssignment($id, $playthroughId, $characterId, $token, $actorRid, $mode, $targetRid, $slot, $sessionId);
    }

    /** Drops one assignment token when that row is still the current drive. */
    public static function clearAssignment(int $id, string $playthroughId, int $characterId, string $token): bool
    {
        return BglDAO::clearAssignment($id, $playthroughId, $characterId, $token);
    }

    /**
     * Returns the newest prompt candidate for the active load, including a newer failed drive, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findPromptDrive(string $playthroughId, string $sessionId, int $characterId): ?array
    {
        return BglDAO::findPromptDrive($playthroughId, $sessionId, $characterId);
    }

    /** Claims the persisted dialogue proposal before its first dispatch. */
    public static function claimDialogueDrive(int $id, string $requestId): bool
    {
        return BglDAO::claimDialogueDrive($id, $requestId);
    }

    /** Returns the most recent dialogue home trip in the current timeline. */
    public static function latestDialogueDriveGamets(string $playthroughId, int $characterId, int $gamets): ?int
    {
        return BglDAO::latestDialogueDriveGamets($playthroughId, $characterId, $gamets);
    }

    /**
     * Returns each NPC's newest row among the given actions and statuses, by character ID.
     *
     * @param list<string> $actions
     * @param list<string> $statuses
     * @return array<int, array<string, mixed>>
     */
    public static function findLatest(string $playthroughId, array $actions, array $statuses): array
    {
        return BglDAO::findLatestHistory($playthroughId, $actions, $statuses);
    }

    /**
     * Returns the newest rows, newest first, optionally of one NPC.
     *
     * @return list<array<string, mixed>>
     */
    public static function findRecent(string $playthroughId, ?int $characterId, int $limit): array
    {
        return BglDAO::findRecentHistory($playthroughId, $characterId, $limit);
    }
}
