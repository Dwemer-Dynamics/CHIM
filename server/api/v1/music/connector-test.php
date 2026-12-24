<?php

/** A paid audition is an explicit same-origin editor action on one saved record. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\Bard\BardSong;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (($method ?? '') !== 'POST' || !LocalAccess::allows($_SERVER) || !SameOriginRequest::check($_SERVER, 'music-test')) {
    http_response_code(403);
    return;
}
if (!ctype_digit((string) ($_SERVER['CONTENT_LENGTH'] ?? '')) || (int) $_SERVER['CONTENT_LENGTH'] > 1024) {
    http_response_code(400);
    return;
}
RequestBody::limit(1024);
$input = json_decode(RequestBody::read() ?: '', true, 4);
if (!is_array($input) || array_diff_key($input, ['connector_id' => true, 'voice_id' => true])
    || !is_int($input['connector_id'] ?? null) || $input['connector_id'] < 1
    || !is_string($input['voice_id'] ?? '') || !preg_match('/^[a-zA-Z0-9_-]{0,128}$/D', $input['voice_id'] ?? '')) {
    http_response_code(400);
    return;
}
try {
    Database::boot();
    $wav = BardSong::audition($input['connector_id'], $input['voice_id'] ?? '');
    header('Content-Type: audio/wav');
    header('Content-Length: ' . strlen($wav));
    echo $wav;
} catch (Throwable) {
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Sample unavailable. Check the saved connector, global keys, voice ID, cooldown and daily limit.']);
}
