<?php

/**
 * Lets the player preview, request and read Player diary entries, and read and save the Player diary settings.
 *
 * Every route is POST with a JSON object (PlayerDiaries):
 *   /api/v1/player-diary/preview        {"playthrough_id", "session_id"}
 *       the sources that would be sent, the connector's label and host, and
 *       the source_fingerprint of both; no provider is contacted.
 *   /api/v1/player-diary/request        {"playthrough_id", "session_id",
 *       "source_fingerprint", "operation_id", "consent": true}
 *       one call to the player's Diary Connector, or the entry
 *       already written for the same sources or operation.
 *   /api/v1/player-diary/entries        {"playthrough_id", "session_id", "limit"?}
 *   /api/v1/player-diary/settings       {"playthrough_id", "session_id"} the
 *       switches and standing consent of the loaded playthrough, and what the
 *       consent covers.
 *   /api/v1/player-diary/settings/save  {"playthrough_id", "session_id",
 *       "revision", "enabled", "after_sleep", "after_wait",
 *       "standing_consent" (true, false or "keep"), "consent_fingerprint"?}
 *
 * api/index.php requires this script before the plugin host is built, so
 * no plugin filter sees the sources, the entries or the answer. Every
 * route answers any browser that reaches the server and needs a page of this server
 * (SameOriginRequest with X-Chim-Request: player-diary), and declares a body
 * of at most 512 bytes; this is checked before the database is opened.
 * Closing the page does not stop a running request: the server finishes it
 * and frees the lock. Refusals and failures answer {"error", "code"} with
 * fixed text; no source, entry or provider message is ever repeated in them
 * or logged.
 *
 *   200  preview, entry (with "created"), entries, settings (save adds "changed")
 *   400  invalid_input, consent_required
 *   403  invalid_origin
 *   404  unknown_route
 *   405  method_not_allowed
 *   409  disabled, no_loaded_game, no_diary_connector, connector_unusable, no_sources, stale_source,
 *        stale_consent, stale_revision, busy, operation_reused, revoked, stale_load
 *   411, 413  length_required, too_large
 *   502  provider_failed (nothing stored; asking again is allowed)
 *   503  unavailable
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\Diary\PlayerDiaries;

require_once __DIR__ . '/../../../vendor/autoload.php';

// A request the page stops waiting for still finishes, so its claim and lock are always released here.
ignore_user_abort(true);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const PLAYER_DIARY_MAX_BODY_BYTES = 512;
const PLAYER_DIARY_ACTIONS = [
    'player-diary/preview' => 'preview',
    'player-diary/request' => 'submit',
    'player-diary/entries' => 'entries',
    'player-diary/settings' => 'settings',
    'player-diary/settings/save' => 'saveSettings',
];
const PLAYER_DIARY_ERRORS = [
    'method_not_allowed' => [405, 'Method not allowed. Use POST.'],
    'unknown_route' => [404, 'Unknown Player diary route.'],
    'forbidden' => [403, 'The server refused this request.'],
    'invalid_origin' => [403, 'The Player diary only accepts requests from this server\'s own pages.'],
    'length_required' => [411, 'Content-Length is required.'],
    'too_large' => [413, 'The request is too large.'],
    'invalid_input' => [400, 'Send only the JSON fields this Player diary route accepts.'],
    'consent_required' => [400, 'Confirm that these sources may be sent to the Diary Connector.'],
    'disabled' => [409, 'The Player diary is switched off.'],
    'no_loaded_game' => [409, 'This game is no longer the one loaded. Reload the page.'],
    'no_diary_connector' => [409, 'No Diary Connector is set. Choose the diary model in Global settings.'],
    'connector_unusable' => [409, 'The Diary Connector cannot write text.'],
    'no_sources' => [409, 'Your character has no conversation a diary may use yet.'],
    'stale_source' => [409, 'The sources, the Diary Connector or the settings changed after the preview. Preview again before sending.'],
    'stale_consent' => [409, 'The Diary Connector or what automatic entries send changed. Read the settings again before allowing them.'],
    'stale_revision' => [409, 'The Player diary settings were changed elsewhere. Read them again.'],
    'busy' => [409, 'Another Player diary request of this game is running. Wait for it to finish.'],
    'operation_reused' => [409, 'This request ID was already used. Preview again.'],
    'revoked' => [409, 'The Player diary settings or its Diary Connector changed while the entry was written. Nothing was kept.'],
    'stale_load' => [409, 'The game was saved or loaded while the entry was written. Nothing was kept; preview again.'],
    'provider_failed' => [502, 'The Diary Connector did not write a usable entry. Nothing was kept; you may try again.'],
    'unavailable' => [503, 'The Player diary is unavailable on the server right now.'],
];

/**
 * Answers one fixed refusal or failure by its code, with its status and fixed text only.
 */
function sendPlayerDiaryError(string $code): void
{
    [$status, $error] = PLAYER_DIARY_ERRORS[$code];
    if ($code === 'method_not_allowed') {
        header('Allow: POST');
    }
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
}

/**
 * Returns the refusal code of a request before its body is read or the database is opened, or null.
 *
 * @param array<string, mixed> $server The request's $_SERVER values.
 */
function playerDiaryRefusal(array $server, string $route, string $method): ?string
{
    if (!isset(PLAYER_DIARY_ACTIONS[$route])) {
        return 'unknown_route';
    }
    if ($method !== 'POST') {
        return 'method_not_allowed';
    }
    if (!LocalAccess::allows($server)) {
        return 'forbidden';
    }
    if (!SameOriginRequest::check($server, PlayerDiaries::MARKER)) {
        return 'invalid_origin';
    }
    $declaredLength = (string) ($server['CONTENT_LENGTH'] ?? '');

    return match (true) {
        !ctype_digit($declaredLength) => 'length_required',
        (int) $declaredLength > PLAYER_DIARY_MAX_BODY_BYTES => 'too_large',
        default => null,
    };
}

$method = $method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = $route ?? '';

try {
    $refusal = playerDiaryRefusal($_SERVER, $route, $method);
    if ($refusal !== null) {
        sendPlayerDiaryError($refusal);
        return;
    }
    RequestBody::limit(PLAYER_DIARY_MAX_BODY_BYTES);
    $body = RequestBody::read();
    if ($body === false || strlen($body) > PLAYER_DIARY_MAX_BODY_BYTES) {
        sendPlayerDiaryError($body === false ? 'invalid_input' : 'too_large');
        return;
    }
    try {
        $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        sendPlayerDiaryError('invalid_input');
        return;
    }
    if (!is_array($input) || ($input !== [] && array_is_list($input))) {
        sendPlayerDiaryError('invalid_input');
        return;
    }

    Database::boot();
    $action = PLAYER_DIARY_ACTIONS[$route];
    sendJsonResponse(200, (new PlayerDiaries())->{$action}($input));
} catch (InvalidArgumentException) {
    sendPlayerDiaryError('invalid_input');
} catch (DomainException $exception) {
    $code = $exception->getMessage();
    if (!isset(PLAYER_DIARY_ERRORS[$code])) {
        Logger::log(Logger::ERROR, 'PlayerDiaryApi', 'refused ' . $exception::class);
        $code = 'unavailable';
    }
    sendPlayerDiaryError($code);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PlayerDiaryApi', 'failed ' . $exception::class);
    sendPlayerDiaryError('unavailable');
}
