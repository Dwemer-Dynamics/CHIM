<?php

/**
 * Answers GET and POST /api/v1/skyrim/stats for the active playthrough's current load.
 *
 * POST is the native report {type: "skyrim.stats", playthrough_id, session_id,
 * counters}. It is stored only while that session is still the load the
 * server follows (SkyrimStatSnapshot). GET ?playthrough_id=<uuid> reads that
 * stored snapshot and does not call the game or a provider.
 *
 *   200  {"playthrough_id", "captured_at": ISO timestamp or null, "counters": object}
 *        counters is {} when this playthrough has no snapshot for the current load
 *   400  {"error": "bad_request"}
 *   403  {"error": "forbidden"}            (no longer sent: LocalAccess is open)
 *   405  {"error": "method_not_allowed"}
 *   409  {"error": "inactive_playthrough"|"inactive_session"}
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built. Run as its
 * own script, it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\SkyrimStatSnapshot;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\Skyrim\SkyrimStatsReport;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one stats request. It never throws.
 */
function handleSkyrimStats(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method === 'GET') {
        skyrimStatsRead();
        return;
    }
    if ($method === 'POST') {
        skyrimStatsWrite();
        return;
    }
    header('Allow: GET, POST');
    skyrimStatsError(405, 'method_not_allowed');
}

/**
 * Reads the current load's snapshot for the one requested playthrough.
 *
 * Access is settled before the database is opened. Any other query, or a
 * playthrough id that is not a lowercase UUID, is refused without a lookup.
 */
function skyrimStatsRead(): void
{
    if (!LocalAccess::allows($_SERVER)) {
        skyrimStatsError(403, 'forbidden');
        return;
    }
    $playthroughId = $_GET['playthrough_id'] ?? null;
    if (array_keys($_GET) !== ['playthrough_id'] || !is_string($playthroughId)
        || !SkyrimStatsReport::isCanonicalUuid($playthroughId)
    ) {
        skyrimStatsError(400, 'bad_request');
        return;
    }
    try {
        Database::boot();
        skyrimStatsSend(SkyrimStatSnapshot::read($playthroughId));
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'SkyrimStats', 'skyrim_stats_read_failed (' . $exception::class . ')');
        skyrimStatsError(503, 'unavailable');
    }
}

/**
 * Stores one native report for the current load.
 *
 * The body is bounded and checked before the database is opened. The game
 * posts it after a load and after a save (a new game has none until its first save); this route does not call the game.
 */
function skyrimStatsWrite(): void
{
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($mediaType !== 'application/json' || $_GET !== []
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > SkyrimStatsReport::MAX_BODY_BYTES))
    ) {
        skyrimStatsError(400, 'bad_request');
        return;
    }
    try {
        RequestBody::limit(SkyrimStatsReport::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if (!is_string($body) || strlen($body) > SkyrimStatsReport::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }
        $report = SkyrimStatsReport::fromJson($body);
        Database::boot();
        $recorded = SkyrimStatSnapshot::record($report, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    } catch (InvalidArgumentException) {
        skyrimStatsError(400, 'bad_request');
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'SkyrimStats', 'skyrim_stats_write_failed (' . $exception::class . ')');
        skyrimStatsError(503, 'unavailable');
        return;
    }
    if ($recorded['outcome'] !== 'accepted') {
        skyrimStatsError(409, $recorded['outcome']);
        return;
    }
    skyrimStatsSend($recorded['snapshot']);
}

/**
 * Sends the snapshot. An empty counter list is a JSON object, never an array.
 *
 * @param array{playthrough_id: string, captured_at: ?string, counters: array<string, int|string|null>} $snapshot
 */
function skyrimStatsSend(array $snapshot): void
{
    $snapshot['counters'] = $snapshot['counters'] === [] ? new stdClass() : $snapshot['counters'];
    sendJsonResponse(200, $snapshot);
}

/**
 * Sends one fixed error token. The token is the whole answer, with no request text.
 */
function skyrimStatsError(int $status, string $error): void
{
    sendJsonResponse($status, ['error' => $error]);
}
