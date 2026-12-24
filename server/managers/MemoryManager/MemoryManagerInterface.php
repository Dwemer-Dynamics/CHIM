<?php

/**
 * Describes the memories of an NPC that belong in a dialogue prompt.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager;

interface MemoryManagerInterface
{
    /**
     * Returns the memories relevant to an NPC at a game moment, each as {text, gamets}.
     *
     * $recall carries the player's line, so memories that fit it can be added;
     * without it only the memories that do not depend on the line are returned.
     *
     * @return array<int, array<string, mixed>>
     */
    public function memoriesFor(int $characterId, int $gamets, ?MemoryRecallQuery $recall = null): array;
}
