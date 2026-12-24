<?php

/**
 * Application-facing storage for one multi-actor Director scene plan.
 *
 * The route admits the plan inside Playthrough::withActivePlaythrough() with
 * serialized dialogue. The stored document is the checked plan plus the action
 * ids frozen for each actor. The message sent to the game is the plan alone.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\DirectorScenePlanDAO;
use Chim\Core\Entities\Base\AbstractDirectorScenePlan;

class DirectorScenePlan extends AbstractDirectorScenePlan
{
    public const STORED = DirectorScenePlanDAO::STORED;
    public const CONFLICT = DirectorScenePlanDAO::CONFLICT;

    /**
     * Inserts the pending plan for this load, or reports that its id was already used.
     *
     * @param array<string, mixed> $document
     */
    public static function begin(
        string $playthroughId,
        string $sessionId,
        string $planId,
        string $requestId,
        array $document,
    ): string {
        return DirectorScenePlanDAO::begin($playthroughId, $sessionId, $planId, $requestId, $document);
    }

    /**
     * True while generation may still publish this plan on this load.
     */
    public static function isPending(string $playthroughId, string $sessionId, string $planId): bool
    {
        return DirectorScenePlanDAO::isPending($playthroughId, $sessionId, $planId);
    }

    /**
     * Publishes the checked document. Returns false when the row is no longer pending.
     *
     * @param array<string, mixed> $document
     */
    public static function publish(
        string $playthroughId,
        string $sessionId,
        string $planId,
        array $document,
    ): bool {
        return DirectorScenePlanDAO::publish($playthroughId, $sessionId, $planId, $document);
    }

    /**
     * Cancels a plan that never published.
     */
    public static function cancelIfPending(string $planId): void
    {
        DirectorScenePlanDAO::cancelIfPending($planId);
    }

    /**
     * Supersedes open plans for the playthrough, or for one load when a session is given.
     */
    public static function retireOpen(string $playthroughId, ?string $sessionId = null, ?string $chainId = null, ?string $requestId = null, ?string $conversation = null): void
    {
        DirectorScenePlanDAO::retireOpen($playthroughId, $sessionId, $chainId, $requestId, $conversation);
    }

    /**
     * Locks the published plan of this load.
     *
     * @return array{request_id: string, document: array<string, mixed>}|null
     */
    public static function lockPublished(string $playthroughId, string $sessionId, string $planId): ?array
    {
        return DirectorScenePlanDAO::lockPublished($playthroughId, $sessionId, $planId);
    }

    /**
     * Replaces the published document after a line completion is reserved or filled in.
     *
     * @param array<string, mixed> $document
     */
    public static function writePublished(
        string $playthroughId,
        string $sessionId,
        string $planId,
        array $document,
    ): bool {
        return DirectorScenePlanDAO::writePublished($playthroughId, $sessionId, $planId, $document);
    }

    /**
     * Deletes every plan; called inside the load's transaction.
     */
    public static function clearForLoad(): void
    {
        DirectorScenePlanDAO::clearForLoad();
    }
}
