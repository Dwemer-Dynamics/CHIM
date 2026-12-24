<?php

/**
 * Dialogue-menu player voice routes for the game (PlayerMenuVoice).
 *
 * api/routes.php sets $menuAction:
 * - "prefetch": POST player-voice/menu-prefetch with the visible choices. Answers 202 at once with the
 *   settings the game needs and each choice's state, then makes the missing lines in the background.
 * - "line": POST player-voice/menu-line with the clicked choice. Answers ready (audio_file), queued,
 *   missing or skipped; it never synthesizes, so it is safe on the game's ordered request queue.
 * - "cancel": POST player-voice/menu-cancel when the menu closes, so preparation stops before its next line.
 *
 * Every request names the game's current load session; the playthrough is taken from the server's
 * own active session, never from the request.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\CharacterManager\PlayerMenuVoice;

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
    $sessionId = menuVoiceUuid($input['session_id'] ?? null, 'session_id');

    Database::boot();
    $active = Playthrough::findActiveSession();
    if ($active === null || $active['session_id'] !== $sessionId) {
        // An old session's request is answered, never acted on.
        sendJsonResponse(409, ['error' => 'inactive_session']);
        return;
    }
    $playthroughId = $active['playthrough_id'];
    $voice = new PlayerMenuVoice();
    $settings = PlayerMenuVoice::settings();
    $timing = ['enabled' => $settings['enabled'], 'wait' => $settings['wait'], 'cold_wait_ms' => $settings['cold_wait_ms']];

    if ($menuAction === 'line') {
        $text = menuVoiceLine($input['text'] ?? null);
        sendJsonResponse(200, $timing + $voice->lookup($settings, $sessionId, $text, $playthroughId));
        return;
    }

    $chainId = menuVoiceUuid($input['chain_id'] ?? null, 'chain_id');
    if ($menuAction === 'cancel') {
        sendJsonResponse(200, ['cancelled' => $voice->cancel($sessionId, $chainId)]);
        return;
    }

    $lines = $input['lines'] ?? null;
    if (!is_array($lines) || !array_is_list($lines) || count($lines) > PlayerMenuVoice::MAX_LINES) {
        throw new InvalidArgumentException('The lines field must be a list of at most ' . PlayerMenuVoice::MAX_LINES . ' choices.');
    }
    $lines = array_map('menuVoiceLine', $lines);
    $plan = $voice->plan($settings, $lines, $playthroughId);
    $admitted = $plan['queue'] === [] ? null : $voice->admit($sessionId, $chainId, $plan['queue'], $plan['identity']);
    $answer = $timing + ['items' => $plan['items']];
    if ($admitted === PlayerMenuVoice::ADMIT_REFUSED) {
        // Too many prefetches this minute: queued choices are reported as missing instead.
        foreach ($answer['items'] as &$item) {
            if ($item['state'] === 'queued') {
                $item['state'] = 'missing';
            }
        }
        unset($item);
    }
    sendMenuVoiceAccepted($answer);
    // A live worker of the same chain takes merged lines itself; only a new claim starts one here.
    if ($admitted === PlayerMenuVoice::ADMIT_START) {
        ignore_user_abort(true);
        set_time_limit(300);
        $voice->prepare($sessionId, $chainId, $settings, $playthroughId);
    }
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PlayerMenuVoice', $exception->getMessage());
    if (!headers_sent()) {
        sendJsonResponse(503, ['error' => 'Service unavailable']);
    }
}

/**
 * Returns a request UUID in its canonical lowercase form.
 */
function menuVoiceUuid(mixed $value, string $field): string
{
    $uuid = is_string($value) ? strtolower(trim($value)) : '';
    if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid) !== 1) {
        throw new InvalidArgumentException("The {$field} field must be a UUID.");
    }

    return $uuid;
}

/**
 * Checks one choice as the menu shows it: a UTF-8 string of at most MAX_LINE_CHARS characters (may be blank).
 */
function menuVoiceLine(mixed $value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > PlayerMenuVoice::MAX_LINE_CHARS) {
        throw new InvalidArgumentException('Each choice must be text of at most ' . PlayerMenuVoice::MAX_LINE_CHARS . ' characters.');
    }

    return $value;
}

/**
 * Sends the 202 answer and closes the connection, so the game is not kept waiting while lines are made.
 *
 * @param array<string, mixed> $answer
 */
function sendMenuVoiceAccepted(array $answer): void
{
    $response = json_encode(['type' => 'player_voice.menu_prefetch.accepted'] + $answer, JSON_THROW_ON_ERROR);
    http_response_code(202);
    header('Content-Type: application/json; charset=utf-8');
    header('Connection: close');
    header('Content-Length: ' . strlen($response));
    echo $response;
    flush();
}
