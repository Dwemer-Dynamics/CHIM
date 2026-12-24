<?php

/**
 * Provides application-facing operations for Background Life runs: their slots, thoughts, budget and journal.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractBglRun;

class BglRun extends AbstractBglRun
{
    /**
     * Returns the newest moment of the playthrough's context, or null when nothing is recorded yet.
     *
     * @return array{gamets: int, gametm: int}|null
     */
    public static function findNewestMoment(string $playthroughId): ?array
    {
        return BglDAO::findNewestMoment($playthroughId);
    }

    /**
     * Returns the newest finished scheduled slot of each NPC, by character ID and mode.
     *
     * @param list<int> $characterIds
     * @return array<int, array<string, int>>
     */
    public static function findDoneSlots(string $playthroughId, array $characterIds): array
    {
        return BglDAO::findDoneSlots($playthroughId, $characterIds);
    }

    /**
     * Returns each NPC's newest run, by character ID.
     *
     * @param list<int> $characterIds
     * @return array<int, array{gamets: int, status: string, trigger: string, error: ?string}>
     */
    public static function findLast(string $playthroughId, array $characterIds): array
    {
        return BglDAO::findLastRuns($playthroughId, $characterIds);
    }

    /**
     * Stores one run and returns its ID.
     *
     * @param array{playthrough_id: string, character_id: int, gamets: int, slot: int, mode: string, trigger: string,
     *     status: string, thought: ?string, error: ?string} $row
     */
    public static function insert(array $row): int
    {
        return BglDAO::insertRun($row);
    }

    /**
     * Returns the NPC's newest inner thoughts, newest first.
     *
     * @return list<array{gamets: int, text: string}>
     */
    public static function findRecentThoughts(string $playthroughId, int $characterId, int $limit): array
    {
        return BglDAO::findRecentThoughts($playthroughId, $characterId, $limit);
    }

    /**
     * Counts the LLM requests whose purpose starts with $purposePrefix in the last $seconds real seconds.
     */
    public static function countLlmRequests(string $purposePrefix, int $seconds): int
    {
        return BglDAO::countLlmRequests($purposePrefix, $seconds);
    }

    /**
     * Counts an NPC's runs stored in the last $seconds real seconds.
     */
    public static function countRecent(int $characterId, int $seconds): int
    {
        return BglDAO::countRecentRuns($characterId, $seconds);
    }

    /**
     * Returns the playthrough's thoughts, diary entries and letters, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function findJournal(string $playthroughId, ?int $characterId, int $limit): array
    {
        return BglDAO::findJournal($playthroughId, $characterId, $limit);
    }
}
