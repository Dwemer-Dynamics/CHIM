<?php

/**
 * Serves /api/v1/edit/action-policy as one self-contained leaf.
 *
 * api/index.php routes /edit/action-policy here before any plugin hook and before the
 * generic edit route.
 *
 * - GET /                 {"actions"}: every built-in action's offer policy and cooldown
 * - PUT /core/{action_id} {"expected_revision", "policy"} → {"action", "changed"}
 *
 * Checks run in this order, before any database work: LocalAccess (403 forbidden), the path
 * (404), the method (405 with Allow), SameOriginRequest with X-Chim-Request: action-policy for a
 * change (403 invalid_origin), then the query and the bounded body (400). A stale revision is 409
 * and writes nothing. The policy is stored beside the action's metadata overrides.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\ActionPolicyEditor;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one action-policy request; it never throws.
 *
 * @param list<string> $key The path after /edit/action-policy.
 */
function handleActionPolicyEdit(string $method, array $key): void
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
        Logger::log(Logger::ERROR, 'EditApi', 'action_policy_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The action policy could not be read or saved.']);
        return;
    }
    $path = ActionPolicyEditor::path($key);
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'Unknown action policy path.']);
        return;
    }
    $allowed = ActionPolicyEditor::methods($path);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'Method not allowed. Use ' . implode(' or ', $allowed) . '.']);
        return;
    }
    $refusal = ActionPolicyEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }
    $change = null;
    try {
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        if ($method !== 'GET') {
            RequestBody::limit(ActionPolicyEditor::MAX_BODY_BYTES);
            $change = ActionPolicyEditor::readBody(RequestBody::read(), (string) $path['id']);
        }
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $answer = ActionPolicyEditor::answer($path, $change);
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'action_policy_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The action policy could not be read or saved.']);
    }
}
