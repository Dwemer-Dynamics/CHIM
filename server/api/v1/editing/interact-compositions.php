<?php

/**
 * Serves /api/v1/edit/interact-compositions as one self-contained leaf.
 *
 * api/index.php routes /edit/interact-compositions here before any plugin hook
 * and before the generic edit route. The game list, run and receipt routes are
 * separate and are not changed here. This leaf does not write an admitted run.
 *
 * - GET  /                         {"compositions"}
 * - GET  /{composition_id}         {"composition"}
 * - PUT  /{composition_id}         {"expected_revision", "set", "clear"} → {"composition", "changed"}
 * - POST /{composition_id}/reset   {"expected_revision"} → {"composition", "changed"}
 * - POST /batch                    {"changes"} → {"compositions", "changed"}
 *
 * {composition_id} is one segment and includes the colon, for example chim:mend.
 * Only those stock ids are routes. A plugin id or a free-text body is refused.
 *
 * Checks run in this order, all before any database work: LocalAccess
 * (403 forbidden), the path (404), the method (405 with Allow), SameOriginRequest
 * with X-Chim-Request: interact-compositions for a change (403 invalid_origin),
 * then the query and the body (400). The handler then calls Database::boot().
 * A stale revision, a merged recipe the validator refuses, or an exhausted
 * revision counter is 409 and writes nothing of that request. detail is the
 * validator code. The composition on that answer is the current projection.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\InteractManager\InteractCompositionEditor;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one interact-composition edit request; it never throws.
 *
 * @param list<string> $key The path after /edit/interact-compositions.
 */
function handleInteractCompositionEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    $path = InteractCompositionEditor::readPath($key);
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'Unknown interact composition path.']);
        return;
    }
    $allowed = InteractCompositionEditor::methods($path);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'Method not allowed. Use ' . implode(' or ', $allowed) . '.']);
        return;
    }
    $refusal = InteractCompositionEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }

    try {
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        $changes = null;
        if ($method !== 'GET') {
            RequestBody::limit(InteractCompositionEditor::MAX_BODY_BYTES);
            $changes = InteractCompositionEditor::readBody(RequestBody::read(), $path);
        }
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $answer = InteractCompositionEditor::answer($path, $changes);
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'interact_composition_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The interact composition could not be read or saved.']);
    }
}
