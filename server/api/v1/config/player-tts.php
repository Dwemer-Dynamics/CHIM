<?php

/**
 * Reads or updates the global PLAYER_TTS setting.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    Database::boot();
    $manager = new ConfigManager();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        sendJsonResponse(200, [
            'key' => ConfigManager::PLAYER_TTS,
            'value' => $manager->get(ConfigManager::PLAYER_TTS),
        ]);
        return;
    }

    $body = RequestBody::read();
    if ($body === false || strlen($body) > 65536) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input) || !array_key_exists('value', $input)) {
        throw new InvalidArgumentException('The request must contain a boolean value.');
    }

    $value = $manager->set(ConfigManager::PLAYER_TTS, $input['value']);
    sendJsonResponse(200, ['key' => ConfigManager::PLAYER_TTS, 'value' => $value]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'ConfigApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
