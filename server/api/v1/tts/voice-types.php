<?php

/**
 * Keeps the game's voice type list and answers which of them still have no sample (Initialize CHIM).
 *
 * POST /api/v1/tts/voice-types takes {"type": "tts.voice_types", "voice_ids": [...], "final": bool, "unavailable"?: int}.
 * The game sends the list before its voice step, then again with final true once
 * the missing samples were sent; "unavailable" counts voice types it found no
 * sample for. The list is kept with the load order's fingerprint, so
 * init-status can tell when the voice step must run again.
 *
 *   200  {"type": "tts.voice_types", "voice_types", "missing": [...]}
 *   400  the body is not a valid list
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Location;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\LocationManager\LocationManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

// More voice types than any load order holds (the base game has a few hundred).
$maxVoiceTypes = 8192;

try {
    $body = RequestBody::read();
    $input = $body === false || strlen($body) > 1048576 ? null : json_decode($body, true, 4);
    $voiceIds = is_array($input) && ($input['type'] ?? null) === 'tts.voice_types' ? ($input['voice_ids'] ?? null) : null;
    $unavailable = $input['unavailable'] ?? 0;
    if (!is_array($voiceIds) || !array_is_list($voiceIds) || count($voiceIds) > $maxVoiceTypes
        || !is_bool($input['final'] ?? null) || !is_int($unavailable) || $unavailable < 0) {
        sendJsonResponse(400, ['error' => 'Send {"type": "tts.voice_types", "voice_ids": [...], "final": true|false}.']);
        return;
    }
    $normalized = [];
    foreach ($voiceIds as $voiceId) {
        if (!is_string($voiceId)) {
            sendJsonResponse(400, ['error' => 'Every voice ID must be a text.']);
            return;
        }
        try {
            $normalized[VoiceSampleCache::normalizeVoiceId($voiceId)] = true;
        } catch (InvalidArgumentException) {
            // A name that cannot be a sample file is left out; the game skips it too.
        }
    }
    $voiceIds = array_keys($normalized);
    sort($voiceIds, SORT_STRING);

    Database::boot();
    $cache = new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
    $cache->storeVoiceTypes([
        'voice_ids' => $voiceIds,
        'load_order_fingerprint' => LocationManager::loadOrderFingerprint(Location::loadedGameFileNames()),
        'complete' => $input['final'],
        'unavailable' => $unavailable,
        'updated_at' => gmdate('c'),
    ]);
    sendJsonResponse(200, ['type' => 'tts.voice_types', 'voice_types' => count($voiceIds), 'missing' => $cache->missing($voiceIds)]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'VoiceSampleApi', 'voice_types_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
