<?php

/**
 * Describes the moment and the player's line a dialogue prompt recalls long-term memories for.
 *
 * It also carries the scene: where the line is said, which NPCs are there and
 * the mood the NPC last answered in. The search uses those to order the
 * memories that fit the line.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager;

final class MemoryRecallQuery
{
    /**
     * Keeps what the search needs.
     *
     * @param int $newestGamets Newest memory the search may return: memories after it are already in the prompt's history.
     * @param int|null $locationId The catalog location the line is said at, when the game named one.
     * @param array<int, int> $sceneCharacterIds The other NPCs placed in the scene, by character_id.
     * @param string $currentMood The mood of the NPC's most recent reply in the prompt's history, or '' when unknown.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly int $gamets,
        public readonly int $gametm,
        public readonly string $playerText,
        public readonly DialogueIntent $intent,
        public readonly int $newestGamets,
        public readonly ?int $locationId = null,
        public readonly array $sceneCharacterIds = [],
        public readonly string $currentMood = '',
    ) {
    }
}
