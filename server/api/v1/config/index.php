<?php

/**
 * Returns all effective global configuration values.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    Database::boot();
    sendJsonResponse(200, ['config' => (new ConfigManager())->all()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'ConfigApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
