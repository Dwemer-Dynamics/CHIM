<?php

/**
 * Serves the faction routes of /api/v1/edit as one self-contained leaf.
 *
 * api/index.php routes /edit/factions here before any plugin hook and
 * before the generic edit route, so no plugin sees or replaces which
 * memberships a prompt may name. $key holds the path segments after
 * /edit/factions:
 * - GET   /edit/factions?q=&plugin=&visibility=&source=&order=&limit=&offset=   {"total", "items", "plugins", "counts"}
 * - PATCH /edit/factions/{id}   saves any of name, description and visibility; null puts a value back.
 * - POST  /edit/factions/bulk   sets the visibility of every faction the filters find, while they still find
 *         the reviewed number ("expected").
 *
 * Reads answer anyone, like the generic edit routes. A change needs
 * LocalAccess (403 forbidden), then SameOriginRequest with X-Chim-Request:
 * factions-edit (403 invalid_origin). Input is checked before the database is
 * used. See managers/FactionManager/README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\FactionManager\FactionEditor;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one faction request; it never throws.
 *
 * @param list<string> $key The path after /edit/factions.
 */
function handleFactionEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if ($method !== 'GET' && !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    $bulk = $key === ['bulk'];
    $id = count($key) === 1 && preg_match('/\A[1-9][0-9]{0,9}\z/', $key[0]) === 1 ? (int) $key[0] : null;
    if ($key !== [] && !$bulk && $id === null) {
        sendJsonResponse(404, ['error' => 'Unknown faction path.']);
        return;
    }
    $allowed = $key === [] ? 'GET' : ($bulk ? 'POST' : 'PATCH');
    if ($method !== $allowed) {
        header('Allow: ' . $allowed);
        sendJsonResponse(405, ['error' => 'Method not allowed. Use ' . $allowed . '.']);
        return;
    }
    if ($method !== 'GET' && !SameOriginRequest::check($_SERVER, 'factions-edit')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }

    try {
        if ($method === 'GET') {
            $input = FactionEditor::readListQuery($_GET);
        } else {
            RequestBody::limit(FactionEditor::MAX_BODY_BYTES);
            $input = $bulk ? FactionEditor::readBulk(RequestBody::read()) : FactionEditor::readPatch(RequestBody::read());
        }
    } catch (InvalidArgumentException $exception) {
        // These messages are fixed texts of the validators and never echo the request.
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $editor = new FactionEditor();
        if ($method === 'GET') {
            sendJsonResponse(200, $editor->page($input));
            return;
        }
        if ($bulk) {
            $answer = $editor->updateMatching($input);
            sendJsonResponse($answer['status'], $answer['body']);
            return;
        }
        $saved = $editor->update((int) $id, $input);
        $saved === null ? sendJsonResponse(404, ['error' => 'unknown_faction']) : sendJsonResponse(200, $saved);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'faction_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The factions could not be read or saved.']);
    }
}
