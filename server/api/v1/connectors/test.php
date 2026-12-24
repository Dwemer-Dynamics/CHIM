<?php

/**
 * Lists the global connector routes and runs one live test of a chosen route for the configuration UI.
 *
 * GET  /api/v1/connectors/test answers {"routes": [...]}: every fixed route
 *      with its saved assignment, readiness and revision
 *      (GlobalConnectorTest::status()). No provider is contacted.
 * GET  /api/v1/connectors/test?connector_id=N, and nothing else, answers the
 *      test availability and revision of that saved LLM connector
 *      (GlobalConnectorTest::connectorAvailability()). N is one positive
 *      integer up to 2147483647. No provider is contacted.
 *      Both GET answers carry "health" for each chat connector: its recent outcomes
 *      read from the request log (ConnectorHealth::summaries()), fixed words and
 *      counts only, or null for a route without a chat connector.
 * POST /api/v1/connectors/test with exactly {"route": "...", "revision": "..."}
 *      runs one short test of that route with its saved connector
 *      (GlobalConnectorTest::test()) and answers the fixed outcome. The browser
 *      never names a URL, provider, model, key or connector; anything but
 *      those two strings is refused. The vision.default route tests the saved
 *      ITT connector with the fixed sample image. Its success adds the
 *      bounded description as text. The description is never logged.
 *      Decisions use a typed question. Speech input transcribes a fixed sample.
 *      Voice tests synthesize a fixed phrase without playback. These checks also
 *      work for assigned connectors while a feature is off, without changing it.
 * POST /api/v1/connectors/test with exactly {"connector_id": N, "revision": "..."}
 *      runs one short test of that saved LLM connector
 *      (GlobalConnectorTest::testConnector()). N is a JSON integer, not a
 *      string. A URL, model, header, credential or any other key is refused.
 *
 * api/index.php requires this script before the plugin host is built, so
 * no plugin filter sees the request or its answer. Both methods need
 * LocalAccess. That is PHP's own REMOTE_USER and AUTH_TYPE, both set by the
 * web server after it authenticates the user, or else a direct loopback
 * connection: the TCP peer and the Host header are loopback, and no
 * forwarding header is present. A header the client sends cannot grant this.
 * A POST must also come from a page of this server (SameOriginRequest with
 * X-Chim-Request: connector-test): same scheme, host and port as this
 * request, the path ignored. It must declare a body of at most 256 bytes.
 * Those checks run before the database is opened. One test runs at a time
 * per installation, under cache/connector-test.lock. The vision test also
 * takes cache/itt.lock without waiting. Failures answer {"error", "code"}
 * with fixed text and log only a fixed event or the exception class, never
 * the body, keys, provider output or exception text.
 *
 *   200  the route list, one connector's availability, or a test outcome
 *        (success, rejected, timeout, failure, not_ready, unsupported)
 *   400  a query other than connector_id, a connector_id that is not one positive
 *        integer, a body that is not exactly one of the two allowed objects, or a malformed revision
 *   403  neither a web-server-authenticated user nor a direct loopback
 *        connection, or not sent by this server's configuration page
 *   404  unknown route ID, or no saved LLM connector with that id
 *   405  a method other than GET or POST
 *   409  the route assignment or the saved connector changed after it was shown
 *   411, 413  no Content-Length, or a body over 256 bytes
 *   429  another connector test is running
 *   500, 503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\GlobalConnectorTest;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;

require_once __DIR__ . '/../../../vendor/autoload.php';

// A test the browser stops waiting for still finishes, so the lock is always released here.
ignore_user_abort(true);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const CONNECTOR_TEST_MARKER = 'connector-test';
const CONNECTOR_TEST_MAX_BODY_BYTES = 256;
const CONNECTOR_TEST_ID_MAX = 2147483647;
const CONNECTOR_TEST_ERRORS = [
    'method_not_allowed' => [405, 'Method not allowed. Use GET or POST.'],
    'forbidden' => [403, 'Open the authenticated configuration address and sign in to the web server, or use localhost on the server.'],
    'invalid_origin' => [403, 'Open the configuration page at this server\'s address, then run the test again.'],
    'invalid_query' => [400, 'This route accepts no query parameters.'],
    'invalid_connector_id' => [400, 'Supply connector_id as one positive integer.'],
    'length_required' => [411, 'Content-Length is required.'],
    'too_large' => [413, 'The request is too large.'],
    'invalid_input' => [400, 'Send only a JSON object with the route and revision strings shown in the route list, or the connector_id integer and revision shown for a saved LLM connector.'],
    'invalid_revision' => [400, 'Supply the revision shown with the route.'],
    'invalid_connector_revision' => [400, 'Supply the revision shown for this connector.'],
    'unknown_route' => [404, 'Unknown connector test route.'],
    'unknown_connector' => [404, 'Unknown LLM connector.'],
    'stale_revision' => [409, 'This assignment changed after it was shown. Reload the routes and try again.'],
    'stale_connector' => [409, 'This connector changed after it was shown. Reload it and try again.'],
    'busy' => [429, 'Another connector test is running. Try again when it finishes.'],
    'unavailable' => [503, 'Connector tests are unavailable on the server right now.'],
    'failed' => [500, 'The connector test could not be completed.'],
];

/**
 * Answers one fixed refusal or failure by its code, with its status and fixed text only.
 */
