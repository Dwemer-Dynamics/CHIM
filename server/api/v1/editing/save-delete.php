<?php

/**
 * Serves /api/v1/edit/save-delete: deleting one inactive save (playthrough) and everything that belongs to it.
 *
 * - GET  /edit/save-delete
 *        {"active":{"playthrough_id","short_id"}|null, "backup_ready": bool,
 *         "saves":[{"label","label_detail","playthrough_id","short_id","save_name","character_name","character_race",
 *                   "character_level","last_played_at","created_at","updated_at","last_gamets",
 *                   "events","memories","diaries","save_points"}]}
 *        The inactive saves, newest first, with the shared save label (SaveLabel) and what a delete would lose.
 *        Reads only.
 * - POST /edit/save-delete {"playthrough_id", "confirm"}
 *        confirm is the save name, the character name or the short ID (the first 8 characters of the ID), case
 *        ignored.
 *        First a verified manual backup is made through the Database Manager backup code, outside any transaction;
 *        nothing is deleted unless it succeeds. Then PlaythroughDeleteDAO deletes every row with that playthrough_id
 *        and the core_playthrough row in one transaction under the timeline control lock, and files a
 *        core_edit_audit row (entity save) under the active save.
 *        200 {"deleted":true,"playthrough_id","label","tables":{table: rows},"total","unlisted","audit_id",
 *             "safety_backup_id","message"}
 *        404 not_found; 409 active (the save playing now), no_active_playthrough, job_running or busy (a restore job
 *        or another backup runs); 422 confirm_mismatch; 503 not_ready (no writable backup folder).
 *
 * Checks run in this order, before any database work: LocalAccess and SameOriginRequest with
 * X-Chim-Request: save-delete (403), then the path (404), the method (405 with Allow), and the query and body
 * (400, or 413 over 1024 bytes). There is no HTTP DELETE.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\PlaythroughDeleteDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\SaveLabel;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\DatabaseBackups\BackupStore;
use Chim\Managers\DatabaseBackups\DatabaseBackupEditor;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\PluginHost;

require_once __DIR__ . '/../../../vendor/autoload.php';

const SAVE_DELETE_MARKER = 'save-delete';
const SAVE_DELETE_MAX_BODY_BYTES = 1024;

/**
 * Answers one save-delete request; it never throws.
 *
 * @param list<string> $key The path after /edit/save-delete.
 */
function handleSaveDeleteEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if ($method === '' || !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, SAVE_DELETE_MARKER)) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    if ($key !== []) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if ($_GET !== []) {
        sendJsonResponse(400, ['error' => 'This route accepts no query options.']);
        return;
    }

    $command = null;
    if ($method === 'POST') {
        try {
            RequestBody::limit(SAVE_DELETE_MAX_BODY_BYTES);
            $command = readSaveDeleteBody(RequestBody::read());
        } catch (JsonException) {
            sendJsonResponse(400, ['error' => 'The delete request must be valid JSON.']);
            return;
        } catch (InvalidArgumentException $exception) {
            if ($exception->getMessage() === 'too_large') {
                sendJsonResponse(413, ['error' => 'The delete request is too large.']);
                return;
            }
            sendJsonResponse(400, ['error' => $exception->getMessage()]);
            return;
        }
    }

    try {
        Database::boot();
        $config = require __DIR__ . '/../../../config/config.inc.php';
        if ($command === null) {
            $active = PlaythroughDeleteDAO::activeId();
            sendJsonResponse(200, [
                'active' => $active === null ? null : ['playthrough_id' => $active, 'short_id' => PlaythroughDeleteDAO::shortId($active)],
                'backup_ready' => BackupStore::fromConfig($config)->readiness()['ready'],
                // The shared save label every page shows (SaveLabel): label and label_detail replace the DAO's fallback.
                'saves' => array_map(
                    static fn (array $save): array => SaveLabel::build($save, $save['last_gamets']) + $save,
                    PlaythroughDeleteDAO::inactive()
                ),
            ]);
            return;
        }
        answerSaveDelete($config, $command['playthrough_id'], $command['confirm']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'save_delete_failed (' . $exception::class . '): ' . $exception->getMessage());
        sendJsonResponse(500, ['error' => 'The save could not be deleted. See Server Logs.']);
    }
}

