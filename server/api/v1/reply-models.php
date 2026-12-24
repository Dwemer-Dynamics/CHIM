<?php

/** Home's explicit batch test. Keep the single-model GET available to existing health clients. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\CharacterManager\ReplyModelTest;

require_once __DIR__ . '/../../vendor/autoload.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($method !== 'POST' || !SameOriginRequest::check($_SERVER, 'reply-models')) {
    http_response_code(403);
    return;
}
RequestBody::limit(2);
if ($_GET !== [] || RequestBody::read() !== '{}') {
    http_response_code(400);
    return;
}

// Share the connector editor's single live test slot across browsers.
$path = __DIR__ . '/../../cache/connector-test.lock';
$lock = @fopen($path, 'c') ?: @fopen($path, 'r');
try {
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB, $busy)) {
        http_response_code(!empty($busy) ? 429 : 503);
        return;
    }
    Database::boot();
    echo json_encode(ReplyModelTest::run(), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'ReplyModelTest', ['error' => $error::class]);
    http_response_code(503);
} finally {
    if ($lock) {
        fclose($lock);
    }
}
