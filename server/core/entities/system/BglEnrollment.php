<?php

/**
 * Provides application-facing operations for adding NPCs to the Background Life roster automatically.
 *
 * The roster stays the NPC's own bgl.enabled setting. Automatic enrollment
 * only writes that setting for an NPC that never had one, once, and records
 * that it did in metadata.bgl_auto_enroll, so a later removal by the user is
 * never undone.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglDAO;

final class BglEnrollment
{
    // The NPC metadata key that records an automatic enrollment.
    public const MARKER = BglDAO::AUTO_ENROLL_MARKER;

    /**
     * Holds static operations only.
     */
    private function __construct()
    {
    }

    /**
     * Returns the active NPCs automatic enrollment may add that replied to the player and share at least $minEvents events with the player in the playthrough, lowest ID first.
     *
     * @param array<int, string> $eventTypes The event types that count.
     * @param string $excludedRacePattern PostgreSQL regular expression on the lower-cased race words; a matching actor keeps its NPC out.
     * @return list<array{character_id: int, name: string, events: int, promotion: bool, drive: bool}>
     */
    public static function findCandidates(
        string $playthroughId,
        array $eventTypes,
        int $minEvents,
        string $excludedRacePattern,
        int $limit,
        bool $observe,
        ?int $driveMinimum
    ): array {
        return BglDAO::findAutoEnrollCandidates($playthroughId, $eventTypes, $minEvents, $excludedRacePattern, $limit, $observe, $driveMinimum);
    }

    /**
     * Turns bgl.enabled on for an NPC that still may be added automatically, with the marker; returns whether this call did it.
     */
    public static function enroll(int $characterId, string $playthroughId, ?int $gamets, int $events, bool $promotion, bool $drive): bool
    {
        return BglDAO::autoEnroll($characterId, $playthroughId, $gamets, $events, $promotion, $drive);
    }
}
