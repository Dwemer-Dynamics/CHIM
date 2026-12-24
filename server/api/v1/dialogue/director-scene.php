<?php

/**
 * Admits one multi-actor Director scene and publishes the checked plan.
 *
 * The single-actor Director instruction and scene notes stay on their own
 * routes. This route does not dispatch actions or claim a receipt. The
 * planning prompt labels a donor selector and mode only for a speaker whose
 * own frozen catalog already contains that group's modes. The Director model
 * only says who does what; DirectorScenePerformance has each NPC write its own
 * line with its own dialogue model and context. Each speaker's audio
 * is chosen with the NPC voice dialogue already uses, and only that cache file
 * name is stored on the line. The game reads the plan from the queued message
 * after the 202. A spoken line is completed on dialogue/director-scene/line.
 */
declare(strict_types=1);

use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\DbManager\Dao\NpcGreetingDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\DirectorMoment;
use Chim\Core\Entities\System\DirectorSceneNote;
use Chim\Core\Entities\System\DirectorScenePlan;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Drivers\Llm\Response\DirectorSceneParser;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Lib\RequestBody;
use Chim\Managers\ActionsManager\ActionOfferCapture;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\DirectorSceneCatalog;
use Chim\Managers\ActionsManager\DirectorSceneLine;
use Chim\Managers\ActionsManager\DirectorScenePerformance;
use Chim\Managers\ActionsManager\DirectorSceneScript;
use Chim\Managers\ActionsManager\DirectorSceneSpeech;
use Chim\Managers\ActionsManager\RentRoomAction;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\GenerationCancelled;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\PluginManager\GameBridge;
use Chim\Managers\MessageHandler\Message\MessageStateException;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

