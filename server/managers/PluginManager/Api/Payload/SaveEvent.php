<?php

/**
 * Sent with save.created and save.loaded: chim's NPC data now matches a save the player made or loaded.
 *
 * Handlers run while the game waits for the answer, after the database
 * work is committed, so they only do quick work such as clearing a cache.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

final class SaveEvent
{
    /**
     * @param string $playthroughId The playthrough of the save, now the active one.
     * @param int $gamets In-game time of the save.
     * @param bool $playthroughSwitched Whether another playthrough was active before this save or load.
     * @param string|null $timelineBranchId The timeline branch that archived what this save or load cut, or null when it was a plain cut.
     */
    public function __construct(
        public readonly string $playthroughId,
        public readonly int $gamets,
        public readonly bool $playthroughSwitched,
        public readonly ?string $timelineBranchId = null,
    ) {
    }
}
