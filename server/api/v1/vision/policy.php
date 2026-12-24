<?php

/**
 * Tells the game whether it may capture frames in the background, and how often.
 *
 * The game asks before its first capture and from time to time. A server
 * without this route answers 404, which the game reads as "off".
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\VisionManager\BackgroundVision;

try {
    Database::boot();
    // perception_image tells the game whether, and how, it may take a picture of what an NPC sees (off, shared or blink).
    sendJsonResponse(200, (new BackgroundVision())->policy() + ['perception_image' => \Chim\Managers\VisionManager\NpcPerception::imageMode()]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'VisionPolicyApi', 'Vision policy failure (' . $error::class . ').');
    sendJsonResponse(503, ['error' => 'Vision service unavailable.']);
}
