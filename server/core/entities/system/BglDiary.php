<?php

/**
 * Provides application-facing operations for the diary entries NPCs write in Background Life (core_npc_diary rows of
 * source background_life), and for the diary memory source, which reads every written NPC diary entry.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractNpcDiary;

class BglDiary extends AbstractNpcDiary
{
    /**
     * Stores one entry and returns its ID.
     *
     * @param array{playthrough_id: string, character_id: int, gamets: int, run_id: ?int, location_id: ?int, text: string} $row
     */
    public static function insert(array $row): int
    {
        return BglDAO::insertDiary($row);
    }

    /**
     * Returns the NPC's newest entries, newest first.
     *
     * @return list<array{gamets: int, text: string}>
     */
    public static function findRecent(string $playthroughId, int $characterId, int $limit): array
    {
        return BglDAO::findRecentDiary($playthroughId, $characterId, $limit);
    }

    /**
     * Returns up to $limit entries not yet copied to long-term memory, oldest first.
     *
     * @return list<array{id: int, character_id: int, gamets: int, location_id: ?int, text: string}>
     */
    public static function findNotInMemory(string $playthroughId, string $sourceType, int $limit): array
    {
        return BglDAO::findDiaryNotInMemory($playthroughId, $sourceType, $limit);
    }
}
