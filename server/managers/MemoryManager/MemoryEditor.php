<?php

/**
 * Edits, forgets and restores long-term memories from the Memories page (and the MCP memory tool), with Undo.
 *
 * Nothing here deletes a memory row. Forgetting sets core_memory.status to
 * 'forgotten': no NPC recalls it, no middle-term digest reads it and it is not
 * embedded, while the row keeps the memory-context and memory-sources workers
 * from writing it again. Private memories are in-fiction (an NPC's own) and are
 * shown and edited in full like shared ones.
 *
 * - edit(): text, tags, emotion, importance and type, at the expected revision.
 *   A changed text or tags clears the stored embedding, so the memory-embedding
 *   worker embeds it again; the full-text column follows the text by itself.
 * - forget() / restore(): one or more memories.
 * - clearNpc(): the NPC forgets everything: its private memories are forgotten
 *   and it is taken off the shared ones (a shared memory nobody remembers any
 *   more is forgotten too).
 * - forgetAll(): every remembered memory of the playthrough.
 * - undo(): puts back what one of these changes did, if none of those memories
 *   was changed since.
 *
 * Every change writes one core_edit_audit row (entity memory) holding, for each
 * memory, the fields before, the fields after and the revision it ended at.
 * Locks: the timeline control row shared, the playthrough shared, then the
 * memories for update, so a save or load waits.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager;

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Memory;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

final class MemoryEditor
{
    public const MAX_IDS = 200;
    public const MAX_TEXT = 8000;
    public const MAX_TAGS = 1000;
    public const FORGET_ALL_CONFIRM = 'forget all';

    // The fields an edit may change, and the fields an audit keeps for each memory.
    private const EDITABLE = ['text', 'tags', 'emotion', 'importance', 'memory_type'];
    private const KEPT = ['reinforces_id', 'status', 'character_ids', 'text', 'tags', 'emotion', 'importance', 'memory_type'];
    private const UNDOABLE = ['memory.edit', 'memory.forget', 'memory.restore', 'memory.clear_npc', 'memory.forget_all'];
    // The memory columns every read and write of this class returns.
    private const COLUMNS = 'id, playthrough_id, owner_character_id, reinforces_id, character_ids::text AS character_ids, text, tags, emotion, '
        . 'importance, memory_type, status, revision, source_type, gamets';

    /**
     * Changes the given fields of one memory at its expected revision.
     *
     * @param array<string, mixed> $changes
     * @return array{outcome: string, memory?: array<string, mixed>, audit_id?: string}
     */
    public static function edit(string $playthroughId, int $memoryId, int $expectedRevision, array $changes, string $channel, ?string $remote): array
    {
        $changes = self::checkChanges($changes);

        return self::locked($playthroughId, static function (Connection $connection) use ($playthroughId, $memoryId, $expectedRevision, $changes, $channel, $remote): array {
            $rows = self::lockMemories($connection, $playthroughId, [$memoryId]);
            if ($rows === []) {
                return ['outcome' => 'not_found'];
            }
            $row = $rows[$memoryId];
            if ((int) $row['revision'] !== $expectedRevision) {
                return ['outcome' => 'conflict', 'memory' => self::view($row)];
            }
            $changed = array_filter($changes, static fn (mixed $value, string $field): bool => self::value($row, $field) !== $value, ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                return ['outcome' => 'unchanged', 'memory' => self::view($row)];
            }
            $edits = [];
            $extra = [];
            if (isset($changed['text'])) {
                // The quoted evidence no longer describes either end of these links.
                // Keep the earlier memory's revision so undo cannot reconnect to a rewritten event.
                if ($row['reinforces_id'] !== null) {
                    $parent = (int) $row['reinforces_id'];
                    // The locked follow-up already blocks a concurrent unlink from the original.
                    $revision = $connection->fetchOne('SELECT revision FROM core_memory WHERE id = :id AND playthrough_id = :p',
                        ['id' => $parent, 'p' => $playthroughId]);
                    if ($revision !== false) {
                        $extra['original'] = ['id' => $parent, 'revision' => (int) $revision];
                    }
                    $changed['reinforces_id'] = null;
                }
                $followers = self::followUps($connection, $playthroughId, $memoryId);
                foreach ($followers as $id => $followUp) {
                    $edits[$id] = [$followUp, self::write($connection, $followUp, ['reinforces_id' => null])];
                }
            }
            $after = self::write($connection, $row, $changed);
            $edits[$memoryId] = [$row, $after];
            $auditId = self::audit($connection, $playthroughId, $channel, $remote, 'memory.edit', $edits, $extra);

            return ['outcome' => 'accepted', 'memory' => self::view($after), 'audit_id' => $auditId];
        });
    }

    /**
     * Forgets the listed memories; ones already forgotten are left as they are.
     *
     * @param list<int> $memoryIds
     * @return array{outcome: string, changed?: list<string>, absent?: list<string>, audit_id?: string|null}
     */
    public static function forget(string $playthroughId, array $memoryIds, string $channel, ?string $remote): array
    {
        return self::setStatus($playthroughId, $memoryIds, 'forgotten', 'memory.forget', $channel, $remote);
    }

    /**
     * Restores the listed forgotten memories.
     *
     * @param list<int> $memoryIds
     * @return array{outcome: string, changed?: list<string>, absent?: list<string>, audit_id?: string|null}
     */
    public static function restore(string $playthroughId, array $memoryIds, string $channel, ?string $remote): array
    {
        return self::setStatus($playthroughId, $memoryIds, 'active', 'memory.restore', $channel, $remote);
    }

    /**
     * Counts what clearNpc() would change, without changing anything.
     *
     * @return array{outcome: string, name?: string, private?: int, shared?: int}
     */
    public static function clearNpcPreview(string $playthroughId, int $characterId): array
    {
        $connection = self::connection();
        $name = $connection->fetchOne('SELECT canonical_name FROM core_npc WHERE character_id = :id', ['id' => $characterId]);
        if ($name === false || $connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = :p', ['p' => $playthroughId]) === false) {
            return ['outcome' => 'not_found'];
        }
        $counts = $connection->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE owner_character_id = :id) AS private, '
            . 'COUNT(*) FILTER (WHERE owner_character_id IS NULL AND character_ids @> jsonb_build_array(CAST(:id AS integer))) AS shared '
            . "FROM core_memory WHERE playthrough_id = :p AND status = 'active'",
            ['id' => $characterId, 'p' => $playthroughId]
        );

        return ['outcome' => 'accepted', 'name' => (string) $name, 'private' => (int) $counts['private'], 'shared' => (int) $counts['shared']];
    }

    /**
     * Makes one NPC forget every memory it has in this playthrough. $confirmName must be its name.
     *
     * @return array{outcome: string, forgotten?: int, unlisted?: int, audit_id?: string|null}
     */
    public static function clearNpc(string $playthroughId, int $characterId, string $confirmName, string $channel, ?string $remote): array
    {
        return self::locked($playthroughId, static function (Connection $connection) use ($playthroughId, $characterId, $confirmName, $channel, $remote): array {
            $name = $connection->fetchOne('SELECT canonical_name FROM core_npc WHERE character_id = :id FOR SHARE', ['id' => $characterId]);
            if ($name === false) {
                return ['outcome' => 'not_found'];
            }
            if (mb_strtolower(trim($confirmName)) !== mb_strtolower(trim((string) $name))) {
                return ['outcome' => 'confirm_mismatch'];
            }
            $ids = array_map('intval', $connection->fetchFirstColumn(
                'SELECT id FROM core_memory WHERE playthrough_id = :p AND status = \'active\' AND (owner_character_id = :id '
                . 'OR (owner_character_id IS NULL AND character_ids @> jsonb_build_array(CAST(:id AS integer)))) ORDER BY id',
                ['p' => $playthroughId, 'id' => $characterId]
            ));
            $changes = [];
            $forgotten = 0;
            $unlisted = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (self::lockMemories($connection, $playthroughId, $chunk) as $id => $row) {
                    if ($row['owner_character_id'] !== null) {
                        $update = ['status' => 'forgotten'];
                    } else {
                        $people = array_values(array_filter(
                            self::value($row, 'character_ids'),
                            static fn (mixed $person): bool => (int) $person !== $characterId
                        ));
                        $update = ['character_ids' => $people] + ($people === [] ? ['status' => 'forgotten'] : []);
                    }
                    if (isset($update['status'])) {
                        $forgotten++;
                    } else {
                        $unlisted++;
                    }
                    $changes[$id] = [$row, self::write($connection, $row, $update)];
                }
            }
            $auditId = $changes === [] ? null : self::audit($connection, $playthroughId, $channel, $remote, 'memory.clear_npc', $changes, ['character_id' => $characterId]);

            return ['outcome' => 'accepted', 'forgotten' => $forgotten, 'unlisted' => $unlisted, 'audit_id' => $auditId];
        });
    }

    /**
     * Counts the remembered memories of a playthrough.
     */
    public static function countActive(string $playthroughId): int
    {
        return (int) self::connection()->fetchOne(
            "SELECT COUNT(*) FROM core_memory WHERE playthrough_id = :p AND status = 'active'",
            ['p' => $playthroughId]
        );
    }

    /**
     * Forgets every remembered memory of the playthrough. $confirm must be "forget all".
     *
     * @return array{outcome: string, changed?: int, audit_id?: string|null}
     */
    public static function forgetAll(string $playthroughId, string $confirm, string $channel, ?string $remote): array
    {
        if (mb_strtolower(trim($confirm)) !== self::FORGET_ALL_CONFIRM) {
            return ['outcome' => 'confirm_mismatch'];
        }
        $ids = array_map('intval', self::connection()->fetchFirstColumn(
            "SELECT id FROM core_memory WHERE playthrough_id = :p AND status = 'active' ORDER BY id",
            ['p' => $playthroughId]
        ));
        if ($ids === []) {
            return ['outcome' => 'accepted', 'changed' => 0, 'audit_id' => null];
        }

        return self::locked($playthroughId, static function (Connection $connection) use ($playthroughId, $ids, $channel, $remote): array {
            $changes = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach (self::lockMemories($connection, $playthroughId, $chunk) as $id => $row) {
                    if ($row['status'] === 'active') {
                        $changes[$id] = [$row, self::write($connection, $row, ['status' => 'forgotten'])];
                    }
                }
            }
            $auditId = $changes === [] ? null : self::audit($connection, $playthroughId, $channel, $remote, 'memory.forget_all', $changes);

            return ['outcome' => 'accepted', 'changed' => count($changes), 'audit_id' => $auditId];
        });
    }

    /**
     * Puts back what one memory change did. Refused when any of its memories changed since (conflict) or it was undone.
     *
     * @return array{outcome: string, changed?: int, audit_id?: string}
     */
    public static function undo(string $playthroughId, int $auditId, string $channel, ?string $remote): array
    {
        return self::locked($playthroughId, static function (Connection $connection) use ($playthroughId, $auditId, $channel, $remote): array {
            $audit = $connection->fetchAssociative(
                "SELECT * FROM core_edit_audit WHERE id = :id AND playthrough_id = :p AND entity = 'memory' FOR UPDATE",
                ['id' => $auditId, 'p' => $playthroughId]
            );
            if ($audit === false || !in_array($audit['action'], self::UNDOABLE, true)) {
                return ['outcome' => 'not_found'];
            }
            $undone = $connection->fetchOne(
                "SELECT 1 FROM core_edit_audit WHERE playthrough_id = :p AND action = 'memory.undo' AND after->>'undoes' = :id",
                ['p' => $playthroughId, 'id' => (string) $auditId]
            );
            if ($undone !== false) {
                return ['outcome' => 'undone'];
            }
            $before = json_decode((string) $audit['before'], true)['memories'] ?? [];
            $snapshot = json_decode((string) $audit['after'], true);
            $after = $snapshot['memories'] ?? [];
            if (isset($snapshot['original'])) {
                $parent = (int) $snapshot['original']['id'];
                $original = self::lockMemories($connection, $playthroughId, [$parent])[$parent] ?? null;
                if ($original === null || (int) $original['revision'] !== $snapshot['original']['revision']) {
                    throw new MemoryEditConflict();
                }
            }
            $ids = array_map('intval', array_keys($before));
            sort($ids);
            $changes = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $rows = self::lockMemories($connection, $playthroughId, $chunk);
                foreach ($chunk as $id) {
                    $row = $rows[$id] ?? null;
                    if ($row === null || (int) $row['revision'] !== (int) ($after[(string) $id]['revision'] ?? -1)) {
                        throw new MemoryEditConflict();
                    }
                    // A new follow-up to the edited wording makes that undo stale.
                    if (isset($before[$id]['text']) && array_diff_key(self::followUps($connection, $playthroughId, $id), $changes) !== []) {
                        throw new MemoryEditConflict();
                    }
                    $changes[$id] = [$row, self::write($connection, $row, array_intersect_key($before[(string) $id], array_flip(self::KEPT)))];
                }
            }
            $undoId = self::audit($connection, $playthroughId, $channel, $remote, 'memory.undo', $changes, ['undoes' => (string) $auditId]);

            return ['outcome' => 'accepted', 'changed' => count($changes), 'audit_id' => $undoId];
        }, true);
    }

    /**
     * Sets the status of the listed memories that do not have it yet.
     *
     * @param list<int> $memoryIds
     * @return array{outcome: string, changed?: list<string>, absent?: list<string>, audit_id?: string|null}
     */
    private static function setStatus(string $playthroughId, array $memoryIds, string $status, string $action, string $channel, ?string $remote): array
    {
        self::checkIds($memoryIds);

        return self::locked($playthroughId, static function (Connection $connection) use ($playthroughId, $memoryIds, $status, $action, $channel, $remote): array {
            $rows = self::lockMemories($connection, $playthroughId, $memoryIds);
            $changes = [];
            foreach ($rows as $id => $row) {
                if ($row['status'] !== $status) {
                    $changes[$id] = [$row, self::write($connection, $row, ['status' => $status])];
                }
            }
            $auditId = $changes === [] ? null : self::audit($connection, $playthroughId, $channel, $remote, $action, $changes);

            return [
                'outcome' => 'accepted',
                'changed' => array_map('strval', array_keys($changes)),
                'absent' => array_map('strval', array_values(array_diff($memoryIds, array_keys($rows)))),
                'audit_id' => $auditId,
            ];
        });
    }

    /**
     * Writes the changed fields of one locked memory and returns the row as it now is.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function write(Connection $connection, array $row, array $changes): array
    {
        $sets = [];
        $parameters = ['id' => (int) $row['id']];
        foreach ($changes as $field => $value) {
            if (!in_array($field, self::KEPT, true)) {
                throw new RuntimeException('Unexpected memory field.');
            }
            if ($field === 'character_ids') {
                $sets[] = 'character_ids = CAST(:character_ids AS jsonb)';
                $parameters['character_ids'] = json_encode(array_values(array_map('intval', (array) $value)), JSON_THROW_ON_ERROR);
            } else {
                $sets[] = "{$field} = :{$field}";
                $parameters[$field] = $value;
            }
        }
        if (array_key_exists('text', $changes) || array_key_exists('tags', $changes)) {
            // The stored vector described the old words; the memory-embedding worker makes a new one.
            $sets[] = 'embedding_384 = NULL, embedding_model = NULL, embedded_at = NULL';
        }
        $sets[] = 'revision = revision + 1';
        $updated = $connection->fetchAssociative(
            'UPDATE core_memory SET ' . implode(', ', $sets) . ' WHERE id = :id RETURNING ' . self::COLUMNS,
            $parameters
        );
        if ($updated === false) {
            throw new RuntimeException('The memory could not be changed.');
        }

        return $updated;
    }

    /** Lock all follow-ups, including forgotten ones that can be restored later. */
    private static function followUps(Connection $connection, string $playthroughId, int $id): array {
        $rows = $connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' FROM core_memory WHERE playthrough_id = :p AND reinforces_id = :id ORDER BY id FOR UPDATE',
            ['p' => $playthroughId, 'id' => $id]
        );

        return array_column($rows, null, 'id');
    }

    /**
     * Locks the listed memories of a playthrough, keyed by id.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private static function lockMemories(Connection $connection, string $playthroughId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $connection->fetchAllAssociative(
            // A marker of a window with no dialogue is not a memory: it can be neither edited, forgotten nor restored.
            'SELECT ' . self::COLUMNS . " FROM core_memory WHERE playthrough_id = :p AND id IN (:ids) AND status <> 'skipped' ORDER BY id FOR UPDATE",
            ['p' => $playthroughId, 'ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        return $byId;
    }

    /**
     * Writes one audit row with each memory's fields before and after, and the revision it ended at.
     *
     * @param array<int, array{0: array<string, mixed>, 1: array<string, mixed>}> $changes
     * @param array<string, mixed> $extra
     */
    private static function audit(Connection $connection, string $playthroughId, string $channel, ?string $remote, string $action, array $changes, array $extra = []): string
    {
        $before = [];
        $after = [];
        foreach ($changes as $id => [$old, $new]) {
            $fields = [];
            foreach (self::KEPT as $field) {
                if (self::value($old, $field) !== self::value($new, $field)) {
                    $fields[] = $field;
                }
            }
            $before[(string) $id] = [];
            $after[(string) $id] = ['revision' => (int) $new['revision']];
            foreach ($fields as $field) {
                $before[(string) $id][$field] = self::value($old, $field);
                $after[(string) $id][$field] = self::value($new, $field);
            }
        }

        return EditArchiveDAO::audit(
            $connection,
            $playthroughId,
            $channel,
            $remote,
            $action,
            'memory',
            array_keys($changes),
            ['memories' => $before] + $extra,
            ['memories' => $after] + $extra
        );
    }

    /**
     * Returns one field of a memory row in its PHP type.
     *
     * @param array<string, mixed> $row
     */
    private static function value(array $row, string $field): mixed
    {
        return match ($field) {
            'reinforces_id' => $row[$field] === null ? null : (int) $row[$field],
            'character_ids' => array_values(array_map('intval', (array) (is_string($row['character_ids']) ? json_decode($row['character_ids'], true) : $row['character_ids']))),
            'importance' => round((float) $row['importance'], 3),
            default => (string) $row[$field],
        };
    }

    /**
     * Describes a memory row for the page.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function view(array $row): array
    {
        return [
            'memory_id' => (string) $row['id'],
            'text' => (string) $row['text'],
            'tags' => (string) $row['tags'],
            'emotion' => (string) $row['emotion'],
            'importance' => round((float) $row['importance'], 3),
            'memory_type' => (string) $row['memory_type'],
            'status' => (string) $row['status'],
            'revision' => (int) $row['revision'],
            'visibility' => $row['owner_character_id'] === null ? 'public' : 'private',
        ];
    }

    /**
     * Checks an edit's fields: only the editable ones, each valid.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function checkChanges(array $changes): array
    {
        if ($changes === [] || array_diff(array_keys($changes), self::EDITABLE) !== []) {
            throw new InvalidArgumentException('Change text, tags, emotion, importance or memory_type.');
        }
        $checked = [];
        foreach ($changes as $field => $value) {
            if ($field === 'importance') {
                if ((!is_int($value) && !is_float($value)) || $value < 0 || $value > 1) {
                    throw new InvalidArgumentException('Importance is a number from 0 to 1.');
                }
                $checked[$field] = round((float) $value, 3);
                continue;
            }
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new InvalidArgumentException("{$field} must be text.");
            }
            if ($field === 'text') {
                $value = trim($value);
                if ($value === '' || mb_strlen($value) > self::MAX_TEXT) {
                    throw new InvalidArgumentException('A memory needs 1 to ' . self::MAX_TEXT . ' characters of text.');
                }
            } elseif ($field === 'tags' && mb_strlen($value) > self::MAX_TAGS) {
                throw new InvalidArgumentException('Tags take at most ' . self::MAX_TAGS . ' characters.');
            } elseif ($field === 'emotion' && $value !== '' && !in_array($value, Memory::EMOTIONS, true)) {
                throw new InvalidArgumentException('Emotion must be one of: ' . implode(', ', Memory::EMOTIONS) . ', or empty.');
            } elseif ($field === 'memory_type' && !in_array($value, Memory::TYPES, true)) {
                throw new InvalidArgumentException('Type must be one of: ' . implode(', ', Memory::TYPES) . '.');
            }
            $checked[$field] = $value;
        }

        return $checked;
    }

    /**
     * Refuses an empty, oversized or repeated id list.
     *
     * @param list<int> $ids
     */
    private static function checkIds(array $ids): void
    {
        if ($ids === [] || count($ids) > self::MAX_IDS || count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Name 1 to ' . self::MAX_IDS . ' different memories.');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('Memory ids are positive integers.');
            }
        }
    }

    /**
     * Runs $work in one transaction under the timeline and playthrough locks; not_found when the playthrough is unknown.
     *
     * @param callable(Connection): array<string, mixed> $work
     * @return array<string, mixed>
     */
    private static function locked(string $playthroughId, callable $work, bool $conflictIsOutcome = false): array
    {
        try {
            return self::connection()->transactional(static function (Connection $connection) use ($playthroughId, $work): array {
                if ($connection->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR SHARE') === false) {
                    throw new RuntimeException('The core_timeline_control row is missing; run the database migrations.');
                }
                if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = :p FOR SHARE', ['p' => $playthroughId]) === false) {
                    return ['outcome' => 'not_found'];
                }

                return $work($connection);
            });
        } catch (MemoryEditConflict $conflict) {
            if (!$conflictIsOutcome) {
                throw $conflict;
            }

            return ['outcome' => 'conflict'];
        }
    }

    /**
     * Returns the connection the memory tables use.
     */
    private static function connection(): Connection
    {
        return Database::getEntityManager()->getConnection();
    }
}
