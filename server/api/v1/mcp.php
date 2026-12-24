<?php

/**
 * Serves POST /api/v1/mcp: the Model Context Protocol endpoint for an AI agent.
 *
 * api/index.php requires this script before the plugin host is built, so
 * no plugin filter sees the request or its answer. Access follows the
 * local administrator's policy. One JSON-RPC message per request, one JSON answer;
 * GET and DELETE are 405 because there is no event stream and no session.
 * Tool calls are turned into edit API and journal routes by McpTools;
 * nothing here reads or writes data itself. See managers/McpAdapter/README.md.
 *
 *   200  a JSON-RPC answer (tool refusals included, as results marked isError)
 *   202  a notification or a response was accepted; no body
 *   400  not one JSON-RPC message, or an unsupported MCP-Protocol-Version
 *   403  not a local caller, or sent by a page of another site
 *   404  the endpoint is switched off, or its policy cannot be read
 *   405, 413, 415  wrong method, body over 64 KiB, body not application/json
 *   503  server failure once the endpoint is on
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\McpAdapter\EditRoutes;
use Chim\Managers\McpAdapter\McpAccess;
use Chim\Managers\McpAdapter\McpPolicy;
use Chim\Managers\McpAdapter\McpServer;
use Chim\Managers\McpAdapter\McpTools;

require_once __DIR__ . '/../../vendor/autoload.php';

header('Cache-Control: no-store');

// Read the complete policy before reading the request body. An unavailable policy keeps access off.
try {
    Database::boot();
    $policy = McpPolicy::read();
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'McpAdapter', 'policy_unavailable (' . $exception::class . ')');
    $policy = McpPolicy::Off;
}

$refusal = McpAccess::refusal($_SERVER, $policy !== McpPolicy::Off);
if ($refusal !== null) {
    if (isset($refusal['allow'])) {
        header('Allow: ' . $refusal['allow']);
    }
    sendJsonResponse($refusal['status'], ['error' => $refusal['error']]);
    return;
}

try {
    RequestBody::limit(McpAccess::MAX_BODY_BYTES);
    $body = RequestBody::read();
    if ($body === false || strlen($body) > McpAccess::MAX_BODY_BYTES) {
        sendJsonResponse(413, ['error' => 'The request body must be at most 64 KiB.']);
        return;
    }

    $tools = new McpTools(
        EditRoutes::createDefault()->request(...),
        Playthrough::findActiveId(...),
        $policy === McpPolicy::ReadWrite
    );
    $versionHeader = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
    $answer = (new McpServer($tools))->handle($body, is_string($versionHeader) ? $versionHeader : null);
    if ($answer['body'] === null) {
        http_response_code($answer['status']);
        return;
    }
    sendJsonResponse($answer['status'], $answer['body']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'McpAdapter', 'endpoint_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
