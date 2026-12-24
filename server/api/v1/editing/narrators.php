<?php

/**
 * Serves GET and POST /api/v1/edit/narrators as one self-contained leaf.
 *
 * api/index.php routes that exact path here before any plugin hook and
 * before the generic edit route. The leaf checks LocalAccess, then the method,
 * then SameOriginRequest with X-Chim-Request: narrators for a POST. A list
 * with no playthrough_id returns every playthrough, no narrators, and one
 * default_narrator {id, revision, settings, built_in} preview. Naming a
 * playthrough adds its authored narrators, each with origin created or
 * discovered, observed_revision or null, and built_in, plus the shipped
 * narrator when no stored row already owns its name, plus observed once a
 * witnessed sync confirmed a checkpoint. That
 * list does not write. A POST creates one when the id and
 * the revision are both null, or replaces one when both name the row the
 * caller read. A create may send request_id; the same id and settings return
 * the stored narrator, and different settings are 409 request_conflict. A stale
 * revision is 409. The scoped answer may name an opaque target_id for the last
 * native checkpoint and a draft_status. POST with that target explicitly
 * schedules a draft for that checkpoint. A POST without a target only stores
 * the draft. A stale target is 409. Reapply must be explicit and target a
 * witnessed checkpoint. Applied means the native sync acknowledged it.
 * Settings may also carry the optional welcome, book, random, bored, quest,
 * books-only and narrator actions settings and the seven prompt texts (NarratorAuthoring::EXTRA_FIELDS).
 * While no checkpoint has been reported, a save is a next_load draft that the
 * next witnessed sync applies. POST {playthrough_id, narrator_id,
 * expected_revision, action: "retire"} retires one narrator (409 built_in for
 * the shipped narrator, 409 stale_revision, 404); the next sync leaves it out
 * of that branch. A retired row lists with retired true and refuses edits (409
 * retired). The scoped list adds selected_id, the narrator the last witnessed
 * checkpoint had selected, and branch_synced per item.
 * Dialogue history, form ids and checkpoint tokens are never returned.
 *
 * Voice preview is not this path. It is GET and POST /api/v1/tts/narrator-preview
 * (NarratorVoicePreview): saved settings only, X-Chim-Request: voice-preview
 * on POST, and the same LocalAccess rule as this leaf (open to any browser). A body sent here cannot
 * speak, and a preview filter is not stored on the narrator.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\Narrator\NarratorAuthoring;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one narrator editor request. Refusals keep their status and do not echo the request.
 */
function handleNarratorEdit(string $method): void
{
    header('Cache-Control: no-store');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        sendJsonResponse(405, ['error' => 'Method not allowed. Use GET or POST.']);
        return;
    }
    $refusal = NarratorAuthoring::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }

    try {
        $playthrough = null;
        $command = null;
        if ($method === 'GET') {
            $playthrough = NarratorAuthoring::playthroughQuery($_GET);
        } else {
            if ($_GET !== []) {
                throw new InvalidArgumentException('This route accepts no query options.');
            }
            RequestBody::limit(NarratorAuthoring::MAX_BODY_BYTES);
            $raw = RequestBody::read();
            if ($raw === false) {
                throw new InvalidArgumentException('The narrator request is empty or too large.');
            }
            $command = NarratorAuthoring::command($raw);
        }
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    } catch (JsonException) {
        sendJsonResponse(400, ['error' => 'The narrator request must be a JSON object.']);
        return;
    }

    try {
        Database::boot();
        if ($command === null) {
            $answer = NarratorAuthoring::read($playthrough);
        } elseif (($command['retire'] ?? false) === true) {
            $answer = NarratorAuthoring::retire($command);
        } else {
            $answer = NarratorAuthoring::save($command);
        }
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'narrator_edit_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The narrator could not be read or saved.']);
    }
}
