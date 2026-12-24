<?php

/**
 * Reads and changes the persistent tasks authors assign to NPCs, and their explicit completion on the save timeline.
 *
 * A task has two parts with different lifetimes:
 * - the definition (core_npc_task) is authored data of one playthrough, like
 *   the player background: what the task is, its revision, and whether the
 *   author withdrew it. Saves and loads never copy or rewind it, so loading
 *   an older save of the same playthrough keeps the latest definition and a
 *   withdrawal;
 * - the progress (core_npc_task_progress) is save state: an explicit
 *   completion is rewound by loading a save made before it. PlaythroughDAO
 *   records a mark at every save, keeps the newest marks of each playthrough
 *   across switches, and on every load (switching or not) deletes the
 *   progress above the mark of the loaded point.
 *
 * Nothing here runs a task, tells the game or a prompt about it, or completes
 * it on its own: a task is only ever open or marked complete by an explicit
 * request.
 *
 * Locks: an authored change locks only the task row FOR NO KEY UPDATE, its
 * owner FOR KEY SHARE NOWAIT (except a cancel, whose owner may be gone) and,
 * to create a task, the playthrough FOR KEY SHARE under an advisory lock of
 * that playthrough so two creations cannot both pass the limits. The owner
 * lock conflicts only with deleting that NPC (or changing its key), which
 * makes the change busy at once; the NPC updates of a load take FOR NO KEY
 * UPDATE, which does not conflict with it. None of them takes the timeline
 * control row. A completion is save state, so it runs
 * under the shared control lock and the active playthrough lock:
 * a save or load waits for it, and it is refused when a
 * save, load or switch happened since the client's read.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class NpcTaskDAO
{
    public const ACCEPTED = PlaythroughDAO::ACCEPTED;
    public const REJECTED = PlaythroughDAO::REJECTED;

    public const KIND_REMINDER = 'reminder';
    public const KIND_DESTINATION = 'destination';

    // The only definition format; a later format gets a new number and a migration.
    public const FORMAT_VERSION = 1;

    // The longest reminder, in characters (Unicode code points).
    public const TEXT_MAX_LENGTH = 500;

    // Assigned (not withdrawn) tasks one NPC, and one playthrough, may have; a list is never longer than the second.
    public const MAX_ASSIGNED_PER_CHARACTER = 8;
    public const MAX_ASSIGNED_PER_PLAYTHROUGH = 128;

    // Only the canonical lowercase form, as for playthrough IDs.
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // core_npc.character_id is an INTEGER.
    private const CHARACTER_ID_MAX = 2147483647;
    // A location ID as decimal text, the form the location editor gives it: no sign, spaces or leading zeros.
    private const LOCATION_ID_PATTERN = '/\A[1-9][0-9]{0,18}\z/';
    // PostgreSQL's lock_not_available, raised by NOWAIT; DBAL has no exception class of its own for it.
    private const LOCK_NOT_AVAILABLE = '55P03';

    // One task with its owner, progress and destination as they are now; filtered by the callers.
    private const VIEW_SELECT = 'SELECT t.task_id, t.playthrough_id, t.character_id, t.format_version, t.kind, t.reminder_text, '
        . 't.destination_plugin, t.destination_baseid, t.authored_state, t.revision, t.created_at, t.updated_at, '
        . 'n.canonical_name AS owner_name, (n.character_id IS NOT NULL) AS owner_exists, '
        . 'p.definition_revision AS completed_revision, p.marked_at, '
        . 'l.location_id AS destination_location_id, l.name AS destination_name '
        . 'FROM core_npc_task t '
        . 'LEFT JOIN core_npc n ON n.character_id = t.character_id '
        . 'LEFT JOIN core_npc_task_progress p ON p.task_id = t.task_id '
        . "LEFT JOIN core_location l ON l.kind = 'game' AND l.plugin = t.destination_plugin AND l.baseid = t.destination_baseid ";

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Lists the assigned tasks of exactly this playthrough, oldest first, optionally of one NPC only; null when the playthrough is unknown.
     *
     * Withdrawn tasks are kept but not listed. The list is read in one short
     * transaction under the shared control lock, so it matches the witness it
     * returns: the control revision and playthrough a completion must send
     * back. The witness is null while the playthrough is not the active one,
     * because only the active timeline has progress that can change.
     *
     * @return array{playthrough_id: string, witness: ?array{control_revision: int, playthrough_id: string}, truncated: bool, tasks: list<array<string, mixed>>}|null
     * @throws InvalidArgumentException When an ID is invalid.
     */
    public static function listFor(mixed $playthroughId, mixed $characterId = null): ?array
    {
        self::checkUuid($playthroughId, 'playthrough');
        if ($characterId !== null) {
            self::checkCharacterId($characterId);
        }

        $captured = PlaythroughDAO::captureWorkerControl(static function () use ($playthroughId, $characterId): ?array {
            $connection = self::connection();
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough', ['playthrough' => $playthroughId]) === false) {
                return null;
            }
            $filter = $characterId === null ? '' : 'AND t.character_id = :character ';
            $rows = $connection->fetchAllAssociative(
                self::VIEW_SELECT . "WHERE t.playthrough_id = :playthrough AND t.authored_state = 'assigned' " . $filter
                . 'ORDER BY t.created_at, t.task_id LIMIT ' . (self::MAX_ASSIGNED_PER_PLAYTHROUGH + 1),
                ['playthrough' => $playthroughId] + ($characterId === null ? [] : ['character' => $characterId]),
                $characterId === null ? [] : ['character' => ParameterType::INTEGER]
            );

            return $rows;
        });
        if ($captured['input'] === null) {
            return null;
        }

        $rows = $captured['input'];
        $active = $captured['playthrough_id'] === $playthroughId;

        return [
            'playthrough_id' => $playthroughId,
            'witness' => $active ? ['control_revision' => $captured['control_revision'], 'playthrough_id' => $playthroughId] : null,
            'truncated' => count($rows) > self::MAX_ASSIGNED_PER_PLAYTHROUGH,
            'tasks' => array_map(self::view(...), array_slice($rows, 0, self::MAX_ASSIGNED_PER_PLAYTHROUGH)),
        ];
    }

    /**
     * Returns the open reminder texts of one NPC for its own dialogue prompt, oldest first, at most MAX_ASSIGNED_PER_CHARACTER.
     *
     * Only assigned format-1 reminders of exactly this playthrough while it is
     * the active one, owned by this registered NPC and not marked complete on
     * the current timeline. Destinations, withdrawn and completed tasks, other
     * NPCs and other playthroughs give nothing. One statement with no lock,
     * transaction or write of its own: the caller runs it while the turn is
     * still current. It is field projection, not permission: choosing the
     * turn and the listener stays with the caller. The texts are not escaped.
     *
     * @return list<string>
     * @throws InvalidArgumentException When an ID is invalid.
     */
    public static function remindersForPrompt(mixed $playthroughId, mixed $characterId): array
    {
        self::checkUuid($playthroughId, 'playthrough');
        self::checkCharacterId($characterId);

        $texts = self::connection()->fetchFirstColumn(
            'SELECT t.reminder_text FROM core_npc_task t '
            . 'JOIN core_playthrough pt ON pt.playthrough_id = t.playthrough_id AND pt.active '
            . 'JOIN core_npc n ON n.character_id = t.character_id '
            . "WHERE t.playthrough_id = :playthrough AND t.character_id = :character AND t.kind = 'reminder' "
            . "AND t.authored_state = 'assigned' AND t.format_version = :format "
            . 'AND NOT EXISTS (SELECT 1 FROM core_npc_task_progress p WHERE p.task_id = t.task_id) '
            . 'ORDER BY t.created_at, t.task_id LIMIT ' . self::MAX_ASSIGNED_PER_CHARACTER,
            ['playthrough' => $playthroughId, 'character' => $characterId, 'format' => self::FORMAT_VERSION],
            ['character' => ParameterType::INTEGER, 'format' => ParameterType::INTEGER]
        );

        return array_map(strval(...), $texts);
    }

    /**
     * Returns what the NPC's own dialogue actions may use: its open reminders with their IDs and revisions, and
     * whether one more task fits under both limits.
     *
     * The same rows remindersForPrompt() reads (assigned format-1 reminders of exactly this active playthrough,
     * owned by this registered NPC, with no completion on the current timeline), oldest first. Like that read,
     * it takes no lock and writes nothing; the caller runs it while the turn is still current. `room` is false
     * when the NPC already holds MAX_ASSIGNED_PER_CHARACTER assigned tasks or the playthrough holds
     * MAX_ASSIGNED_PER_PLAYTHROUGH. Destinations count towards the limits but are never listed.
     *
     * @return array{open: list<array{task_id: string, revision: int, text: string}>, room: bool}
     * @throws InvalidArgumentException When an ID is invalid.
     */
    public static function forDialogueActions(mixed $playthroughId, mixed $characterId): array
    {
        self::checkUuid($playthroughId, 'playthrough');
        self::checkCharacterId($characterId);

        $connection = self::connection();
        $rows = $connection->fetchAllAssociative(
            'SELECT t.task_id, t.revision, t.reminder_text FROM core_npc_task t '
            . 'JOIN core_playthrough pt ON pt.playthrough_id = t.playthrough_id AND pt.active '
            . 'JOIN core_npc n ON n.character_id = t.character_id '
            . "WHERE t.playthrough_id = :playthrough AND t.character_id = :character AND t.kind = 'reminder' "
            . "AND t.authored_state = 'assigned' AND t.format_version = :format "
            . 'AND NOT EXISTS (SELECT 1 FROM core_npc_task_progress p WHERE p.task_id = t.task_id) '
            . 'ORDER BY t.created_at, t.task_id LIMIT ' . self::MAX_ASSIGNED_PER_CHARACTER,
            ['playthrough' => $playthroughId, 'character' => $characterId, 'format' => self::FORMAT_VERSION],
            ['character' => ParameterType::INTEGER, 'format' => ParameterType::INTEGER]
        );
        $counts = $connection->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE character_id = :character) AS own, COUNT(*) AS total FROM core_npc_task '
            . "WHERE playthrough_id = :playthrough AND authored_state = 'assigned'",
            ['playthrough' => $playthroughId, 'character' => $characterId],
            ['character' => ParameterType::INTEGER]
        );
        $own = (int) ($counts['own'] ?? self::MAX_ASSIGNED_PER_CHARACTER);
        $total = (int) ($counts['total'] ?? self::MAX_ASSIGNED_PER_PLAYTHROUGH);

        return [
            'open' => array_map(static fn (array $row): array => [
                'task_id' => (string) $row['task_id'],
                'revision' => (int) $row['revision'],
                'text' => (string) $row['reminder_text'],
            ], $rows),
            'room' => $own < self::MAX_ASSIGNED_PER_CHARACTER && $total < self::MAX_ASSIGNED_PER_PLAYTHROUGH,
        ];
    }

    /**
     * Creates a task for an NPC of a known playthrough, under the ID the client chose.
     *
     * The playthrough need not be the active one: a task
     * is authored data of that playthrough. The owner must be a registered
     * NPC, and a destination must resolve now to exactly one named game
     * location (see resolveDestination()). Sending the same creation again
     * answers the stored task with changed false while it is unchanged at
     * revision 1 and, for a destination, its location ID still resolves to
     * the stored key; any other use of an existing task ID is task_exists,
     * without saying where that task belongs, and never changes the stored task.
     *
     * @return array{outcome: string, changed?: bool, reason?: string, retryable?: bool, task?: array<string, mixed>}
     * @throws InvalidArgumentException When an ID or the definition is invalid.
     */
    public static function assign(mixed $playthroughId, mixed $taskId, mixed $characterId, mixed $definition): array
    {
        self::checkScope($playthroughId, $taskId, $characterId);
        $wanted = self::checkDefinition($definition);

        return self::busyWhenLocked(static function () use ($playthroughId, $taskId, $characterId, $wanted): array {
            $connection = self::connection();
            // Creations of one playthrough take turns, so two of them cannot both pass the limits below.
            $connection->executeStatement(
                "SELECT pg_advisory_xact_lock(hashtext('chim.npc_task'), hashtext(:playthrough))",
                ['playthrough' => $playthroughId]
            );
            $playthroughExists = $connection->fetchOne(
                'SELECT 1 FROM core_playthrough WHERE playthrough_id = :playthrough FOR KEY SHARE',
                ['playthrough' => $playthroughId]
            ) !== false;
            if (!$playthroughExists) {
                return ['outcome' => self::REJECTED, 'reason' => 'not_found'];
            }
            if (!self::lockOwner($characterId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'unknown_character'];
            }
            $values = self::resolveDefinition($wanted);

            $existing = self::lockTask($taskId);
            if ($existing !== false) {
                // A replay must name the stored definition exactly. A destination is compared by the key its location ID resolves to now:
                // if that catalog row changed or went away, the replay cannot be verified, and the stored key is never rebound to it.
                $replay = !is_string($values) && (string) $existing['playthrough_id'] === $playthroughId && (int) $existing['character_id'] === $characterId
                    && (int) $existing['revision'] === 1 && $existing['authored_state'] === 'assigned' && self::sameDefinition($existing, $values);

                return $replay
                    ? ['outcome' => self::ACCEPTED, 'changed' => false, 'task' => self::readView($taskId)]
                    : ['outcome' => self::REJECTED, 'reason' => 'task_exists'];
            }
            if (is_string($values)) {
                return ['outcome' => self::REJECTED, 'reason' => $values];
            }

            $counts = $connection->fetchAssociative(
                'SELECT COUNT(*) AS in_playthrough, COUNT(*) FILTER (WHERE character_id = :character) AS for_character '
                . "FROM core_npc_task WHERE playthrough_id = :playthrough AND authored_state = 'assigned'",
                ['playthrough' => $playthroughId, 'character' => $characterId],
                ['character' => ParameterType::INTEGER]
            );
            if ((int) $counts['for_character'] >= self::MAX_ASSIGNED_PER_CHARACTER
                || (int) $counts['in_playthrough'] >= self::MAX_ASSIGNED_PER_PLAYTHROUGH) {
                return ['outcome' => self::REJECTED, 'reason' => 'task_limit'];
            }

            // A creation of the same ID in another playthrough does not take this advisory lock; whichever commits first keeps the ID.
            $inserted = $connection->executeStatement(
                'INSERT INTO core_npc_task (task_id, playthrough_id, character_id, format_version, kind, reminder_text, '
                . 'destination_plugin, destination_baseid, authored_state, revision, created_at, updated_at) '
                . "VALUES (:task, :playthrough, :character, :format, :kind, :reminder_text, :destination_plugin, :destination_baseid, 'assigned', 1, NOW(), NOW()) "
                . 'ON CONFLICT (task_id) DO NOTHING',
                ['task' => $taskId, 'playthrough' => $playthroughId, 'character' => $characterId, 'format' => self::FORMAT_VERSION] + $values,
                ['character' => ParameterType::INTEGER, 'format' => ParameterType::INTEGER]
            );
            if ((int) $inserted === 0) {
                return ['outcome' => self::REJECTED, 'reason' => 'task_exists'];
            }

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'task' => self::readView($taskId)];
        });
    }

    /**
     * Replaces the definition of an assigned task when $expectedRevision is still its revision.
     *
     * The task must belong to exactly this playthrough and NPC (not_found
     * otherwise, without saying whether the ID exists elsewhere). A withdrawn
     * task cannot change (withdrawn), and neither can one marked complete on
     * the current timeline (completed): loading a save from before the
     * completion reopens it for editing. The same definition is accepted with
     * changed false and nothing written; otherwise the revision moves on by one.
     *
     * @return array{outcome: string, changed?: bool, reason?: string, retryable?: bool, task?: array<string, mixed>}
     * @throws InvalidArgumentException When an ID, the definition or the revision is invalid.
     */
    public static function edit(mixed $playthroughId, mixed $taskId, mixed $characterId, mixed $definition, mixed $expectedRevision): array
    {
        self::checkScope($playthroughId, $taskId, $characterId);
        $wanted = self::checkDefinition($definition);
        self::checkRevision($expectedRevision);

        return self::busyWhenLocked(static function () use ($playthroughId, $taskId, $characterId, $wanted, $expectedRevision): array {
            $row = self::lockTaskInScope($taskId, $playthroughId, $characterId);
            if ($row === false) {
                return ['outcome' => self::REJECTED, 'reason' => 'not_found'];
            }
            $refusal = self::authoredRefusal($row, $expectedRevision) ?? (self::isCompleted($taskId) ? 'completed' : null);
            if ($refusal !== null) {
                return ['outcome' => self::REJECTED, 'reason' => $refusal, 'task' => self::readView($taskId)];
            }
            if (!self::lockOwner($characterId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'unknown_character'];
            }
            $values = self::resolveDefinition($wanted);
            if (is_string($values)) {
                return ['outcome' => self::REJECTED, 'reason' => $values];
            }
            if (self::sameDefinition($row, $values)) {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'task' => self::readView($taskId)];
            }
            // The column is a BIGINT, whose largest value is PHP_INT_MAX; refuse instead of failing in SQL.
            if ((int) $row['revision'] === PHP_INT_MAX) {
                return ['outcome' => self::REJECTED, 'reason' => 'revision_exhausted', 'task' => self::readView($taskId)];
            }

            self::connection()->executeStatement(
                'UPDATE core_npc_task SET kind = :kind, reminder_text = :reminder_text, destination_plugin = :destination_plugin, '
                . 'destination_baseid = :destination_baseid, revision = revision + 1, updated_at = NOW() WHERE task_id = :task',
                $values + ['task' => $taskId]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'task' => self::readView($taskId)];
        });
    }

    /**
     * Withdraws a task when $expectedRevision is still its revision: the author's cancellation, kept across loads.
     *
     * A withdrawal is authored data, so loading an older save of the same
     * playthrough does not bring the task back. Its progress is left to the
     * timeline as it is. Withdrawing a withdrawn task again is accepted with
     * changed false. The owner may be gone: a task of a deleted NPC can still
     * be withdrawn.
     *
     * @return array{outcome: string, changed?: bool, reason?: string, retryable?: bool, task?: array<string, mixed>}
     * @throws InvalidArgumentException When an ID or the revision is invalid.
     */
    public static function cancel(mixed $playthroughId, mixed $taskId, mixed $characterId, mixed $expectedRevision): array
    {
        self::checkScope($playthroughId, $taskId, $characterId);
        self::checkRevision($expectedRevision);

        return self::busyWhenLocked(static function () use ($playthroughId, $taskId, $characterId, $expectedRevision): array {
            $row = self::lockTaskInScope($taskId, $playthroughId, $characterId);
            if ($row === false) {
                return ['outcome' => self::REJECTED, 'reason' => 'not_found'];
            }
            if ((int) $row['revision'] !== $expectedRevision) {
                return ['outcome' => self::REJECTED, 'reason' => 'stale_revision', 'task' => self::readView($taskId)];
            }
            if ($row['authored_state'] === 'withdrawn') {
                return ['outcome' => self::ACCEPTED, 'changed' => false, 'task' => self::readView($taskId)];
            }
            if ((int) $row['revision'] === PHP_INT_MAX) {
                return ['outcome' => self::REJECTED, 'reason' => 'revision_exhausted', 'task' => self::readView($taskId)];
            }

            self::connection()->executeStatement(
                "UPDATE core_npc_task SET authored_state = 'withdrawn', revision = revision + 1, updated_at = NOW() WHERE task_id = :task",
                ['task' => $taskId]
            );

            return ['outcome' => self::ACCEPTED, 'changed' => true, 'task' => self::readView($taskId)];
        });
    }

    /**
     * Marks an assigned task complete on the current timeline, at the revision the author saw.
     *
     * $witness is the one listFor() returned: a save, load or switch since
     * then is stale_load, and a playthrough that is not the active one is
     * inactive_playthrough. The task must be in scope, assigned, at
     * $expectedRevision and owned by a registered NPC. Marking it again is
     * accepted with changed false. The completion is save state: loading a
     * save recorded before it removes it.
     *
     * @param mixed $witness array{control_revision: int, playthrough_id: string}
     * @param array{plugin: string, refid: string}|null $nativeActor The placed destination actor, if completion is native.
     * @return array{outcome: string, changed?: bool, reason?: string, retryable?: bool, task?: array<string, mixed>}
     * @throws InvalidArgumentException When an ID, the revision or the witness is invalid.
     */
    public static function complete(mixed $playthroughId, mixed $taskId, mixed $characterId, mixed $expectedRevision, mixed $witness, ?array $nativeActor = null): array
    {
        self::checkScope($playthroughId, $taskId, $characterId);
        self::checkRevision($expectedRevision);
        if ($nativeActor !== null && (count($nativeActor) !== 2 || !is_string($nativeActor['plugin'] ?? null)
            || $nativeActor['plugin'] === '' || !is_string($nativeActor['refid'] ?? null)
            || preg_match('/\A00[0-9a-f]{6}\z/i', $nativeActor['refid']) !== 1)) {
            throw new InvalidArgumentException('Native completion requires the exact placed actor link.');
        }
        $witnessKeys = is_array($witness) ? array_keys($witness) : [];
        sort($witnessKeys);
        if ($witnessKeys !== ['control_revision', 'playthrough_id'] || !is_int($witness['control_revision']) || $witness['control_revision'] < 0 || $witness['playthrough_id'] !== $playthroughId) {
            throw new InvalidArgumentException('The witness must be the control_revision and playthrough_id read with the task list.');
        }

        return self::busyWhenLocked(static function () use ($playthroughId, $taskId, $characterId, $expectedRevision, $witness, $nativeActor): array {
            $captured = PlaythroughDAO::withCurrentWorkerCapture($witness, static fn (): array => PlaythroughDAO::withActivePlaythrough(
                $playthroughId,
                static fn (): array => self::completeLocked($playthroughId, $taskId, $characterId, $expectedRevision, $nativeActor)
            ));
            if ($captured['outcome'] !== self::ACCEPTED) {
                return ['outcome' => self::REJECTED, 'reason' => 'stale_load'];
            }
            $active = $captured['result'];

            return $active['outcome'] === self::ACCEPTED ? $active['result'] : ['outcome' => self::REJECTED, 'reason' => 'inactive_playthrough'];
        });
    }

    /**
     * Writes the completion once the timeline locks are held: checks the task, then inserts its progress row.
     *
     * @return array{outcome: string, changed?: bool, reason?: string, task?: array<string, mixed>}
     */
    private static function completeLocked(string $playthroughId, string $taskId, int $characterId, int $expectedRevision, ?array $nativeActor): array
    {
        $row = self::lockTaskInScope($taskId, $playthroughId, $characterId);
        if ($row === false) {
            return ['outcome' => self::REJECTED, 'reason' => 'not_found'];
        }
        $refusal = self::authoredRefusal($row, $expectedRevision);
        if ($refusal !== null) {
            return ['outcome' => self::REJECTED, 'reason' => $refusal, 'task' => self::readView($taskId)];
        }
        if (!self::lockOwner($characterId)) {
            return ['outcome' => self::REJECTED, 'reason' => 'unknown_character'];
        }
        if ($nativeActor !== null) {
            if ($row['kind'] !== self::KIND_DESTINATION) {
                return ['outcome' => self::REJECTED, 'reason' => 'not_destination'];
            }
            $actors = self::connection()->fetchAllAssociative(
                "SELECT plugin, refid FROM core_npc_actor WHERE character_id = ? AND plugin <> '' "
                . "AND refid ~ '^00[0-9A-Fa-f]{6}$' ORDER BY plugin, refid LIMIT 2 FOR SHARE NOWAIT", [$characterId]
            );
            if (count($actors) !== 1 || $actors[0]['plugin'] !== $nativeActor['plugin']
                || $actors[0]['refid'] !== $nativeActor['refid']) {
                return ['outcome' => self::REJECTED, 'reason' => 'actor_changed'];
            }
        }
        if (self::isCompleted($taskId)) {
            return ['outcome' => self::ACCEPTED, 'changed' => false, 'task' => self::readView($taskId)];
        }

        // progress_seq comes from its sequence; the save that follows records the highest one as its mark.
        self::connection()->executeStatement(
            "INSERT INTO core_npc_task_progress (task_id, playthrough_id, state, definition_revision, marked_at) "
            . "VALUES (:task, :playthrough, 'completed', :revision, NOW())",
            ['task' => $taskId, 'playthrough' => $playthroughId, 'revision' => $expectedRevision],
            ['revision' => ParameterType::INTEGER]
        );

        return ['outcome' => self::ACCEPTED, 'changed' => true, 'task' => self::readView($taskId)];
    }

    /**
     * Runs a change in one transaction and answers busy when the owner NPC it had to lock was being deleted.
     *
     * @param callable(): array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function busyWhenLocked(callable $change): array
    {
        try {
            return self::connection()->transactional($change);
        } catch (DriverException $exception) {
            // transactional() has already rolled back, so nothing of this change was written.
            if ($exception->getSQLState() !== self::LOCK_NOT_AVAILABLE) {
                throw $exception;
            }

            return ['outcome' => self::REJECTED, 'reason' => 'busy', 'retryable' => true];
        }
    }

    /**
     * Returns the reason an assigned-task change must be refused for its stored row, or null: withdrawn, then stale_revision.
     *
     * @param array<string, mixed> $row
     */
    private static function authoredRefusal(array $row, int $expectedRevision): ?string
    {
        if ($row['authored_state'] === 'withdrawn') {
            return 'withdrawn';
        }

        return (int) $row['revision'] === $expectedRevision ? null : 'stale_revision';
    }

    /**
     * Locks the task row (FOR NO KEY UPDATE) and returns it, or false when there is none.
     *
     * @return array<string, mixed>|false
     */
    private static function lockTask(string $taskId): array|false
    {
        return self::connection()->fetchAssociative(
            'SELECT task_id, playthrough_id, character_id, kind, reminder_text, destination_plugin, destination_baseid, authored_state, revision '
            . 'FROM core_npc_task WHERE task_id = :task FOR NO KEY UPDATE',
            ['task' => $taskId]
        );
    }

    /**
     * Locks the task row when it belongs to exactly this playthrough and NPC; false otherwise, as if it did not exist.
     *
     * @return array<string, mixed>|false
     */
    private static function lockTaskInScope(string $taskId, string $playthroughId, int $characterId): array|false
    {
        $row = self::lockTask($taskId);
        if ($row === false || (string) $row['playthrough_id'] !== $playthroughId || (int) $row['character_id'] !== $characterId) {
            return false;
        }

        return $row;
    }

    /**
     * Locks the owner NPC so it cannot be deleted before the change commits; false when it is not registered.
     *
     * FOR KEY SHARE conflicts only with a delete of the row (or a change of
     * its key), not with the FOR NO KEY UPDATE of an ordinary update such as a
     * load's restore. NOWAIT: an NPC a delete holds raises lock_not_available,
     * which busyWhenLocked() answers as busy, so the two never wait for each other.
     */
    private static function lockOwner(int $characterId): bool
    {
        return self::connection()->fetchOne(
            'SELECT 1 FROM core_npc WHERE character_id = :character FOR KEY SHARE NOWAIT',
            ['character' => $characterId],
            ['character' => ParameterType::INTEGER]
        ) !== false;
    }

    /**
     * Tells whether the task is marked complete on the current timeline.
     */
    private static function isCompleted(string $taskId): bool
    {
        return self::connection()->fetchOne('SELECT 1 FROM core_npc_task_progress WHERE task_id = :task', ['task' => $taskId]) !== false;
    }

    /**
     * Turns a checked definition into the stored columns, resolving a destination; returns the refusal reason when it does not resolve.
     *
     * @param array{kind: string, text: ?string, location_id: ?int} $wanted
     * @return array{kind: string, reminder_text: ?string, destination_plugin: ?string, destination_baseid: ?string}|string
     */
    private static function resolveDefinition(array $wanted): array|string
    {
        if ($wanted['kind'] === self::KIND_REMINDER) {
            return ['kind' => self::KIND_REMINDER, 'reminder_text' => $wanted['text'], 'destination_plugin' => null, 'destination_baseid' => null];
        }
        $destination = self::resolveDestination($wanted['location_id']);
        if (is_string($destination)) {
            return $destination;
        }

        return ['kind' => self::KIND_DESTINATION, 'reminder_text' => null] + $destination;
    }

    /**
     * Resolves a location ID to the stable key of one named game location, as the location reference resolver does.
     *
     * Only game locations are accepted: their plugin and local FormID survive
     * load-order changes and catalog exports. Places a player or curator
     * named (curated, player) can be renamed or removed, so they are
     * unsupported_destination for now. An unknown ID, a game row without its
     * key or a name, or a key shared by several rows is unresolved_destination.
     *
     * @return array{destination_plugin: string, destination_baseid: string}|string
     */
    private static function resolveDestination(int $locationId): array|string
    {
        $row = self::connection()->fetchAssociative(
            'SELECT l.kind, l.plugin, l.baseid, l.name, (SELECT COUNT(*) FROM core_location g '
            . "WHERE g.kind = 'game' AND g.plugin = l.plugin AND g.baseid = l.baseid) AS same_key "
            . 'FROM core_location l WHERE l.location_id = :location',
            ['location' => $locationId],
            ['location' => ParameterType::INTEGER]
        );
        if ($row === false) {
            return 'unresolved_destination';
        }
        if ($row['kind'] !== 'game') {
            return 'unsupported_destination';
        }
        if ($row['plugin'] === null || $row['plugin'] === '' || $row['baseid'] === null || $row['baseid'] === ''
            || trim((string) $row['name']) === '' || (int) $row['same_key'] !== 1) {
            return 'unresolved_destination';
        }

        return ['destination_plugin' => (string) $row['plugin'], 'destination_baseid' => (string) $row['baseid']];
    }

    /**
     * Tells whether a stored row already holds these definition columns.
     *
     * @param array<string, mixed> $row
     * @param array{kind: string, reminder_text: ?string, destination_plugin: ?string, destination_baseid: ?string} $values
     */
    private static function sameDefinition(array $row, array $values): bool
    {
        foreach ($values as $column => $value) {
            if (($row[$column] === null ? null : (string) $row[$column]) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads one task as listFor() shows it.
     *
     * @return array<string, mixed>
     * @throws RuntimeException When the task was just locked or written and cannot be read.
     */
    private static function readView(string $taskId): array
    {
        $row = self::connection()->fetchAssociative(self::VIEW_SELECT . 'WHERE t.task_id = :task', ['task' => $taskId]);
        if ($row === false) {
            throw new RuntimeException('An NPC task that was just locked could not be read.');
        }

        return self::view($row);
    }

    /**
     * Describes a task for its callers: the definition, who owns it, whether its destination resolves now, and its progress.
     *
     * Progress is open unless the author marked the task complete on this
     * timeline; nothing reports that an NPC acted on it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function view(array $row): array
    {
        $task = $row['kind'] === self::KIND_REMINDER
            ? ['kind' => self::KIND_REMINDER, 'text' => (string) $row['reminder_text']]
            : ['kind' => self::KIND_DESTINATION, 'destination' => [
                'plugin' => (string) $row['destination_plugin'],
                'baseid' => (string) $row['destination_baseid'],
                'resolved' => $row['destination_location_id'] !== null,
                // Decimal text, as the location editor gives IDs, so a browser never rounds it.
                'location_id' => $row['destination_location_id'] === null ? null : (string) $row['destination_location_id'],
                'name' => $row['destination_name'] === null ? null : (string) $row['destination_name'],
            ]];
        $progress = $row['completed_revision'] === null
            ? ['state' => 'open']
            : ['state' => 'completed', 'definition_revision' => (int) $row['completed_revision'], 'marked_at' => (string) $row['marked_at']];

        return [
            'task_id' => (string) $row['task_id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'character_id' => (int) $row['character_id'],
            'owner' => ['exists' => (bool) $row['owner_exists'], 'name' => $row['owner_name'] === null ? null : (string) $row['owner_name']],
            'format_version' => (int) $row['format_version'],
            'revision' => (int) $row['revision'],
            'state' => (string) $row['authored_state'],
            'task' => $task,
            'progress' => $progress,
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Checks the playthrough, task and owner IDs of a change.
     *
     * @throws InvalidArgumentException When one is invalid.
     */
    private static function checkScope(mixed $playthroughId, mixed $taskId, mixed $characterId): void
    {
        self::checkUuid($playthroughId, 'playthrough');
        self::checkUuid($taskId, 'task');
        self::checkCharacterId($characterId);
    }

    /**
     * Refuses anything but a canonical lowercase UUID, without trimming or changing its case.
     *
     * @throws InvalidArgumentException When the ID is not one.
     */
    private static function checkUuid(mixed $id, string $what): void
    {
        if (!is_string($id) || preg_match(self::UUID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException("The {$what} ID must be a lowercase UUID.");
        }
    }

    /**
     * Refuses a character ID that is not a positive INTEGER.
     *
     * @throws InvalidArgumentException When it is not one.
     */
    private static function checkCharacterId(mixed $characterId): void
    {
        if (!is_int($characterId) || $characterId < 1 || $characterId > self::CHARACTER_ID_MAX) {
            throw new InvalidArgumentException('The character ID must be a positive integer.');
        }
    }

    /**
     * Refuses an expected revision that is not a positive integer; every stored task has revision 1 or more.
     *
     * @throws InvalidArgumentException When it is not one.
     */
    private static function checkRevision(mixed $expectedRevision): void
    {
        if (!is_int($expectedRevision) || $expectedRevision < 1) {
            throw new InvalidArgumentException('The expected task revision must be a positive integer.');
        }
    }

    /**
     * Checks a definition exactly as given, without conversion, and returns its kind with its text or location ID.
     *
     * A reminder is {"format_version": 1, "kind": "reminder", "text": "..."}:
     * valid UTF-8, 1 to TEXT_MAX_LENGTH characters, not only white space, and
     * no control characters except tab and line feed. It is stored byte for
     * byte. A destination is {"format_version": 1, "kind": "destination",
     * "destination": {"location_id": "<decimal text>"}}. Unknown or missing
     * keys are refused.
     *
     * @return array{kind: string, text: ?string, location_id: ?int}
     * @throws InvalidArgumentException When the definition is invalid.
     */
    private static function checkDefinition(mixed $definition): array
    {
        if (!is_array($definition) || ($definition['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new InvalidArgumentException('The task must be an object with format_version 1.');
        }
        $kind = $definition['kind'] ?? null;
        $keys = array_keys($definition);
        sort($keys);
        if ($kind === self::KIND_REMINDER && $keys === ['format_version', 'kind', 'text']) {
            $text = $definition['text'];
            if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
                throw new InvalidArgumentException('The reminder must be valid UTF-8 text.');
            }
            if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) === 1) {
                throw new InvalidArgumentException('The reminder must not contain control characters other than tab and line feed.');
            }
            $length = mb_strlen($text, 'UTF-8');
            if ($length < 1 || $length > self::TEXT_MAX_LENGTH || preg_match('/\A[\s\p{Z}]*\z/u', $text) === 1) {
                throw new InvalidArgumentException('The reminder must have 1 to ' . self::TEXT_MAX_LENGTH . ' characters and not only white space.');
            }

            return ['kind' => self::KIND_REMINDER, 'text' => $text, 'location_id' => null];
        }
        if ($kind === self::KIND_DESTINATION && $keys === ['destination', 'format_version', 'kind']) {
            $destination = $definition['destination'];
            if (!is_array($destination) || array_keys($destination) !== ['location_id'] || !is_string($destination['location_id'])
                || preg_match(self::LOCATION_ID_PATTERN, $destination['location_id']) !== 1
                || (strlen($destination['location_id']) === 19 && strcmp($destination['location_id'], (string) PHP_INT_MAX) > 0)) {
                throw new InvalidArgumentException('The destination must be {"location_id": "<decimal ID>"} of a game location.');
            }

            return ['kind' => self::KIND_DESTINATION, 'text' => null, 'location_id' => (int) $destination['location_id']];
        }

        throw new InvalidArgumentException('The task kind must be reminder (with text) or destination (with destination), and nothing else.');
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
