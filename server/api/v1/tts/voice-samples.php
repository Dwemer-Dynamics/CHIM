<?php

/**
 * Lists the voice samples the server keeps, with where each one came from.
 */
declare(strict_types=1);

use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Lib\Logger;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $samples = (new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory()))->list();
    sendJsonResponse(200, ['voice_samples' => $samples, 'count' => count($samples)]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'VoiceSampleApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
