<?php

/**
 * Serves the private thought behind one recorded event, for the local viewer only, as one self-contained leaf.
 *
 * GET /api/v1/edit/context-event/{event_id}/private-thought?playthrough_id={uuid}
 *     {"owner": "<NPC name>", "text": "<thought>"}
 *
 * api/index.php answers this path before the plugin host is built and
 * before the generic edit route: it includes this file and calls
 * handlePrivateThoughtRead($method, $eventId), with null for any alias of the
 * path. No request or response filter, plugin route, MCP tool or generic
 * edit entity ever sees a thought (PrivateThoughtDAO keeps them in a table of
 * their own). The leaf needs only the shared sendJsonResponse() of
 * api/index.php; run on its own it answers 404 and reads nothing.
 *
 * Checks run in this order, all before any database work: LocalAccess, the
 * same rule as Prompt Templates additions (403 forbidden, even for a malformed
 * path), the path and a positive 64-bit event ID (404 not_found), the method
 * (405 with Allow: GET), then exactly one query parameter, playthrough_id, a
 * lowercase UUID (400 invalid_query). A line of another playthrough, one that
 * has no thought or that the game did not confirm as played (started or shown)
 * is the same 404.
 * Every answer has Cache-Control: no-store and X-Content-Type-Options: nosniff;
 * errors answer {"error", "code"} with fixed text and never echo the request.
 * Failures log a fixed event and the exception class, never a name or thought.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\PrivateThoughtDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Managers\PrivateThoughts\PrivateThoughts;

// Run as its own script, the leaf is not a way around api/index.php: it answers nothing but 404.
if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

// Refusals by code: HTTP status and the fixed text shown.
const PRIVATE_THOUGHT_ERRORS = [
    'forbidden' => [403, 'The server refused this request.'],
    'not_found' => [404, 'There is no private thought for this event.'],
    'method_not_allowed' => [405, 'This method is not allowed here. Use GET.'],
    'invalid_query' => [400, 'The only query parameter must be playthrough_id, a playthrough UUID.'],
    'unavailable' => [500, 'The private thought could not be read.'],
];

/**
 * Answers one private thought request; it never throws.
 *
 * @param string|null $eventId The raw event ID segment of the exact path, or null for an alias of it.
 */
function handlePrivateThoughtRead(string $method, ?string $eventId): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!LocalAccess::allows($_SERVER)) {
        privateThoughtRefusal('forbidden');
        return;
    }
    // A positive BIGINT: no sign, no leading zero, at most PHP_INT_MAX.
    if ($eventId === null || preg_match('/\A[1-9][0-9]{0,18}\z/', $eventId) !== 1
        || (strlen($eventId) === 19 && strcmp($eventId, (string) PHP_INT_MAX) > 0)
    ) {
        privateThoughtRefusal('not_found');
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        privateThoughtRefusal('method_not_allowed');
        return;
    }
    $playthroughId = $_GET['playthrough_id'] ?? null;
    if (array_keys($_GET) !== ['playthrough_id'] || !is_string($playthroughId)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) !== 1
    ) {
        privateThoughtRefusal('invalid_query');
        return;
    }

    try {
        Database::boot();
        // Only this reader is configured here; the shared DAO list is left as it is.
        PrivateThoughtDAO::configure(Database::getEntityManager());
        $thought = PrivateThoughts::forViewer($playthroughId, (int) $eventId);
    } catch (Throwable $exception) {
        // Only a fixed event and the class are logged: a message could hold SQL, a name or the thought.
        Logger::log(Logger::ERROR, 'PrivateThoughtRead', 'private_thought_read_failed (' . $exception::class . ')');
        privateThoughtRefusal('unavailable');
        return;
    }
    if ($thought === null) {
        privateThoughtRefusal('not_found');
        return;
    }
    sendJsonResponse(200, ['owner' => $thought['owner'], 'text' => $thought['text']]);
}

/**
 * Sends one fixed refusal as {"error", "code"}.
 */
function privateThoughtRefusal(string $code): void
{
    [$status, $error] = PRIVATE_THOUGHT_ERRORS[$code];
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
}
