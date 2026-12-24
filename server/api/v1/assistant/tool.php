<?php

/**
 * Answers DwemerDistro Core's tool callbacks for the distro assistant: POST /api/v1/assistant/tool.
 *
 * Core's broker relays each call the model makes to one of CHIM's tools here (root registers this path with
 * `ddistro_api callback chim`). Only Core can call it: the request carries CHIM's own Core token in the
 * X-DwemerDistro-Token header, and browser requests (an Origin header) are refused. Answered before the plugin host, so no plugin sees a
 * tool call or its result. The tool runs at once, within its turn (AssistantRelay::toolCall), and its text goes
 * back to the model; tools bound their own time, so the answer comes within Core's callback wait.
 *
 *   POST tool {conversation, request, call, tool, arguments} -> 200 {success, text}; 404 {error: no_turn};
 *   401 unauthorized; 400 invalid.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\AssistantManager\AssistantRelay;
use Chim\Managers\AssistantManager\CoreOperations;

const ASSISTANT_TOOL_MAX_BODY = 65536;

/**
 * Answers one Core tool callback. Every outcome is sent here; this does not throw.
 */
function handleAssistantTool(string $method): void
{
    header('Cache-Control: no-store');
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if (isset($_SERVER['HTTP_ORIGIN']) || !CoreOperations::matchesToken((string) ($_SERVER['HTTP_X_DWEMERDISTRO_TOKEN'] ?? ''))) {
        sendJsonResponse(401, ['error' => 'unauthorized']);
        return;
    }
    RequestBody::limit(ASSISTANT_TOOL_MAX_BODY);
    $raw = RequestBody::read();
    $body = is_string($raw) && strlen($raw) <= ASSISTANT_TOOL_MAX_BODY ? json_decode($raw, true, 32) : null;
    if (!is_array($body) || array_is_list($body)) {
        sendJsonResponse(400, ['error' => 'invalid']);
        return;
    }
    try {
        Database::boot();
        sendJsonResponse(200, AssistantRelay::toolCall($body));
    } catch (InvalidArgumentException) {
        sendJsonResponse(404, ['error' => 'no_turn']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'AssistantApi', 'tool_callback_failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
    }
}

handleAssistantTool($method);
