<?php

/**
 * Serves /api/v1/edit/server-logs/assist, the Server Logs "Diagnose" assistant.
 *
 * GET answers whether the assistant can run and which connector it uses.
 * POST {"question", "history"?, "pinned"?, "source"?} (JSON, at most 64 KiB) runs
 * ServerLogAssistant with read-only log tools and answers {"answer", "steps", "connector"}.
 * Access is the same local check as the server logs. One question runs at a time
 * (409 busy). The connector is the large background model, else the default
 * background model; the browser never names a connector or sends a key.
 * 409 no_connector or busy, 400 invalid, 502 assistant_unavailable.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\ServerLogAssistant;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Workers\LlmTextCompletion;

const SERVER_LOG_ASSIST_MAX_BODY = 65536;
const SERVER_LOG_ASSIST_MAX_TOKENS = 1200;

/**
 * Answers one assistant request. Every outcome is sent here; this does not throw.
 */
function handleServerLogAssist(string $method): void
{
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    try {
        Database::boot();
        $connector = serverLogAssistConnector();
        if ($method === 'GET') {
            sendJsonResponse(200, ['available' => $connector !== null, 'connector' => $connector]);
            return;
        }
        // A JSON content type cannot be sent cross-site without a preflight, which this route does not answer.
        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($type !== 'application/json') {
            sendJsonResponse(415, ['error' => 'json_required']);
            return;
        }
        RequestBody::limit(SERVER_LOG_ASSIST_MAX_BODY);
        $raw = RequestBody::read();
        if (!is_string($raw) || strlen($raw) > SERVER_LOG_ASSIST_MAX_BODY) {
            sendJsonResponse(413, ['error' => 'too_large']);
            return;
        }
        $body = json_decode($raw, true, 8);
        if (!is_array($body) || array_is_list($body)) {
            sendJsonResponse(400, ['error' => 'invalid']);
            return;
        }
        $request = ServerLogAssistant::parseRequest($body);
        if ($connector === null) {
            sendJsonResponse(409, ['error' => 'no_connector']);
            return;
        }
        if (!WorkerUnit::tryLock(ServerLogAssistant::PURPOSE, 0)) {
            sendJsonResponse(409, ['error' => 'busy']);
            return;
        }
        try {
            $completion = new LlmTextCompletion($connector['id'], ['max_tokens' => SERVER_LOG_ASSIST_MAX_TOKENS]);
            $answer = (new ServerLogAssistant($completion))->ask($request);
        } finally {
            WorkerUnit::unlock(ServerLogAssistant::PURPOSE, 0);
        }
        sendJsonResponse(200, $answer + ['connector' => $connector]);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => 'invalid', 'message' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        // Provider messages can quote prompts, so only the class is logged.
        Logger::log(Logger::ERROR, 'ServerLogAssistant', 'assist_failed (' . $exception::class . ')');
        sendJsonResponse(502, ['error' => 'assistant_unavailable']);
    }
}

/**
 * The connector the assistant uses: the large background model, else the default background model.
 * Off, invalid and decision-only connectors are not used.
 *
 * @return array{id: int, label: string, model: string}|null
 */
function serverLogAssistConnector(): ?array
{
    $id = ConfigManager::resolveTaskConnector(null, ConfigManager::LLM_BACKGROUND_LARGE, [ConfigManager::LLM_DEFAULT])['connector_id'];
    $id = ConfigManager::usableChatFallbackConnectorId($id);
    $connector = $id === null ? null : LlmConnector::findById($id);
    if ($connector === null) {
        return null;
    }

    return ['id' => $id, 'label' => (string) ($connector->getLabel() ?? ('Connector #' . $id)), 'model' => (string) ($connector->getModel() ?? '')];
}
