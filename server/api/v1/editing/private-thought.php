<?php

/**
 * Serves private thoughts behind recorded events, for the viewer only, as one self-contained leaf.
 *
 * GET /api/v1/edit/context-event/{event_id}/private-thought?playthrough_id={uuid}
 *     {"owner": "<NPC name>", "text": "<thought>"}
 * GET /api/v1/edit/context-event/private-thoughts?playthrough_id={uuid}&ids=1,2,3
 *     {"items": {"1": {"owner": "<NPC name>", "text": "<thought>"}}}
 *
 * api/index.php answers these paths before the plugin host is built and
 * before the generic edit route: it includes this file and calls
 * handlePrivateThoughtRead($method, $eventId) or handlePrivateThoughtBatchRead($method, $exactPath).
 * No request or response filter, plugin route, MCP tool or generic
 * edit entity ever sees a thought (PrivateThoughtDAO keeps them in a table of
 * their own). The leaf needs only the shared sendJsonResponse() of
 * api/index.php; run on its own it answers 404 and reads nothing.
 *
 * Checks run in this order, all before any database work: LocalAccess, the
 * same rule as Prompt Templates additions (403 forbidden, even for a malformed
 * path), the path and positive 64-bit event IDs (404 not_found), the method
 * (405 with Allow: GET), then the exact query parameters (400 invalid_query).
 * A line of another playthrough, one that has no thought or that the game did
 * not confirm as played (started or shown) is omitted from batch reads and 404
 * on single reads.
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
    'invalid_query' => [400, 'Invalid private thought query parameters.'],
    'unavailable' => [500, 'The private thought could not be read.'],
];

/**
 * Checks whether $value is a positive signed 64-bit integer string with no leading zeros.
 */
function isPositiveEventId(mixed $value): bool
{
    return is_string($value)
        && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1
        && (strlen($value) < 19 || strcmp($value, (string) PHP_INT_MAX) <= 0);
}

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
    if (!isPositiveEventId($eventId)) {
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
 * Answers a batch private thought read for up to PrivateThoughts::MAX_VIEWER_BATCH events; it never throws.
 */
function handlePrivateThoughtBatchRead(string $method, bool $exactPath): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!LocalAccess::allows($_SERVER)) {
        privateThoughtRefusal('forbidden');
        return;
    }
    if (!$exactPath) {
        privateThoughtRefusal('not_found');
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        privateThoughtRefusal('method_not_allowed');
        return;
    }
    $playthroughId = $_GET['playthrough_id'] ?? null;
    $rawIds = $_GET['ids'] ?? null;
    if (count($_GET) !== 2 || !is_string($playthroughId) || !is_string($rawIds)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) !== 1
        || $rawIds === ''
    ) {
        privateThoughtRefusal('invalid_query');
        return;
    }
    $parts = explode(',', $rawIds);
    if (count($parts) > PrivateThoughts::MAX_VIEWER_BATCH) {
        privateThoughtRefusal('invalid_query');
        return;
    }
    $eventIds = [];
    foreach ($parts as $part) {
        if (!isPositiveEventId($part)) {
            privateThoughtRefusal('invalid_query');
            return;
        }
        $eventIds[] = (int) $part;
    }

    try {
        Database::boot();
        PrivateThoughtDAO::configure(Database::getEntityManager());
        $thoughts = PrivateThoughts::forViewerBatch($playthroughId, $eventIds);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'PrivateThoughtRead', 'private_thought_batch_read_failed (' . $exception::class . ')');
        privateThoughtRefusal('unavailable');
        return;
    }
    // Preserve JSON object shape even when no thoughts match.
    $items = new stdClass();
    foreach ($thoughts as $id => $entry) {
        $items->{(string) $id} = ['owner' => $entry['owner'], 'text' => $entry['text']];
    }
    sendJsonResponse(200, ['items' => $items]);
}

/**
 * Sends one fixed refusal as {"error", "code"}.
 */
function privateThoughtRefusal(string $code): void
{
    [$status, $error] = PRIVATE_THOUGHT_ERRORS[$code];
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
}
