<?php

/**
 * Sends one schedule clock call and writes the outcome, for a test that has to connect another socket while it waits.
 */
declare(strict_types=1);

use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$url = $argv[1] ?? '';
$resultPath = $argv[2] ?? '';
$timeoutMs = (int) ($argv[3] ?? 0);
$playthroughId = $argv[4] ?? '';
$sessionId = $argv[5] ?? '';

try {
    $clock = (new ScheduleBroker(new GameRpcClient($url)))->clock($playthroughId, $sessionId, $timeoutMs);
    $payload = ['ok' => true, 'clock' => $clock];
} catch (Throwable $exception) {
    $payload = [
        'ok' => false,
        'type' => $exception::class,
        'message' => $exception->getMessage(),
        'notForwarded' => $exception instanceof GameRpcException ? $exception->notForwarded : null,
    ];
}

file_put_contents($resultPath, json_encode($payload, JSON_THROW_ON_ERROR));
