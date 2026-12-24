<?php

/**
 * Provides application-facing operations for the automatic director's moments.
 *
 * A moment is a quiet time the game reported. An offered moment may be turned
 * into one scene by the same load within its lifetime (api/v1/dialogue/PLAN.md,
 * "Automatic director").
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\DirectorMomentDAO;
use Chim\Core\Entities\Base\AbstractDirectorMoment;

class DirectorMoment extends AbstractDirectorMoment
{
    public const OFFERED = DirectorMomentDAO::OFFERED;
    public const CLAIMED = DirectorMomentDAO::CLAIMED;
    public const DECLINED = DirectorMomentDAO::DECLINED;

    /**
     * Stores one moment the director acted on (DirectorMomentDAO::insertMoment()).
     *
     * @param list<array<string, mixed>> $roster
     */
    public static function store(
        string $id,
        string $playthroughId,
        string $sessionId,
        string $source,
        bool $judged,
        string $status,
        array $roster,
        ?string $direction,
        ?string $reason,
        int $lifetimeSeconds,
    ): void {
        DirectorMomentDAO::insertMoment($id, $playthroughId, $sessionId, $source, $judged, $status, $roster, $direction, $reason, $lifetimeSeconds);
    }

    /**
     * Whether this moment id was already used.
     */
    public static function exists(string $id): bool
    {
        return DirectorMomentDAO::momentExists($id);
    }

    /**
     * The playthrough's moment counters (DirectorMomentDAO::momentBudget()).
     *
     * @return array{since_last_scene: ?float, scenes_last_hour: int, judgements_last_hour: int}
     */
    public static function budget(string $playthroughId): array
    {
        return DirectorMomentDAO::momentBudget($playthroughId);
    }

    /**
     * Claims an offered moment of the load once (DirectorMomentDAO::claimMoment()).
     *
     * @return array{roster: list<array<string, mixed>>, direction: string, source: string}|null
     */
    public static function claim(string $id, string $playthroughId, string $sessionId): ?array
    {
        return DirectorMomentDAO::claimMoment($id, $playthroughId, $sessionId);
    }
}
