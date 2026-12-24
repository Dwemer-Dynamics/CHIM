<?php

/**
 * Serves /api/v1/edit/event-edits/{playthrough_id}: deleting records on the Events page, with Undo and the edit audit.
 *
 * - POST /edit/event-edits/{playthrough_id}/preview  {"event_ids": [id, ...]} or {"latest": 5|10|20|50|100}
 *        → what a delete would remove and what depends on it (memories, diaries, private thoughts,
 *          observations), and why an event would be kept. Writes nothing.
 * - POST /edit/event-edits/{playthrough_id}/delete   {"event_ids": [id, ...], "include_diaries": bool}
 *        → {"deleted", "kept": [{"id", "reason"}], "absent", "branch"}; branch is the undoable edit.
 * - GET  /edit/event-edits/{playthrough_id}/recent   → {"items": [...]} the playthrough's deletes, newest first,
 *          from the web and from the in-game Chat page.
 * - POST /edit/event-edits/{playthrough_id}/undo/{branch_id}  {} → {"outcome", "branch", "restored"};
 *          404 not_found, 409 restored | rewound | conflict.
 * - GET  /edit/event-edits/{playthrough_id}/audit?limit=&offset=&entity=  → {"items", "total"}
 *
 * Ids are decimal strings or JSON integers, 1 to 200 different ones. Checks run before any database
 * work: LocalAccess and SameOriginRequest with X-Chim-Request: event-edit (403), the path (404), the
 * method (405), then the query and body (400). Answers are never cached. See ContextEventRemoval for
 * the rules and EditArchiveDAO for Undo.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ContextManager\ContextEventRemoval;

require_once __DIR__ . '/../../../vendor/autoload.php';

const EVENT_EDIT_UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
const EVENT_EDIT_MAX_BODY = 8192;

/**
 * Answers one event edit request; it never throws.
 *
 * @param list<string> $key The path after /edit/event-edits.
 */
function handleEventEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method === '' || !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'event-edit')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $playthrough = $key[0] ?? '';
    $action = $key[1] ?? '';
    if (preg_match(EVENT_EDIT_UUID, $playthrough) !== 1) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $branch = null;
    if (count($key) === 2 && in_array($action, ['preview', 'delete'], true)) {
        $allowed = 'POST';
    } elseif (count($key) === 2 && in_array($action, ['recent', 'audit'], true)) {
        $allowed = 'GET';
    } elseif (count($key) === 3 && $action === 'undo' && preg_match(EVENT_EDIT_UUID, $key[2]) === 1) {
        $allowed = 'POST';
        $branch = $key[2];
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
        $query = eventEditQuery($action);
        $body = $allowed === 'POST' ? eventEditBody($action) : [];
        Database::boot();
        $remote = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null;
        switch ($action) {
            case 'preview':
                $ids = isset($body['latest'])
                    ? ContextEventRemoval::latestIds($playthrough, $body['latest'])
                    : $body['event_ids'];
                if ($ids === []) {
                    sendJsonResponse(200, ['playthrough_id' => $playthrough, 'events' => [], 'absent' => [], 'memories' => [],
                        'diaries' => [], 'private_thoughts' => 0, 'observations' => 0]);
                    return;
                }
                sendJsonResponse(200, ContextEventRemoval::preview($playthrough, $ids));
                return;
            case 'delete':
                $result = ContextEventRemoval::remove($playthrough, $body['event_ids'], $body['include_diaries'], EditArchiveDAO::CHANNEL_WEB, $remote);
                if ($result['outcome'] !== 'accepted') {
                    sendJsonResponse(404, ['error' => 'not_found']);
                    return;
                }
                unset($result['outcome']);
                if ($result['deleted'] !== []) {
                    Logger::log(Logger::INFO, 'EventEdit', 'events_deleted (' . count($result['deleted']) . ')');
                }
                sendJsonResponse(200, $result);
                return;
            case 'recent':
                sendJsonResponse(200, ['items' => EditArchiveDAO::recent($playthrough, 50)]);
                return;
            case 'audit':
                sendJsonResponse(200, EditArchiveDAO::auditPage($playthrough, $query['limit'], $query['offset'], $query['entity']));
                return;
            case 'undo':
                $result = ContextEventRemoval::undo($playthrough, (string) $branch, EditArchiveDAO::CHANNEL_WEB, $remote);
                if ($result['outcome'] === 'not_found') {
                    sendJsonResponse(404, ['error' => 'not_found']);
                    return;
                }
                if ($result['outcome'] !== 'accepted') {
                    sendJsonResponse(409, ['error' => $result['outcome']] + (isset($result['branch']) ? ['branch' => $result['branch']] : []));
                    return;
                }
                Logger::log(Logger::INFO, 'EventEdit', 'events_restored (' . array_sum($result['restored']) . ')');
                sendJsonResponse(200, $result);
                return;
        }
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EventEdit', 'event_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The events could not be read or changed. Nothing was changed.']);
    }
}

