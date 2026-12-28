<?php

/**
 * Handles dialogue.combat_bark: one short line an NPC calls out while it fights, decided, voiced, cancelled and receipted on its own.
 *
 * A single request claims the playthrough cooldown under the active dialogue lock.
 * Two fighters may share that check when they name each other's chain, arrive within
 * two seconds and the first bark is still live. Each still needs its own registered
 * speaker, current session, model and independent queue message. A refusal returns
 * 200 skipped. An admission returns 202 before generating one short line.
 *
 * A bark lives in its own queue scope (combat_bark) for 15 seconds. A
 * cancel with combat_bark_only names the chain and session and cannot reach
 * other dialogue. A playback receipt is the game's ordinary one, without a
 * speaker; it counts only for the delivered bark of the exact message,
 * request, playthrough, session and chain, whose stored result still names
 * the speaker RID and character the bark was queued for, while that
 * playthrough is active and the session its current load. A stale session, a
 * changed speaker, or an expired bark produces no result.
 *
 * The clock is injected, so tests can drive the period exactly. The period
 * comes from the setting dialogue.combat_barks.cooldown_seconds through
 * ConfigManager::getForCharacter() only once the settings registry declares
 * that key; until then every NPC uses 30 seconds (period()).
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\CombatBark;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QueuedMessage;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Lib\Logger;
use Chim\Managers\BookManager\CompanionReading;
use Chim\Managers\CharacterManager\NpcDialogueAudio;
use Chim\Managers\CharacterManager\PronunciationSpeaker;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\PluginManager\UnpromptedSpeech;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class CombatBarkDialogue
{
    public const TYPE = 'dialogue.combat_bark';
    public const KIND = 'combat_bark';
    public const SCOPE = 'combat_bark';
    // The dialogue.cancel flag that cancels one bark and nothing else.
    public const CANCEL_FLAG = 'combat_bark_only';
    // The period setting; used only once the settings registry declares it.
    public const PERIOD_KEY = 'dialogue.combat_barks.cooldown_seconds';
    public const PERIOD_FROM_SETTING = 'setting';
    public const PERIOD_FALLBACK = 'fallback';
    public const MAX_BODY_BYTES = 2048;
    public const LIFETIME_SECONDS = 15;

    public const ACCEPTED = 'accepted';
    public const SKIPPED = 'skipped';
    public const INACTIVE = 'inactive_playthrough';

    // A bark is one shouted line: shorter than a companion comment.
    private const MAX_WORDS = 12;
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // Work that means something else is being said; a bark waits for all of it.
    private const BUSY_SCOPES = ['player', 'user_input', 'companion_comment', self::SCOPE];

    private readonly Closure $clock;
    private readonly ConfigManager $config;

    /**
     * Uses the given queue and clock; the clock is only replaced in tests, and should be the queue's clock too.
     *
     * @param Closure(): DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly MessageHandler $messages,
        ?Closure $clock = null,
        ?ConfigManager $config = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
        $this->config = $config ?? new ConfigManager();
    }

    /**
     * Creates the handler the API uses, with the real queue and clock; Database::boot() must have run.
     */
    public static function createDefault(): self
    {
        return new self(MessageHandler::createDefault());
    }

    /**
     * Returns the bark request in its stored form, or fails on anything the game could not have sent.
     *
     * The optional partner chain links two separate requests from one combat check.
     *
     * @param array<string, mixed> $wire
     * @return array{type: string, playthrough_id: string, session_id: string, chain_id: string, gamets: int, gametm: int,
     *     speaker_rid: string, speaker_character_id: int, partner_chain?: string}
     * @throws InvalidArgumentException When a field is missing or invalid, or a retired load field is sent.
     */
    public static function validate(array $wire): array
    {
        if (($wire['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('Expected a combat bark request.');
        }
        foreach (['load_generation', 'client_load_id'] as $field) {
            if (array_key_exists($field, $wire)) {
                throw new InvalidArgumentException("The {$field} field belongs to the retired load fence; send playthrough_id and session_id.");
            }
        }
        $rid = RuntimeId::tryParse($wire['speaker_rid'] ?? null);
        $npcId = $wire['speaker_character_id'] ?? null;
        if ($rid === null || $rid->isPlayer() || !is_int($npcId) || $npcId <= 0 || $npcId > 2147483647) {
            throw new InvalidArgumentException('A registered NPC speaker is required.');
        }

        $input = [
            'type' => self::TYPE,
            'playthrough_id' => self::uuid($wire['playthrough_id'] ?? null, 'playthrough_id'),
            'session_id' => self::uuid($wire['session_id'] ?? null, 'session_id'),
            'chain_id' => self::uuid($wire['chain_id'] ?? null, 'chain_id'),
            'gamets' => self::gameTime($wire['gamets'] ?? null, 'gamets'),
            'gametm' => self::gameTime($wire['gametm'] ?? null, 'gametm'),
            'speaker_rid' => $rid->value,
            'speaker_character_id' => $npcId,
        ];
        if (($wire['multichat'] ?? false) === true) {
            $input['multichat'] = true;
            $input['conversation_id'] = self::uuid($wire['conversation_id'] ?? null, 'conversation_id');
            $input['generations'] = ($wire['generations'] ?? null) === 1 ? 1 : 2;
        }
        if (isset($input['multichat']) && array_key_exists('partner_chain', $wire)) {
            $input['partner_chain'] = self::uuid($wire['partner_chain'], 'partner_chain');
            if ($input['partner_chain'] === $input['chain_id']) {
                throw new InvalidArgumentException('A bark cannot be its own partner.');
            }
        }

        return $input;
    }

    /**
     * Makes the one decision for this bark under the dialogue lock, and queues it when it is admitted.
     *
     * Every check that does not write runs first; the shared bark time is
     * moved last, and only together with the queued bark. A stale session or
     * a chain already decided is skipped without a stored request; any other
     * refusal stores the request as cancelled, as companion comments do.
     *
     * @param array<string, mixed> $input A request returned by validate().
     * @return array{outcome: string, reason?: string, period?: array{seconds: int, source: string},
     *     request?: MessageRequest, message_id?: int, expires?: DateTimeImmutable}
     */
    public function accept(array $input): array
    {
        if ($this->config->getForCharacter(ConfigManager::COMBAT_BARKS_ENABLED, $input['speaker_character_id']) !== true) {
            return ['outcome' => self::SKIPPED, 'reason' => 'disabled'];
        }
        // Overrides and dialogue.unprompted.decide may skip or claim the bark before anything is stored.
        $decision = UnpromptedSpeech::decide('combat_bark', $input['playthrough_id'], $input['gamets'], [], $input['speaker_character_id']);
        if ($decision['outcome'] !== UnpromptedSpeech::SPEAK) {
            return ['outcome' => self::SKIPPED, 'reason' => (string) $decision['reason']];
        }
        $received = $this->now();
        $expires = $received->modify('+' . self::LIFETIME_SECONDS . ' seconds');
        $outcome = Playthrough::withActivePlaythrough($input['playthrough_id'], function () use ($input, $expires): array {
            $playthrough = $input['playthrough_id'];
            $record = CombatBark::open($playthrough);
            if (!Playthrough::companionCommentSessionMatches($playthrough, $input['session_id'])) {
                return ['outcome' => self::SKIPPED, 'reason' => 'stale_session'];
            }
            if ($record->requestId($input['chain_id'], $input['session_id']) !== null) {
                return ['outcome' => self::SKIPPED, 'reason' => 'duplicate_chain'];
            }

            $now = $this->now();
            $request = $this->messages->createRequest(self::SCOPE, $input, $now);
            $npcId = $input['speaker_character_id'];
            $actor = RuntimeReferenceResolver::createDefault()
                ->resolve(ActorReferenceResolver::REFERENCE_TYPE, $input['speaker_rid'], $request->requestId);
            $resolved = $actor->stableId === $npcId;
            $period = $resolved ? $this->period($npcId) : null;
            // A longer per-NPC cooldown cannot be shortened by pairing with another fighter.
            $partner = $resolved && isset($input['partner_chain']) ? $record->partnerCharacter($input, $now) : null;
            $paired = $partner !== null && $this->period($partner)['seconds'] >= $period['seconds'];
            $reason = $this->refusal($input, $resolved, $actor->formId, $now, $expires, $paired);
            if ($reason === null && !$paired && !$this->admission($playthrough)->admit($period['seconds'], $now)) {
                $reason = 'cooling_down';
            }
            DialogueRequest::create(
                $request->requestId, $request->createdAt, self::TYPE, $input['gamets'], $input['gametm'], $input['chain_id'],
                $input['speaker_rid'], RuntimeId::PLAYER, $resolved ? $npcId : null, null, self::SCOPE, $input, $now
            );
            if ($reason !== null) {
                DialogueRequest::markCancelled($request->requestId, $now);
                return ['outcome' => self::SKIPPED, 'reason' => $reason] + ($period === null ? [] : ['period' => $period]);
            }

            $message = $this->messages->enqueue($request, 'dialogue', $expires);
            return ['outcome' => self::ACCEPTED, 'period' => $period, 'request' => $request, 'message_id' => $message->id,
                'expires' => $expires];
        }, serializeDialogue: true);

        return ($outcome['outcome'] ?? null) === Playthrough::ACCEPTED ? $outcome['result'] : ['outcome' => self::INACTIVE];
    }

    /**
     * Produces and publishes the admitted bark's single line; a failure, a stale load or a changed speaker publishes nothing.
     *
     * Runs after the 202 has gone out. The queue, the load and the speaker are
     * checked again between the model and the voice, and once more under the
     * dialogue lock when the line is committed together with its pending
     * speech event. A voice that is missing or fails leaves a text-only line.
     *
     * @param array<string, mixed> $input A request returned by validate().
     * @param array{request: MessageRequest, message_id: int, expires: DateTimeImmutable} $accepted What accept() returned.
     */
    public function generate(array $input, array $accepted): void
    {
        $request = $accepted['request'];
        $id = $accepted['message_id'];
        $expires = $accepted['expires'];
        $npcId = $input['speaker_character_id'];
        $current = fn (): bool => $this->now() < $expires
            && QueuedMessage::findById($id)?->getStatus() === MessageStatus::Pending
            && Playthrough::findActiveId() === $input['playthrough_id']
            && Playthrough::companionCommentSessionMatches($input['playthrough_id'], $input['session_id']);
        try {
            $npc = Npc::findByCharacterId($npcId);
            $llmId = NpcDialogueModel::connectorFor($npcId, NpcDialogueModel::activeMode())['connector_id'];
            if (!$current() || $npc === null || $llmId === null) {
                return;
            }
            $name = $npc->getCanonicalName();
            $ttsId = false;
            $release = DialogueRechat::acquireGeneration($input, static fn (): bool => !$current());
            try {
                $text = $this->line($input, $request, $npc, $name, $llmId, $expires, $ttsId);
            } finally {
                $release?->__invoke();
            }
            if ($text === null || !$current()) {
                return;
            }
            $text = self::turnHooks($input, $name)->replyText($request->requestId, $text, accept: UnpromptedLine::read(...));
            $audio = $this->voice($input, $request, $text, $ttsId);
            $speech = ['text' => $text, 'listener_rid' => RuntimeId::PLAYER, 'audio_file' => $audio['cache_key'] ?? ''];
            $envelope = Playthrough::withActivePlaythrough($input['playthrough_id'], function () use (
                $input, $request, $id, $speech, $name, $current
            ) {
                // The speaker must still be the same NPC when its line is committed.
                $actor = RuntimeReferenceResolver::createDefault()
                    ->resolve(ActorReferenceResolver::REFERENCE_TYPE, $input['speaker_rid'], $request->requestId);
                if (!$current() || $actor->stableId !== $input['speaker_character_id']) {
                    return null;
                }
                ContextManager::createDefault()->record(self::speechEvent($input, $request->requestId, $name, $speech['text']), [
                    ContextManager::MESSAGE_ID => $id,
                ] + DialogueEventRecorder::conversationMetadata($input));
                $message = $this->messages->complete($id, [
                    'type' => 'dialogue.result',
                    'session_id' => $input['session_id'],
                    'origin_request_id' => $request->requestId,
                    'chain_id' => $input['chain_id'],
                    ...array_intersect_key($input, ['conversation_id' => true]),
                    'result' => [
                        'kind' => self::KIND,
                        'speaker_rid' => $input['speaker_rid'],
                        'speaker_character_id' => $input['speaker_character_id'],
                        'requires_audio' => false,
                        'speech' => $speech,
                    ],
                ], announceNow: false);
                DialogueRequest::markCompleted($request->requestId, $this->now());
                return $message;
            }, serializeDialogue: true);
            if (isset($envelope['result'])) {
                $this->messages->announce($envelope['result']);
                self::turnHooks($input, $name)->completed($request->requestId, $text);
            }
        } catch (GenerationCancelled) {
            return;
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'CombatBark', "Combat bark {$request->requestId} failed (" . $exception::class . ').');
        } finally {
            $status = QueuedMessage::findById($id)?->getStatus();
            if ($status === MessageStatus::Pending) {
                try {
                    $this->messages->cancel($id);
                } catch (Throwable) {
                    // The original failure, already logged, is more useful than a second state error.
                }
            }
            if (in_array($status, [MessageStatus::Pending, MessageStatus::Cancelled, MessageStatus::Expired], true)) {
                DialogueRequest::markCancelled($request->requestId, $this->now());
            }
        }
    }

    /**
     * Returns the chain and session a combat_bark_only cancel names, or fails when either is missing or a request is named.
     *
     * @param array<string, mixed> $cancel What DialogueCancelHandler::validate() returned.
     * @param array<string, mixed> $input The decoded cancel body.
     * @return array{chain_id: string, session_id: string}
     * @throws InvalidArgumentException When the cancel cannot name exactly one bark.
     */
    public static function cancelTarget(array $cancel, array $input): array
    {
        $session = $input['session_id'] ?? null;
        $chain = $cancel['chain_id'] ?? null;
        if (!is_string($session) || !is_string($chain) || preg_match(self::UUID_PATTERN, $session) !== 1
            || preg_match(self::UUID_PATTERN, $chain) !== 1 || isset($cancel['request_id'])
            || ($input['companion_comment_only'] ?? false) === true) {
            throw new InvalidArgumentException('Cancelling a combat bark requires its chain and session, and nothing else.');
        }

        return ['chain_id' => $chain, 'session_id' => $session];
    }

    /**
     * Cancels the undelivered bark of one chain and session, under the dialogue lock; null when the playthrough is not active.
     *
     * Only messages of the combat_bark scope that belong to that bark's
     * request are touched, so no other dialogue can be cancelled this way.
     * The bark time stays as it is: a cancelled bark still used its turn.
     */
    public function cancel(string $playthrough, string $chain, string $session): ?int
    {
        $outcome = Playthrough::withActivePlaythrough($playthrough, function () use ($playthrough, $chain, $session): int {
            $request = CombatBark::open($playthrough)->requestId($chain, $session);
            if ($request === null) {
                return 0;
            }
            $ids = $this->messages->cancelInScopes([self::SCOPE], [$request]);
            // Only a request still pending changes; a completed or already cancelled one keeps its status.
            DialogueRequest::markCancelled($request, $this->now());
            if ($ids !== []) {
                ContextManager::createDefault()->cancelDialogueForMessages($ids, 'combat_bark_retired');
            }
            return count($ids);
        }, serializeDialogue: true);

        return ($outcome['outcome'] ?? null) === Playthrough::ACCEPTED ? $outcome['result'] : null;
    }

    /**
     * Tells whether a playback report belongs to this delivered bark: same message, request, playthrough, session and chain.
     *
     * The report is the game's ordinary one and names no speaker. The speaker
     * is bound on the server instead: the delivered result must be the bark
     * line of the speaker RID and character the bark was queued for. Read
     * under the dialogue lock the receipt route already holds; the playthrough
     * must still be the active one and the session its current load.
     *
     * @param array<string, mixed> $receipt What DialogueSpokenHandler::validate() returned, with the body's session_id added.
     */
    public static function receiptMatches(QueuedMessage $queued, array $receipt): bool
    {
        $origin = $queued->getRequestPayload() ?? [];
        $envelope = $queued->getPayload() ?? [];
        $result = is_array($envelope['result'] ?? null) ? $envelope['result'] : [];
        $session = $receipt['session_id'] ?? null;
        $request = $receipt['request_id'] ?? null;
        $chain = $receipt['chain_id'] ?? null;
        $speaker = RuntimeId::tryParse($origin['speaker_rid'] ?? null);
        $character = $origin['speaker_character_id'] ?? null;

        return $queued->getRequestScope() === self::SCOPE
            && $queued->getStatus() === MessageStatus::Delivered
            && $queued->getId() === $receipt['message_id']
            && ($origin['type'] ?? null) === self::TYPE
            && is_string($request) && $queued->getRequestId() === $request && ($envelope['origin_request_id'] ?? null) === $request
            && ($origin['playthrough_id'] ?? null) === $receipt['playthrough_id']
            && is_string($chain) && ($origin['chain_id'] ?? null) === $chain && ($envelope['chain_id'] ?? null) === $chain
            && is_string($session) && ($origin['session_id'] ?? null) === $session && ($envelope['session_id'] ?? null) === $session
            && ($envelope['type'] ?? null) === 'dialogue.result' && ($result['kind'] ?? null) === self::KIND
            && $speaker !== null && !$speaker->isPlayer() && ($result['speaker_rid'] ?? null) === $speaker->value
            && is_int($character) && ($result['speaker_character_id'] ?? null) === $character
            && Playthrough::findActiveId() === $receipt['playthrough_id']
            && Playthrough::companionCommentSessionMatches($receipt['playthrough_id'], $session);
    }

    /**
     * Returns the period that applies to one NPC and where it came from.
     *
     * The setting is read through getForCharacter() (the NPC's value, else its
     * profile's, else the global one) only when the registry declares the key.
     * Until then, and for a value outside 10 to 600 seconds, the period is the
     * fallback of 30 seconds.
     *
     * @return array{seconds: int, source: string}
     */
    public function period(int $characterId): array
    {
        try {
            ConfigManager::normalizeKey(self::PERIOD_KEY);
        } catch (InvalidArgumentException) {
            return ['seconds' => CombatBarkAdmission::DEFAULT_SECONDS, 'source' => self::PERIOD_FALLBACK];
        }
        $seconds = $this->config->getForCharacter(self::PERIOD_KEY, $characterId);
        if (!is_int($seconds) || $seconds < CombatBarkAdmission::MIN_SECONDS || $seconds > CombatBarkAdmission::MAX_SECONDS) {
            Logger::log(Logger::INFO, 'CombatBark', 'The combat bark period setting is out of range; 30 seconds are used.');
            return ['seconds' => CombatBarkAdmission::DEFAULT_SECONDS, 'source' => self::PERIOD_FALLBACK];
        }

        return ['seconds' => $seconds, 'source' => self::PERIOD_FROM_SETTING];
    }

    /**
     * Returns why a bark may not be spoken, without writing anything, or null when only the period is left to check.
     *
     * @param array<string, mixed> $input
     */
    private function refusal(array $input, bool $resolved, mixed $formId, DateTimeImmutable $now, DateTimeImmutable $expires, bool $paired): ?string
    {
        $npcId = $input['speaker_character_id'];
        if (!$resolved) {
            return 'unresolved_speaker';
        }
        if ($now >= $expires) {
            return 'expired';
        }
        if (Npc::findByCharacterId($npcId) === null) {
            return 'unknown_npc';
        }
        $model = NpcDialogueModel::connectorFor($npcId, NpcDialogueModel::activeMode());
        if ($model['source'] === NpcVoice::SOURCE_FALLBACK || $model['connector_id'] === null) {
            return 'no_model';
        }
        $busy = [...self::BUSY_SCOPES, CompanionReading::QUEUE_SCOPE, 'narrator:' . $input['playthrough_id']];
        if ($paired) {
            $busy = array_diff($busy, [self::SCOPE]);
        }
        if (QueuedMessage::hasLiveInScopes($busy, $now) || CompanionReading::hasPendingPassage($input['playthrough_id'], $input['session_id'])) {
            return 'busy';
        }

        return null;
    }

    /**
     * Returns the admission that reads and writes the playthrough's single bark time inside the open transaction.
     */
    private function admission(string $playthrough): CombatBarkAdmission
    {
        $record = CombatBark::open($playthrough);

        return new CombatBarkAdmission(
            static fn (): ?DateTimeImmutable => $record->lastAdmitted(),
            static function (DateTimeImmutable $moment) use ($record): void {
                $record->recordAdmitted($moment);
            }
        );
    }

    /**
     * Asks the NPC's conversation model for one shouted line and returns it, or null when the answer is unusable or late.
     *
     * Partial provider updates are never sent to the game.
     *
     * @param array<string, mixed> $input
     */
    private function line(
        array $input,
        MessageRequest $request,
        Npc $npc,
        string $name,
        int $llmId,
        DateTimeImmutable $expires,
        int|false|null &$ttsId,
    ): ?string {
        $language = NpcVoice::replyLanguage($this->config, $input['speaker_character_id'], $ttsId);
        $prompt = [
            ['role' => 'system', 'content' => "Speak as {$name}. " . PromptWording::resolve('combat_bark', PromptWording::COMBAT_BARK) . ' '
                . 'Call out one brief battle cry, at most ' . self::MAX_WORDS . ' words, spoken aloud. No actions. '
                . 'Nobody has said anything to you. '
                . 'Do not claim a victory, a kill, a death, an injury, or facts about any opponent. '
                . PromptManager::replyInstructions($language, self::MAX_WORDS)],
            ['role' => 'system', 'content' => PromptManager::shortSpeechContext($npc, $input, talksToPlayer: true)],
            ['role' => 'user', 'content' => '[Game event: You are fighting. Call out your brief line now.]'],
        ];
        // The every-turn hooks see the bark as turnKind bark.
        $prompt = self::turnHooks($input, $name)->prompt($request->requestId, $prompt);
        $parser = new DialogueResponseParser(speechOnly: true);
        $llmRequest = new LLMRequest(
            messages: $prompt, jsonMode: true, jsonSchema: $parser->getJsonSchema(), responseParser: $parser,
            connectTimeout: 3.0, readTimeout: 10.0, totalTimeout: 10.0, maxResponseBytes: 16384,
            meta: ['purpose' => self::KIND, 'request_id' => $request->requestId],
        );
        $response = LLMWrapper::forDialogue($llmId)->run($llmRequest, function () use ($expires): bool {
            return $this->now() < $expires;
        });
        $data = $response?->data;
        $text = trim(is_string($data['message'] ?? null) ? $data['message'] : '');
        return UnpromptedLine::read($text);
    }

    /**
     * Returns the every-turn plugin hooks of one bark, as turnKind bark.
     *
     * @param array<string, mixed> $input
     */
    private static function turnHooks(array $input, string $name): DialogueTurnHooks
    {
        return new DialogueTurnHooks(TurnKind::BARK, $input['playthrough_id'], $input['gamets'], $input['speaker_character_id'], $name, $input['chain_id']);
    }

    /**
     * Voices the bark with the NPC's voice. A missing or failed voice leaves a text-only line.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    private function voice(array $input, MessageRequest $request, string $text, int|false|null $ttsId): ?array
    {
        $npcId = $input['speaker_character_id'];
        $voiceId = Npc::findVoiceId($npcId);
        $voice = ['voice_id' => is_string($voiceId) ? $voiceId : '', 'fallback_voice_id' => null];
        $filterId = Npc::findVoiceFilter($npcId);
        // Barks carry no live form. Keep distinctive saved voices, but let combat take priority over sneaking.
        if ($filterId === VoiceFilterCatalog::NONE || $filterId === 'sneaking') {
            $filterId = 'combat';
        }
        try {
            $filter = new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));
            return NpcDialogueAudio::synthesize(
                $input, [], $text, $voice, $ttsId === false ? NpcVoice::connectorId($npcId) : $ttsId,
                $filter, $filterId, $request->requestId,
                PronunciationSpeaker::fromVerifiedSpeaker($input['speaker_rid'], $npcId)
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'CombatBark', "Request {$request->requestId}: combat bark sent without audio (" . $exception::class . ').');
            return null;
        }
    }

    /**
     * Builds the pending speech event of a bark: the NPC calls out to the player, marked with source combat_bark.
     *
     * @param array<string, mixed> $input
     */
    private static function speechEvent(array $input, string $requestId, string $name, string $text): ContextEventInput
    {
        return ContextEventInput::fromArray([
            'playthrough_id' => $input['playthrough_id'],
            'event_type' => ContextEventType::Dialogue->value,
            'gamets' => $input['gamets'],
            'gametm' => $input['gametm'],
            'characters_present' => [
                ['rid' => $input['speaker_rid'], 'role' => 'speaker'],
                ['rid' => RuntimeId::PLAYER, 'role' => 'listener'],
            ],
            'payload' => ['text' => $text, 'speaker_name' => $name, 'source' => self::KIND],
            'request_id' => $requestId,
            'chain_id' => $input['chain_id'],
        ]);
    }

    /**
     * Returns the current time from the injected clock, in UTC.
     */
    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Returns a request UUID in its canonical lowercase form.
     */
    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }

    /**
     * Returns a non-negative integer game time.
     */
    private static function gameTime(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException("The {$field} field must be a non-negative integer.");
        }

        return $value;
    }
}
