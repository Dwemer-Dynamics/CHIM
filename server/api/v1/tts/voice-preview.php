<?php

/**
 * Lets the configuration UI inspect an NPC's saved voice and hear a short line spoken with it.
 *
 * GET  /api/v1/tts/voice-preview?character_id=N describes the saved connector,
 *      voice and voice filter, and the filters on offer, as JSON, without
 *      contacting the provider.
 * POST /api/v1/tts/voice-preview with {"character_id": N, "text": "..."} speaks
 *      the line with the saved voice filter and answers the WAV audio itself
 *      (audio/wav), never a URL. An optional "voice_filter_preset" auditions
 *      another filter for that preview only; nothing is saved.
 *
 * Both are answered only for a user the web server logged in or a browser on
 * any browser (LocalAccess is open), and a POST must also come from the UI page (see
 * SameOriginRequest); api/index.php checks this before any plugin sees the
 * request, and this script again (VoicePreview::refusal()). Each POST is a
 * new, possibly paid, provider call. Failures answer {"error", "code"} with
 * fixed text; details are logged. See VoicePreview and api/v1/tts/README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\CharacterManager\VoicePreview;

require_once __DIR__ . '/../../../vendor/autoload.php';

// A preview the browser stops waiting for still finishes, so its audio file is always removed.
ignore_user_abort(true);

try {
    $refusal = VoicePreview::refusal($_SERVER, $method ?? 'GET');
    if ($refusal !== null) {
        throw new DomainException($refusal);
    }
    if (($method ?? 'GET') === 'POST') {
        // api/index.php bounded the body before plugins ran; one a plugin replaced is checked by readInput().
        $body = RequestBody::read();
        $input = VoicePreview::readInput($body === false ? '' : $body);

        Database::boot();
        $audio = (new VoicePreview())->synthesize($input['character_id'], $input['text'], $input['voice_filter_preset']);
        http_response_code(200);
        header('Content-Type: audio/wav');
        header('Content-Length: ' . strlen($audio));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $audio;
        return;
    }

    $characterId = (string) ($_GET['character_id'] ?? '');
    if (preg_match('/^[1-9][0-9]{0,17}$/', $characterId) !== 1) {
        throw new DomainException('invalid_input');
    }
    Database::boot();
    header('Cache-Control: no-store');
    sendJsonResponse(200, (new VoicePreview())->describe((int) $characterId));
} catch (DomainException $exception) {
    // Only codes of the fixed table are shown; anything else is reported as unavailable.
    $code = isset(VoicePreview::ERRORS[$exception->getMessage()]) ? $exception->getMessage() : 'unavailable';
    if ($code !== $exception->getMessage()) {
        Logger::log(Logger::ERROR, 'VoicePreviewApi', $exception->getMessage());
    }
    [$status, $error] = VoicePreview::ERRORS[$code];
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'VoicePreviewApi', $exception->getMessage());
    [$status, $error] = VoicePreview::ERRORS['unavailable'];
    sendJsonResponse($status, ['error' => $error, 'code' => 'unavailable']);
}
