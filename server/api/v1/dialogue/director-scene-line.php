<?php

/**
 * Prepares the actions of one spoken Director scene line.
 *
 * The game posts this after that line was delivered. A skip or an interrupt
 * does not come here: dialogue.cancel already retires the open plan. The
 * repeat of a prepared line is answered from the stored message ids before
 * any hold is claimed or any action message is queued. The answer lists those
 * messages and does not wait for the game to carry them out. The spoken line
 * joins the history here, once, because the game sends no other report of it.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\DirectorScenePlan;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\DirectorSceneLine;
use Chim\Managers\ActionsManager\DirectorSceneScript;
use Chim\Managers\ActionsManager\RentRoomAction;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > DirectorSceneLine::MAX_BODY_BYTES) {
        throw new InvalidArgumentException('The Director scene line is missing or too large.');
    }
    $wire = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($wire)) {
        throw new InvalidArgumentException('Expected a completed Director scene line.');
    }
    $completion = DirectorSceneLine::parse($wire);
    $playthrough = $completion['playthrough_id'];
    $session = $completion['session_id'];
    $planId = $completion['plan_id'];
    Database::boot();
    $messages = MessageHandler::createDefault();
    $outcome = Playthrough::withActivePlaythrough($playthrough, static function () use (
        $completion, $playthrough, $session, $planId, $messages
    ): array {
        if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
            return ['http' => 409, 'error' => 'The Director scene is not the delivered plan for this load.'];
        }
        $locked = DirectorScenePlan::lockPublished($playthrough, $session, $planId);
        $planMessage = QueuedMessage::findById($completion['plan_message_id']);
        $requestId = $locked['request_id'] ?? null;
        $stored = $locked['document'] ?? null;
        $payload = $planMessage?->getPayload();
        $delivered = is_string($requestId) && is_array($stored) && $planMessage !== null
            && $planMessage->getMessageType() === DirectorSceneScript::MESSAGE_TYPE
            && $planMessage->getStatus() === MessageStatus::Delivered
            && $planMessage->getRequestId() === $requestId
            && is_array($payload)
            && ($payload['plan_id'] ?? null) === $planId
            && ($payload['chain_id'] ?? null) === $completion['chain_id']
            && ($completion['conversation_id'] ?? null) === ($stored['conversation_id'] ?? null)
            && ($payload['conversation_id'] ?? null) === ($stored['conversation_id'] ?? null)
            && DirectorSceneLine::matchesDelivered($stored, $payload, $completion);
        $request = is_string($requestId) ? DialogueRequest::findByRequestId($requestId) : null;
        if ($request === null || $request->getRequestId() !== $requestId) {
            return ['http' => 409, 'error' => 'The Director scene is not the delivered plan for this load.'];
        }
        // The boolean gates stay open. Preparation calls stillLive only for a selected
        // eligible action, after the exact line and repeat checks, and this callback is
        // already inside the dialogue lock. Each of those actions reads its own catalog
        // switch once here, so a disable that lands while this call waits is left out.
        $waitDispatch = null;
        $sleepDispatch = null;
        $prepared = DirectorSceneLine::preparation(
            $completion,
            is_array($stored) ? $stored : [],
            $delivered,
            true,
            $request->getGamets(),
            $request->getGametm(),
            $requestId,
            true,
            static function (string $action) use (
                $playthrough, $completion, $request, &$waitDispatch, &$sleepDispatch
            ): bool {
                if ($action === CompanionOrders::WAIT_ACTION) {
                    if ($waitDispatch === null) {
                        $waitDispatch = CompanionOrders::allowsDispatch();
                    }
                    if ($waitDispatch !== true) {
                        return false;
                    }
                } elseif ($action === CompanionOrders::SLEEP_ACTION) {
                    if ($sleepDispatch === null) {
                        $sleepDispatch = CompanionOrders::allowsSleepDispatch();
                    }
                    if ($sleepDispatch !== true) {
                        return false;
                    }
                }

                return DirectorSceneLine::stillAllowed(
                    $action,
                    $playthrough,
                    $completion['speaker_character_id'],
                    $request->getGamets()
                );
            },
            true,
        );
        if (($prepared['http'] ?? null) !== 200 || !is_array($stored) || !$planMessage instanceof QueuedMessage) {
            return $prepared;
        }
        if (($prepared['duplicate'] ?? false) === true) {
            return sceneLineAnswer($completion, true, $prepared['actions']);
        }
        $line = $stored['lines'][$completion['line_index'] - 1];
        $hearers = null;
        if (isset($stored['conversation_id'])) {
            // The recorder always includes the speaker and listener, even without optional hearers.
            $cast = array_column($stored['cast'], 'character_id', 'rid');
            foreach (['speaker', 'listener'] as $role) {
                $rid = $line[$role . '_rid'];
                if ($rid === null && $role === 'listener') {
                    continue; // Addressed to the player.
                }
                $id = $line[$role . '_character_id'];
                if (!isset($cast[$rid]) || $cast[$rid] !== $id || DialogueRechat::resolve($rid, $id) === null) {
                    return ['http' => 409, 'error' => 'The Director scene participants have changed.'];
                }
            }
            $hearers = [];
            $allowed = $cast + ($stored['nearby'] ?? []);
            unset($allowed[$line['speaker_rid']], $allowed[$line['listener_rid']]);
            foreach (array_unique(array_column($completion['hearers'] ?? [], 'rid')) as $rid) {
                if (isset($allowed[$rid]) && DialogueRechat::resolve($rid, $allowed[$rid]) !== null) {
                    $hearers[] = ['rid' => $rid];
                }
            }
        }
        // The repeat check has already returned. Reserve this line before any hold or queue write.
        $owned = MessageRequest::owned(
            $requestId,
            $planMessage->getRequestScope(),
            $planMessage->getRequestCreatedAt(),
            $planMessage->getRequestPayload()
        );
        $reserved = $stored;
        $reserved['completions'] = is_array($stored['completions'] ?? null) ? $stored['completions'] : [];
        $reserved['completions'][] = [
            'line' => $completion['line_index'],
            'speaker_rid' => $completion['speaker_rid'],
            'speaker_character_id' => $completion['speaker_character_id'],
            'actions' => [],
        ];
        if (!DirectorScenePlan::writePublished($playthrough, $session, $planId, $reserved)) {
            return ['http' => 409, 'error' => 'The Director scene is not the delivered plan for this load.'];
        }
        try {
            DialogueEventRecorder::createDefault()->recordSceneLine(
                $stored, $line, $requestId, $request->getGamets(), $request->getGametm(), $hearers
            );
        } catch (InvalidArgumentException $exception) {
            if ($hearers !== null) {
                throw $exception;
            }
            Logger::log(Logger::ERROR, 'DirectorSceneLine', 'Line not recorded: ' . $exception->getMessage());
        }
        $published = [];
        foreach ($prepared['actions'] as $action) {
            if (!is_array($action) || !is_string($action['action'] ?? null) || !is_array($action['payload'] ?? null)) {
                continue;
            }
            if ($action['action'] === RentRoomAction::ACTION) {
                $frozen = $action['payload']['result'][RentRoomAction::RESULT_FIELD][RentRoomAction::COST_FIELD] ?? null;
                $quote = is_int($frozen)
                    ? RentRoomAction::quoteFor(
                        ['action' => RentRoomAction::ACTION],
                        ['chain_id' => $completion['chain_id'], 'owner_rid' => $completion['speaker_rid']],
                        $completion['speaker_character_id'],
                        $frozen,
                    )
                    : null;
                if ($quote === null || ($action['payload']['result'][RentRoomAction::RESULT_FIELD] ?? null) !== $quote) {
                    continue;
                }
            }
            if (!DirectorSceneLine::claim($action['action'], $playthrough, $completion['speaker_character_id'], $request->getGamets())) {
                continue;
            }
            $envelope = $messages->enqueue($owned, DialogueActions::MESSAGE_TYPE);
            // The playback worker fetches these IDs in line order. A socket announcement
            // would race it for the single-use message.
            $envelope = $messages->complete($envelope->id, $action['payload'], notifyClients: false);
            $entry = ['action' => $action['action'], 'message_id' => $envelope->id];
            $target = $action['payload']['result'][$action['action']]['target_rid'] ?? null;
            if (is_string($target)) {
                $entry['target_rid'] = $target;
            }
            $published[] = $entry;
        }
        $reserved['completions'][array_key_last($reserved['completions'])]['actions'] = $published;
        if (!DirectorScenePlan::writePublished($playthrough, $session, $planId, $reserved)) {
            return ['http' => 409, 'error' => 'The Director scene is not the delivered plan for this load.'];
        }

        return sceneLineAnswer($completion, false, $published);
    }, serializeDialogue: true);
    if (($outcome['outcome'] ?? null) !== Playthrough::ACCEPTED) {
        sendJsonResponse(409, ['error' => 'The playthrough is not the active one; send save/loaded or save/created first.']);
        return;
    }
    $result = $outcome['result'];
    if (($result['http'] ?? null) !== 200) {
        sendJsonResponse(is_int($result['http'] ?? null) ? $result['http'] : 409, [
            'error' => is_string($result['error'] ?? null) ? $result['error'] : 'The Director scene line was not prepared.',
        ]);
        return;
    }
    sendJsonResponse(200, $result['body']);
} catch (JsonException|InvalidArgumentException $exception) {
    sendErrorResponse(400, $exception->getMessage());
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DirectorSceneLine', $exception->getMessage());
    sendErrorResponse(503, 'Director Mode is unavailable.');
}

/**
 * The answer the game uses to fetch the prepared action messages in order.
 *
 * @param array<string, mixed> $completion
 * @param list<array{action: string, message_id: int}> $actions
 * @return array<string, mixed>
 */
function sceneLineAnswer(array $completion, bool $duplicate, array $actions): array
{
    return [
        'http' => 200,
        'body' => [
            'type' => DirectorSceneLine::TYPE,
            'status' => 'prepared',
            'duplicate' => $duplicate,
            'plan_id' => $completion['plan_id'],
            'chain_id' => $completion['chain_id'],
            'playthrough_id' => $completion['playthrough_id'],
            'session_id' => $completion['session_id'],
            'plan_message_id' => $completion['plan_message_id'],
            'line_index' => $completion['line_index'],
            'speaker_rid' => $completion['speaker_rid'],
            'speaker_character_id' => $completion['speaker_character_id'],
            'actions' => $actions,
        ],
    ];
}
