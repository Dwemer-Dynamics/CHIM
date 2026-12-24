<?php

/**
 * One actor an NPC reply can be directed at.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

final class Listener
{
    /**
     * @param string $name The actor's name as the game sent it.
     * @param string $rid The actor's runtime ID as the game sent it.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $rid,
    ) {
    }
}
