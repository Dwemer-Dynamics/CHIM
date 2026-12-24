<?php

/**
 * Removes public conversation lines of the current load for the in-game Chat and History pages.
 *
 * Two requests, both naming the load the game is playing:
 *
 *   {"type": "history.delete", "playthrough_id", "session_id", "event_ids": [id, ...]}
 *       removes the listed lines (1 to 50 distinct ids from history.read)
 *   {"type": "history.clear", "playthrough_id", "session_id"}
 *       removes up to 200 of the newest public lines recorded during this load
 *
 * A line qualifies only when it is a public conversation line exactly as the
 * history read defines it (PrismaHistoryReadDAO::publicItem()) and it was
 * recorded during the current load: after the save that was loaded, because
 * a load discards every event after its save point. Private events, other
 * event types and lines of earlier loads are never removed. A line another
 * saved row still points at (a memory, a diary, a private thought, ...) is
 * kept, with the same check the NPC history editor uses, so nothing derived
 * from it is cascaded away. Everything runs in one transaction under the
 * shared lock of the active playthrough, so a save or load waits for it.
 * Removed lines are kept as an undoable edit (ContextEventRemoval), so the
 * The Events page lists them under Recently deleted with the web's own deletes.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Dao\PrismaHistoryReadDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use JsonException;

final class PrismaHistoryDelete
{
    public const TYPE_DELETE = 'history.delete';
    public const TYPE_CLEAR = 'history.clear';
    public const RESULT_TYPE = 'history.deleted';

    // A request with 50 large ids still fits well inside 2 KiB.
    public const MAX_BODY_BYTES = 2048;
    public const MAX_EVENT_IDS = 50;

    // Clearing looks at no more than this many of the newest qualifying lines in one request.
    public const CLEAR_LIMIT = 200;

    // Fixed reasons a listed line is kept.
    public const KEPT_NOT_PUBLIC = 'not_public';
    public const KEPT_EARLIER_LOAD = 'earlier_load';
    public const KEPT_REFERENCED = 'referenced';

    // The root object, then the event_ids list. A deeper value is refused.
    private const MAX_JSON_DEPTH = 3;

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Checks a raw request body and returns its parts, before any database work.
     *
     * Only the exact keys of each request type are accepted. Ids are positive
     * JSON integers, each named once.
     *
     * @return array{type: string, playthrough_id: string, session_id: string, event_ids: list<int>}
     * @throws InvalidArgumentException When the body is not one of the two exact shapes.
     */
    public static function readRequest(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }
        try {
            $decoded = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }
        if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }

        $type = $decoded['type'] ?? null;
        $keys = ['type', 'playthrough_id', 'session_id'];
        if ($type === self::TYPE_DELETE) {
            $keys[] = 'event_ids';
        } elseif ($type !== self::TYPE_CLEAR) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }
        $given = array_keys($decoded);
        sort($given);
        sort($keys);
        if ($given !== $keys) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }

        $playthrough = $decoded['playthrough_id'];
        $session = $decoded['session_id'];
        if (!is_string($playthrough) || preg_match(self::UUID_PATTERN, $playthrough) !== 1
            || !is_string($session) || preg_match(self::UUID_PATTERN, $session) !== 1
        ) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }

        $eventIds = [];
        if ($type === self::TYPE_DELETE) {
            $eventIds = self::eventIds($decoded['event_ids']);
        }

        return ['type' => $type, 'playthrough_id' => $playthrough, 'session_id' => $session, 'event_ids' => $eventIds];
    }

    /**
     * Runs one checked request against the load it names.
     *
     * The outcome is "accepted" with the result, or "inactive_playthrough" or
     * "inactive_session" when that load is no longer the one the server follows.
     *
     * @param array{type: string, playthrough_id: string, session_id: string, event_ids: list<int>} $request
     * @return array{outcome: string, result?: array<string, mixed>}
     */
    public static function run(array $request): array
    {
        $playthrough = $request['playthrough_id'];
        $session = $request['session_id'];
        $outcome = Playthrough::withActivePlaythrough($playthrough, static function () use ($request, $playthrough, $session): array {
            // The playthrough row is locked shared here, so the session and the loaded save point cannot change under us.
            if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                return ['outcome' => 'inactive_session'];
            }
            $loadedGamets = PrismaHistoryReadDAO::loadedGamets(self::connection(), $playthrough);
            if ($request['type'] === self::TYPE_CLEAR) {
                $result = self::clearCurrentLoad($playthrough, $loadedGamets);
            } else {
                $result = self::deleteListed($playthrough, $loadedGamets, $request['event_ids']);
            }

            return ['outcome' => Playthrough::ACCEPTED, 'result' => $result];
        });
        if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
            return ['outcome' => 'inactive_playthrough'];
        }
        if ($outcome['result']['outcome'] !== Playthrough::ACCEPTED) {
            return ['outcome' => $outcome['result']['outcome']];
        }

        return [
            'outcome' => Playthrough::ACCEPTED,
            'result' => ['type' => self::RESULT_TYPE, 'playthrough_id' => $playthrough, 'session_id' => $session]
                + $outcome['result']['result'],
        ];
    }

    /**
     * Checks the event_ids list: 1 to 50 distinct positive integers.
     *
     * @return list<int>
     */
    private static function eventIds(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === [] || count($value) > self::MAX_EVENT_IDS) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }
        foreach ($value as $id) {
            // A number too large for an integer decodes as a float and is refused here.
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('The history delete request is not valid.');
            }
        }
        if (count(array_unique($value)) !== count($value)) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }

        return $value;
    }

    /**
     * Removes the listed lines that qualify and reports what happened to every id.
     *
     * An id with no row in this playthrough is "absent", so repeating a
     * request answers cleanly. A row that does not qualify is "kept" with
     * its fixed reason.
     *
     * @param list<int> $eventIds
     * @return array{deleted: list<int>, kept: list<array{id: int, reason: string}>, absent: list<int>, truncated: bool}
     */
    private static function deleteListed(string $playthrough, ?int $loadedGamets, array $eventIds): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, gamets, payload, context_metadata, characters_present, '
            . 'CASE WHEN ' . PrismaHistoryReadDAO::PUBLIC_DIALOGUE_FILTER . ' THEN 1 ELSE 0 END AS dialogue '
            . 'FROM core_context_event WHERE playthrough_id = :playthrough AND id IN (:ids) ORDER BY id FOR UPDATE',
            ['playthrough' => $playthrough, 'ids' => $eventIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $found = [];
        foreach ($rows as $row) {
            $found[(int) $row['id']] = $row;
        }

        $deletable = [];
        $kept = [];
        $absent = [];
        foreach ($eventIds as $id) {
            $row = $found[$id] ?? null;
            if ($row === null) {
                $absent[] = $id;
                continue;
            }
            $reason = self::keepReason($row, $loadedGamets);
            if ($reason !== null) {
                $kept[] = ['id' => $id, 'reason' => $reason];
                continue;
            }
            $deletable[] = $id;
        }
        self::deleteRows($playthrough, $deletable);

        return ['deleted' => $deletable, 'kept' => $kept, 'absent' => $absent, 'truncated' => false];
    }

    /**
     * Removes the newest public lines recorded during this load, up to CLEAR_LIMIT of them.
     *
     * Only lines that are still referenced are reported as kept; private
     * events and lines of earlier loads are not looked at. truncated is true
     * when the limit was reached, so older lines of this load may remain.
     *
     * @return array{deleted: list<int>, kept: list<array{id: int, reason: string}>, absent: list<int>, truncated: bool}
     */
    private static function clearCurrentLoad(string $playthrough, ?int $loadedGamets): array
    {
        $parameters = ['playthrough' => $playthrough];
        $sinceLoad = '';
        if ($loadedGamets !== null) {
            $sinceLoad = ' AND gamets > :loaded';
            $parameters['loaded'] = $loadedGamets;
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, gamets, payload, context_metadata, characters_present, 1 AS dialogue FROM core_context_event '
            . 'WHERE playthrough_id = :playthrough AND ' . PrismaHistoryReadDAO::PUBLIC_DIALOGUE_FILTER . $sinceLoad
            . ' ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . self::CLEAR_LIMIT . ' FOR UPDATE',
            $parameters
        );

        $deletable = [];
        $kept = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $reason = self::keepReason($row, $loadedGamets);
            if ($reason === self::KEPT_REFERENCED) {
                $kept[] = ['id' => $id, 'reason' => $reason];
            } elseif ($reason === null) {
                $deletable[] = $id;
            }
        }
        self::deleteRows($playthrough, $deletable);

        return ['deleted' => $deletable, 'kept' => $kept, 'absent' => [], 'truncated' => count($rows) === self::CLEAR_LIMIT];
    }

    /**
     * Returns why a locked row must stay, or null when it may be removed.
     *
     * The checks go from the cheapest to the reference lookup, which is only
     * made for a public line of this load.
     *
     * @param array<string, mixed> $row
     */
    private static function keepReason(array $row, ?int $loadedGamets): ?string
    {
        if ((int) $row['dialogue'] !== 1 || PrismaHistoryReadDAO::publicItem($row) === null) {
            return self::KEPT_NOT_PUBLIC;
        }
        if (!PrismaHistoryReadDAO::recordedThisLoad((int) $row['gamets'], $loadedGamets)) {
            return self::KEPT_EARLIER_LOAD;
        }
        if (NpcHistoryEvent::referenced((int) $row['id'])) {
            return self::KEPT_REFERENCED;
        }

        return null;
    }

    /**
     * Deletes the checked rows of this playthrough as one undoable edit; every one of them must go.
     *
     * The rows are locked by this transaction. ContextEventRemoval archives
     * them (so the Events page can undo the delete) and writes the edit audit
     * with channel game; a different count rolls the whole request back.
     *
     * @param list<int> $ids
     */
    private static function deleteRows(string $playthrough, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        ContextEventRemoval::archiveAndDelete(self::connection(), $playthrough, $ids, EditArchiveDAO::CHANNEL_GAME, null, 'event.delete.game');
    }

    /**
     * Returns the connection the context tables use.
     */
    private static function connection(): Connection
    {
        return Database::getEntityManager()->getConnection();
    }
}
