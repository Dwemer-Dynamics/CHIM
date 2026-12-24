<?php

/**
 * Tells the game the smallest world pickup worth recording, from the global context.pickup_min_value setting.
 *
 * The game asks when it loads a save and keeps the answer until the next
 * load. The value is the minimum total base gold value of a picked-up stack;
 * 0 means every pickup counts. This route only reads the setting.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;

require_once __DIR__ . '/../../../vendor/autoload.php';
header('Cache-Control: no-store');

try {
    Database::boot();
    sendJsonResponse(200, [
        'type' => 'context.pickup_policy',
        'minimum_stack_value' => (int) (new ConfigManager())->get(ConfigManager::CONTEXT_PICKUP_MIN_VALUE),
    ]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'PickupPolicyApi', 'Pickup policy failure (' . $error::class . ').');
    sendJsonResponse(503, ['error' => 'Pickup policy unavailable.']);
}
