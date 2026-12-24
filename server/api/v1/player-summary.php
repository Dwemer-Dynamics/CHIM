<?php

/**
 * Answers GET /api/v1/player-summary?playthrough_id=<uuid>: the current load's player, read live from the game.
 *
 * Answered before the plugin host is built, so no request or response
 * filter sees it. Any browser that reaches the server may use it. The only
 * query is playthrough_id, and no answer may be cached. Nothing stored is
 * used, and a playthrough that is not the current load is inactive rather
 * than answered from another load (PlayerSummaryRead). The game's own error
 * text and the internal reason are not returned.
 *
 *   200  {"state":"available","name?","inventory":{"items":[{"name","count","equipped"}],"gold","truncated"},"stats?","skills?"}
 *   200  {"state":"inactive"}
 *   200  {"state":"unavailable"}
 *   400  {"error":"bad_request"}
 *   403  {"error":"forbidden"}
 *   405  {"error":"method_not_allowed"}
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\PlayerSummaryRead;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}

require_once __DIR__ . '/../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (!LocalAccess::allows($_SERVER)) {
    sendJsonResponse(403, ['error' => 'forbidden']);
    return;
}
if ($method !== 'GET') {
    header('Allow: GET');
    sendJsonResponse(405, ['error' => 'method_not_allowed']);
    return;
}
$playthroughId = $_GET['playthrough_id'] ?? null;
if (array_keys($_GET) !== ['playthrough_id'] || !is_string($playthroughId)
    || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) !== 1
) {
    sendJsonResponse(400, ['error' => 'bad_request']);
    return;
}

try {
    Database::boot();
    $summary = PlayerSummaryRead::createDefault()->read($playthroughId);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PlayerSummary', get_class($exception));
    $summary = ['state' => PlayerSummaryRead::UNAVAILABLE];
}
if (($summary['state'] ?? '') === PlayerSummaryRead::UNAVAILABLE) {
    $reason = $summary['reason'] ?? 'server_error';
    Logger::log(Logger::ERROR, 'PlayerSummary', is_string($reason) ? $reason : 'server_error');
    sendJsonResponse(200, ['state' => PlayerSummaryRead::UNAVAILABLE]);
    return;
}
unset($summary['reason']);
sendJsonResponse(200, $summary);
