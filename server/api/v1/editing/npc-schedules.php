<?php

/**
 * Serves the NPC schedule editor routes of /api/v1/edit/npc-schedules as one self-contained leaf.
 *
 * api/index.php routes /edit/npc-schedules/ here before any plugin hook
 * and before the generic edit route: it includes this file and calls
 * handleNpcScheduleEdit($method, $key) with the decoded path segments.
 *
 * $key holds the path segments after /edit/npc-schedules:
 * - GET  /{playthrough_id}/{character_id}                  {"playthrough_id", "character_id", "items", "max"}
 * - POST /{playthrough_id}/{character_id}                  the seven fields; 201 {"item", "changed": true}
 * - GET  /{playthrough_id}/{character_id}/{schedule_id}    {"item"}
 * - PUT  /{playthrough_id}/{character_id}/{schedule_id}    the seven fields, "expected_revision", "rebind_key";
 *        {"item", "changed"}
 * - GET  /{playthrough_id}/{character_id}/occurrences      {"playthrough_id", "character_id", "items"}, newest first,
 *        never with an occurrence's token
 *
 * Checks run in this order, all before any database work: LocalAccess (403
 * forbidden, even for a malformed path), the path (404), the method (405 with
 * Allow), SameOriginRequest with X-Chim-Request: npc-schedules for a change
 * (403 invalid_origin), then the query and the bounded body (400). Only then
 * does the handler call Database::boot(). See managers/ScheduleManager/README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ScheduleManager\ScheduleEditor;
use Chim\Workers\NpcSchedule\NpcScheduleWorker;
use Chim\Workers\Supervisor\WorkerWake;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one schedule editor request; it never throws.
 *
 * Refusals keep their status: 400 for a malformed query or body or a value
 * NpcSchedule refuses, 403 forbidden or invalid_origin, 404 for an unknown
 * path or not_found, 405 with Allow, 409 for every other refusal of a write.
 * Any other failure is a 500 that logs only a fixed marker and the exception class.
 *
 * @param list<string> $key The path after /edit/npc-schedules.
 */
function handleNpcScheduleEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    $path = ScheduleEditor::readPath($key);
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'Unknown schedule path.']);
        return;
    }
    $allowed = ScheduleEditor::methods($path);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'Method not allowed. Use ' . implode(' or ', $allowed) . '.']);
        return;
    }
    $refusal = ScheduleEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }

    try {
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        $write = null;
        if ($method !== 'GET') {
            RequestBody::limit(ScheduleEditor::MAX_BODY_BYTES);
            $write = ScheduleEditor::readBody(RequestBody::read(), $method === 'PUT');
        }
    } catch (InvalidArgumentException $exception) {
        // These messages are fixed texts of the validators and never echo the request.
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        Database::boot();
        $answer = ScheduleEditor::answer($path, $write);
        if ($write !== null && ($answer['body']['changed'] ?? false)) {
            (new WorkerWake())->signal(NpcScheduleWorker::NAME);
        }
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (InvalidArgumentException $exception) {
        // NpcScheduleDAO's messages are fixed texts too.
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        // Schedule names are the author's own text, so the log keeps only the failure's class.
        Logger::log(Logger::ERROR, 'EditApi', 'npc_schedule_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The schedule could not be read or saved.']);
    }
}
