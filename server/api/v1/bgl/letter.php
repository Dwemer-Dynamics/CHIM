<?php

/**
 * Queues one Background Life letter from a roster NPC to the player.
 *
 * POST /api/v1/bgl/letter with {"playthrough_id": "<uuid>", "character_id": N}. The NPC must be on the
 * roster and have Send Letters on (bgl.letters, per NPC, on when unset).
 * The bgl-life worker writes the letter on its next pass, within
 * the LLM budget. The letter is stored for the player and is not delivered
 * in the game. A second request while one is pending returns that task. A
 * pending Run now is a different task.
 *
 * api/index.php requires this script before the plugin host is built, so
 * no plugin sees the character id or the answer. The query, the method,
 * the same-origin marker and the small body are refused before the database
 * is opened. Requires local access and X-Chim-Request: bgl-letter from a
 * page of this server (SameOriginRequest). A letter costs at most one
 * LLM call, within bgl.budget.calls_per_hour.
 *
 *   202  {"type": "bgl.letter.queued", "playthrough_id", "character_id", "task_id", "created"}
 *   400  a query string, or a malformed body
 *   403  {"error": "forbidden"|"invalid_origin"}
 *   405  a method other than POST
 *   409  {"error": "inactive_playthrough"|"not_on_roster"|"no_game_time"|"may_not_write"}
 *   411, 413  no Content-Length, or a body over 256 bytes
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\BglManager\BglManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const BGL_LETTER_MARKER = 'bgl-letter';
const BGL_LETTER_MAX_BODY_BYTES = 256;

/**
 * Returns the refusal of a request before its body is read or the database is opened, or null.
 *
 * Order: method, local access, same-origin marker, query, then the declared body size.
 *
 * @param array<string, mixed> $server The request's $_SERVER values.
 * @param array<mixed> $query The request's $_GET values.
 */
function bglLetterRefusal(array $server, array $query, string $method): ?array
{
    if ($method !== 'POST') {
        return [405, 'Use POST.'];
    }
    if (!LocalAccess::allows($server)) {
        return [403, 'forbidden'];
    }
    if (!SameOriginRequest::check($server, BGL_LETTER_MARKER)) {
        return [403, 'invalid_origin'];
    }
    if ($query !== [] || (string) ($server['QUERY_STRING'] ?? '') !== '') {
        return [400, 'This route accepts no query parameters.'];
    }
    $declaredLength = (string) ($server['CONTENT_LENGTH'] ?? '');
    if (!ctype_digit($declaredLength)) {
        return [411, 'Content-Length is required.'];
    }
    if ((int) $declaredLength > BGL_LETTER_MAX_BODY_BYTES) {
        return [413, 'The request is too large.'];
    }

    return null;
}

/**
 * Reads an explicit playthrough and character so a stale editor cannot queue across a load.
 *
 * @return array{playthrough_id: string, character_id: int}
 */
function bglLetterInput(string|false $body): array
{
    if ($body === false || strlen($body) > BGL_LETTER_MAX_BODY_BYTES) {
        throw new InvalidArgumentException($body === false
            ? 'The request body is missing or too large.'
            : 'The request is too large.');
    }
    $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    if (!is_array($input) || array_is_list($input) || count($input) !== 2
        || !is_string($input['playthrough_id'] ?? null)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $input['playthrough_id']) !== 1
        || !is_int($input['character_id'] ?? null)
        || $input['character_id'] < 1 || $input['character_id'] > 2147483647) {
        throw new InvalidArgumentException('The request must name one playthrough and one character.');
    }

    return $input;
}

$method = $method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $refusal = bglLetterRefusal($_SERVER, $_GET, $method);
    if ($refusal !== null) {
        if ($refusal[0] === 405) {
            header('Allow: POST');
        }
        sendJsonResponse($refusal[0], ['error' => $refusal[1]]);
        return;
    }
    RequestBody::limit(BGL_LETTER_MAX_BODY_BYTES);
    $input = bglLetterInput(RequestBody::read());
    $playthroughId = $input['playthrough_id'];
    $characterId = $input['character_id'];

    Database::boot();
    $outcome = Playthrough::withActivePlaythrough(
        $playthroughId,
        static fn (): array => BglManager::createDefault()->requestLetter($playthroughId, $characterId),
    );
    if (!isset($outcome['result'])) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    sendJsonResponse(202, ['type' => 'bgl.letter.queued', ...$input, ...$outcome['result']]);
} catch (JsonException|InvalidArgumentException $exception) {
    $status = $exception->getMessage() === 'The request is too large.' ? 413 : 400;
    sendJsonResponse($status, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    sendJsonResponse(409, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception::class);
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
