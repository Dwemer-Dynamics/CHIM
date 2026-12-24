<?php

/**
 * Silent game line voice routes for the game (SilentLineVoice).
 *
 * api/routes.php sets $silentAction:
 * - "prefetch": POST npc-voice/silent-prefetch with game lines that have no voice file, each with its
 *   speaker's runtime ID. Answers 202 at once with the settings the game needs and each line's state,
 *   then makes the missing lines in the background.
 * - "line": POST npc-voice/silent-line with one line that just began. Answers ready (audio_file),
 *   queued, missing or skipped; it never synthesizes, so it is safe on the game's ordered request queue.
 * - "cancel": POST npc-voice/silent-cancel when the conversation ends, so preparation stops before its next line.
 *
 * Every request names the game's current load session; an older session's request is answered, never
 * acted on. The speaker is resolved by the server from the runtime ID, never taken from the request.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\CharacterManager\SilentLineVoice;
use Chim\Managers\ReferenceResolver\RuntimeId;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 65536) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        throw new InvalidArgumentException('The request body must be a JSON object.');
    }
    $sessionId = silentVoiceUuid($input['session_id'] ?? null, 'session_id');

    Database::boot();
    $active = Playthrough::findActiveSession();
    if ($active === null || $active['session_id'] !== $sessionId) {
        sendJsonResponse(409, ['error' => 'inactive_session']);
        return;
    }
    $voice = new SilentLineVoice();
    $settings = SilentLineVoice::settings();
    $timing = [
        'enabled' => $settings['enabled'],
        'scope' => $settings['scope'],
        'cold_wait_ms' => $settings['cold_wait_ms'],
        'hold_next_choice' => $settings['hold_next_choice'],
    ];

    if ($silentAction === 'line') {
        $line = silentVoiceLine($input);
        sendJsonResponse(200, $timing + $voice->lookup($settings, $sessionId, $line['speaker_rid'], $line['text']));
        return;
    }

    $chainId = silentVoiceUuid($input['chain_id'] ?? null, 'chain_id');
    if ($silentAction === 'cancel') {
        sendJsonResponse(200, ['cancelled' => $voice->cancel($sessionId, $chainId)]);
        return;
    }

    $lines = $input['lines'] ?? null;
    if (!is_array($lines) || !array_is_list($lines) || count($lines) > SilentLineVoice::MAX_LINES) {
        throw new InvalidArgumentException('The lines field must be a list of at most ' . SilentLineVoice::MAX_LINES . ' lines.');
    }
    $plan = $voice->plan($settings, array_map('silentVoiceLine', $lines));
    $admitted = $plan['queue'] === [] ? null : $voice->admit($sessionId, $chainId, $plan['queue']);
    $answer = $timing + ['items' => $plan['items']];
    if ($admitted === SilentLineVoice::ADMIT_REFUSED) {
        foreach ($answer['items'] as &$item) {
            if ($item['state'] === 'queued') {
                $item['state'] = 'missing';
            }
        }
        unset($item);
    }
    sendSilentVoiceAccepted($answer);
    if ($admitted === SilentLineVoice::ADMIT_START) {
        ignore_user_abort(true);
        set_time_limit(300);
        $voice->prepare($sessionId, $chainId);
    }
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SilentLineVoice', $exception->getMessage());
    if (!headers_sent()) {
        sendJsonResponse(503, ['error' => 'Service unavailable']);
    }
}

/**
 * Returns a request UUID in its canonical lowercase form.
 */
function silentVoiceUuid(mixed $value, string $field): string
{
    $uuid = is_string($value) ? strtolower(trim($value)) : '';
    if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid) !== 1) {
        throw new InvalidArgumentException("The {$field} field must be a UUID.");
    }

    return $uuid;
}

/**
 * Checks one line: a speaker runtime ID (RuntimeId) and UTF-8 text of at most MAX_LINE_CHARS characters.
 *
 * @return array{speaker_rid: string, text: string}
 */
function silentVoiceLine(mixed $value): array
{
    $rid = is_array($value) ? RuntimeId::tryParse($value['speaker_rid'] ?? null) : null;
    $text = is_array($value) ? ($value['text'] ?? null) : null;
    if ($rid === null) {
        throw new InvalidArgumentException('Each line needs a speaker_rid runtime ID.');
    }
    if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > SilentLineVoice::MAX_LINE_CHARS) {
        throw new InvalidArgumentException('Each line needs text of at most ' . SilentLineVoice::MAX_LINE_CHARS . ' characters.');
    }

    return ['speaker_rid' => $rid->value, 'text' => $text];
}

/**
 * Sends the 202 answer and closes the connection, so the game is not kept waiting while lines are made.
 *
 * @param array<string, mixed> $answer
 */
function sendSilentVoiceAccepted(array $answer): void
{
    $response = json_encode(['type' => 'npc_voice.silent_prefetch.accepted'] + $answer, JSON_THROW_ON_ERROR);
    http_response_code(202);
    header('Content-Type: application/json; charset=utf-8');
    header('Connection: close');
    header('Content-Length: ' . strlen($response));
    echo $response;
    flush();
}
