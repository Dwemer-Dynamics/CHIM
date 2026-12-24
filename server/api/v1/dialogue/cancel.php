<?php

/**
 * Cancels the player's dialogue that the DLL has not received yet (dialogue.cancel).
 *
 * The rules live in DialogueCancelHandler: undelivered queue messages of the
 * player's scopes are cancelled, together with their pending NPC reply
 * events; delivered messages and spoken lines are left as they are.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\NpcGreetingDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\DirectorScenePlan;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\BookManager\CompanionReading;
use Chim\Managers\ContextManager\CombatBarkDialogue;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\NpcGreetingDialogue;
use Chim\Managers\ContextManager\DialogueCancelHandler;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\DialogueCancelResult;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 16384) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    // Every later application log line of this request carries the game's request ID.
    \Chim\Lib\Logger::setRequestId(is_array($input) && is_string($input['request_id'] ?? null) ? $input['request_id'] : null);
    $cancel = DialogueCancelHandler::validate($input);
    // A greeting cancel names one chain and the ready session. Any other value of its flag, or another only-flag, is refused.
    if (array_key_exists(NpcGreetingDialogue::CANCEL_FLAG, $input)) {
        if ($input[NpcGreetingDialogue::CANCEL_FLAG] !== true || array_key_exists('rechat_only', $input)
            || array_key_exists(CombatBarkDialogue::CANCEL_FLAG, $input)
            || ($input['companion_comment_only'] ?? false) === true) {
            throw new InvalidArgumentException('Cancelling an NPC greeting requires npc_greeting_only true and nothing else.');
        }
        $target = NpcGreetingDialogue::cancelTarget($cancel, $input);
        Database::boot();
        $cancelled = NpcGreetingDialogue::createDefault()->cancel($cancel['playthrough_id'], $target['chain_id'], $target['session_id']);
        if ($cancelled === null) {
            sendJsonResponse(409, ['error' => 'inactive_playthrough']);
            return;
        }
        sendJsonResponse(200, ['type' => 'dialogue.cancelled', 'cancelled' => $cancelled]);
        return;
    }
    // A bark cancel names one chain and session and reaches nothing else; any other value of its flag is refused.
    if (array_key_exists(CombatBarkDialogue::CANCEL_FLAG, $input)) {
        if ($input[CombatBarkDialogue::CANCEL_FLAG] !== true || array_key_exists('rechat_only', $input)) {
            throw new InvalidArgumentException('Cancelling a combat bark requires combat_bark_only true and nothing else.');
        }
        $target = CombatBarkDialogue::cancelTarget($cancel, $input);
        Database::boot();
        $cancelled = CombatBarkDialogue::createDefault()->cancel($cancel['playthrough_id'], $target['chain_id'], $target['session_id']);
        if ($cancelled === null) {
            sendJsonResponse(409, ['error' => 'inactive_playthrough']);
            return;
        }
        sendJsonResponse(200, ['type' => 'dialogue.cancelled', 'cancelled' => $cancelled]);
        return;
    }
    if (($input['companion_comment_only'] ?? false) === true) {
        $session = $input['session_id'] ?? null;
        $chain = $cancel['chain_id'] ?? null;
        $uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
        if (!is_string($session) || !is_string($chain) || preg_match($uuid, $session) !== 1 || preg_match($uuid, $chain) !== 1
            || isset($cancel['request_id'])) {
            throw new InvalidArgumentException('Cancelling a companion comment requires its encounter and session.');
        }
        Database::boot();
        $playthrough = $cancel['playthrough_id'];
        $outcome = Playthrough::withActivePlaythrough($playthrough, static function () use ($chain, $playthrough, $session): int {
            $request = DialogueRequest::companionCommentRequestId($chain, $playthrough, $session);
            if ($request === null) {
                return 0;
            }
            $ids = MessageHandler::createDefault()->cancelInScopes(['companion_comment'], [$request]);
            NpcGreetingDAO::releaseUnconfirmed();
            DialogueRequest::markCancelled($request, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            if ($ids !== []) {
                ContextManager::createDefault()->cancelDialogueForMessages($ids, 'companion_comment_retired');
            }
            return count($ids);
        }, serializeDialogue: true);
        if (($outcome['outcome'] ?? null) !== Playthrough::ACCEPTED) {
            sendJsonResponse(409, ['error' => 'inactive_playthrough']);
            return;
        }
        sendJsonResponse(200, ['type' => 'dialogue.cancelled', 'cancelled' => $outcome['result']]);
        return;
    }
    $rechatOnly = ($input['rechat_only'] ?? false) === true;
    if ($rechatOnly && (!isset($cancel['chain_id']) || !is_string($input['session_id'] ?? null))) {
        throw new InvalidArgumentException('Closing Rechat requires its chain and session.');
    }

    Database::boot();
    $handler = DialogueCancelHandler::createDefault();
    $outcome = Playthrough::withActivePlaythrough($cancel['playthrough_id'], static function () use (
        $cancel, $input, $handler, $rechatOnly
    ) {
        if (isset($cancel['conversation_id'], $input['session_id']) && (!is_string($input['session_id'])
            || !Playthrough::companionCommentSessionMatches($cancel['playthrough_id'], $input['session_id']))) {
            return new DialogueCancelResult(409, ['error' => 'stale_rechat_session']);
        }
        $conversation = $cancel['conversation_id'] ?? null;
        $root = DialogueRequest::openRechat($cancel['chain_id'] ?? null, $conversation);
        if ($root !== null && $root['request_payload']['playthrough_id'] === $cancel['playthrough_id']
            && $conversation === $root['conversation_id']
            && (!isset($cancel['chain_id']) || $cancel['chain_id'] === $root['chain_id'])) {
            $requestId = $cancel['request_id'] ?? null;
            $request = $requestId === null ? null : DialogueRequest::findByRequestId($requestId);
            if ($requestId === null || $requestId === $root['request_id']
                || ($request?->getRequestPayload()['rechat_root'] ?? null) === $root['request_id']) {
                if ($root['request_payload']['session_id'] !== ($input['session_id'] ?? null)) {
                    return new DialogueCancelResult(409, ['error' => 'stale_rechat_session']);
                }
                if (isset($root['request_payload']['background_socket'])) {
                    DialogueRechat::retireBackground($root);
                } else {
                    DialogueRequest::setRechatOpen($root['request_id'], false);
                }
            }
        }
        if ($rechatOnly) {
            return new DialogueCancelResult(200, ['type' => 'dialogue.cancelled', 'cancelled' => 0]);
        }
        $sceneSession = is_string($input['session_id'] ?? null) ? strtolower(trim($input['session_id'])) : null;
        if ($sceneSession === null || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $sceneSession) !== 1) {
            $sceneSession = null;
        }
        DirectorScenePlan::retireOpen($cancel['playthrough_id'], $sceneSession, $cancel['chain_id'] ?? null, $cancel['request_id'] ?? null, $conversation);
        if (is_string($input['session_id'] ?? null)) {
            CompanionReading::cancel($cancel + ['session_id' => $input['session_id']], MessageHandler::createDefault());
        }

        return $handler->handle($input);
    }, serializeDialogue: true);
    $result = $outcome['result'] ?? new DialogueCancelResult(409, [
        'error' => 'The playthrough is not the active one; send save/loaded or save/created first.',
        'reason' => 'inactive_playthrough',
    ]);
    sendJsonResponse($result->status, $result->body);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DialogueCancelApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
