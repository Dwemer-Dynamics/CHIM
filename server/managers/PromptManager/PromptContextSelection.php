<?php

/**
 * What the dialogue prompt leaves out for the answering NPC: whole sections or
 * <character> fields, item names and location names.
 *
 * It changes only what the prompt writes. The request, the NPC's real
 * inventory, trades, actions, recordings, memories and the history keep
 * everything. Item and location names follow HerikaServer's ITEM_BLACKLIST
 * (whole name) and LOCATION_BLACKLIST (part of a point of interest), both
 * ignoring ASCII case.
 */
declare(strict_types=1);

namespace Chim\Managers\PromptManager;

use Chim\Managers\ConfigManager\ConfigManager;

final class PromptContextSelection
{
    // Form types of things that can be carried; only these may be hidden by item name, so a person or a door never is.
    // The sections about the player being there, left out in spectator mode (player.spectator).
    private const SPECTATOR_SECTIONS = ['player_background', 'player_identity', 'player_condition', 'first_meeting', 'quest_journal', 'adventuring_party'];
    private const ITEM_FORM_TYPES = ['WEAP', 'ARMO', 'AMMO', 'MISC', 'BOOK', 'ALCH', 'INGR', 'KEYM', 'SLGM', 'SCRL', 'LIGH'];

    /** @var array<string, true> Hidden item names, trimmed and in ASCII lower case. */
    private readonly array $itemNames;

    /** @var list<string> Hidden location names, in ASCII lower case. */
    private readonly array $locationNames;

    /**
     * Keeps the choices as the settings hold them; nothing is left out by default.
     *
     * @param list<string> $sections Keys of ConfigManager::PROMPT_EXCLUDABLE_SECTIONS; any other entry is ignored.
     * @param list<string> $itemNames
     * @param list<string> $locationNames
     * @param bool $spectating Spectator mode: the player's sections are left out as well.
     */
    public function __construct(
        private readonly array $sections = [],
        array $itemNames = [],
        array $locationNames = [],
        private readonly bool $spectating = false,
    ) {
        $this->itemNames = array_fill_keys(array_map(static fn (string $name): string => strtolower(trim($name)), $itemNames), true);
        // Only an empty name is dropped, since it would hide every point of interest; "0" is a valid name.
        $this->locationNames = array_values(array_filter(
            array_map(static fn (string $name): string => strtolower(trim($name)), $locationNames),
            static fn (string $name): bool => $name !== ''
        ));
    }

    /**
     * Reads the choices for the answering NPC (its own, then its profile's, then global), or the global ones for a scene.
     *
     * ConfigManager returns a global value as stored, so each value is checked
     * again with its setting's validation; a malformed one leaves nothing out.
     */
    public static function forCharacter(?int $npcId): self
    {
        $config = new ConfigManager();
        $checked = static function (string $key, ?int $characterId) use ($config): array {
            $candidate = $config->explain($key, $characterId)['value'];
            $value = $config->appliedOverride($key, [ConfigManager::OVERRIDES_FIELD => [$key => $candidate]]);

            return is_array($value) ? $value : [];
        };

        return new self(
            $checked(ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS, $npcId),
            $checked(ConfigManager::CONTEXT_PROMPT_EXCLUDED_ITEMS, null),
            $checked(ConfigManager::CONTEXT_PROMPT_EXCLUDED_LOCATIONS, null),
            $config->get(ConfigManager::PLAYER_SPECTATOR) === true,
        );
    }

    /**
     * Tells whether spectator mode is on: the prompt is written as if the player were not there.
     */
    public function spectating(): bool
    {
        return $this->spectating;
    }

    /**
     * Tells whether a section ("world") or a character field ("character.goals") is left out.
     *
     * Only the allowlisted names can be omitted, and in spectator mode the sections about the player.
     * The answer format stays available.
     */
    public function excludes(string $section): bool
    {
        if ($this->spectating && in_array($section, self::SPECTATOR_SECTIONS, true)) {
            return true;
        }

        return array_key_exists($section, ConfigManager::PROMPT_EXCLUDABLE_SECTIONS) && in_array($section, $this->sections, true);
    }

    /**
     * Tells whether an item with this display name is hidden: its whole trimmed name matches, ignoring ASCII case.
     */
    public function hidesItem(mixed $name): bool
    {
        return $this->itemNames !== [] && is_string($name) && isset($this->itemNames[strtolower(trim($name))]);
    }

    /**
     * Tells whether a nearby object is hidden: it must be something that can be carried, named as a hidden item.
     *
     * @param array<string, mixed> $object A crosshair or loose-object entry, with its form type under "type" or "form_type".
     */
    public function hidesObject(array $object): bool
    {
        $type = $object['type'] ?? $object['form_type'] ?? null;

        return in_array($type, self::ITEM_FORM_TYPES, true) && $this->hidesItem($object['name'] ?? null);
    }

    /**
     * Tells whether a point of interest is hidden: its text contains a hidden location name, ignoring ASCII case.
     */
    public function hidesLocation(string $passage): bool
    {
        $text = strtolower($passage);
        foreach ($this->locationNames as $name) {
            if (str_contains($text, $name)) {
                return true;
            }
        }

        return false;
    }
}
