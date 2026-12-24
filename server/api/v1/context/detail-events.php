<?php

/**
 * Tells the game which small gameplay events to send, from the global context.detail_events.* settings.
 *
 * The game asks when it loads a save and keeps the answer until the next
 * load. See DetailEventPolicy for the answer. This route only reads settings.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\DetailEventPolicy;

require_once __DIR__ . '/../../../vendor/autoload.php';
header('Cache-Control: no-store');

try {
    Database::boot();
    sendJsonResponse(200, DetailEventPolicy::read(new ConfigManager()));
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'DetailEventsApi', 'Detail event policy failure (' . $error::class . ').');
    sendJsonResponse(503, ['error' => 'Detail event policy unavailable.']);
}
