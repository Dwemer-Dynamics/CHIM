<?php

/**
 * Reads actors.nearby of a dialogue request: the loaded actors near the player that the plugin does
 * not manage or that are too far to listen (creatures, enemies, the dead).
 *
 * They have no character_id, so they never go into characters_present. The player's line keeps them
 * in its payload as "nearby", and the prompt of that turn shows them, so the NPC can name one, such
 * as a giant to attack.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ReferenceResolver\RuntimeId;

final class NearbyCreatures
{
    // Most entries kept, nearest first, and the longest name.
    public const MAX_ENTRIES = 12;
    private const MAX_NAME_LENGTH = 80;
    // far: beyond the game's listen distance, so out of earshot.
    private const FLAGS = ['is_creature', 'hostile', 'in_combat', 'dead', 'far'];
    // States a newer game adds to a row; kept only when true, so rows without them stay as they were.
    private const STATE_FLAGS = ['busy', 'restrained', 'unconscious', 'sleeping'];

    /**
     * Returns the valid entries of actors.nearby, nearest first, at most MAX_ENTRIES.
     *
     * An entry needs a rid and a name; the player is skipped, and so is a rid listed twice.
     * Each kept entry is {rid, name, distance?, is_creature, hostile, in_combat, dead, far}, plus busy, restrained,
     * unconscious or sleeping when the game marked it so.
     *
     * @param array<string, mixed> $request The dialogue.request input.
     * @return list<array<string, mixed>>
     */
    public static function fromRequest(array $request): array
    {
        $actors = $request['actors']['nearby'] ?? null;
        if (!is_array($actors)) {
            return [];
        }

        $entries = [];
        foreach ($actors as $actor) {
            $rid = is_array($actor) ? RuntimeId::tryParse($actor['rid'] ?? null) : null;
            $name = is_string($actor['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $actor['name']) ?? '') : '';
            if ($rid === null || $rid->isPlayer() || $name === '' || isset($entries[$rid->value])) {
                continue;
            }
            $entry = ['rid' => $rid->value, 'name' => mb_substr($name, 0, self::MAX_NAME_LENGTH, 'UTF-8')];
            if (is_int($actor['distance'] ?? null) || is_float($actor['distance'] ?? null)) {
                $entry['distance'] = round(max(0.0, (float) $actor['distance']), 2);
            }
            foreach (self::FLAGS as $flag) {
                $entry[$flag] = ($actor[$flag] ?? false) === true;
            }
            foreach (self::STATE_FLAGS as $flag) {
                if (($actor[$flag] ?? false) === true) {
                    $entry[$flag] = true;
                }
            }
            $entries[$rid->value] = $entry;
        }

        $entries = array_values($entries);
        // Unknown distances go last; the sort keeps the game's order among equals.
        usort($entries, static fn (array $left, array $right): int => ($left['distance'] ?? INF) <=> ($right['distance'] ?? INF));

        return array_slice($entries, 0, self::MAX_ENTRIES);
    }
}
