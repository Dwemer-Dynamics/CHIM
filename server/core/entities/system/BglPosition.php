<?php

/**
 * Provides application-facing operations for Background Life: its roster and the position samples of its NPCs.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\Entities\Base\AbstractBglPosition;

class BglPosition extends AbstractBglPosition
{
    /**
     * Returns the NPCs with a recorded position in the playthrough, most recently seen first, at most $limit.
     *
     * @return list<array{character_id: int, name: string}>
     */
    public static function findRecentlySeen(string $playthroughId, int $limit): array
    {
        return BglDAO::findRecentlySeen($playthroughId, $limit);
    }

    /**
     * Returns the active NPCs whose own settings turn Background Life on.
     *
     * @return list<array{character_id: int, name: string}>
     */
    public static function findRoster(): array
    {
        return BglDAO::findRoster();
    }

    /**
     * Stores one resolved sample and returns its ID.
     *
     * @param array<string, mixed> $row
     */
    public static function insert(array $row): int
    {
        return BglDAO::insertPosition($row);
    }

    /**
     * Returns the NPC's newest sample at or before a game time, for the jump check and the place a drive started from.
     *
     * @return array{gamets: int, location_id: ?int, map_worldspace_id: ?int, map_x: ?float, map_y: ?float}|null
     */
    public static function findPrevious(string $playthroughId, int $characterId, int $gamets): ?array
    {
        return BglDAO::findPreviousPosition($playthroughId, $characterId, $gamets);
    }

    /**
     * Returns each NPC's newest sample in the playthrough, by character ID.
     *
     * @param list<int> $characterIds
     * @return array<int, array<string, mixed>>
     */
    public static function findLatest(string $playthroughId, array $characterIds): array
    {
        return BglDAO::findLatestPositions($playthroughId, $characterIds);
    }

    /**
     * Returns the newest game time recorded in the playthrough's context, or null.
     */
    public static function findNewestGamets(string $playthroughId): ?int
    {
        return BglDAO::findNewestGamets($playthroughId);
    }

    /**
     * Returns the NPCs the schedule runner is moving in the active load, with their actor, phase and trip start.
     *
     * @return list<array{character_id: int, plugin: string, refid: string, phase: string, travel_starts_at: int}>
     */
    public static function findScheduledActors(string $playthroughId): array
    {
        return BglDAO::findScheduledActors($playthroughId);
    }

    /**
     * Runs $work in one transaction.
     */
    public static function transactional(callable $work): mixed
    {
        return BglDAO::transactional($work);
    }
}
