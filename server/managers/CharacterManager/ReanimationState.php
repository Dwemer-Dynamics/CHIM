<?php

/**
 * Tells which NPCs are reanimated corpses at a game moment, read from the history of the playthrough.
 *
 * The game reports a reanimation once the corpse is up, with the game hours the
 * magic lasts when it has an end, and reports that end. Nothing else is stored:
 * an NPC is reanimated while its newest reanimation has no later end, death or return from the dead
 * and its time has not run out, so a save rollback takes the state back with
 * the events, and no biography is ever rewritten.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\PlayerName;
use Chim\Managers\ContextManager\ActionNarration;
use Chim\Managers\WorldManager\WorldManager;

final class ReanimationState
{
    // The newest reanimation events read; older ones are long over.
    private const MAX_EVENTS = 64;

    /**
     * Returns the NPCs that are reanimated at $gamets.
     *
     * @return array<int, array{by: ?string, spell: ?string}> By character ID: who raised it and with what, when known.
     */
    public static function raised(string $playthroughId, int $gamets): array
    {
        $seen = [];
        $raised = [];
        // Newest first, so the first event about an NPC decides.
        foreach (ContextEventDAO::findReanimationEvents($playthroughId, $gamets, self::MAX_EVENTS) as $event) {
            $payload = $event->getPayload();
            $action = $payload['action'] ?? null;
            $characters = $event->getCharactersPresent();
            $subject = self::roleEntry($characters, $action === ActionNarration::REANIMATE ? 'target' : 'actor');
            $id = $subject['character_id'] ?? null;
            if (!is_int($id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if ($action === ActionNarration::REANIMATION_END) {
                continue;
            }
            $hours = $payload['duration_game_hours'] ?? null;
            if ((is_int($hours) || is_float($hours)) && $hours >= 0
                && $gamets > $event->getGamets() + (int) ceil($hours * WorldManager::GAMETS_PER_HOUR)) {
                continue;
            }
            // A death or a return from the dead after the raising ends it, also when the game could not report the end.
            if (ContextEventDAO::lifeChangeAfter($playthroughId, $id, (int) $event->getId(), $event->getGamets(), $gamets) !== null) {
                continue;
            }
            $by = $action === ActionNarration::REANIMATE ? self::roleEntry($characters, 'actor') : null;
            $spell = is_string($payload['spell'] ?? null) && trim($payload['spell']) !== '' ? mb_substr(trim($payload['spell']), 0, 80) : null;
            $raised[$id] = ['by' => self::nameOf($by), 'spell' => $spell];
        }

        return $raised;
    }

    /** Writes what a reanimated NPC is told about itself. */
    public static function describe(array $state): string
    {
        $how = array_filter([
            ($state['spell'] ?? null) === null ? null : 'with ' . $state['spell'],
            ($state['by'] ?? null) === null ? null : 'cast by ' . $state['by'],
        ]);

        return 'You died, and magic has raised your corpse' . ($how === [] ? '' : ' (' . implode(', ', $how) . ')')
            . '. This holds only while the magic lasts. Speak and act as a reanimated corpse for now.';
    }

    /**
     * Returns the character entry of an event with the given role, or null when none has it.
     *
     * @param array<int, array<string, mixed>> $characters
     * @return array<string, mixed>|null
     */
    private static function roleEntry(array $characters, string $role): ?array
    {
        foreach ($characters as $entry) {
            if (is_array($entry) && ($entry['role'] ?? null) === $role) {
                return $entry;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $entry */
    private static function nameOf(?array $entry): ?string
    {
        if (isset($entry['player'])) {
            return PlayerName::forDisplay();
        }

        return is_int($entry['character_id'] ?? null) ? Npc::findByCharacterId($entry['character_id'])?->getCanonicalName() : null;
    }
}
