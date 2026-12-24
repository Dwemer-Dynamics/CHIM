<?php

/**
 * Provides application-facing reads, revision-checked writes and use checks of the daily schedules
 * an author wrote for one NPC in one playthrough.
 *
 * Only the authored definition is kept here; when each occurrence happens is
 * ScheduleClock's work, and the reservation of one occurrence and what became
 * of it is NpcScheduleOccurrence's.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractNpcSchedule;

class NpcSchedule extends AbstractNpcSchedule
{
    // The outcome of a read or a write.
    public const ACCEPTED = NpcScheduleDAO::ACCEPTED;
    public const REJECTED = NpcScheduleDAO::REJECTED;

    public const NAME_MAX_LENGTH = NpcScheduleDAO::NAME_MAX_LENGTH;
    public const MAX_PER_CHARACTER = NpcScheduleDAO::MAX_PER_CHARACTER;

    /**
     * Returns one schedule of exactly this playthrough and character, or not_found.
     *
     * @return array<string, mixed>
     */
    public static function read(mixed $playthroughId, mixed $characterId, mixed $scheduleId): array
    {
        return self::dao()->read($playthroughId, $characterId, $scheduleId);
    }

    /**
     * Returns every schedule of exactly this playthrough and character, by arrival minute, capped for display.
     *
     * @return list<array<string, mixed>>
     */
    public static function listForCharacter(mixed $playthroughId, mixed $characterId): array
    {
        return self::dao()->listForCharacter($playthroughId, $characterId);
    }

    /**
     * Creates a schedule at revision 1; refusals are not_found, limit_reached, invalid_destination and overlap.
     *
     * @return array<string, mixed>
     */
    public static function create(mixed $playthroughId, mixed $characterId, mixed $fields): array
    {
        return self::dao()->write($playthroughId, $characterId, null, $fields, null);
    }

    /**
     * Replaces all fields of a schedule if $expectedRevision is still its revision.
     *
     * Refusals are not_found, stale_revision (also for the same values),
     * invalid_destination, destination_changed, overlap and
     * revision_exhausted; the same values are accepted with changed false and
     * nothing written. A destination ID whose stable key changed is taken up
     * only when $rebindKey names the key it has now.
     *
     * @return array<string, mixed>
     */
    public static function update(
        mixed $playthroughId,
        mixed $characterId,
        mixed $scheduleId,
        mixed $fields,
        mixed $expectedRevision,
        mixed $rebindKey = null
    ): array {
        return self::dao()->write($playthroughId, $characterId, $scheduleId, $fields, $expectedRevision, $rebindKey);
    }

    /**
     * Tells whether a schedule revision looked usable when read: exact owner, active playthrough and NPC, same revision, same destination.
     *
     * Advisory only; it holds nothing, so the answer can be out of date by the time it is acted on.
     *
     * @return array<string, mixed>
     */
    public static function checkUse(mixed $playthroughId, mixed $characterId, mixed $scheduleId, mixed $revision): array
    {
        return self::dao()->checkUse($playthroughId, $characterId, $scheduleId, $revision);
    }

    /**
     * Uses the shared connection, so a caller's transaction covers the read or write too.
     */
    private static function dao(): NpcScheduleDAO
    {
        return new NpcScheduleDAO(Database::getEntityManager()->getConnection());
    }
}
