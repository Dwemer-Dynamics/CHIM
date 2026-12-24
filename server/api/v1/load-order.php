<?php

/**
 * Receives the game's load order (its .esm, .esp and .esl files) from the DLL and stores it as the active one.
 *
 * The DLL sends it when the game starts or the session changes, before any
 * runtime ID that depends on it. Runtime IDs that arrive earlier resolve as
 * unknown_plugin_prefix instead of being guessed.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;

require_once __DIR__ . '/../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1048576) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }

    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'load_order') {
        throw new InvalidArgumentException('The request type must be load_order.');
    }

    Database::boot();
    $stored = (new LoadOrderSynchronizer())->synchronize(
        $input['game_files'] ?? null,
        new DateTimeImmutable('now', new DateTimeZone('UTC'))
    );
    Logger::log(Logger::INFO, 'LoadOrder', "Stored a load order of {$stored} game files.");

    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['type' => 'load_order.synchronized', 'game_files' => $stored], JSON_THROW_ON_ERROR);
} catch (JsonException|InvalidArgumentException $exception) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'LoadOrder', $exception->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Service unavailable'], JSON_THROW_ON_ERROR);
}
