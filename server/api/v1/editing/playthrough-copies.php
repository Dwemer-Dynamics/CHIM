<?php

/**
 * Serves /api/v1/edit/playthrough-copies as one self-contained leaf.
 *
 * api/index.php routes it here before any plugin hook and before the generic
 * edit route, so the stored runtime document is never an edit entity.
 *
 * - GET  /edit/playthrough-copies
 *        {"playthroughs":[{"playthrough_id","active","last_saved_gamets"}],
 *         "copies":[{"copy_id","playthrough_id","label","created_at"}],
 *         "deleted_copies":[{"copy_id","playthrough_id","label","created_at","deleted_at"}]}
 * - POST /edit/playthrough-copies
 *        {"playthrough_id","label"} → the new copy header, without the document.
 * - POST /edit/playthrough-copies/cleanup-preview
 *        {"copy_ids":[UUIDs]} → {"preview_token","expires_at","copies":[headers]}.
 *        One to 50 distinct ids. One copy uses this same route. The token is
 *        single-use, expires after 15 minutes, and is kept either way.
 * - POST /edit/playthrough-copies/cleanup
 *        {"preview_token"} moves exactly those reviewed copies into recovery
 *        and returns {"cleaned":true,"copy_ids":[...]}. 409 expired or stale.
 *        Repeating a consumed token returns that stored outcome and does not
 *        move the copies again. A timed-out caller can also read the collection.
 * - POST /edit/playthrough-copies/{copy_id}/restore
 *        {} → {"restored":true}. 409 refused when the original playthrough is
 *        active or its save points no longer match the stored copy.
 * - POST /edit/playthrough-copies/{copy_id}/recover
 *        {} → {"recovered":true}. 409 unrecoverable when the original row cannot
 *        be put back. 404 when that copy is not in recovery; the collection
 *        read shows a copy that was already put back.
 *
 * Cleanup may name a copy of the active playthrough. It moves that archive
 * only. It does not change the live playthrough, and this route never deletes
 * a playthrough. Nothing here purges expired previews or cleaned copies.
 * Restore, cleanup and recovery lock the timeline control row before reading
 * an archive, on the request connection.
 *
 * Checks run in this order, all before any database work: LocalAccess and
 * SameOriginRequest with X-Chim-Request: playthrough-copies (403 forbidden or
 * invalid_origin). GET requires that JSON marker as well, so its Content-Type
 * is application/json. Then the path (404), the method (405 with Allow), and
 * the query and body (400, or 413 when the body is over 4096 bytes). There is
 * no HTTP DELETE.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\PlaythroughCopies\PlaythroughCopyEditor;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one playthrough-copy request; it never throws.
 *
 * @param list<string> $key The path after /edit/playthrough-copies.
 */
function handlePlaythroughCopyEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    $refusal = PlaythroughCopyEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }
    $path = PlaythroughCopyEditor::readPath($key);
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $allowed = PlaythroughCopyEditor::methods($path);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }

    try {
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        $command = null;
        if ($method !== 'GET') {
            RequestBody::limit(PlaythroughCopyEditor::MAX_BODY_BYTES);
            $command = PlaythroughCopyEditor::readBody(RequestBody::read(), $path);
        }
    } catch (JsonException) {
        sendJsonResponse(400, ['error' => 'The playthrough copy request must be valid JSON.']);
        return;
    } catch (InvalidArgumentException $exception) {
        if ($exception->getMessage() === 'too_large') {
            sendJsonResponse(413, ['error' => 'The playthrough copy request is too large.']);
            return;
        }
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $answer = PlaythroughCopyEditor::answer($path, $command);
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'playthrough_copy_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The playthrough copy could not be read or saved.']);
    }
}
