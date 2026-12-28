<?php

/**
 * Handles dialogue.npc_greeting: one line an opted-in NPC speaks when the player comes back after two game days.
 *
 * The game sends the companion comment's fields. The server resolves that exact
 * actor, reads the NPC's auto-greeting setting (profile, then an explicit NPC
 * Off), and leases one attempt for the newest retained direct exchange or
 * audible greeting. The line is queued in the companion_comment scope for 15
 * seconds, as one speech part. The result kind and the stored source are
 * npc_greeting. The server does not retry. A synchronous skip names one
 * bounded reason. Playback that was heard keeps the lease's claim. A
 * npc_greeting_only cancel of this playthrough, ready session and chain,
 * a skipped receipt, or a failed line releases it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Dao\NpcGreetingDAO;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Location;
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
use Chim\Lib\PlayerName;
use Chim\Managers\BookManager\CompanionReading;
use Chim\Managers\CharacterManager\NpcDialogueAudio;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\CharacterManager\PronunciationSpeaker;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\DialogueTurnHooks;
use Chim\Managers\PluginManager\UnpromptedSpeech;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class NpcGreetingDialogue
{
    public const TYPE = 'dialogue.npc_greeting';
    public const CAPABILITY = 'npc_auto_greeting';
    public const SOURCE = 'npc_greeting';
    public const KIND = 'npc_greeting';
    public const CANCEL_FLAG = 'npc_greeting_only';
    public const SCOPE = 'companion_comment';
    public const SETTING = ConfigManager::AUTO_GREETING_ENABLED;
    public const GAP_TICKS = 20_000_000;
    public const LEASE_SECONDS = 90;
    public const LIFETIME_SECONDS = 15;
    public const SPACING_SECONDS = 30;
    public const MAX_BODY_BYTES = 2048;
    public const SENTINEL_ANCHOR = '0';

    public const ACCEPTED = 'accepted';
    public const SKIPPED = 'skipped';
    public const INACTIVE = 'inactive_playthrough';

    public const BUSY = 'busy';
    public const DISABLED = 'disabled';
    public const STALE = 'stale';
    public const TOO_SOON = 'too_soon';
    public const UNSUPPORTED = 'unsupported';
    public const ALREADY_PLAYED = 'already_played';

    /** @var list<string> */
    public const REASONS = [
        self::BUSY,
        self::DISABLED,
        self::STALE,
        self::TOO_SOON,
        self::UNSUPPORTED,
        self::ALREADY_PLAYED,
    ];

    /** @var list<string> */
    public const RETRYABLE = [self::BUSY];

    private const MAX_WORDS = 20;
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /** @var list<string> */
    private const BUSY_SCOPES = ['player', 'user_input', 'companion_comment', 'combat_bark'];

    private readonly Closure $clock;

    /**
     * @param Closure(): DateTimeImmutable|null $clock
     * @param Closure(array<string, mixed>, MessageRequest, Npc, string, int, DateTimeImmutable): (?string)|null $lines
     *        Replaces the conversation model. Production leaves this null.
     * @param Closure(array<string, mixed>, int, string, string, array{instruction: string, situation: string}, string, string): array{messages: list<array{role: string, content: string}>, forced: array<string, string>}|null $prompt
     *        Builds the whole dialogue prompt (unpromptedLinePrompt() in api/v1/dialogue/request.php) with the
     *        greeting in place of a player's line. Without it the greeting is written from the profile alone.
     */
    public function __construct(
        private readonly MessageHandler $messages,
        ?Closure $clock = null,
        private readonly ?Closure $lines = null,
        private readonly ?Closure $prompt = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Creates the handler the API uses. Database::boot() must have run.
     *
     * @param Closure|null $prompt The dialogue prompt builder; see the constructor.
     */
    public static function createDefault(?Closure $prompt = null): self
    {
        return new self(MessageHandler::createDefault(), prompt: $prompt);
    }

    /**
     * Returns the greeting request in its stored form.
     *
     * Only the companion comment's fields are kept. Retired load fields are refused.
     *
     * @param array<string, mixed> $wire
     * @return array{type: string, playthrough_id: string, session_id: string, chain_id: string, gamets: int, gametm: int, speaker_rid: string, speaker_character_id: int}
     * @throws InvalidArgumentException When a field is missing or invalid, or a retired load field is sent.
     */
    public static function validate(array $wire): array
    {
        if (($wire['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('Expected an NPC greeting request.');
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

        return [
            'type' => self::TYPE,
            'playthrough_id' => self::uuid($wire['playthrough_id'] ?? null, 'playthrough_id'),
            'session_id' => self::uuid($wire['session_id'] ?? null, 'session_id'),
            'chain_id' => self::uuid($wire['chain_id'] ?? null, 'chain_id'),
            'gamets' => self::gameTime($wire['gamets'] ?? null, 'gamets'),
            'gametm' => self::gameTime($wire['gametm'] ?? null, 'gametm'),
            'speaker_rid' => $rid->value,
            'speaker_character_id' => $npcId,
        ];
    }

    /**
     * Decides one greeting under the dialogue lock.
     *
     * A skip writes no reservation. An admission leases the anchor and queues
     * one companion-comment message. The caller sends 202 only for an admission.
     *
     * @param array<string, mixed> $input A request returned by validate().
     * @return array{outcome: string, reason?: string, request?: MessageRequest, message_id?: int, expires?: DateTimeImmutable, anchor_key?: string}
     */
    public function accept(array $input): array
    {
        // Overrides and dialogue.unprompted.decide may skip or claim the greeting before anything is stored.
        $decision = UnpromptedSpeech::decide('greeting', $input['playthrough_id'], $input['gamets'], [], $input['speaker_character_id']);
        if ($decision['outcome'] !== UnpromptedSpeech::SPEAK) {
            return ['outcome' => self::SKIPPED, 'reason' => (string) $decision['reason']];
        }
        $now = $this->now();
        $expires = $now->modify('+' . self::LIFETIME_SECONDS . ' seconds');
        $leasedUntil = $now->modify('+' . self::LEASE_SECONDS . ' seconds');
        $outcome = Playthrough::withActivePlaythrough($input['playthrough_id'], function () use ($input, $now, $expires, $leasedUntil): array {
            $playthrough = $input['playthrough_id'];
            $npcId = $input['speaker_character_id'];
            if (!Playthrough::companionCommentSessionMatches($playthrough, $input['session_id'])) {
                return $this->skip(self::STALE);
            }
            $request = $this->messages->createRequest(self::SCOPE, $input, $now);
            $actor = RuntimeReferenceResolver::createDefault()
                ->resolve(ActorReferenceResolver::REFERENCE_TYPE, $input['speaker_rid'], $request->requestId);
            if ($actor->stableId !== $npcId) {
                return $this->skip(self::STALE);
            }
            if ((new ConfigManager())->getForCharacter(self::SETTING, $npcId) !== true) {
                return $this->skip(self::DISABLED);
            }
            $anchor = NpcGreetingDAO::latestAnchor($playthrough, $npcId, $input['gamets']);
            $anchorKey = $anchor['key'] ?? self::SENTINEL_ANCHOR;
            $anchorGamets = $anchor['gamets'] ?? 0;
            if ($input['gamets'] - $anchorGamets < self::GAP_TICKS) {
                return $this->skip(self::TOO_SOON);
            }
            if (NpcGreetingDAO::keptForAnchor($playthrough, $npcId, $anchorKey)) {
                return $this->skip(self::ALREADY_PLAYED);
            }
            NpcGreetingDAO::releaseRecoverable($playthrough, $npcId, $now);
            if (NpcGreetingDAO::leaseHeld($playthrough, $npcId, $anchorKey, $now)) {
                return $this->skip(self::BUSY);
            }
            $busyScopes = [...self::BUSY_SCOPES, CompanionReading::QUEUE_SCOPE, 'narrator:' . $playthrough];
            if (QueuedMessage::hasLiveInScopes($busyScopes, $now)
                || QueuedMessage::existsNewerInScope(self::SCOPE, $now->modify('-' . self::SPACING_SECONDS . ' seconds'))
                || CompanionReading::hasPendingPassage($playthrough, $input['session_id'])) {
                return $this->skip(self::BUSY);
            }
            try {
                $model = NpcDialogueModel::connectorFor($npcId, NpcDialogueModel::activeMode());
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'NpcGreeting', 'Greeting model unavailable (' . $exception::class . ').');
                return $this->skip(self::UNSUPPORTED);
            }
            if ($model['connector_id'] === null || $model['source'] === NpcVoice::SOURCE_FALLBACK) {
                return $this->skip(self::UNSUPPORTED);
            }

            $message = $this->messages->enqueue($request, 'dialogue', $expires);
            DialogueRequest::create(
                $request->requestId,
                $request->createdAt,
                self::TYPE,
                $input['gamets'],
                $input['gametm'],
                $input['chain_id'],
                $input['speaker_rid'],
                RuntimeId::PLAYER,
                $npcId,
                null,
                self::SOURCE,
                $input,
                $now
            );
            NpcGreetingDAO::lease(
                $playthrough,
                $npcId,
                $input['speaker_rid'],
                $anchorKey,
                $anchorGamets,
                $input['gamets'],
                $input['gametm'],
                $request->requestId,
                $input['session_id'],
                $input['chain_id'],
                $leasedUntil
            );

            return [
                'outcome' => self::ACCEPTED,
                'request' => $request,
                'message_id' => $message->id,
                'expires' => $expires,
                'anchor_key' => $anchorKey,
                'anchor_gamets' => $anchorGamets,
            ];
        }, serializeDialogue: true);

        return ($outcome['outcome'] ?? null) === Playthrough::ACCEPTED ? $outcome['result'] : ['outcome' => self::INACTIVE];
    }

    /**
     * Writes one speech-only line for an admitted greeting, or releases the lease when it cannot.
     *
     * The result kind is npc_greeting. The queue scope stays companion_comment.
     * It is one part: no narration parts and no follow-up. $lines, when set,
     * supplies the text and does not call a provider.
     *
     * @param array<string, mixed> $input
     * @param array{request: MessageRequest, message_id: int, expires: DateTimeImmutable, anchor_gamets?: int} $accepted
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
            if (!$current() || $npc === null || !is_int($llmId)) {
                return;
            }
            $name = $npc->getCanonicalName();
            $ttsId = false;
            $text = $this->lines !== null
                ? ($this->lines)($input, $request, $npc, $name, $llmId, $expires)
                : $this->line(
                    $input, $request, $npc, $name, $llmId, $expires, $ttsId,
                    $accepted['anchor_gamets'] ?? 0, str_starts_with($accepted['anchor_key'] ?? '', 'greeting:')
                );
            if ($text === null || !$current()) {
                return;
            }
            $text = self::turnHooks($input, $name)->replyText($request->requestId, $text, accept: UnpromptedLine::read(...));
            $audio = $this->voice($input, $request, $text, $ttsId);
            $speech = ['text' => $text, 'listener_rid' => RuntimeId::PLAYER, 'audio_file' => $audio['cache_key'] ?? ''];
            $envelope = Playthrough::withActivePlaythrough($input['playthrough_id'], function () use (
                $input, $request, $id, $speech, $name, $current
            ) {
                $actor = RuntimeReferenceResolver::createDefault()
                    ->resolve(ActorReferenceResolver::REFERENCE_TYPE, $input['speaker_rid'], $request->requestId);
                if (!$current() || $actor->stableId !== $input['speaker_character_id']) {
                    return null;
                }
                ContextManager::createDefault()->record(self::speechEvent($input, $request->requestId, $name, $speech['text']), [
                    ContextManager::MESSAGE_ID => $id,
                ]);
                $message = $this->messages->complete($id, [
                    'type' => 'dialogue.result',
                    'session_id' => $input['session_id'],
                    'origin_request_id' => $request->requestId,
                    'chain_id' => $input['chain_id'],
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
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'NpcGreeting', "NPC greeting {$request->requestId} failed (" . $exception::class . ').');
        } finally {
            $status = QueuedMessage::findById($id)?->getStatus();
            if ($status === MessageStatus::Pending) {
                $this->messages->cancel($id);
                $status = QueuedMessage::findById($id)?->getStatus();
            }
            if (in_array($status, [MessageStatus::Pending, MessageStatus::Cancelled, MessageStatus::Expired], true)) {
                NpcGreetingDAO::releaseRequest($request->requestId);
                DialogueRequest::markCancelled($request->requestId, $this->now());
            }
        }
    }

    /**
     * Returns the chain and session an npc_greeting_only cancel names.
     *
     * A request id, another only-flag, or a session or chain that is not a UUID is refused
     * here, so this cancel is never handed to ordinary dialogue cancellation.
     *
     * @param array<string, mixed> $cancel What DialogueCancelHandler::validate() returned.
     * @param array<string, mixed> $input The decoded cancel body.
     * @return array{chain_id: string, session_id: string}
     * @throws InvalidArgumentException When the cancel cannot name exactly one greeting.
     */
    public static function cancelTarget(array $cancel, array $input): array
    {
        $session = $input['session_id'] ?? null;
        $chain = $cancel['chain_id'] ?? null;
        if (($input[self::CANCEL_FLAG] ?? false) !== true
            || !is_string($session) || !is_string($chain) || preg_match(self::UUID_PATTERN, $session) !== 1
            || preg_match(self::UUID_PATTERN, $chain) !== 1 || isset($cancel['request_id'])
            || ($input['companion_comment_only'] ?? false) === true
            || array_key_exists('rechat_only', $input)
            || array_key_exists('combat_bark_only', $input)) {
            throw new InvalidArgumentException('Cancelling an NPC greeting requires its encounter and session, and nothing else.');
        }

        return ['chain_id' => $chain, 'session_id' => $session];
    }

    /**
     * Cancels the undelivered greeting of one chain on the ready session, under the dialogue lock.
     *
     * Null when the playthrough is not active. A different session or chain cancels nothing.
     * Only the companion_comment message of this greeting's request is touched, and only a
     * leased row is released. A played or interrupted greeting stays as it is.
     */
    public function cancel(string $playthrough, string $chain, string $session): ?int
    {
        $outcome = Playthrough::withActivePlaythrough($playthrough, function () use ($playthrough, $chain, $session): int {
            if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                return 0;
            }
            $requestId = NpcGreetingDAO::leasedRequest($playthrough, $session, $chain);
            if ($requestId === null) {
                return 0;
            }
            $stored = DialogueRequest::findByRequestId($requestId);
            $payload = $stored?->getRequestPayload() ?? [];
            if ($stored === null || ($payload['type'] ?? null) !== self::TYPE
                || ($payload['playthrough_id'] ?? null) !== $playthrough
                || ($payload['session_id'] ?? null) !== $session
                || ($payload['chain_id'] ?? null) !== $chain) {
                return 0;
            }
            $ids = $this->messages->cancelInScopes([self::SCOPE], [$requestId]);
            if ($ids === []) {
                return 0;
            }
            NpcGreetingDAO::releaseRequest($requestId);
            DialogueRequest::markCancelled($requestId, $this->now());
            ContextManager::createDefault()->cancelDialogueForMessages($ids, 'npc_greeting_retired');

            return count($ids);
        }, serializeDialogue: true);

        return ($outcome['outcome'] ?? null) === Playthrough::ACCEPTED ? $outcome['result'] : null;
    }

    /**
     * Applies a playback report to the leased row of that same request and load.
     */
    public static function applyReceipt(string $requestId, string $playthroughId, string $sessionId, string $playback): void
    {
        NpcGreetingDAO::applyReceipt($requestId, $playthroughId, $sessionId, $playback);
    }

    /**
     * Returns the every-turn plugin hooks of one greeting, as turnKind greeting.
     *
     * @param array<string, mixed> $input
     */
    private static function turnHooks(array $input, string $name): DialogueTurnHooks
    {
        return new DialogueTurnHooks(TurnKind::GREETING, $input['playthrough_id'], $input['gamets'], $input['speaker_character_id'], $name, $input['chain_id']);
    }

    /**
     * Only a direct exchange establishes a past conversation. A previous greeting may have gone unanswered.
     *
     * @return array{instruction: string, situation: string}
     */
    public static function turn(int $gamets, int $anchorGamets, ?string $place = null, bool $previousGreeting = false): array
    {
        $reunion = $anchorGamets > 0 && !$previousGreeting;
        $player = $reunion ? PlayerName::forDisplay() : 'the player';
        $days = intdiv(max(0, $gamets - $anchorGamets), WorldManager::GAMETS_PER_DAY);
        $meeting = $reunion ? "You and {$player} have just met again" : 'You see the player';
        $apart = match (true) {
            $anchorGamets <= 0 => '',
            $previousGreeting => " You last greeted the player about {$days} days ago.",
            default => " The last time you talked with {$player} was about {$days} days ago.",
        };
        $greeting = $reunion ? PromptWording::owned('npc_greeting', ['{{player}}' => $player])
            : PromptWording::resolve('npc_greeting', 'Greet {{player}} in one brief sentence based on what you know of them.', ['{{player}}' => $player]);

        return [
            'instruction' => $meeting . ($place === null ? '' : " at {$place}") . ".{$apart} "
                . $greeting . ' Say at most ' . self::MAX_WORDS . ' words. '
                . 'Write only the words you say aloud: no actions, gestures or stage directions, and no asterisks. '
                . 'Do not address anyone else, do not repeat what you already said, and do not invent facts.',
            'situation' => '',
        ];
    }

    /**
     * Returns the name of the place the player was last seen entering, or null when unknown or hidden from prompts.
     *
     * @param array<string, mixed> $input
     */
    private static function meetingPlace(array $input): ?string
    {
        $locationId = ContextEvent::findLocationIdAt($input['playthrough_id'], $input['gamets'], $input['gametm']);
        $row = $locationId === null ? null : Location::findRow($locationId);

        return $row === null || $row['hidden'] || trim((string) $row['name']) === '' ? null : trim((string) $row['name']);
    }

    /**
     * Asks the NPC's conversation model for one sentence.
     *
     * With the dialogue prompt builder the NPC sees what an ordinary reply sees (profile, memories, history,
     * place and scene), with the greeting as its turn. Without it, only the profile.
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
        int $anchorGamets,
        bool $previousGreeting,
    ): ?string {
        $npcId = $input['speaker_character_id'];
        $language = NpcVoice::replyLanguage(new ConfigManager(), $npcId, $ttsId);
        $replyInstructions = PromptManager::replyInstructions($language, self::MAX_WORDS);
        $turn = self::turn($input['gamets'], $anchorGamets, self::meetingPlace($input), $previousGreeting);
        $hooks = self::turnHooks($input, $name);
        $forced = [];
        if ($this->prompt !== null) {
            ['messages' => $prompt, 'forced' => $forced] = ($this->prompt)(
                $input, $npcId, $name, TurnKind::GREETING, $turn, $replyInstructions, $request->requestId
            );
            // The context sections hook already ran inside the builder; the message hooks still run (API 1.6).
            $prompt = $hooks->messages($request->requestId, $prompt);
        } else {
            $prompt = [
                ['role' => 'system', 'content' => "Speak as {$name}. " . $turn['instruction'] . ' ' . $replyInstructions],
                ['role' => 'system', 'content' => PromptManager::shortSpeechContext($npc, $input, talksToPlayer: true)],
                ['role' => 'user', 'content' => '[Game event: The player is here. Give your brief greeting now.]'],
            ];
            // The every-turn hooks see the greeting as turnKind greeting (API 1.6).
            $prompt = $hooks->prompt($request->requestId, $prompt);
            $forced = $hooks->forcedReplyFields();
        }
        $parser = new DialogueResponseParser(speechOnly: true);
        $llmRequest = new LLMRequest(
            messages: $prompt,
            jsonMode: true,
            jsonSchema: $parser->getJsonSchema(),
            responseParser: $parser,
            connectTimeout: 3.0,
            readTimeout: 12.0,
            totalTimeout: 12.0,
            maxResponseBytes: 32768,
            meta: ['purpose' => self::SOURCE, 'request_id' => $request->requestId],
        );
        $response = LLMWrapper::forDialogue($llmId)->run($llmRequest, function () use ($expires): bool {
            return $this->now() < $expires;
        });
        // The reply fields a plugin forced for this line replace the model's own.
        $data = is_array($response?->data) ? $forced + $response->data : null;
        $text = trim(is_string($data['message'] ?? null) ? $data['message'] : '');
        return UnpromptedLine::read($text);
    }

    /**
     * Voices the line when the NPC has a connector. A missing or failed voice leaves the text.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    private function voice(array $input, MessageRequest $request, string $text, int|false|null $ttsId): ?array
    {
        $npcId = $input['speaker_character_id'];
        if ($ttsId === false) {
            $ttsId = NpcVoice::connectorId($npcId);
        }
        if (!is_int($ttsId)) {
            return null;
        }
        $voiceId = Npc::findVoiceId($npcId);
        $voice = ['voice_id' => is_string($voiceId) ? $voiceId : '', 'fallback_voice_id' => null];
        $filterId = Npc::findVoiceFilter($npcId);
        $filter = $filterId === VoiceFilterCatalog::NONE ? null : new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));
        try {
            return NpcDialogueAudio::synthesize(
                $input,
                [],
                $text,
                $voice,
                $ttsId,
                $filter,
                $filterId,
                $request->requestId,
                PronunciationSpeaker::fromVerifiedSpeaker($input['speaker_rid'], $npcId)
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'NpcGreeting', "Request {$request->requestId}: greeting sent without audio (" . $exception::class . ').');

            return null;
        }
    }

    /**
     * Builds the pending speech event, marked so it is not a direct exchange.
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
            'payload' => ['text' => $text, 'speaker_name' => $name, 'source' => self::SOURCE],
            'request_id' => $requestId,
            'chain_id' => $input['chain_id'],
        ]);
    }

    /**
     * @return array{outcome: string, reason: string}
     */
    private function skip(string $reason): array
    {
        return ['outcome' => self::SKIPPED, 'reason' => $reason];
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