function sendConnectorTestError(string $code): void
{
    [$status, $error] = CONNECTOR_TEST_ERRORS[$code];
    if ($code === 'method_not_allowed') {
        header('Allow: GET, POST');
    }
    sendJsonResponse($status, ['error' => $error, 'code' => $code]);
}

/**
 * Returns the refusal code of a request before its body is read or the database is opened, or null.
 *
 * @param array<string, mixed> $server The request's $_SERVER values.
 * @param array<mixed> $query The request's $_GET values.
 */
function connectorTestRefusal(array $server, array $query, string $method): ?string
{
    if ($method !== 'GET' && $method !== 'POST') {
        return 'method_not_allowed';
    }
    if (!LocalAccess::allows($server)) {
        return 'forbidden';
    }
    if ($method === 'GET') {
        $target = connectorTestGetTarget($server, $query);

        return is_string($target) ? $target : null;
    }
    if ($query !== [] || (string) ($server['QUERY_STRING'] ?? '') !== '') {
        return 'invalid_query';
    }
    if (!SameOriginRequest::check($server, CONNECTOR_TEST_MARKER)) {
        return 'invalid_origin';
    }
    $declaredLength = (string) ($server['CONTENT_LENGTH'] ?? '');
    return match (true) {
        !ctype_digit($declaredLength) => 'length_required',
        (int) $declaredLength > CONNECTOR_TEST_MAX_BODY_BYTES => 'too_large',
        default => null,
    };
}

/**
 * Reads a GET as the route list or exactly one saved LLM connector id.
 *
 * The only accepted query is connector_id set to a canonical positive decimal
 * integer up to 2147483647, with no second parameter and no rewritten query
 * string. Any other query is refused before the database is opened.
 *
 * @param array<string, mixed> $server The request's $_SERVER values.
 * @param array<mixed> $query The request's $_GET values.
 * @return int|string|null The connector id, a refusal code, or null for the route list.
 */
function connectorTestGetTarget(array $server, array $query): int|string|null
{
    $queryString = (string) ($server['QUERY_STRING'] ?? '');
    if ($query === [] && $queryString === '') {
        return null;
    }
    if (count($query) !== 1 || !array_key_exists('connector_id', $query) || is_array($query['connector_id'])) {
        return 'invalid_query';
    }
    $raw = $query['connector_id'];
    if (!is_string($raw) || preg_match('/\A[1-9][0-9]{0,9}\z/', $raw) !== 1 || $queryString !== 'connector_id=' . $raw) {
        return 'invalid_connector_id';
    }
    $id = (int) $raw;
    if ((string) $id !== $raw || $id < 1 || $id > CONNECTOR_TEST_ID_MAX) {
        return 'invalid_connector_id';
    }

    return $id;
}

/**
 * Reads the POST body as exactly one of the two allowed objects, or returns a refusal code.
 *
 * Depth 2 keeps every value scalar. The route test is {"route", "revision"},
 * both strings. The saved-connector test is {"connector_id", "revision"} with
 * connector_id a JSON integer. A list, a batch, an empty object, a string id,
 * or any other key (URL, provider, model, header, credential) is refused.
 *
 * @return array{route: string, revision: string}|array{connector_id: int, revision: string}|string
 */