/**
 * Checks the save and the confirmation, makes the safety backup, then deletes; sends the answer.
 *
 * @param array<string, mixed> $config
 */
function answerSaveDelete(array $config, string $playthroughId, string $confirm): void
{
    // Checked before the backup so a typo or a stale page does not cost one; the delete checks again under its lock.
    $check = PlaythroughDeleteDAO::check($playthroughId, $confirm);
    if ($check['outcome'] !== PlaythroughDeleteDAO::ACCEPTED) {
        sendSaveDeleteRefusal($check['reason']);
        return;
    }
    set_time_limit(960);
    ignore_user_abort(true);
    $backup = DatabaseBackupEditor::safetyBackup(
        $config,
        'Before deleting save ' . $check['label']
    );
    if ($backup['id'] === null) {
        sendJsonResponse($backup['refusal']['status'], $backup['refusal']['body']);
        return;
    }

    $result = PlaythroughDeleteDAO::delete($playthroughId, $confirm, isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null);
    if ($result['outcome'] !== PlaythroughDeleteDAO::ACCEPTED) {
        sendSaveDeleteRefusal($result['reason'], $backup['id']);
        return;
    }
    Logger::log(Logger::INFO, 'SaveState', sprintf(
        'Save %s deleted in the web UI: %d rows, safety backup %s.',
        $playthroughId,
        $result['total'],
        $backup['id']
    ));
    // Plugins remove their own rows of the deleted playthrough.
    PluginHost::shared()->defer(Hooks::PLAYTHROUGH_DELETED, new PlaythroughDeletedEvent(
        (string) $result['playthrough_id'], (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM)
    ));
    if ($result['unlisted'] !== []) {
        Logger::log(Logger::WARN, 'SaveState', 'Save delete also emptied playthrough tables missing from PlaythroughDeleteDAO::KNOWN_TABLES: '
            . implode(', ', $result['unlisted']) . '.');
    }
    sendJsonResponse(200, [
        'deleted' => true,
        'playthrough_id' => $result['playthrough_id'],
        'label' => $result['label'],
        'tables' => $result['tables'],
        'total' => $result['total'],
        'unlisted' => $result['unlisted'],
        'audit_id' => $result['audit_id'],
        'safety_backup_id' => $backup['id'],
        'message' => 'Deleted ' . $result['label'] . ': ' . $result['total'] . ' rows. The backup made just before it, in Database, can restore it.',
    ]);
}

/**
 * Sends the status for a refused delete. A refusal after the backup names that backup.
 */
function sendSaveDeleteRefusal(string $reason, ?string $backupId = null): void
{
    $status = match ($reason) {
        'not_found' => 404,
        'confirm_mismatch' => 422,
        default => 409,
    };
    $body = ['error' => $reason];
    if ($backupId !== null) {
        $body['safety_backup_id'] = $backupId;
    }
    sendJsonResponse($status, $body);
}

/**
 * Reads a delete body: exactly playthrough_id and confirm, both strings.
 *
 * @return array{playthrough_id: string, confirm: string}
 * @throws JsonException When the body is not JSON.
 * @throws InvalidArgumentException When the body has the wrong shape.
 */
function readSaveDeleteBody(string|false $raw): array
{
    if ($raw === false || $raw === '') {
        throw new InvalidArgumentException('The delete request must be a JSON object.');
    }
    if (strlen($raw) > SAVE_DELETE_MAX_BODY_BYTES) {
        throw new InvalidArgumentException('too_large');
    }
    $document = json_decode($raw, false, 4, JSON_THROW_ON_ERROR);
    if (!$document instanceof stdClass) {
        throw new InvalidArgumentException('The delete request must be a JSON object.');
    }
    $fields = get_object_vars($document);
    $names = array_keys($fields);
    sort($names);
    if ($names !== ['confirm', 'playthrough_id'] || !is_string($fields['playthrough_id']) || !is_string($fields['confirm'])) {
        throw new InvalidArgumentException('A delete must have exactly playthrough_id and confirm, both text.');
    }

    return ['playthrough_id' => $fields['playthrough_id'], 'confirm' => $fields['confirm']];
}
