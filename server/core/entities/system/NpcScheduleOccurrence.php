<?php

/**
 * Provides the reservations of NPC schedule occurrences: claim, defer, the native dispatch and arrival, and a bounded list.
 *
 * Nothing in the server calls claim(), defer(), recordNativeDispatch() or recordNativeArrival() yet:
 * the scheduling worker that would claim, and the native package producer
 * that would send the NPC and report its arrival, do not exist. No command is
 * sent to the game from here.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcScheduleOccurrenceDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractNpcScheduleOccurrence;
use Chim\Managers\WorldManager\WorldManager;

class NpcScheduleOccurrence extends AbstractNpcScheduleOccurrence
{
    public const ACCEPTED = NpcScheduleOccurrenceDAO::ACCEPTED;
    public const REJECTED = NpcScheduleOccurrenceDAO::REJECTED;

    /**
     * Reserves the occurrence of this schedule revision due at $gamets on the calendar the prompt shows, or returns the one held.
     *
     * @return array<string, mixed>
     */
    public static function claim(mixed $playthroughId, mixed $characterId, mixed $scheduleId, mixed $revision, mixed $gamets, mixed $session): array
    {
        return self::dao()->claim($playthroughId, $characterId, $scheduleId, $revision, $gamets, WorldManager::startOffset(), $session);
    }

    /**
     * Records that the NPC of an open occurrence could not be sent yet; the window does not move.
     *
     * @return array<string, mixed>
     */
    public static function defer(mixed $playthroughId, mixed $characterId, mixed $token, mixed $gamets, mixed $reason, mixed $session): array
    {
        return self::dao()->defer($playthroughId, $characterId, $token, $gamets, $reason, $session);
    }

    /**
     * Records that the command carrying the token was issued in the exact current load session; call it before sending, never under a lock.
     *
     * @return array<string, mixed>
     */
    public static function recordNativeDispatch(mixed $playthroughId, mixed $characterId, mixed $token, mixed $session, mixed $revision, mixed $gamets): array
    {
        return self::dao()->recordNativeDispatch($playthroughId, $characterId, $token, $session, $revision, $gamets);
    }

    /**
     * Marks a dispatched occurrence arrived; only for a native report carrying its token, revision and dispatch session.
     *
     * @return array<string, mixed>
     */
    public static function recordNativeArrival(mixed $playthroughId, mixed $characterId, mixed $token, mixed $session, mixed $revision, mixed $arrivedAt, mixed $gamets): array
    {
        return self::dao()->recordNativeArrival($playthroughId, $characterId, $token, $session, $revision, $arrivedAt, $gamets);
    }

    /**
     * Returns the newest occurrences of exactly this playthrough and character, newest first, capped.
     *
     * @return list<array<string, mixed>>
     */
    public static function listForCharacter(mixed $playthroughId, mixed $characterId): array
    {
        return self::dao()->listForCharacter($playthroughId, $characterId);
    }

    /**
     * Uses the shared connection, so a caller's transaction covers the reservation too.
     */
    private static function dao(): NpcScheduleOccurrenceDAO
    {
        return new NpcScheduleOccurrenceDAO(Database::getEntityManager()->getConnection());
    }
}
