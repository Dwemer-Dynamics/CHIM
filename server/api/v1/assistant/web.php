<?php

/**
 * Serves the distro assistant web widget: /api/v1/assistant/{status,conversations,turns,audit}.
 *
 * Answered before the plugin host is built, so no plugin sees questions or answers.
 * Every method is open to any browser that reaches the server (LocalAccess);
 * every POST also needs SameOriginRequest with X-Chim-Request: assistant and a JSON body of at most
 * MAX_BODY bytes, all checked before the database opens. A turn answers 202 at once; the DwemerDistro assistant
 * (AssistantRelay, through the assistant worker) finishes it, changes included (they run without approval); the
 * widget polls. The assistant has no settings. Errors are fixed codes; bodies are never logged.
 *
 *   GET  status                               name, state (ready, read_only, limited or no_distro), reason
 *   GET  conversations | POST conversations   list | create a web conversation
 *   GET  conversations/{id}?after=N           messages after N and the open turn
 *   POST conversations/{id}/messages {text, page?}   start a turn (202 {turn_id})
 *   POST conversations/{id}/csv {token}       download a recent report from this chat
 *   POST conversations/{id}/archive
 *   POST turns/{id}/cancel
 *   GET  audit                                last changes (no prompts or answers)
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\AssistantStore;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\AssistantManager\AssistantCsv;
use Chim\Managers\AssistantManager\AssistantRelay;
use Chim\Managers\AssistantManager\AssistantRunner;
use Chim\Managers\AssistantManager\AssistantSettings;
use Chim\Managers\AssistantManager\CoreOperations;
use Chim\Managers\AssistantManager\DistroCli;

const ASSISTANT_WEB_MAX_BODY = 16384;
const ASSISTANT_UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

/**
 * Answers one web assistant request. Every outcome is sent here; this does not throw.
 */
