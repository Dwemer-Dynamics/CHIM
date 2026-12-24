<?php

/**
 * Runs the fixed STT sample through one saved connector (POST /api/v1/speech/test).
 *
 * The body is exactly {"connector_id": <positive integer>}. The browser does
 * not send a URL, a key, a model or audio. The recording is the server's own
 * fixtures/stt-test.wav, and the answer on success is {"text": "..."} only.
 *
 * api/index.php requires this script before the plugin host is built, so
 * no plugin filter sees the request or its answer. The request must be
 * local (LocalAccess) and from a page of this server (SameOriginRequest with
 * X-Chim-Request: stt-test). It takes no query string, and a POST body is
 * refused before it is read when Content-Length is missing or above 256 bytes.
 * Those checks finish before the database is opened. The provider call, when
 * one is made, holds the same cache/stt.lock as speech transcription, so a
 * test and a transcription never run together. Failures answer {"error", "code"}
 * with fixed text. Logs keep the code or the exception class, never the body,
 * the transcript, a URL, a key or the exception text.
 *
 *   200  {"text": string}
 *   400  a query string, or a body that is not exactly that one integer
 *   403  not a local caller, or not sent by this server's page
 *   404  the connector id is not saved
 *   405  a method other than POST
 *   411, 413  no Content-Length, or a body over 256 bytes
 *   429  speech input is already running
 *   502  the provider failed
 *   503  the connector cannot be used, the sample is missing, or the server failed
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\SttConnector;
use Chim\Drivers\Stt\Exception\STTConfigurationException;
use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\STTWrapper;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;

require_once __DIR__ . '/../../../vendor/autoload.php';

// A test the browser stops waiting for still finishes, so the lock is always released here.
ignore_user_abort(true);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const STT_TEST_MARKER = 'stt-test';
const STT_TEST_MAX_BODY_BYTES = 256;
const STT_TEST_ERRORS = [
    'method_not_allowed' => [405, 'Method not allowed. Use POST.'],
    'forbidden' => [403, 'Open the authenticated configuration address and sign in to the web server, or use localhost on the server.'],
    'invalid_origin' => [403, 'Open the configuration page at this server\'s address, then run the test again.'],
    'invalid_query' => [400, 'This route accepts no query parameters.'],
    'length_required' => [411, 'Content-Length is required.'],
    'too_large' => [413, 'The request is too large.'],
    'invalid_input' => [400, 'Send only a JSON object with a positive connector_id.'],
    'unknown_connector' => [404, 'That STT connector is not saved.'],
    'not_configured' => [503, 'That STT connector cannot be used.'],
    'busy' => [429, 'Speech input is busy; try again.'],
    'provider_failed' => [502, 'The speech provider failed; try again.'],
    'fixture_unavailable' => [503, 'The STT test sample is not available on the server.'],
    'unavailable' => [503, 'STT tests are unavailable on the server right now.'],
];

/**
 * Answers one fixed refusal or failure by its code, with its status and fixed text only.
 */
function sendSttTestError(string $code): void
{
    [$status, $error] = STT_TEST_ERRORS[$code];
    if ($code === 'method_not_allowed') {
        header('Allow: POST');
    }
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
}

/**
 * Returns the refusal code of a request before its body is read or the database is opened, or null.
 *
 * @param array<string, mixed> $server The request's $_SERVER values.
 * @param array<mixed> $query The request's $_GET values.
 */
function sttTestRefusal(array $server, array $query, string $method): ?string
{
    if ($method !== 'POST') {
        return 'method_not_allowed';
    }
    if (!LocalAccess::allows($server)) {
        return 'forbidden';
    }
    if ($query !== [] || (string) ($server['QUERY_STRING'] ?? '') !== '') {
        return 'invalid_query';
    }
    if (!SameOriginRequest::check($server, STT_TEST_MARKER)) {
        return 'invalid_origin';
    }
    $declaredLength = (string) ($server['CONTENT_LENGTH'] ?? '');

    return match (true) {
        !ctype_digit($declaredLength) => 'length_required',
        (int) $declaredLength > STT_TEST_MAX_BODY_BYTES => 'too_large',
        default => null,
    };
}

/**
 * Reads the body as exactly {"connector_id": positive integer}, or returns a refusal code.
 *
 * Depth 2 keeps the value scalar. A list, an empty object, a string, zero, a
 * fraction or any other key (URL, key, model, audio) is refused.
 *
 * @return int|string The connector id, or a refusal code.
 */
function readSttTestConnectorId(string|false $body): int|string
{
    if ($body === false) {
        return 'invalid_input';
    }
    if (strlen($body) > STT_TEST_MAX_BODY_BYTES) {
        return 'too_large';
    }
    try {
        $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return 'invalid_input';
    }
    if (!is_array($input) || array_is_list($input) || count($input) !== 1 || !array_key_exists('connector_id', $input)) {
        return 'invalid_input';
    }
    $connectorId = $input['connector_id'];
    if (!is_int($connectorId) || $connectorId < 1 || $connectorId > 2147483647) {
        return 'invalid_input';
    }

    return $connectorId;
}

$method = $method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $refusal = sttTestRefusal($_SERVER, $_GET, $method);
    if ($refusal !== null) {
        sendSttTestError($refusal);
        return;
    }

    RequestBody::limit(STT_TEST_MAX_BODY_BYTES);
    $connectorId = readSttTestConnectorId(RequestBody::read());
    if (is_string($connectorId)) {
        sendSttTestError($connectorId);
        return;
    }

    Database::boot();
    $connector = SttConnector::findById($connectorId);
    if ($connector === null) {
        sendSttTestError('unknown_connector');
        return;
    }
    try {
        $stt = STTWrapper::fromConnector($connector);
    } catch (STTConfigurationException) {
        sendSttTestError('not_configured');
        return;
    }

    try {
        $text = $stt->transcribeTestSample();
    } catch (DomainException) {
        Logger::log(Logger::ERROR, 'SttTestApi', 'fixture_unavailable');
        sendSttTestError('fixture_unavailable');
        return;
    }

    if ($text === null) {
        sendSttTestError('busy');
        return;
    }
    try {
        sendJsonResponse(200, ['text' => $text]);
    } catch (JsonException) {
        Logger::log(Logger::ERROR, 'SttTestApi', 'provider_failed');
        sendSttTestError('provider_failed');
    }
} catch (STTException) {
    Logger::log(Logger::ERROR, 'SttTestApi', 'provider_failed');
    sendSttTestError('provider_failed');
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'SttTestApi', 'stt_test_failed (' . $exception::class . ')');
    sendSttTestError('unavailable');
}
