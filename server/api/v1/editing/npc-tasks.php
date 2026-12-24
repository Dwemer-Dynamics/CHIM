<?php

/**
 * Serves the local editing of NPC persistent tasks without exposing them to plugin hooks.
 *
 * - GET  /edit/npc-tasks?playthrough_id=<uuid>[&character_id=<id>]  lists the assigned tasks with the witness a completion needs.
 * - POST /edit/npc-tasks/assign    creates a task under the task_id the client chose.
 * - POST /edit/npc-tasks/edit      replaces a task's definition at its expected revision.
 * - POST /edit/npc-tasks/cancel    withdraws a task at its expected revision; kept across loads.
 * - POST /edit/npc-tasks/complete  marks a task complete on the current timeline; rewound by loading an older save.
 *
 * The rules are in core/entities/NPC_TASKS.md. Only local callers are served,
 * and writes need the same-origin marker "npc-tasks". Nothing here runs a
 * task or tells the game or a prompt about it.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;

/** Answers one task operation after the access, path, method, origin and body checks, in that order. */
function handleNpcTaskEdit(string $method, string $operation): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    $fields = [
        'assign' => ['playthrough_id', 'task_id', 'character_id', 'task'],
        'edit' => ['playthrough_id', 'task_id', 'character_id', 'task', 'expected_revision'],
        'cancel' => ['playthrough_id', 'task_id', 'character_id', 'expected_revision'],
        'complete' => ['playthrough_id', 'task_id', 'character_id', 'expected_revision', 'witness'],
    ];
    if ($operation !== '' && !isset($fields[$operation])) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $allowed = $operation === '' ? 'GET' : 'POST';
    if ($method !== $allowed) {
        header('Allow: ' . $allowed);
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if ($method === 'POST' && !SameOriginRequest::check($_SERVER, 'npc-tasks')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }

    try {
        if ($method === 'GET') {
            listNpcTasks();
            return;
        }
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route does not accept query parameters.');
        }
        if (strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) !== 'application/json') {
            sendJsonResponse(415, ['error' => 'NPC task changes require JSON.']);
            return;
        }
        // A reminder of 500 characters is at most 2000 bytes of UTF-8, or 3000 as JSON escapes.
        $limit = 4096;
        RequestBody::limit($limit);
        $raw = RequestBody::read();
        if ($raw === false || strlen($raw) > $limit) {
            sendJsonResponse(413, ['error' => 'The task request is too large.']);
            return;
        }
        $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($body) || array_is_list($body)) {
            throw new InvalidArgumentException('The task request must be a JSON object.');
        }
        $keys = array_keys($body);
        sort($keys);
        $expected = $fields[$operation];
        sort($expected);
        if ($keys !== $expected) {
            throw new InvalidArgumentException('The task request must have exactly: ' . implode(', ', $fields[$operation]) . '.');
        }

        Database::boot();
        $result = match ($operation) {
            'assign' => NpcTaskDAO::assign($body['playthrough_id'], $body['task_id'], $body['character_id'], $body['task']),
            'edit' => NpcTaskDAO::edit($body['playthrough_id'], $body['task_id'], $body['character_id'], $body['task'], $body['expected_revision']),
            'cancel' => NpcTaskDAO::cancel($body['playthrough_id'], $body['task_id'], $body['character_id'], $body['expected_revision']),
            'complete' => NpcTaskDAO::complete($body['playthrough_id'], $body['task_id'], $body['character_id'], $body['expected_revision'], $body['witness']),
        };
        if ($result['outcome'] !== NpcTaskDAO::ACCEPTED) {
            $status = match ($result['reason']) {
                'not_found' => 404,
                'unknown_character', 'unresolved_destination', 'unsupported_destination' => 422,
                default => 409,
            };
            // A stale or refused change comes back with the task as it is now, so the client can show it.
            sendJsonResponse($status, ['error' => $result['reason']]
                + (isset($result['retryable']) ? ['retryable' => true] : [])
                + (isset($result['task']) ? ['task' => $result['task']] : []));
            return;
        }
        sendJsonResponse($operation === 'assign' && $result['changed'] ? 201 : 200, ['changed' => $result['changed'], 'task' => $result['task']]);
    } catch (JsonException) {
        sendJsonResponse(400, ['error' => 'The task request must be valid JSON.']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        // The outcome is unknown; the message is not logged because it can hold the author's text.
        Logger::log(Logger::ERROR, 'NpcTasks', 'npc_task_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The NPC task request could not complete.']);
    }
}

/**
 * Answers the assigned tasks of one playthrough, optionally of one NPC, with the witness a completion must send back.
 *
 * @throws InvalidArgumentException When the query is invalid.
 */
function listNpcTasks(): void
{
    $keys = array_keys($_GET);
    if (array_diff($keys, ['playthrough_id', 'character_id']) !== [] || !in_array('playthrough_id', $keys, true)) {
        throw new InvalidArgumentException('Use playthrough_id and, optionally, character_id.');
    }
    $characterId = null;
    if (array_key_exists('character_id', $_GET)) {
        $text = $_GET['character_id'];
        if (!is_string($text) || preg_match('/\A[1-9][0-9]{0,9}\z/', $text) !== 1 || (int) $text > 2147483647) {
            throw new InvalidArgumentException('The character ID must be a positive integer.');
        }
        $characterId = (int) $text;
    }

    Database::boot();
    $list = NpcTaskDAO::listFor($_GET['playthrough_id'], $characterId);
    if ($list === null) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    sendJsonResponse(200, $list + ['limits' => [
        'per_character' => NpcTaskDAO::MAX_ASSIGNED_PER_CHARACTER,
        'per_playthrough' => NpcTaskDAO::MAX_ASSIGNED_PER_PLAYTHROUGH,
    ]]);
}