function handleAssistantWeb(string $method, string $route): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'local_only']);
        return;
    }
    $parts = explode('/', $route);
    array_shift($parts);
    $body = [];
    if ($method === 'POST') {
        if (!SameOriginRequest::check($_SERVER, 'assistant')) {
            sendJsonResponse(403, ['error' => 'invalid_origin']);
            return;
        }
        $declared = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
        if (!ctype_digit($declared)) {
            sendJsonResponse(411, ['error' => 'length_required']);
            return;
        }
        if ((int) $declared > ASSISTANT_WEB_MAX_BODY) {
            sendJsonResponse(413, ['error' => 'too_large']);
            return;
        }
        RequestBody::limit(ASSISTANT_WEB_MAX_BODY);
        $raw = RequestBody::read();
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true, 8) : [];
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            sendJsonResponse(400, ['error' => 'invalid']);
            return;
        }
        $body = $decoded;
    } elseif ($method !== 'GET') {
        header('Allow: GET, POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    try {
        Database::boot();
        $resource = $parts[0] ?? '';
        $id = $parts[1] ?? null;
        $action = $parts[2] ?? null;
        if (count($parts) > 3 || ($id !== null && preg_match(ASSISTANT_UUID, $id) !== 1)) {
            sendJsonResponse(404, ['error' => 'not_found']);
            return;
        }
        match (true) {
            $resource === 'status' && $method === 'GET' && $id === null => assistantStatus(),
            $resource === 'conversations' && $id === null && $method === 'GET' => sendJsonResponse(200, ['conversations' => AssistantStore::conversations('web')]),
            $resource === 'conversations' && $id === null && $method === 'POST' => sendJsonResponse(201, ['conversation' => AssistantStore::startConversation('web', null)]),
            $resource === 'conversations' && $action === null && $method === 'GET' => assistantConversation($id),
            $resource === 'conversations' && $action === 'messages' && $method === 'POST' => assistantSend($id, $body),
            $resource === 'conversations' && $action === 'csv' && $method === 'POST' => assistantDownloadCsv($id, $body['token'] ?? null),
            $resource === 'conversations' && $action === 'archive' && $method === 'POST' => sendJsonResponse(200, ['archived' => AssistantStore::archive($id)]),
            $resource === 'turns' && $action === 'cancel' && $method === 'POST' => sendJsonResponse(200, ['cancelled' => AssistantRunner::cancel($id)]),
            $resource === 'audit' && $method === 'GET' && $id === null => sendJsonResponse(200, ['audit' => AssistantStore::auditRows(50)]),
            default => sendJsonResponse(404, ['error' => 'not_found']),
        };
    } catch (DomainException $exception) {
        sendJsonResponse($exception->getMessage() === 'rate_limited' ? 429 : 409, ['error' => $exception->getMessage()]);
    } catch (InvalidArgumentException $exception) {
        $code = preg_match('/^[a-z_]{3,40}$/', $exception->getMessage()) === 1 ? $exception->getMessage() : 'invalid';
        sendJsonResponse(in_array($code, ['not_found'], true) ? 404 : 400, ['error' => $code, 'message' => $code === 'invalid' ? $exception->getMessage() : null]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'AssistantApi', 'web_request_failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
    }
}

/**
 * Answers the widget status: the fixed name and whether the DwemerDistro assistant and distro tools are reachable.
 */
function assistantStatus(): void
{
    $operations = CoreOperations::available();
    $capabilities = $operations ? CoreOperations::capabilities() : null;
    // CHIM's own tools may outgrow Core's limits; Core would then refuse them and every turn fail.
    $toolsProblem = AssistantRelay::toolsProblem();
    sendJsonResponse(200, [
        'name' => AssistantSettings::DEFAULT_NAME,
        'reason' => $toolsProblem,
        'state' => match (true) {
            // The DwemerDistro assistant needs a Core that takes CHIM's tools (its capabilities list them).
            $toolsProblem !== null, !is_array($capabilities['tools'] ?? null) => 'no_distro',
            !DistroCli::available() => 'limited',
            !$operations => 'read_only',
            default => 'ready',
        },
    ]);
}

/** Send a saved snapshot. The download request never supplies or reruns SQL. */
function assistantDownloadCsv(string $id, mixed $token): void
{
    $path = AssistantCsv::download($id, $token);
    if ($path === null || ($stream = @fopen($path, 'rb')) === false) {
        sendJsonResponse(404, ['error' => 'report_unavailable']);
        return;
    }
    try {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="chim-report.csv"');
        header('Content-Length: ' . fstat($stream)['size']);
        header('X-Content-Type-Options: nosniff');
        fpassthru($stream);
    } finally {
        fclose($stream);
    }
}

/**
 * Answers a conversation's messages after ?after=N and its open turn.
 */
function assistantConversation(string $id): void
{
    $conversation = AssistantStore::conversation($id);
    if ($conversation === null || $conversation['surface'] !== 'web' && $conversation['surface'] !== 'game') {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $after = isset($_GET['after']) && is_string($_GET['after']) && ctype_digit($_GET['after']) ? (int) $_GET['after'] : 0;
    if ($after === 0) {
        AssistantCsv::sweep();
    }
    $messages = AssistantStore::messages($id, $after);
    sendJsonResponse(200, [
        'conversation' => $conversation,
        'messages' => array_map(static fn (array $m): array => [
            'id' => (int) $m['id'], 'role' => $m['role'], 'text' => $m['text'], 'turn_id' => $m['turn_id'],
            'source' => is_array($m['data'] ?? null) ? ($m['data']['source'] ?? null) : null,
            'csv' => $m['role'] === 'tool' && isset($m['data']['csv']) ? [
                'token' => $m['data']['csv']['token'],
                'seconds_left' => max(0, $m['data']['csv']['expires'] - time()),
            ] : null,
            'failed' => is_array($m['data'] ?? null) && ($m['data']['failed'] ?? false) === true,
            'created_at' => $m['created_at'],
        ], $messages),
        'open_turn' => assistantOpenTurn($id),
    ]);
}

/**
 * Returns the conversation's queued or running turn, if any.
 *
 * @return array<string, mixed>|null
 */
function assistantOpenTurn(string $conversationId): ?array
{
    $turn = AssistantStore::openTurn($conversationId);

    return $turn === null ? null : ['id' => $turn['id'], 'state' => $turn['state']];
}

/**
 * Starts a turn for the DwemerDistro assistant and answers 202.
 *
 * @param array<mixed> $body
 */
function assistantSend(string $conversationId, array $body): void
{
    $conversation = AssistantStore::conversation($conversationId);
    if ($conversation === null || $conversation['surface'] !== 'web' || $conversation['archived'] === true) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if (array_diff(array_keys($body), ['text', 'page']) !== []) {
        throw new InvalidArgumentException('invalid');
    }
    $page = $body['page'] ?? null;
    $page = is_string($page) && preg_match('/^[a-z0-9_-]{1,40}$/', $page) === 1 ? $page : null;
    if (!is_string($body['text'] ?? null)) {
        throw new InvalidArgumentException('invalid');
    }
    $turnId = AssistantRunner::accept($conversationId, 'web', $body['text'], 'web');
    // The DwemerDistro assistant answers; the assistant worker submits the turn and stores the answer.
    AssistantRelay::queue($turnId, AssistantRunner::cleanText($body['text']), ['surface' => 'web', 'page' => $page]);
    sendJsonResponse(202, ['turn_id' => $turnId]);
}

handleAssistantWeb($method, $route);
