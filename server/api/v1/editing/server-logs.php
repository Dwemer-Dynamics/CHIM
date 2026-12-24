<?php

/**
 * Serves GET /api/v1/edit/server-logs, a read-only page of retained diagnostic generations.
 *
 * The route is entered from api/v1/editing/index.php before the generic editor.
 * source selects one of the fixed diagnostic views or dedicated runtime logs.
 * component, when present, is one lowercase token. severity is one level or a
 * comma list. q, when present, is a bounded search of the event, reason,
 * redacted message and record ids. since bounds the read to a time range and
 * limit (1-500) caps the rows. cursor, when present, is the opaque value from a
 * previous page. The answer is {"items":[...],"next_cursor":null|string,"tail":string}
 * and is never cached. after=<tail> instead returns only the entries appended
 * since that answer, with a new tail and gap=true when some were skipped.
 * 403 denied, 409 refresh when a generation moved, 503 unavailable.
 * sources=a,b,... reads several sources in one answer ({"sources": {id: page}}) for the merged view;
 * see ServerLogReader::multi().
 * The reader does not create files and does not follow a path supplied by the client.
 * /server-logs/assist is the Diagnose assistant (server-logs-assist.php), behind the same access check.
 */
declare(strict_types=1);

use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\ServerLogExport;
use Chim\Lib\ServerLogFailure;
use Chim\Lib\ServerLogReader;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one server-log read. Every outcome is sent here; this does not throw.
 *
 * Access is checked first, then the path, the method, and the query. Only a
 * well-formed local GET reaches the reader.
 *
 * @param list<string> $key Path segments after /edit/server-logs.
 */
function handleServerLogRead(string $method, array $key): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'denied']);
        return;
    }
    if ($key === ['assist']) {
        require_once __DIR__ . '/server-logs-assist.php';
        handleServerLogAssist($method);
        return;
    }
    if ($key !== []) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }

    try {
        if (isset($_GET['discover']) && $_GET === ['discover' => '1']) {
            sendJsonResponse(200, ['sources' => ServerLogReader::discover()]);
            return;
        }
        if (($_GET['export'] ?? null) === '1' && array_diff(array_keys($_GET), ['export', 'id']) === []) {
            $id = $_GET['id'] ?? '';
            if (!is_string($id)) {
                throw new InvalidArgumentException('Invalid correlation ID.');
            }
            sendJsonResponse(200, ServerLogExport::collect($id));
            return;
        }
        if (isset($_GET['sources'])) {
            sendJsonResponse(200, ServerLogReader::multi($_GET));
            return;
        }
        $filters = ServerLogReader::parseQuery($_GET);
        sendJsonResponse(200, ServerLogReader::page(ServerLogReader::defaultDirectory($filters['source']), $filters));
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'invalid']);
    } catch (ServerLogFailure $failure) {
        sendJsonResponse($failure->reason() === ServerLogFailure::REFRESH ? 409 : 503, ['error' => $failure->reason()]);
    } catch (Throwable $exception) {
        // The exception text can quote a log line, so only the class is recorded.
        Logger::log(Logger::ERROR, 'EditApi', 'server_log_read_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The server log could not be read.']);
    }
}
