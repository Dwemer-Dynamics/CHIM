<?php

/** Exposes authored quest definitions to the progression engine, and lets the game stop activated quests. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\QuestAuthoringDAO;

final class QuestAuthoring
{
    /**
     * Returns up to 32 active definitions containing the registered NPC in the requested active playthrough.
     *
     * @return list<array{quest_id: string, revision: int, definition: array<string, mixed>}>
     */
    public static function listActiveDefinitions(string $playthroughId, int $characterId): array
    {
        return QuestAuthoringDAO::listActiveDefinitions($playthroughId, $characterId);
    }

    /**
     * Stops one activated quest ($questId) or all of them (null) for the active playthrough's current load session.
     *
     * Drafts and revisions are kept. Stopping nothing is accepted with an
     * empty list; a playthrough or session that is not the current load is
     * refused with inactive_playthrough or inactive_session.
     *
     * @return array{outcome: string, reason?: string, stopped?: list<array{quest_id: string, revision: int}>}
     */
    public static function stop(string $playthroughId, string $sessionId, ?string $questId): array
    {
        return QuestAuthoringDAO::deactivate($playthroughId, $sessionId, $questId);
    }

    /**
     * Returns up to 32 active definitions whose explicit cast names the registered NPC in the requested active playthrough.
     *
     * @return list<array{quest_id: string, revision: int, definition: array<string, mixed>}>
     */
    public static function listStarringDefinitions(string $playthroughId, int $characterId): array
    {
        return QuestAuthoringDAO::listStarringDefinitions($playthroughId, $characterId);
    }
}
