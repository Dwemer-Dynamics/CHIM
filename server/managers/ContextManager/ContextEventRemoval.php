<?php

/**
 * Deletes recorded events as undoable edits: the one removal path behind Events and the in-game Chat page.
 *
 * Every delete goes through archiveAndDelete(): the events (and what cascades
 * from them) are kept as an edit branch (EditArchiveDAO), so Undo can put them
 * back, and one core_edit_audit row says who removed what. The in-game delete
 * (PrismaHistoryDelete, channel game) keeps its own narrow rules and calls it
 * for the rows it accepts; the Events page (channel web) uses the rules below.
 *
 * Web rules, for any event of one playthrough, at any game time:
 * - an event the game is still answering (dialogue_status pending) is kept (in_progress);
 * - an event a diary entry was written from is kept (diary) unless the caller
 *   names those entries with include_diaries; they are then deleted with it and
 *   come back together on Undo;
 * - memories summarized from it stay: the NPC already remembers. preview()
 *   lists them so they can be forgotten on the Memories page;
 * - private thoughts and physical observations of the event go with it and
 *   come back on Undo.
 *
 * Locks follow the NPC history editor: the timeline control row shared, then
 * the playthrough shared, then the events for update, so a save or load waits.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Dao\MemoryDAO;
use Chim\Core\DbManager\Database;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

final class ContextEventRemoval
{
    public const MAX_EVENT_IDS = 200;
    // The only counts "Delete latest" offers; one list for the page and the server.
    public const LATEST_COUNTS = [5, 10, 20, 50, 100];

    public const KEPT_IN_PROGRESS = 'in_progress';
    public const KEPT_DIARY = 'diary';

    // Longest excerpt of an event, memory or diary shown in a preview.
    private const EXCERPT = 240;

    /**
     * Archives and deletes already locked events of one playthrough, writing the audit; returns the branch view.
     *
     * @param list<int> $eventIds
     * @param array{npc?: list<int>, player?: list<int>} $diaryIds
     * @return array<string, mixed>
     */
    public static function archiveAndDelete(
        Connection $connection,
        string $playthroughId,
        array $eventIds,
        string $channel,
        ?string $remoteAddress,
        string $action,
        array $diaryIds = []
    ): array {
        return EditArchiveDAO::deleteEvents($connection, $playthroughId, $eventIds, $channel, $remoteAddress, $action, $diaryIds);
    }

    /**
     * Describes what deleting these events would do, without changing anything.
     *
     * @param list<int> $eventIds
     * @return array<string, mixed>
     */
    public static function preview(string $playthroughId, array $eventIds): array
    {
        self::checkIds($eventIds);
        $connection = self::connection();
        $events = self::readEvents($connection, $playthroughId, $eventIds, false);
        $present = array_keys($events);
        $dependents = self::dependents($connection, $playthroughId, $present);
        $items = [];
        foreach ($eventIds as $id) {
            if (!isset($events[$id])) {
                continue;
            }
            $row = $events[$id];
            $reason = self::blockReason($row, $dependents, true);
            $items[] = [
                'id' => (string) $id,
                'event_type' => (string) $row['event_type'],
                'gamets' => (string) $row['gamets'],
                'text' => self::excerpt($row['text']),
                'blocked' => $reason,
                'diaries' => count($dependents['diary_events'][$id] ?? []),
            ];
        }

        return [
            'playthrough_id' => $playthroughId,
            'events' => $items,
            'absent' => array_map('strval', array_values(array_diff($eventIds, $present))),
            'memories' => $dependents['memories'],
            'diaries' => $dependents['diaries'],
            'private_thoughts' => $dependents['private_thoughts'],
            'observations' => $dependents['observations'],
        ];
    }

    /**
     * Deletes the listed events of a playthrough from the web, under the web rules; returns what happened to each id.
     *
     * @param list<int> $eventIds
     * @return array{outcome: string, deleted?: list<string>, kept?: list<array{id: string, reason: string}>, absent?: list<string>, branch?: array<string, mixed>|null}
     */
    public static function remove(string $playthroughId, array $eventIds, bool $includeDiaries, string $channel, ?string $remoteAddress, string $action = 'event.delete'): array
    {
        self::checkIds($eventIds);

        return self::connection()->transactional(static function (Connection $connection) use ($playthroughId, $eventIds, $includeDiaries, $channel, $remoteAddress, $action): array {
            self::lockTimeline($connection);
            if (!self::lockPlaythrough($connection, $playthroughId)) {
                return ['outcome' => 'not_found'];
            }
            $events = self::readEvents($connection, $playthroughId, $eventIds, true);
            $dependents = self::dependents($connection, $playthroughId, array_keys($events));
            $deletable = [];
            $kept = [];
            $absent = [];
            foreach ($eventIds as $id) {
                if (!isset($events[$id])) {
                    $absent[] = (string) $id;
                    continue;
                }
                $reason = self::blockReason($events[$id], $dependents, $includeDiaries);
                if ($reason !== null) {
                    $kept[] = ['id' => (string) $id, 'reason' => $reason];
                    continue;
                }
                $deletable[] = $id;
            }
            $branch = null;
            if ($deletable !== []) {
                $diaryIds = ['npc' => [], 'player' => []];
                foreach ($deletable as $id) {
                    foreach ($dependents['diary_events'][$id] ?? [] as $diary) {
                        $diaryIds[$diary['kind']][] = $diary['id'];
                    }
                }
                $diaryIds = array_map(static fn (array $ids): array => array_values(array_unique($ids)), $diaryIds);
                $branch = self::archiveAndDelete($connection, $playthroughId, $deletable, $channel, $remoteAddress, $action, $diaryIds);
            }

            return [
                'outcome' => 'accepted',
                'deleted' => array_map('strval', $deletable),
                'kept' => $kept,
                'absent' => $absent,
                'branch' => $branch,
            ];
        });
    }

    /**
     * Returns the ids of the newest $count events of a playthrough, in the order shown on the Events page.
     *
     * @return list<int>
     */
    public static function latestIds(string $playthroughId, int $count): array
    {
        if (!in_array($count, self::LATEST_COUNTS, true)) {
            throw new InvalidArgumentException('Choose 5, 10, 20, 50 or 100 events.');
        }

        return array_map('intval', self::connection()->fetchFirstColumn(
            'SELECT id FROM core_context_event WHERE playthrough_id = :playthrough '
            . 'ORDER BY gamets DESC, gametm DESC, recorded_at DESC, id DESC LIMIT :n',
            ['playthrough' => $playthroughId, 'n' => $count]
        ));
    }

    /**
     * Puts back one edit branch of a playthrough under the same locks.
     *
     * @return array<string, mixed>
     */
    public static function undo(string $playthroughId, string $branchId, string $channel, ?string $remoteAddress): array
    {
        return self::connection()->transactional(static function (Connection $connection) use ($playthroughId, $branchId, $channel, $remoteAddress): array {
            self::lockTimeline($connection);
            if (!self::lockPlaythrough($connection, $playthroughId)) {
                return ['outcome' => 'not_found'];
            }

            return EditArchiveDAO::restore($connection, $playthroughId, $branchId, $channel, $remoteAddress);
        });
    }

    /**
     * Refuses an empty, oversized or repeated id list.
     *
     * @param list<int> $eventIds
     */
    private static function checkIds(array $eventIds): void
    {
        if ($eventIds === [] || count($eventIds) > self::MAX_EVENT_IDS || count(array_unique($eventIds)) !== count($eventIds)) {
            throw new InvalidArgumentException('Name 1 to 200 different events.');
        }
        foreach ($eventIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('Event ids are positive integers.');
            }
        }
    }

    /**
     * Reads the named events of a playthrough, keyed by id, optionally locking them.
     *
     * @param list<int> $eventIds
     * @return array<int, array<string, mixed>>
     */
    private static function readEvents(Connection $connection, string $playthroughId, array $eventIds, bool $lock): array
    {
        $rows = $connection->fetchAllAssociative(
            "SELECT id, event_type, gamets, dialogue_status, COALESCE(payload->>'text', payload->>'message', '') AS text "
            . 'FROM core_context_event WHERE playthrough_id = :playthrough AND id IN (:ids) ORDER BY id' . ($lock ? ' FOR UPDATE' : ''),
            ['playthrough' => $playthroughId, 'ids' => $eventIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $events = [];
        foreach ($rows as $row) {
            $events[(int) $row['id']] = $row;
        }

        return $events;
    }

    /**
     * Returns why an event must stay under the web rules, or null.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $dependents
     */
    private static function blockReason(array $row, array $dependents, bool $includeDiaries): ?string
    {
        $id = (int) $row['id'];
        if ($row['dialogue_status'] === 'pending') {
            return self::KEPT_IN_PROGRESS;
        }
        if (!$includeDiaries && ($dependents['diary_events'][$id] ?? []) !== []) {
            return self::KEPT_DIARY;
        }

        return null;
    }

    /**
     * Finds every saved row that depends on these events.
     *
     * @param list<int> $eventIds
     * @return array{memories: list<array<string, mixed>>, diaries: list<array<string, mixed>>, diary_events: array<int, list<array{kind: string, id: int}>>, private_thoughts: int, observations: int}
     */
    private static function dependents(Connection $connection, string $playthroughId, array $eventIds): array
    {
        $result = ['memories' => [], 'diaries' => [], 'diary_events' => [], 'private_thoughts' => 0, 'observations' => 0];
        if ($eventIds === []) {
            return $result;
        }
        $ids = '{' . implode(',', $eventIds) . '}';
        $parameters = ['playthrough' => $playthroughId, 'ids' => $ids];

        // A context memory covers the window of events from source_id_from to source_id_to.
        foreach ($connection->fetchAllAssociative(
            'SELECT m.id, m.owner_character_id, m.gamets, left(m.text, ' . self::EXCERPT . ') AS text FROM core_memory m '
            . "WHERE m.playthrough_id = :playthrough AND m.source_type = :context AND m.status <> 'skipped' AND EXISTS ("
            . 'SELECT 1 FROM unnest(CAST(:ids AS bigint[])) e(id) WHERE e.id BETWEEN m.source_id_from AND m.source_id_to) '
            . 'ORDER BY m.gamets, m.id LIMIT 200',
            $parameters + ['context' => MemoryDAO::SOURCE_CONTEXT]
        ) as $memory) {
            $result['memories'][] = [
                'id' => (string) $memory['id'],
                'private' => $memory['owner_character_id'] !== null,
                'owner_character_id' => $memory['owner_character_id'] === null ? null : (string) $memory['owner_character_id'],
                'gamets' => (string) $memory['gamets'],
                'text' => (string) $memory['text'],
            ];
        }

        $diaryQueries = [
            'npc' => ['core_npc_diary', 'wait_event_id, last_event_id, first_event_id', 'character_id'],
            'player' => ['core_player_diary', 'last_event_id, trigger_event_id', 'NULL::integer AS character_id'],
        ];
        foreach ($diaryQueries as $kind => [$table, $links, $author]) {
            if (!self::tableExists($connection, $table)) {
                continue;
            }
            $linkList = array_map('trim', explode(',', $links));
            $matches = implode(' OR ', array_map(static fn (string $c): string => "d.{$c} = ANY(CAST(:ids AS bigint[]))", $linkList));
            $rows = $connection->fetchAllAssociative(
                "SELECT d.id, {$author}, d.gamets, left(COALESCE(d.text, ''), " . self::EXCERPT . ') AS text, '
                . 'ARRAY(SELECT DISTINCT x FROM unnest(ARRAY[' . implode(', ', array_map(static fn (string $c): string => "d.{$c}", $linkList)) . ']'
                . " || ARRAY(SELECT CAST(v AS bigint) FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(d.source_event_ids) = 'array' "
                . "THEN d.source_event_ids ELSE '[]'::jsonb END) v WHERE v ~ '^[0-9]{1,18}$')) x "
                . 'WHERE x = ANY(CAST(:ids AS bigint[]))) AS hits '
                . "FROM {$table} d WHERE d.playthrough_id = :playthrough AND ({$matches} OR EXISTS ("
                . "SELECT 1 FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(d.source_event_ids) = 'array' THEN d.source_event_ids ELSE '[]'::jsonb END) v "
                . "WHERE v ~ '^[0-9]{1,18}$' AND CAST(v AS bigint) = ANY(CAST(:ids AS bigint[])))) ORDER BY d.gamets, d.id LIMIT 200",
                $parameters
            );
            foreach ($rows as $row) {
                $result['diaries'][] = [
                    'kind' => $kind,
                    'id' => (string) $row['id'],
                    'character_id' => $row['character_id'] === null ? null : (string) $row['character_id'],
                    'gamets' => (string) $row['gamets'],
                    'text' => (string) $row['text'],
                ];
                foreach (self::pgArray($row['hits']) as $eventId) {
                    $result['diary_events'][$eventId][] = ['kind' => $kind, 'id' => (int) $row['id']];
                }
            }
        }

        if (self::tableExists($connection, 'core_npc_private_thought')) {
            $result['private_thoughts'] = (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM core_npc_private_thought WHERE event_id = ANY(CAST(:ids AS bigint[]))',
                ['ids' => $ids]
            );
        }
        if (self::tableExists($connection, 'core_physical_observation')) {
            $result['observations'] = (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM core_physical_observation WHERE context_event_id = ANY(CAST(:ids AS bigint[]))',
                ['ids' => $ids]
            );
        }

        return $result;
    }

    /**
     * Reads a PostgreSQL integer array value.
     *
     * @return list<int>
     */
    private static function pgArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_map('intval', $value);
        }
        $value = trim((string) $value, '{}');

        return $value === '' ? [] : array_map('intval', explode(',', $value));
    }

    /**
     * Tells whether a table of the current schema exists.
     */
    private static function tableExists(Connection $connection, string $table): bool
    {
        $present = $connection->fetchOne('SELECT to_regclass(CAST(:name AS text))', ['name' => $table]);

        return $present !== null && $present !== false && $present !== '';
    }

    /**
     * Cuts a text for a preview.
     */
    private static function excerpt(mixed $text): string
    {
        $text = trim((string) $text);

        return mb_strlen($text) > self::EXCERPT ? mb_substr($text, 0, self::EXCERPT - 1) . '…' : $text;
    }

    /**
     * Locks the timeline control row shared, so a save or load waits for this edit.
     */
    private static function lockTimeline(Connection $connection): void
    {
        if ($connection->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR SHARE') === false) {
            throw new RuntimeException('The core_timeline_control row is missing; run the database migrations.');
        }
    }

    /**
     * Locks the named playthrough shared. False when it does not exist.
     */
    private static function lockPlaythrough(Connection $connection, string $playthroughId): bool
    {
        return $connection->fetchOne(
            'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough FOR SHARE',
            ['playthrough' => $playthroughId]
        ) !== false;
    }

    /**
     * Returns the connection the context tables use.
     */
    private static function connection(): Connection
    {
        return Database::getEntityManager()->getConnection();
    }
}
