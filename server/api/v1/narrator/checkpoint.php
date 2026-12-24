<?php

/**
 * Handles the private narrator checkpoint transport after the shared access filter.
 *
 * `generate` answers 202 {"status":"accepted"} and announces the result later (then may publish one narrator.action, NarratorActions), or 200 {"status":"skipped","reason"}
 * when the server declines a welcome, random or bored line (NarratorCheckpoints). `cancel` answers 200
 * {"cancelled": bool}. `spawn_npc`, sent by the game after the player allowed a narrator_spawn_npc, answers 200
 * {"spawned": true, ...} or {"spawned": false, "reason"} (NarratorNpcActions). A refusal is 409 and a malformed
 * request 400.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\NarratorActions;
use Chim\Managers\ActionsManager\NarratorNpcActions;
use Chim\Managers\Narrator\NarratorCheckpoints;
use Chim\Managers\Narrator\NarratorAudio;
use Chim\Managers\MessageHandler\MessageHandler;

if ($method !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(405, ['error' => 'Method not allowed']);
    return;
}

header('Cache-Control: no-store');
RequestBody::limit(NarratorCheckpoints::MAX_BODY_BYTES);
$body = RequestBody::read();
if ($body === false || strlen($body) > NarratorCheckpoints::MAX_BODY_BYTES) {
    sendJsonResponse($body === false ? 400 : 413, ['error' => 'Invalid narrator request size']);
    return;
}

$accepted = false;
$messages = null;
$messageId = null;
$notice = [];
$outcome = 'failed';
$published = null;
try {
    $input = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException();
    }
    if (($input['action'] ?? null) === 'update_profile' && !\Chim\Lib\SameOriginRequest::check($_SERVER, 'narrator-profile')) {
        sendJsonResponse(403, ['error' => 'Invalid profile request']);
        return;
    }
    Database::boot();
    // The player allowed a narrator_spawn_npc: place its drafted character (NarratorNpcActions::spawn()).
    if (($input['action'] ?? null) === NarratorNpcActions::SPAWN_ROUTE_ACTION) {
        sendJsonResponse(200, NarratorNpcActions::spawn($input));
        return;
    }
    if (($input['action'] ?? null) !== 'generate') {
        $answer = NarratorCheckpoints::handle($input);
        if ($input['action'] === 'reply') {
            $audio = NarratorAudio::read($answer['token']);
            $answer['audio'] = $audio;
        }
        sendJsonResponse(200, $answer);
        return;
    }

    $messages = MessageHandler::createDefault();
    $answer = NarratorCheckpoints::handle($input, static function () use ($input, $messages, &$accepted, &$messageId, &$notice): void {
        $notice = array_intersect_key($input, array_flip(['playthrough_id', 'session_id', 'operation_id']));
        $request = $messages->createRequest('narrator:' . $input['playthrough_id']);
        $messageId = $messages->enqueue($request, 'narrator')->id;
        $acknowledgement = '{"status":"accepted"}';
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Connection: close');
        header('Content-Length: ' . strlen($acknowledgement));
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(202);
        ignore_user_abort(true);
        $accepted = true;
        echo $acknowledgement;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            flush();
        }
    });
    // A declined welcome, random or bored line is answered at once, before any acceptance; nothing was queued.
    if (!$accepted && ($answer['status'] ?? null) === 'skipped') {
        sendJsonResponse(200, ['status' => 'skipped', 'reason' => $answer['reason']]);
        return;
    }
    $outcome = 'ready';
    $published = $answer;
} catch (JsonException|InvalidArgumentException|DomainException $exception) {
    if ($accepted) {
        // The player was already told the turn was accepted, so its failure is logged instead of answered.
        Logger::log(Logger::WARN, 'NarratorCheckpointApi', 'narrator_turn_failed (' . Logger::failureSummary($exception) . ')');
    }
    if (!$accepted) {
        $status = $exception instanceof DomainException ? 409 : 400;
        sendJsonResponse($status, ['error' => 'Narrator checkpoint unavailable']);
    }
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'NarratorCheckpointApi', 'Narrator checkpoint request failed: ' . Logger::failureSummary($exception));
    if (!$accepted) {
        sendJsonResponse(503, ['error' => 'Service unavailable']);
    }
} finally {
    if ($accepted && $messageId !== null) {
        try {
            $messages->complete($messageId, $notice + ['outcome' => $outcome]);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'NarratorCheckpointApi', 'Narrator result notification failed: ' . Logger::failureSummary($exception));
        }
    }
}
// Only after the reply was announced: a typed narrator action the game offered on this turn, if one fits. It never
// delays or changes the reply, and a failure is logged inside.
if ($accepted && $outcome === 'ready' && is_array($published) && is_array($input ?? null)) {
    NarratorActions::afterReply($input, $published, $messages);
}
