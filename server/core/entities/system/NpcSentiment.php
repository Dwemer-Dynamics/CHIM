<?php

/**
 * Application-facing access to the sentiment snapshots of directed pairs.
 *
 * NPC -> player rows are written only by the sentiments worker, through NpcSentimentDAO::append() (insert, then prune
 * the pair to its newest snapshots); NPC -> NPC rows only by SentimentSeeds, from bio seeds. The prompt and the UI read
 * the newest one. This class adds no second way to save the rows.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Core\Entities\Base\AbstractNpcSentimentSnapshot;

final class NpcSentiment extends AbstractNpcSentimentSnapshot
{
    /**
     * Returns the newest snapshot of an NPC's feelings toward the player, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function latestTowardPlayer(string $playthroughId, int $characterId): ?array
    {
        return NpcSentimentDAO::latest($playthroughId, $characterId);
    }

    /**
     * Returns the newest snapshots of an NPC's feelings toward the player, newest first, without engine state.
     *
     * @return list<array<string, mixed>>
     */
    public static function historyTowardPlayer(string $playthroughId, int $characterId, int $limit): array
    {
        return NpcSentimentDAO::history($playthroughId, $characterId, null, $limit);
    }

    /**
     * Returns the newest snapshot of each pair from an NPC toward other NPCs, with the target's name.
     *
     * @return list<array<string, mixed>>
     */
    public static function latestTowardNpcs(string $playthroughId, int $characterId): array
    {
        return NpcSentimentDAO::latestTowardNpcs($playthroughId, $characterId);
    }

    /**
     * Returns the NPCs with feelings toward the player recorded in this playthrough.
     *
     * @return list<int>
     */
    public static function sourcesTowardPlayer(string $playthroughId): array
    {
        return NpcSentimentDAO::sourcesTowardPlayer($playthroughId);
    }

    /**
     * Appends a snapshot of a pair; see NpcSentimentDAO::append().
     *
     * @param array<string, mixed> $snapshot
     */
    public static function append(array $snapshot): int
    {
        return NpcSentimentDAO::append($snapshot);
    }

    /**
     * Replaces every snapshot of the snapshot's pair with it; see NpcSentimentDAO::replace().
     *
     * @param array<string, mixed> $snapshot
     */
    public static function replace(array $snapshot): int
    {
        return NpcSentimentDAO::replace($snapshot);
    }
}
