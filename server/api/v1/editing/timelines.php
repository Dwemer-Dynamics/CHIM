<?php

/**
 * Serves /api/v1/edit/timelines: the rollbacks kept as timeline branches, and the player's keep or delete answer.
 *
 * - GET  /edit/timelines
 *        {"threshold_days": number, "branches":[{"branch_id","playthrough_id","active","cause","status",
 *         "from_gamets","to_gamets","days","events","memories","rows","tables","created_at","decided_at"}]}
 *        Newest first, at most 100.
 * - POST /edit/timelines/{branch_id}/keep    {} → {"outcome":"accepted","changed","branch"}
 * - POST /edit/timelines/{branch_id}/delete  {} → the same; the branch's archived rows are purged.
 *        404 not_found, 409 discarded (a deleted branch cannot be kept) or restored (a load put it back in play).
 *
 * Only the archive changes; the live timeline is always the loaded save's.
 * Checks run before any database work: LocalAccess and SameOriginRequest with
 * X-Chim-Request: timelines (403), then the path (404) and method (405), then
 * the query and body (400).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\ConfigManager\ConfigManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one timeline request; it never throws.
 *
 * @param list<string> $key The path after /edit/timelines.
 */
function handleTimelineEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if ($method === '' || !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'timelines')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $decision = null;
    if ($key === []) {
        $allowed = ['GET'];
    } elseif (count($key) === 2 && in_array($key[1], ['keep', 'delete'], true)
        && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $key[0]) === 1) {
        $allowed = ['POST'];
        $decision = $key[1];
    } else {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if ($_GET !== []) {
        sendJsonResponse(400, ['error' => 'This route accepts no query options.']);
        return;
    }
    if ($decision !== null) {
        $raw = RequestBody::read();
        if (!is_string($raw) || strlen($raw) > 256 || trim($raw) !== '{}') {
            sendJsonResponse(400, ['error' => 'Keep and delete take an empty JSON object.']);
            return;
        }
    }

    try {
        Database::boot();
        if ($decision === null) {
            $days = (new ConfigManager())->getMany(ConfigManager::TIMELINE_ROLLBACK_PROMPT_DAYS)[ConfigManager::TIMELINE_ROLLBACK_PROMPT_DAYS];
            sendJsonResponse(200, ['threshold_days' => (float) $days, 'branches' => Playthrough::listTimelineBranches(100)]);
            return;
        }
        $result = Playthrough::decideTimelineBranch($key[0], $decision);
        if ($result['outcome'] !== Playthrough::ACCEPTED) {
            sendJsonResponse($result['reason'] === 'not_found' ? 404 : 409, ['error' => $result['reason']]);
            return;
        }
        Logger::log(Logger::INFO, 'SaveState', sprintf(
            'Timeline branch %s is now %s (answered in the web UI).',
            $result['branch']['branch_id'],
            $result['branch']['status']
        ));
        sendJsonResponse(200, $result);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'timeline_branch_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The timelines could not be read or saved.']);
    }
}
