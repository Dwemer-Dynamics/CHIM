<?php

/**
 * Stores one voice sample sent by the DLL's voice export, so TTS providers that speak from samples can use it.
 *
 * The body is {"type": "tts.voice_sample", "voice_id", "format", "audio",
 * "source_path"?, "reference_text"?}: the audio is the game file, base64
 * encoded. TTSWrapper converts it to WAV and keeps it under the voice name.
 * "keep_existing": true (the DLL's upload on NPC registration) replaces only
 * an automatic sample with a lower "auto_score"; otherwise the answer is
 * "tts.voice_sample.kept".
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Drivers\Tts\Audio\VoiceSampleConverter;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    // The largest game file plus its base64 growth and the JSON around it.
    $maxBodyBytes = intdiv(VoiceSampleConverter::MAX_INPUT_BYTES * 4, 3) + 65536;
    $body = RequestBody::read();
    if ($body === false || strlen($body) > $maxBodyBytes) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    // A dedicated background request keeps warming independent of uploads and dialogue.
    if (($input['type'] ?? null) === 'tts.warm_voice' && is_string($input['voice_id'] ?? null)) {
        Database::boot();
        $character = $input['character_id'] ?? null;
        $character = is_int($character) && $character > 0 ? $character : null;
        $stored = $character === null ? null : Npc::findVoiceId($character);
        $voice = trim((string) $stored) !== '' ? $stored : $input['voice_id'];
        $id = NpcVoice::connectorId($character);
        $connector = $id === null ? null : TtsConnector::findById($id);
        $warmed = $connector !== null && TTSWrapper::warmGameVoice($connector, $voice);
        sendJsonResponse(200, ['type' => 'tts.warm_voice', 'warmed' => $warmed]);
        return;
    }
    if (!is_array($input) || ($input['type'] ?? null) !== 'tts.voice_sample') {
        throw new InvalidArgumentException('The request type must be tts.voice_sample.');
    }
    foreach (['voice_id', 'format', 'audio'] as $field) {
        if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
            throw new InvalidArgumentException("The field \"{$field}\" must be a non-empty text.");
        }
    }
    foreach (['source_path' => 512, 'reference_text' => 2000] as $field => $maxLength) {
        if (isset($input[$field]) && (!is_string($input[$field]) || strlen($input[$field]) > $maxLength)) {
            throw new InvalidArgumentException("The field \"{$field}\" must be a text of at most {$maxLength} bytes.");
        }
    }
    $audio = base64_decode($input['audio'], true);
    if ($audio === false || $audio === '') {
        throw new InvalidArgumentException('The field "audio" must be base64 encoded audio.');
    }

    $details = array_filter(
        ['source_path' => $input['source_path'] ?? null, 'reference_text' => $input['reference_text'] ?? null],
        static fn (?string $value): bool => $value !== null && $value !== ''
    );
    if (isset($input['keep_existing']) && !is_bool($input['keep_existing'])) {
        throw new InvalidArgumentException('The field "keep_existing" must be true or false.');
    }
    $autoScore = $input['auto_score'] ?? 0;
    if ((!is_int($autoScore) && !is_float($autoScore)) || $autoScore < -100 || $autoScore > 1000) {
        throw new InvalidArgumentException('The field "auto_score" must be a number from -100 to 1000.');
    }
    $stored = TTSWrapper::storeVoiceSample(
        $input['voice_id'],
        $audio,
        $input['format'],
        $details,
        keepExisting: $input['keep_existing'] ?? false,
        autoScore: (float) $autoScore
    );
    unset($stored['path']);
    $type = ($stored['kept'] ?? false) ? 'tts.voice_sample.kept' : 'tts.voice_sample.stored';
    sendJsonResponse(200, ['type' => $type] + $stored);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (TTSException $exception) {
    // Conversion or disk problems on the server; TTSWrapper already logged the cause.
    sendJsonResponse(503, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'VoiceSampleApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
