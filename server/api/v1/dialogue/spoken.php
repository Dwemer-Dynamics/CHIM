<?php

/**
 * Records the game's playback report of an NPC reply (dialogue.spoken) on its context event.
 *
 * The rules live in DialogueSpokenHandler: spoken and interrupted lines
 * become spoken, skipped lines are cancelled, and reports for lines that are
 * no longer pending are answered without changing anything.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\CombatBarkDialogue;
use Chim\Managers\ContextManager\NpcGreetingDialogue;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\DialogueRechatChoice;
use Chim\Managers\ContextManager\PlaybackStatus;
use Chim\Managers\ContextManager\PlayerPresentationReceipt;
use Chim\Managers\BookManager\CompanionReading;
use Chim\Managers\ContextManager\DialogueSpokenHandler;
use Chim\Managers\ListenerManager\InlineNarrationReceipt;
use Chim\Managers\ContextManager\DialogueSpokenResult;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\PrivateThoughts\PrivateThoughts;
use Chim\Managers\QuestEngine\QuestDialogueOrigin;
use Chim\Managers\QuestEngine\QuestEvidence;
use Chim\Managers\QuestEngine\QuestProgression;


require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 16384) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    // Every later application log line of this request carries the game's request ID.
    \Chim\Lib\Logger::setRequestId(is_array($input) && is_string($input['request_id'] ?? null) ? $input['request_id'] : null);
    $receipt = DialogueSpokenHandler::validate($input);
    $completionReport = array_key_exists(DialogueRechatChoice::FIELD, $input);

    Database::boot();
    // A start receipt already settled this line. Its end only releases the ambient scheduling hold.
    if (array_key_exists('multichat_ended', $input)) {
        $session = $input['session_id'] ?? null;
        $applied = $input['multichat_ended'] === true && is_string($session)
            && Playthrough::companionCommentSessionMatches($receipt['playthrough_id'], $session)
            && ContextEvent::finishMultichatPlayback($receipt, $session);
        sendJsonResponse(200, ['type' => DialogueSpokenHandler::RECORDED, 'applied' => $applied]);
        return;
    }
    if (!$completionReport && array_key_exists('player_presentation', $input)) {
        $result = PlayerPresentationReceipt::record($input, $receipt);
        sendJsonResponse($result->status, $result->body);
        return;
    }
    // An NPC line may move a quest only with player-only advancement off, and only on the report the game sent:
    // its identity, bound in api/index.php before any plugin saw the body, must be unchanged here.
    $questReceipt = !$completionReport && ($questReceiptBinding ?? null) !== null && $questReceiptBinding === QuestDialogueOrigin::receipt($input)
        ? $questReceiptBinding : null;
    $quests = $questReceipt === null ? null : npcQuestProgression();
    $questEvidence = null;
    if (!$completionReport && CompanionReading::isPassage($receipt['message_id'])) {
        $status = 200;
        $body = ['type' => DialogueSpokenHandler::RECORDED];
    } else {
        $handler = DialogueSpokenHandler::createDefault();
        $receipt['session_id'] = is_string($input['session_id'] ?? null) ? $input['session_id'] : null;
        $reserved = null;
        // The socket check cannot hold the dialogue lock. Bind the answer back to this exact open root below.
        $candidate = DialogueRechat::root($receipt);
        $verifiedRoot = isset($candidate['request_payload']['background_socket'])
            && DialogueRechat::backgroundCurrent($candidate['request_payload']) ? $candidate['request_id'] : null;
        $response = Playthrough::withActivePlaythrough($receipt['playthrough_id'], static function () use (
            $handler, $input, $receipt, $quests, $questReceipt, $completionReport, $verifiedRoot, &$questEvidence, &$reserved
        ): array {
            $queued = QueuedMessage::findById($receipt['message_id']);
            $payload = $queued?->getPayload();
            // A bark's report settles only its own delivered line: never quest evidence, Rechat or a book.
            if ($queued?->getRequestScope() === CombatBarkDialogue::SCOPE) {
                if ($completionReport || !CombatBarkDialogue::receiptMatches($queued, $receipt)) {
                    return [new DialogueSpokenResult(409, ['error' => 'combat_bark_receipt_mismatch']), null, true];
                }

                return [$handler->handle($input), null, true];
            }
            if (!$completionReport && $queued?->getRequestScope() === 'companion_comment') {
                $origin = $queued->getRequestPayload();
                if ($queued->getStatus() !== MessageStatus::Delivered || $queued->getRequestId() !== $receipt['request_id']
                    || ($origin['playthrough_id'] ?? null) !== $receipt['playthrough_id']
                    || ($origin['chain_id'] ?? null) !== $receipt['chain_id'] || ($origin['session_id'] ?? null) !== $receipt['session_id']
                    || !is_string($receipt['session_id'])
                    || !Playthrough::companionCommentSessionMatches($receipt['playthrough_id'], $receipt['session_id'])) {
                    return [new DialogueSpokenResult(409, ['error' => 'companion_comment_receipt_mismatch']), null, true];
                }
                $result = $handler->handle($input);
                if (($origin['type'] ?? null) === NpcGreetingDialogue::TYPE && is_string($receipt['request_id']) && is_string($receipt['session_id'])) {
                    NpcGreetingDialogue::applyReceipt(
                        $receipt['request_id'],
                        $receipt['playthrough_id'],
                        $receipt['session_id'],
                        $receipt['status']->value
                    );
                }

                return [$result, null, true];
            }
            if (isset($payload['result']['rechat']) && ($queued->getStatus() !== MessageStatus::Delivered
                || $queued->getRequestId() !== $receipt['request_id']
                || ($payload['chain_id'] ?? null) !== $receipt['chain_id']
                || ($payload['session_id'] ?? null) !== $receipt['session_id'])) {
                return [new DialogueSpokenResult(409, ['error' => 'rechat_receipt_mismatch']), null];
            }
            $root = DialogueRechat::root($receipt);
            $segment = $root === null ? null : DialogueRechat::receiptSegment($receipt, $root);
            $hearers = null;
            if ($segment !== null && $receipt['status'] === PlaybackStatus::Spoken && isset($input['rechat_hearers'])) {
                $hearers = array_intersect_assoc(
                    DialogueRechat::audience($input['rechat_hearers']),
                    DialogueRechat::persistedAudience($receipt['request_id']) ?? []
                );
            }
            $background = isset($payload['result']['rechat']) && str_starts_with((string) $queued->getRequestScope(), 'cast:');
            if ($background && ($segment === null || $verifiedRoot !== $root['request_id'])) {
                return [new DialogueSpokenResult(200, ['type' => DialogueSpokenHandler::RECORDED, 'applied' => false]), null];
            }
            if ($completionReport) {
                // A finished-playback report is never a start receipt: it records nothing and is no quest
                // evidence. It names a next speaker only for a line that already advertised the
                // retired mode, and only the usual-order NPC. A forged report accepts no target.
                $advertised = is_array($segment) && ($segment['rechat']['completion'] ?? null) === true;
                $offer = $hearers === null || !$advertised ? null
                    : DialogueRechatChoice::reserve($receipt, $root, $segment, $input[DialogueRechatChoice::FIELD], $hearers);
                $chosen = $offer === null ? null : DialogueRechatChoice::settle(
                    $receipt, $offer, DialogueRechatChoice::usualSpeaker($offer)
                );
                $next = $chosen === null ? null : ['rid' => $chosen->rid, 'character_id' => $chosen->stableId];

                return [new DialogueSpokenResult(200, ['type' => DialogueSpokenHandler::RECORDED, 'applied' => false]), $next, false];
            }
            $narration = null;
            $trustedProof = null;
            $partReceipts = ($payload['result']['inline_narration_part_receipts'] ?? null) === true;
            if ($partReceipts) {
                if ($queued === null || $queued->getStatus() !== MessageStatus::Delivered
                    || $queued->getRequestId() !== $receipt['request_id']
                    || ($payload['origin_request_id'] ?? null) !== $receipt['request_id']
                    || ($payload['chain_id'] ?? null) !== $receipt['chain_id']
                    || ($payload['session_id'] ?? null) !== $receipt['session_id']
                    || !is_string($receipt['session_id']) || $receipt['session_id'] === '') {
                    return [new DialogueSpokenResult(409, ['error' => 'inline_narration_receipt_mismatch']), null];
                }
                $recorded = ContextEvent::findDialogueByMessageId($receipt['message_id']);
                if ($recorded === null
                    || $recorded->getPlaythroughId() !== $receipt['playthrough_id']
                    || ($receipt['request_id'] !== null && $recorded->getRequestId() !== $receipt['request_id'])) {
                    return [new DialogueSpokenResult(409, ['error' => 'inline_narration_receipt_mismatch']), null];
                }
                // A save or reload retires the line. A duplicate of a settled line changes nothing, even after its proof is removed.
                if (!Playthrough::companionCommentSessionMatches($receipt['playthrough_id'], $receipt['session_id'])
                    || $recorded->getDialogueStatus() !== 'pending') {
                    return [new DialogueSpokenResult(200, [
                        'type' => DialogueSpokenHandler::RECORDED,
                        'event_id' => (int) $recorded->getId(),
                        'dialogue_status' => $recorded->getDialogueStatus(),
                        'applied' => false,
                    ]), null];
                }
                $proof = $recorded->getContextMetadata()['inline_narration_proof'] ?? null;
                if (!is_array($proof)) {
                    return [new DialogueSpokenResult(409, ['error' => 'inline_narration_receipt_mismatch']), null];
                }
                $narration = InlineNarrationReceipt::decide($proof, $input['presentation_parts'] ?? null, [
                    'playthrough_id' => $receipt['playthrough_id'],
                    'request_id' => $receipt['request_id'],
                    'chain_id' => $receipt['chain_id'],
                    'session_id' => $receipt['session_id'],
                    'status' => $receipt['status']->value,
                ]);
                if ($narration['ok'] !== true) {
                    return [new DialogueSpokenResult(409, ['error' => 'inline_narration_receipt_mismatch']), null];
                }
                $trustedProof = $proof;
                if (isset($payload['result']['rechat'])) {
                    // Who actually heard this line, including after the exchange has closed. Missing or [] hears nobody.
                    $audience = DialogueRechat::persistedAudience($receipt['request_id']);
                    $reported = $input['rechat_hearers'] ?? null;
                    if (!is_array($audience) || !is_array($reported) || $reported === []) {
                        $hearers = [];
                    } else {
                        try {
                            $hearers = array_intersect_assoc(DialogueRechat::audience($reported), $audience);
                        } catch (InvalidArgumentException) {
                            $hearers = [];
                        }
                    }
                }
            }
            // A full direction-only segment stays in the exchange so a later spoken segment can still qualify.
            // Only a partial receipt is not a continuation.
            $advanceRechat = $narration === null || $narration['full'] === true;
            $playbackSession = $receipt['status'] === PlaybackStatus::Spoken && is_string($receipt['session_id'])
                && $queued?->getStatus() === MessageStatus::Delivered && $queued->getRequestId() === $receipt['request_id']
                && ($payload['chain_id'] ?? null) === $receipt['chain_id'] && ($payload['session_id'] ?? null) === $receipt['session_id']
                && Playthrough::companionCommentSessionMatches($receipt['playthrough_id'], $receipt['session_id'])
                && ($narration === null || ($narration['full'] === true && $narration['npc_speech'] === true)) ? $receipt['session_id'] : null;
            // A delivered line can still start after its root expired. This hold grants no continuation or hearers.
            $playing = $playbackSession !== null && ($input['multichat_playing'] ?? null) === true
                && isset($payload['result']['rechat'], $payload['conversation_id'])
                && $queued->getRequestScope() === 'player:' . $payload['conversation_id']
                && ($queued->getRequestPayload()['multichat'] ?? null) === true;
            $result = $narration === null
                ? $handler->handle($input, $hearers, $playbackSession, $playing, $background)
                : $handler->settleInlineNarration(
                    $receipt,
                    $narration['full'],
                    $narration['history'],
                    $hearers,
                    isset($payload['result']['rechat']) ? array_values(is_array($hearers) ? $hearers : []) : null,
                    $playbackSession,
                );
            // Only the first applied report of an ordinary direct reply to the player, read under this same lock, is quest evidence.
            if ($quests !== null && $result->status === 200 && ($result->body['applied'] ?? null) === true
                && is_int($result->body['event_id'] ?? null)) {
                $questEvidence = QuestDialogueOrigin::npcEvidence(
                    $questReceipt, $queued, $result->body, ContextEvent::find($result->body['event_id']), $trustedProof
                );
            }
            if ($background && ($result->body['applied'] ?? false) && $receipt['status'] === PlaybackStatus::Skipped) {
                // The client abandons this reply on a failed output. Later segments cannot become witnesses.
                DialogueRechat::retireBackground($root);
            }
            $nextActor = null;
            if ($segment !== null && ($result->body['applied'] ?? false) && !$advanceRechat) {
                DialogueRechat::close($receipt);
            } elseif ($segment !== null && ($result->body['applied'] ?? false)) {
                $parent = $receipt + ['parent_request_id' => $receipt['request_id']];
                // Nothing moves on until every line of the sealed reply is delivered and reported, whatever order the reports come in.
                // A report is sent when its line starts.
                $reply = $hearers === null ? ['state' => DialogueRechat::REPLY_FAILED] : DialogueRechat::reply($parent, $root);
                $state = $reply['state'];
                if ($state === DialogueRechat::REPLY_PLAYED && ($reply['ends_conversation'] ?? false)) {
                    // A reply already sealed as ending the exchange still closes it. No cooldown is recorded.
                    DialogueRechat::close($receipt);
                } elseif ($state === DialogueRechat::REPLY_PLAYED && ($reply['npc_speech'] ?? true) !== true) {
                    // Every sealed part was a direction. Nothing was spoken for a successor to answer.
                    DialogueRechat::close($receipt);
                } elseif ($state === DialogueRechat::REPLY_PLAYED && !DialogueRechat::isLastTurn($root, $segment['rechat']['ordinal'] ?? null)) {
                    if (ConfigManager::isDecisionTurnPolicy($root['request_payload']['turn_policy'] ?? null)) {
                        $reserved = DialogueRechatChoice::reserveTurn($receipt, $root, $reply);

                        return [$result, null, false];
                    }
                    $next = DialogueRechat::next($parent, $root, $reply);
                    if ($next === null) {
                        // The reply's last line found nobody to answer it, such as a follow-up spoken to the player.
                        DialogueRechat::close($receipt);
                    } elseif (($segment['rechat']['completion'] ?? null) !== true) {
                        // A line that already advertised finished-playback waits for that report. Fresh lines do not.
                        $nextActor = ['rid' => $next['actor']->rid, 'character_id' => $next['actor']->stableId];
                    }
                } elseif ($state !== DialogueRechat::REPLY_WAITING) {
                    // An unqualified report, a reply that cannot qualify, or the last allowed turn with every line reported.
                    DialogueRechat::close($receipt);
                }
            }

            return [$result, $nextActor, false];
        }, serializeDialogue: true);
        [$result, $nextActor, $isCompanionComment] = ($response['result'] ?? [new DialogueSpokenResult(409, [
            'error' => 'The playthrough is not the active one; send save/loaded or save/created first.',
            'reason' => 'inactive_playthrough',
        ]), null]) + [2 => false];
        $status = $result->status;
        $body = $result->body;
        if ($reserved !== null && $status === 200) {
            // Never hold the dialogue lock over a connector request. Cancellation and load changes win.
            $decision = DialogueRechatChoice::decide($receipt, $reserved);
            $settled = Playthrough::withActivePlaythrough($receipt['playthrough_id'], static function () use (
                $receipt, $reserved, $decision
            ) {
                return DialogueRechatChoice::settle($receipt, $reserved, $decision['rid'], $decision);
            }, serializeDialogue: true);
            $actor = $settled['result'] ?? null;
            if ($actor !== null) {
                $nextActor = ['rid' => $actor->rid, 'character_id' => $actor->stableId];
            }
        }
        if ($nextActor !== null) {
            $body['rechat_next'] = $nextActor;
        }
    }
    $next = null;
    if (!$completionReport && !($isCompanionComment ?? false) && is_string($input['session_id'] ?? null)) {
        $receipt['session_id'] = $input['session_id'];
        $receipt['status'] = $receipt['status']->value;
        $messages = MessageHandler::createDefault();
        $next = CompanionReading::acceptReceipt($receipt, $messages);
    }
    // The timeline is captured now, before the answer is sent or filtered, so a save made meanwhile leaves the capture stale.
    $questCapture = $next === null && $questEvidence !== null ? prepareNpcQuestProgression($quests, $questEvidence) : null;
    if (!$completionReport && $status === 200 && ($body['type'] ?? null) === DialogueSpokenHandler::RECORDED) {
        if ($receipt['status'] === PlaybackStatus::Spoken && isset($body['event_id']) && is_int($body['event_id'])) {
            // Return the line's private thought once confirmed played, so the in-game Recent Context can show it inline.
            try {
                $thought = PrivateThoughts::forViewer($receipt['playthrough_id'], $body['event_id']);
                if ($thought !== null) {
                    header('Cache-Control: no-store');
                    $body['private_thought'] = $thought['text'];
                }
            } catch (Throwable $exception) {
                \Chim\Lib\SoftFailure::log('DialogueSpokenApi', 'Reading the private thought of a spoken line', $exception);
            }
        }
        DiagnosticEvents::record(DiagnosticEvents::DIALOGUE_RECEIPT, [
            'message_id' => $receipt['message_id'],
            'request_id' => $receipt['request_id'],
            'chain_id' => $receipt['chain_id'] ?? null,
            'session_id' => $receipt['session_id'] ?? null,
        ]);
    }

    if ($questCapture !== null) {
        // The answer is the ordinary one; the quest model runs only once the game's API worker is released.
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        releaseResponse(json_encode($body, JSON_THROW_ON_ERROR));
        runNpcQuestProgression($quests, $questEvidence, $questCapture);
    } elseif ($next === null) {
        sendJsonResponse($status, $body);
    } else {
        // The intro can be delivered even if ordinary context recording failed.
        // A matched book receipt is sufficient to continue in that case.
        if ($status !== 200) {
            $status = 200;
            $body = ['type' => DialogueSpokenHandler::RECORDED];
        }
        // A book may need TTS for its next passage. Release the game's API worker first.
        $response = json_encode($body, JSON_THROW_ON_ERROR);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($response));
        header('Connection: close');
        ignore_user_abort(true);
        echo $response;
        if (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
        try {
            CompanionReading::publish($receipt, $next, $messages);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'DialogueSpokenApi', 'Book continuation failed: ' . $exception::class);
        }
    }
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DialogueSpokenApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}

/**
 * Returns the quest service when an NPC line may move a quest under the settings stored now; null otherwise.
 */
function npcQuestProgression(): ?QuestProgression
{
    try {
        $quests = QuestProgression::createDefault();

        return $quests->allows(false) ? $quests : null;
    } catch (Throwable $exception) {
        \Chim\Lib\SoftFailure::log('DialogueSpokenApi', 'Checking quest progression', $exception);
        return null;
    }
}

/**
 * Captures the timeline of a played NPC line; null when it cannot be captured or may not move a quest.
 *
 * @return array<string, mixed>|null
 */
function prepareNpcQuestProgression(QuestProgression $quests, QuestEvidence $evidence): ?array
{
    try {
        return $quests->prepare($evidence);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'DialogueSpokenApi', 'Quest progression failed: ' . $exception::class);

        return null;
    }
}

/**
 * Lets a played NPC line move at most one quest step from its earlier capture; failures are only logged.
 *
 * @param array<string, mixed> $captured
 */
function runNpcQuestProgression(QuestProgression $quests, QuestEvidence $evidence, array $captured): void
{
    try {
        $quests->evaluate($evidence, $captured);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'DialogueSpokenApi', 'Quest progression failed: ' . $exception::class);
    }
}
