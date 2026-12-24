<?php

/**
 * Plans one action the player describes in their own words and stores it as an Interact run.
 *
 * POST /api/v1/interact/plan
 *
 * The body is at most 32 KiB. A request already stored for this session is
 * answered from that row, as duplicate. Otherwise InteractPlanner asks the
 * planner model outside any transaction, drops every step the effect registry
 * refuses, and stores the rest as an ordinary run (composition chim:freetext,
 * rev 1). An empty plan answers steps []. 409 names interact_disabled,
 * rate_limited, inactive_playthrough, interact_session_mismatch or
 * interact_run_mismatch; a model failure is logged and answers 503
 * planner_unavailable. This route does not execute an effect or write context.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\InteractManager\InteractPlanner;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > InteractPlanner::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The interact plan is missing or too large.');
    }
    $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException('The interact plan must be a JSON object.');
    }
    Database::boot();
    $result = InteractPlanner::plan($input);
    sendJsonResponse($result['status'], $result['body']);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractPlan', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'planner_unavailable']);
}
