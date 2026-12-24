<?php

/**
 * Serves the in-game distro assistant for the CHIM plugin: assistant/game, assistant/audio and assistant/cancel.
 *
 * Like the private narrator, these plugin routes have no login (CHIM runs on the player's machine) and
 * are answered before the plugin host, so no plugin sees the player's words or the answer. Each
 * request must name the active playthrough and its current load session.
 *
 *   POST game   {playthrough_id, session_id, operation_id, text, source: typed|ptt, game_actions?: true, console?: true}
 *               202 {"status":"accepted"}; later a message of type "assistant" carries
 *               {operation_id, outcome, name, text, spoken, audio_token, action, console}. action is null, or one
 *               narrator action result (NarratorActions::published shape) the plugin runs as it presents the
 *               answer; it is offered only when the plugin sent game_actions true (health capability
 *               assistant_game_actions). console lists 0-20 Skyrim console commands the plugin runs in order with the
 *               answer; the tool is offered only when the plugin sent console true (health capability
 *               assistant_console). An exact retry of an operation answers 202 again without a second turn.
 *               The DwemerDistro assistant answers every turn (AssistantRelay, through the assistant worker).
 *               With progress true (health capability assistant_progress), a turn the DwemerDistro assistant has
 *               queued for a few seconds first sends one "assistant" message {operation_id, outcome: "waiting", name};
 *               the final message follows. A turn may take up to AssistantRelay::TURN_SECONDS.
 *   POST audio  {token} -> {audio: base64 WAV | null}
 *   POST cancel {playthrough_id, session_id, operation_id} -> {cancelled: bool}
 * 400 malformed, 409 {reason: busy|session|cancelled|failed}, 429 rate limited, 503.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\AssistantStore;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\AssistantManager\AssistantAudio;
use Chim\Managers\AssistantManager\AssistantRelay;
use Chim\Managers\AssistantManager\AssistantRunner;
use Chim\Managers\AssistantManager\AssistantSettings;
use Chim\Managers\MessageHandler\MessageHandler;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

const ASSISTANT_GAME_MAX_BODY = 16384;
const ASSISTANT_GAME_UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

/**
 * Answers one plugin request. Every outcome is sent here; this does not throw.
 */
function handleAssistantGame(string $method, string $route): void
{
    header('Cache-Control: no-store');
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'Method not allowed']);
        return;
    }
    RequestBody::limit(ASSISTANT_GAME_MAX_BODY);
    $raw = RequestBody::read();
    $input = is_string($raw) && strlen($raw) <= ASSISTANT_GAME_MAX_BODY ? json_decode($raw, true, 4) : null;
    if (!is_array($input) || array_is_list($input)) {
        sendJsonResponse(400, ['error' => 'Invalid assistant request']);
        return;
    }
    try {
        Database::boot();
        match ($route) {
            'assistant/game' => assistantGameTurn($input),
            'assistant/audio' => assistantGameAudio($input),
            'assistant/cancel' => assistantGameCancel($input),
            default => sendJsonResponse(404, ['error' => 'Not found']),
        };
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'Invalid assistant request']);
    } catch (DomainException $exception) {
        $reason = $exception->getMessage();
        sendJsonResponse($reason === 'rate_limited' ? 429 : 409, ['error' => 'Assistant unavailable', 'reason' => $reason]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'AssistantApi', 'game_request_failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'Service unavailable']);
    }
}

/**
 * Accepts a game turn, hands it to the DwemerDistro assistant and answers 202; the assistant worker completes
 * the "assistant" message.
 *
 * @param array<mixed> $input
 */
