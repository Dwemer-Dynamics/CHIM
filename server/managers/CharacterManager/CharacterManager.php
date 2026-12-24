<?php

/**
 * Reads an NPC's profile from the Npc entity and its dynamic state from the Npc's extended_data.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcDataKeys;
use Chim\Managers\FactionManager\NpcFactions;

final class CharacterManager implements CharacterManagerInterface
{
    // extended_data key that holds the NPC's current state; the other keys belong to other managers.
    public const STATE_KEY = NpcDataKeys::EXTENDED_STATE;

    /**
     * Returns the profile texts of the NPC plus its current state, with every state key always present.
     *
     * The state is a copy of the game's, stored in extended_data.state:
     * {"equipment": {"slots": {"armor": "..."}, "weapons": []},
     *  "activity": "Idle", "condition": {"health": "...", "magicka": "...", "stamina": "..."}, "spells": []}
     *
     * groups are the factions the NPC knows it belongs to (NpcFactions::own()).
     *
     * False $includeAuthoredSkills leaves the retired skills text out of bio (Npc::getPromptProfileTexts()).
     *
     * @return array<string, mixed>|null
     */
    public function profile(int $characterId, bool $includeAuthoredSkills = true): ?array
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return null;
        }

        // Missing or malformed state falls back to empty values so callers never check for absent keys.
        $state = $npc->getExtendedData()[self::STATE_KEY] ?? [];
        $state = is_array($state) ? $state : [];
        $equipment = is_array($state['equipment'] ?? null) ? $state['equipment'] : [];
        $condition = is_array($state['condition'] ?? null) ? $state['condition'] : [];

        return [
            'character_id' => $characterId,
            'name' => $npc->getCanonicalName(),
            // Sex and race in words, as the game registered the NPC's actor; '' when unknown.
            'identity' => ActorIdentity::forCharacter($characterId),
            // A world object the player turned into an NPC: it can talk but cannot move or act.
            'is_object' => ($npc->getMetadata()['kind'] ?? null) === NpcDAO::OBJECT_KIND,
            // Authored texts plus, while the Dynamic profile flag is set, what the dynamic-biography worker generated.
            ...$npc->getPromptProfileTexts($includeAuthoredSkills),
            'equipment' => [
                'slots' => is_array($equipment['slots'] ?? null) ? $equipment['slots'] : [],
                'weapons' => is_array($equipment['weapons'] ?? null) ? $equipment['weapons'] : [],
            ],
            'activity' => is_string($state['activity'] ?? null) ? $state['activity'] : '',
            'condition' => $condition,
            'spells' => is_array($state['spells'] ?? null) ? $state['spells'] : [],
            'groups' => NpcFactions::own($characterId),
        ];
    }
}
