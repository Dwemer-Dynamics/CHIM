<?php

/**
 * Lets the configuration UI hear a saved TTS connector with a voice the user types.
 *
 * POST /api/v1/tts/connector-test with {"connector_id": N, "voice_id": "...",
 *      "text": "..."} speaks one line and answers the WAV audio itself
 *      (audio/wav), never a URL. voice_id may be empty, which asks for the
 *      provider default. The connector is loaded by ID from storage; the body
 *      cannot carry a URL, key or any other field.
 *
 * Answered only for a user the web server logged in or a browser on this
 * machine (LocalAccess). The POST must also come from the UI page with
 * X-Chim-Request: voice-preview (VoicePreview::refusal()). api/index.php
 * dispatches this script before plugins. This script requires Content-Length
 * and bounds the body before reading it. Each
 * POST is a new, possibly paid, provider call. There is no GET. Failures
 * answer {"error", "code"} with fixed text; details are logged.
 * See VoicePreview::auditionConfigured() and api/v1/tts/README.md.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\CharacterManager\VoicePreview;

require_once __DIR__ . '/../../../vendor/autoload.php';

// A test the browser stops waiting for still finishes, so its audio file is always removed.
ignore_user_abort(true);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $method = $method ?? 'GET';
    $refusal = VoicePreview::refusal($_SERVER, $method === 'POST' ? 'POST' : 'GET');
    if ($refusal !== null) {
        throw new DomainException($refusal);
    }
    if ($method !== 'POST') {
        throw new DomainException('method_not_allowed');
    }
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if (!ctype_digit($declaredLength)) {
        throw new DomainException('length_required');
    }
    if ((int) $declaredLength > VoicePreview::MAX_BODY_BYTES) {
        throw new DomainException('too_large');
    }
    RequestBody::limit(VoicePreview::MAX_BODY_BYTES);
    $body = RequestBody::read();
    $input = VoicePreview::readConnectorTestInput($body === false ? '' : $body);

    Database::boot();
    $connector = TtsConnector::findById($input['connector_id']) ?? throw new DomainException('connector_missing');
    $audio = (new VoicePreview())->auditionConfigured($connector, $input['voice_id'], $input['text']);
    http_response_code(200);
    header('Content-Type: audio/wav');
    header('Content-Length: ' . strlen($audio));
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $audio;
} catch (DomainException $exception) {
    // Only codes of the fixed table are shown; anything else is reported as unavailable.
    $code = isset(VoicePreview::CONNECTOR_TEST_ERRORS[$exception->getMessage()]) ? $exception->getMessage() : 'unavailable';
    if ($code !== $exception->getMessage()) {
        Logger::log(Logger::ERROR, 'ConnectorTestApi', get_class($exception));
    }
    if ($code === 'method_not_allowed') {
        header('Allow: POST');
    }
    [$status, $error] = VoicePreview::CONNECTOR_TEST_ERRORS[$code];
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'ConnectorTestApi', get_class($exception));
    [$status, $error] = VoicePreview::CONNECTOR_TEST_ERRORS['unavailable'];
    sendJsonResponse($status, ['error' => $error, 'code' => 'unavailable']);
}
