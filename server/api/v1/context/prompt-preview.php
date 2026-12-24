<?php

/**
 * Answers POST /api/v1/context/prompt-preview for the Context settings page.
 *
 *   {"character_id": int|null, "settings": {key: {"present": bool, "value"?: any}}}
 *
 *   200  {"state": "ready", "candidates", "character_id", "name", "sections", "total_tokens", "stable_tokens",
 *         "history_mode", "last_reply"}
 *   200  {"state": "no_npc", "candidates"}
 *   400  {"error": "bad_request"}
 *   403  {"error": "invalid_origin"}
 *   405  {"error": "method_not_allowed"}   with Allow: POST
 *   503  {"error": "unavailable"}
 *
 * settings are the page's unsaved Global drafts; they apply to this render only and nothing is stored (PromptPreview).
 * The body is JSON from a page of this server (SameOriginRequest, X-Chim-Request: prompt-preview); any browser that
 * reaches the server may use it. Answered from api/index.php before the plugin host is built. Run as its own script,
 * it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ContextManager\PromptPreview;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one prompt preview request. It never throws.
 */
function handleContextPromptPreview(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'prompt-preview')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    try {
        RequestBody::limit(PromptPreview::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if (!is_string($body)) {
            throw new InvalidArgumentException('The preview request is not valid.');
        }
        $request = PromptPreview::readRequest($body);
        Database::boot();
        $preview = PromptPreview::build($request['character_id'], $request['settings']);
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'PromptPreview', 'preview_failed (' . $exception::class . ': ' . $exception->getMessage() . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }
    sendJsonResponse(200, $preview);
}
