<?php

/**
 * core(): the stable way for a plugin to read and write chim's own data.
 *
 * Every read is for the active playthrough and returns null or [] when there is
 * none. Core's tables may change in any chim release; these helpers do not.
 * The data services connect to the database on first use, so call them in
 * handlers, never in register(). Writes go through the same managers and
 * checks as core's own code.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\Diary\WaitDiaries;
use Chim\Managers\PrivateThoughts\PrivateThoughts;
use Chim\Managers\ReferenceResolver\RuntimeId;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

final class CoreService
{
    // Stands for the player where a helper takes a character: the player has no chim character id.
    public const PLAYER = 'player';
    // Most tags one plugin keeps on one event, and the longest tag.
    public const MAX_EVENT_TAGS = 32;
    public const MAX_TAG_LENGTH = 100;

    // Core event types the game posts with the party it saw (core-events.md).
    private const GAME_EVENT_TYPES = ['ambient_dialogue', 'menu_dialogue', 'location', 'npc.action', 'player.action', 'time.skip'];

    private ?NpcReader $npcs = null;

    private ?EventReader $events = null;

    private ?WorldReader $world = null;

    private ?NarratorReader $narrator = null;

    private ?MemoryWriter $memories = null;

    private ?PlayerReader $player = null;

    private ?ProfileWriter $profiles = null;

    private ?ConfigAccess $config = null;

    private ?SpeechReader $speech = null;

    private ?BookReader $books = null;

    private ?QuestReader $quests = null;

    private ?DiaryReader $diaries = null;

    private ?OghmaWriter $oghma = null;

    private ?Automations $automations = null;

    private ?NpcEditor $npcEditor = null;

    private ?NpcTasks $tasks = null;

    private ?NpcProfiles $npcProfiles = null;

    private ?PromptEditor $prompts = null;

    private ?ActionEditor $actions = null;

    /**
     * @param string $pluginId The plugin the writes are made for.
     *
     * @internal Built by the plugin context; plugins call $context->core().
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns the active playthrough and its newest game time, or null when no playthrough is active.
     *
     * @return array{id: string, gamets: int, gametm: int}|null
     */
    public function playthrough(): ?array
    {
        Database::boot();
        $id = Playthrough::findActiveId();
        if ($id === null) {
            return null;
        }
        // The newest event or Background Life sample gives the time of day; a later save or load moves only gamets.
        $moment = BglRun::findNewestMoment($id);
        $gamets = max((int) ($moment['gamets'] ?? 0), (int) (PlaythroughDAO::latestGamets([$id])[$id] ?? 0));

        return ['id' => $id, 'gamets' => $gamets, 'gametm' => $gamets === (int) ($moment['gamets'] ?? -1) ? (int) $moment['gametm'] : 0];
    }

    /**
     * Returns the player's party as the game last reported it with an event, without the player.
     *
     * chim does not track companion orders as a state, so order is null.
     *
     * @return list<array{characterId: int, name: string|null, rid: string, order: null}>
     */
    public function party(): array
    {
        $playthrough = $this->playthrough();
        if ($playthrough === null) {
            return [];
        }
        // Only the game's own events carry the party it saw; lines the server writes may not.
        $newest = ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, 1, self::GAME_EVENT_TYPES)[0] ?? null;
        if ($newest === null) {
            return [];
        }
        $rids = [];
        foreach ($newest->getParty() as $member) {
            if (is_array($member) && is_int($member['character_id'] ?? null) && is_string($member['rid'] ?? null)) {
                $rids[$member['character_id']] = $member['rid'];
            }
        }
        $party = [];
        foreach (WaitDiaries::nativeParty($newest->getParty())[0] as $characterId) {
            $party[] = [
                'characterId' => $characterId,
                // The name only: npcs()->get() asks party() whether the NPC follows, so calling it here never ends.
                'name' => Npc::findByCharacterId($characterId)?->getCanonicalName(),
                'rid' => $rids[$characterId] ?? '',
                'order' => null,
            ];
        }

        return $party;
    }

    /**
     * Returns the NPC profile reader.
     */
    public function npcs(): NpcReader
    {
        return $this->npcs ??= new NpcReader($this);
    }

    /**
     * Returns the context event reader, which also hides events from the dialogue history and adds notes to them.
     */
    public function events(): EventReader
    {
        return $this->events ??= new EventReader($this, $this->pluginId);
    }

    /**
     * Returns the reader of the player's character.
     */
    public function player(): PlayerReader
    {
        return $this->player ??= new PlayerReader($this);
    }

    /**
     * Returns the reader of the player's surroundings.
     */
    public function world(): WorldReader
    {
        return $this->world ??= new WorldReader($this);
    }

    /**
     * Returns the reader of the narrator's settings.
     */
    public function narrator(): NarratorReader
    {
        return $this->narrator ??= new NarratorReader($this);
    }

    /**
     * Returns the long-term memory writer.
     */
    public function memories(): MemoryWriter
    {
        return $this->memories ??= new MemoryWriter($this, $this->pluginId);
    }

    /**
     * Returns the NPC profile writer.
     */
    public function profiles(): ProfileWriter
    {
        return $this->profiles ??= new ProfileWriter($this->pluginId);
    }

    /**
     * Returns the reader and writer of the Global settings plugins may use.
     */
    public function config(): ConfigAccess
    {
        return $this->config ??= new ConfigAccess($this->pluginId);
    }

    /**
     * Returns the reader of spoken dialogue lines.
     */
    public function speech(): SpeechReader
    {
        return $this->speech ??= new SpeechReader($this);
    }

    /**
     * Returns the reader of the books the player read.
     */
    public function books(): BookReader
    {
        return $this->books ??= new BookReader($this);
    }

    /**
     * Returns the reader of quest updates and the player's journal, and the writer of authored quests.
     */
    public function quests(): QuestReader
    {
        return $this->quests ??= new QuestReader($this, $this->pluginId);
    }

    /**
     * Returns the reader of diary entries.
     */
    public function diaries(): DiaryReader
    {
        return $this->diaries ??= new DiaryReader($this);
    }

    /**
     * Returns the writer of this plugin's own Oghma topics.
     */
    public function oghma(): OghmaWriter
    {
        return $this->oghma ??= new OghmaWriter($this->pluginId);
    }

    /**
     * Returns this plugin's own NPC scripts and triggers: save, add, run, stop and list them at run time.
     */
    public function automations(): Automations
    {
        return $this->automations ??= new Automations($this->pluginId);
    }

    /**
     * Returns the writer of NPC names, voices, profiles, profile locks, favourite flags and AI switches.
     */
    public function npcEditor(): NpcEditor
    {
        return $this->npcEditor ??= new NpcEditor($this->pluginId);
    }

    /**
     * Returns the NPC tasks of the active playthrough: assign, edit, cancel and complete them.
     */
    public function tasks(): NpcTasks
    {
        return $this->tasks ??= new NpcTasks($this, $this->pluginId);
    }

    /**
     * Returns the NPC profiles (sets of connectors NPCs pick): list, create, change and delete them.
     */
    public function npcProfiles(): NpcProfiles
    {
        return $this->npcProfiles ??= new NpcProfiles($this->pluginId);
    }

    /**
     * Returns the reader and writer of the user's prompt template additions.
     */
    public function prompts(): PromptEditor
    {
        return $this->prompts ??= new PromptEditor($this->pluginId);
    }

    /**
     * Returns the reader and writer of NPC action overrides and offer rules.
     */
    public function actions(): ActionEditor
    {
        return $this->actions ??= new ActionEditor($this->pluginId);
    }

    /**
     * Records plugin.<id>.<name> of this plugin from PHP, with the checks of the game's SendContextEvent, and returns its event id.
     *
     * $actors and $roles are parallel lists: each actor's character id, or self::PLAYER for the player, and
     * its role (a declared role or "present"). The event takes the playthrough's newest game time.
     *
     * @param list<int|string> $actors
     * @param list<string> $roles
     * @param array<string, mixed> $payload Declared fields; "text" is required.
     * @throws InvalidArgumentException When the type is not declared, the lists differ, or the payload is refused.
     * @throws LogicException When no playthrough is active.
     */
    public function recordEvent(string $name, array $actors, array $roles, array $payload): int
    {
        if (!array_is_list($actors) || !array_is_list($roles) || count($actors) !== count($roles)) {
            throw new InvalidArgumentException('recordEvent() needs one role for each actor.');
        }
        $playthrough = $this->requirePlaythrough();
        $present = [];
        foreach ($actors as $index => $characterId) {
            if (!is_string($roles[$index]) || ($characterId !== self::PLAYER && (!is_int($characterId) || $characterId < 1))) {
                throw new InvalidArgumentException('Each actor is a character id or CoreService::PLAYER, with a text role.');
            }
            // The player is rid 00000014 on the wire, as the game names it.
            $present[] = $characterId === self::PLAYER
                ? ['rid' => RuntimeId::PLAYER, 'role' => $roles[$index]]
                : ['character_id' => $characterId, 'role' => $roles[$index]];
        }
        // The same request the game sends to /api/v1/context/event, so the same rules apply.
        $input = ContextEventInput::fromGameRequest([
            'type' => 'context.event',
            'playthrough_id' => $playthrough['id'],
            'event_type' => 'plugin.' . $this->pluginId . '.' . $name,
            'gamets' => $playthrough['gamets'],
            'gametm' => $playthrough['gametm'],
            'characters_present' => $present,
            'payload' => $payload,
        ]);
        $event = ContextManager::createDefault()->record($input);

        return (int) $event->getId();
    }

    /**
     * Stores a tag of this plugin on a context event, kept beside the event; core's event row never changes.
     *
     * Read the tags back with events()->tags(). A tag stored before is kept once. The tag goes when its event is deleted
     * and is not copied with a playthrough copy. Returns false when the event does not exist or already holds
     * MAX_EVENT_TAGS tags of this plugin.
     *
     * @throws InvalidArgumentException When the event id is not positive, or the tag is empty, longer than
     *     MAX_TAG_LENGTH characters or holds control characters.
     */
    public function tagEvent(int $eventId, string $tag): bool
    {
        if ($eventId < 1) {
            throw new InvalidArgumentException('An event id is a positive number.');
        }
        $tag = trim($tag);
        if ($tag === '' || mb_strlen($tag) > self::MAX_TAG_LENGTH || preg_match('/\p{Cc}/u', $tag) !== 0) {
            throw new InvalidArgumentException('A tag is one line of 1 to ' . self::MAX_TAG_LENGTH . ' characters.');
        }
        Database::boot();

        return PluginDataDAO::tagEvent($this->pluginId, $eventId, $tag, self::MAX_EVENT_TAGS, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Adds a private thought to the NPC's newest line it said that the game played, and tells whether it was kept.
     *
     * A thought is shown again only to that NPC, with that line, as core's own private thoughts are. It is not kept
     * when the NPC's private thoughts setting is off, it has no such line yet, or that line already holds a thought.
     *
     * @throws InvalidArgumentException When the text is empty or longer than PrivateThoughts::MAX_LENGTH.
     */
    public function addPrivateThought(int $characterId, string $text): bool
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > PrivateThoughts::MAX_LENGTH || preg_match('/\p{Cc}/u', $text) === 1) {
            throw new InvalidArgumentException('A private thought is one line of 1 to ' . PrivateThoughts::MAX_LENGTH . ' characters.');
        }
        $playthrough = $this->playthrough();
        $owner = $playthrough === null ? null : PrivateThoughts::ownerName($characterId);
        if ($owner === null) {
            return false;
        }
        $lines = ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, 10, ['dialogue'], $characterId);
        foreach ($lines as $line) {
            $spoke = in_array(['character_id' => $characterId, 'role' => 'speaker'], array_map(
                static fn (mixed $actor): mixed => is_array($actor) ? array_intersect_key($actor, ['character_id' => true, 'role' => true]) : null,
                $line->getCharactersPresent()
            ), true);
            if ($spoke && $line->getRequestId() !== null) {
                $result = Playthrough::withActivePlaythrough($playthrough['id'], static fn (): bool => PrivateThoughts::attach(
                    (int) $line->getId(), $playthrough['id'], (string) $line->getRequestId(), $characterId, $owner, $text
                ));

                return ($result['result'] ?? false) === true;
            }
        }

        return false;
    }

    /**
     * Returns the active playthrough, or throws when there is none.
     *
     * @return array{id: string, gamets: int, gametm: int}
     * @throws LogicException When no playthrough is active.
     */
    public function requirePlaythrough(): array
    {
        return $this->playthrough() ?? throw new LogicException('No playthrough is active; load a save first.');
    }
}
