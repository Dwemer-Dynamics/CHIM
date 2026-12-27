<?php

/**
 * Records game events for a playthrough and selects the context a dialogue is generated from.
 *
 * Events keep the game-sent gamets (game time) and gametm (PC clock tie-breaker) and refer to characters by
 * character_id; runtime IDs that cannot be resolved yet are kept aside and
 * resolved later. The context is returned as structured data; turning it
 * into LLM messages, and long-term memories, knowledge, rumors, world state,
 * and NPC actions, belong to other managers.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Core\DbManager\Dao\MemoryDAO;
use Chim\Core\DbManager\Dao\NpcFavoriteDAO;
use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\Entities\System\BglTask;
use Chim\Managers\BglManager\BglLetters;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\PhysicalObservation;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\VisionDescription;
use Chim\Lib\PlayerName;
use Chim\Lib\SoftFailure;
use Chim\Managers\ActionsManager\ActionsManager;
use Chim\Managers\ActionsManager\ActionsManagerInterface;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\CharacterManager\CharacterManager;
use Chim\Managers\CharacterManager\CharacterManagerInterface;
use Chim\Managers\CharacterManager\ConditionObservation;
use Chim\Managers\CharacterManager\DrunkState;
use Chim\Managers\CharacterManager\ReanimationState;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Managers\MemoryManager\MemoryManagerInterface;
use Chim\Managers\MemoryManager\MemoryRecallQuery;
use Chim\Managers\OghmaManager\OghmaManager;
use Chim\Managers\OghmaManager\OghmaManagerInterface;
use Chim\Managers\OghmaManager\OghmaTopicRouter;
use Chim\Managers\RumorManager\RumorManager;
use Chim\Managers\RumorManager\RumorManagerInterface;
use Chim\Managers\WorldManager\CrosshairDescription;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Managers\WorldManager\WorldManagerInterface;
use Chim\Managers\ContextManager\Normalizer\ContextEventNormalizer;
use Chim\Managers\ContextManager\Normalizer\DialogueEventNormalizer;
use Chim\Managers\ContextManager\Normalizer\LocationEventNormalizer;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\LocationManager\LocationReferenceResolver;
use Chim\Managers\ContextManager\Normalizer\RequiredFieldsNormalizer;
use Chim\Managers\ContextManager\Normalizer\QuestJournalEventNormalizer;
use Chim\Managers\ContextManager\Normalizer\QuestObjectiveEventNormalizer;
use Chim\Workers\Supervisor\WorkerWake;
use Chim\Managers\ContextManager\Normalizer\TimeSkipEventNormalizer;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\ReferenceResolver\UnresolvedReason;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class ContextManager
{
    // How many location events to look through for the last one that had a name.
    private const LOCATION_LOOKBACK = 20;

    // Metadata key that links an NPC reply to the queue message that delivers it.
    public const MESSAGE_ID = 'message_id';

    // The context_metadata key of the action an NPC reply sent, shown again in its line-by-line earlier answer.
    public const REPLY_ACTION = 'reply_action';

    // Metadata key of the ordinary player conversation a dialogue line belongs to (DialogueEventRecorder).
    public const CONVERSATION_ID = 'conversation_id';

    private const LOG_CLASSIFIER = 'ContextManager';
    private const UNRESOLVED = 'unresolved_references';

    // How many recent events are scored for each event that fits in the context.
    private const CANDIDATES_PER_EVENT = 4;
    // The least events read when idle actions are passed over: a room of idle NPCs leaves hundreds after the last thing said.
    private const CANDIDATES_WITHOUT_IDLE_ACTIONS = 600;
    private const MAX_PENDING_DIALOGUE = 10;
    // How many of the newest events of these types every history keeps, outside max_events: the location
    // changes say where the party came from, the time skips why game time jumped between two lines.
    private const KEPT_EVENTS = ['location' => 3, 'time.skip' => 2];
    private const RESOLVE_BATCH = 200;

    // Spoken lines require actual presence when the history is for an NPC.
    // These lists are public so EventTypeRegistry describes each type from what really selects it.
    public const SPOKEN_EVENT_TYPES = ['dialogue', 'ambient_dialogue', 'menu_dialogue'];

    // The spoken lines users can switch out of the context, each with its ConfigManager switch.
    public const SPOKEN_SWITCHES = ['ambient_dialogue' => ConfigManager::CONTEXT_INCLUDE_AMBIENT_DIALOGUE];

    // What an NPC reply stores besides its text, shown again when the prompt writes the NPC's earlier answers.
    private const REPLY_FIELDS = ['mood', 'emotion_intensity', 'gesture', 'lang'];

    // The lines that make a conversation: a bark or an overheard line does not, being a speaker or listener here does.
    private const CONVERSATION_EVENT_TYPES = ['dialogue', 'menu_dialogue'];

    // What happened besides spoken lines, each with its ConfigManager switch for the context.
    // An NPC's history has these when it took part in them or was in the player's party, and the
    // EVERYONE_EVENT_TYPES whatever it did.
    public const SWITCHED_EVENT_TYPES = [
        'npc.action' => ConfigManager::CONTEXT_INCLUDE_NPC_ACTION,
        'player.action' => ConfigManager::CONTEXT_INCLUDE_PLAYER_ACTION,
        'location' => ConfigManager::CONTEXT_INCLUDE_LOCATION,
        'book.read' => ConfigManager::CONTEXT_INCLUDE_BOOK_READ,
        'time.skip' => ConfigManager::CONTEXT_INCLUDE_TIME_SKIP,
        // Private: stored with the NPC as its only character and no party, so only that NPC's history matches it.
        'bgl.thought' => ConfigManager::CONTEXT_INCLUDE_BGL_THOUGHT,
        'bgl.travel' => ConfigManager::CONTEXT_INCLUDE_BGL_TRAVEL,
        'bgl.diary' => ConfigManager::CONTEXT_INCLUDE_BGL_DIARY,
        // Stored with the NPCs who talked as its characters and no party, so only their histories match it.
        'bgl.conversation' => ConfigManager::CONTEXT_INCLUDE_BGL_CONVERSATION,
        // Stored with the NPC and the merchant it traded with as its characters and no party.
        'bgl.trade' => ConfigManager::CONTEXT_INCLUDE_BGL_TRADE,
        // Named recipients only. The editor stores an empty party, so a follower who was not named does not see it.
        'editor.event' => ConfigManager::CONTEXT_INCLUDE_EDITOR_EVENT,
        // Only the followers who were with the player; an identity-only objective names nobody.
        'quest.objective_displayed' => ConfigManager::CONTEXT_INCLUDE_QUEST_PROGRESS,
    ];

    // Events every NPC's history may hold: time passes for everyone, so a skip explains the gap
    // between two lines even to an NPC that was far away.
    public const EVERYONE_EVENT_TYPES = ['time.skip'];

    // Events that belong to one NPC's mind, or to the player alone, never to a scene without a target NPC.
    public const PRIVATE_EVENT_TYPES = [ContextEventType::MemoryRecall, ContextEventType::BglThought, ContextEventType::BglTravel, ContextEventType::BglDiary,
        ContextEventType::QuestJournal, ContextEventType::EditorEvent];

    /** @var array<string, ContextEventNormalizer> Normalizers by event type value. */
    private array $normalizers = [];

    private CharacterManagerInterface $characters;
    private WorldManagerInterface $world;
    private ?OghmaManagerInterface $knowledge;
    private MemoryManagerInterface $memories;
    private RumorManagerInterface $rumors;
    private ActionsManagerInterface $actions;

    /** @var array<int, string|null> Character names already looked up while building history. */
    private array $characterNames = [];

    /** @var array<int, array{hidden: bool, notes: list<string>}> Enabled plugins' hides and notes of the events being written as history. */
    private array $pluginMarks = [];

    // The event types of the enabled plugins, read the first time a history is selected.
    private ?EventTypeRegistry $eventTypes;

    /**
     * Uses the given resolver and one normalizer per event type; tests pass fakes here.
     *
     * A manager left out is replaced by the default one, so only the managers a test fakes need to be passed.
     *
     * @param array<int, ContextEventNormalizer> $normalizers
     * @param EventTypeRegistry|null $eventTypes The registry that knows the plugin types; the server's own when left out.
     */
    public function __construct(
        private readonly RuntimeReferenceResolver $resolver,
        array $normalizers,
        ?CharacterManagerInterface $characters = null,
        ?WorldManagerInterface $world = null,
        ?OghmaManagerInterface $knowledge = null,
        ?MemoryManagerInterface $memories = null,
        ?RumorManagerInterface $rumors = null,
        ?ActionsManagerInterface $actions = null,
        ?EventTypeRegistry $eventTypes = null,
    ) {
        foreach ($normalizers as $normalizer) {
            $this->normalizers[$normalizer->eventType()->value] = $normalizer;
        }
        $this->eventTypes = $eventTypes;
        $this->characters = $characters ?? new CharacterManager();
        // The crosshair item's description is decoded with the same resolver and active manifest as the actors.
        $this->world = $world ?? new WorldManager(new CrosshairDescription($resolver));
        $this->knowledge = $knowledge;
        $this->memories = $memories ?? new MemoryManager();
        $this->rumors = $rumors ?? new RumorManager();
        $this->actions = $actions ?? new ActionsManager();
    }

    /**
     * Creates a manager with the default resolver and the normalizers of every event type.
     *
     * Simple types are declared here by what they require; dialogue and
     * location have rules of their own. memory.recall has no normalizer:
     * the game cannot send it, only MemoryManager records it.
     *
     * @param MemoryManagerInterface|null $memories The memory manager the dialogue keeps using after the prompt.
     */
    public static function createDefault(?MemoryManagerInterface $memories = null): self
    {
        return new self(RuntimeReferenceResolver::createDefault(), self::defaultNormalizers(), memories: $memories);
    }

    /**
     * Returns the normalizer of every event type that can be recorded through record().
     *
     * EventTypeRegistry reads the same list, so the event type reference
     * names exactly the fields and roles these normalizers require.
     *
     * @return list<ContextEventNormalizer>
     */
    public static function defaultNormalizers(): array
    {
        return [
            new DialogueEventNormalizer(),
            new LocationEventNormalizer(),
            // Lines the game already played: NPC barks, and conversations through the vanilla dialogue menu.
            new RequiredFieldsNormalizer(ContextEventType::AmbientDialogue, ['text'], ['speaker'], spokenOnCreation: true),
            new RequiredFieldsNormalizer(ContextEventType::MenuDialogue, ['text'], ['speaker'], spokenOnCreation: true),
            new RequiredFieldsNormalizer(ContextEventType::NpcAction, ['action'], ['actor']),
            new RequiredFieldsNormalizer(ContextEventType::PlayerAction, ['action']),
            // Only the server records book reads, and it always sets book_id; the title is what the context needs.
            new RequiredFieldsNormalizer(ContextEventType::BookRead, ['title'], ['actor']),
            new TimeSkipEventNormalizer(),
            // Only QuestObjectiveIngress records these, after its load and retry checks.
            new QuestObjectiveEventNormalizer(),
            new QuestJournalEventNormalizer(),
        ];
    }

    /**
     * Validates, resolves, and stores one event, and returns it with its ID.
     *
     * A reference that does not resolve does not stop the event: it is kept
     * in the metadata under "unresolved_references" for resolvePendingReferences().
     * The server may add metadata of its own, such as MESSAGE_ID; the
     * game's event endpoint never does. Plugins that declared the deferred
     * game.event.recorded hook get the stored event later, queued only once
     * it was stored; a quest event is never queued.
     *
     * An npc.action whose payload.action is items_transferred or
     * equipment_changed is validated as a PhysicalFact and also gets one
     * core_physical_observation detail row, written in the same transaction
     * as the event, so neither is kept without the other. A fact whose actor
     * and target resolve to the same NPC is refused before anything is stored.
     *
     * An event of a plugin's type has no normalizer: its payload was
     * checked against the fields the plugin declared when the event was
     * read. An event with a lifetime gets the game time it expires at.
     * Each NPC in the event's party is favorited the first time it is seen there.
     *
     * @param array<string, mixed> $metadata
     * @throws InvalidArgumentException When the event lacks something its type needs.
     */
    public function record(ContextEventInput $input, array $metadata = []): ContextEvent
    {
        if ($input->eventType === null) {
            $normalized = ['dialogue_status' => null, 'metadata' => []];
        } else {
            $normalizer = $this->normalizers[$input->typeName]
                ?? throw new InvalidArgumentException("Events of type {$input->typeName} are not supported.");
            $normalized = $normalizer->normalize($input);
        }
        $fact = PhysicalFact::fromInput($input);

        $unresolved = [];
        $characters = $this->resolveReferences(
            $input->characters,
            UnresolvedContextReference::FIELD_CHARACTERS_PRESENT,
            $input->requestId,
            $unresolved
        );
        $party = $this->resolveReferences($input->party, UnresolvedContextReference::FIELD_PARTY, $input->requestId, $unresolved);
        $locationId = $input->locationId ?? $this->resolveLocation($input, $characters, $unresolved);
        $subjects = $fact === null ? null : PhysicalFact::subjectsOf($characters);
        if ($subjects !== null && $subjects[0] !== null && $subjects[0] === $subjects[1]) {
            // A rid and a character_id can name the same NPC; only the resolved IDs show it.
            throw new InvalidArgumentException('The actor and the target of a physical fact must be different characters.');
        }

        $metadata = array_merge($metadata, $normalized['metadata']);
        if ($unresolved !== []) {
            $metadata[self::UNRESOLVED] = array_map(
                static fn (UnresolvedContextReference $reference): array => $reference->toArray(),
                $unresolved
            );
        }

        $store = fn (): ContextEvent => ContextEvent::record(
            $input->playthroughId,
            $input->typeName,
            $input->gamets,
            $input->gametm,
            $normalized['dialogue_status']?->value,
            $characters,
            $locationId,
            $party,
            $this->withNarrativeText($input, $characters, $fact),
            $metadata,
            $input->requestId,
            $input->chainId,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $input->expiresGamets()
        );
        $event = $fact === null ? $store() : PhysicalObservation::recordWith(
            $store,
            $fact->kind(),
            $subjects,
            $input->gamets,
            $input->gametm,
            $fact->detailPayload()
        );
        // A follower the game reports in the party becomes a favorite the first time only; Auto NPC Portraits
        // then gives a new favorite its portrait without waiting for the worker's idle backoff.
        $favorited = NpcFavoriteDAO::favoriteNewPartyMembers(array_values(array_filter(
            array_map(static fn (array $member): int => (int) ($member['character_id'] ?? 0), $party),
            static fn (int $id): bool => $id > 0
        )));
        if ($favorited > 0) {
            (new WorkerWake())->signal('auto-portraits');
        }
        // A displayed quest objective reaches plugins (owner decision); the journal is a prompt section, never an event line.
        if ($input->eventType === ContextEventType::QuestJournal) {
            return $event;
        }
        $host = PluginHost::shared();
        if (!$host->isUsed(Hooks::GAME_EVENT_RECORDED)) {
            return $event;
        }
        // A location change also tells plugins the parent, town and hold chim's catalog knows.
        $place = $event->getEventType() === ContextEventType::Location->value && $event->getLocationId() !== null
            ? Location::placeOf($event->getLocationId())
            : null;
        $host->defer(Hooks::GAME_EVENT_RECORDED, new GameEventRecordedEvent(
            (int) $event->getId(),
            $event->getPlaythroughId(),
            $event->getEventType(),
            $event->getGamets(),
            array_values($event->getCharactersPresent()),
            $event->getLocationId(),
            $event->getPayload(),
            $place
        ));

        return $event;
    }

    /**
     * Marks a pending dialogue line as spoken and records how; returns whether it changed.
     *
     * Use Confirmed when the game reported playback, and Assumed with
     * SpeechConfirmation::RECHAT_PREFETCH when a rechat needs the line to
     * count as said before the game confirms it. A line that is already
     * spoken or cancelled does not change. $metadata adds notes of the
     * caller, such as the game time of the playback report.
     *
     * @param array<string, mixed> $metadata
     */
    public function markDialogueSpoken(
        int $eventId,
        SpeechConfirmation $confirmation,
        ?string $reason = null,
        array $metadata = []
    ): bool {
        $metadata['speech_confirmation'] = $confirmation->value;
        if ($reason !== null) {
            $metadata['reason'] = $reason;
        }

        $changed = ContextEvent::closePendingDialogue($eventId, DialogueStatus::Spoken->value, $metadata);
        if ($changed && $confirmation === SpeechConfirmation::Confirmed) {
            $this->announceSpoken($eventId);
        }

        return $changed;
    }

    /**
     * Hands a dialogue line the game confirmed as heard to the plugins that declared dialogue.line.spoken.
     *
     * The payload is the stored line, as game.event.recorded gives it. A failure is logged and never undoes the line.
     */
    public function announceSpoken(int $eventId): void
    {
        try {
            $host = PluginHost::shared();
            $event = $host->isUsed(Hooks::DIALOGUE_LINE_SPOKEN) ? ContextEvent::find($eventId) : null;
            if ($event === null) {
                return;
            }
            $host->defer(Hooks::DIALOGUE_LINE_SPOKEN, new GameEventRecordedEvent(
                (int) $event->getId(),
                $event->getPlaythroughId(),
                $event->getEventType(),
                $event->getGamets(),
                array_values($event->getCharactersPresent()),
                $event->getLocationId(),
                $event->getPayload()
            ));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ContextManager', "Could not queue dialogue.line.spoken for event {$eventId} (" . $exception::class . ').');
        }
    }

    /**
     * Cancels a pending dialogue line, such as one superseded by a new conversation; returns whether it changed.
     *
     * @param array<string, mixed> $metadata Notes added to the event, such as why it was cancelled.
     */
    public function cancelDialogue(int $eventId, array $metadata = []): bool
    {
        return ContextEvent::closePendingDialogue($eventId, DialogueStatus::Cancelled->value, $metadata);
    }

    /**
     * Cancels the pending NPC replies delivered by the given queue messages and returns how many were cancelled.
     *
     * Used for messages cancelled before the DLL received them: their reply
     * will never be played. Lines already spoken stay as they are.
     *
     * @param array<int, int> $messageIds
     * @param array<string, mixed> $metadata Extra fields stored with the reason, such as the game time of a cancel.
     */
    public function cancelDialogueForMessages(array $messageIds, string $reason, array $metadata = []): int
    {
        $cancelled = 0;
        foreach ($messageIds as $messageId) {
            $event = $this->findDialogueEventByMessageId($messageId);
            if ($event !== null && $this->cancelDialogue((int) $event->getId(), ['reason' => $reason, ...$metadata])) {
                $cancelled++;
            }
        }

        return $cancelled;
    }

    /**
     * Cancels every pending line of a conversation chain and returns how many were cancelled.
     */
    public function cancelPendingDialogueForChain(string $chainId): int
    {
        return ContextEvent::cancelPendingForChain($chainId);
    }

    /**
     * Finds the dialogue line delivered by a queue message, or null when none was recorded.
     */
    public function findDialogueEventByMessageId(int $messageId): ?ContextEvent
    {
        return ContextEvent::findDialogueByMessageId($messageId);
    }

    /**
     * Selects the events a dialogue at the requested moment should know about.
     *
     * Pending lines of the current chain come first, because the conversation
     * is about them. The rest of the room goes to recent events that
     * happened: each is scored by the chain, the characters, and the location
     * it shares with the request, plus its type's priority. The best ones are
     * kept within the event and token limits and returned in game-time order.
     * Cancelled lines are never selected. A request for the current chain only
     * keeps just that chain's lines, for an addressed NPC that is not resolved.
     */
    public function buildContext(DialogueContextRequest $request, bool $includeSceneHistory = false): DialogueContext
    {
        $pending = $request->chainId === null || !$request->includePending ? [] : ContextEvent::findPendingDialogue(
            $request->playthroughId,
            $request->chainId,
            $request->gamets,
            $request->gametm,
            self::MAX_PENDING_DIALOGUE
        );
        $tokens = array_sum(array_map(static fn (ContextEvent $event): int => $event->estimatedTokens(), $pending));
        $recent = $this->selectHappened($request, $tokens);

        return new DialogueContext($request, $recent, $pending, $tokens, $this->buildSections($request, $recent, $pending, $includeSceneHistory));
    }

    /**
     * Returns the history lines an NPC would have in a dialogue at the requested moment, oldest first.
     *
     * The same selection as buildContext(), with the same limits, but without
     * the pending lines of a chain and without the other prompt sections, so
     * no manager is asked for anything. Background Life uses it: a line falls
     * out of the window here exactly when it would in a dialogue.
     *
     * A writer of lasting text (diaries, letters, the dynamic biography) sets
     * $withoutExpiring, so a short-lived event that is still live is left out
     * and cannot outlast its expiry in the written text, as for memories.
     *
     * $playerWitnessed keeps only the events whose characters present include
     * the player, so text written as the player (Auto Chat) never uses what
     * only an NPC saw.
     *
     * $after keeps only the events later than this moment (gamets, gametm, event ID). They are left out before lines
     * are folded, because a folded line keeps the time of its first event.
     *
     * @param array{int, int, int}|null $after
     * @return list<array<string, mixed>> The lines as the dialogue history describes them (historyLine()).
     */
    public function recentHistory(DialogueContextRequest $request, bool $withoutExpiring = false, bool $playerWitnessed = false, ?array $after = null): array
    {
        $tokens = 0;
        $events = $this->selectHappened($request, $tokens, $withoutExpiring);
        if ($playerWitnessed) {
            $events = array_values(array_filter($events, static fn (ContextEvent $event): bool => self::playerWasPresent($event)));
        }
        if ($after !== null) {
            $events = array_values(array_filter(
                $events,
                static fn (ContextEvent $event): bool => [$event->getGamets(), $event->getGametm(), (int) $event->getId()] > $after
            ));
        }

        $this->loadPluginMarks($events);

        return HistoryFold::fold(QuestProgressText::fold(self::joinReplySegments(array_map(
            fn (ContextEvent $event): array => $this->historyLine($event, $request->npcCharacterId),
            $events
        ))));
    }

    /** True when the event's characters present include the player ({"player": true}, any role). */
    private static function playerWasPresent(ContextEvent $event): bool
    {
        foreach ($event->getCharactersPresent() as $entry) {
            if (is_array($entry) && ($entry['player'] ?? null) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Picks the events that happened which fit the request's limits after $tokens already used, in game-time order.
     *
     * @return array<int, ContextEvent>
     */
    private function selectHappened(DialogueContextRequest $request, int &$tokens, bool $withoutExpiring = false): array
    {
        $candidates = ContextEvent::findHappened(
            $request->playthroughId,
            $request->gamets,
            $request->gametm,
            $request->oldestGamets(),
            $request->withoutIdleActions
                ? max(self::CANDIDATES_WITHOUT_IDLE_ACTIONS, $request->maxEvents * self::CANDIDATES_PER_EVENT)
                : $request->maxEvents * self::CANDIDATES_PER_EVENT,
            // With a target NPC the history keeps only the events it was present for, or saw with the party.
            $this->eventTypesFor($request->npcCharacterId),
            $request->npcCharacterId,
            // A follower also sees a plugin's events through the party, as it sees the player's actions.
            [...array_keys(self::SWITCHED_EVENT_TYPES), ...$this->offeredPluginTypes()],
            self::EVERYONE_EVENT_TYPES,
            $withoutExpiring
        );
        if ($request->withoutIdleActions) {
            $candidates = array_values(array_filter(
                $candidates,
                static fn (ContextEvent $event): bool => !CommentHistory::isNoise($event->getEventType(), trim((string) ($event->getPayload()['text'] ?? '')))
            ));
        }
        if ($withoutExpiring) {
            // Diaries and biographies ask for lasting lines. An editor note stays in the live prompt only.
            $candidates = array_values(array_filter(
                $candidates,
                static fn (ContextEvent $event): bool => $event->getEventType() !== ContextEventType::EditorEvent->value
            ));
        }
        if ($request->currentChainOnly) {
            // Fail closed: without a known NPC only the lines of this exchange are certainly ones it heard.
            $candidates = array_values(array_filter(
                $candidates,
                static fn (ContextEvent $event): bool => $request->chainId !== null && $event->getChainId() === $request->chainId
            ));
        }

        // The newest location changes and time skips are always kept, so the history says where the party
        // came from and why time jumped; they count toward the token budget, not toward max_events.
        $selected = [];
        $kept = array_fill_keys(array_keys(self::KEPT_EVENTS), 0);
        foreach ($candidates as $event) {
            $type = $event->getEventType();
            if (isset($kept[$type]) && $kept[$type] < self::KEPT_EVENTS[$type]
                && $tokens + $event->estimatedTokens() <= $request->maxTokens) {
                $tokens += $event->estimatedTokens();
                $selected[spl_object_id($event)] = $event;
                $kept[$type]++;
            }
        }

        // Keep the most recent replies of the addressed conversation available through a takeover.
        // Witness eligibility and chain restrictions have already been applied. The same budgets and final
        // chronological order apply, and other conversations can still be overheard.
        if ($request->conversationId !== null && $request->npcCharacterId !== null) {
            $same = [];
            $other = [];
            $replies = [];
            foreach ($candidates as $candidate) {
                $key = self::replyKey($candidate);
                if ((count($replies) < 8 || isset($replies[$key])) && self::liveConversation($candidate) === $request->conversationId) {
                    $same[] = $candidate;
                    $replies[$key] = true;
                } else {
                    $other[] = $candidate;
                }
            }
            $candidates = [...$same, ...$other];
        }
        // Every event the NPC witnessed is history, newest first, until max_events or the token budget is
        // reached. Within each conversation candidates arrive newest first.
        // The segments of one reply count as one event toward max_events, since the prompt joins them again. So does
        // a run of repeated actions HistoryFold writes as one line; each further event of the run adds only a few tokens.
        $counted = [];
        $lastRun = null;
        $lastKey = null;
        foreach ($candidates as $event) {
            if (isset($selected[spl_object_id($event)])) {
                continue;
            }
            $run = HistoryFold::runKey($event);
            $folded = $run !== null && $run === $lastRun;
            $key = $folded ? $lastKey : self::replyKey($event);
            $lastRun = $run;
            $lastKey = $key;
            if (count($counted) >= $request->maxEvents && !isset($counted[$key])) {
                break;
            }
            $eventTokens = $folded ? min($event->estimatedTokens(), HistoryFold::FOLDED_MEMBER_TOKENS) : $event->estimatedTokens();
            if ($tokens + $eventTokens > $request->maxTokens) {
                break;
            }
            $tokens += $eventTokens;
            $counted[$key] = true;
            $selected[spl_object_id($event)] = $event;
        }
        $selected = array_values($selected);


        return self::inGameTimeOrder($selected);
    }

    /**
     * Gathers the prompt sections: the NPC and the world from their managers, the scene from the request.
     *
     * The history joins the spoken lines and the lines of the chain still pending, in game-time order.
     * The player background is what the player wrote for this exact playthrough, read once here, so a
     * later edit does not change this context; an unknown playthrough has none, never the active one's.
     * It is read only for a resolved NPC the request marks eligible, and shown only when the player made it
     * known to all; otherwise it is empty, so no hook or prompt sees private text (see playerBackground()).
     * It is authored, not observed, and no other section is chosen with it.
     * The NPC's condition in its profile copy is always replaced by the one the game read for this line,
     * empty when unknown, so a stored and maybe stale condition never reaches the prompt; the stored
     * profile is not changed. The player's condition is a section of its own.
     * newAcquaintance is how many earlier exchanges the NPC had with the player when it has just met
     * them (0 for the first), or null when it is not a new acquaintance (see newAcquaintance()).
     *
     * @param array<int, ContextEvent> $recent
     * @param array<int, ContextEvent> $pending
     * @return array<string, mixed>
     */
    private function buildSections(DialogueContextRequest $request, array $recent, array $pending, bool $includeSceneHistory): array
    {
        $npcId = $request->npcCharacterId;
        $profile = $npcId === null ? null : $this->characters->profile($npcId);
        $profile = $profile === null ? null : self::withLiveState($profile, $request);
        // Reanimated corpses are marked while the magic lasts: the answering NPC about itself, and those near it.
        $raised = self::reanimated($request);
        if ($profile !== null && isset($raised[$npcId])) {
            $profile['reanimated'] = ReanimationState::describe($raised[$npcId]);
        }
        if ($profile !== null && self::isDrunk($request)) {
            $profile['drunk'] = DrunkState::describe();
        }
        ['world' => $world, 'hidden' => $hidden] = $this->worldFor($request);
        // Looks stored earlier from background frames or written by an author; reading them calls no provider.
        if ($profile !== null) {
            $profile['observed_appearance'] = self::storedLook(VisionDescription::KIND_NPC, $npcId, $request);
            // What this NPC can see from its own eyes, from the game's last point-of-view scan; also optional.
            $profile['in_sight'] = self::inSight($npcId, $request);
        }
        // A location hidden from prompts on the Locations page gets no stored look either.
        $world['locationLook'] = $request->locationId === null || $hidden ? null : self::storedLook(VisionDescription::KIND_LOCATION, $request->locationId, $request);
        $passages = array_values(array_filter(
            is_array($request->location['passages'] ?? null) ? $request->location['passages'] : [],
            'is_string'
        ));
        // The answering NPC's context.history_excluded_event_types leaves matching happened lines out of the
        // prompt history only. The window was already chosen, so nothing older fills the room, and the pending
        // lines, the memory cutoff and the mood below still read the whole window.
        $excluded = self::historyExcludedEventTypes($npcId);
        $shown = $excluded === [] ? $recent : array_values(array_filter(
            $recent,
            static fn (ContextEvent $event): bool => !in_array($event->getEventType(), $excluded, true)
        ));
        // context.hide_ambient_combat leaves out, on the same terms, only the kills the game itself marked as
        // ambient NPC-to-NPC combat; any other death, and a kill without the marker, stays.
        if ((new ConfigManager())->isOn(ConfigManager::CONTEXT_HIDE_AMBIENT_COMBAT)) {
            $shown = array_values(array_filter($shown, static fn (ContextEvent $event): bool => !self::isAmbientKill($event)));
        }
        $this->loadPluginMarks([...$shown, ...$pending]);
        // One line per reply: the segments a reply was split into are joined again, and repeats are folded (HistoryFold).
        $history = array_values(array_filter(
            HistoryFold::fold(QuestProgressText::fold(self::joinReplySegments(array_map(
                fn (ContextEvent $event): array => $this->historyLine($event, $npcId),
                self::inGameTimeOrder([...$shown, ...$pending])
            )))),
            static fn (array $line): bool => ($line['event_type'] ?? null) !== ContextEventType::Dialogue->value
                || (is_string($line['text'] ?? null) && $line['text'] !== '')
        ));

        $memories = [];
        $knowledge = [];
        if ($npcId !== null) {
            // A lore shortlist may need the decision model. Use its network wait to read memories once.
            // Surface a recall error here instead of letting the decision driver treat it as a failed choice.
            $memories = null;
            $memoryError = null;
            $recall = function () use (
                $npcId, $request, $recent, $pending, $excluded, $includeSceneHistory, &$memories, &$memoryError
            ): void {
                try {
                    $recallQuery = self::recallQuery($request, $recent);
                    $memories = $this->memories instanceof MemoryManager
                        ? $this->memories->memoriesFor($npcId, $request->gamets, $recallQuery, $request->includeMiddleTermMemory)
                        : $this->memories->memoriesFor($npcId, $request->gamets, $recallQuery);
                    // A standard history may start well after the middle-term summary ends; the newest memories of that gap
                    // follow the summary. Compact Chat fills the gap with its own scene episodes instead.
                    if (!$includeSceneHistory && !$request->currentChainOnly && $this->memories instanceof MemoryManager) {
                        $memories = $this->withGapMemories($memories, $request, $npcId, [...$recent, ...$pending], $excluded);
                    }
                } catch (\Throwable $error) {
                    $memoryError = $error;
                }
            };
            $source = $this->knowledge ?? new OghmaManager(
                static fn (int $id, int $timeout): OghmaTopicRouter => OghmaTopicRouter::forConnector($id, $timeout, $recall)
            );
            // The line may be routed only when the dialogue route marked it eligible, never for a chain-only history.
            // The hold is the world section's (the game's, else the location catalog's), used only by a forced location.
            $knowledge = $source->knowledgeFor(
                $npcId,
                $profile['oghma_tags'] ?? null,
                $world['location'],
                $request->playerText,
                $request->knowledgeRouting && $request->playerText !== null && !$request->currentChainOnly,
                $world['hold'],
                $request->oghmaRequestId,
                $request->gamets
            );
            if ($memories === null && $memoryError === null) {
                $recall();
            }
            if ($memoryError !== null) {
                throw $memoryError;
            }
        }

        $sections = [
            'world' => $world,
            'character' => $profile,
            // Only a resolved NPC uses the inventory the game read for it; unknown stays null.
            'inventory' => $npcId === null ? null : $request->listenerInventory,
            'playerBackground' => self::playerBackground($request),
            // How the player looks to the NPC, from the game's numbers; never written into the player background.
            'playerCondition' => $npcId === null ? [] : ConditionObservation::describe($request->conditionSnapshot['player'] ?? null),
            // The player's race, sex and visible gear, read from the game for this line.
            'playerLook' => $npcId === null ? null : $request->playerLook,
            // Only the NPC's stored tags decide what it may know; the place and the player's line choose the topics.
            'knowledge' => $knowledge,
            'memories' => $memories,
            // Gameplay Dynamic Oghma facts that have reached this NPC, read with the same stored tags as its knowledge.
            'rumors' => $npcId === null ? [] : $this->rumors->rumorsFor($npcId, $request->gamets, $profile['oghma_tags'] ?? null),
            // MiniMe may say the line asks for no action; then the prompt saves the room.
            // The same gates decide Follow, Wait, Sit, a sale and Inspect. One list builds every prompt row.
            'actions' => TurnActionSet::offeredRows(
                $npcId !== null && $request->intent->offersActions(),
                $request->offeredActionGates(),
                $npcId === null ? [] : $this->actions->actionsFor($npcId),
                $request->withheldOrders,
            ),
            'nearbyActors' => $request->nearbyActors,
            // Names of the other reanimated corpses, for marking their rows among the nearby actors.
            'reanimatedNames' => self::reanimatedNames($raised, $npcId),
            // Only this turn's: the creatures and enemies the game saw near the player when the line was said.
            'nearbyCreatures' => $request->nearbyCreatures,
            'party' => $request->companions,
            'nearbyItems' => $world['items'],
            ...array_intersect_key($world, ['looseItems' => true, 'looseItemsPartial' => true]),
            'pointsOfInterest' => $passages,
            'history' => $history,
            // Whether the history gets rough "how long ago" labels; read for the answering NPC, else the global value.
            // The PromptManager writes none while exact timestamps are on.
            'roughHistoryTimestamps' => (new ConfigManager())->isOn(ConfigManager::CONTEXT_ROUGH_TIMESTAMPS, $npcId),
            // Where the player was before the first history line, so the history says where the player came from.
            // An NPC that excludes location changes is not told the earlier one either; the current location stays in the world.
            'locationBeforeHistory' => in_array(ContextEventType::Location->value, $excluded, true)
                ? null
                : self::locationBefore($request->playthroughId, $history),
            'newAcquaintance' => self::newAcquaintance($request),
            // Lasting orders the player gave this NPC, which Background Life read from its history and keeps until done.
            'standingOrders' => $npcId === null ? [] : array_column(BglTask::findOpenOrders($request->playthroughId, $npcId), 'text'),
            // Letters between the player and this NPC not yet talked through face to face; showing them marks them discussed.
            'letterCorrespondence' => $npcId === null || !$request->includeLetterCorrespondence ? [] : (new BglLetters())->correspondenceForDialogue(
                $request->playthroughId,
                $npcId,
                $request->gamets,
                Npc::findByCharacterId($npcId)?->getCanonicalName() ?? 'The NPC'
            ),
        ];
        $journal = $npcId === null || $request->currentChainOnly ? null : self::followerJournal($request, $npcId);
        if ($journal !== null) {
            $sections['questJournal'] = $journal;
        }
        if ($includeSceneHistory && $npcId !== null && !$request->currentChainOnly && $this->memories instanceof MemoryManager) {
            $sceneHistory = $this->sceneHistory($request, $npcId, [...$recent, ...$pending], $excluded, $this->memories->promptMemoryCoverage());
            if ($sceneHistory !== []) {
                $sections['sceneHistory'] = $sceneHistory;
            }
        }

        return $sections;
    }

    /**
     * Returns only the sections that describe the scene right now: world, the NPC with its live state, who is there
     * and the player's look. For short lines that carry no history, such as bored and event comments.
     *
     * It reads no history, memory, lore or action, and calls no provider.
     *
     * @return array<string, mixed>
     */
    public function sceneSections(DialogueContextRequest $request): array
    {
        $npcId = $request->npcCharacterId;
        $profile = $npcId === null ? null : $this->characters->profile($npcId);
        $raised = self::reanimated($request);
        if ($profile !== null && isset($raised[$npcId])) {
            $profile['reanimated'] = ReanimationState::describe($raised[$npcId]);
        }
        if ($profile !== null && self::isDrunk($request)) {
            $profile['drunk'] = DrunkState::describe();
        }

        return [
            'world' => $this->worldFor($request)['world'],
            'character' => $profile === null ? null : self::withLiveState($profile, $request),
            'nearbyActors' => $request->nearbyActors,
            'reanimatedNames' => self::reanimatedNames($raised, $npcId),
            'nearbyCreatures' => $request->nearbyCreatures,
            'party' => $request->companions,
            'playerLook' => $npcId === null ? null : $request->playerLook,
        ];
    }

    /**
     * Describes the place and time of the request, with the Locations page overrides applied.
     *
     * @return array{world: array<string, mixed>, hidden: bool}
     */
    private function worldFor(DialogueContextRequest $request): array
    {
        $catalog = self::catalogLocation($request);
        $locationName = $catalog === null ? ($request->location['name'] ?? null) : $catalog['name'];
        if (is_string($locationName) && trim($locationName) !== '' && $request->locationId !== null) {
            $locationName = self::withParentPlace($request->locationId, $locationName);
        }
        $world = $this->world->describe($request->gamets, $locationName, $request->crosshairTarget, self::withVicinity($request, self::withCatalogHold($request)), $request->nearbyItemObservation);
        // The description written on the Locations page for where the scene is: the location's, else the custom place the player stands at.
        $world['locationAbout'] = $catalog['description'] ?? self::vicinityDescription($world);

        return ['world' => $world, 'hidden' => $catalog !== null && $catalog['hidden']];
    }

    /**
     * Adds to the profile what the game read about the NPC for this line: its condition, what it is doing, and its
     * equipped items. Without a reading the stored values stay.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private static function withLiveState(array $profile, DialogueContextRequest $request): array
    {
        $speaker = $request->speakerScene ?? [];
        $profile['condition'] = ConditionObservation::describe($request->conditionSnapshot['listener'] ?? $speaker['condition'] ?? null);
        $activity = SceneObservation::activityText($speaker['state'] ?? null);
        if ($activity !== '') {
            $profile['activity'] = $activity;
        }
        // A current inventory already lists what is equipped; otherwise the live equipped items replace the stored ones.
        if (($speaker['equipped'] ?? []) !== [] && $request->listenerInventory === null) {
            $slots = [];
            foreach ($speaker['equipped'] as $item) {
                $slot = ucfirst(str_replace('_', ' ', $item['slot'] ?? 'also'));
                $slots[$slot] = isset($slots[$slot]) ? $slots[$slot] . ', ' . $item['name'] : $item['name'];
            }
            $profile['equipment'] = ['slots' => $slots, 'weapons' => []];
        }

        return $profile;
    }

    /**
     * Returns the names of the reanimated corpses other than the answering NPC.
     *
     * @param array<int, array{by: ?string, spell: ?string}> $raised
     * @return list<string>
     */
    private static function reanimatedNames(array $raised, ?int $npcId): array
    {
        return array_values(array_filter(array_map(
            static fn (int $id): ?string => Npc::findByCharacterId($id)?->getCanonicalName(),
            array_values(array_diff(array_keys($raised), [$npcId]))
        )));
    }

    /**
     * Tells whether the answering NPC is drunk at the request's game time; a failed read counts as sober.
     */
    private static function isDrunk(DialogueContextRequest $request): bool
    {
        if ($request->npcCharacterId === null) {
            return false;
        }
        try {
            return DrunkState::hoursLeft($request->playthroughId, $request->npcCharacterId, $request->gamets) !== null;
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Reading whether the NPC is drunk', $exception);
            return false;
        }
    }

    /**
     * Returns the reanimated NPCs at the request's game time; a failed read marks nobody rather than failing the prompt.
     *
     * @return array<int, array{by: ?string, spell: ?string}>
     */
    private static function reanimated(DialogueContextRequest $request): array
    {
        try {
            return ReanimationState::raised($request->playthroughId, $request->gamets);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Reading reanimated NPCs', $exception);
            return [];
        }
    }

    /**
     * Returns the player's journal quests as the answering NPC holds them, or null when it holds none.
     *
     * Only the newest journal the game sent up to this moment counts, so an NPC that was no longer with
     * the player when it was sent holds nothing, whatever it held before. A load removes the later ones
     * with the rest of the timeline. It is the same switch as the quest lines of the history.
     *
     * @return array{complete: bool, quests: list<array{name: string, objectives: list<string>, active?: bool}>}|null
     */
    private static function followerJournal(DialogueContextRequest $request, int $npcId): ?array
    {
        if (!(new ConfigManager())->isOn(ConfigManager::CONTEXT_INCLUDE_QUEST_PROGRESS, $npcId)) {
            return null;
        }
        $event = ContextEvent::findHappened(
            $request->playthroughId,
            $request->gamets,
            $request->gametm,
            null,
            1,
            [ContextEventType::QuestJournal->value]
        )[0] ?? null;
        if ($event === null || !in_array($npcId, $event->characterIds(), true)) {
            return null;
        }
        $payload = $event->getPayload();

        return is_array($payload['quests'] ?? null) && $payload['quests'] !== []
            ? ['complete' => ($payload['complete'] ?? null) === true, 'quests' => array_values($payload['quests'])]
            : null;
    }

    /**
     * Finds older scene episodes in the gap between the middle-term digest and the selected history.
     * Keep the verbatim timeline when a summary straddles it, including pending and short-lived lines.
     *
     * @param list<ContextEvent> $events
     * @param list<string> $excluded
     * @param array{digestEnd: int, recalledIds: list<int>} $coverage
     * @return list<string>
     */
    private function sceneHistory(DialogueContextRequest $request, int $npcId, array $events, array $excluded, array $coverage): array
    {
        $limit = (int) (new ConfigManager())->getForCharacter(ConfigManager::MEMORY_COMPACT_SCENE_HISTORY_LIMIT, $npcId);

        return array_column($this->gapEpisodes($request, $npcId, $events, $excluded, $coverage, $limit), 'text');
    }

    /**
     * Returns the NPC's newest memories between its middle-term summary and the selected history, oldest first.
     *
     * For a standard history only: Compact Chat already fills that gap with its scene episodes.
     * At most memory.gap_memories.limit of them (0 adds none), chosen as the scene episodes are: the NPC
     * saw the whole window, no event of it is in the history, and it is not a memory already recalled.
     *
     * @param list<ContextEvent> $events
     * @param list<string> $excluded
     * @param array{digestEnd: int, recalledIds: list<int>} $coverage
     * @return list<array{id: int, text: string, gamets: int}>
     */
    private function gapMemories(DialogueContextRequest $request, int $npcId, array $events, array $excluded, array $coverage): array
    {
        try {
            $limit = (int) (new ConfigManager())->getForCharacter(ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, $npcId);
        } catch (Throwable $exception) {
            SoftFailure::log(self::LOG_CLASSIFIER, 'reading ' . ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, $exception);
            return [];
        }

        return $limit < 1 ? [] : $this->gapEpisodes($request, $npcId, $events, $excluded, $coverage, $limit);
    }

    /**
     * Reads at most $limit of the NPC's newest scene episodes after the digest and before the history, oldest first.
     *
     * @param list<ContextEvent> $events
     * @param list<string> $excluded
     * @param array{digestEnd: int, recalledIds: list<int>} $coverage
     * @return list<array{id: int, text: string, gamets: int}>
     */
    private function gapEpisodes(DialogueContextRequest $request, int $npcId, array $events, array $excluded, array $coverage, int $limit): array
    {
        $floor = $request->gamets;
        $historyIds = [];
        foreach ($events as $event) {
            if (!in_array($event->getEventType(), $excluded, true)) {
                $historyIds[] = (int) $event->getId();
            }
            // A retained location change or time skip can be older than the rolling window.
            if (!isset(self::KEPT_EVENTS[$event->getEventType()])) {
                $floor = min($floor, $event->getGamets());
            }
        }
        $digestEnd = $coverage['digestEnd'];
        if ($floor <= $digestEnd) {
            return [];
        }

        try {
            return MemoryDAO::findSceneEpisodes(
                $request->playthroughId,
                $npcId,
                $floor,
                $digestEnd,
                array_values(array_diff($this->eventTypesFor($npcId), $excluded)),
                [...array_keys(self::SWITCHED_EVENT_TYPES), ...$this->offeredPluginTypes()],
                self::EVERYONE_EVENT_TYPES,
                $historyIds,
                $coverage['recalledIds'],
                $limit
            );
        } catch (Throwable) {
            Logger::log(Logger::ERROR, self::LOG_CLASSIFIER, 'Scene episodes before the history could not be read.');
            return [];
        }
    }

    /**
     * Puts the gap memories right after the middle-term summary, before the recalled ones, and tells the memory
     * manager they are in the prompt, so the recall after the reply does not carry one of them again.
     *
     * @param array<int, array<string, mixed>> $memories The memories section as memoriesFor() returned it.
     * @param list<ContextEvent> $events
     * @param list<string> $excluded
     * @return array<int, array<string, mixed>>
     */
    private function withGapMemories(array $memories, DialogueContextRequest $request, int $npcId, array $events, array $excluded): array
    {
        /** @var MemoryManager $manager */
        $manager = $this->memories;
        $coverage = $manager->promptMemoryCoverage();
        $gap = $this->gapMemories($request, $npcId, $events, $excluded, $coverage);
        if ($gap === []) {
            return $memories;
        }
        $manager->notePromptMemories(array_column($gap, 'id'));
        $digest = $coverage['digestEnd'] >= 0 ? 1 : 0;

        return [
            ...array_slice($memories, 0, $digest),
            ...array_map(static fn (array $memory): array => ['text' => $memory['text'], 'gamets' => $memory['gamets']], $gap),
            ...array_slice($memories, $digest),
        ];
    }

    /**
     * Returns the event types the dialogue prompt history leaves out for the answering NPC, or the global list for a scene.
     *
     * ConfigManager returns a global value as stored, so the whole effective value is checked again with the
     * setting's registered validation; a malformed list counts as [] and is never applied in part, so
     * dialogue is never among them. NPC and profile overrides are already validated by explain().
     *
     * @return list<string>
     */
    private static function historyExcludedEventTypes(?int $npcId): array
    {
        $key = ConfigManager::CONTEXT_HISTORY_EXCLUDED_EVENT_TYPES;
        $config = new ConfigManager();
        $candidate = $config->explain($key, $npcId)['value'];
        $value = $config->appliedOverride($key, [ConfigManager::OVERRIDES_FIELD => [$key => $candidate]]);

        return is_array($value) ? $value : [];
    }

    /**
     * Tells whether an event is an npc.action killed the game marked as ambient combat with a literal true.
     */
    private static function isAmbientKill(ContextEvent $event): bool
    {
        $payload = $event->getPayload();

        return $event->getEventType() === ContextEventType::NpcAction->value
            && ($payload['action'] ?? null) === 'killed'
            && ($payload['ambient_combat'] ?? null) === true;
    }

    /**
     * Returns what the NPC can see from its own eyes (NpcPerception), or null when there is no fresh scan.
     *
     * The scan is optional: when the store cannot be read, the prompt is built without it.
     */
    private static function inSight(int $npcId, DialogueContextRequest $request): ?string
    {
        try {
            return \Chim\Managers\VisionManager\NpcPerception::forPrompt($npcId, $request->playthroughId, $request->gamets);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Reading the NPC perception scan', $exception);
            return null;
        }
    }

    /**
     * Returns the stored look of an NPC or a location for this request, or null when there is none.
     *
     * The look is optional: when the store cannot be read, the prompt is built without it.
     */
    private static function storedLook(string $kind, int $subjectId, DialogueContextRequest $request): ?string
    {
        try {
            return VisionDescription::forPrompt($kind, $subjectId, $request->playthroughId, $request->gamets);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Reading the vision description', $exception);
            return null;
        }
    }

    /**
     * Returns the player's biography for this context, or '' when the recipient may not know it.
     *
     * Nothing is read unless the request marks a resolved NPC eligible; then the biography of exactly this
     * playthrough is returned as stored only when bio_known_by_all is true. A private, unknown or missing one is ''.
     */
    private static function playerBackground(DialogueContextRequest $request): string
    {
        if ($request->playerBiographyEligible !== true || $request->npcCharacterId === null) {
            return '';
        }
        $stored = Playthrough::readBackground($request->playthroughId, withAudience: true);

        return ($stored['bio_known_by_all'] ?? null) === true && is_string($stored['background'] ?? null)
            ? $stored['background']
            : '';
    }

    /**
     * Returns the name of the newest named location event before the first history line, or null when there is none.
     *
     * Events already in the history are skipped, so the name is always one
     * the history does not show. An empty history has no first line and gets
     * no name.
     *
     * @param list<array<string, mixed>> $history
     */
    private static function locationBefore(string $playthroughId, array $history): ?string
    {
        if ($history === [] || !is_int($history[0]['gamets'] ?? null) || !is_int($history[0]['gametm'] ?? null)) {
            return null;
        }
        $shown = array_flip(array_filter(array_column($history, 'event_id'), 'is_int'));
        $earlier = ContextEvent::findHappened(
            $playthroughId,
            $history[0]['gamets'],
            $history[0]['gametm'],
            null,
            self::LOCATION_LOOKBACK,
            [ContextEventType::Location->value]
        );
        foreach ($earlier as $event) {
            $name = $event->getPayload()['name'] ?? null;
            if (!isset($shown[$event->getId()]) && is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        return null;
    }

    /**
     * Returns how many earlier exchanges the NPC had with the player while they are still new to each other, else null.
     *
     * 0 is their first conversation. An exchange is one chain where the NPC
     * was speaker or listener of a spoken dialogue or menu_dialogue line,
     * before this request and outside its chain (whose player line is
     * already stored). The whole stored timeline counts, not only the
     * selected history, so an old talk that fell out of the window still
     * counts. From context.first_meeting.exchanges earlier exchanges on, the
     * NPC knows the player and this is null. A load deletes the events after
     * the loaded point, so a talk the player loaded away is forgotten too.
     * Leaving first_meeting out of the NPC's Prompt sections list turns the
     * note off, for NPCs the player knew before anything was recorded.
     */
    public static function newAcquaintance(DialogueContextRequest $request): ?int
    {
        $npcId = $request->npcCharacterId;
        $config = new ConfigManager();
        if ($npcId === null || !$request->talksToPlayer || $config->promptSectionLeftOut('first_meeting', $npcId)) {
            return null;
        }
        $limit = (int) $config->getForCharacter(ConfigManager::CONTEXT_FIRST_MEETING_EXCHANGES, $npcId);
        $earlier = ContextEvent::countConversationsWith(
            $request->playthroughId,
            $npcId,
            $request->gamets,
            $request->gametm,
            $request->chainId,
            self::CONVERSATION_EVENT_TYPES,
            $limit
        );

        return $earlier < $limit ? $earlier : null;
    }

    /**
     * Describes the player's line for the memory search, or returns null when the request has no line.
     *
     * Memories newer than the oldest history line are left out: what they
     * tell is already in the prompt as history. The scene goes with it, to
     * order the memories found: the request's location, the placed NPCs of
     * the scene, and the mood of the NPC's newest reply in the history.
     *
     * @param array<int, ContextEvent> $recent The selected history, in game-time order.
     */
    private static function recallQuery(DialogueContextRequest $request, array $recent): ?MemoryRecallQuery
    {
        if ($request->playerText === null || trim($request->playerText) === '') {
            return null;
        }
        // A kept location change or time skip may be much older than the rest of the history, so it never moves the cutoff.
        $story = array_values(array_filter(
            $recent,
            static fn (ContextEvent $event): bool => !isset(self::KEPT_EVENTS[$event->getEventType()])
        ));
        $newestGamets = $story === [] ? $request->gamets : $story[0]->getGamets() - 1;

        return new MemoryRecallQuery(
            $request->playthroughId,
            $request->gamets,
            $request->gametm,
            $request->playerText,
            $request->intent,
            $newestGamets,
            $request->locationId,
            $request->sceneCharacterIds,
            self::latestReplyMood($recent, $request->npcCharacterId)
        );
    }

    /**
     * Returns the mood the NPC's newest own line in the history was said in, or '' when no line of it stored one.
     *
     * @param array<int, ContextEvent> $recent The selected history, in game-time order.
     */
    private static function latestReplyMood(array $recent, ?int $npcId): string
    {
        foreach (array_reverse($recent) as $event) {
            $mood = $event->getPayload()['mood'] ?? null;
            if (!is_string($mood) || trim($mood) === '') {
                continue;
            }
            foreach ($event->getCharactersPresent() as $entry) {
                if (($entry['role'] ?? null) === 'speaker' && ($entry['character_id'] ?? null) === $npcId) {
                    return trim($mood);
                }
            }
        }

        return '';
    }

    /**
     * Returns the event types the history of a dialogue may hold, for one NPC or, when null, for a scene.
     *
     * An NPC hears the spoken lines it was present for, and the actions,
     * location changes and book reads its switches in ConfigManager let in:
     * its own value, its profile's, or the global one. A scene follows the
     * global switches. The types enabled plugins declared come last: each
     * has its own switch among its plugin's settings, the same for everyone.
     *
     * @return array<int, string>
     */
    private function eventTypesFor(?int $npcCharacterId): array
    {
        $types = $npcCharacterId === null ? self::sceneEventTypes()
            : array_merge(self::SPOKEN_EVENT_TYPES, array_keys(self::SWITCHED_EVENT_TYPES));
        $config = new ConfigManager();
        // Ambient speech is switched like the other types, but it is never visible through the party.
        foreach (self::SPOKEN_SWITCHES + self::SWITCHED_EVENT_TYPES as $type => $switch) {
            if (!$config->isOn($switch, $npcCharacterId)) {
                $types = array_diff($types, [$type]);
            }
        }

        return [...array_values($types), ...$this->offeredPluginTypes()];
    }

    /**
     * Returns the plugin event types prompts are offered now: visible to NPCs, with their switch on.
     *
     * @return list<string>
     */
    private function offeredPluginTypes(): array
    {
        $this->eventTypes ??= EventTypeRegistry::createDefault();

        return $this->eventTypes->offeredPluginTypes();
    }

    /**
     * Returns the payload to store, with the narrative text the server writes when the game sent none.
     *
     * @param array<int, array<string, int|string|bool>> $characters The resolved characters present.
     * @return array<string, mixed>
     */
    private function withNarrativeText(ContextEventInput $input, array $characters, ?PhysicalFact $fact): array
    {
        $payload = $input->payload;
        if ($input->eventType === null) {
            // A plugin event brings its own text, or its type's text_template writes it from the payload.
            if (!array_key_exists(EventTypeDefinition::TEXT_FIELD, $payload) && $input->pluginType?->textTemplate !== null) {
                $names = [EventTypeDefinition::TEMPLATE_PLAYER => PlayerName::forDisplay()];
                foreach ($input->pluginType->roles as $role) {
                    $names[$role] = self::roleName($characters, $role);
                }
                $text = $input->pluginType->textFromTemplate($payload, $names);
                if ($text !== null) {
                    $payload[EventTypeDefinition::TEXT_FIELD] = $text;
                }
            }

            return $payload;
        }
        $actorName = self::roleName($characters, 'actor');
        $targetName = self::roleName($characters, 'target');
        $text = $fact === null ? NarrativeText::forEvent($input->eventType, $payload, $actorName, self::previousLocationName($input), $input->gamets, $targetName)
            : NarrativeText::forPhysicalFact($fact, $payload, $actorName, $targetName);
        if ($text !== null) {
            $payload['text'] = $text;
        }

        return $payload;
    }

    /**
     * Returns the last named location before a location event that has no name, or null when there is none to report.
     */
    private static function previousLocationName(ContextEventInput $input): ?string
    {
        $name = $input->payload['name'] ?? null;
        if ($input->eventType !== ContextEventType::Location || (is_string($name) && trim($name) !== '')) {
            return null;
        }
        $recent = ContextEvent::findHappened($input->playthroughId, $input->gamets, $input->gametm, null, self::LOCATION_LOOKBACK, [ContextEventType::Location->value]);
        foreach ($recent as $event) {
            $previous = $event->getPayload()['name'] ?? null;
            if (is_string($previous) && trim($previous) !== '') {
                return trim($previous);
            }
        }

        return null;
    }

    /**
     * Returns the name of the first stored character with a role: the player's, an NPC's canonical name, or null.
     *
     * @param array<int, array<string, int|string|bool>> $characters
     */
    private static function roleName(array $characters, string $role): ?string
    {
        foreach ($characters as $entry) {
            if (($entry['role'] ?? null) === $role) {
                return isset($entry['player']) ? PlayerName::forDisplay()
                    : (is_int($entry['character_id'] ?? null) ? Npc::findByCharacterId($entry['character_id'])?->getCanonicalName() : null);
            }
        }

        return null;
    }

    /**
     * Returns every event type that is part of what happened in a scene, which leaves out recalled memories and private thoughts.
     *
     * @return array<int, string>
     */
    private static function sceneEventTypes(): array
    {
        // Only the participants receive a Background Life conversation or trade, and only the followers quest progress.
        $excluded = [...self::PRIVATE_EVENT_TYPES, ContextEventType::BglConversation, ContextEventType::BglTrade, ContextEventType::QuestObjectiveDisplayed];

        return array_values(array_map(
            static fn (ContextEventType $type): string => $type->value,
            array_filter(ContextEventType::cases(), static fn (ContextEventType $type): bool => !in_array($type, $excluded, true))
        ));
    }

    /**
     * Describes one spoken line for the history: who said it, to whom, and what.
     *
     * own marks a line the NPC the history is for said itself; mood, gesture,
     * emotion_intensity and lang are what its reply stored, so the prompt can
     * show that line as the NPC's earlier answer.
     *
     * @return array<string, mixed>
     */
    private function historyLine(ContextEvent $event, ?int $npcId): array
    {
        $payload = $event->getPayload();
        $own = false;
        if ($npcId !== null) {
            foreach ($event->getCharactersPresent() as $entry) {
                if (($entry['role'] ?? null) === 'speaker' && ($entry['character_id'] ?? null) === $npcId) {
                    $own = true;
                    break;
                }
            }
        }
        $mark = $this->pluginMarks[(int) $event->getId()] ?? null;
        // A plugin's hide blanks the line as show_in_history does; its notes follow the text in brackets.
        $visible = ($payload['show_in_history'] ?? true) !== false && !($mark['hidden'] ?? false);
        $text = $visible && is_string($payload['text'] ?? null) ? $payload['text'] : '';
        if ($text === DialogueEventNormalizer::PENDING_PLACEHOLDER) {
            $text = '';
        }
        if ($text !== '' && ($mark['notes'] ?? []) !== []) {
            $text .= ' [' . implode('] [', $mark['notes']) . ']';
        }
        $line = [
            'event_id' => $event->getId(),
            'event_type' => $event->getEventType(),
            'gamets' => $event->getGamets(),
            'gametm' => $event->getGametm(),
            'request_id' => $event->getRequestId(),
            'speaker' => $this->nameOf($event, 'speaker', $payload['speaker_name'] ?? null),
            'listener' => $this->nameOf($event, 'listener', $payload['listener_name'] ?? null),
            'text' => $text,
            'own' => $own,
        ];
        if (($id = self::liveConversation($event)) !== null) {
            $line[self::CONVERSATION_ID] = $id;
            $line['scene_line'] = $event->getContextMetadata()['scene_line'] ?? null;
        }
        if ($text !== '' && $event->getEventType() === ContextEventType::QuestObjectiveDisplayed->value) {
            $line[QuestProgressText::LINE_KEY] = QuestProgressText::change($payload);
        }
        if (in_array($event->getEventType(), [ContextEventType::PlayerAction->value, ContextEventType::NpcAction->value], true)
            && ($fold = HistoryFold::lineData($event, $this->nameOf($event, 'actor', null), $text)) !== null) {
            $line[HistoryFold::LINE_KEY] = $fold;
        }
        foreach (self::REPLY_FIELDS as $field) {
            if (is_string($payload[$field] ?? null) && trim($payload[$field]) !== '') {
                $line[$field] = trim($payload[$field]);
            }
        }
        // The action this reply sent to the game, kept on its line once published (ContextEvent::noteReplyAction()).
        $replyAction = $event->getContextMetadata()[self::REPLY_ACTION] ?? null;
        if ($own && is_array($replyAction) && is_string($replyAction['action'] ?? null) && $replyAction['action'] !== '') {
            $line['action'] = $replyAction['action'];
            $line['action_item'] = is_string($replyAction['item'] ?? null) ? $replyAction['item'] : '';
        }

        return $line;
    }

    /**
     * Reads the hides and notes enabled plugins put on these events (core()->events()), for historyLine().
     *
     * @param list<ContextEvent> $events
     */
    private function loadPluginMarks(array $events): void
    {
        $ids = array_values(array_filter(array_map(static fn (ContextEvent $event): int => (int) $event->getId(), $events)));
        try {
            $this->pluginMarks = PluginDataDAO::enabledEventMarks($ids);
        } catch (Throwable $exception) {
            // A plugin's marks never cost a prompt its history.
            SoftFailure::log('ContextManager', 'plugin event marks', $exception);
            $this->pluginMarks = [];
        }
    }

    /** Only witnessed live dialogue uses this key. Background Life has a separate numeric payload ID. */
    public static function liveConversation(ContextEvent $event): ?string
    {
        $metadata = $event->getContextMetadata();
        $id = $metadata[self::CONVERSATION_ID] ?? null;

        return $event->getEventType() === ContextEventType::Dialogue->value && ($metadata['multichat'] ?? null) === true
            && DialogueContextRequest::isConversationId($id) ? $id : null;
    }

    /**
     * Returns what an event counts as toward max_events: the reply it is a segment of, or the event itself.
     */
    private static function replyKey(ContextEvent $event): string
    {
        if ($event->getEventType() === ContextEventType::Dialogue->value && $event->getRequestId() !== null) {
            foreach ($event->getCharactersPresent() as $entry) {
                if (($entry['role'] ?? null) === 'speaker') {
                    return 'reply:' . self::liveConversation($event) . ':' . $event->getRequestId() . ':'
                        . ($event->getContextMetadata()['scene_line'] ?? '') . ':' . ($entry['character_id'] ?? (isset($entry['player']) ? 'player' : '?'));
                }
            }
        }

        return 'event:' . spl_object_id($event);
    }

    /**
     * Joins the consecutive segments of one reply into one line.
     *
     * A reply is split into several dialogue events for speech: the same
     * request, speaker and listener, one after the other. The joined line
     * keeps the first segment's ids and game time, the texts in order,
     * separated by a space, and the first stored value of each reply field
     * and of the sent action (action, action_item).
     * Lines of different requests, speakers or listeners are never joined.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function joinReplySegments(array $lines): array
    {
        $joined = [];
        foreach ($lines as $line) {
            $last = $joined === [] ? null : $joined[count($joined) - 1];
            if ($last !== null
                && $line['event_type'] === ContextEventType::Dialogue->value
                && $last['event_type'] === ContextEventType::Dialogue->value
                && $line['request_id'] !== null && $line['request_id'] === $last['request_id']
                && ($line[self::CONVERSATION_ID] ?? null) === ($last[self::CONVERSATION_ID] ?? null)
                && ($line['scene_line'] ?? null) === ($last['scene_line'] ?? null)
                && $line['speaker'] === $last['speaker'] && $line['listener'] === $last['listener']
                && $line['text'] !== '' && $last['text'] !== ''
            ) {
                $last['text'] .= ' ' . $line['text'];
                foreach (self::REPLY_FIELDS as $field) {
                    if (!isset($last[$field]) && isset($line[$field])) {
                        $last[$field] = $line[$field];
                    }
                }
                // The sent action is kept on the reply's last segment, so the joined line takes it from there.
                if (!isset($last['action']) && isset($line['action'])) {
                    $last['action'] = $line['action'];
                    $last['action_item'] = $line['action_item'] ?? '';
                }
                $joined[count($joined) - 1] = $last;
                continue;
            }
            $joined[] = $line;
        }

        return $joined;
    }

    /**
     * Returns the name stored in the payload, or else the name of the character that has the role in the event.
     */
    private function nameOf(ContextEvent $event, string $role, mixed $payloadName): ?string
    {
        if (is_string($payloadName) && $payloadName !== '') {
            return $payloadName;
        }
        foreach ($event->getCharactersPresent() as $entry) {
            if (($entry['role'] ?? null) !== $role) {
                continue;
            }
            if (isset($entry['player'])) {
                return PlayerName::forDisplay();
            }
            if (is_int($entry['character_id'] ?? null)) {
                // The same character often speaks many lines, so each name is read once.
                $id = $entry['character_id'];
                $this->characterNames[$id] ??= Npc::findByCharacterId($id)?->getCanonicalName();

                return $this->characterNames[$id];
            }
        }

        return null;
    }

    /**
     * Tries again the references that could not be resolved when their events were recorded.
     *
     * Every event with unresolved references is visited once, in batches.
     * Resolved characters join the event's characters or party; the rest stay
     * in the metadata. Returns how many references were resolved.
     */
    public function resolvePendingReferences(): int
    {
        $resolvedCount = 0;
        $afterId = 0;
        do {
            $events = ContextEvent::findWithUnresolvedReferences($afterId, self::RESOLVE_BATCH);
            foreach ($events as $event) {
                $afterId = (int) $event->getId();
                $resolvedCount += $this->resolveEventReferences($event);
            }
        } while (count($events) === self::RESOLVE_BATCH);

        if ($resolvedCount > 0) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, "{$resolvedCount} pending context reference(s) resolved.");
        }

        return $resolvedCount;
    }

    /**
     * Tries again the pending references to one actor, such as right after it was registered.
     *
     * npc.add is answered before the NPC is stored, so an event sent just
     * after it can arrive first and keep the actor unresolved. Only events
     * naming this rid are visited. Returns how many references were resolved.
     */
    public function resolvePendingReferencesTo(string $rid): int
    {
        $runtimeId = RuntimeId::tryParse($rid);
        if ($runtimeId === null) {
            return 0;
        }
        $resolvedCount = 0;
        $afterId = 0;
        do {
            $events = ContextEvent::findWithUnresolvedReference($runtimeId->value, $afterId, self::RESOLVE_BATCH);
            foreach ($events as $event) {
                $afterId = (int) $event->getId();
                $resolvedCount += $this->resolveEventReferences($event);
            }
        } while (count($events) === self::RESOLVE_BATCH);

        if ($resolvedCount > 0) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, "{$resolvedCount} pending context reference(s) to {$runtimeId->value} resolved.");
        }

        return $resolvedCount;
    }

    /**
     * Turns references given by rid into character_id entries, collecting the ones that do not resolve.
     *
     * Entries that already carry a character_id are kept as they are. The
     * player (rid 00000014) is not an NPC and has no character_id: it is
     * stored as {"player": true} and never counts as unresolved.
     *
     * @param array<int, array{rid: string|null, character_id: int|null, role?: string}> $references
     * @param array<int, UnresolvedContextReference> $unresolved Receives the references that did not resolve.
     * @return array<int, array<string, int|string>>
     */
    private function resolveReferences(array $references, string $field, ?string $requestId, array &$unresolved): array
    {
        $resolved = [];
        foreach ($references as $reference) {
            $role = $reference['role'] ?? null;
            if ($reference['rid'] === null) {
                $resolved[] = self::characterEntry((int) $reference['character_id'], $role, null);
                continue;
            }
            if ($reference['rid'] === RuntimeId::PLAYER) {
                $resolved[] = $role === null ? ['player' => true] : ['player' => true, 'role' => $role];
                continue;
            }

            $resolution = $this->resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $reference['rid'], $requestId);
            if ($resolution->isResolved()) {
                $resolved[] = self::characterEntry((int) $resolution->stableId, $role, $reference['rid']);
            } else {
                $unresolved[] = new UnresolvedContextReference(
                    ActorReferenceResolver::REFERENCE_TYPE,
                    $reference['rid'],
                    $field,
                    $role,
                    $resolution->reason
                );
            }
        }

        return $resolved;
    }

    /**
     * Returns how the Locations page shows the request's location: its name and description, or null to keep the game's name.
     *
     * A game location's override name replaces the name the game sent; a
     * location hidden from prompts gives no name at all. A lookup failure
     * keeps the game's name: the overrides are optional.
     *
     * @return array{name: ?string, description: ?string, hidden: bool}|null
     */
    private static function catalogLocation(DialogueContextRequest $request): ?array
    {
        if ($request->locationId === null) {
            return null;
        }
        try {
            $override = Location::findOverride($request->locationId);
        } catch (\Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Reading the location override', $exception);
            return null;
        }
        if ($override === null) {
            return null;
        }
        if ($override['hidden']) {
            return ['name' => null, 'description' => null, 'hidden' => true];
        }

        return ['name' => $override['name'] ?? ($request->location['name'] ?? null), 'description' => $override['description'], 'hidden' => false];
    }

    /**
     * Names the place a location belongs to, so NPCs can tell same-named places apart: "Abandoned Shack (inside)"
     * for the interior of a same-named place, "Dragonsreach, in Whiterun" for a place inside another one.
     *
     * The hold has its own line, so a location whose parent is its hold keeps its name; so does one whose parent is
     * hidden from prompts. A lookup failure keeps the name: the catalog is optional.
     */
    private static function withParentPlace(int $locationId, string $name): string
    {
        try {
            $row = Location::findRow($locationId);
            $parentId = $row['parent_location_id'] ?? null;
            $parent = $parentId === null || $parentId === $row['hold_location_id'] ? null : Location::findRow($parentId);
        } catch (\Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Reading the location parent', $exception);
            return $name;
        }
        if ($parent === null || $parent['hidden'] || trim($parent['name']) === '') {
            return $name;
        }

        return mb_strtolower(trim($parent['name'])) === mb_strtolower(trim($name)) ? $name . ' (inside)' : $name . ', in ' . trim($parent['name']);
    }

    /**
     * Returns the description of the custom place the player stands at, from the scene's vicinity, or null.
     *
     * @param array<string, mixed> $world
     */
    private static function vicinityDescription(array $world): ?string
    {
        $vicinity = $world['vicinity'] ?? null;
        if (!is_array($vicinity) || ($vicinity['relation'] ?? null) !== 'at') {
            return null;
        }

        return is_string($vicinity['description'] ?? null) && $vicinity['description'] !== '' ? $vicinity['description'] : null;
    }

    /**
     * Returns the request's location observation, with the hold from the location catalog when the game sent none.
     *
     * The game's own hold wins; the catalog only fills the gap, from the
     * hierarchy the DLL exported.
     *
     * @return array<string, mixed>
     */
    private static function withCatalogHold(DialogueContextRequest $request): array
    {
        $observation = $request->location;
        if ($request->locationId === null || is_string($observation['hold'] ?? null)) {
            return $observation;
        }
        $hold = LocationManager::createDefault()->describe($request->locationId)['hold']['name'] ?? null;
        if (is_string($hold) && trim($hold) !== '') {
            $observation['hold'] = $hold;
        }

        return $observation;
    }

    /**
     * Adds to the observation where the player's position is: at a named place, or near a location when the game names none.
     *
     * Only an outdoor position the game sent is used, and only while the
     * location.vicinity setting is on. A lookup failure leaves the scene as
     * it was: the place line is optional.
     *
     * @param array<string, mixed> $observation
     * @return array<string, mixed>
     */
    private static function withVicinity(DialogueContextRequest $request, array $observation): array
    {
        $position = $observation['position'] ?? null;
        // A request read back from storage may hold whole coordinates as integers.
        if (!is_array($position) || !is_string($position['worldspace_rid'] ?? null)
            || !is_int($position['x'] ?? null) && !is_float($position['x'] ?? null)
            || !is_int($position['y'] ?? null) && !is_float($position['y'] ?? null)) {
            return $observation;
        }
        $position = ['worldspace_rid' => $position['worldspace_rid'], 'x' => (float) $position['x'], 'y' => (float) $position['y']];
        try {
            $config = new ConfigManager();
            if (!$config->isOn(ConfigManager::LOCATION_VICINITY)) {
                return $observation;
            }
            $vicinity = LocationManager::createDefault()->vicinity(
                $position,
                $request->playthroughId,
                (float) $config->get(ConfigManager::LOCATION_NEAR_RADIUS),
                (float) $config->get(ConfigManager::LOCATION_AROUND_RADIUS),
                // A reported location that is only a hold does not stop the nearest place from being named.
                is_string($observation['location_rid'] ?? null),
                $request->locationId
            );
        } catch (\Throwable $exception) {
            \Chim\Lib\SoftFailure::log('ContextManager', 'Finding the vicinity', $exception);
            return $observation;
        }
        if ($vicinity !== null) {
            $observation['vicinity'] = $vicinity;
        }

        return $observation;
    }

    /**
     * Finds the stable location of an event: a location event's from the BGSLocation rid the game sent, an action's or
     * the player's line's from where the player was.
     *
     * Only location events carry a rid, in payload.location_rid. An unknown
     * location (not exported yet) is kept as an unresolved reference, so the
     * event gets its location_id once the location reaches the catalog.
     * player.action, npc.action and a dialogue line the player speaks carry no
     * place, so they take the resolved location of the newest location event
     * at or before them; none, or an unresolved one, leaves them without.
     *
     * @param list<array<string, mixed>> $characters The event's resolved characters.
     * @param array<int, UnresolvedContextReference> $unresolved Receives the location when it does not resolve.
     */
    private function resolveLocation(ContextEventInput $input, array $characters, array &$unresolved): ?int
    {
        $playerSpeaks = $input->eventType === ContextEventType::Dialogue && in_array(['player' => true, 'role' => 'speaker'], $characters, true);
        if (in_array($input->eventType, [ContextEventType::PlayerAction, ContextEventType::NpcAction], true) || $playerSpeaks) {
            return ContextEvent::findLocationIdAt($input->playthroughId, $input->gamets, $input->gametm);
        }
        $rid = $input->payload['location_rid'] ?? null;
        if ($input->eventType !== ContextEventType::Location || !is_string($rid)) {
            return null;
        }
        $resolution = $this->resolver->resolve(LocationReferenceResolver::REFERENCE_TYPE, $rid, $input->requestId);
        if ($resolution->isResolved()) {
            return (int) $resolution->stableId;
        }
        if ($resolution->reason === UnresolvedReason::UnsupportedReferenceType) {
            // A resolver built without locations, as in some tests, has nothing to retry later.
            return null;
        }
        $unresolved[] = new UnresolvedContextReference(
            LocationReferenceResolver::REFERENCE_TYPE,
            $resolution->rid,
            UnresolvedContextReference::FIELD_LOCATION,
            null,
            $resolution->reason
        );

        return null;
    }

    /**
     * Resolves one event's pending references again, stores the result, and returns how many resolved.
     *
     * The stored narrative text is not rewritten. Only the event's ID, type,
     * payload and request ID are taken from $event: its characters, party and
     * metadata are read again under the event's row lock, so a resolver
     * holding an older copy never writes back references or metadata another
     * one already changed, and returns 0 when the event was deleted. The
     * resolver only reads the database, so the lock never waits on the game.
     * For an item transfer or equipment change, the detail row's NPC IDs
     * still NULL are then filled from those characters, by role, in the same
     * transaction; an ID already stored is kept.
     */
    private function resolveEventReferences(ContextEvent $event): int
    {
        return ContextEvent::updateLocked(
            (int) $event->getId(),
            fn (array $characters, array $party, array $metadata): int => $this->resolveLockedReferences($event, $characters, $party, $metadata)
        ) ?? 0;
    }

    /**
     * Resolves the pending references of a locked event's stored state, stores the result, and returns how many resolved.
     *
     * @param array<int, array<string, mixed>> $characters
     * @param array<int, array<string, mixed>> $party
     * @param array<string, mixed> $metadata
     */
    private function resolveLockedReferences(ContextEvent $event, array $characters, array $party, array $metadata): int
    {
        $eventId = (int) $event->getId();
        $stillUnresolved = [];
        $resolvedCount = 0;
        $locationId = null;

        foreach ($metadata[self::UNRESOLVED] ?? [] as $stored) {
            $reference = UnresolvedContextReference::fromArray($stored);
            if ($reference === null || !$reference->canResolveLater()) {
                $stillUnresolved[] = $stored;
                continue;
            }

            $resolution = $this->resolver->resolve($reference->referenceType, $reference->rid, $event->getRequestId());
            if (!$resolution->isResolved()) {
                $stillUnresolved[] = $stored;
                continue;
            }

            if ($reference->field === UnresolvedContextReference::FIELD_LOCATION) {
                $locationId = (int) $resolution->stableId;
                $resolvedCount++;
                continue;
            }
            $entry = self::characterEntry((int) $resolution->stableId, $reference->role, $reference->rid);
            if ($reference->field === UnresolvedContextReference::FIELD_PARTY) {
                $party[] = $entry;
            } else {
                $characters[] = $entry;
            }
            $resolvedCount++;
        }

        if ($resolvedCount > 0) {
            unset($metadata[self::UNRESOLVED]);
            if ($stillUnresolved !== []) {
                $metadata[self::UNRESOLVED] = $stillUnresolved;
            }
            ContextEvent::updateReferences($eventId, $characters, $party, $metadata, $locationId);
            if (PhysicalFact::isFact($event->getEventType(), $event->getPayload())) {
                PhysicalObservation::fillSubjects($eventId, PhysicalFact::subjectsOf($characters));
            }
        }

        return $resolvedCount;
    }

    /**
     * Builds a stored character entry; the rid is kept only to trace what the game sent.
     *
     * @return array<string, int|string>
     */
    private static function characterEntry(int $characterId, ?string $role, ?string $rid): array
    {
        $entry = ['character_id' => $characterId];
        if ($role !== null) {
            $entry['role'] = $role;
        }
        if ($rid !== null) {
            $entry['rid'] = $rid;
        }

        return $entry;
    }

    /**
     * Sorts events by gamets, then gametm, then ID.
     *
     * @param array<int, ContextEvent> $events
     * @return array<int, ContextEvent>
     */
    private static function inGameTimeOrder(array $events): array
    {
        usort($events, static fn (ContextEvent $a, ContextEvent $b): int =>
            [$a->getGamets(), $a->getGametm(), $a->getId()] <=> [$b->getGamets(), $b->getGametm(), $b->getId()]);

        return $events;
    }
}