function readConnectorTestInput(string|false $body): array|string
{
    if ($body === false) {
        return 'invalid_input';
    }
    // A body a plugin replaced is not bounded by RequestBody::limit(), so its size is checked here too.
    if (strlen($body) > CONNECTOR_TEST_MAX_BODY_BYTES) {
        return 'too_large';
    }
    try {
        $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return 'invalid_input';
    }
    if (!is_array($input) || array_is_list($input) || count($input) !== 2 || !array_key_exists('revision', $input)
        || !is_string($input['revision'])
    ) {
        return 'invalid_input';
    }
    $routeTest = array_key_exists('route', $input);
    $connectorTest = array_key_exists('connector_id', $input);
    if ($routeTest === $connectorTest) {
        return 'invalid_input';
    }
    if ($routeTest) {
        if (!is_string($input['route']) || preg_match('/\A[a-z0-9._]{1,64}\z/', $input['route']) !== 1) {
            return 'invalid_input';
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $input['revision']) !== 1) {
            return 'invalid_revision';
        }

        return ['route' => $input['route'], 'revision' => $input['revision']];
    }
    if (!is_int($input['connector_id']) || $input['connector_id'] < 1 || $input['connector_id'] > CONNECTOR_TEST_ID_MAX) {
        return 'invalid_input';
    }
    if (preg_match('/\A[0-9a-f]{64}\z/', $input['revision']) !== 1) {
        return 'invalid_connector_revision';
    }

    return ['connector_id' => $input['connector_id'], 'revision' => $input['revision']];
}

/**
 * Runs one test while holding the installation's connector test lock, which is always released.
 *
 * The lock is non-blocking, so a second test is "busy" at once. The file is
 * opened without truncation; when another account created it and it is not
 * writable here, a read-only handle can still be locked. A lock this process
 * cannot use is "unavailable".
 *
 * @param callable(): array<string, mixed> $test
 * @return array<string, mixed>|string The test result, or a refusal code.
 */
function whileConnectorTestLocked(callable $test): array|string
{
    $lockFile = dirname(__DIR__, 3) . '/cache/connector-test.lock';
    $lock = @fopen($lockFile, 'c');
    if ($lock === false && is_file($lockFile)) {
        $lock = @fopen($lockFile, 'r');
    }
    if ($lock === false) {
        Logger::log(Logger::ERROR, 'ConnectorTestApi', 'lock_unavailable');
        return 'unavailable';
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB, $heldElsewhere)) {
            if ($heldElsewhere !== 1) {
                Logger::log(Logger::ERROR, 'ConnectorTestApi', 'lock_failed');
            }
            return $heldElsewhere === 1 ? 'busy' : 'unavailable';
        }
        try {
            return $test();
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        fclose($lock);
    }
}

$method = $method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $refusal = connectorTestRefusal($_SERVER, $_GET, $method);
    if ($refusal !== null) {
        sendConnectorTestError($refusal);
        return;
    }

    if ($method === 'GET') {
        $target = connectorTestGetTarget($_SERVER, $_GET);
        if (is_string($target)) {
            sendConnectorTestError($target);
            return;
        }
        Database::boot();
        $service = GlobalConnectorTest::createDefault();
        sendJsonResponse(200, $target === null
            ? ['routes' => $service->status()]
            : $service->connectorAvailability($target));
        return;
    }

    RequestBody::limit(CONNECTOR_TEST_MAX_BODY_BYTES);
    $input = readConnectorTestInput(RequestBody::read());
    if (is_string($input)) {
        sendConnectorTestError($input);
        return;
    }

    $result = whileConnectorTestLocked(static function () use ($input): array {
        Database::boot();
        $service = GlobalConnectorTest::createDefault();
        if (array_key_exists('connector_id', $input)) {
            return $service->testConnector($input['connector_id'], $input['revision']);
        }

        return $service->test($input['route'], $input['revision']);
    });
    if (is_string($result)) {
        sendConnectorTestError($result);
        return;
    }
    sendJsonResponse(200, $result);
} catch (EditError $exception) {
    // The service's refusals are answered by status with this script's own fixed text.
    $message = $exception->getMessage();
    $code = match ($exception->getStatus()) {
        400 => match ($message) {
            GlobalConnectorTest::CONNECTOR_ID => 'invalid_connector_id',
            GlobalConnectorTest::CONNECTOR_REVISION => 'invalid_connector_revision',
            default => 'invalid_revision',
        },
        404 => $message === GlobalConnectorTest::UNKNOWN_CONNECTOR ? 'unknown_connector' : 'unknown_route',
        409 => $message === GlobalConnectorTest::STALE_CONNECTOR ? 'stale_connector' : 'stale_revision',
        503 => 'unavailable',
        default => 'failed',
    };
    Logger::log(Logger::INFO, 'ConnectorTestApi', 'connector_test_refused (' . $code . ')');
    sendConnectorTestError($code);
} catch (Throwable $exception) {
    // Exception text can hold endpoints, keys or provider replies; only its class is logged.
    Logger::log(Logger::ERROR, 'ConnectorTestApi', 'connector_test_failed (' . $exception::class . ')');
    sendConnectorTestError('failed');
}