function assistantGameTurn(array $input): void
{
    $keys = ['playthrough_id', 'session_id', 'operation_id', 'text', 'source'];
    if (array_diff(array_keys($input), [...$keys, 'game_actions', 'console', 'progress']) !== [] || array_diff($keys, array_keys($input)) !== []) {
        throw new InvalidArgumentException();
    }
    [$playthrough, $session, $operation] = assistantGameIds($input);
    if (!in_array($input['source'], ['typed', 'ptt'], true) || !is_string($input['text']) || !is_bool($input['game_actions'] ?? false)
        || !is_bool($input['console'] ?? false) || !is_bool($input['progress'] ?? false)) {
        throw new InvalidArgumentException();
    }
    // Only a plugin that runs assistant game actions asks for them; an older plugin never gets one.
    $gameActions = ($input['game_actions'] ?? false) === true;
    $console = ($input['console'] ?? false) === true;
    // Only a plugin that shows a "waiting" notice asks for one (health capability assistant_progress).
    $progress = ($input['progress'] ?? false) === true;
    if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
        throw new DomainException('session');
    }
    // An exact retry of the same operation is acknowledged again while its turn is alive or done; its message is
    // completed once. A retry of a turn that failed or was cancelled gets a definite refusal instead of a silent wait.
    $existing = AssistantStore::turnByOperation($operation);
    if ($existing !== null) {
        assistantGameRetry($existing);
        return;
    }
    // The result message is queued first, so a turn is never accepted without a message to deliver it.
    $messages = MessageHandler::createDefault();
    $messageId = $messages->enqueue(
        $messages->createRequest('assistant:' . $playthrough),
        'assistant',
        new DateTimeImmutable('+' . (AssistantRelay::TURN_SECONDS + 60) . ' seconds')
    )->id;
    try {
        $conversation = AssistantStore::gameConversation($playthrough);
        $turnId = AssistantRunner::accept((string) $conversation['id'], 'game', $input['text'], (string) $input['source'], $operation, $session);
        // The DwemerDistro assistant answers; the assistant worker submits the turn and completes the message.
        AssistantRelay::queue($turnId, AssistantRunner::cleanText($input['text']),
            ['surface' => 'game', 'game_actions' => $gameActions, 'console' => $console, 'progress' => $progress], $messageId);
    } catch (UniqueConstraintViolationException) {
        // The same operation arrived twice at once; the other request owns the turn.
        assistantGameCancelMessage($messages, $messageId);
        sendJsonResponse(202, ['status' => 'accepted']);
        return;
    } catch (Throwable $exception) {
        assistantGameCancelMessage($messages, $messageId);
        throw $exception;
    }
    sendJsonResponse(202, ['status' => 'accepted']);
}

/**
 * Answers a retried operation by the state of its turn.
 *
 * @param array<string, mixed> $turn
 */
function assistantGameRetry(array $turn): void
{
    if (in_array($turn['state'], ['queued', 'running', 'completed'], true)) {
        sendJsonResponse(202, ['status' => 'accepted']);
        return;
    }
    sendJsonResponse(409, ['error' => 'Assistant unavailable', 'reason' => $turn['state'] === 'cancelled' ? 'cancelled' : 'failed']);
}

/**
 * Cancels a queued result message that no turn will complete; a failure is only logged.
 */
function assistantGameCancelMessage(MessageHandler $messages, int $messageId): void
{
    try {
        $messages->cancel($messageId);
    } catch (Throwable $exception) {
        Logger::log(Logger::WARN, 'AssistantApi', 'game_message_cancel_failed (' . $exception::class . ')');
    }
}

/**
 * Answers a rendered WAV by its token.
 *
 * @param array<mixed> $input
 */
function assistantGameAudio(array $input): void
{
    if (array_keys($input) !== ['token'] || !is_string($input['token'])) {
        throw new InvalidArgumentException();
    }
    sendJsonResponse(200, ['audio' => AssistantAudio::read($input['token'])]);
}

/**
 * Cancels the turn of an operation of this load; idempotent.
 *
 * @param array<mixed> $input
 */
function assistantGameCancel(array $input): void
{
    $keys = ['playthrough_id', 'session_id', 'operation_id'];
    if (array_diff(array_keys($input), $keys) !== [] || array_diff($keys, array_keys($input)) !== []) {
        throw new InvalidArgumentException();
    }
    [, $session, $operation] = assistantGameIds($input);
    $turn = AssistantStore::turnByOperation($operation);
    $cancelled = $turn !== null && $turn['session_id'] === $session && AssistantRunner::cancel((string) $turn['id']);
    // No request waits to complete the turn's message, so it is closed here.
    $messageId = $cancelled && is_string($turn['data'] ?? null) ? (json_decode($turn['data'], true)['message_id'] ?? null) : null;
    if (is_int($messageId)) {
        try {
            MessageHandler::createDefault()->complete($messageId, ['operation_id' => $operation, 'outcome' => 'cancelled', 'name' => AssistantSettings::DEFAULT_NAME,
                'text' => '', 'spoken' => '', 'audio_token' => null, 'action' => null, 'console' => []]);
        } catch (Throwable) {
            Logger::log(Logger::WARN, 'AssistantApi', 'game_cancel_notification_failed');
        }
    }
    sendJsonResponse(200, ['cancelled' => $cancelled]);
}

/**
 * Returns the three ids, each a lowercase UUID.
 *
 * @param array<mixed> $input
 * @return array{0: string, 1: string, 2: string}
 */
function assistantGameIds(array $input): array
{
    $ids = [];
    foreach (['playthrough_id', 'session_id', 'operation_id'] as $key) {
        $value = $input[$key] ?? null;
        if (!is_string($value) || preg_match(ASSISTANT_GAME_UUID, $value) !== 1) {
            throw new InvalidArgumentException();
        }
        $ids[] = $value;
    }

    return $ids;
}

handleAssistantGame($method, $route);
