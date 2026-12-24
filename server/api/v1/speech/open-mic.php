<?php

/**
 * Answers GET /api/v1/speech/open-mic: the open mic settings the game listens with.
 *
 * The game reads this after the health check reports open_mic, and again after
 * its Settings window saves. It takes no query and no body. Every value is the
 * stored global setting or its default (ConfigManager::openMicSettings()); the
 * answer never contains audio, transcripts or connector details. stt_ready
 * tells whether a speech connector is chosen, so the game can say why open mic
 * stays quiet instead of recording takes the server would refuse with 503.
 *
 *   200  {"type": "speech.open_mic", "stt_ready": bool, "enabled": bool, "end_delay_ms": int,
 *         "min_speech_ms": int, "margin_db": int|null, "npc_voice_policy": "gate"|"barge_in",
 *         "pause_in_combat": bool, "loudness_speech_mode": bool, "device_id": string,
 *         "noise_floor_dbfs": float|null, "speech_level_dbfs": float|null, "max_per_minute": int}
 *   400  a query string
 *   405  a method other than GET
 *   503  the database could not be read
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
if ($method !== 'GET') {
    header('Allow: GET');
    sendJsonResponse(405, ['error' => 'Method not allowed']);
    return;
}
if ($_GET !== []) {
    sendJsonResponse(400, ['error' => 'This route takes no query.']);
    return;
}

try {
    Database::boot();
    $settings = ConfigManager::openMicSettings();
    $sttReady = (int) (new ConfigManager())->get(ConfigManager::STT_CONNECTOR_ID) > 0;
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SpeechOpenMicApi', get_class($exception));
    sendJsonResponse(503, ['error' => 'Service unavailable']);
    return;
}

sendJsonResponse(200, ['type' => 'speech.open_mic', 'stt_ready' => $sttReady] + $settings);
