<?php

/**
 * Serves /api/v1/edit/action-metadata as one self-contained leaf.
 *
 * api/index.php routes /edit/action-metadata here before any plugin hook
 * and before the generic edit route.
 *
 * - GET  /                         {"actions", "unowned"}
 * - GET  /{owner}/{action_id}      {"action"}
 * - PUT  /{owner}/{action_id}      {"expected_revision", "set", "reset"} → {"action", "changed"}
 * - POST /{owner}/{action_id}/reset {"expected_revision"} → {"action", "changed"}
 * - POST /batch                    {"changes"} → {"actions", "changed"}
 *
 * Checks run in this order, all before any database work and before any
 * plugin is loaded: LocalAccess (403 forbidden), the path shape (404),
 * the method (405 with Allow), SameOriginRequest with X-Chim-Request:
 * action-metadata for a change (403 invalid_origin), then the query and the
 * bounded body (400). Only a request that passes those checks, and that names
 * an action this process has not already declared, loads enabled registry
 * owners that declare actions, in the registry's existing order. A list does.
 * A direct path does when that action is not already declared. A batch does
 * when one change in the body already decoded for that bound is not already
 * declared, so a core-only batch loads nothing. A malformed body is refused
 * before that load. A path whose action is still not declared is then 404.
 * A core-only registry loads nothing. The handler then calls Database::boot().
 * A stale revision is 409 and writes nothing of that request.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionMetadataEditor;
use Chim\Managers\PluginManager\PluginHost;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one action-metadata request; it never throws.
 *
 * @param list<string> $key The path after /edit/action-metadata.
 */
function handleActionMetadataEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    // Action overrides are stored in the database, so it is booted before the path and body are checked.
    try {
        Database::boot();
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'action_metadata_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The action metadata could not be read or saved.']);
        return;
    }
    $shape = ActionMetadataEditor::requestShape($key);
    $known = $shape !== null && ($shape['kind'] === 'list' || $shape['kind'] === 'batch'
        || ActionMetadata::definition((string) $shape['owner'], (string) $shape['id']) !== null);
    if ($shape === null || (!$known && !PluginHost::acceptedRegistryDeclaresActions())) {
        sendJsonResponse(404, ['error' => 'Unknown action metadata path.']);
        return;
    }
    $allowed = ActionMetadataEditor::methods($shape);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'Method not allowed. Use ' . implode(' or ', $allowed) . '.']);
        return;
    }
    $refusal = ActionMetadataEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }

    $bounded = null;
    try {
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        $body = null;
        if ($method !== 'GET') {
            RequestBody::limit(ActionMetadataEditor::MAX_BODY_BYTES);
            $body = RequestBody::read();
            $bounded = ActionMetadataEditor::boundedBody($body, $shape);
        }
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    $needsOwners = $shape['kind'] === 'list'
        || ($shape['kind'] === 'batch'
            ? $bounded instanceof \stdClass && ActionMetadataEditor::batchNeedsOwnerDiscovery($bounded)
            : ActionMetadata::definition((string) $shape['owner'], (string) $shape['id']) === null);
    if ($needsOwners && PluginHost::acceptedRegistryDeclaresActions()) {
        PluginHost::registerMetadataOwners();
    }
    $path = ActionMetadataEditor::readPath($key);
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'Unknown action metadata path.']);
        return;
    }

    try {
        $changes = $method === 'GET' ? null : ActionMetadataEditor::readBody($body, $path);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $answer = ActionMetadataEditor::answer($path, $changes);
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'action_metadata_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The action metadata could not be read or saved.']);
    }
}