$accepted = false;
try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 8192) {
        throw new InvalidArgumentException('The Director scene request is missing or too large.');
    }
    $requestObject = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
    if (!$requestObject instanceof stdClass || ($requestObject->type ?? null) !== DirectorSceneScript::MESSAGE_TYPE) {
        throw new InvalidArgumentException('Expected a Director scene request.');
    }
    $wire = get_object_vars($requestObject);
    foreach (array_keys($wire) as $key) {
        if (!in_array($key, ['type', 'playthrough_id', 'session_id', 'chain_id', 'gamets', 'gametm', 'text', 'roster', 'moment_id', 'multichat', 'conversation_id', 'ambient', 'generations', 'connection_epoch'], true)) {
            throw new InvalidArgumentException('The Director scene request has a field it cannot carry.');
        }
    }
    if (array_key_exists('ambient', $wire)) {
        sendErrorResponse(410, 'Automatic scenes have been retired.');
        return;
    }
    // Plugin scenes use the direction and cast recorded with their one-time token.
    $momentId = array_key_exists('moment_id', $wire) ? requestUuid($wire['moment_id'], 'moment_id') : null;
    if ($momentId !== null) {
        if (array_key_exists('text', $wire)) {
            throw new InvalidArgumentException('A plugin scene carries moment_id instead of text.');
        }
        $instruction = '';
    } else {
        $instruction = is_string($wire['text'] ?? null) ? trim($wire['text']) : '';
        if ($instruction === '' || strlen($instruction) > 1000 || preg_match('/\p{Cc}/u', $instruction) === 1) {
            throw new InvalidArgumentException('Director needs a short scene direction.');
        }
    }
    $roster = sceneRoster($wire['roster'] ?? null);
    $input = dialogueSession($wire) + [
        'type' => DirectorSceneScript::MESSAGE_TYPE,
        'chain_id' => requestUuid($wire['chain_id'] ?? null, 'chain_id'),
        'gamets' => requiredGameTimestamp($wire['gamets'] ?? null, 'gamets'),
        'gametm' => requiredGameTimestamp($wire['gametm'] ?? null, 'gametm'),
        'roster' => array_map(
            static fn (array $actor): array => ['rid' => $actor['rid'], 'character_id' => $actor['character_id']],
            $roster
        ),
    ];
    // The same queue reservation applies to explicit casts and claimed moments.
    if (array_key_exists('multichat', $wire)) {
        if (!in_array($wire['multichat'], [1, 2], true) || ($momentId !== null && !isset($wire['conversation_id']))) {
            throw new InvalidArgumentException('Invalid Multichat queue.');
        }
        $input['multichat'] = $wire['multichat'];
        if (array_key_exists('connection_epoch', $wire)) {
            if (!isset($wire['conversation_id']) || !is_int($wire['connection_epoch']) || $wire['connection_epoch'] < 1) {
                throw new InvalidArgumentException('Invalid Multichat connection.');
            }
            $input['connection_epoch'] = $wire['connection_epoch'];
        }
        $input['generations'] = ($wire['generations'] ?? null) === 1 ? 1 : 2;
        if (array_key_exists('conversation_id', $wire)) {
            $input['conversation_id'] = requestUuid($wire['conversation_id'], 'conversation_id');
        }
    }
    $playthrough = $input['playthrough_id'];
    $session = $input['session_id'];
    $chainId = $input['chain_id'];
    // Idle plans can wait across several player turns. Keep a bounded disconnect backstop.
    $expires = new DateTimeImmutable('+90 seconds');
    Database::boot();
    $messages = MessageHandler::createDefault();

    $admission = Playthrough::withActivePlaythrough($playthrough, static function () use (
        $input, $playthrough, $session, $chainId, $messages, $roster, $expires, $momentId, $instruction
    ): array|string {
        if (!Playthrough::companionCommentSessionMatches($playthrough, $session)
            || DialogueRequest::findRequestIdsByChain($chainId) !== []) {
            return 'The Director scene belongs to an old game or was already received.';
        }
        $config = new ConfigManager();
        $connectorId = $config->directorConnectorId();
        try {
            LLMWrapper::forDialogue(is_int($connectorId) ? $connectorId : null, new DatabaseLlmRequestRecorder());
        } catch (DriverConfigurationException) {
            return 'Choose a configured Director model in Global Settings.';
        }
        if (new DateTimeImmutable() >= $expires) {
            return 'This Director scene is no longer available.';
        }
        if ($momentId !== null) {
            // Claimed once, for this load, before it expires, with exactly the offered cast in the offered order.
            $moment = DirectorMoment::claim($momentId, $playthrough, $session);
            if (($moment['source'] ?? null) !== GameBridge::DIRECTOR_SOURCE
                || array_column($moment['roster'], 'character_id') !== array_column($roster, 'character_id')) {
                return 'This plugin scene is no longer available.';
            }
            $instruction = $moment['direction'];
        }

        $request = $messages->createRequest(DialogueRechat::scope($input, cast: true), $input);
        $resolver = RuntimeReferenceResolver::createDefault();
        $cast = [];
        $catalogs = [];
        $eligible = [];
        $evidence = [];
        $rentFees = [];
        $rentPolicies = [];
        $sleepPolicies = [];
        $sceneSleepPolicy = null;
        $sceneSleepPolicyKnown = false;
        $seenRids = [];
        $seenCharacters = [];
        foreach ($roster as $index => $actor) {
            $resolved = $resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $actor['rid'], $request->requestId);
            $characterId = characterId($resolved);
            $name = $resolved->details['name'] ?? null;
            $name = is_string($name) ? trim($name) : '';
            if (!$resolved->isResolved() || $characterId !== $actor['character_id']
                || isset($seenRids[$actor['rid']]) || isset($seenCharacters[$actor['character_id']])
                || $name === '' || strlen($name) > 200 || preg_match('/\p{Cc}/u', $name) === 1) {
                return 'An actor in this Director scene is no longer available.';
            }
            $seenRids[$actor['rid']] = true;
            $seenCharacters[$actor['character_id']] = true;
            $token = 'c' . ($index + 1);
            $rentPolicy = null;
            $rentFee = null;
            if (($actor['offers'][RentRoomAction::CAPABILITY] ?? null) === 1) {
                $rentPolicy = RentRoomAction::readPolicy();
                $rentFee = is_array($rentPolicy) ? RentRoomAction::freezeFee($rentPolicy) : null;
            }
            $sleepPolicy = CompanionOrders::sceneSleepPolicy(
                CompanionOrders::sceneSleepOffer($actor['offers']),
                $sceneSleepPolicyKnown,
                $sceneSleepPolicy,
                [CompanionOrders::class, 'readSleepPolicy'],
            );
            $actions = DirectorSceneCatalog::freeze(
                $playthrough,
                $characterId,
                $input['gamets'],
                $actor['offers'],
                $actor['evidence'],
                $rentFee,
                $sleepPolicy,
            );
            $cast[] = [
                'token' => $token,
                'order' => $index + 1,
                'rid' => $actor['rid'],
                'character_id' => $characterId,
                'name' => $name,
            ];
            $catalogs[$token] = $actions;
            $advertised = [];
            foreach ($actions as $action) {
                if (isset($actor['evidence'][$action])) {
                    $advertised[$action] = $actor['evidence'][$action];
                }
            }
            if ($advertised !== []) {
                $evidence[$token] = $advertised;
            }
            $row = ['rid' => $actor['rid'], 'character_id' => $characterId, 'actions' => $actions];
            if ($advertised !== []) {
                $row['candidates'] = $advertised;
            }
            if ($rentFee !== null && in_array(RentRoomAction::ACTION, $actions, true) && is_array($rentPolicy)) {
                $row['rent_fee'] = $rentFee;
                $rentFees[$token] = $rentFee;
                $rentPolicies[$token] = $rentPolicy;
            }
            if (in_array(CompanionOrders::SLEEP_ACTION, $actions, true) && is_array($sleepPolicy)) {
                $sleepPolicies[$token] = $sleepPolicy;
            }
            $eligible[] = $row;
        }

        $pending = [
            'schema' => DirectorSceneScript::SCHEMA,
            'plan_id' => $chainId,
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'cast' => array_map(
                static fn (array $actor): array => [
                    'order' => $actor['order'],
                    'rid' => $actor['rid'],
                    'character_id' => $actor['character_id'],
                    'name' => $actor['name'],
                ],
                $cast
            ),
            'eligible' => $eligible,
        ];
        if (isset($input['multichat'])) {
            $pending['multichat'] = $input['multichat'];
            if (isset($input['conversation_id'])) {
                $pending['conversation_id'] = $input['conversation_id'];
                $pending['connection_epoch'] = $input['connection_epoch'] ?? 0;
            }
        }
        if (DirectorScenePlan::begin($playthrough, $session, $chainId, $request->requestId, $pending) !== DirectorScenePlan::STORED) {
            return 'The Director scene belongs to an old game or was already received.';
        }
        // The plan row fences each opted-in chain. A newer sibling is not a superseding player turn.
        $cancelled = [];
        if (!isset($input['multichat'])) {
            DialogueRechat::close();
            $cancelled = array_merge($messages->cancelOlderRequests($request), $messages->cancelInScopes(['companion_comment']));
        }
        NpcGreetingDAO::releaseUnconfirmed();
        DialogueRequest::create(
            $request->requestId, $request->createdAt, $input['type'], $input['gamets'], $input['gametm'], $chainId,
            RuntimeId::PLAYER, null, null, null, $momentId === null ? 'director_scene' : 'director_scene_auto',
            $input, $request->createdAt
        );
        $message = $messages->enqueue($request, DirectorSceneScript::MESSAGE_TYPE, $expires);

        return [$request, $message->id, $connectorId, $cancelled, $cast, $catalogs, $eligible, $evidence, $rentFees, $rentPolicies, $sleepPolicies, $instruction];
    }, serializeDialogue: true);
    $result = $admission['result'] ?? 'The Director scene belongs to an inactive playthrough.';
    if (is_string($result)) {
        sendErrorResponse(409, $result);
        return;
    }

    [$request, $messageId, $connectorId, $cancelled, $cast, $catalogs, $eligible, $evidence, $rentFees, $rentPolicies, $sleepPolicies, $instruction] = $result;
    sendAcceptedResponse();
    $accepted = true;
    cancelSupersededReplies($cancelled, $request->requestId);
    // Each speaker's frozen catalog is the offer. Targets and names stay out of the capture.
    foreach ($cast as $actor) {
        ActionOfferCapture::keepIds(
            $request->requestId,
            $playthrough,
            $session,
            $actor['rid'],
            $actor['character_id'],
            ActionOfferCapture::DIRECTOR_MULTI,
            $catalogs[$actor['token']] ?? []
        );
    }

    $current = static function () use ($playthrough, $session, $chainId, $expires, $messages, $messageId, $request, $connectorId, $input): bool {
        if (new DateTimeImmutable() >= $expires || !Playthrough::companionCommentSessionMatches($playthrough, $session)
            || !DirectorScenePlan::isPending($playthrough, $session, $chainId)
            || QueuedMessage::findById($messageId)?->getStatus() !== MessageStatus::Pending
            || (!isset($input['multichat']) && $messages->isSuperseded($request))) {
            return false;
        }
        $config = new ConfigManager();

        return $config->directorConnectorId() === $connectorId;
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
        $canDispatch = $current;
        $nearby = [];
        if (isset($input['conversation_id'])) {
            // Freeze bystanders before planning. Keep the game calls outside the dialogue transaction.
            $game = GameRpcClient::fromConfig(require __DIR__ . '/../../../config/config.inc.php');
            try {
                $witness = (new ScheduleBroker($game))->clock($playthrough, $session, 1000)['witness'];
                $nearby = DirectorSceneLine::nearbyActors($game, $witness, $cast[0]['rid']);
            } catch (GameRpcException) {
                Logger::log(Logger::INFO, 'DirectorSceneApi', "Scene {$chainId} has no verified bystanders.");
            }
        }
        $model = LLMWrapper::forDialogue(is_int($connectorId) ? $connectorId : null, new DatabaseLlmRequestRecorder());
        $speakerIds = array_column($cast, 'token');
        $actionIds = [];
        $typedSpeakers = [];
        foreach ($evidence as $token => $targeted) {
            foreach ($targeted as $name => $unused) {
                $typedSpeakers[$name][] = $token;
            }
        }
        $promptCast = [];
        foreach ($cast as $actor) {
            foreach ($catalogs[$actor['token']] as $action) {
                $actionIds[$action] = $action;
            }
            // The schema still unions leaf ids. The labels do not: each speaker uses that speaker's catalog.
            $promptCast[] = [
                'id' => $actor['token'],
                'name' => $actor['name'],
                'actions' => DirectorSceneScript::plannerActions(
                    $catalogs[$actor['token']],
                    $evidence[$actor['token']] ?? [],
                    $rentPolicies[$actor['token']] ?? null,
                    $sleepPolicies[$actor['token']] ?? null,
                ),
            ];
        }
        $notes = DirectorSceneNote::current($playthrough, $session);
        $parameterRule = $typedSpeakers === []
            ? 'Do not add parameters, targets, commands, or scripts. '
            : 'An argument-free action has no arguments object. follow_actor and inspect require arguments.target, one exact name from that speaker\'s list. Do not add any other argument, command, or script. ';
        if ($rentFees !== []) {
            $parameterRule .= 'rent_room takes no arguments and no price. Its gold fee is already set. ';
        }
        // Spectator mode (player.spectator): the player is not there, so the scene plays among the cast alone.
        $spectating = (new ConfigManager())->get(ConfigManager::PLAYER_SPECTATOR) === true && count($speakerIds) > 1;
        $parser = new DirectorSceneParser(DirectorSceneScript::responseSchema(
            $speakerIds,
            array_values($actionIds),
            $typedSpeakers,
            $spectating,
        ));
        $playerName = PlayerName::forDisplay();
        $playerLine = 'The player is ' . json_encode($playerName === '' ? 'unnamed' : $playerName, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            . '; that name in the direction means the player. ';
        $audience = 'so that the scene happens in front of the player instead of being reported. ';
        $listenerRule = 'speaker id, or "player" when the direction has the NPC ask, tell or offer the player something. ';
        $example = 'Example for "Bryn is cold and asks the player to light a fire, Olaf offers to fetch wood": first Bryn to player, '
            . '"Bryn is shivering, complains about the cold and asks the player to light a fire."; then Olaf to player, '
            . '"Olaf sees Bryn shivering and offers to go and fetch firewood." ';
        if ($spectating) {
            $playerLine = 'The player is not there: nobody speaks to the player, mentions the player or waits for the player. ';
            $audience = 'so that the scene plays out among the NPCs instead of being reported. ';
            $listenerRule = 'speaker id. ';
            $example = 'Example for "Bryn is cold and asks Olaf to light a fire, Olaf offers to fetch wood": first Bryn to Olaf, '
                . '"Bryn is shivering, complains about the cold and asks Olaf to light a fire."; then Olaf to Bryn, '
                . '"Olaf sees Bryn shivering and offers to go and fetch firewood." ';
        }
        $sceneMessages = [
            [
                'role' => 'system',
                'content' => PromptWording::owned('director_scene') . ' The user text is what the player wants to happen: off-stage direction that nobody in the scene said or heard. '
                    . 'Break it into beats in their natural order, one per line, ' . $audience
                    . 'Whoever the direction is about acts it out in person: if it says that someone is hurt and asks for help, that NPC '
                    . 'complains and asks, and another NPC reacts afterwards. Never have one NPC relay what another should say. '
                    . 'Each line has speaker, listener, and instruction. speaker is one id from the cast. listener is who the NPC talks to: another '
                    . $listenerRule
                    . 'Every line is something said aloud to someone else, never to the speaker itself. A purely physical act, such as sitting '
                    . 'down, is never a line: use a listed action after that NPC\'s own line, or leave it out. '
                    . 'instruction is a short note to that NPC in the third person, in English: what the NPC wants, feels and has to get across now, '
                    . 'with the facts of the direction the line needs. No quotes and no ready-made words: the NPC, who knows its own '
                    . 'character and memories, finds the words. '
                    . $example
                    . 'Use as few lines as the direction needs, at most five, and at most three actions. '
                    . 'Do not invent actors or important facts, '
                    . 'and never decide what the player says or does. ' . $playerLine
                    . 'An action uses that speaker\'s own line number in after_line and one action id from that speaker\'s list. '
                    . $parameterRule
                    . 'An empty actions array is valid. '
                    . 'Cast: ' . json_encode($promptCast, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    . ' Public scene notes: ' . json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    // A connector without JSON schema or enforced JSON sends no response_format, so the prompt names the shape.
                    . ' Reply with one JSON object only, with no prose, script or markdown around it, matching this JSON schema: '
                    . json_encode($parser->getJsonSchema()['schema'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            ['role' => 'user', 'content' => $instruction],
        ];
        // A scene has several speakers, so the plugin hooks see no single NPC.
        $sceneHooks = new DialogueTurnHooks(TurnKind::DIRECTOR, $playthrough, $input['gamets'], null, null, $chainId);
        $sceneMessages = $sceneHooks->prompt($request->requestId, $sceneMessages);
        if (!$current()) {
            return;
        }
        $release = DialogueRechat::acquireGeneration($input, $cancelWhen);
        try {
            if ($release !== null && !$canDispatch()) {
                return;
            }
            $reply = $model->fastRequest(new LLMRequest(
                messages: $sceneMessages,
                stream: false,
                jsonMode: true,
                jsonSchema: $parser->getJsonSchema(),
                responseParser: $parser,
                readTimeout: 30.0,
                totalTimeout: 60.0,
                maxResponseBytes: 16384,
                cancelWhen: $cancelWhen,
                meta: ['purpose' => DirectorSceneScript::MESSAGE_TYPE, 'omit_payload_logs' => true],
            ));
            if ($cancelledDuringCall || !is_array($reply->data)) {
                return;
            }
            $plan = DirectorSceneScript::assemble(
                $chainId,
                $playthrough,
                $session,
                $cast,
                $catalogs,
                $reply->data,
                $evidence,
                $rentFees,
                $spectating,
            );
            if ($plan['actions'] !== []) {
                $decision = (new ConfigManager())->decisionConnectorId();
                $service = $decision === null ? null : TypedChoice::forDecisionConnector($decision);
                if (!DirectorSceneScript::approvesActions($plan['actions'], $cast, $evidence, $instruction, $service, $cancelWhen)
                    || (new ConfigManager())->decisionConnectorId() !== $decision) {
                    $plan['actions'] = [];
                }
            }
        } finally {
            if ($release !== null) {
                $release();
            }
        }
        // The Director only set the scene. Each NPC now plays its part with its own model, profile, memories and history.
        $castNames = array_column($cast, 'name');
        $plan = DirectorScenePerformance::perform(
            $plan,
            static fn (array $line, array $said): ?array => directorSceneReply(
                $input, $line, $said, $castNames, $request->requestId, $cancelWhen, $canDispatch
            ),
            $playerName,
            $cancelWhen,
        );
        if ($plan === null || $cancelledDuringCall || !$current()) {
            return;
        }
        $plan = DirectorSceneSpeech::attach($plan, static function (array $line) use ($request, $input, $canDispatch): ?array {
            if (isset($input['conversation_id']) && !$canDispatch()) {
                return null;
            }
            return DirectorSceneSpeech::forNpc($line, $request->requestId);
        });
        // Missing audio permits text fallback. A disconnected idle scene must instead retire before publication.
        $queue = DirectorSceneScript::withoutStoredFields($plan);
        if (isset($input['conversation_id'])) {
            $queue['conversation_id'] = $input['conversation_id'];
        }
        $publication = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $current, $messages, $messageId, $plan, $queue, $eligible, $request, $playthrough, $session, $chainId, $input, $nearby
        ) {
            if (!$current()) {
                return null;
            }
            $stored = $plan;
            $stored['eligible'] = $eligible;
            if (isset($input['multichat'])) {
                $stored['multichat'] = $input['multichat'];
                if (isset($input['conversation_id'])) {
                    $stored['conversation_id'] = $input['conversation_id'];
                    $stored['nearby'] = $nearby;
                    $stored['connection_epoch'] = $input['connection_epoch'] ?? 0;
                }
            }
            if (!DirectorScenePlan::publish($playthrough, $session, $chainId, $stored)) {
                return null;
            }
            $envelope = $messages->complete($messageId, $queue, announceNow: false);
            DialogueRequest::markCompleted($request->requestId, new DateTimeImmutable());

            return $envelope;
        }, serializeDialogue: true);
        if (isset($publication['result'])) {
            $messages->announce($publication['result']);
            // Each line of the published plan is one reply of its speaker.
            foreach ($plan['lines'] as $line) {
                (new DialogueTurnHooks(TurnKind::DIRECTOR, $playthrough, $input['gamets'], $line['speaker_character_id'], $line['speaker_name'], $chainId))
                    ->completed($request->requestId, $line['text'], $line['listener_character_id'], $line[DirectorScenePerformance::DELIVERY]);
            }
        }
    } finally {
        if (QueuedMessage::findById($messageId)?->getStatus() === MessageStatus::Pending) {
            try {
                $messages->cancel($messageId);
            } catch (MessageStateException) {
                // Cancellation or expiry won the race.
            }
        }
        DirectorScenePlan::cancelIfPending($chainId);
        DialogueRequest::markCancelled($request->requestId, new DateTimeImmutable());
    }
} catch (GenerationCancelled) {
    // The accepted request was withdrawn. Its finally block already released the queue reservation.
    return;
} catch (JsonException|InvalidArgumentException $exception) {
    if (!$accepted) {
        sendErrorResponse(400, $exception->getMessage());
    } else {
        Logger::log(Logger::INFO, 'DirectorSceneApi', $exception->getMessage());
    }
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DirectorSceneApi', $exception->getMessage());
    if (!$accepted) {
        sendErrorResponse(503, 'Director Mode is unavailable.');
    }
}

/**
 * Returns the frozen roster, or refuses a shape that is not exact actor identity plus offer flags.
 *
 * Offer flags are checked here, before admission, so an unknown action is a 400.
 * The returned offers are the same integers the catalog accepts. targets is omitted
 * when the actor did not send any. An empty offers object is still an empty object.
 *
 * @return list<array{rid: string, character_id: int, offers: array<string, int>, evidence: array<string, list<array<string, mixed>>>}>
 */
function sceneRoster(mixed $roster): array
{
    if (!is_array($roster) || !array_is_list($roster) || $roster === [] || count($roster) > DirectorSceneScript::MAX_ACTORS) {
        throw new InvalidArgumentException('Director needs one to six actors.');
    }
    $actors = [];
    foreach ($roster as $index => $actor) {
        if (!$actor instanceof stdClass) {
            throw new InvalidArgumentException('Each Director scene actor must be an object.');
        }
        $actor = get_object_vars($actor);
        foreach (array_keys($actor) as $key) {
            if (!in_array($key, ['rid', 'character_id', 'offers', 'targets'], true)) {
                throw new InvalidArgumentException('A Director scene actor can carry only rid, character_id, offers, and targets.');
            }
        }
        $rid = RuntimeId::tryParse($actor['rid'] ?? null);
        $characterId = $actor['character_id'] ?? null;
        if ($rid === null || $rid->isPlayer() || $rid->value === '00000000'
            || !is_int($characterId) || $characterId < 1 || $characterId > 2147483647) {
            throw new InvalidArgumentException('Each Director scene actor needs its runtime id and character id.');
        }
        $offers = array_key_exists('offers', $actor) ? $actor['offers'] : new stdClass();
        if (!$offers instanceof stdClass) {
            throw new InvalidArgumentException('Each Director scene actor lists its offers as an object.');
        }
        $offers = get_object_vars($offers);
        DirectorSceneCatalog::namesFromOffers($offers);
        $flags = [];
        foreach ($offers as $flag => $value) {
            $flags[$flag] = $value;
        }
        $targets = null;
        if (array_key_exists('targets', $actor)) {
            if (!$actor['targets'] instanceof stdClass) {
                throw new InvalidArgumentException('Each Director scene actor lists its targets as an object.');
            }
            $targets = sceneValue($actor['targets']);
            if (!is_array($targets)) {
                throw new InvalidArgumentException('Each Director scene actor lists its targets as an object.');
            }
        }
        $actors[] = [
            'rid' => $rid->value,
            'character_id' => $characterId,
            'offers' => $flags,
            'evidence' => DirectorSceneCatalog::evidence($flags, $targets, $rid->value),
        ];
    }

    return $actors;
}

/**
 * Copies one JSON object into arrays the target checks can read.
 */
function sceneValue(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        $converted = [];
        foreach (get_object_vars($value) as $key => $item) {
            $converted[$key] = sceneValue($item);
        }

        return $converted;
    }
    if (is_array($value)) {
        return array_map(sceneValue(...), $value);
    }

    return $value;
}
