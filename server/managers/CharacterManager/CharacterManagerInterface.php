<?php

/**
 * Describes what the ContextManager needs to know about an NPC's own profile and current state.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

interface CharacterManagerInterface
{
    /**
     * Returns the profile of an NPC, or null when the NPC does not exist.
     *
     *
     * @return array<string, mixed>|null
     */
    public function profile(int $characterId): ?array;
}
