<?php

/**
 * Writes and removes notes addressed to named NPCs from the NPC history editor.
 *
 * POST /api/v1/edit/npc-history/{playthrough_id}/{owner_id}/events
 *      {"text", "recipient_ids"}
 *      201 {"item", "recipients"}
 *
 * DELETE /api/v1/edit/npc-history/{playthrough_id}/{owner_id}/events/{event_id}
 *      200 {"removed": "recipient"|"event", "remaining"}
 *
 * The owner is always the first recipient. Up to 11 other NPCs may be named,
 * by character id only. The note is stored at the playthrough's current game
 * time, and each recipient also gets it as a private memory, so it is still
 * recalled after it leaves the NPC's recent history. Removing the owner takes
 * only that NPC off the note and forgets their copy; the row goes away when
 * nobody named remains. A recorded game event is left as it is.
 * The same-origin marker is npc-history-event.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Memory;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use InvalidArgumentException;
use RuntimeException;

final class NpcHistoryEvent
{
    public const MARKER = 'npc-history-event';
    public const MAX_RECIPIENTS = 12;
    public const MAX_TEXT = 4000;
    public const SOURCE = 'npc_editor';
    public const ROLE = 'recipient';
    // core_memory.source_type of the recipients' copies; source_key is "{event id}:{character id}".
    public const MEMORY_SOURCE = 'editor_event';

    /**
     * Reads an exact events tail: "{owner}/events" or "{owner}/events/{event_id}".
     *
     * Anything else, including a bare character id, is not this route.
     *
     * @return array{owner_id: int, event_id: ?int}|null
     */
    public static function parseTail(string $tail): ?array
    {
        if (preg_match('/\A([1-9][0-9]{0,9})\/events\z/', $tail, $create) === 1) {
            $ownerId = NpcRecentHistory::parseCharacterId($create[1]);

            return $ownerId === null ? null : ['owner_id' => $ownerId, 'event_id' => null];
        }
        if (preg_match('/\A([1-9][0-9]{0,9})\/events\/([1-9][0-9]{0,18})\z/', $tail, $remove) !== 1) {
            return null;
        }
        $ownerId = NpcRecentHistory::parseCharacterId($remove[1]);
        $eventId = self::parseEventId($remove[2]);
        if ($ownerId === null || $eventId === null) {
            return null;
        }

        return ['owner_id' => $ownerId, 'event_id' => $eventId];
    }

    /**
     * Reads the create body. The only keys are text and recipient_ids.
     *
     * Text is trimmed, and one outer pair of parentheses is removed, as the
     * editor's donors did. recipient_ids are other NPCs; the owner comes from
     * the path and is not required in the list.
     *
     * @param array<mixed> $body
     * @return array{text: string, recipient_ids: list<int>}
     */
    public static function readRequest(array $body): array
    {
        if (array_is_list($body)) {
            throw new InvalidArgumentException('The request must be {"text", "recipient_ids"}.');
        }
        $keys = array_keys($body);
        sort($keys);
        if ($keys !== ['recipient_ids', 'text']) {
            throw new InvalidArgumentException('The request must be {"text", "recipient_ids"}.');
        }
        if (!is_string($body['text']) || !is_array($body['recipient_ids']) || !array_is_list($body['recipient_ids'])) {
            throw new InvalidArgumentException('The request must be {"text", "recipient_ids"}.');
        }
        if (count($body['recipient_ids']) > self::MAX_RECIPIENTS) {
            throw new InvalidArgumentException('An event can include at most 12 NPCs.');
        }
        $recipientIds = [];
        foreach ($body['recipient_ids'] as $recipientId) {
            if (!is_int($recipientId) || NpcRecentHistory::parseCharacterId((string) $recipientId) !== $recipientId) {
                throw new InvalidArgumentException('recipient_ids must be a list of NPC ids.');
            }
            $recipientIds[] = $recipientId;
        }

        self::noteText($body['text']);

        return ['text' => $body['text'], 'recipient_ids' => array_values(array_unique($recipientIds))];
    }

    /**
     * Stores one note for the named playthrough and its recipients.
     *
     * The timeline row is locked shared first, then this playthrough, then the
     * NPCs in id order. The playthrough in the path is the one written; the
     * active playthrough is never substituted. The clock is the newest moment
     * already recorded for that playthrough.
     *
     * @param list<int> $recipientIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function create(string $playthroughId, int $ownerId, string $text, array $recipientIds): array
    {
        $ordered = [$ownerId];
        foreach ($recipientIds as $recipientId) {
            if (!in_array($recipientId, $ordered, true)) {
                $ordered[] = $recipientId;
            }
        }
        if (count($ordered) > self::MAX_RECIPIENTS) {
            throw new InvalidArgumentException('An event can include at most 12 NPCs.');
        }
        $note = self::noteText($text);

        return self::connection()->transactional(static function () use ($playthroughId, $ordered, $note): array {
            self::lockTimeline();
            if (!self::lockPlaythrough($playthroughId)) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            $lockOrder = $ordered;
            sort($lockOrder, SORT_NUMERIC);
            $names = [];
            foreach ($lockOrder as $characterId) {
                $name = self::lockNpc($characterId);
                if ($name === null) {
                    return ['status' => 404, 'body' => ['error' => 'not_found']];
                }
                $names[$characterId] = $name;
            }
            $moment = BglRun::findNewestMoment($playthroughId);
            if ($moment === null) {
                return ['status' => 409, 'body' => ['error' => 'no_game_time']];
            }

            $event = ContextEvent::record(
                $playthroughId,
                ContextEventType::EditorEvent->value,
                $moment['gamets'],
                $moment['gametm'],
                null,
                array_map(
                    static fn (int $characterId): array => ['character_id' => $characterId, 'role' => self::ROLE],
                    $ordered
                ),
                null,
                [],
                ['text' => $note],
                ['source' => self::SOURCE],
                null,
                null,
                new DateTimeImmutable('now', new DateTimeZone('UTC'))
            );
            $eventId = (int) $event->getId();
            Memory::recordCopies(array_map(static fn (int $characterId): array => [
                'playthrough_id' => $playthroughId,
                'gamets' => $moment['gamets'],
                'gametm' => $moment['gametm'],
                'source_type' => self::MEMORY_SOURCE,
                'source_key' => $eventId . ':' . $characterId,
                'source_id' => $eventId,
                'owner_character_id' => $characterId,
                'character_ids' => [$characterId],
                'location_id' => null,
                'text' => $note,
                'tags' => '',
            ], $ordered));
            $recipients = [];
            foreach ($ordered as $characterId) {
                $recipients[] = ['character_id' => $characterId, 'name' => $names[$characterId]];
            }

            return ['status' => 201, 'body' => [
                'item' => [
                    'id' => $eventId,
                    'event_type' => ContextEventType::EditorEvent->value,
                    'gamets' => $event->getGamets(),
                    'gametm' => $event->getGametm(),
                    'recorded_at' => $event->getRecordedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
                    'text' => $note,
                    'recipient_count' => count($ordered),
                ],
                'recipients' => $recipients,
            ]];
        });
    }

    /**
     * Takes the owner off one editor note, or deletes the note when they are the last NPC on it.
     *
     * The locks are the timeline, this playthrough, the owner, then the event
     * row. The owner's memory copy of the note is deleted with them. A recorded
     * game event, another playthrough's row, and a note this editor did not
     * write are answered as missing and are not changed.
     * The row is not deleted while a diary, memory, proof or detail row still
     * points at it.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public static function remove(string $playthroughId, int $ownerId, int $eventId): array
    {
        return self::connection()->transactional(static function () use ($playthroughId, $ownerId, $eventId): array {
            self::lockTimeline();
            if (!self::lockPlaythrough($playthroughId) || self::lockNpc($ownerId) === null) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            $row = self::connection()->fetchAssociative(
                'SELECT playthrough_id, event_type, characters_present, context_metadata FROM core_context_event '
                . 'WHERE id = :id' . self::lockClause('FOR UPDATE'),
                ['id' => $eventId],
                ['id' => ParameterType::INTEGER]
            );
            if ($row === false || !self::editorNote($row, $playthroughId)) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            $present = self::jsonList($row['characters_present']);
            $remaining = [];
            $ownerPresent = false;
            foreach ($present as $entry) {
                $characterId = is_array($entry) ? ($entry['character_id'] ?? null) : null;
                $matches = (is_int($characterId) || (is_string($characterId) && ctype_digit($characterId)))
                    && (int) $characterId === $ownerId;
                if ($matches) {
                    $ownerPresent = $ownerPresent || (is_array($entry) && ($entry['role'] ?? null) === self::ROLE);
                    continue;
                }
                $remaining[] = $entry;
            }
            if (!$ownerPresent) {
                return ['status' => 404, 'body' => ['error' => 'not_found']];
            }
            self::connection()->executeStatement(
                'DELETE FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :type AND source_key = :key',
                ['playthrough' => $playthroughId, 'type' => self::MEMORY_SOURCE, 'key' => $eventId . ':' . $ownerId]
            );
            $left = 0;
            foreach ($remaining as $entry) {
                $characterId = is_array($entry) ? ($entry['character_id'] ?? null) : null;
                if (is_array($entry) && ($entry['role'] ?? null) === self::ROLE
                    && (is_int($characterId) || (is_string($characterId) && ctype_digit($characterId)))
                    && (int) $characterId >= 1
                ) {
                    $left++;
                }
            }
            if ($left === 0) {
                if (self::referenced($eventId)) {
                    return ['status' => 409, 'body' => ['error' => 'referenced']];
                }
                $deleted = self::connection()->executeStatement(
                    'DELETE FROM core_context_event WHERE id = :id AND playthrough_id = :playthrough '
                    . "AND event_type = :type AND context_metadata->>'source' = :source",
                    [
                        'id' => $eventId,
                        'playthrough' => $playthroughId,
                        'type' => ContextEventType::EditorEvent->value,
                        'source' => self::SOURCE,
                    ],
                    ['id' => ParameterType::INTEGER]
                );
                if ($deleted !== 1) {
                    throw new RuntimeException('The editor note could not be removed.');
                }

                return ['status' => 200, 'body' => ['removed' => 'event', 'remaining' => 0]];
            }

            $updated = self::connection()->executeStatement(
                'UPDATE core_context_event SET characters_present = CAST(:present AS jsonb) '
                . "WHERE id = :id AND playthrough_id = :playthrough AND event_type = :type AND context_metadata->>'source' = :source",
                [
                    'present' => json_encode(array_values($remaining), JSON_THROW_ON_ERROR),
                    'id' => $eventId,
                    'playthrough' => $playthroughId,
                    'type' => ContextEventType::EditorEvent->value,
                    'source' => self::SOURCE,
                ],
                ['id' => ParameterType::INTEGER]
            );
            if ($updated !== 1) {
                throw new RuntimeException('The editor note could not be removed.');
            }

            return ['status' => 200, 'body' => ['removed' => 'recipient', 'remaining' => $left]];
        });
    }

    /**
     * Returns a positive event id that fits a PHP integer, or null when the segment is not one.
     */
    private static function parseEventId(string $eventId): ?int
    {
        $max = (string) PHP_INT_MAX;
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $eventId) !== 1
            || (strlen($eventId) === strlen($max) && strcmp($eventId, $max) > 0)
        ) {
            return null;
        }

        return (int) $eventId;
    }

    /**
     * Returns the note to store: trimmed, with one outer pair of parentheses removed.
     */
    private static function noteText(string $text): string
    {
        if (str_contains($text, "\0")) {
            throw new InvalidArgumentException('Event text cannot contain NUL.');
        }
        $text = trim($text);
        if (strlen($text) >= 2 && str_starts_with($text, '(') && str_ends_with($text, ')')) {
            $text = trim(substr($text, 1, -1));
        }
        if ($text === '') {
            throw new InvalidArgumentException('Event text is required.');
        }
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw new InvalidArgumentException('Event text must be 4000 characters or fewer.');
        }

        return $text;
    }

    /**
     * Locks the single timeline row shared, so a save or load waits until this note is finished.
     */
    private static function lockTimeline(): void
    {
        $revision = self::connection()->fetchOne(
            'SELECT control_revision FROM core_timeline_control WHERE control_id = 1' . self::lockClause('FOR SHARE')
        );
        if ($revision === false) {
            throw new RuntimeException('The core_timeline_control row is missing; run the database migrations before editing NPC history.');
        }
    }

    /**
     * Locks the named playthrough shared. False when that playthrough does not exist.
     */
    private static function lockPlaythrough(string $playthroughId): bool
    {
        return self::connection()->fetchOne(
            'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough' . self::lockClause('FOR SHARE'),
            ['playthrough' => $playthroughId]
        ) !== false;
    }

    /**
     * Locks one NPC shared and returns the name to show, or null when the NPC is not saved.
     */
    private static function lockNpc(int $characterId): ?string
    {
        $name = self::connection()->fetchOne(
            'SELECT canonical_name FROM core_npc WHERE character_id = :character' . self::lockClause('FOR SHARE'),
            ['character' => $characterId],
            ['character' => ParameterType::INTEGER]
        );
        if ($name === false) {
            return null;
        }

        return is_string($name) && $name !== '' ? $name : 'NPC #' . $characterId;
    }

    /**
     * Tells whether the locked row is an editor note in this playthrough.
     *
     * @param array<string, mixed> $row
     */
    private static function editorNote(array $row, string $playthroughId): bool
    {
        if ((string) ($row['playthrough_id'] ?? '') !== $playthroughId
            || ($row['event_type'] ?? null) !== ContextEventType::EditorEvent->value
        ) {
            return false;
        }
        $metadata = self::jsonObject($row['context_metadata'] ?? null);

        return ($metadata['source'] ?? null) === self::SOURCE;
    }

    /**
     * Tells whether some other saved row still points at this event.
     *
     * The tables are the ones that currently reference a context event, either
     * by a foreign key or by the id a memory or a diary keeps. A table this
     * database does not have is skipped. The load-scoped game delete
     * (PrismaHistoryDelete) keeps a referenced line with the same check.
     */
    public static function referenced(int $eventId): bool
    {
        $checks = [
            'core_memory' => 'source_id_from = :id OR source_id_to = :id',
            'core_npc_diary' => 'wait_event_id = :id OR last_event_id = :id OR first_event_id = :id OR source_event_ids @> CAST(:ids AS jsonb)',
            'core_player_diary' => 'last_event_id = :id OR trigger_event_id = :id OR source_event_ids @> CAST(:ids AS jsonb)',
            'core_player_diary_receipt' => 'trigger_event_id = :id',
            'core_physical_observation' => 'context_event_id = :id',
            'core_wait_diary_job' => 'wait_event_id = :id',
            'core_npc_private_thought' => 'event_id = :id',
        ];
        $parameters = ['id' => $eventId, 'ids' => json_encode([$eventId], JSON_THROW_ON_ERROR)];
        $types = ['id' => ParameterType::INTEGER];
        foreach ($checks as $table => $where) {
            $present = self::connection()->fetchOne('SELECT to_regclass(CAST(:name AS text))', ['name' => $table]);
            if ($present === null || $present === false || $present === '') {
                continue;
            }
            $hit = self::connection()->fetchOne(
                "SELECT 1 FROM {$table} WHERE {$where} LIMIT 1",
                $parameters,
                $types
            );
            if ($hit !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns a JSON list stored in a column, or an empty list when the value is not one.
     *
     * @return list<mixed>
     */
    private static function jsonList(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * Returns a JSON object stored in a column.
     *
     * @return array<string, mixed>
     */
    private static function jsonObject(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value) || array_is_list($value)) {
            return [];
        }

        return $value;
    }

    /**
     * Returns a PostgreSQL row lock, or nothing on a database that has no row locks.
     */
    private static function lockClause(string $mode): string
    {
        return self::connection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' ' . $mode : '';
    }

    /**
     * Returns the connection the context tables use.
     */
    private static function connection(): Connection
    {
        return Database::getEntityManager()->getConnection();
    }
}
