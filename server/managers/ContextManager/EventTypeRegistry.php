<?php

/**
 * Lists every event type the server knows, each described once, for the reference, the event monitor and the checks.
 *
 * A core type is put together from what already decides its behaviour: the
 * ContextEventType enum names it, its normalizer says which fields and roles
 * it cannot do without, and ContextManager's lists say who sees it and which
 * switch takes it out of prompts. Only what exists nowhere else is written
 * here: the description, who records the type, and its optional fields.
 * Plugin types come from the manifests of the enabled plugins.
 * The registry never changes what the server accepts; it describes it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ContextManager\Normalizer\ContextEventNormalizer;
use Chim\Managers\ContextManager\Normalizer\TimeSkipEventNormalizer;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\WorldManager\LocationObservation;
use LogicException;

final class EventTypeRegistry
{
    // The wire name of a plugin type: "plugin.", the plugin id, a dot, and the type's own name in snake_case.
    public const PLUGIN_TYPE_PATTERN = '/^plugin\.[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}$/';

    // The detail fields of killed, cast_spell and reanimation actions, which ActionNarration words.
    private const FIGHT_AND_MAGIC_FIELDS = [
        'target_name' => ['type' => 'string', 'description' => 'Kills, aimed spells and reanimations: the name of the one on the other side.'],
        'weapon' => ['type' => 'string', 'description' => 'Kills: the weapon of the blow.'],
        'spell' => ['type' => 'string', 'description' => 'The spell cast, of the killing blow or of the reanimation.'],
        'unarmed' => ['type' => 'boolean', 'description' => 'Kills: the blow was dealt with bare hands.'],
        'finisher' => ['type' => 'boolean', 'description' => 'Kills: a kill move.'],
        'foe' => ['type' => 'enum', 'description' => 'Kills: a dragon, or a foe far stronger than the player.', 'options' => ['dragon', 'stronger']],
        'duration_game_hours' => ['type' => 'number', 'description' => 'Reanimations: game hours the magic lasts, when it has an end.'],
    ];

    private const TEXT_LINE = ['type' => 'string', 'description' => 'The line the prompt shows; the server writes it when the game sends none.'];

    /**
     * What only this table knows about each core type. "required" and "roles" are given only for
     * the types no normalizer checks, because the server's own recorder always writes them.
     *
     * @var array<string, array{description: string, recorded_by: string, fields: array<string, array{type: string, description: string, options?: list<string>}>, required?: list<string>, roles?: list<string>}>
     */
    private const CORE = [
        'dialogue' => [
            'description' => 'A line of a conversation with an NPC: what the player said and each part of an NPC reply. '
                . 'It needs a chain_id, starts pending and counts once the game reports it was spoken.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'What was said.'],
                'speaker_name' => ['type' => 'string', 'description' => 'The name to show for the speaker, when it is not the character\'s own.'],
                'listener_name' => ['type' => 'string', 'description' => 'The name to show for the listener.'],
                'mood' => ['type' => 'string', 'description' => 'The mood an NPC reply was said in.'],
                'emotion_intensity' => ['type' => 'string', 'description' => 'How strong that mood was.'],
                'gesture' => ['type' => 'string', 'description' => 'The gesture that went with an NPC reply.'],
                'lang' => ['type' => 'string', 'description' => 'The language of an NPC reply.'],
            ],
        ],
        'ambient_dialogue' => [
            'description' => 'A line the game itself played without the player asking, such as a bark or overheard speech. It is stored as already spoken.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'What was said.'],
                'topic' => ['type' => 'string', 'description' => 'The game topic the line belongs to.'],
            ],
        ],
        'menu_dialogue' => [
            'description' => 'One line of a conversation through the game\'s own dialogue menu. It is stored as already spoken.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'What was said.'],
            ],
        ],
        'location' => [
            'description' => 'The player changed location. Every field is optional: a place the game cannot name is still a change.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'name' => ['type' => 'string', 'description' => 'The name of the new location.'],
                'location_rid' => ['type' => 'string', 'description' => 'The game\'s hexadecimal ID of the location; the server resolves it to a stable location.'],
                'cell_rid' => ['type' => 'string', 'description' => 'The game\'s hexadecimal ID of the cell.'],
                'interior' => ['type' => 'boolean', 'description' => 'Whether the place is indoors.'],
                'hold' => ['type' => 'string', 'description' => 'The hold the place is in.'],
                'weather' => ['type' => 'enum', 'description' => 'The weather there.', 'options' => LocationObservation::WEATHER],
                'description' => ['type' => 'string', 'description' => 'A sentence about the change, used when the place has no name.'],
                'text' => self::TEXT_LINE,
            ],
        ],
        'npc.action' => [
            'description' => 'Something an NPC did. With the action items_transferred or equipment_changed it is an item transfer '
                . 'or a change of equipment, with checked items and one detail row. With the action resurrected, the NPC '
                . 'that was dead has returned from the dead and is no longer treated as dead.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'action' => ['type' => 'string', 'description' => 'A short word for what was done, such as draw_weapon.'],
                'description' => ['type' => 'string', 'description' => 'A sentence about it; it becomes the text when none is sent.'],
                ...self::FIGHT_AND_MAGIC_FIELDS,
                'direction' => ['type' => 'enum', 'description' => 'Item transfers only: which way the items went.', 'options' => ['give', 'take']],
                'trade' => ['type' => 'boolean', 'description' => 'Item transfers only: true when it was a trade with a merchant (sold, bought, paid or received).'],
                'items' => ['type' => 'list', 'description' => 'Item transfers and equipment changes only: 1 to 32 items with a name and a count or an equipped flag.'],
                'text' => self::TEXT_LINE,
            ],
        ],
        'player.action' => [
            'description' => 'Something the player did.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'action' => ['type' => 'string', 'description' => 'A short word for what was done, such as sheathe_weapon.'],
                'description' => ['type' => 'string', 'description' => 'A sentence about it; it becomes the text when none is sent.'],
                ...self::FIGHT_AND_MAGIC_FIELDS,
                'text' => self::TEXT_LINE,
            ],
        ],
        'book.read' => [
            'description' => 'The player read a book, note or letter. The server records it from the books/read endpoint, after storing the book; '
                . 'the payload names the book and never holds its text.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'title' => ['type' => 'string', 'description' => 'The title of the book.'],
                'book_id' => ['type' => 'integer', 'description' => 'The stored book.'],
                'kind' => ['type' => 'string', 'description' => 'Book, note or letter.'],
                'book_rid' => ['type' => 'string', 'description' => 'The game\'s hexadecimal ID of the book.'],
                'read_from' => ['type' => 'enum', 'description' => 'Where the player read it.', 'options' => ['world', 'inventory']],
                'description' => ['type' => 'string', 'description' => 'A sentence about the read.'],
                'text' => ['type' => 'string', 'description' => 'The line the prompt shows, written by the server.'],
            ],
        ],
        'time.skip' => [
            'description' => 'Game time the player skipped by waiting or sleeping. Its game time is the end of the skip.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'cause' => ['type' => 'enum', 'description' => 'What made the time pass.', 'options' => TimeSkipEventNormalizer::CAUSES],
                'hours' => ['type' => 'number', 'description' => 'Game hours that passed, from 0 to ' . TimeSkipEventNormalizer::MAX_HOURS . '.'],
                'interrupted' => ['type' => 'boolean', 'description' => 'Whether the wait or the sleep was cut short.'],
                'text' => self::TEXT_LINE,
            ],
        ],
        'memory.recall' => [
            'description' => 'A long-term memory that came back to one NPC after its reply. Only the server writes it; '
                . 'it is bookkeeping for the next recall and never part of a history.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'memory_id' => ['type' => 'integer', 'description' => 'The recalled memory.'],
                'text' => ['type' => 'string', 'description' => 'The text of the memory.'],
                'memory_gamets' => ['type' => 'integer', 'description' => 'The game time the memory is about.'],
                'score' => ['type' => 'number', 'description' => 'How well the memory matched.'],
            ],
            'required' => ['memory_id', 'text', 'memory_gamets', 'score'],
            'roles' => ['recaller'],
        ],
        'bgl.thought' => [
            'description' => 'An inner thought Background Life gave an NPC while the player was away. Only the bgl-life worker writes it, '
                . 'and only that NPC ever sees it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'The line the prompt shows.'],
                'thought' => ['type' => 'string', 'description' => 'The thought itself.'],
                'run_id' => ['type' => 'integer', 'description' => 'The Background Life run that wrote it.'],
            ],
            'required' => ['text', 'thought', 'run_id'],
            'roles' => ['actor'],
        ],
        'bgl.travel' => [
            'description' => 'An NPC set out on, finished or gave up a trip Background Life sent it on. Only Background Life writes it, '
                . 'and only that NPC ever sees it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'The line the prompt shows.'],
                'phase' => ['type' => 'string', 'description' => 'departed, arrived, home, stuck or not_started.'],
                'history_id' => ['type' => 'integer', 'description' => 'The core_bgl_history row of the trip.'],
            ],
            'required' => ['text', 'phase', 'history_id'],
            'roles' => ['actor'],
        ],
        'bgl.diary' => [
            'description' => 'The diary entry of a Background Life run. Only the bgl-life worker writes it, and only its author ever sees it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'The line the prompt shows.'],
                'run_id' => ['type' => 'integer', 'description' => 'The Background Life run that wrote it.'],
            ],
            'required' => ['text', 'run_id'],
            'roles' => ['actor'],
        ],
        'bgl.conversation' => [
            'description' => 'A conversation Background Life simulated between an NPC and someone near it, or a merchant it traded with, '
                . 'while the player was away. Only the bgl-life worker writes it, and only the NPCs who talked have it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'The line the prompt shows: who talked, where, and what they said.'],
                'summary' => ['type' => 'string', 'description' => 'One sentence on what the conversation was about.'],
                'conversation_id' => ['type' => 'integer', 'description' => 'The core_bgl_conversation row.'],
            ],
            'required' => ['text', 'summary', 'conversation_id'],
            'roles' => ['speaker'],
        ],
        'bgl.trade' => [
            'description' => 'A purchase or sale a Background Life NPC made with a merchant, once it was simulated or the game carried it out. '
                . 'Only Background Life writes it, and only the NPC and the merchant have it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'The line the prompt shows: who bought or sold what, from or to whom, for how much gold.'],
                'action' => ['type' => 'string', 'description' => 'buy or sell, as the NPC did it.'],
                'item' => ['type' => 'string', 'description' => 'The item name.'],
                'count' => ['type' => 'integer', 'description' => 'How many.'],
                'gold' => ['type' => 'integer', 'description' => 'The gold that changed hands.'],
                'ledger_id' => ['type' => 'integer', 'description' => 'The core_bgl_ledger row of the deal.'],
            ],
            'required' => ['text', 'action', 'item', 'count', 'gold', 'ledger_id'],
            'roles' => ['buyer', 'seller'],
        ],
        'editor.event' => [
            'description' => 'A note the NPC history editor wrote for the NPCs it names. Only that editor writes it. '
                . 'Each named NPC sees the text in its own prompt; a scene, the party, memories and diaries do not.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_SERVER,
            'fields' => [
                'text' => ['type' => 'string', 'description' => 'The note, shown as written.'],
            ],
            'required' => ['text'],
            'roles' => ['recipient'],
        ],
        'quest.objective_displayed' => [
            'description' => 'The game showed the player a quest objective as new, completed or failed. With the journal\'s wording, the '
                . 'followers listed in party have it in their history and memories, and nobody else; with the identity only, nobody has it. '
                . 'It needs the load\'s session_id and a UUID request_id, and plugins are never handed it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'plugin' => ['type' => 'string', 'description' => 'The plugin file the quest comes from, such as skyrim.esm.'],
                'baseid' => ['type' => 'string', 'description' => 'The quest\'s FormID local to that plugin, eight hexadecimal digits, not 00000000.'],
                'objective_index' => ['type' => 'integer', 'description' => 'The objective index, from 0 to 65535.'],
                'instance_id' => ['type' => 'integer', 'description' => 'The quest instance the objective belongs to, from 0 to 4294967295.'],
                'state' => ['type' => 'enum', 'description' => 'What happened to the objective; sent with the two texts.', 'options' => ['displayed', 'completed', 'failed']],
                'quest_name' => ['type' => 'string', 'description' => 'The quest\'s journal name, or empty.'],
                'objective_text' => ['type' => 'string', 'description' => 'The objective as the journal words it.'],
                'text' => self::TEXT_LINE,
            ],
        ],
        'quest.journal' => [
            'description' => 'The quests of the player\'s journal, tracked ones first, held by the followers listed in party. The newest one is a section '
                . 'of those followers\' prompts, never a history line or a memory. It needs the load\'s session_id and a UUID request_id, '
                . 'and plugins are never handed it.',
            'recorded_by' => EventTypeDefinition::RECORDED_BY_GAME,
            'fields' => [
                'complete' => ['type' => 'boolean', 'description' => 'False when the game\'s reading was cut at its bounds.'],
                'quests' => ['type' => 'list', 'description' => 'The journal quests, tracked ones first, each {name, objectives, active}; active is the '
                    . 'journal\'s tracked flag and true when missing. Empty when nobody holds the journal any more.'],
            ],
        ],
    ];

    /** @var array<string, EventTypeDefinition>|null Every definition by type name, built on first use. */
    private ?array $definitions = null;

    /** @var array<string, EventTypeDefinition>|null The plugin types by name, built on first use. */
    private ?array $pluginDefinitionsByName = null;

    /**
     * Keeps what the definitions are built from; use createDefault() outside tests.
     *
     * @param array<int, ContextEventNormalizer> $normalizers The normalizers the ContextManager records with.
     * @param array<string, array{types: array<string, array<string, mixed>>, settings: array<string, mixed>}> $pluginTypes
     *     Plugin id => its declared event types and its settings, as PluginHost::eventTypes() returns them.
     */
    public function __construct(private readonly array $normalizers, private readonly array $pluginTypes = [])
    {
    }

    /**
     * Creates the registry of this server: the default normalizers and the enabled plugins.
     */
    public static function createDefault(): self
    {
        return new self(ContextManager::defaultNormalizers(), PluginHost::shared()->eventTypes());
    }

    /**
     * Tells whether a name has the form of a plugin type, whether or not a plugin declares it.
     */
    public static function isPluginTypeName(string $name): bool
    {
        return preg_match(self::PLUGIN_TYPE_PATTERN, $name) === 1;
    }

    /**
     * Returns every definition by type name: the core types in the enum's order, then the plugin types by name.
     *
     * @return array<string, EventTypeDefinition>
     */
    public function all(): array
    {
        $this->definitions ??= $this->coreDefinitions() + $this->pluginDefinitions();

        return $this->definitions;
    }

    /**
     * Returns the definition of a type, or null when no core type or enabled plugin has that name.
     */
    public function find(string $name): ?EventTypeDefinition
    {
        return $this->all()[$name] ?? null;
    }

    /**
     * Returns the names of the plugin types prompts are offered: visible to NPCs, with their switch on.
     *
     * Only the plugin definitions are built, so every history selection
     * and the memory worker read this without describing the core types.
     *
     * @return list<string>
     */
    public function offeredPluginTypes(): array
    {
        $names = [];
        foreach ($this->pluginDefinitions() as $name => $definition) {
            if ($definition->isOffered()) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Describes every type for the reference, in the order of all().
     *
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_values(array_map(static fn (EventTypeDefinition $definition): array => $definition->toArray(), $this->all()));
    }

    /**
     * Builds the definition of every core type from its enum case, its normalizer and ContextManager's lists.
     *
     * @return array<string, EventTypeDefinition>
     * @throws LogicException When an enum case has no description here: a new type must be described once.
     */
    private function coreDefinitions(): array
    {
        $normalizers = [];
        foreach ($this->normalizers as $normalizer) {
            $normalizers[$normalizer->eventType()->value] = $normalizer;
        }
        $switches = ContextManager::SPOKEN_SWITCHES + ContextManager::SWITCHED_EVENT_TYPES;

        $definitions = [];
        foreach (ContextEventType::cases() as $type) {
            $name = $type->value;
            $core = self::CORE[$name] ?? throw new LogicException("Event type {$name} has no description in EventTypeRegistry::CORE.");
            $needs = isset($normalizers[$name])
                ? $normalizers[$name]->requirements()
                : ['payload' => $core['required'] ?? [], 'roles' => $core['roles'] ?? []];
            $definitions[$name] = new EventTypeDefinition(
                $name,
                $core['description'],
                $core['recorded_by'],
                self::coreFields($needs['payload'], $core['fields']),
                $needs['roles'],
                self::coreVisibility($type),
                $switches[$name] ?? null
            );
        }

        return $definitions;
    }

    /**
     * Lists a core type's fields: the required ones first, in the order they are checked, then the optional ones.
     *
     * @param list<string> $required
     * @param array<string, array{type: string, description: string, options?: list<string>}> $described
     * @return list<array{name: string, type: string, required: bool, description: string, options?: list<string>}>
     */
    private static function coreFields(array $required, array $described): array
    {
        $fields = [];
        foreach (array_unique([...$required, ...array_keys($described)]) as $name) {
            $field = [
                'name' => $name,
                'type' => $described[$name]['type'] ?? 'string',
                'required' => in_array($name, $required, true),
                'description' => $described[$name]['description'] ?? '',
            ];
            if (isset($described[$name]['options'])) {
                $field['options'] = array_values($described[$name]['options']);
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * Tells who has events of a core type in its history, from the lists ContextManager selects with.
     */
    private static function coreVisibility(ContextEventType $type): string
    {
        if (in_array($type->value, ContextManager::EVERYONE_EVENT_TYPES, true)) {
            return EventTypeDefinition::VISIBLE_EVERYONE;
        }
        if (in_array($type->value, ContextManager::SPOKEN_EVENT_TYPES, true)) {
            return EventTypeDefinition::VISIBLE_PRESENT;
        }
        if (!isset(ContextManager::SWITCHED_EVENT_TYPES[$type->value])) {
            return EventTypeDefinition::VISIBLE_NEVER;
        }

        return in_array($type, ContextManager::PRIVATE_EVENT_TYPES, true)
            ? EventTypeDefinition::VISIBLE_OWN_NPC
            : EventTypeDefinition::VISIBLE_PRESENT_OR_PARTY;
    }

    /**
     * Returns the definitions of the types the enabled plugins declared, by name, each with the state of its own switch.
     *
     * @return array<string, EventTypeDefinition>
     */
    private function pluginDefinitions(): array
    {
        if ($this->pluginDefinitionsByName !== null) {
            return $this->pluginDefinitionsByName;
        }
        $definitions = [];
        foreach ($this->pluginTypes as $pluginId => $plugin) {
            foreach ($plugin['types'] as $name => $declaration) {
                $included = ($plugin['settings'][EventTypeDefinition::includeSettingName((string) $name)] ?? false) === true;
                $definition = EventTypeDefinition::fromPlugin((string) $pluginId, (string) $name, $declaration, $included);
                $definitions[$definition->name] = $definition;
            }
        }
        ksort($definitions, SORT_STRING);

        return $this->pluginDefinitionsByName = $definitions;
    }
}
