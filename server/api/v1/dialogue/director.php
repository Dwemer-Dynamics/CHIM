<?php

/**
 * Interprets one explicit Director instruction as an order for the companion the game offered.
 *
 * An instruction that names no order, such as "ask a personal question", becomes one line that companion says to
 * the player, written by its own dialogue model and voiced like its other lines. The action message then carries
 * kind director_spoken, so the game drops its order offer without reporting a missing order.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\NpcGreetingDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\DirectorScenePlan;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionOfferCapture;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\GenerationCancelled;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

$accepted = false;
try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 4096) {
        throw new InvalidArgumentException('The Director request is missing or too large.');
    }
    $wire = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($wire) || ($wire['type'] ?? null) !== 'dialogue.director') {
        throw new InvalidArgumentException('Expected a Director request.');
    }
    $rid = RuntimeId::tryParse($wire['listener_rid'] ?? null);
    $npcId = $wire['listener_character_id'] ?? null;
    $instruction = is_string($wire['text'] ?? null) ? trim($wire['text']) : '';
    // Sleep needs both integers on this request. Any other present value refuses it. Omitting either keeps the older orders.
    $sleepOffer = CompanionOrders::directorSleepOffer($wire);
    if ($rid === null || $rid->isPlayer() || $rid->value === '00000000'
        || !is_int($npcId) || $npcId < 1 || $npcId > 2147483647
        || $instruction === '' || strlen($instruction) > 1000
        || (array_key_exists('seat_orders', $wire) && $wire['seat_orders'] !== 1)
        || $sleepOffer === null) {
        throw new InvalidArgumentException('Director needs an eligible companion and a short instruction.');
    }
    // Keep only the fields used to bind and cancel the turn. The instruction is transient.
    $input = dialogueSession($wire) + [
        'type' => 'dialogue.director',
        'chain_id' => requestUuid($wire['chain_id'] ?? null, 'chain_id'),
        'gamets' => requiredGameTimestamp($wire['gamets'] ?? null, 'gamets'),
        'gametm' => requiredGameTimestamp($wire['gametm'] ?? null, 'gametm'),
        'listener_rid' => $rid->value,
        'listener_character_id' => $npcId,
    ];
    if (($wire['multichat'] ?? false) === true) {
        $input['conversation_id'] = requestUuid($wire['conversation_id'] ?? null, 'conversation_id');
        $input['multichat'] = true;
        $input['generations'] = ($wire['generations'] ?? null) === 1 ? 1 : 2;
    }
    $seats = ($wire['seat_orders'] ?? null) === 1;
    $sleep = $sleepOffer;
    $playthrough = $input['playthrough_id'];
    $session = $input['session_id'];
    $chainId = $input['chain_id'];
    // An order is chosen in about a second. A spoken line also waits for the companion's model and voice.
    $expires = new DateTimeImmutable('+30 seconds');
    Database::boot();
    $messages = MessageHandler::createDefault();

    $admission = Playthrough::withActivePlaythrough($playthrough, static function () use (
        $input, $playthrough, $session, $chainId, $messages, $rid, $npcId, $expires
    ): array|string {
        if (!Playthrough::companionCommentSessionMatches($playthrough, $session)
            || DialogueRequest::findRequestIdsByChain($chainId) !== []) {
            return 'The Director instruction belongs to an old game or was already received.';
        }
        $config = new ConfigManager();
        // The order uses the same closed choices as combat, independently of the Director chat model.
        $connectorId = $config->decisionConnectorId();
        if ($connectorId === null) {
            return 'Enable Decisions and choose a decision or Small background model in Global Settings.';
        }
        $request = $messages->createRequest(DialogueRechat::scope($input), $input);
        $actor = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid->value, $request->requestId);
        if (!$actor->isResolved() || characterId($actor) !== $npcId
            || new DateTimeImmutable() >= $expires) {
            return 'This companion is no longer available for Director Mode.';
        }

        DialogueRechat::replace($input['conversation_id'] ?? null);
        DirectorScenePlan::retireOpen($playthrough, $session, conversation: $input['conversation_id'] ?? null);
        $cancelled = array_merge($messages->cancelOlderRequests($request), $messages->cancelInScopes(['companion_comment']));
        if (isset($input['multichat'], $input['conversation_id'])) {
            $cancelled = array_merge($cancelled, $messages->cancelInScopes(['cast:' . $input['conversation_id']]));
        }
        NpcGreetingDAO::releaseUnconfirmed();
        DialogueRequest::create(
            $request->requestId, $request->createdAt, $input['type'], $input['gamets'], $input['gametm'], $chainId,
            RuntimeId::PLAYER, $rid->value, null, null, 'director', $input, $request->createdAt
        );
        $message = $messages->enqueue($request, DialogueActions::MESSAGE_TYPE, $expires);

        return [$request, $message->id, $connectorId, $cancelled];
    }, serializeDialogue: true);
    $result = $admission['result'] ?? 'The Director instruction belongs to an inactive playthrough.';
    if (is_string($result)) {
        sendErrorResponse(409, $result);
        return;
    }

    [$request, $messageId, $connectorId, $cancelled] = $result;
    sendAcceptedResponse();
    $accepted = true;
    cancelSupersededReplies($cancelled, $request->requestId);

    // The same actor check admission already used. Sleep calls it again before publication.
    $listenerStillBound = static function () use ($rid, $npcId, $playthrough, $request): bool {
        $actor = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid->value, $request->requestId);

        return $actor->isResolved() && characterId($actor) === $npcId;
    };

    // This check also gates publication under the same lock used by new turns and loads.
    $current = static function () use ($playthrough, $session, $expires, $messages, $messageId, $request, $connectorId): bool {
        if (new DateTimeImmutable() >= $expires || !Playthrough::companionCommentSessionMatches($playthrough, $session)
            || QueuedMessage::findById($messageId)?->getStatus() !== MessageStatus::Pending || $messages->isSuperseded($request)) {
            return false;
        }
        $config = new ConfigManager();
        return $config->decisionConnectorId() === $connectorId;
    };
    try {
        if (!$current()) {
            return;
        }
        $checkedAt = 0;
        $cancelledDuringCall = false;
        $cancelWhen = static function () use ($current, &$checkedAt, &$cancelledDuringCall): bool {
            $now = hrtime(true);
            if (!$cancelledDuringCall && $now - $checkedAt >= 250_000_000) {
                $checkedAt = $now;
                $cancelledDuringCall = !$current();
            }
            return $cancelledDuringCall;
        };
        $release = DialogueRechat::acquireGeneration($input, $cancelWhen);
        // Use the global decision route, including Small background.
        $resolver = ActionResolver::forDecisionModel();
        // Follow and Wait are withheld separately while each one's own hold is still running. Release and Sit stay.
        // Sleep is added only for this negotiated request, then kept or dropped by its own policy.
        $offered = CompanionOrders::rowsForOffer(
            TurnActionSet::directorRows($seats, CompanionOrders::withheld($playthrough, $npcId, $input['gamets']), $sleep),
            CompanionOrders::readPolicy()
        );
        if ($sleep) {
            $offered = CompanionOrders::sleepRowsForOffer($offered, CompanionOrders::readSleepPolicy());
        }
        // An action the user switched off is never offered, here as in dialogue. Context rules stay dialogue only.
        $offered = ActionMetadata::applyToRows($offered)['rows'];
        // The rows above are the offer. Recording them does not change the choice.
        ActionOfferCapture::keep(
            $request->requestId,
            $playthrough,
            $session,
            $rid->value,
            $npcId,
            ActionOfferCapture::DIRECTOR_SINGLE,
            $offered,
            []
        );
        $resolved = $resolver->resolve(
            $offered,
            $instruction, [], [], $rid->value,
            meta: ['purpose' => 'dialogue.director', 'omit_payload_logs' => true],
            cancelWhen: $cancelWhen
        );
        if ($cancelledDuringCall) {
            return;
        }
        $resolvedAction = is_string($resolved['action'] ?? null) ? $resolved['action'] : '';
        $verb = CompanionOrders::verbFor($resolvedAction, $seats, $sleep);
        if ($verb === 'wait' && !CompanionOrders::allowsDispatch()) {
            $verb = null;
            $resolvedAction = '';
        }
        if ($verb === 'sleep' && !CompanionOrders::allowsSleepDispatch()) {
            $verb = null;
            $resolvedAction = '';
        }
        $origin = ['chain_id' => $chainId, 'owner_rid' => $rid->value];
        $payload = DialogueActions::payload(
            $input, $request->requestId, $origin, $npcId, $resolvedAction,
            $verb === null ? [] : [CompanionOrders::RESULT_FIELD => CompanionOrders::result($verb, $origin, $npcId)]
        );
        $line = null;
        if ($verb === null) {
            $payload['result']['kind'] = 'director_no_action';
        }
        // No order fits, so the companion says what the instruction asks, in its own words, to the player. In spectator
        // mode the player is not there to be spoken to, so nothing is said.
        if ($verb === null && (new ConfigManager())->get(ConfigManager::PLAYER_SPECTATOR) !== true) {
            $line = directorSpokenLine($input, $request->requestId, $rid->value, $npcId, $instruction, $cancelWhen);
            if ($cancelledDuringCall) {
                return;
            }
        }
        $lineMessageId = null;
        $publication = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $current, $messages, $messageId, $payload, $request, $playthrough, $npcId, $input, $listenerStillBound,
            $line, $rid, $expires, &$lineMessageId
        ) {
            if (!$current()) {
                return null;
            }
            $lineEnvelope = null;
            if ($line !== null && ($payload['result']['kind'] ?? null) === 'director_no_action') {
                if (!$listenerStillBound()) {
                    return null;
                }
                $lineMessage = $messages->enqueue($request, 'dialogue', $expires);
                $lineMessageId = $lineMessage->id;
                $lineInput = $input + ['routing' => ['listener_name' => $line['name']]];
                DialogueEventRecorder::createDefault()->recordNpcReply(
                    $playthrough, $lineInput, $request->requestId, $lineMessage->id, RuntimeId::PLAYER, $rid->value, $line['speech']
                );
                $lineEnvelope = $messages->complete($lineMessage->id, [
                    'type' => 'dialogue.result',
                    ...conversationEcho($input),
                    'session_id' => $input['session_id'],
                    'origin_request_id' => $request->requestId,
                    'chain_id' => $input['chain_id'],
                    'result' => [
                        'kind' => 'npc_reply',
                        'speaker_rid' => $rid->value,
                        'speaker_character_id' => $npcId,
                        'requires_audio' => false,
                        'speech' => $line['speech'],
                    ],
                ], announceNow: false);
                $payload['result']['kind'] = 'director_spoken';
            }
            $order = $payload['result'][CompanionOrders::RESULT_FIELD] ?? null;
            $heldAction = is_array($order) ? CompanionOrders::heldActionForVerb($order['verb'] ?? null) : null;
            if ($heldAction !== null && !CompanionOrders::claimIssued($heldAction, $playthrough, $npcId, $input['gamets'])) {
                unset($payload['result'][CompanionOrders::RESULT_FIELD]);
                $payload['result']['kind'] = 'director_no_action';
                $payload['result']['action'] = '';
            }
            if (($payload['result']['action'] ?? null) === CompanionOrders::SLEEP_ACTION) {
                // A listener that no longer matches the admitted actor publishes no sleep message.
                if (!$listenerStillBound()) {
                    return null;
                }
                $payload = CompanionOrders::finishDirectorSleep($payload, CompanionOrders::allowsSleepDispatch());
            }
            $envelope = $messages->complete($messageId, $payload, announceNow: false);
            DialogueRequest::markCompleted($request->requestId, new DateTimeImmutable());
            return [$lineEnvelope, $envelope];
        }, serializeDialogue: true);
        // The line is announced first, so the game has it before the action that drops the order offer.
        foreach ($publication['result'] ?? [] as $published) {
            if ($published !== null) {
                $messages->announce($published);
            }
        }
        if ($line !== null && ($publication['result'][0] ?? null) !== null) {
            (new DialogueTurnHooks(TurnKind::DIRECTOR, $playthrough, $input['gamets'], $npcId, $line['name'], $input['chain_id']))
                ->completed($request->requestId, $line['speech']['text']);
        }
    } finally {
        if (isset($release)) {
            $release();
        }
        // Completed, delivered and already cancelled messages keep their existing state.
        foreach ([$messageId, $lineMessageId ?? null] as $pendingId) {
            if ($pendingId !== null && QueuedMessage::findById($pendingId)?->getStatus() === MessageStatus::Pending) {
                try {
                    $messages->cancel($pendingId);
                } catch (MessageStateException) {
                    // Cancellation or expiry won the race.
                }
            }
        }
        DialogueRequest::markCancelled($request->requestId, new DateTimeImmutable());
    }
} catch (GenerationCancelled) {
    // The accepted request was withdrawn. Its finally block already released the queue reservation.
    return;
} catch (JsonException|InvalidArgumentException $exception) {
    if (!$accepted) {
        sendErrorResponse(400, $exception->getMessage());
    }
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DirectorApi', $exception->getMessage());
    if (!$accepted) {
        sendErrorResponse(503, 'Director Mode is unavailable.');
    }
}
