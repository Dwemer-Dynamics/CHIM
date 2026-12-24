<?php

/**
 * Stores a letter the player writes to a Background Life NPC; the courier collects it and the NPC answers later.
 *
 * POST /api/v1/bgl/letter/write with {"playthrough_id": "<uuid>", "character_id": N, "body": "...",
 * "in_reply_to": M} (in_reply_to optional: a letter that NPC wrote to the player). The NPC must be on the
 * roster. Only one letter to an NPC may wait for the courier at a time, and bgl.courier.daily_limit caps the
 * letters of one game day. The bgl-letters worker sends the game's courier on its next pass; the letter
 * reaches the NPC bgl.courier.delay_hours game hours after the courier took it. See
 * managers/BglManager/README.md.
 *
 * api/index.php requires this script before the plugin host is built, so no plugin sees the letter.
 * The query, the method, the same-origin marker and the body size are refused before the database is
 * opened. Requires local access and X-Chim-Request: bgl-letter-write from a page of this server.
 *
 *   201  {"type": "bgl.letter.written", "playthrough_id", "character_id", "letter_id", "title", "fee", "delay_hours"}
 *   400  a query string, a malformed body, an empty or too long letter, or a bad in_reply_to
 *   403  {"error": "forbidden"|"invalid_origin"}
 *   405  a method other than POST
 *   409  {"error": "inactive_playthrough"|"not_on_roster"|"no_game_time"|"letter_pending"|"daily_limit"}
 *   411, 413  no Content-Length, or a body over 16 KiB
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\BglManager\BglLetters;
use Chim\Workers\BglLetters\BglLettersWorker;
use Chim\Workers\Supervisor\WorkerWake;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const BGL_LETTER_WRITE_MARKER = 'bgl-letter-write';
const BGL_LETTER_WRITE_MAX_BODY_BYTES = 16384;

/**
 * Returns the refusal of a request before its body is read or the database is opened, or null.
 *
 * Order: method, local access, same-origin marker, query, then the declared body size.
 *
 * @param array<string, mixed> $server The request's $_SERVER values.
 * @param array<mixed> $query The request's $_GET values.
 */
function bglLetterWriteRefusal(array $server, array $query, string $method): ?array
{
    if ($method !== 'POST') {
        return [405, 'Use POST.'];
    }
    if (!LocalAccess::allows($server)) {
        return [403, 'forbidden'];
    }
    if (!SameOriginRequest::check($server, BGL_LETTER_WRITE_MARKER)) {
        return [403, 'invalid_origin'];
    }
    if ($query !== [] || (string) ($server['QUERY_STRING'] ?? '') !== '') {
        return [400, 'This route accepts no query parameters.'];
    }
    $declaredLength = (string) ($server['CONTENT_LENGTH'] ?? '');
    if (!ctype_digit($declaredLength)) {
        return [411, 'Content-Length is required.'];
    }
    if ((int) $declaredLength > BGL_LETTER_WRITE_MAX_BODY_BYTES) {
        return [413, 'The request is too large.'];
    }

    return null;
}

/**
 * Reads the playthrough, the NPC, the letter and the optional letter it answers.
 *
 * @return array{playthrough_id: string, character_id: int, body: string, in_reply_to: ?int}
 */
function bglLetterWriteInput(string|false $body): array
{
    if ($body === false || strlen($body) > BGL_LETTER_WRITE_MAX_BODY_BYTES) {
        throw new InvalidArgumentException($body === false
            ? 'The request body is missing or too large.'
            : 'The request is too large.');
    }
    $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
    $reply = is_array($input) ? ($input['in_reply_to'] ?? null) : null;
    if (!is_array($input) || array_is_list($input)
        || array_diff(array_keys($input), ['playthrough_id', 'character_id', 'body', 'in_reply_to']) !== []
        || !is_string($input['playthrough_id'] ?? null)
        || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $input['playthrough_id']) !== 1
        || !is_int($input['character_id'] ?? null)
        || $input['character_id'] < 1 || $input['character_id'] > 2147483647
        || !is_string($input['body'] ?? null)
        || ($reply !== null && (!is_int($reply) || $reply < 1))) {
        throw new InvalidArgumentException('The request must name one playthrough, one character and the letter.');
    }

    return ['playthrough_id' => $input['playthrough_id'], 'character_id' => $input['character_id'],
        'body' => $input['body'], 'in_reply_to' => $reply];
}

$method = $method ?? ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $refusal = bglLetterWriteRefusal($_SERVER, $_GET, $method);
    if ($refusal !== null) {
        if ($refusal[0] === 405) {
            header('Allow: POST');
        }
        sendJsonResponse($refusal[0], ['error' => $refusal[1]]);
        return;
    }
    RequestBody::limit(BGL_LETTER_WRITE_MAX_BODY_BYTES);
    $input = bglLetterWriteInput(RequestBody::read());

    Database::boot();
    $outcome = Playthrough::withActivePlaythrough(
        $input['playthrough_id'],
        static fn (): array => (new BglLetters())->writeFromPlayer(
            $input['playthrough_id'],
            $input['character_id'],
            $input['body'],
            $input['in_reply_to'],
        ),
    );
    if (!isset($outcome['result'])) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    // The courier is sent at once, not at the worker's next idle check.
    (new WorkerWake())->signal(BglLettersWorker::NAME);
    sendJsonResponse(201, ['type' => 'bgl.letter.written', 'playthrough_id' => $input['playthrough_id'],
        'character_id' => $input['character_id'], ...$outcome['result']]);
} catch (JsonException|InvalidArgumentException $exception) {
    $status = $exception->getMessage() === 'The request is too large.' ? 413 : 400;
    sendJsonResponse($status, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    sendJsonResponse(409, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception::class);
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
