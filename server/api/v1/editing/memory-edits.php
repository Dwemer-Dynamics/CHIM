<?php

/**
 * Serves /api/v1/edit/memory-edits/{playthrough_id}: editing, forgetting and restoring memories, with Undo (MemoryEditor).
 *
 * - PATCH /memories/{memory_id}  {"expected_revision", "text"?, "tags"?, "emotion"?, "importance"?, "memory_type"?}
 *         → {"memory", "audit_id"}; 409 conflict (changed meanwhile) with the current memory.
 * - POST  /forget                {"memory_ids": [...]}   → {"changed", "absent", "audit_id"}
 * - POST  /restore               {"memory_ids": [...]}   → the same
 * - POST  /clear-npc/preview     {"character_id"}        → {"name", "private", "shared"}
 * - POST  /clear-npc             {"character_id", "confirm_name"} → {"forgotten", "unlisted", "audit_id"}; 409 confirm_mismatch
 * - POST  /forget-all/preview    {}                      → {"active"}
 * - POST  /forget-all            {"confirm": "forget all"} → {"changed", "audit_id"}; 409 confirm_mismatch
 * - POST  /undo/{audit_id}       {}                      → {"changed", "audit_id"}; 409 conflict | undone
 * - GET   /history?limit=&offset= → {"items", "total"} memory changes, newest first
 * - GET   /sync                   → {"active", "supervisor", "workers": [{"name", "label", "pending"}]}
 * - POST  /sync                   {} → {"signalled"}: wakes the memory workers now (MemorySync); 409 not_active
 * - POST  /digests/{character_id}/rebuild {"expected_gamets"} → {"removed", "audit_id"}: removes every digest of that
 *         NPC and wakes the middle-term worker; 409 not_active or a moved latest digest
 *
 * Ids are decimal strings or JSON integers, 1 to 200 different ones. Checks run before any database work:
 * LocalAccess and SameOriginRequest with X-Chim-Request: memory-edit (403), the path (404), the method
 * (405), then the query and body (400). Answers are never cached.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\MemoryManager\MemoryEditor;
use Chim\Managers\MemoryManager\MemorySync;

require_once __DIR__ . '/../../../vendor/autoload.php';

const MEMORY_EDIT_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
const MEMORY_EDIT_ID = '/\A[1-9][0-9]{0,18}\z/';
const MEMORY_EDIT_MAX_BODY = 32768;

/**
 * Answers one memory edit request; it never throws.
 *
 * @param list<string> $key The path after /edit/memory-edits.
 */
function handleMemoryEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method === '' || !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'memory-edit')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $playthrough = array_shift($key) ?? '';
    $path = implode('/', $key);
    if (preg_match(MEMORY_EDIT_UUID, $playthrough) !== 1) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $target = null;
    if (count($key) === 2 && $key[0] === 'memories' && memoryEditId($key[1]) !== null) {
        [$action, $allowed, $target] = ['edit', 'PATCH', memoryEditId($key[1])];
    } elseif (count($key) === 2 && $key[0] === 'undo' && memoryEditId($key[1]) !== null) {
        [$action, $allowed, $target] = ['undo', 'POST', memoryEditId($key[1])];
    } elseif (in_array($path, ['forget', 'restore', 'clear-npc/preview', 'clear-npc', 'forget-all/preview', 'forget-all'], true)) {
        [$action, $allowed] = [$path, 'POST'];
    } elseif ($path === 'history') {
        [$action, $allowed] = ['history', 'GET'];
    } elseif ($path === 'sync') {
        $action = $method === 'POST' ? 'sync' : 'sync-status';
        $allowed = in_array($method, ['GET', 'POST'], true) ? $method : 'GET, POST';
    } elseif (count($key) === 3 && $key[0] === 'digests' && $key[2] === 'rebuild' && memoryEditId($key[1]) !== null && (int) $key[1] <= 2147483647) {
        [$action, $allowed, $target] = ['rebuild', 'POST', memoryEditId($key[1])];
    } else {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if ($method !== $allowed) {
        header('Allow: ' . $allowed);
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }

    try {
        $page = memoryEditQuery($action);
        $body = $allowed === 'GET' ? [] : memoryEditBody();
        Database::boot();
        $remote = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null;
        $web = EditArchiveDAO::CHANNEL_WEB;
        $result = match ($action) {
            'edit' => MemoryEditor::edit($playthrough, (int) $target, memoryEditRevision($body), memoryEditOnly($body, ['text', 'tags', 'emotion', 'importance', 'memory_type'], ['expected_revision']), $web, $remote),
            'forget' => MemoryEditor::forget($playthrough, memoryEditIds($body), $web, $remote),
            'restore' => MemoryEditor::restore($playthrough, memoryEditIds($body), $web, $remote),
            'clear-npc/preview' => MemoryEditor::clearNpcPreview($playthrough, memoryEditCharacter($body, ['character_id'])),
            'clear-npc' => MemoryEditor::clearNpc($playthrough, memoryEditCharacter($body, ['character_id', 'confirm_name']), memoryEditText($body, 'confirm_name'), $web, $remote),
            'forget-all/preview' => memoryEditEmpty($body) ?? ['outcome' => 'accepted', 'active' => MemoryEditor::countActive($playthrough)],
            'forget-all' => MemoryEditor::forgetAll($playthrough, memoryEditText(memoryEditOnly($body, ['confirm'], []), 'confirm'), $web, $remote),
            'undo' => memoryEditEmpty($body) ?? MemoryEditor::undo($playthrough, (int) $target, $web, $remote),
            'history' => ['outcome' => 'accepted'] + EditArchiveDAO::auditPage($playthrough, $page['limit'], $page['offset'], 'memory'),
            'sync-status' => ['outcome' => 'accepted'] + (new MemorySync())->status($playthrough),
            'sync' => memoryEditEmpty($body) ?? memoryEditSync($playthrough),
            'rebuild' => (new MemorySync())->rebuildDigests($playthrough, (int) $target, memoryEditGamets($body), $web, $remote),
        };
        $outcome = $result['outcome'];
        unset($result['outcome']);
        if ($outcome === 'not_found') {
            sendJsonResponse(404, ['error' => 'not_found']);
            return;
        }
        if (in_array($outcome, ['conflict', 'confirm_mismatch', 'undone', 'not_active'], true)) {
            sendJsonResponse(409, ['error' => $outcome] + $result);
            return;
        }
        if (!in_array($action, ['history', 'clear-npc/preview', 'forget-all/preview', 'sync-status', 'sync'], true) && $outcome === 'accepted') {
            Logger::log(Logger::INFO, 'MemoryEdit', 'memory_' . str_replace(['/', '-'], '_', $action));
        }
        sendJsonResponse(200, $result);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (EditError $exception) {
        sendJsonResponse($exception->getStatus(), ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'MemoryEdit', 'memory_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The memories could not be read or changed. Nothing was changed.']);
    }
}

/** Returns a positive id from a path segment, or null. */
function memoryEditId(string $segment): ?int
{
    if (preg_match(MEMORY_EDIT_ID, $segment) !== 1 || (strlen($segment) === 19 && strcmp($segment, (string) PHP_INT_MAX) > 0)) {
        return null;
    }

    return (int) $segment;
}

/**
 * Checks the query: only history pages.
 *
 * @return array{limit: int, offset: int}
 */
function memoryEditQuery(string $action): array
{
    $query = $_GET;
    if ($action !== 'history') {
        if ($query !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }

        return ['limit' => 50, 'offset' => 0];
    }
    if (array_diff(array_keys($query), ['limit', 'offset']) !== []) {
        throw new InvalidArgumentException('Unknown query option.');
    }
    $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
    $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
    if ($limit === false || $offset === false) {
        throw new InvalidArgumentException('Invalid history paging.');
    }

    return ['limit' => $limit, 'offset' => $offset];
}

/**
 * Reads the JSON object body.
 *
 * @return array<string, mixed>
 */
