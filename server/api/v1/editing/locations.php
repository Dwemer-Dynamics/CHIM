<?php

/**
 * Serves the location editor routes of /api/v1/edit as one self-contained leaf.
 *
 * api/index.php routes /edit/locations here before any plugin hook and
 * before the generic edit route: it includes this file and calls
 * handleLocationEdit($method, $key) with the decoded path segments. The leaf
 * needs only the shared sendJsonResponse() of api/index.php and answers every outcome on its own,
 * without editing/index.php, its requireEditMethod() or its catch blocks.
 *
 * $key holds the path segments after /edit/locations:
 * - GET    /edit/locations?source=&q=&hold=&tag=&cleared=&limit=&offset=   one page of the unified list (game and
 *          custom locations) with the filter choices and the sync state: {"playthrough_id", "total", "items",
 *          "holds", "tags", "custom_tags", "sync", "limits"}. kind=game|named is still read as source game|custom.
 * - POST   /edit/locations                                  creates a custom location (201, answers like GET of one).
 * - GET    /edit/locations/npcs                             the NPCs whose tracked position can centre a new location.
 * - GET    /edit/locations/{location_id}                     {"playthrough_id", "item"} for one location the
 *          active playthrough sees.
 * - PATCH  /edit/locations/{location_id}                     changes a custom location, or a game location's overrides.
 * - DELETE /edit/locations/{location_id}                     deletes a custom location.
 *
 * Checks run in this order, all before any database work: for any method
 * other than GET, LocalAccess (403 forbidden, even for a malformed path); the
 * path (404), the method (405 with Allow), SameOriginRequest with
 * X-Chim-Request: locations-edit for a change (403 invalid_origin), then the
 * query, path ID and bounded body (400). Reads answer anyone, like the generic
 * edit routes. Only
 * then does the handler call Database::boot() itself (boot() returns at once
 * when already booted). A game location's own row is never changed: only its
 * overrides are.
 * See managers/LocationManager/README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\LocationManager\LocationEditor;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one location editor request; it never throws.
 *
 * Refusals keep their status: 400 for a malformed query, ID or body, 403
 * forbidden or invalid_origin, 404 for an unknown path or unknown_location,
 * 405 with Allow, 409 for inactive_playthrough, stale_revision, name_taken,
 * place_limit, no_map_position, unknown_parent, unknown_tag or invalid_kind.
 * Any other failure is a 500 that logs only a fixed marker and the exception class.
 *
 * @param list<string> $key The path after /edit/locations.
 */
function handleLocationEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    // Reads and changes answer any browser; a change also needs SameOriginRequest.
    if ($method !== 'GET' && !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (count($key) > 1) {
        sendJsonResponse(404, ['error' => 'Unknown location path.']);
        return;
    }
    $npcs = $key === ['npcs'];
    if ($key === []) {
        $allowed = ['GET', 'POST'];
    } elseif ($npcs) {
        $allowed = ['GET'];
    } else {
        $allowed = ['GET', 'PATCH', 'DELETE'];
    }
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'Method not allowed. Use ' . implode(' or ', $allowed) . '.']);
        return;
    }
    // For a change, LocalAccess is checked again here and SameOriginRequest is added.
    $refusal = LocationEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }

    // Everything the request carries is checked before the database is used.
    try {
        $query = $key === [] && $method === 'GET' ? LocationEditor::readListQuery($_GET) : null;
        if ($query === null && $_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        $locationId = $key === [] || $npcs ? null : LocationEditor::readId((string) $key[0]);
        $body = null;
        if ($method !== 'GET') {
            RequestBody::limit(LocationEditor::MAX_BODY_BYTES);
            $raw = RequestBody::read();
            $body = match ($method) {
                'POST' => LocationEditor::readCreate($raw),
                'PATCH' => LocationEditor::readPatch($raw),
                default => LocationEditor::readDelete($raw),
            };
        }
    } catch (InvalidArgumentException $exception) {
        // These messages are fixed texts of the validators and never echo the request.
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $editor = LocationEditor::createDefault();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($query !== null) {
            sendJsonResponse(200, $editor->page($query['filters'], $query['limit'], $query['offset']));
            return;
        }
        if ($npcs) {
            sendJsonResponse(200, $editor->npcs());
            return;
        }
        $answer = match ($method) {
            'POST' => $editor->create($body, $now),
            'PATCH' => $editor->update((int) $locationId, $body, $now),
            'DELETE' => $editor->delete((int) $locationId, $body),
            default => null,
        };
        if ($answer !== null) {
            sendJsonResponse($answer['status'], $answer['body']);
            return;
        }
        $found = $editor->read((int) $locationId);
        $found === null
            ? sendJsonResponse(404, ['error' => 'unknown_location'])
            : sendJsonResponse(200, $found);
    } catch (Throwable $exception) {
        // Place names are the player's own text, so the log keeps only the failure's class.
        Logger::log(Logger::ERROR, 'EditApi', 'location_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The location could not be read or saved.']);
    }
}
