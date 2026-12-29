<?php

/**
 * Persistent NPC commitments from dialogue: create_task records a promise, resolve_task closes one of the NPC's own.
 *
 * Both are offered only on the resolver path, on the player's ordinary direct line to a registered placed NPC that
 * sends integer npc_tasks: 1 beside dialogue_actions: 1 and action_receipts: 1. The flag binds through the
 * create_task definition (BINDING_LINE); resolve_task reuses that origin. The task is the existing
 * core_npc_task reminder (see core/entities/NPC_TASKS.md); this class adds no table.
 *
 * - create_task: the closed choice picks the bare action. The commitment text is the first call's action_item,
 *   checked here (1 to TEXT_MAX_LENGTH characters of plain text) and stored as a reminder, never executed. It is
 *   offered only while one more task fits under the limits.
 * - resolve_task: the closed choice offers one option per open reminder of this NPC and outcome (done or
 *   dropped). The model never writes a task ID. Other NPCs' tasks, destinations and withdrawn or completed
 *   tasks are never listed.
 *
 * Nothing is written when the reply is chosen. The published dialogue.action carries the task and always asks for
 * a receipt. The game confirms with applied / task_confirmed only while that line is still its current direct line
 * (the noteDirectLine pattern), and only then does commit() write: assign, complete or cancel. A cancelled reply is
 * never fetched and a superseded line reports cancelled, so a cancel never creates or resolves a task. Profile
 * locking does not apply: tasks are their own rows and NpcTaskDAO does not read the profile lock.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\SoftFailure;
use Throwable;

final class NpcTaskAction
{
    /** Records one commitment the NPC just made. */
    public const CREATE = 'create_task';

    /** Closes one of the NPC's own open reminders. */
    public const RESOLVE = 'resolve_task';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'npc_tasks';

    /** Longest commitment text a dialogue may create, in characters. Authors may still write up to 500. */
    public const TEXT_MAX_LENGTH = 200;

    /** The two ways resolve_task closes a reminder. */
    public const OUTCOMES = ['done', 'dropped'];

    /** The only receipt that writes the task. */
    public const REASON_CONFIRMED = 'task_confirmed';

    /** Key of the open reminders on the resolve_task row the resolver reads. Never shown to the dialogue model. */
    public const OFFER_KEY = 'task_offer';

    /** Instruction for the first call's action_item while create_task is offered. */
    public const TWO_STEP_ACTION_ITEM = 'create_task: one sentence of at most ' . self::TEXT_MAX_LENGTH
        . ' characters saying what you will do and when, such as "Meet the player at the Bannered Mare tonight".';

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private const CREATE_ROW = [
        'name' => self::CREATE,
        'summary' => 'Remember a promise or plan you just agreed to carry out later.',
        'description' => 'Remember one commitment you just agreed to carry out later, such as meeting the player somewhere tonight '
            . 'or bringing something back. It becomes one of your own task reminders. Use it only for a real promise you just made, '
            . 'never for something you do right now. Write the commitment itself as action_item.',
    ];

    private const RESOLVE_ROW = [
        'name' => self::RESOLVE,
        'summary' => 'Mark one of your own task reminders as done or dropped.',
        'description' => 'Close one of your own open task reminders: done when it has been carried out, dropped when you give it up. '
            . 'Only your own listed reminders can be closed.',
    ];

    /**
     * Returns the rows this turn offers.
     *
     * @return list<array<string, mixed>>
     */
    public static function actions(bool $create, bool $resolve): array
    {
        $rows = [];
        if ($create) {
            $rows[] = self::CREATE_ROW;
        }
        if ($resolve) {
            $rows[] = self::RESOLVE_ROW;
        }

        return $rows;
    }

    /**
     * Both rows, for the registry and the catalog.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [self::CREATE_ROW, self::RESOLVE_ROW];
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Reads the NPC's open reminders and the room left, while this playthrough is the active one, its load is
     * $sessionId and $stillCurrent() holds. Any failure reads nothing, so the turn offers neither action.
     *
     * @param callable(): bool $stillCurrent
     * @return array{open: list<array{task_id: string, revision: int, text: string}>, room: bool}
     */
    public static function read(string $playthroughId, mixed $sessionId, int $characterId, callable $stillCurrent): array
    {
        $none = ['open' => [], 'room' => false];
        if (!is_string($sessionId) || $sessionId === '') {
            return $none;
        }
        try {
            $outcome = Playthrough::withActivePlaythrough($playthroughId, static fn (): array =>
                Playthrough::companionCommentSessionMatches($playthroughId, $sessionId) && $stillCurrent() === true
                    ? NpcTaskDAO::forDialogueActions($playthroughId, $characterId)
                    : ['open' => [], 'room' => false]);
        } catch (Throwable $exception) {
            SoftFailure::log('NpcTaskAction', 'Reading NPC tasks for dialogue actions', $exception);

            return $none;
        }
        $result = $outcome['result'] ?? null;

        return is_array($result) && is_array($result['open'] ?? null) && is_bool($result['room'] ?? null) ? $result : $none;
    }

    /**
     * Puts the open reminders on the resolve_task row, after every plugin hook, for the closed choice only.
     *
     * A resolve_task row with no open reminder is removed, so it cannot be chosen.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{task_id: string, revision: int, text: string}> $open
     * @return list<array<string, mixed>>
     */
    public static function withOffer(array $rows, array $open): array
    {
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['name'] ?? null) !== self::RESOLVE) {
                continue;
            }
            if ($open === []) {
                unset($rows[$index]);
                continue;
            }
            $texts = json_encode(array_column($open, 'text'), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
            $row['description'] = rtrim((string) ($row['description'] ?? '')) . ' Your open reminders: ' . $texts . '.';
            $row['arguments'] = [
                'target' => 'One of these exact reminders: ' . $texts . '.',
                'item' => 'done or dropped.',
            ];
            $row[self::OFFER_KEY] = $open;
            $rows[$index] = $row;
        }

        return array_values($rows);
    }

    /**
     * Resolver answers for resolve_task: one per open reminder and outcome. The target is the task ID.
     *
     * @param array<string, mixed> $action
     * @return list<array{action: string, target: string, item: string, amount: int}>
     */
    public static function answers(array $action): array
    {
        $answers = [];
        foreach (self::offerOf($action) as $task) {
            foreach (self::OUTCOMES as $outcome) {
                $answers[] = ['action' => self::RESOLVE, 'target' => $task['task_id'], 'item' => $outcome, 'amount' => 0];
            }
        }

        return $answers;
    }

    /**
     * Reply fields for one resolver answer, or ['action' => ''] when it does not fit.
     *
     * create_task takes no argument here: its text comes from the first call and is checked by createResult().
     * resolve_task takes one offered task ID (or its exact text) and one outcome.
     *
     * @param array<string, mixed> $action
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    public static function fieldsFor(string $name, array $action, array $answer): array
    {
        $target = is_string($answer['target'] ?? null) ? trim($answer['target']) : '';
        $item = is_string($answer['item'] ?? null) ? strtolower(trim($answer['item'])) : '';
        $rawAmount = $answer['amount'] ?? 0;
        if ($rawAmount !== 0 && $rawAmount !== 0.0 && $rawAmount !== null && $rawAmount !== '') {
            return ['action' => ''];
        }
        if ($name === self::CREATE) {
            return $target === '' && $item === '' ? ['action' => self::CREATE] : ['action' => ''];
        }
        if ($name !== self::RESOLVE || !in_array($item, self::OUTCOMES, true)) {
            return ['action' => ''];
        }
        $task = self::match($target, self::offerOf($action));

        return $task === null ? ['action' => ''] : ['action' => self::RESOLVE, 'action_target' => $task['task_id'], 'action_item' => $item];
    }

    /**
     * The option line text for one resolve_task answer: the reminder and the outcome.
     *
     * @param array<string, mixed> $action
     */
    public static function describe(array $action, string $taskId, string $outcome): string
    {
        foreach (self::offerOf($action) as $task) {
            if ($task['task_id'] === $taskId) {
                return 'reminder "' . $task['text'] . '"; outcome ' . $outcome;
            }
        }

        return '';
    }

    /**
     * Checks a commitment text: trimmed, inner white space collapsed, 1 to TEXT_MAX_LENGTH characters of valid
     * UTF-8 with no control or format characters and no angle brackets. Null when it is not usable.
     *
     * A leading "create_task:" is removed first: models copy that label from the action_item rule.
     */
    public static function cleanText(mixed $text): ?string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $clean = trim(preg_replace('/\A' . self::CREATE . '\s*:/i', '', $clean) ?? '');
        $length = mb_strlen($clean, 'UTF-8');
        if ($length < 3 || $length > self::TEXT_MAX_LENGTH || preg_match('/[\p{C}<>]/u', $clean) !== 0
            || in_array(strtolower($clean), [self::CREATE, self::RESOLVE, 'none', 'talk'], true)) {
            return null;
        }

        return $clean;
    }

    /**
     * The dialogue.action object for a new commitment, under a fresh task ID, or null when the text is not usable.
     *
     * @return array{create_task: array{task_id: string, text: string}}|null
     */
    public static function createResult(mixed $text): ?array
    {
        $clean = self::cleanText($text);
        if ($clean === null) {
            return null;
        }

        return [self::CREATE => ['task_id' => self::newTaskId(), 'text' => $clean]];
    }

    /**
     * The dialogue.action object for closing one offered reminder, or null when the reply does not name one.
     *
     * @param array<string, mixed> $reply
     * @param list<array{task_id: string, revision: int, text: string}> $open
     * @return array{resolve_task: array{task_id: string, revision: int, outcome: string, text: string}}|null
     */
    public static function resolveResult(array $reply, array $open): ?array
    {
        $outcome = is_string($reply['action_item'] ?? null) ? strtolower(trim($reply['action_item'])) : '';
        $taskId = is_string($reply['action_target'] ?? null) ? trim($reply['action_target']) : '';
        if (!in_array($outcome, self::OUTCOMES, true) || preg_match(self::UUID_PATTERN, $taskId) !== 1) {
            return null;
        }
        foreach ($open as $task) {
            if ($task['task_id'] === $taskId) {
                return [self::RESOLVE => ['task_id' => $taskId, 'revision' => $task['revision'], 'outcome' => $outcome,
                    'text' => self::displayText($task['text'])]];
            }
        }

        return null;
    }

    /**
     * Receipt shape for ActionDefinitions: one complete create_task or resolve_task result.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        return self::published($action, $fields);
    }

    /**
     * True when $fields is exactly one well-formed create_task or resolve_task result for $action.
     *
     * @param array<string, mixed> $fields
     */
    public static function published(string $action, array $fields): bool
    {
        if (count($fields) !== 1) {
            return false;
        }
        // Stored JSON objects can return with their fields in a different order.
        $value = $fields[$action] ?? null;
        if ($action === self::CREATE) {
            return is_array($value) && count($value) === 2 && isset($value['task_id'], $value['text'])
                && is_string($value['task_id']) && preg_match(self::UUID_PATTERN, $value['task_id']) === 1
                && self::cleanText($value['text']) === $value['text'];
        }
        if ($action === self::RESOLVE) {
            return is_array($value) && count($value) === 4
                && isset($value['task_id'], $value['revision'], $value['outcome'], $value['text'])
                && is_string($value['task_id']) && preg_match(self::UUID_PATTERN, $value['task_id']) === 1
                && is_int($value['revision']) && $value['revision'] >= 1
                && in_array($value['outcome'], self::OUTCOMES, true)
                && is_string($value['text']) && $value['text'] !== '';
        }

        return false;
    }

    /**
     * What commit() needs from a stored receipt and its locked message, or null when this receipt writes nothing.
     *
     * Only applied / task_confirmed for a create_task or resolve_task message whose result is still well formed.
     *
     * @param array<string, mixed>|null $payload The stored dialogue.action payload.
     * @param array{action: string, outcome: string, reason: ?string, playthrough_id: string, character_id: int} $receipt
     * @return array{action: string, playthrough_id: string, character_id: int, task: array<string, mixed>}|null
     */
    public static function pendingCommit(?array $payload, array $receipt): ?array
    {
        $action = $receipt['action'];
        if (!in_array($action, [self::CREATE, self::RESOLVE], true) || $receipt['outcome'] !== 'applied'
            || $receipt['reason'] !== self::REASON_CONFIRMED || !is_array($payload['result'] ?? null)) {
            return null;
        }
        $result = $payload['result'];
        $task = $result[$action] ?? null;
        if (!is_array($task) || !self::published($action, [$action => $task])) {
            return null;
        }

        return ['action' => $action, 'playthrough_id' => $receipt['playthrough_id'], 'character_id' => $receipt['character_id'], 'task' => $task];
    }

    /**
     * Writes the confirmed task: assign a reminder, complete it on the current timeline, or withdraw it.
     *
     * Runs after the receipt transaction, never inside it. Every NpcTaskDAO call is idempotent for the same
     * values, so a repeated receipt writes nothing new. A refusal (limit reached, stale revision, load since)
     * is logged without the text and leaves the task as it was. The result is the DAO outcome, or null.
     *
     * @param array{action: string, playthrough_id: string, character_id: int, task: array<string, mixed>} $commit
     * @return array<string, mixed>|null
     */
    public static function commit(array $commit): ?array
    {
        $task = $commit['task'];
        $playthroughId = $commit['playthrough_id'];
        $characterId = $commit['character_id'];
        try {
            if ($commit['action'] === self::CREATE) {
                $result = NpcTaskDAO::assign($playthroughId, $task['task_id'], $characterId, [
                    'format_version' => NpcTaskDAO::FORMAT_VERSION,
                    'kind' => NpcTaskDAO::KIND_REMINDER,
                    'text' => $task['text'],
                ]);
            } elseif ($task['outcome'] === 'done') {
                $listed = NpcTaskDAO::listFor($playthroughId, $characterId);
                $witness = is_array($listed) ? ($listed['witness'] ?? null) : null;
                $result = is_array($witness)
                    ? NpcTaskDAO::complete($playthroughId, $task['task_id'], $characterId, $task['revision'], $witness)
                    : ['outcome' => NpcTaskDAO::REJECTED, 'reason' => 'inactive_playthrough'];
            } else {
                $result = NpcTaskDAO::cancel($playthroughId, $task['task_id'], $characterId, $task['revision']);
            }
        } catch (Throwable $exception) {
            SoftFailure::log('NpcTaskAction', 'Writing a confirmed NPC task', $exception);

            return null;
        }
        Logger::log(Logger::INFO, 'NpcTaskAction', sprintf(
            'Confirmed %s for character %d task %s: %s%s',
            $commit['action'],
            $characterId,
            $task['task_id'],
            (string) ($result['outcome'] ?? 'unknown'),
            isset($result['reason']) ? ' (' . (string) $result['reason'] . ')' : ''
        ));

        return $result;
    }

    /**
     * The reminder trimmed to the display length the game notification shows.
     */
    private static function displayText(string $text): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_strlen($clean, 'UTF-8') > self::TEXT_MAX_LENGTH
            ? rtrim(mb_substr($clean, 0, self::TEXT_MAX_LENGTH - 1, 'UTF-8')) . '…'
            : $clean;
    }

    /**
     * The open reminders stored on a resolve_task row, typed again.
     *
     * @param array<string, mixed> $action
     * @return list<array{task_id: string, revision: int, text: string}>
     */
    private static function offerOf(array $action): array
    {
        $offer = $action[self::OFFER_KEY] ?? null;
        if (!is_array($offer) || !array_is_list($offer) || count($offer) > NpcTaskDAO::MAX_ASSIGNED_PER_CHARACTER) {
            return [];
        }
        $tasks = [];
        foreach ($offer as $row) {
            if (is_array($row) && is_string($row['task_id'] ?? null) && preg_match(self::UUID_PATTERN, $row['task_id']) === 1
                && is_int($row['revision'] ?? null) && is_string($row['text'] ?? null)) {
                $tasks[] = ['task_id' => $row['task_id'], 'revision' => $row['revision'], 'text' => $row['text']];
            }
        }

        return $tasks;
    }

    /**
     * The one offered reminder the text names: its exact task ID, or its exact text when only one has it.
     *
     * @param list<array{task_id: string, revision: int, text: string}> $tasks
     * @return array{task_id: string, revision: int, text: string}|null
     */
    private static function match(string $text, array $tasks): ?array
    {
        if ($text === '') {
            return null;
        }
        $lower = strtolower($text);
        foreach ($tasks as $task) {
            if ($task['task_id'] === $lower) {
                return $task;
            }
        }
        $hits = array_values(array_filter($tasks, static fn (array $task): bool => $task['text'] === $text));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * A random lowercase version-4 UUID for a new task.
     */
    private static function newTaskId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