function memoryEditBody(): array
{
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($mediaType !== 'application/json') {
        throw new InvalidArgumentException('Send JSON.');
    }
    RequestBody::limit(MEMORY_EDIT_MAX_BODY);
    $raw = RequestBody::read();
    if (!is_string($raw) || $raw === '' || strlen($raw) > MEMORY_EDIT_MAX_BODY) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    try {
        $body = json_decode($raw, true, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } catch (JsonException) {
        throw new InvalidArgumentException('The request body is not valid JSON.');
    }
    if (!is_array($body) || ($body !== [] && array_is_list($body))) {
        throw new InvalidArgumentException('The request body must be a JSON object.');
    }

    return $body;
}

/**
 * Keeps only the allowed fields; refuses anything else, and requires $required.
 *
 * @param array<string, mixed> $body
 * @param list<string> $optional
 * @param list<string> $required
 * @return array<string, mixed>
 */
function memoryEditOnly(array $body, array $optional, array $required): array
{
    foreach ($required as $field) {
        if (!array_key_exists($field, $body)) {
            throw new InvalidArgumentException("{$field} is required.");
        }
    }
    if (array_diff(array_keys($body), [...$optional, ...$required]) !== []) {
        throw new InvalidArgumentException('Unexpected fields.');
    }

    return array_diff_key($body, array_flip($required));
}

/**
 * Reads expected_revision.
 *
 * @param array<string, mixed> $body
 */
function memoryEditRevision(array $body): int
{
    $revision = $body['expected_revision'] ?? null;
    if (!is_int($revision) || $revision < 0) {
        throw new InvalidArgumentException('expected_revision is the revision the page read.');
    }

    return $revision;
}

/**
 * Reads memory_ids, the only field.
 *
 * @param array<string, mixed> $body
 * @return list<int>
 */
function memoryEditIds(array $body): array
{
    memoryEditOnly($body, [], ['memory_ids']);
    $ids = $body['memory_ids'];
    if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > MemoryEditor::MAX_IDS) {
        throw new InvalidArgumentException('Name 1 to 200 memories.');
    }
    $parsed = [];
    foreach ($ids as $id) {
        $text = is_int($id) ? (string) $id : $id;
        $value = is_string($text) ? memoryEditId($text) : null;
        if ($value === null) {
            throw new InvalidArgumentException('Memory ids are positive integers.');
        }
        $parsed[] = $value;
    }
    if (count(array_unique($parsed)) !== count($parsed)) {
        throw new InvalidArgumentException('Each memory may be named once.');
    }

    return $parsed;
}

/**
 * Reads character_id with exactly the given fields.
 *
 * @param array<string, mixed> $body
 * @param list<string> $fields
 */
function memoryEditCharacter(array $body, array $fields): int
{
    memoryEditOnly($body, [], $fields);
    $id = $body['character_id'];
    if (!is_int($id) || $id < 1 || $id > 2147483647) {
        throw new InvalidArgumentException('character_id is a positive integer.');
    }

    return $id;
}

/**
 * Reads a bounded text field.
 *
 * @param array<string, mixed> $body
 */
function memoryEditText(array $body, string $field): string
{
    $value = $body[$field] ?? null;
    if (!is_string($value) || mb_strlen($value) > 200) {
        throw new InvalidArgumentException("{$field} must be text.");
    }

    return $value;
}

/**
 * Refuses a body that is not the empty object; returns null when it is.
 *
 * @param array<string, mixed> $body
 */
function memoryEditEmpty(array $body): ?array
{
    if ($body !== []) {
        throw new InvalidArgumentException('This route takes an empty JSON object.');
    }

    return null;
}

/**
 * Wakes the memory chain, or answers not_active.
 *
 * @return array<string, mixed>
 */
function memoryEditSync(string $playthrough): array
{
    $signalled = (new MemorySync())->syncNow($playthrough);

    return $signalled === null ? ['outcome' => 'not_active'] : ['outcome' => 'accepted', 'signalled' => $signalled];
}

/**
 * Reads expected_gamets, the latest digest key the page showed, as decimal text.
 *
 * @param array<string, mixed> $body
 */
function memoryEditGamets(array $body): string
{
    memoryEditOnly($body, [], ['expected_gamets']);
    $gamets = $body['expected_gamets'];
    if (!is_string($gamets) || preg_match('/\A(0|[1-9][0-9]{0,18})\z/', $gamets) !== 1) {
        throw new InvalidArgumentException('expected_gamets is the latest digest key as decimal text.');
    }

    return $gamets;
}
