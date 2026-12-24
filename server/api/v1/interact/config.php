<?php

/**
 * Tells the game whether Interact and its free-text box are on, and the bounds it applies.
 *
 * GET /api/v1/interact/config
 *
 * The game reads it after the handshake and on each load. It grants the
 * Interact power when enabled is true and removes it otherwise, hides the
 * describe box when freetext is false, uses max_range as its target reach
 * (0 keeps the activate reach) and max_steps as the plan size, and expects an
 * NPC reaction only when npc_reaction is true. The values are the Global
 * interact.* settings. The response is not cached.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');

try {
    Database::boot();
    $settings = (new ConfigManager())->getMany(
        ConfigManager::INTERACT_ENABLED,
        ConfigManager::INTERACT_FREETEXT,
        ConfigManager::INTERACT_MAX_RANGE,
        ConfigManager::INTERACT_MAX_STEPS,
        ConfigManager::INTERACT_NPC_REACTION
    );
    sendJsonResponse(200, [
        'type' => 'interact.config',
        'enabled' => $settings[ConfigManager::INTERACT_ENABLED] === true,
        'freetext' => $settings[ConfigManager::INTERACT_FREETEXT] === true,
        'max_range' => (int) $settings[ConfigManager::INTERACT_MAX_RANGE],
        'max_steps' => (int) $settings[ConfigManager::INTERACT_MAX_STEPS],
        'npc_reaction' => $settings[ConfigManager::INTERACT_NPC_REACTION] === true,
    ]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InteractConfig', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Interact settings are unavailable.']);
}
