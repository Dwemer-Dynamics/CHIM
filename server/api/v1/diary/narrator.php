<?php

/** Same-origin narrator diary actions run before plugins, with no-store responses and fixed errors. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\Diary\NarratorDiaries;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
if ($method !== 'POST') {
    header('Allow: POST');
    sendJsonResponse(405, ['error' => 'Use POST.']);
    return;
}
if (!SameOriginRequest::check($_SERVER, 'narrator-diary')) {
    sendJsonResponse(403, ['error' => 'Open the diary from CHIM.']);
    return;
}
$size = $_SERVER['CONTENT_LENGTH'] ?? '';
if (!ctype_digit($size) || (int) $size > 512) {
    sendJsonResponse(ctype_digit($size) ? 413 : 411, ['error' => 'Invalid diary request size.']);
    return;
}
try {
    RequestBody::limit(512);
    $raw = RequestBody::read();
    if ($raw === false || strlen($raw) > 512) {
        throw new InvalidArgumentException();
    }
    $input = json_decode($raw, true, 2, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input)) {
        throw new InvalidArgumentException();
    }
    Database::boot();
    sendJsonResponse(200, NarratorDiaries::handle(substr($route, strlen('narrator-diary/')), $input));
} catch (InvalidArgumentException | JsonException) {
    sendJsonResponse(400, ['error' => 'Invalid diary request.']);
} catch (DomainException $error) {
    $messages = [
        'no_loaded_game' => 'The loaded game changed. Reopen Diaries.',
        'stale_author' => 'The active narrator changed. Refresh the diary.',
        'disabled' => 'Enable diary writing for this narrator first.',
        'no_sources' => 'Have a conversation, complete a wait or sleep, or advance a quest first.',
        'already_written' => 'This narrator has already written about the latest events.',
        'no_diary_connector' => 'Choose a diary model in the narrator’s profile or Global settings.',
        'connector_unusable' => 'The selected diary model cannot write entries.',
        'busy' => 'A narrator is already writing. Refresh in a moment.',
        'stale_source' => 'The adventure or settings changed. Preview again.',
        'cancelled' => 'The game or narrator changed. No entry was saved.',
        'provider_failed' => 'The diary model did not return a usable entry. Try again.',
    ];
    $code = $error->getMessage();
    sendJsonResponse($code === 'provider_failed' ? 502 : 409, [
        'error' => $messages[$code] ?? 'Refresh the diary and try again.',
        'code' => isset($messages[$code]) ? $code : 'unavailable',
    ]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'NarratorDiary', 'Request failed ' . $error::class);
    sendJsonResponse(503, ['error' => 'Narrator diaries are unavailable.']);
}
