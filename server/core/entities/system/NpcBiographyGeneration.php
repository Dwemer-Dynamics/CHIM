<?php

/**
 * Provides application-facing operations for writing a first biography of an NPC that has none.
 *
 * BiographyGenerator decides whether an NPC may get one and asks the model;
 * this class reads what the server holds for the NPC and stores the result
 * without ever replacing authored text.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcBiographyGenerationDAO;

final class NpcBiographyGeneration
{
    // The core_npc columns a generated biography fills.
    public const COLUMNS = NpcBiographyGenerationDAO::GENERATED_COLUMNS;

    /**
     * Holds static operations only.
     */
    private function __construct()
    {
    }

    /**
     * Returns the NPC's name, lock, game data and whether it has a biography or a matching template; null when it does not exist.
     *
     * @return array{name: string, locked: bool, has_biography: bool, has_template: bool, base: ?string, actor: ?array{race: ?string, gender: ?string, actor_class: ?string}}|null
     */
    public static function findSubject(int $characterId): ?array
    {
        return NpcBiographyGenerationDAO::findSubject($characterId);
    }

    /** Stop scheduling a fully written or template-protected object. */
    public static function retireObject(int $characterId): void {
        NpcBiographyGenerationDAO::retireObject($characterId);
    }

    /** Newly created objects need their first profile before they have spoken. */
    public static function pendingObjects(array $skip, int $limit): array {
        return NpcBiographyGenerationDAO::pendingObjects($skip, $limit);
    }

    /**
     * Returns up to $limit NPCs the Generate biography action would accept that spoke at least $minLines lines of the playthrough, lowest ID first.
     *
     * Locked, written, actorless and template-matched NPCs and those in $skip are left out before the limit.
     *
     * @param array<int, string> $lineTypes The dialogue event types whose lines count.
     * @param list<int> $skip NPCs to leave out, such as those waiting to retry.
     * @return list<array{character_id: int, name: string, lines: int}>
     */
    public static function findAutofillCandidates(string $playthroughId, array $lineTypes, int $minLines, int $limit, array $skip = []): array
    {
        return NpcBiographyGenerationDAO::findAutofillCandidates($playthroughId, $lineTypes, $minLines, $limit, $skip);
    }

    /**
     * Stores the biography only if the profile is unlocked and every authored field is still empty; returns whether it did.
     *
     * @param array<string, string> $fields One text per COLUMNS entry.
     */
    public static function fillEmpty(int $characterId, array $fields): bool
    {
        return NpcBiographyGenerationDAO::fillEmpty($characterId, $fields);
    }
}
