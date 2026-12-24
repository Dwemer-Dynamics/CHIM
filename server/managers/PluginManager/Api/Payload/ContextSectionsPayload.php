<?php

/**
 * Filtered by dialogue.context.sections: the data an NPC's prompt is written from, before it becomes text.
 *
 * $sections holds the core sections (world, character, inventory, knowledge,
 * memories, rumors, actions, nearbyActors, nearbyCreatures, nearbyItems, party,
 * pointsOfInterest, history) as ContextManager built them. Plugins add their own prompt
 * sections with withPluginSection(); PromptManager writes each as an XML
 * section placed after the core section it names, escaping every line.
 * withNearbyActorCustomState() is separate: one short public fact on one admitted
 * nearby actor row, never a plugin section and never an anchor.
 *
 * The hook fires on every AI turn; turnKind() says which (TurnKind). The player and
 * Rechat turns and a plugin comment carry the core sections. A companion, bored,
 * event or quest comment, a narrator line and a Director turn have empty $sections;
 * plugin sections added to them are written into their short prompt.
 *
 * Three switches apply for this turn only: withoutActions() hides offered actions, withEmotions() adds
 * emotion words the reply may use, and withEnforcedActions() asks the model to pick an action when one fits.
 * Core keeps its own action list after the filter, so editing sections['actions'] never hides a core action;
 * withoutActions() does. The three switches act on the player and Rechat turns, which carry an action list
 * and the reply instructions; the short-prompt turns ignore them.
 *
 * withForcedEmotion() and withForcedListener() fix the reply's emotion and listener (by character id) before the
 * model is asked. Core puts them into the reply fields as they stream in, so every streamed line already carries
 * them, and into the validated reply. They act on the player and Rechat turns and on the
 * companion, bored and event comments and plugin turns; the narrator, quest and Director turns ignore
 * them. The last call wins, and filters run in priority order.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\ContextManager\NearbyActorCustomState;
use Chim\Managers\PluginManager\Api\TurnKind;
use InvalidArgumentException;

final class ContextSectionsPayload
{
    // Prompt sections a plugin section can follow, in the order PromptManager writes them.
    public const ANCHORS = [
        'world', 'character', 'inventory', 'knowledge', 'memories', 'rumors', 'general_instructions',
        'available_actions_list', 'nearby_actors', 'nearby_creatures', 'nearby_items', 'adventuring_party', 'points_of_interest',
    ];

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    private const MAX_LINES = 50;
    private const MAX_LINE_LENGTH = 2000;
    // An action wire name, and the caps on hidden actions and added emotion words.
    private const ACTION_NAME_PATTERN = '/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/';
    private const MAX_HIDDEN_ACTIONS = 128;
    private const EMOTION_PATTERN = '/\A[a-z][a-z_-]{0,31}\z/';
    private const MAX_ADDED_EMOTIONS = 16;
    // A forced emotion strength such as "strong" or "very strong".
    private const INTENSITY_PATTERN = '/\A[a-z][a-z _-]{0,31}\z/';
    // withForcedListener()'s id for the player, who has no character id.
    public const PLAYER = 0;

    /** @var array<int, string> One-line public facts keyed by the original nearbyActors position. */
    private readonly array $nearbyActorFacts;

    /** @var list<mixed> nearbyActors as this hook first received them. A later replacement does not retarget facts. */
    private readonly array $admittedNearbyActors;

    /**
     * @param array<string, mixed> $sections
     * @param int|null $npcCharacterId The NPC that will answer, when known.
     * @param string|null $npcName The name the game gave the answering NPC.
     * @param int|null $speakerCharacterId Who spoke to the NPC when it is another NPC; null for the player.
     * @param string|null $speakerName The name the game gave whoever spoke, usually the player's.
     * @param array<int, string> $nearbyActorFacts Facts already checked by withNearbyActorCustomState(); copied, not replaced.
     * @param list<mixed>|null $admittedNearbyActors The nearby rows this payload was built from. Null reads them from $sections.
     * @param string $turnKind One of TurnKind's kinds.
     * @param list<string> $hiddenActions Action wire names withoutActions() hid for this turn.
     * @param list<string> $addedEmotions Emotion words withEmotions() added for this turn.
     * @param bool $enforceActions Set by withEnforcedActions().
     * @param array{emotion?: string, emotion_intensity?: string, listener_character_id?: int} $forcedReplyFields Set by
     *     withForcedEmotion() and withForcedListener().
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly ?int $npcCharacterId,
        public readonly int $gamets,
        public readonly ?string $chainId,
        public readonly array $sections,
        public readonly ?string $npcName = null,
        public readonly ?int $speakerCharacterId = null,
        public readonly ?string $speakerName = null,
        array $nearbyActorFacts = [],
        ?array $admittedNearbyActors = null,
        private readonly string $turnKind = TurnKind::PLAYER,
        private readonly array $hiddenActions = [],
        private readonly array $addedEmotions = [],
        private readonly bool $enforceActions = false,
        private readonly array $forcedReplyFields = [],
    ) {
        $this->admittedNearbyActors = $admittedNearbyActors ?? NearbyActorCustomState::rows($sections['nearbyActors'] ?? null);
        $this->nearbyActorFacts = $nearbyActorFacts;
    }

    /**
     * Returns the kind of AI turn this prompt is for (TurnKind).
     */
    public function turnKind(): string
    {
        return $this->turnKind;
    }

    /**
     * Returns a copy with one core section replaced.
     *
     * @throws InvalidArgumentException When the name is the reserved "plugins" list.
     */
    public function withSection(string $name, mixed $value): self
    {
        if ($name === 'plugins') {
            throw new InvalidArgumentException('Use withPluginSection() to add plugin sections.');
        }
        $sections = $this->sections;
        $sections[$name] = $value;

        return $this->copy($sections);
    }

    /**
     * Returns a copy without a core section, so the prompt leaves it out.
     */
    public function withoutSection(string $name): self
    {
        $sections = $this->sections;
        unset($sections[$name]);

        return $this->copy($sections);
    }

    /**
     * Returns a copy with a plugin section: an XML tag holding plain text lines, placed after a core section.
     *
     * Adding a section with the same name again replaces it. An empty list of lines removes it.
     *
     * @param list<string> $lines
     * @throws InvalidArgumentException When the name, the anchor or the lines are not acceptable.
     */
    public function withPluginSection(string $name, array $lines, string $after = 'character'): self
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || in_array($name, self::ANCHORS, true)) {
            throw new InvalidArgumentException("'{$name}' cannot be the name of a plugin section.");
        }
        if (!in_array($after, self::ANCHORS, true)) {
            throw new InvalidArgumentException("'{$after}' is not a prompt section; use one of " . implode(', ', self::ANCHORS) . '.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentException('A plugin section holds at most ' . self::MAX_LINES . ' lines.');
        }
        foreach ($lines as $line) {
            if (!is_string($line) || strlen($line) > self::MAX_LINE_LENGTH) {
                throw new InvalidArgumentException('Every line must be a text of at most ' . self::MAX_LINE_LENGTH . ' characters.');
            }
        }

        $plugins = array_values(array_filter(
            $this->pluginSections(),
            static fn (array $section): bool => $section['name'] !== $name
        ));
        if ($lines !== []) {
            $plugins[] = ['name' => $name, 'after' => $after, 'lines' => array_values($lines)];
        }
        $sections = $this->sections;
        $sections['plugins'] = $plugins;

        return $this->copy($sections);
    }

    /**
     * Returns a copy with one short public, observable fact on an admitted nearby actor, or this payload when it cannot.
     *
     * $position is the index of sections['nearbyActors'] as this hook received it. The player and the answering NPC
     * are already absent from that list. The same position again replaces the fact. A blank fact removes it. This does
     * not take an anchor, a runtime id, or an actor record, and it does not write the fact into the section data.
     * Text that is not valid UTF-8, not one short line, or past the aggregate bound is ignored. There is nothing to
     * attach when the answering NPC is unknown, the position is not one of those rows, or the rows have been replaced.
     */
    public function withNearbyActorCustomState(int $position, string $fact): self
    {
        if ($this->npcCharacterId === null || !$this->nearbyRowsIntact() || !array_key_exists($position, $this->admittedNearbyActors)) {
            return $this;
        }
        $line = NearbyActorCustomState::line($fact);
        $facts = $this->nearbyActorFacts;
        if ($line === '') {
            if (!NearbyActorCustomState::isBlank($fact) || !array_key_exists($position, $facts)) {
                return $this;
            }
            unset($facts[$position]);

            return $this->copy($this->sections, $facts);
        }
        $facts[$position] = $line;
        ksort($facts);
        if (!NearbyActorCustomState::withinTotal($facts)) {
            return $this;
        }

        return $this->copy($this->sections, $facts);
    }

    /**
     * Returns the public facts still bound to the original nearby rows, by position, not escaped.
     *
     * Empty when the answering NPC is unknown or the nearby rows are no longer the ones this hook received.
     *
     * @return array<int, string>
     */
    public function nearbyActorCustomStates(): array
    {
        if ($this->npcCharacterId === null || !$this->nearbyRowsIntact()) {
            return [];
        }

        return $this->nearbyActorFacts;
    }

    /**
     * Returns a copy that hides these actions, core or plugin, from this turn's offered list.
     *
     * Names are wire names such as "give_item_to" or a plugin's "Hug". Hiding adds to earlier calls; an unknown
     * name hides nothing. The model never sees a hidden action, and a reply that names one runs nothing.
     *
     * @param list<string> $names
     * @throws InvalidArgumentException When a name is not an action wire name, or more than 128 are hidden.
     */
    public function withoutActions(array $names): self
    {
        $hidden = $this->hiddenActions;
        foreach ($names as $name) {
            if (!is_string($name) || preg_match(self::ACTION_NAME_PATTERN, $name) !== 1) {
                throw new InvalidArgumentException('An action name starts with a letter and holds only letters, digits and underscores.');
            }
            if (!in_array($name, $hidden, true)) {
                $hidden[] = $name;
            }
        }
        if (count($hidden) > self::MAX_HIDDEN_ACTIONS) {
            throw new InvalidArgumentException('At most ' . self::MAX_HIDDEN_ACTIONS . ' actions can be hidden in one turn.');
        }

        return $this->copy($this->sections, hiddenActions: $hidden);
    }

    /**
     * Returns the action wire names hidden for this turn.
     *
     * @return list<string>
     */
    public function hiddenActions(): array
    {
        return $this->hiddenActions;
    }

    /**
     * Returns a copy that lets the reply use these emotion words too, such as "flirty".
     *
     * The words are added to the NPC's own emotion list for this turn. Words are lowercase letters, "_" or "-",
     * 1 to 32 characters; at most 16 are added in one turn.
     *
     * @param list<string> $words
     * @throws InvalidArgumentException When a word is not acceptable or too many are added.
     */
    public function withEmotions(array $words): self
    {
        $added = $this->addedEmotions;
        foreach ($words as $word) {
            if (!is_string($word) || preg_match(self::EMOTION_PATTERN, $word) !== 1) {
                throw new InvalidArgumentException('An emotion word is 1 to 32 lowercase letters, "_" or "-".');
            }
            if (!in_array($word, $added, true)) {
                $added[] = $word;
            }
        }
        if (count($added) > self::MAX_ADDED_EMOTIONS) {
            throw new InvalidArgumentException('At most ' . self::MAX_ADDED_EMOTIONS . ' emotion words can be added in one turn.');
        }

        return $this->copy($this->sections, addedEmotions: $added);
    }

    /**
     * Returns the emotion words added for this turn.
     *
     * @return list<string>
     */
    public function addedEmotions(): array
    {
        return $this->addedEmotions;
    }

    /**
     * Returns a copy that tells the model to name an offered action whenever one fits its reply; false undoes it.
     */
    public function withEnforcedActions(bool $enforce = true): self
    {
        return $this->copy($this->sections, enforceActions: $enforce);
    }

    /**
     * Tells whether this turn asks the model to name an action whenever one fits.
     */
    public function enforcesActions(): bool
    {
        return $this->enforceActions;
    }

    /**
     * Returns a copy that fixes this turn's reply emotion, like old CHIM's forced mood.
     *
     * The model still writes an emotion; core replaces it, and the intensity too when one is given. As for
     * withEmotions(), the word is 1 to 32 lowercase letters, "_" or "-"; the NPC's emotion list does not limit it,
     * as core never checks a reply against that list. The intensity is a short word such as "strong".
     *
     * @throws InvalidArgumentException When the emotion or the intensity is not acceptable.
     */
    public function withForcedEmotion(string $emotion, ?string $intensity = null): self
    {
        if (preg_match(self::EMOTION_PATTERN, $emotion) !== 1) {
            throw new InvalidArgumentException('An emotion word is 1 to 32 lowercase letters, "_" or "-".');
        }
        if ($intensity !== null && preg_match(self::INTENSITY_PATTERN, $intensity) !== 1) {
            throw new InvalidArgumentException('An emotion intensity is 1 to 32 lowercase letters, spaces, "_" or "-".');
        }
        $forced = $this->forcedReplyFields;
        unset($forced['emotion_intensity']);
        $forced['emotion'] = $emotion;
        if ($intensity !== null) {
            $forced['emotion_intensity'] = $intensity;
        }

        return $this->copy($this->sections, forcedReplyFields: $forced);
    }

    /**
     * Returns a copy that fixes who this turn's reply is spoken to: an NPC's character id, or self::PLAYER.
     *
     * Core speaks the line to that actor when it is present in the scene, exactly as if the model had named it. One
     * that is not present falls back as a bad model listener does (on a comment, to the player).
     *
     * @throws InvalidArgumentException When the id is negative.
     */
    public function withForcedListener(int $characterId): self
    {
        if ($characterId < self::PLAYER) {
            throw new InvalidArgumentException('A forced listener is an NPC character id, or ContextSectionsPayload::PLAYER.');
        }
        $forced = $this->forcedReplyFields;
        $forced['listener_character_id'] = $characterId;

        return $this->copy($this->sections, forcedReplyFields: $forced);
    }

    /**
     * Returns the reply fields forced for this turn: any of emotion, emotion_intensity and listener_character_id.
     *
     * @return array{emotion?: string, emotion_intensity?: string, listener_character_id?: int}
     */
    public function forcedReplyFields(): array
    {
        return $this->forcedReplyFields;
    }

    /**
     * Returns the plugin sections added so far.
     *
     * @return list<array{name: string, after: string, lines: list<string>}>
     */
    public function pluginSections(): array
    {
        return is_array($this->sections['plugins'] ?? null) ? $this->sections['plugins'] : [];
    }

    /**
     * Tells whether nearbyActors is still the admitted list this hook received.
     */
    private function nearbyRowsIntact(): bool
    {
        return NearbyActorCustomState::rows($this->sections['nearbyActors'] ?? null) === $this->admittedNearbyActors;
    }

    /**
     * Returns a copy with other sections.
     *
     * @param array<string, mixed> $sections
     * @param array<int, string>|null $nearbyActorFacts
     * @param list<string>|null $hiddenActions
     * @param list<string>|null $addedEmotions
     * @param array<string, string|int>|null $forcedReplyFields
     */
    private function copy(
        array $sections,
        ?array $nearbyActorFacts = null,
        ?array $hiddenActions = null,
        ?array $addedEmotions = null,
        ?bool $enforceActions = null,
        ?array $forcedReplyFields = null,
    ): self {
        return new self(
            $this->playthroughId,
            $this->npcCharacterId,
            $this->gamets,
            $this->chainId,
            $sections,
            $this->npcName,
            $this->speakerCharacterId,
            $this->speakerName,
            $nearbyActorFacts ?? $this->nearbyActorFacts,
            $this->admittedNearbyActors,
            $this->turnKind,
            $hiddenActions ?? $this->hiddenActions,
            $addedEmotions ?? $this->addedEmotions,
            $enforceActions ?? $this->enforceActions,
            $forcedReplyFields ?? $this->forcedReplyFields
        );
    }
}