/**
 * Checks the query: only the audit page takes options.
 *
 * @return array{limit: int, offset: int, entity: ?string}
 */
function eventEditQuery(string $action): array
{
    $query = $_GET;
    if ($action !== 'audit') {
        if ($query !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }

        return ['limit' => 50, 'offset' => 0, 'entity' => null];
    }
    if (array_diff(array_keys($query), ['limit', 'offset', 'entity']) !== []) {
        throw new InvalidArgumentException('Unknown query option.');
    }
    $limit = filter_var($query['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
    $offset = filter_var($query['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
    $entity = $query['entity'] ?? null;
    if ($limit === false || $offset === false || ($entity !== null && !in_array($entity, ['event', 'memory', 'digest'], true))) {
        throw new InvalidArgumentException('Invalid audit paging.');
    }

    return ['limit' => $limit, 'offset' => $offset, 'entity' => $entity];
}

/**
 * Reads and checks the JSON body of a POST.
 *
 * @return array{event_ids?: list<int>, latest?: int, include_diaries?: bool}
 */
function eventEditBody(string $action): array
{
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($mediaType !== 'application/json') {
        throw new InvalidArgumentException('Send JSON.');
    }
    RequestBody::limit(EVENT_EDIT_MAX_BODY);
    $raw = RequestBody::read();
    if (!is_string($raw) || $raw === '' || strlen($raw) > EVENT_EDIT_MAX_BODY) {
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
    if ($action === 'undo') {
        if ($body !== []) {
            throw new InvalidArgumentException('Undo takes an empty JSON object.');
        }

        return [];
    }
    if ($action === 'preview' && array_keys($body) === ['latest']) {
        if (!is_int($body['latest']) || !in_array($body['latest'], ContextEventRemoval::LATEST_COUNTS, true)) {
            throw new InvalidArgumentException('Choose 5, 10, 20, 50 or 100 events.');
        }

        return ['latest' => $body['latest']];
    }
    $expected = $action === 'delete' ? ['event_ids', 'include_diaries'] : ['event_ids'];
    $given = array_keys($body);
    sort($given);
    if ($given !== $expected) {
        throw new InvalidArgumentException('Unexpected fields.');
    }
    if ($action === 'delete' && !is_bool($body['include_diaries'])) {
        throw new InvalidArgumentException('include_diaries is true or false.');
    }
    $ids = $body['event_ids'];
    if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > ContextEventRemoval::MAX_EVENT_IDS) {
        throw new InvalidArgumentException('Name 1 to 200 events.');
    }
    $parsed = [];
    foreach ($ids as $id) {
        $text = is_int($id) ? (string) $id : $id;
        if (!is_string($text) || preg_match('/\A[1-9][0-9]{0,18}\z/', $text) !== 1
            || (strlen($text) === 19 && strcmp($text, (string) PHP_INT_MAX) > 0)) {
            throw new InvalidArgumentException('Event ids are positive integers.');
        }
        $parsed[] = (int) $text;
    }
    if (count(array_unique($parsed)) !== count($parsed)) {
        throw new InvalidArgumentException('Each event may be named once.');
    }

    return ['event_ids' => $parsed] + ($action === 'delete' ? ['include_diaries' => $body['include_diaries']] : []);
}
